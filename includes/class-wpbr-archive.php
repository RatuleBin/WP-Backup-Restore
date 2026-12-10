<?php
/**
 * ZIP backup archive reader and writer with chunked operation support.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Archive
 */
class WPBR_Archive {

	/**
	 * File extensions that are already compressed; store without Deflate CPU overhead for much faster backups.
	 *
	 * @var string[]
	 */
	private static $precompressed_extensions = array(
		'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico',
		'mp4', 'm4v', 'mov', 'webm', 'avi', 'mkv',
		'mp3', 'ogg', 'flac', 'aac', 'm4a', 'wav',
		'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'wpress',
		'woff', 'woff2', 'pdf',
	);

	/**
	 * Check whether PHP ZipArchive is available; fall back to WordPress PclZip if needed.
	 *
	 * @return bool
	 */
	public static function has_ziparchive() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Add a batch of files from the newline-delimited JSON manifest into a ZIP archive.
	 *
	 * Closes and flushes ZipArchive cleanly at the end of every HTTP chunk so file descriptors
	 * and memory stay bounded even on 20 GB+ sites.
	 *
	 * @param string $zip_path      Absolute path to target `.zip` file.
	 * @param string $list_file     Absolute path to newline-delimited JSON file manifest.
	 * @param int    $byte_offset   Byte offset in $list_file to resume from.
	 * @param float  $time_budget   Seconds per HTTP step.
	 * @return array{done:bool,list_offset:int,files_added:int,bytes_added:int}|WP_Error
	 */
	public static function add_files_step( $zip_path, $list_file, $byte_offset, $time_budget = 7.0 ) {
		if ( ! is_file( $list_file ) ) {
			return array(
				'done'        => true,
				'list_offset' => 0,
				'files_added' => 0,
				'bytes_added' => 0,
			);
		}

		if ( ! self::has_ziparchive() ) {
			return self::add_files_step_pclzip( $zip_path, $list_file );
		}

		$list_size = (int) filesize( $list_file );
		if ( $byte_offset >= $list_size ) {
			return array(
				'done'        => true,
				'list_offset' => $list_size,
				'files_added' => 0,
				'bytes_added' => 0,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $list_file, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_list_open_failed', __( 'Could not read export file manifest.', 'wpbr' ) );
		}

		if ( $byte_offset > 0 ) {
			fseek( $fp, $byte_offset );
		}

		$zip   = new ZipArchive();
		$flags = file_exists( $zip_path ) ? 0 : ZipArchive::CREATE;
		$open  = $zip->open( $zip_path, $flags );
		if ( true !== $open ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return new WP_Error(
				'wpbr_zip_open_failed',
				sprintf(
					/* translators: %s: error code */
					__( 'Could not open ZIP archive for writing (code: %s).', 'wpbr' ),
					(string) $open
				)
			);
		}

		$start_time      = microtime( true );
		$files_added     = 0;
		$bytes_added     = 0;
		$batch_files     = 0;
		$batch_bytes     = 0;
		$max_batch_files = 250; // ZipArchive keeps file handles open until close(); flush before hitting OS ulimit -n!
		$max_batch_bytes = 64 * 1024 * 1024;
		$curr_offset     = $byte_offset;

		while ( ! feof( $fp ) ) {
			$line = fgets( $fp );
			if ( false === $line ) {
				break;
			}
			$curr_offset = (int) ftell( $fp );
			$line        = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$item = json_decode( $line, true );
			if ( ! is_array( $item ) || empty( $item['disk'] ) || empty( $item['rel'] ) ) {
				continue;
			}

			$disk_path = $item['disk'];
			$entry     = 'files/' . ltrim( $item['rel'], '/' );
			$fsize     = isset( $item['size'] ) ? (int) $item['size'] : 0;

			if ( ! is_file( $disk_path ) || ! is_readable( $disk_path ) ) {
				continue;
			}

			if ( $zip->addFile( $disk_path, $entry ) ) {
				$ext = strtolower( pathinfo( $disk_path, PATHINFO_EXTENSION ) );
				if ( method_exists( $zip, 'setCompressionName' ) && ( in_array( $ext, self::$precompressed_extensions, true ) || $fsize > 32 * 1024 * 1024 ) ) {
					$zip->setCompressionName( $entry, ZipArchive::CM_STORE );
				}

				++$files_added;
				++$batch_files;
				$bytes_added += $fsize;
				$batch_bytes += $fsize;
			}

			// Periodically close and reopen ZipArchive so open file descriptors never exceed ulimit.
			if ( $batch_files >= $max_batch_files || $batch_bytes >= $max_batch_bytes ) {
				if ( ! $zip->close() ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return new WP_Error( 'wpbr_zip_flush_failed', __( 'Failed while writing data to ZIP backup (check free disk space).', 'wpbr' ) );
				}
				$batch_files = 0;
				$batch_bytes = 0;

				if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
					$is_eof = feof( $fp ) || $curr_offset >= $list_size;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return array(
						'done'        => $is_eof,
						'list_offset' => $is_eof ? $list_size : $curr_offset,
						'files_added' => $files_added,
						'bytes_added' => $bytes_added,
					);
				}

				if ( true !== $zip->open( $zip_path, 0 ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return new WP_Error( 'wpbr_zip_reopen_failed', __( 'Could not reopen ZIP backup during batch flush.', 'wpbr' ) );
				}
			}

			if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
				break;
			}
		}

		$is_eof = feof( $fp ) || $curr_offset >= $list_size;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( ! $zip->close() ) {
			return new WP_Error( 'wpbr_zip_close_failed', __( 'Failed to finalize ZIP backup chunk (check free disk space).', 'wpbr' ) );
		}

		return array(
			'done'        => $is_eof,
			'list_offset' => $is_eof ? $list_size : $curr_offset,
			'files_added' => $files_added,
			'bytes_added' => $bytes_added,
		);
	}

	/**
	 * Add a single file or string payload to a ZIP archive (`manifest.json`, `database.sql`).
	 *
	 * @param string $zip_path   Path to `.zip` file.
	 * @param string $entry_name Entry path inside ZIP.
	 * @param string $disk_or_str Disk file path (when $is_file=true) or raw string content.
	 * @param bool   $is_file    Whether $disk_or_str is a file path on disk.
	 * @return true|WP_Error
	 */
	public static function add_single_entry( $zip_path, $entry_name, $disk_or_str, $is_file = true ) {
		if ( ! self::has_ziparchive() ) {
			return self::add_single_entry_pclzip( $zip_path, $entry_name, $disk_or_str, $is_file );
		}

		$zip   = new ZipArchive();
		$flags = file_exists( $zip_path ) ? 0 : ZipArchive::CREATE;
		if ( true !== $zip->open( $zip_path, $flags ) ) {
			return new WP_Error( 'wpbr_zip_open_failed', __( 'Unable to open ZIP archive.', 'wpbr' ) );
		}

		if ( $is_file ) {
			if ( ! is_file( $disk_or_str ) ) {
				$zip->close();
				return new WP_Error( 'wpbr_zip_src_missing', __( 'Source file missing while packaging backup.', 'wpbr' ) );
			}
			$ok = $zip->addFile( $disk_or_str, $entry_name );
			// Avoid trying to deflate huge multi-GB SQL files in RAM if PHP libzip struggles; deflate up to 256 MB, store above.
			if ( $ok && method_exists( $zip, 'setCompressionName' ) && filesize( $disk_or_str ) > 256 * 1024 * 1024 ) {
				$zip->setCompressionName( $entry_name, ZipArchive::CM_STORE );
			}
		} else {
			$ok = $zip->addFromString( $entry_name, (string) $disk_or_str );
		}

		if ( ! $ok || ! $zip->close() ) {
			return new WP_Error( 'wpbr_zip_write_failed', __( 'Failed writing entry to ZIP backup.', 'wpbr' ) );
		}

		return true;
	}

	/**
	 * Inspect a `.zip` backup archive without extracting the whole archive.
	 *
	 * Supports standard WPBR `.zip` backups (`manifest.json` + `database.sql` + `files/...`)
	 * as well as generic WordPress `.zip` archives that contain an `.sql` dump and `wp-content/`.
	 *
	 * @param string $zip_path Absolute path to `.zip` file.
	 * @return array|WP_Error Metadata array.
	 */
	public static function inspect_zip( $zip_path ) {
		if ( ! is_file( $zip_path ) || ! is_readable( $zip_path ) ) {
			return new WP_Error( 'wpbr_zip_not_found', __( 'Backup ZIP file does not exist or is not readable.', 'wpbr' ) );
		}

		if ( ! self::has_ziparchive() ) {
			return self::inspect_zip_pclzip( $zip_path );
		}

		$zip  = new ZipArchive();
		$open = $zip->open( $zip_path );
		if ( true !== $open ) {
			return new WP_Error( 'wpbr_invalid_zip', __( 'The selected file is not a valid ZIP archive.', 'wpbr' ) );
		}

		$num_files      = $zip->numFiles;
		$manifest       = array();
		$sql_entry      = '';
		$files_count    = 0;
		$uncompressed   = 0;
		$has_files_root = false;
		$has_wp_content = false;

		$manifest_raw = $zip->getFromName( 'manifest.json' );
		if ( false !== $manifest_raw ) {
			$decoded = json_decode( $manifest_raw, true );
			if ( is_array( $decoded ) ) {
				$manifest = $decoded;
			}
		}

		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
				continue;
			}
			$name = str_replace( '\\', '/', $stat['name'] );
			if ( WPBR_Util::ends_with( $name, '/' ) ) {
				continue;
			}

			// Ignore macOS Finder metadata files inside ZIPs.
			if ( WPBR_Util::starts_with( $name, '__MACOSX/' ) || '.DS_Store' === basename( $name ) ) {
				continue;
			}

			$uncompressed += isset( $stat['size'] ) ? (int) $stat['size'] : 0;

			if ( 'database.sql' === $name ) {
				$sql_entry = $name;
			} elseif ( '' === $sql_entry && WPBR_Util::ends_with( strtolower( $name ), '.sql' ) && substr_count( $name, '/' ) <= 2 ) {
				$sql_entry = $name;
			}

			if ( WPBR_Util::starts_with( $name, 'files/' ) ) {
				$has_files_root = true;
				++$files_count;
			} elseif ( WPBR_Util::starts_with( $name, 'wp-content/' ) ) {
				$has_wp_content = true;
				++$files_count;
			}
		}

		// Also support ZIP archives wrapped in a single top-level folder (e.g. `my-backup/wp-content/...`, `my-backup/database.sql`).
		$wrapper_prefix = '';
		if ( ! $has_files_root && ! $has_wp_content ) {
			for ( $i = 0; $i < $num_files; $i++ ) {
				$stat = $zip->statIndex( $i );
				if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
					continue;
				}
				$name = str_replace( '\\', '/', $stat['name'] );
				if ( WPBR_Util::starts_with( $name, '__MACOSX/' ) || WPBR_Util::ends_with( $name, '/' ) ) {
					continue;
				}
				if ( preg_match( '#^([^/]+)/(?:files/|wp-content/)#', $name, $m ) ) {
					$candidate_root = $m[1] . '/';
					if ( WPBR_Util::starts_with( $name, $candidate_root . 'files/' ) ) {
						$wrapper_prefix = $candidate_root . 'files/';
					} else {
						$wrapper_prefix = $candidate_root;
					}
					break;
				}
			}

			if ( '' !== $wrapper_prefix ) {
				for ( $i = 0; $i < $num_files; $i++ ) {
					$stat = $zip->statIndex( $i );
					if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
						continue;
					}
					$name = str_replace( '\\', '/', $stat['name'] );
					if ( WPBR_Util::ends_with( $name, '/' ) || $name === $sql_entry ) {
						continue;
					}
					if ( WPBR_Util::starts_with( $name, $wrapper_prefix ) ) {
						++$files_count;
					}
				}
			}
		}

		if ( empty( $manifest ) && '' !== $wrapper_prefix ) {
			$nested_manifest_path = rtrim( preg_replace( '#files/$#', '', $wrapper_prefix ), '/' ) . '/manifest.json';
			$nested_manifest_raw  = $zip->getFromName( $nested_manifest_path );
			if ( false !== $nested_manifest_raw ) {
				$decoded = json_decode( $nested_manifest_raw, true );
				if ( is_array( $decoded ) ) {
					$manifest = $decoded;
				}
			}
		}

		$zip->close();

		if ( '' === $sql_entry && ! $has_files_root && ! $has_wp_content && '' === $wrapper_prefix && empty( $manifest ) ) {
			return new WP_Error(
				'wpbr_unrecognized_zip',
				__( 'This ZIP archive does not appear to be a valid WordPress backup (missing manifest.json, database.sql, and WordPress files).', 'wpbr' )
			);
		}

		$resolved_prefix = $has_files_root ? 'files/' : $wrapper_prefix;

		return array(
			'format'            => 'zip',
			'archive_size'      => (int) filesize( $zip_path ),
			'uncompressed_size' => $uncompressed,
			'num_entries'       => $num_files,
			'files_count'       => $files_count,
			'sql_entry'         => $sql_entry,
			'files_prefix'      => $resolved_prefix,
			'manifest'          => $manifest,
		);
	}

	/**
	 * Extract `database.sql` from a `.zip` archive to a temporary disk file via streaming copy (constant memory).
	 *
	 * @param string $zip_path  Path to `.zip`.
	 * @param string $sql_entry Entry name inside `.zip` (e.g. `database.sql`).
	 * @param string $dest_file Destination path on disk.
	 * @return true|WP_Error
	 */
	public static function extract_single_entry_to_disk( $zip_path, $sql_entry, $dest_file ) {
		if ( '' === $sql_entry ) {
			return true;
		}

		wp_mkdir_p( dirname( $dest_file ) );

		if ( ! self::has_ziparchive() ) {
			return self::extract_single_entry_pclzip( $zip_path, $sql_entry, $dest_file );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'wpbr_zip_open_failed', __( 'Could not open ZIP archive for SQL extraction.', 'wpbr' ) );
		}

		$stream = $zip->getStream( $sql_entry );
		if ( ! $stream ) {
			$zip->close();
			return new WP_Error( 'wpbr_sql_stream_failed', __( 'Could not stream database.sql from ZIP archive.', 'wpbr' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $dest_file, 'wb' );
		if ( ! $out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream );
			$zip->close();
			return new WP_Error( 'wpbr_sql_dest_failed', __( 'Could not create temporary SQL file on disk.', 'wpbr' ) );
		}

		while ( ! feof( $stream ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $stream, 65536 );
			if ( false === $chunk ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $out, $chunk );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream );
		$zip->close();

		return true;
	}

	/**
	 * Extract WordPress site files from a `.zip` archive in resumable index-based chunks.
	 *
	 * @param string $zip_path     Path to `.zip`.
	 * @param int    $entry_index  Starting ZipArchive entry index.
	 * @param string $files_prefix Prefix inside archive (`files/` or `''`).
	 * @param string $skip_entry   Optional SQL entry name to skip.
	 * @param float  $time_budget  Seconds per step.
	 * @return array{done:bool,next_index:int,total_entries:int,restored_count:int}|WP_Error
	 */
	public static function extract_files_step( $zip_path, $entry_index, $files_prefix = 'files/', $skip_entry = 'database.sql', $time_budget = 7.0 ) {
		if ( ! self::has_ziparchive() ) {
			return self::extract_files_step_pclzip( $zip_path, $files_prefix, $skip_entry );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'wpbr_zip_open_failed', __( 'Could not open ZIP archive for file extraction.', 'wpbr' ) );
		}

		$total          = $zip->numFiles;
		$start_time     = microtime( true );
		$restored_count = 0;
		$idx            = max( 0, (int) $entry_index );

		while ( $idx < $total ) {
			$stat = $zip->statIndex( $idx );
			++$idx;

			if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
				continue;
			}

			$name = str_replace( '\\', '/', $stat['name'] );

			// Skip directories, macOS metadata, manifest, and database dump.
			if ( WPBR_Util::ends_with( $name, '/' ) || 'manifest.json' === basename( $name ) || $name === $skip_entry || WPBR_Util::starts_with( $name, '__MACOSX/' ) || '.DS_Store' === basename( $name ) ) {
				continue;
			}

			if ( '' !== $files_prefix ) {
				if ( ! WPBR_Util::starts_with( $name, $files_prefix ) ) {
					continue;
				}
				$rel_path = substr( $name, strlen( $files_prefix ) );
			} else {
				$rel_path = $name;
			}

			$dest = WPBR_FS::resolve_restore_destination( $rel_path, false );
			if ( false === $dest ) {
				continue;
			}

			$parent = dirname( $dest );
			if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
				$zip->close();
				return new WP_Error(
					'wpbr_zip_mkdir_failed',
					sprintf(
						/* translators: %s: directory path */
						__( 'Could not create directory while restoring files: %s (check file permissions).', 'wpbr' ),
						$parent
					)
				);
			}

			if ( is_file( $dest ) && ! is_writable( $dest ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged
				@chmod( $dest, 0644 );
				if ( ! is_writable( $dest ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
					@unlink( $dest );
				}
			}

			$in = $zip->getStream( $stat['name'] );
			if ( ! $in ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$out = @fopen( $dest, 'wb' );
			if ( ! $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in );
				$zip->close();
				return new WP_Error(
					'wpbr_zip_write_failed',
					sprintf(
						/* translators: %s: file path */
						__( 'Could not write restored file to disk: %s (check file permissions).', 'wpbr' ),
						$dest
					)
				);
			}

			while ( ! feof( $in ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$buf = fread( $in, 65536 );
				if ( false === $buf ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = fwrite( $out, $buf );
				if ( false === $written ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $in );
					$zip->close();
					return new WP_Error( 'wpbr_zip_disk_full', __( 'Disk write failed while extracting ZIP archive (disk may be full).', 'wpbr' ) );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );
			++$restored_count;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );

			if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
				break;
			}
		}

		$zip->close();

		return array(
			'done'           => $idx >= $total,
			'next_index'     => $idx,
			'total_entries'  => $total,
			'restored_count' => $restored_count,
		);
	}

	/**
	 * PclZip fallback when php-zip extension is unavailable on host.
	 *
	 * @param string $zip_path  Destination ZIP.
	 * @param string $list_file File list.
	 * @return array|WP_Error
	 */
	private static function add_files_step_pclzip( $zip_path, $list_file ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip_path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$lines       = file( $list_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$files_added = 0;
		$bytes_added = 0;
		$abspath     = WPBR_Util::normalize_path( ABSPATH );

		if ( is_array( $lines ) ) {
			$batch = array();
			foreach ( $lines as $line ) {
				$item = json_decode( $line, true );
				if ( is_array( $item ) && ! empty( $item['disk'] ) && is_file( $item['disk'] ) ) {
					$batch[]      = $item['disk'];
					$bytes_added += isset( $item['size'] ) ? (int) $item['size'] : 0;
					++$files_added;
				}
			}
			if ( ! empty( $batch ) ) {
				$res = $archive->add( $batch, PCLZIP_OPT_REMOVE_PATH, $abspath, PCLZIP_OPT_ADD_PATH, 'files' );
				if ( 0 === $res ) {
					return new WP_Error( 'wpbr_pclzip_error', $archive->errorInfo( true ) );
				}
			}
		}

		return array(
			'done'        => true,
			'list_offset' => (int) filesize( $list_file ),
			'files_added' => $files_added,
			'bytes_added' => $bytes_added,
		);
	}

	/**
	 * PclZip fallback for adding single entry.
	 *
	 * @param string $zip_path    ZIP path.
	 * @param string $entry_name  Entry name.
	 * @param string $disk_or_str Source file or content.
	 * @param bool   $is_file     True if disk file.
	 * @return true|WP_Error
	 */
	private static function add_single_entry_pclzip( $zip_path, $entry_name, $disk_or_str, $is_file ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive  = new PclZip( $zip_path );
		$temp_dir = WPBR_FS::get_tmp_dir() . '/pcl-' . wp_generate_password( 8, false, false );
		wp_mkdir_p( $temp_dir );
		$target = $temp_dir . '/' . basename( $entry_name );

		if ( $is_file ) {
			copy( $disk_or_str, $target );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $target, (string) $disk_or_str );
		}

		$res = $archive->add( array( $target ), PCLZIP_OPT_REMOVE_PATH, $temp_dir );
		WPBR_FS::delete_recursive( $temp_dir );

		if ( 0 === $res ) {
			return new WP_Error( 'wpbr_pclzip_single_error', $archive->errorInfo( true ) );
		}
		return true;
	}

	/**
	 * PclZip fallback for archive inspection.
	 *
	 * @param string $zip_path ZIP path.
	 * @return array|WP_Error
	 */
	private static function inspect_zip_pclzip( $zip_path ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip_path );
		$list    = $archive->listContent();
		if ( 0 === $list || ! is_array( $list ) ) {
			return new WP_Error( 'wpbr_invalid_zip', __( 'The selected file is not a valid ZIP archive.', 'wpbr' ) );
		}

		$manifest       = array();
		$sql_entry      = '';
		$files_count    = 0;
		$uncompressed   = 0;
		$has_files_root = false;
		$has_wp_content = false;
		$wrapper_prefix = '';

		foreach ( $list as $item ) {
			$name = str_replace( '\\', '/', $item['filename'] );
			if ( ! empty( $item['folder'] ) || WPBR_Util::ends_with( $name, '/' ) || WPBR_Util::starts_with( $name, '__MACOSX/' ) || '.DS_Store' === basename( $name ) ) {
				continue;
			}
			$uncompressed += isset( $item['size'] ) ? (int) $item['size'] : 0;
			if ( 'manifest.json' === $name ) {
				$extracted = $archive->extract( PCLZIP_OPT_BY_NAME, 'manifest.json', PCLZIP_OPT_EXTRACT_AS_STRING );
				if ( is_array( $extracted ) && ! empty( $extracted[0]['content'] ) ) {
					$decoded = json_decode( $extracted[0]['content'], true );
					if ( is_array( $decoded ) ) {
						$manifest = $decoded;
					}
				}
			} elseif ( 'database.sql' === $name ) {
				$sql_entry = $name;
			} elseif ( '' === $sql_entry && WPBR_Util::ends_with( strtolower( $name ), '.sql' ) && substr_count( $name, '/' ) <= 2 ) {
				$sql_entry = $name;
			}

			if ( WPBR_Util::starts_with( $name, 'files/' ) ) {
				$has_files_root = true;
				++$files_count;
			} elseif ( WPBR_Util::starts_with( $name, 'wp-content/' ) ) {
				$has_wp_content = true;
				++$files_count;
			}
		}

		if ( ! $has_files_root && ! $has_wp_content ) {
			foreach ( $list as $item ) {
				$name = str_replace( '\\', '/', $item['filename'] );
				if ( ! empty( $item['folder'] ) || WPBR_Util::starts_with( $name, '__MACOSX/' ) ) {
					continue;
				}
				if ( preg_match( '#^([^/]+)/(?:files/|wp-content/)#', $name, $m ) ) {
					$root           = $m[1] . '/';
					$wrapper_prefix = WPBR_Util::starts_with( $name, $root . 'files/' ) ? ( $root . 'files/' ) : $root;
					break;
				}
			}
			if ( '' !== $wrapper_prefix ) {
				foreach ( $list as $item ) {
					$name = str_replace( '\\', '/', $item['filename'] );
					if ( empty( $item['folder'] ) && $name !== $sql_entry && WPBR_Util::starts_with( $name, $wrapper_prefix ) ) {
						++$files_count;
					}
				}
			}
		}

		if ( '' === $sql_entry && ! $has_files_root && ! $has_wp_content && '' === $wrapper_prefix && empty( $manifest ) ) {
			return new WP_Error(
				'wpbr_unrecognized_zip',
				__( 'This ZIP archive does not appear to be a valid WordPress backup (missing manifest.json, database.sql, and WordPress files).', 'wpbr' )
			);
		}

		return array(
			'format'            => 'zip',
			'archive_size'      => (int) filesize( $zip_path ),
			'uncompressed_size' => $uncompressed,
			'num_entries'       => count( $list ),
			'files_count'       => $files_count,
			'sql_entry'         => $sql_entry,
			'files_prefix'      => $has_files_root ? 'files/' : $wrapper_prefix,
			'manifest'          => $manifest,
		);
	}

	/**
	 * PclZip fallback for extracting a single entry to disk.
	 *
	 * @param string $zip_path  ZIP path.
	 * @param string $sql_entry Entry name.
	 * @param string $dest_file Destination path.
	 * @return true|WP_Error
	 */
	private static function extract_single_entry_pclzip( $zip_path, $sql_entry, $dest_file ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip_path );
		$tmp_dir = dirname( $dest_file ) . '/sql-ext';
		wp_mkdir_p( $tmp_dir );
		$res = $archive->extract( PCLZIP_OPT_BY_NAME, $sql_entry, PCLZIP_OPT_PATH, $tmp_dir, PCLZIP_OPT_REMOVE_ALL_PATH );
		$src = $tmp_dir . '/' . basename( $sql_entry );
		if ( 0 === $res || ! is_file( $src ) ) {
			WPBR_FS::delete_recursive( $tmp_dir );
			return new WP_Error( 'wpbr_pclzip_sql_failed', __( 'Could not extract SQL dump from ZIP archive.', 'wpbr' ) );
		}
		rename( $src, $dest_file );
		WPBR_FS::delete_recursive( $tmp_dir );
		return true;
	}

	/**
	 * PclZip fallback for extracting site files.
	 *
	 * @param string $zip_path     ZIP path.
	 * @param string $files_prefix Prefix.
	 * @param string $skip_entry   Skipped SQL entry.
	 * @return array|WP_Error
	 */
	private static function extract_files_step_pclzip( $zip_path, $files_prefix, $skip_entry ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$archive = new PclZip( $zip_path );
		$list    = $archive->listContent();
		if ( ! is_array( $list ) ) {
			return new WP_Error( 'wpbr_pclzip_list_failed', __( 'Could not read ZIP archive entries.', 'wpbr' ) );
		}

		$restored = 0;
		foreach ( $list as $item ) {
			if ( ! empty( $item['folder'] ) ) {
				continue;
			}
			$name = str_replace( '\\', '/', $item['filename'] );
			if ( 'manifest.json' === $name || $name === $skip_entry || WPBR_Util::starts_with( $name, '__MACOSX/' ) || '.DS_Store' === basename( $name ) ) {
				continue;
			}
			if ( '' !== $files_prefix ) {
				if ( ! WPBR_Util::starts_with( $name, $files_prefix ) ) {
					continue;
				}
				$rel = substr( $name, strlen( $files_prefix ) );
			} else {
				$rel = $name;
			}
			$dest = WPBR_FS::resolve_restore_destination( $rel, false );
			if ( false === $dest ) {
				continue;
			}
			$extracted = $archive->extract( PCLZIP_OPT_BY_INDEX, array( $item['index'] ), PCLZIP_OPT_EXTRACT_AS_STRING );
			if ( is_array( $extracted ) && isset( $extracted[0]['content'] ) ) {
				wp_mkdir_p( dirname( $dest ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $dest, $extracted[0]['content'] );
				++$restored;
			}
		}

		return array(
			'done'           => true,
			'next_index'     => count( $list ),
			'total_entries'  => count( $list ),
			'restored_count' => $restored,
		);
	}
}
