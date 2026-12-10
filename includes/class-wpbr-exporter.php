<?php
/**
 * Multi-step chunked site exporter.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Exporter
 */
class WPBR_Exporter {

	/**
	 * Sanitize user-provided export options.
	 *
	 * @param array $raw Raw options from AJAX or WP-CLI.
	 * @return array
	 */
	public static function sanitize_options( array $raw ) {
		$bool_keys = array(
			'exclude_spam_comments',
			'exclude_revisions',
			'exclude_media',
			'exclude_themes',
			'exclude_inactive_themes',
			'exclude_mu_plugins',
			'exclude_plugins',
			'exclude_inactive_plugins',
			'exclude_cache',
			'exclude_transients',
			'exclude_database',
			'exclude_files',
		);

		$options = array(
			'exclude_comment_meta_orphans' => true,
		);

		foreach ( $bool_keys as $key ) {
			$options[ $key ] = ! empty( $raw[ $key ] );
		}

		// Custom excluded paths (newline or array).
		$exclude_paths = array();
		if ( ! empty( $raw['exclude_paths'] ) ) {
			$lines = is_array( $raw['exclude_paths'] )
				? $raw['exclude_paths']
				: preg_split( '/\r\n|\r|\n/', (string) $raw['exclude_paths'] );
			foreach ( $lines as $line ) {
				$clean = trim( wp_strip_all_tags( (string) $line ) );
				if ( '' !== $clean ) {
					$exclude_paths[] = $clean;
				}
			}
		}
		$options['exclude_paths'] = $exclude_paths;

		// Custom find & replace pairs.
		$find_replace = array();
		if ( ! empty( $raw['find_replace'] ) && is_array( $raw['find_replace'] ) ) {
			foreach ( $raw['find_replace'] as $k => $v ) {
				if ( is_array( $v ) && isset( $v['find'] ) ) {
					$find    = (string) $v['find'];
					$replace = isset( $v['replace'] ) ? (string) $v['replace'] : '';
					if ( '' !== $find && $find !== $replace ) {
						$find_replace[ $find ] = $replace;
					}
				} elseif ( is_string( $k ) && '' !== $k && (string) $v !== $k ) {
					$find_replace[ $k ] = (string) $v;
				}
			}
		}
		$options['find_replace'] = $find_replace;

		return $options;
	}

	/**
	 * Initialize a new export job.
	 *
	 * @param array  $raw_options Export options.
	 * @param string $custom_out  Optional custom output file path (for WP-CLI `--out=`).
	 * @return array|WP_Error Initial job state.
	 */
	public static function start( array $raw_options = array(), $custom_out = '' ) {
		$dir_ok = WPBR_FS::ensure_backups_dir();
		if ( is_wp_error( $dir_ok ) ) {
			return $dir_ok;
		}

		WPBR_FS::cleanup_stale_tmp();

		$job_id = WPBR_Util::generate_job_id();
		if ( ! WPBR_Util::acquire_lock( $job_id, 'export' ) ) {
			return new WP_Error(
				'wpbr_job_locked',
				__( 'Another backup or restore operation is currently running. Please wait for it to finish or cancel it.', 'wpbr' )
			);
		}

		$options  = self::sanitize_options( $raw_options );
		$filename = WPBR_Util::generate_backup_filename( 'zip' );

		if ( '' !== $custom_out ) {
			$zip_path = WPBR_Util::normalize_path( $custom_out );
			$filename = basename( $zip_path );
			wp_mkdir_p( dirname( $zip_path ) );
		} else {
			$zip_path = WPBR_FS::get_backups_dir() . '/' . $filename;
		}

		$work_dir = WPBR_FS::get_tmp_dir( $job_id );
		if ( ! wp_mkdir_p( $work_dir ) ) {
			WPBR_Util::release_lock( $job_id );
			return new WP_Error( 'wpbr_workdir_failed', __( 'Could not create temporary export working directory.', 'wpbr' ) );
		}

		$db_info = empty( $options['exclude_database'] )
			? WPBR_DB::get_tables( true )
			: array(
				'tables' => array(),
				'views'  => array(),
			);

		$state = array(
			'job_id'        => $job_id,
			'type'          => 'export',
			'phase'         => 'scan_files',
			'progress'      => 3,
			'message'       => __( 'Scanning WordPress files and database structure...', 'wpbr' ),
			'filename'      => $filename,
			'zip_path'      => $zip_path,
			'tmp_zip_path'  => $work_dir . '/package.zip',
			'work_dir'      => $work_dir,
			'list_file'     => $work_dir . '/files.jsonl',
			'sql_file'      => $work_dir . '/database.sql',
			'options'       => $options,
			'tables'        => $db_info['tables'],
			'views'         => $db_info['views'],
			'table_idx'     => 0,
			'table_cursor'  => array(),
			'rows_exported' => 0,
			'files_total'   => 0,
			'bytes_total'   => 0,
			'files_added'   => 0,
			'bytes_added'   => 0,
			'list_offset'   => 0,
			'started_at'    => time(),
			'done'          => false,
		);

		WPBR_Util::save_job( $job_id, $state );
		return self::format_response( $state );
	}

	/**
	 * Advance an export job by one chunked step.
	 *
	 * Phases:
	 *   1. `scan_files`  -> Enumerate files to disk manifest + initialize SQL header
	 *   2. `export_db`   -> Export tables in keyset batches to `database.sql`
	 *   3. `pack_meta`   -> Write `manifest.json` + `database.sql` into `package.zip`
	 *   4. `pack_files`  -> Add site files in batches into `package.zip`
	 *   5. `finalize`    -> Move `package.zip` atomically to final destination & clean up work_dir
	 *
	 * @param string $job_id      Job ID.
	 * @param float  $time_budget Max seconds per HTTP call.
	 * @return array|WP_Error
	 */
	public static function step( $job_id, $time_budget = 7.0 ) {
		WPBR_Util::prepare_execution_environment();

		$state = WPBR_Util::get_job( $job_id );
		if ( ! $state || 'export' !== $state['type'] ) {
			return new WP_Error( 'wpbr_invalid_job', __( 'Export job not found or expired.', 'wpbr' ) );
		}

		if ( ! empty( $state['done'] ) ) {
			return self::format_response( $state );
		}

		WPBR_Util::refresh_lock( $job_id, 'export' );
		$start_time = microtime( true );

		switch ( $state['phase'] ) {
			case 'scan_files':
				if ( empty( $state['options']['exclude_files'] ) ) {
					$scan = WPBR_FS::build_export_file_list( $state['list_file'], $state['options'] );
					if ( is_wp_error( $scan ) ) {
						self::abort( $job_id, $state );
						return $scan;
					}
					$state['files_total'] = $scan['count'];
					$state['bytes_total'] = $scan['total_bytes'];
				}

				if ( empty( $state['options']['exclude_database'] ) ) {
					$hdr = WPBR_DB::write_sql_header( $state['sql_file'] );
					if ( is_wp_error( $hdr ) ) {
						self::abort( $job_id, $state );
						return $hdr;
					}
					$state['phase']    = 'export_db';
					$state['progress'] = 10;
					$state['message']  = sprintf(
						/* translators: %d: number of database tables */
						__( 'Exporting database (%d tables)...', 'wpbr' ),
						count( $state['tables'] )
					);
				} else {
					$state['phase']    = 'pack_meta';
					$state['progress'] = 35;
					$state['message']  = __( 'Preparing backup manifest...', 'wpbr' );
				}
				break;

			case 'export_db':
				$total_tables = count( $state['tables'] );
				while ( $state['table_idx'] < $total_tables ) {
					$table = $state['tables'][ $state['table_idx'] ];
					$res   = WPBR_DB::export_table_step(
						$state['sql_file'],
						$table,
						$state['table_cursor'],
						$state['options'],
						600
					);
					if ( is_wp_error( $res ) ) {
						self::abort( $job_id, $state );
						return $res;
					}

					$state['table_cursor']   = $res['cursor'];
					$state['rows_exported'] += $res['rows_exported'];

					if ( $res['done'] ) {
						++$state['table_idx'];
						$state['table_cursor'] = array();
					}

					if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
						break;
					}
				}

				if ( $state['table_idx'] >= $total_tables ) {
					$ftr = WPBR_DB::write_sql_footer( $state['sql_file'], $state['views'] );
					if ( is_wp_error( $ftr ) ) {
						self::abort( $job_id, $state );
						return $ftr;
					}
					$state['phase']    = 'pack_meta';
					$state['progress'] = 38;
					$state['message']  = __( 'Packaging database and backup manifest...', 'wpbr' );
				} else {
					$ratio             = $total_tables > 0 ? ( $state['table_idx'] / $total_tables ) : 1;
					$state['progress'] = min( 37, 10 + (int) round( $ratio * 27 ) );
					$curr_table        = $state['tables'][ $state['table_idx'] ];
					$state['message']  = sprintf(
						/* translators: 1: current table index, 2: total tables, 3: table name */
						__( 'Exporting database table %1$d of %2$d (%3$s)...', 'wpbr' ),
						$state['table_idx'] + 1,
						$total_tables,
						$curr_table
					);
				}
				break;

			case 'pack_meta':
				$manifest      = self::build_manifest( $state );
				$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

				$res = WPBR_Archive::add_single_entry( $state['tmp_zip_path'], 'manifest.json', $manifest_json, false );
				if ( is_wp_error( $res ) ) {
					self::abort( $job_id, $state );
					return $res;
				}

				if ( empty( $state['options']['exclude_database'] ) && is_file( $state['sql_file'] ) ) {
					$res_sql = WPBR_Archive::add_single_entry( $state['tmp_zip_path'], 'database.sql', $state['sql_file'], true );
					if ( is_wp_error( $res_sql ) ) {
						self::abort( $job_id, $state );
						return $res_sql;
					}
				}

				if ( empty( $state['options']['exclude_files'] ) && $state['files_total'] > 0 ) {
					$state['phase']    = 'pack_files';
					$state['progress'] = 44;
					$state['message']  = sprintf(
						/* translators: %d: total files */
						__( 'Archiving %d WordPress files...', 'wpbr' ),
						$state['files_total']
					);
				} else {
					$state['phase']    = 'finalize';
					$state['progress'] = 96;
					$state['message']  = __( 'Finalizing backup archive...', 'wpbr' );
				}
				break;

			case 'pack_files':
				$pack = WPBR_Archive::add_files_step(
					$state['tmp_zip_path'],
					$state['list_file'],
					(int) $state['list_offset'],
					$time_budget
				);
				if ( is_wp_error( $pack ) ) {
					self::abort( $job_id, $state );
					return $pack;
				}

				$state['list_offset']  = $pack['list_offset'];
				$state['files_added'] += $pack['files_added'];
				$state['bytes_added'] += $pack['bytes_added'];

				if ( $pack['done'] ) {
					$state['phase']    = 'finalize';
					$state['progress'] = 97;
					$state['message']  = __( 'Verifying and saving backup file...', 'wpbr' );
				} else {
					$ratio = $state['bytes_total'] > 0
						? ( $state['bytes_added'] / $state['bytes_total'] )
						: ( $state['files_total'] > 0 ? ( $state['files_added'] / $state['files_total'] ) : 0.5 );
					$ratio             = min( 1.0, max( 0.0, $ratio ) );
					$state['progress'] = min( 95, 44 + (int) round( $ratio * 51 ) );
					$state['message']  = sprintf(
						/* translators: 1: archived files count, 2: total files count */
						__( 'Archiving files (%1$s of %2$s)...', 'wpbr' ),
						number_format_i18n( min( $state['files_added'], $state['files_total'] ) ),
						number_format_i18n( $state['files_total'] )
					);
				}
				break;

			case 'finalize':
				if ( ! is_file( $state['tmp_zip_path'] ) ) {
					self::abort( $job_id, $state );
					return new WP_Error( 'wpbr_missing_package', __( 'Temporary backup archive is missing.', 'wpbr' ) );
				}

				// Atomically move package into destination path.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$moved = @rename( $state['tmp_zip_path'], $state['zip_path'] );
				if ( ! $moved ) {
					// Fallback across filesystems.
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$moved = @copy( $state['tmp_zip_path'], $state['zip_path'] );
					if ( $moved ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
						@unlink( $state['tmp_zip_path'] );
					}
				}

				if ( ! $moved || ! is_file( $state['zip_path'] ) ) {
					self::abort( $job_id, $state );
					return new WP_Error( 'wpbr_move_failed', __( 'Could not move finished backup archive to backups folder.', 'wpbr' ) );
				}

				$final_size = (int) filesize( $state['zip_path'] );
				WPBR_FS::delete_recursive( $state['work_dir'] );
				WPBR_Util::release_lock( $job_id );

				$state['done']       = true;
				$state['phase']      = 'complete';
				$state['progress']   = 100;
				$state['final_size'] = $final_size;
				$state['message']    = sprintf(
					/* translators: %s: formatted backup size */
					__( 'Backup completed (%s). Ready to download.', 'wpbr' ),
					WPBR_Util::format_bytes( $final_size )
				);

				update_option(
					'wpbr_last_backup',
					array(
						'filename'   => $state['filename'],
						'size'       => $final_size,
						'created_at' => time(),
					),
					false
				);

				WPBR_Util::save_job( $job_id, $state );
				return self::format_response( $state );
		}

		WPBR_Util::save_job( $job_id, $state );
		return self::format_response( $state );
	}

	/**
	 * Cancel and clean up an export job.
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public static function cancel( $job_id ) {
		$state = WPBR_Util::get_job( $job_id );
		if ( $state && ! empty( $state['work_dir'] ) ) {
			WPBR_FS::delete_recursive( $state['work_dir'] );
		}
		WPBR_Util::release_lock( $job_id );
		return WPBR_Util::delete_job( $job_id );
	}

	/**
	 * Clean up on fatal step error.
	 *
	 * @param string $job_id Job ID.
	 * @param array  $state  Job state.
	 */
	private static function abort( $job_id, array $state ) {
		if ( ! empty( $state['work_dir'] ) ) {
			WPBR_FS::delete_recursive( $state['work_dir'] );
		}
		WPBR_Util::release_lock( $job_id );
		WPBR_Util::delete_job( $job_id );
	}

	/**
	 * Build `manifest.json` metadata array for the archive.
	 *
	 * @param array $state Export job state.
	 * @return array
	 */
	private static function build_manifest( array $state ) {
		global $wpdb, $wp_version;

		return array(
			'generator'        => 'WP Backup & Restore',
			'plugin_version'   => WPBR_VERSION,
			'format_version'   => 2,
			'created_at'       => gmdate( 'c' ),
			'created_unix'     => time(),
			'wp_version'       => isset( $wp_version ) ? (string) $wp_version : '',
			'php_version'      => PHP_VERSION,
			'db_version'       => method_exists( $wpdb, 'db_version' ) ? $wpdb->db_version() : '',
			'site_url'         => untrailingslashit( site_url() ),
			'home_url'         => untrailingslashit( home_url() ),
			'abspath'          => WPBR_Util::normalize_path( ABSPATH ),
			'wp_content_dir'   => WPBR_Util::normalize_path( WP_CONTENT_DIR ),
			'table_prefix'     => $wpdb->base_prefix,
			'multisite'        => is_multisite(),
			'charset'          => $wpdb->charset,
			'collate'          => $wpdb->collate,
			'stylesheet'       => get_stylesheet(),
			'template'         => get_template(),
			'tables_count'     => count( $state['tables'] ),
			'rows_exported'    => (int) $state['rows_exported'],
			'files_count'      => (int) $state['files_total'],
			'files_bytes'      => (int) $state['bytes_total'],
			'exclude_database' => ! empty( $state['options']['exclude_database'] ),
			'exclude_files'    => ! empty( $state['options']['exclude_files'] ),
		);
	}

	/**
	 * Format client-safe status payload for AJAX / CLI consumers.
	 *
	 * @param array $state Internal job state.
	 * @return array
	 */
	public static function format_response( array $state ) {
		$download_url = '';
		$final_size   = isset( $state['final_size'] ) ? (int) $state['final_size'] : 0;

		if ( ! empty( $state['done'] ) && ! empty( $state['filename'] ) ) {
			$download_url = WPBR_Backups::get_download_url( $state['filename'] );
		}

		return array(
			'job_id'         => $state['job_id'],
			'phase'          => $state['phase'],
			'progress'       => (int) $state['progress'],
			'message'        => $state['message'],
			'done'           => ! empty( $state['done'] ),
			'filename'       => $state['filename'],
			'size'           => $final_size,
			'size_formatted' => $final_size > 0 ? WPBR_Util::format_bytes( $final_size ) : '',
			'files_total'    => (int) $state['files_total'],
			'tables_total'   => count( $state['tables'] ),
			'rows_exported'  => (int) $state['rows_exported'],
			'download_url'   => $download_url,
		);
	}
}
