<?php
/**
 * Filesystem utilities for WP Backup & Restore.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_FS
 */
class WPBR_FS {

	/**
	 * Backups directory folder name inside uploads.
	 */
	const BACKUP_DIR_NAME = 'wpbr-backups';

	/**
	 * Temporary work directory inside backups dir.
	 */
	const TMP_DIR_NAME = '.tmp';

	/**
	 * Get absolute path to backups directory (no trailing slash).
	 *
	 * @return string
	 */
	public static function get_backups_dir() {
		$uploads = wp_upload_dir( null, false );
		$base    = ! empty( $uploads['basedir'] ) ? $uploads['basedir'] : ( WP_CONTENT_DIR . '/uploads' );
		$dir     = WPBR_Util::normalize_path( $base ) . '/' . self::BACKUP_DIR_NAME;

		/**
		 * Filter the storage path for WPBR backups.
		 *
		 * @param string $dir Absolute directory path.
		 */
		return WPBR_Util::normalize_path( apply_filters( 'wpbr_backups_dir', $dir ) );
	}

	/**
	 * Get temporary job directory inside backups dir.
	 *
	 * @param string $job_id Optional job ID.
	 * @return string
	 */
	public static function get_tmp_dir( $job_id = '' ) {
		$base = self::get_backups_dir() . '/' . self::TMP_DIR_NAME;
		if ( '' !== $job_id ) {
			$clean = WPBR_Util::sanitize_job_id( $job_id );
			if ( $clean ) {
				return $base . '/job-' . $clean;
			}
		}
		return $base;
	}

	/**
	 * Ensure backups directory and tmp subdirectory exist and are writable.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure_backups_dir() {
		$dir = self::get_backups_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error(
				'wpbr_mkdir_failed',
				sprintf(
					/* translators: %s: directory path */
					__( 'Unable to create backup directory: %s', 'wpbr' ),
					$dir
				)
			);
		}

		$tmp = self::get_tmp_dir();
		if ( ! is_dir( $tmp ) && ! wp_mkdir_p( $tmp ) ) {
			return new WP_Error(
				'wpbr_mkdir_tmp_failed',
				sprintf(
					/* translators: %s: directory path */
					__( 'Unable to create temporary directory: %s', 'wpbr' ),
					$tmp
				)
			);
		}

		if ( ! wp_is_writable( $dir ) ) {
			return new WP_Error(
				'wpbr_dir_not_writable',
				sprintf(
					/* translators: %s: directory path */
					__( 'Backup directory is not writable: %s', 'wpbr' ),
					$dir
				)
			);
		}

		self::protect_backups_dir();
		return true;
	}

	/**
	 * Write .htaccess, web.config, and index.php into the backups directory to prevent direct HTTP access.
	 */
	public static function protect_backups_dir() {
		$dir = self::get_backups_dir();
		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			return;
		}

		$index_file = $dir . '/index.php';
		if ( ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}

		$htaccess_file = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			$rules  = "# Disable public access to WP Backup & Restore archives\n";
			$rules .= "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $htaccess_file, $rules );
		}

		$webconfig_file = $dir . '/web.config';
		if ( ! file_exists( $webconfig_file ) ) {
			$xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
			$xml .= "<configuration>\n\t<system.webServer>\n\t\t<authorization>\n";
			$xml .= "\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $webconfig_file, $xml );
		}

		$tmp_index = self::get_tmp_dir() . '/index.php';
		if ( is_dir( self::get_tmp_dir() ) && ! file_exists( $tmp_index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $tmp_index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Clean up stale temporary job directories older than $max_age seconds.
	 *
	 * @param int $max_age Age threshold in seconds (default 12 hours).
	 */
	public static function cleanup_stale_tmp( $max_age = 43200 ) {
		$tmp = self::get_tmp_dir();
		if ( ! is_dir( $tmp ) ) {
			return;
		}

		$entries = @scandir( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $entries ) ) {
			return;
		}

		$cutoff = time() - max( 600, (int) $max_age );
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || 'index.php' === $entry ) {
				continue;
			}
			$full  = $tmp . '/' . $entry;
			$mtime = @filemtime( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $mtime && $mtime < $cutoff ) {
				self::delete_recursive( $full );
			}
		}
	}

	/**
	 * Recursively delete a file or directory without following symlinks into external directories.
	 *
	 * @param string $target File or directory path.
	 * @return bool
	 */
	public static function delete_recursive( $target ) {
		if ( is_link( $target ) || is_file( $target ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			return @unlink( $target );
		}

		if ( ! is_dir( $target ) ) {
			return true;
		}

		$items = @scandir( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				self::delete_recursive( $target . '/' . $item );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
		return @rmdir( $target );
	}

	/**
	 * Enumerate WordPress site files for export and write relative paths to a newline-delimited manifest file.
	 *
	 * Uses a streaming file list on disk instead of storing tens of thousands of paths in wp_options.
	 *
	 * @param string $list_file Absolute path to output file list.
	 * @param array  $options   Export exclusion options.
	 * @return array{count:int,total_bytes:int}|WP_Error
	 */
	public static function build_export_file_list( $list_file, array $options = array() ) {
		$abspath     = WPBR_Util::normalize_path( ABSPATH );
		$content_dir = WPBR_Util::normalize_path( WP_CONTENT_DIR );
		$backups_dir = self::get_backups_dir();

		$uploads     = wp_upload_dir( null, false );
		$uploads_dir = ! empty( $uploads['basedir'] ) ? WPBR_Util::normalize_path( $uploads['basedir'] ) : $content_dir . '/uploads';
		$plugins_dir = WPBR_Util::normalize_path( WP_PLUGIN_DIR );
		$mu_dir      = defined( 'WPMU_PLUGIN_DIR' ) ? WPBR_Util::normalize_path( WPMU_PLUGIN_DIR ) : $content_dir . '/mu-plugins';
		$themes_dir  = WPBR_Util::normalize_path( get_theme_root() );

		// Build list of excluded absolute directory prefixes and file paths.
		$exclude_dirs = array(
			$backups_dir,
			$content_dir . '/ai1wm-backups',
			$content_dir . '/updraft',
			$content_dir . '/backups-dup-lite',
			$content_dir . '/backups-dup-pro',
		);

		if ( ! empty( $options['exclude_media'] ) ) {
			$exclude_dirs[] = $uploads_dir;
		}
		if ( ! empty( $options['exclude_themes'] ) ) {
			$exclude_dirs[] = $themes_dir;
		}
		if ( ! empty( $options['exclude_plugins'] ) ) {
			$exclude_dirs[] = $plugins_dir;
		}
		if ( ! empty( $options['exclude_mu_plugins'] ) ) {
			$exclude_dirs[] = $mu_dir;
		}
		if ( ! empty( $options['exclude_cache'] ) ) {
			$exclude_dirs[] = $content_dir . '/cache';
			$exclude_dirs[] = $content_dir . '/et-cache';
			$exclude_dirs[] = $content_dir . '/litespeed';
			$exclude_dirs[] = $content_dir . '/w3tc-config';
		}

		// Inactive themes exclusion.
		if ( ! empty( $options['exclude_inactive_themes'] ) && empty( $options['exclude_themes'] ) && function_exists( 'wp_get_themes' ) ) {
			$active_stylesheet = get_stylesheet();
			$active_template   = get_template();
			$all_themes        = wp_get_themes();
			foreach ( $all_themes as $slug => $theme_obj ) {
				if ( $slug !== $active_stylesheet && $slug !== $active_template ) {
					$exclude_dirs[] = WPBR_Util::normalize_path( $theme_obj->get_stylesheet_directory() );
				}
			}
		}

		// Inactive plugins exclusion.
		$exclude_files = array(
			$abspath . '/wp-config.php',
			dirname( $abspath ) . '/wp-config.php',
			$content_dir . '/debug.log',
		);

		if ( ! empty( $options['exclude_inactive_plugins'] ) && empty( $options['exclude_plugins'] ) ) {
			if ( ! function_exists( 'get_plugins' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'get_plugins' ) ) {
				$all_plugins    = get_plugins();
				$active_plugins = (array) get_option( 'active_plugins', array() );
				if ( is_multisite() ) {
					$network_active = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
					$active_plugins = array_merge( $active_plugins, $network_active );
				}
				// Always keep WP Backup & Restore itself active in the backup.
				$active_plugins[] = WPBR_PLUGIN_BASENAME;

				foreach ( array_keys( $all_plugins ) as $plugin_file ) {
					if ( in_array( $plugin_file, $active_plugins, true ) ) {
						continue;
					}
					if ( false !== strpos( $plugin_file, '/' ) ) {
						$exclude_dirs[] = $plugins_dir . '/' . dirname( $plugin_file );
					} else {
						$exclude_files[] = $plugins_dir . '/' . $plugin_file;
					}
				}
			}
		}

		// Custom excluded paths (relative to ABSPATH or wp-content).
		$custom_patterns = array();
		if ( ! empty( $options['exclude_paths'] ) && is_array( $options['exclude_paths'] ) ) {
			foreach ( $options['exclude_paths'] as $raw_pattern ) {
				$pattern = trim( str_replace( '\\', '/', (string) $raw_pattern ) );
				$pattern = trim( $pattern, '/' );
				if ( '' !== $pattern ) {
					$custom_patterns[] = $pattern;
				}
			}
		}

		$exclude_dirs  = array_values( array_unique( array_map( array( 'WPBR_Util', 'normalize_path' ), $exclude_dirs ) ) );
		$exclude_files = array_values( array_unique( array_map( array( 'WPBR_Util', 'normalize_path' ), $exclude_files ) ) );

		// Ensure parent dir of list_file exists.
		wp_mkdir_p( dirname( $list_file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $list_file, 'wb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_filelist_open_failed', __( 'Could not create export file manifest.', 'wpbr' ) );
		}

		$count       = 0;
		$total_bytes = 0;
		$visited     = array();

		// Scan ABSPATH (and WP_CONTENT_DIR separately if located outside ABSPATH).
		$roots = array(
			array(
				'disk_root'   => $abspath,
				'archive_rel' => '',
			),
		);

		if ( ! WPBR_Util::starts_with( $content_dir . '/', $abspath . '/' ) && $content_dir !== $abspath ) {
			$roots[] = array(
				'disk_root'   => $content_dir,
				'archive_rel' => 'wp-content',
			);
		}

		$skip_basenames = array( '.DS_Store', 'Thumbs.db', '.git', '.svn', '.hg', 'node_modules' );

		foreach ( $roots as $root_spec ) {
			$stack = array(
				array(
					'disk' => $root_spec['disk_root'],
					'rel'  => $root_spec['archive_rel'],
				),
			);

			while ( ! empty( $stack ) ) {
				$current   = array_pop( $stack );
				$curr_disk = $current['disk'];
				$curr_rel  = $current['rel'];

				$real = @realpath( $curr_disk ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $real || isset( $visited[ $real ] ) ) {
					continue;
				}
				$visited[ $real ] = true;

				$entries = @scandir( $curr_disk ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! is_array( $entries ) ) {
					continue;
				}

				foreach ( $entries as $entry ) {
					if ( '.' === $entry || '..' === $entry ) {
						continue;
					}
					if ( in_array( $entry, $skip_basenames, true ) ) {
						continue;
					}

					$full_path = $curr_disk . '/' . $entry;
					$rel_path  = '' !== $curr_rel ? ( $curr_rel . '/' . $entry ) : $entry;

					// Never follow symlinks during export to prevent infinite recursion or leaking files outside WP.
					if ( is_link( $full_path ) ) {
						continue;
					}

					// Check custom pattern exclusions against relative path.
					if ( ! empty( $custom_patterns ) && self::matches_custom_exclusion( $rel_path, $custom_patterns ) ) {
						continue;
					}

					if ( is_dir( $full_path ) ) {
						if ( self::is_excluded_dir( $full_path, $exclude_dirs ) ) {
							continue;
						}
						$stack[] = array(
							'disk' => $full_path,
							'rel'  => $rel_path,
						);
					} elseif ( is_file( $full_path ) && is_readable( $full_path ) ) {
						if ( in_array( $full_path, $exclude_files, true ) ) {
							continue;
						}
						// Exclude root .htaccess / user.ini / php.ini if they hold host-specific PHP handlers?
						// Keep .htaccess inside subdirectories, skip root wp-config-sample if needed (actually safe to keep).
						$size = @filesize( $full_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						if ( false === $size ) {
							continue;
						}

						$record = wp_json_encode(
							array(
								'disk' => $full_path,
								'rel'  => $rel_path,
								'size' => (int) $size,
							)
						);
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						fwrite( $fp, $record . "\n" );
						++$count;
						$total_bytes += (int) $size;
					}
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'count'       => $count,
			'total_bytes' => $total_bytes,
		);
	}

	/**
	 * Check whether $dir matches or is inside any directory in $exclude_dirs.
	 *
	 * @param string $dir          Normalized path.
	 * @param array  $exclude_dirs Excluded directory paths.
	 * @return bool
	 */
	private static function is_excluded_dir( $dir, array $exclude_dirs ) {
		foreach ( $exclude_dirs as $excluded ) {
			if ( '' === $excluded ) {
				continue;
			}
			if ( $dir === $excluded || WPBR_Util::starts_with( $dir . '/', $excluded . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if a relative path matches any user-supplied exclusion rule.
	 *
	 * Supports exact prefixes (`wp-content/uploads/2020`), basenames (`*.log`), or wildcards.
	 *
	 * @param string $rel_path Relative path from WP root.
	 * @param array  $patterns Exclusion patterns.
	 * @return bool
	 */
	public static function matches_custom_exclusion( $rel_path, array $patterns ) {
		$basename = basename( $rel_path );
		foreach ( $patterns as $pattern ) {
			if ( false !== strpos( $pattern, '*' ) || false !== strpos( $pattern, '?' ) ) {
				if ( fnmatch( $pattern, $rel_path ) || fnmatch( $pattern, $basename ) ) {
					return true;
				}
				continue;
			}
			if ( $rel_path === $pattern || WPBR_Util::starts_with( $rel_path, $pattern . '/' ) ) {
				return true;
			}
			// Also match relative to wp-content/ if user omitted `wp-content/`.
			$wp_content_prefixed = 'wp-content/' . $pattern;
			if ( $rel_path === $wp_content_prefixed || WPBR_Util::starts_with( $rel_path, $wp_content_prefixed . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a destination path on disk when restoring a relative archive file path.
	 *
	 * Returns false for forbidden files (wp-config.php, backups directory, plugin itself if locked, etc.).
	 *
	 * @param string $archive_rel_path Relative path inside `files/` (or `.wpress` wp-content root).
	 * @param bool   $from_wp_content  True if $archive_rel_path is relative to WP_CONTENT_DIR (`.wpress` archives).
	 * @return string|false Absolute destination path or false if skipped/protected.
	 */
	public static function resolve_restore_destination( $archive_rel_path, $from_wp_content = false ) {
		$clean = WPBR_Util::sanitize_relative_path( $archive_rel_path );
		if ( false === $clean ) {
			return false;
		}

		$lower = strtolower( $clean );

		// Never overwrite wp-config.php, server configs at root, or backup storage folders.
		$protected_exact = array(
			'wp-config.php',
			'.htaccess',
			'.user.ini',
			'php.ini',
			'web.config',
		);
		if ( ! $from_wp_content && in_array( $lower, $protected_exact, true ) ) {
			return false;
		}

		// Skip mu-plugins host platform drop-ins or our own running plugin files during live restore
		// so active AJAX restore requests never fail mid-flight due to half-overwritten class files.
		$self_plugin_dir = basename( dirname( WPBR_PLUGIN_FILE ) );
		if ( $from_wp_content ) {
			// Normalize if a `.wpress` entry accidentally includes a leading `wp-content/` prefix.
			$wp_content_rel = WPBR_Util::starts_with( $clean, 'wp-content/' )
				? substr( $clean, strlen( 'wp-content/' ) )
				: $clean;
		} elseif ( WPBR_Util::starts_with( $clean, 'wp-content/' ) ) {
			$wp_content_rel = substr( $clean, strlen( 'wp-content/' ) );
		} else {
			$wp_content_rel = '';
		}

		if ( '' !== $wp_content_rel ) {
			// Do not overwrite wpbr-backups directory or running wp-backup-restore plugin code.
			if (
				WPBR_Util::starts_with( $wp_content_rel, 'uploads/' . self::BACKUP_DIR_NAME . '/' ) ||
				'uploads/' . self::BACKUP_DIR_NAME === $wp_content_rel ||
				WPBR_Util::starts_with( $wp_content_rel, 'plugins/' . $self_plugin_dir . '/' ) ||
				'plugins/' . $self_plugin_dir === $wp_content_rel
			) {
				return false;
			}

			// Do not overwrite host-managed drop-in cache/db loaders (`object-cache.php`, `db.php`, `advanced-cache.php`)
			// from another server's Redis/Memcached/WPEngine setup, which would fatal-error the destination site!
			$dropins = array( 'object-cache.php', 'db.php', 'advanced-cache.php', 'sunrise.php' );
			if ( in_array( strtolower( $wp_content_rel ), $dropins, true ) ) {
				return false;
			}

			// Route `plugins/...` and `mu-plugins/...` to `WP_PLUGIN_DIR` / `WPMU_PLUGIN_DIR` when customized,
			// and route `uploads/...` to the active WordPress uploads basedir!
			if ( WPBR_Util::starts_with( $wp_content_rel, 'plugins/' ) && defined( 'WP_PLUGIN_DIR' ) ) {
				$dest = WPBR_Util::normalize_path( WP_PLUGIN_DIR ) . '/' . substr( $wp_content_rel, strlen( 'plugins/' ) );
			} elseif ( WPBR_Util::starts_with( $wp_content_rel, 'mu-plugins/' ) && defined( 'WPMU_PLUGIN_DIR' ) ) {
				$dest = WPBR_Util::normalize_path( WPMU_PLUGIN_DIR ) . '/' . substr( $wp_content_rel, strlen( 'mu-plugins/' ) );
			} elseif ( WPBR_Util::starts_with( $wp_content_rel, 'uploads/' ) && function_exists( 'wp_upload_dir' ) ) {
				$up_dir = wp_upload_dir( null, false );
				$base   = ! empty( $up_dir['basedir'] ) ? WPBR_Util::normalize_path( $up_dir['basedir'] ) : ( WPBR_Util::normalize_path( WP_CONTENT_DIR ) . '/uploads' );
				$dest   = $base . '/' . substr( $wp_content_rel, strlen( 'uploads/' ) );
			} else {
				$dest = WPBR_Util::normalize_path( WP_CONTENT_DIR ) . '/' . $wp_content_rel;
			}
		} else {
			$dest = WPBR_Util::normalize_path( ABSPATH ) . '/' . $clean;
		}

		// Double-check destination is not inside backups dir.
		$backups_dir = self::get_backups_dir();
		if ( $dest === $backups_dir || WPBR_Util::starts_with( $dest . '/', $backups_dir . '/' ) ) {
			return false;
		}

		return $dest;
	}

	/**
	 * Estimate free disk space in bytes on the backups volume (null if unavailable).
	 *
	 * @return float|null
	 */
	public static function get_free_disk_space() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$dir = self::get_backups_dir();
		if ( ! is_dir( $dir ) ) {
			$dir = WP_CONTENT_DIR;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$free = @disk_free_space( $dir );
		if ( false === $free || $free < 0 ) {
			return null;
		}
		return (float) $free;
	}
}
