<?php
/**
 * Multi-step chunked site importer and `.zip` / `.wpress` migrator.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Importer
 */
class WPBR_Importer {

	/**
	 * Initialize a chunked upload session for a `.zip` or `.wpress` backup file.
	 *
	 * @param string $original_name Original filename from browser.
	 * @param int    $total_size    Total file size in bytes.
	 * @param bool   $store_only    True when uploading directly to Backups manager without starting restore.
	 * @return array|WP_Error
	 */
	public static function init_upload( $original_name, $total_size, $store_only = false ) {
		$dir_ok = WPBR_FS::ensure_backups_dir();
		if ( is_wp_error( $dir_ok ) ) {
			return $dir_ok;
		}

		$clean_name = WPBR_Util::sanitize_backup_filename_for_storage( $original_name );
		if ( false === $clean_name ) {
			return new WP_Error(
				'wpbr_invalid_extension',
				__( 'Unsupported file format. Please select a .zip or .wpress backup file.', 'wpbr' )
			);
		}

		$total_size = max( 0, (int) $total_size );
		$free_space = WPBR_FS::get_free_disk_space();
		if ( null !== $free_space && $total_size > 0 && $free_space < ( $total_size * 1.1 ) ) {
			return new WP_Error(
				'wpbr_insufficient_disk',
				sprintf(
					/* translators: 1: required space, 2: available space */
					__( 'Not enough disk space for upload. Backup requires %1$s, available free space is %2$s.', 'wpbr' ),
					WPBR_Util::format_bytes( $total_size ),
					WPBR_Util::format_bytes( $free_space )
				)
			);
		}

		$upload_id = WPBR_Util::generate_job_id();
		$work_dir  = WPBR_FS::get_tmp_dir( $upload_id );
		if ( ! wp_mkdir_p( $work_dir ) ) {
			return new WP_Error( 'wpbr_upload_dir_failed', __( 'Could not create temporary upload directory.', 'wpbr' ) );
		}

		// Deduplicate destination filename inside backups directory if it already exists.
		$final_name = self::unique_backup_filename( $clean_name );
		$part_path  = $work_dir . '/upload.part';

		// Create empty part file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $part_path, '' ) ) {
			return new WP_Error( 'wpbr_part_create_failed', __( 'Could not initialize upload stream file.', 'wpbr' ) );
		}

		$state = array(
			'job_id'        => $upload_id,
			'type'          => 'upload',
			'filename'      => $final_name,
			'original_name' => $clean_name,
			'total_size'    => $total_size,
			'received'      => 0,
			'part_path'     => $part_path,
			'work_dir'      => $work_dir,
			'store_only'    => (bool) $store_only,
			'started_at'    => time(),
		);

		WPBR_Util::save_job( $upload_id, $state );

		return array(
			'upload_id'  => $upload_id,
			'filename'   => $final_name,
			'chunk_size' => WPBR_Util::get_optimal_chunk_size(),
		);
	}

	/**
	 * Append a single binary chunk to an in-progress chunked upload.
	 *
	 * @param string $upload_id   Upload session ID.
	 * @param string $tmp_chunk   Path to PHP `$_FILES['chunk']['tmp_name']`.
	 * @param int    $offset      Expected byte offset for idempotent retry safety.
	 * @return array|WP_Error
	 */
	public static function receive_upload_chunk( $upload_id, $tmp_chunk, $offset ) {
		WPBR_Util::prepare_execution_environment();

		$state = WPBR_Util::get_job( $upload_id );
		if ( ! $state || 'upload' !== $state['type'] ) {
			return new WP_Error( 'wpbr_invalid_upload', __( 'Upload session expired or not found.', 'wpbr' ) );
		}

		if ( ! is_file( $state['part_path'] ) ) {
			return new WP_Error( 'wpbr_missing_part', __( 'Temporary upload file was removed unexpectedly.', 'wpbr' ) );
		}

		clearstatcache( true, $state['part_path'] );
		$current_size = (int) filesize( $state['part_path'] );
		$offset       = max( 0, (int) $offset );

		// Support safe client chunk retries: if client retries an already-written offset, truncate back to $offset.
		if ( $offset < $current_size ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$trunc = @fopen( $state['part_path'], 'r+b' );
			if ( $trunc ) {
				ftruncate( $trunc, $offset );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $trunc );
				$current_size = $offset;
			}
		} elseif ( $offset > $current_size ) {
			return new WP_Error(
				'wpbr_chunk_offset_mismatch',
				sprintf(
					/* translators: 1: expected offset, 2: received offset */
					__( 'Upload chunk out of order (expected %1$d, got %2$d).', 'wpbr' ),
					$current_size,
					$offset
				)
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$in = @fopen( $tmp_chunk, 'rb' );
		if ( ! $in ) {
			return new WP_Error( 'wpbr_chunk_read_failed', __( 'Could not read uploaded chunk data.', 'wpbr' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $state['part_path'], 'ab' );
		if ( ! $out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
			return new WP_Error( 'wpbr_chunk_write_failed', __( 'Could not write uploaded chunk to disk.', 'wpbr' ) );
		}

		$written = 0;
		while ( ! feof( $in ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buf = fread( $in, 65536 );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$w = fwrite( $out, $buf );
			if ( false === $w ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $in );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				return new WP_Error( 'wpbr_disk_full', __( 'Failed writing upload chunk (disk may be full).', 'wpbr' ) );
			}
			$written += $w;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );

		$received          = $current_size + $written;
		$state['received'] = $received;

		$complete = ( $state['total_size'] > 0 && $received >= $state['total_size'] ) || ( 0 === $state['total_size'] );

		if ( ! $complete ) {
			WPBR_Util::save_job( $upload_id, $state );
			$pct = $state['total_size'] > 0 ? min( 99, (int) round( ( $received / $state['total_size'] ) * 100 ) ) : 50;
			return array(
				'done'     => false,
				'received' => $received,
				'progress' => $pct,
			);
		}

		// Finalize upload: move `.part` into `wpbr-backups/` directory.
		$dest_path = WPBR_FS::get_backups_dir() . '/' . $state['filename'];
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$moved = @rename( $state['part_path'], $dest_path );
		if ( ! $moved ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$moved = @copy( $state['part_path'], $dest_path );
			if ( $moved ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $state['part_path'] );
			}
		}

		WPBR_FS::delete_recursive( $state['work_dir'] );
		WPBR_Util::delete_job( $upload_id );

		if ( ! $moved || ! is_file( $dest_path ) ) {
			return new WP_Error( 'wpbr_upload_finalize_failed', __( 'Failed moving uploaded backup into backups folder.', 'wpbr' ) );
		}

		if ( ! empty( $state['store_only'] ) ) {
			$info = WPBR_Backups::inspect_backup_item( $dest_path );
			return array(
				'done'     => true,
				'received' => $received,
				'progress' => 100,
				'backup'   => $info,
			);
		}

		// Prepare import preflight inspection immediately so user sees source URL, size, WP version, etc.
		$preflight = self::prepare_from_path( $dest_path );
		if ( is_wp_error( $preflight ) ) {
			// Remove invalid uploaded file so broken uploads don't clutter Backups tab.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $dest_path );
			return $preflight;
		}

		return array(
			'done'      => true,
			'received'  => $received,
			'progress'  => 100,
			'preflight' => $preflight,
		);
	}

	/**
	 * Cancel an active chunked upload and clean up partial files.
	 *
	 * @param string $upload_id Upload ID.
	 * @return bool
	 */
	public static function cancel_upload( $upload_id ) {
		$state = WPBR_Util::get_job( $upload_id );
		if ( $state && ! empty( $state['work_dir'] ) ) {
			WPBR_FS::delete_recursive( $state['work_dir'] );
		}
		return WPBR_Util::delete_job( $upload_id );
	}

	/**
	 * Validate a server path provided by an admin for FTP/SFTP unlimited restore.
	 *
	 * Restricts path to existing `.zip` or `.wpress` files within readable server directories
	 * (supports absolute paths or paths relative to `ABSPATH` / `WP_CONTENT_DIR`).
	 *
	 * @param string $raw_path Server path entered by user.
	 * @return string|WP_Error Resolved absolute path.
	 */
	public static function resolve_server_backup_path( $raw_path ) {
		$raw_path = trim( (string) $raw_path );
		if ( '' === $raw_path || false !== strpos( $raw_path, "\0" ) ) {
			return new WP_Error( 'wpbr_empty_path', __( 'Please enter a backup file path on the server.', 'wpbr' ) );
		}

		// Block remote stream wrappers (`phar://`, `http://`, `ftp://`, etc.) to prevent SSRF / phar deserialization!
		if ( preg_match( '#^[a-zA-Z0-9+.-]+://#', $raw_path ) ) {
			return new WP_Error( 'wpbr_stream_disallowed', __( 'Stream URLs are not allowed. Provide a local server filesystem path.', 'wpbr' ) );
		}

		$candidates = array(
			$raw_path,
			ABSPATH . ltrim( $raw_path, '/\\' ),
			WP_CONTENT_DIR . '/' . ltrim( $raw_path, '/\\' ),
			WPBR_FS::get_backups_dir() . '/' . basename( $raw_path ),
		);

		$found = '';
		foreach ( $candidates as $candidate ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$real = @realpath( $candidate );
			if ( false !== $real && is_file( $real ) && is_readable( $real ) ) {
				$found = WPBR_Util::normalize_path( $real );
				break;
			}
		}

		if ( '' === $found ) {
			return new WP_Error(
				'wpbr_server_file_not_found',
				__( 'Backup file was not found or is not readable at the specified server path.', 'wpbr' )
			);
		}

		$lower = strtolower( $found );
		if ( ! WPBR_Util::ends_with( $lower, '.zip' ) && ! WPBR_Util::ends_with( $lower, '.wpress' ) ) {
			return new WP_Error( 'wpbr_invalid_server_ext', __( 'Server file must end with .zip or .wpress.', 'wpbr' ) );
		}

		return $found;
	}

	/**
	 * Download and inspect a publicly shared Google Drive backup.
	 * Accepts standard drive.google.com/file/d/{id}/view and open?id={id} links only.
	 *
	 * @param string $share_url Public Google Drive share URL.
	 * @return array|WP_Error Preflight summary.
	 */
	public static function prepare_from_google_drive_url( $share_url ) {
		$share_url = trim( (string) $share_url );
		$parts    = wp_parse_url( $share_url );
		$host     = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( ! in_array( $host, array( 'drive.google.com', 'docs.google.com' ), true ) || ( isset( $parts['scheme'] ) && 'https' !== strtolower( $parts['scheme'] ) ) ) {
			return new WP_Error( 'wpbr_invalid_drive_link', __( 'Enter an HTTPS Google Drive share link (drive.google.com or docs.google.com).', 'wpbr' ) );
		}

		$file_id = '';
		if ( ! empty( $parts['path'] ) && preg_match( '#/file/d/([A-Za-z0-9_-]+)#', $parts['path'], $match ) ) {
			$file_id = $match[1];
		} elseif ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			if ( ! empty( $query['id'] ) && preg_match( '/^[A-Za-z0-9_-]+$/', $query['id'] ) ) {
				$file_id = $query['id'];
			}
		}
		if ( '' === $file_id ) {
			return new WP_Error( 'wpbr_invalid_drive_link', __( 'Could not find a file ID in that Google Drive link. Use a file share link, not a folder link.', 'wpbr' ) );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$download_url = 'https://drive.google.com/uc?export=download&id=' . rawurlencode( $file_id );
		$tmp_path     = download_url( $download_url, 300 );
		if ( is_wp_error( $tmp_path ) ) {
			return new WP_Error( 'wpbr_drive_download_failed', sprintf( __( 'Could not download this Google Drive file: %s. Make sure sharing is set to “Anyone with the link”.', 'wpbr' ), $tmp_path->get_error_message() ) );
		}

		$size = filesize( $tmp_path );
		if ( false === $size || $size < 4 ) {
			wp_delete_file( $tmp_path );
			return new WP_Error( 'wpbr_drive_empty', __( 'Google Drive returned an empty file. Check that the link is public and points directly to a .zip or .wpress backup.', 'wpbr' ) );
		}
		$dir_ok = WPBR_FS::ensure_backups_dir();
		if ( is_wp_error( $dir_ok ) ) {
			wp_delete_file( $tmp_path );
			return $dir_ok;
		}
		$filename = 'google-drive-backup-' . gmdate( 'Ymd-His' ) . '.zip';
		$dest     = WPBR_FS::get_backups_dir() . '/' . $filename;
		if ( ! @rename( $tmp_path, $dest ) ) {
			wp_delete_file( $tmp_path );
			return new WP_Error( 'wpbr_drive_save_failed', __( 'Could not save the downloaded backup in the protected backups folder.', 'wpbr' ) );
		}

		// Detect archive format from content; Google Drive share links do not preserve the original filename.
		$fp  = fopen( $dest, 'rb' );
		$head = $fp ? fread( $fp, 8 ) : '';
		if ( $fp ) {
			fclose( $fp );
		}
		if ( "PK\003\004" !== substr( $head, 0, 4 ) ) {
			// Non-ZIP payloads are inspected as .wpress; the archive inspector performs strict format validation.
			$new_dest = substr( $dest, 0, -4 ) . '.wpress';
			$filename = substr( $filename, 0, -4 ) . '.wpress';
			if ( ! @rename( $dest, $new_dest ) ) {
				wp_delete_file( $dest );
				return new WP_Error( 'wpbr_drive_save_failed', __( 'Could not finalize the downloaded backup file.', 'wpbr' ) );
			}
			$dest = $new_dest;
		}

		$result = self::prepare_from_path( $dest );
		if ( is_wp_error( $result ) ) {
			wp_delete_file( $dest );
			return $result;
		}
		return $result;
	}

	/**
	 * Inspect a `.zip` or `.wpress` archive on disk and create a `preflight` restore job waiting for user confirmation.
	 *
	 * @param string $archive_path Absolute path to `.zip` or `.wpress` file.
	 * @return array|WP_Error Preflight summary for UI confirmation or CLI execution.
	 */
	public static function prepare_from_path( $archive_path ) {
		$dir_ok = WPBR_FS::ensure_backups_dir();
		if ( is_wp_error( $dir_ok ) ) {
			return $dir_ok;
		}

		$archive_path = WPBR_Util::normalize_path( $archive_path );
		if ( ! is_file( $archive_path ) || ! is_readable( $archive_path ) ) {
			return new WP_Error( 'wpbr_backup_missing', __( 'Selected backup file does not exist or cannot be read.', 'wpbr' ) );
		}

		$is_wpress = WPBR_Util::ends_with( strtolower( $archive_path ), '.wpress' );
		$info      = $is_wpress
			? WPBR_Wpress::inspect( $archive_path )
			: WPBR_Archive::inspect_zip( $archive_path );

		if ( is_wp_error( $info ) ) {
			return $info;
		}

		$job_id   = WPBR_Util::generate_job_id();
		$work_dir = WPBR_FS::get_tmp_dir( $job_id );
		wp_mkdir_p( $work_dir );

		$manifest    = isset( $info['manifest'] ) && is_array( $info['manifest'] ) ? $info['manifest'] : array();
		$source_site = isset( $manifest['site_url'] ) ? (string) $manifest['site_url'] : '';
		$source_home = isset( $manifest['home_url'] ) ? (string) $manifest['home_url'] : $source_site;
		$source_pref = isset( $manifest['table_prefix'] ) ? (string) $manifest['table_prefix'] : '';
		$source_path = isset( $manifest['abspath'] ) ? (string) $manifest['abspath'] : '';

		$current_user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$current_user_obj = $current_user_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $current_user_id ) : false;
		$current_login    = ( $current_user_obj && ! empty( $current_user_obj->user_login ) ) ? (string) $current_user_obj->user_login : '';
		$current_email    = ( $current_user_obj && ! empty( $current_user_obj->user_email ) ) ? (string) $current_user_obj->user_email : '';
		$current_pass     = ( $current_user_obj && ! empty( $current_user_obj->user_pass ) ) ? (string) $current_user_obj->user_pass : '';

		$state = array(
			'job_id'          => $job_id,
			'type'            => 'import',
			'phase'           => 'awaiting_confirm',
			'progress'        => 0,
			'message'         => __( 'Backup verified and ready to restore.', 'wpbr' ),
			'archive_path'    => $archive_path,
			'filename'        => basename( $archive_path ),
			'format'          => $info['format'],
			'archive_size'    => (int) $info['archive_size'],
			'uncompressed'    => (int) $info['uncompressed_size'],
			'num_entries'     => (int) $info['num_entries'],
			'files_count'     => (int) $info['files_count'],
			'sql_entry'        => isset( $info['sql_entry'] ) ? (string) $info['sql_entry'] : '',
			'sql_offset_arc'   => isset( $info['sql_offset'] ) ? (int) $info['sql_offset'] : -1,
			'sql_size_arc'     => isset( $info['sql_size'] ) ? (int) $info['sql_size'] : 0,
			'files_prefix'     => isset( $info['files_prefix'] ) ? (string) $info['files_prefix'] : '',
			'wpress_v2'        => ! empty( $info['wpress_v2'] ),
			'encrypted'        => ! empty( $info['encrypted'] ),
			'compression_type' => isset( $info['compression_type'] ) ? (string) $info['compression_type'] : 'none',
			'archive_password' => '',
			'manifest'         => $manifest,
			'source_site'     => $source_site,
			'source_home'     => $source_home,
			'source_prefix'   => $source_pref,
			'source_abspath'  => $source_path,
			'dest_site'       => untrailingslashit( site_url() ),
			'dest_home'       => untrailingslashit( home_url() ),
			'dest_abspath'    => WPBR_Util::normalize_path( ABSPATH ),
			'InitiatorUser'   => array(
				'id'    => $current_user_id,
				'login' => $current_login,
				'email' => $current_email,
				'pass'  => $current_pass,
			),
			'keep_admin_user' => true,
			'work_dir'        => $work_dir,
			'sql_file'       => $work_dir . '/database.sql',
			'sql_offset'     => 0,
			'file_cursor'    => 0,
			'files_restored' => 0,
			'sr_tables'      => array(),
			'sr_table_idx'   => 0,
			'sr_cursor'      => array(),
			'sr_updated'     => 0,
			'started_at'     => time(),
			'done'           => false,
		);

		WPBR_Util::save_job( $job_id, $state );

		return self::format_preflight( $state );
	}

	/**
	 * Confirm and execute chunked restore steps.
	 *
	 * Phases:
	 *   1. `awaiting_confirm` -> Acquire active lock, clean old staging tables, move to `extract_sql`
	 *   2. `extract_sql`      -> Stream `database.sql` from `.zip` or `.wpress` onto disk; sniff metadata if needed
	 *   3. `extract_files`    -> Stream site files onto disk in resumable chunks (protecting `wp-config.php` & active plugin)
	 *   4. `import_db`        -> Execute `database.sql` into `wpbrtmp_*` staging tables in resumable byte chunks
	 *   5. `search_replace`   -> Serialize-safe URL & path migration across `wpbrtmp_*` tables
	 *   6. `finalize`         -> Atomic `RENAME TABLE` swap, flush rewrite rules & caches, clean up temp directory
	 *
	 * @param string      $job_id           Import job ID.
	 * @param float       $time_budget      Max seconds per HTTP step.
	 * @param bool|null   $keep_admin_user  Optional flag on initial confirm step to keep current admin login.
	 * @param string|null $archive_password Optional decryption password for encrypted `.wpress` backups.
	 * @return array|WP_Error
	 */
	public static function step( $job_id, $time_budget = 7.0, $keep_admin_user = null, $archive_password = null ) {
		WPBR_Util::prepare_execution_environment();

		$state = WPBR_Util::get_job( $job_id );
		if ( ! $state || 'import' !== $state['type'] ) {
			return new WP_Error( 'wpbr_invalid_import_job', __( 'Restore session expired or was not found.', 'wpbr' ) );
		}

		if ( ! empty( $state['done'] ) ) {
			return self::format_response( $state );
		}

		if ( 'awaiting_confirm' === $state['phase'] ) {
			if ( null !== $archive_password ) {
				$state['archive_password'] = (string) $archive_password;
			}
			if ( ! empty( $state['encrypted'] ) && '' === (string) $state['archive_password'] ) {
				return new WP_Error(
					'wpbr_wpress_password_required',
					__( 'This .wpress backup is password-protected. Please enter the backup password to restore it.', 'wpbr' )
				);
			}
			if ( ! WPBR_Util::acquire_lock( $job_id, 'import' ) ) {
				return new WP_Error(
					'wpbr_job_locked',
					__( 'Another backup or restore operation is currently active. Please wait or cancel it.', 'wpbr' )
				);
			}
			if ( null !== $keep_admin_user ) {
				$state['keep_admin_user'] = (bool) $keep_admin_user;
			}
			WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );
			$state['phase']    = 'extract_sql';
			$state['progress'] = 5;
			$state['message']  = __( 'Preparing backup archive and extracting database...', 'wpbr' );
			WPBR_Util::save_job( $job_id, $state );
			return self::format_response( $state );
		}

		WPBR_Util::refresh_lock( $job_id, 'import' );

		switch ( $state['phase'] ) {
			case 'extract_sql':
				if ( '' !== $state['sql_entry'] ) {
					if ( 'wpress' === $state['format'] ) {
						$ext = WPBR_Wpress::extract_sql_to_disk(
							$state['archive_path'],
							(int) $state['sql_offset_arc'],
							(int) $state['sql_size_arc'],
							$state['sql_file'],
							isset( $state['compression_type'] ) ? (string) $state['compression_type'] : 'none',
							! empty( $state['encrypted'] ),
							isset( $state['archive_password'] ) ? (string) $state['archive_password'] : ''
						);
					} else {
						$ext = WPBR_Archive::extract_single_entry_to_disk(
							$state['archive_path'],
							$state['sql_entry'],
							$state['sql_file']
						);
					}

					if ( is_wp_error( $ext ) ) {
						self::abort( $job_id, $state );
						return $ext;
					}

					// Fill in missing source URL or table prefix from SQL dump if manifest didn't have them.
					if ( '' === $state['source_site'] || '' === $state['source_prefix'] ) {
						$sniffed = WPBR_DB::sniff_sql_metadata( $state['sql_file'] );
						if ( '' === $state['source_site'] && '' !== $sniffed['site_url'] ) {
							$state['source_site'] = $sniffed['site_url'];
						}
						if ( '' === $state['source_home'] && '' !== $sniffed['home_url'] ) {
							$state['source_home'] = $sniffed['home_url'];
						}
						if ( '' === $state['source_prefix'] && '' !== $sniffed['table_prefix'] ) {
							$state['source_prefix'] = $sniffed['table_prefix'];
						}
					}
				}

				$state['phase']    = 'extract_files';
				$state['progress'] = 12;
				$state['message']  = $state['files_count'] > 0
					? sprintf(
						/* translators: %s: file count */
						__( 'Restoring %s WordPress files...', 'wpbr' ),
						number_format_i18n( $state['files_count'] )
					)
					: __( 'Checking backup files...', 'wpbr' );
				break;

			case 'extract_files':
				if ( 'wpress' === $state['format'] ) {
					$res = WPBR_Wpress::extract_files_step(
						$state['archive_path'],
						(int) $state['file_cursor'],
						$time_budget,
						! empty( $state['wpress_v2'] ),
						isset( $state['compression_type'] ) ? (string) $state['compression_type'] : 'none',
						! empty( $state['encrypted'] ),
						isset( $state['archive_password'] ) ? (string) $state['archive_password'] : ''
					);
					if ( is_wp_error( $res ) ) {
						self::abort( $job_id, $state );
						return $res;
					}
					$state['file_cursor']     = $res['next_offset'];
					$state['files_restored'] += $res['restored_count'];
					$ratio                    = $res['total_bytes'] > 0 ? ( $res['next_offset'] / $res['total_bytes'] ) : 1.0;
					$files_done               = $res['done'];
				} else {
					$res = WPBR_Archive::extract_files_step(
						$state['archive_path'],
						(int) $state['file_cursor'],
						$state['files_prefix'],
						$state['sql_entry'],
						$time_budget
					);
					if ( is_wp_error( $res ) ) {
						self::abort( $job_id, $state );
						return $res;
					}
					$state['file_cursor']     = $res['next_index'];
					$state['files_restored'] += $res['restored_count'];
					$ratio                    = $res['total_entries'] > 0 ? ( $res['next_index'] / $res['total_entries'] ) : 1.0;
					$files_done               = $res['done'];
				}

				if ( $files_done ) {
					if ( '' !== $state['sql_entry'] && is_file( $state['sql_file'] ) ) {
						$state['phase']    = 'import_db';
						$state['progress'] = 52;
						$state['message']  = __( 'Importing database tables into staging...', 'wpbr' );
					} else {
						$state['phase']    = 'finalize';
						$state['progress'] = 95;
						$state['message']  = __( 'Finalizing file restore...', 'wpbr' );
					}
				} else {
					$ratio             = min( 1.0, max( 0.0, $ratio ) );
					$state['progress'] = min( 50, 12 + (int) round( $ratio * 38 ) );
					$state['message']  = sprintf(
						/* translators: %s: restored files count */
						__( 'Restoring files (%s extracted)...', 'wpbr' ),
						number_format_i18n( $state['files_restored'] )
					);
				}
				break;

			case 'import_db':
				$db_res = WPBR_DB::import_sql_step(
					$state['sql_file'],
					(int) $state['sql_offset'],
					$state['source_prefix'],
					$time_budget
				);
				if ( is_wp_error( $db_res ) ) {
					self::abort( $job_id, $state );
					return $db_res;
				}

				$state['sql_offset'] = $db_res['offset'];

				if ( $db_res['done'] ) {
					$staged             = WPBR_DB::get_staged_tables();
					$state['sr_tables'] = $staged;

					// Always verify source URLs directly from staged `wpbrtmp_options` in case manifest/sniff was empty!
					$staged_urls = WPBR_DB::read_staged_urls();
					if ( '' === $state['source_site'] && '' !== $staged_urls['site_url'] ) {
						$state['source_site'] = $staged_urls['site_url'];
					}
					if ( '' === $state['source_home'] && '' !== $staged_urls['home_url'] ) {
						$state['source_home'] = $staged_urls['home_url'];
					}

					$replacements = WPBR_Util::build_migration_replacements(
						$state['source_site'],
						$state['dest_site'],
						$state['source_home'],
						$state['dest_home'],
						$state['source_abspath'],
						$state['dest_abspath'],
						isset( $state['manifest']['wp_content_dir'] ) ? (string) $state['manifest']['wp_content_dir'] : '',
						WPBR_Util::normalize_path( WP_CONTENT_DIR )
					);

					// Also include `InternalSiteURL` / `InternalHomeURL` from `.wpress` `package.json` if distinct from `SiteURL` / `HomeURL`!
					$int_site = isset( $state['manifest']['internal_site_url'] ) ? untrailingslashit( trim( (string) $state['manifest']['internal_site_url'] ) ) : '';
					$int_home = isset( $state['manifest']['internal_home_url'] ) ? untrailingslashit( trim( (string) $state['manifest']['internal_home_url'] ) ) : '';
					if ( '' !== $int_site && $int_site !== $state['source_site'] ) {
						$extra_int    = WPBR_Util::build_migration_replacements(
							$int_site,
							$state['dest_site'],
							'' !== $int_home ? $int_home : $int_site,
							$state['dest_home']
						);
						$replacements = array_merge( $extra_int, $replacements );
					}

					// Also include custom `UploadsURL` from `.wpress` `package.json` (`WordPress.UploadsURL`) if present!
					if ( ! empty( $state['manifest']['uploads_url'] ) && function_exists( 'wp_upload_dir' ) ) {
						$up_info      = wp_upload_dir( null, false );
						$dest_up_url  = ! empty( $up_info['baseurl'] ) ? untrailingslashit( (string) $up_info['baseurl'] ) : '';
						$src_up_url   = untrailingslashit( trim( (string) $state['manifest']['uploads_url'] ) );
						if ( '' !== $src_up_url && '' !== $dest_up_url && $src_up_url !== $dest_up_url ) {
							$extra_up     = WPBR_Util::build_migration_replacements( $src_up_url, $dest_up_url );
							$replacements = array_merge( $replacements, $extra_up );
						}
					}

					// Also include any additional URLs from `wpbrtmp_options` if they differ from manifest URLs.
					if ( '' !== $staged_urls['site_url'] && $staged_urls['site_url'] !== $state['source_site'] ) {
						$extra = WPBR_Util::build_migration_replacements(
							$staged_urls['site_url'],
							$state['dest_site'],
							$staged_urls['home_url'],
							$state['dest_home']
						);
						$replacements = array_merge( $extra, $replacements );
					}

					// Also merge any custom `Replace` pairs exported by All-in-One WP Migration (`package.json` `Replace.OldValues` -> `Replace.NewValues`).
					if ( ! empty( $state['manifest']['replace']['OldValues'] ) && ! empty( $state['manifest']['replace']['NewValues'] ) ) {
						$old_vals = (array) $state['manifest']['replace']['OldValues'];
						$new_vals = (array) $state['manifest']['replace']['NewValues'];
						$cnt      = min( count( $old_vals ), count( $new_vals ) );
						for ( $ri = 0; $ri < $cnt; $ri++ ) {
							$ov = (string) $old_vals[ $ri ];
							$nv = (string) $new_vals[ $ri ];
							if ( '' !== $ov && $ov !== $nv && ! isset( $replacements[ $ov ] ) ) {
								$replacements[ $ov ] = $nv;
							}
						}
					}

					$state['replacements'] = $replacements;

					if ( ! empty( $replacements ) && ! empty( $staged ) ) {
						$state['phase']    = 'search_replace';
						$state['progress'] = 78;
						$state['message']  = sprintf(
							/* translators: 1: source URL, 2: destination URL */
							__( 'Updating URLs (%1$s → %2$s)...', 'wpbr' ),
							$state['source_site'] ? $state['source_site'] : __( 'source', 'wpbr' ),
							$state['dest_site']
						);
					} else {
						$state['phase']    = 'finalize';
						$state['progress'] = 94;
						$state['message']  = __( 'Activating restored database...', 'wpbr' );
					}
				} else {
					$ratio             = $db_res['total_bytes'] > 0 ? ( $db_res['offset'] / $db_res['total_bytes'] ) : 0.5;
					$state['progress'] = min( 76, 52 + (int) round( $ratio * 24 ) );
					$state['message']  = sprintf(
						/* translators: 1: imported size, 2: total SQL size */
						__( 'Importing database (%1$s of %2$s)...', 'wpbr' ),
						WPBR_Util::format_bytes( $db_res['offset'] ),
						WPBR_Util::format_bytes( $db_res['total_bytes'] )
					);
				}
				break;

			case 'search_replace':
				$sr = WPBR_DB::search_replace_staged_step(
					$state['sr_tables'],
					(int) $state['sr_table_idx'],
					$state['sr_cursor'],
					isset( $state['replacements'] ) && is_array( $state['replacements'] ) ? $state['replacements'] : array(),
					$time_budget
				);

				$state['sr_table_idx'] = $sr['table_idx'];
				$state['sr_cursor']    = $sr['cursor'];
				$state['sr_updated']  += $sr['updated_rows'];

				if ( $sr['done'] ) {
					$state['phase']    = 'finalize';
					$state['progress'] = 95;
					$state['message']  = __( 'Swapping staged database tables atomically...', 'wpbr' );
				} else {
					$total_t           = max( 1, count( $state['sr_tables'] ) );
					$ratio             = $state['sr_table_idx'] / $total_t;
					$state['progress'] = min( 93, 78 + (int) round( $ratio * 15 ) );
					$state['message']  = sprintf(
						/* translators: 1: current table, 2: total tables */
						__( 'Running serialize-safe URL replacement (table %1$d of %2$d)...', 'wpbr' ),
						min( $state['sr_table_idx'] + 1, $total_t ),
						$total_t
					);
				}
				break;

			case 'finalize':
				//Clean up temporary working directory BEFORE swapping options table so no orphan files remain.
				if ( ! empty( $state['work_dir'] ) ) {
					WPBR_FS::delete_recursive( $state['work_dir'] );
				}

				if ( ! empty( $state['sql_entry'] ) ) {
					$staged_all = WPBR_DB::get_staged_tables( true );
					if ( empty( $staged_all ) ) {
						self::abort( $job_id, $state );
						return new WP_Error(
							'wpbr_empty_staged_db',
							__( 'Database import produced 0 tables. Please check that database.sql inside the backup archive is valid.', 'wpbr' )
						);
					}
					$preserve_admin = ( ! empty( $state['keep_admin_user'] ) && ! empty( $state['InitiatorUser'] ) && is_array( $state['InitiatorUser'] ) )
						? $state['InitiatorUser']
						: array();
					$manifest_meta  = isset( $state['manifest'] ) && is_array( $state['manifest'] ) ? $state['manifest'] : array();
					$swap           = WPBR_DB::finalize_staged_swap( $state['dest_site'], $state['dest_home'], $preserve_admin, $manifest_meta );
					if ( is_wp_error( $swap ) ) {
						self::abort( $job_id, $state );
						return $swap;
					}
				}

				// Note: after `finalize_staged_swap`, `wp_options` now contains the restored site's options!
				// Clean up any lock or job entry in the newly active options table and flush caches/permalinks.
				WPBR_Util::release_lock();
				WPBR_Util::delete_job( $job_id );

				// Flush Elementor / Beaver Builder / Divi generated CSS caches if present so restored pages look right immediately.
				if ( function_exists( 'delete_option' ) ) {
					delete_option( '_elementor_global_css' );
					delete_option( 'elementor-custom-breakpoints-files' );
				}
				if ( is_dir( WP_CONTENT_DIR . '/uploads/elementor/css' ) ) {
					WPBR_FS::delete_recursive( WP_CONTENT_DIR . '/uploads/elementor/css' );
				}

				// Clear WordPress theme/plugin/object caches so newly extracted themes & plugins appear immediately in wp-admin!
				if ( function_exists( 'wp_clean_themes_cache' ) ) {
					wp_clean_themes_cache( true );
				}
				if ( function_exists( 'wp_clean_plugins_cache' ) ) {
					wp_clean_plugins_cache( true );
				}
				if ( function_exists( 'opcache_reset' ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@opcache_reset();
				}

				if ( function_exists( 'flush_rewrite_rules' ) ) {
					flush_rewrite_rules( false );
				}
				if ( function_exists( 'wp_cache_flush' ) ) {
					wp_cache_flush();
				}

				$restored_files_num = (int) $state['files_restored'];
				$state['done']      = true;
				$state['phase']     = 'complete';
				$state['progress']  = 100;
				$state['message']   = sprintf(
					/* translators: %s: number of restored files */
					__( 'Site restore completed! %s files extracted, theme & plugins activated, and database migrated.', 'wpbr' ),
					number_format_i18n( $restored_files_num )
				);

				return self::format_response( $state );
		}

		WPBR_Util::save_job( $job_id, $state );
		return self::format_response( $state );
	}

	/**
	 * Cancel a pending or running import job and drop any temporary staging tables.
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public static function cancel( $job_id ) {
		$state = WPBR_Util::get_job( $job_id );
		if ( $state && ! empty( $state['work_dir'] ) ) {
			WPBR_FS::delete_recursive( $state['work_dir'] );
		}
		WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );
		WPBR_Util::release_lock( $job_id );
		return WPBR_Util::delete_job( $job_id );
	}

	/**
	 * Clean up on fatal restore error without touching live site tables.
	 *
	 * @param string $job_id Job ID.
	 * @param array  $state  Job state.
	 */
	private static function abort( $job_id, array $state ) {
		if ( ! empty( $state['work_dir'] ) ) {
			WPBR_FS::delete_recursive( $state['work_dir'] );
		}
		WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );
		WPBR_Util::release_lock( $job_id );
		WPBR_Util::delete_job( $job_id );
	}

	/**
	 * Generate a non-colliding filename inside the backups folder.
	 *
	 * @param string $filename Sanitized filename.
	 * @return string
	 */
	private static function unique_backup_filename( $filename ) {
		$dir = WPBR_FS::get_backups_dir();
		if ( ! file_exists( $dir . '/' . $filename ) ) {
			return $filename;
		}

		$lower = strtolower( $filename );
		$ext   = WPBR_Util::ends_with( $lower, '.wpress' ) ? '.wpress' : '.zip';
		$base  = substr( $filename, 0, -strlen( $ext ) );
		$i     = 1;

		while ( file_exists( $dir . '/' . $base . '-' . $i . $ext ) ) {
			++$i;
		}
		return $base . '-' . $i . $ext;
	}

	/**
	 * Format preflight inspection details for UI confirmation dialog.
	 *
	 * @param array $state Import job state.
	 * @return array
	 */
	public static function format_preflight( array $state ) {
		$manifest = isset( $state['manifest'] ) && is_array( $state['manifest'] ) ? $state['manifest'] : array();
		$source   = $state['source_home'] ? $state['source_home'] : ( $state['source_site'] ? $state['source_site'] : __( 'Auto-detected during SQL import', 'wpbr' ) );

		return array(
			'job_id'               => $state['job_id'],
			'filename'             => $state['filename'],
			'format'               => strtoupper( $state['format'] ),
			'archive_size'         => (int) $state['archive_size'],
			'archive_size_human'   => WPBR_Util::format_bytes( $state['archive_size'] ),
			'uncompressed_human'   => WPBR_Util::format_bytes( $state['uncompressed'] ),
			'files_count'          => (int) $state['files_count'],
			'has_database'         => '' !== $state['sql_entry'],
			'source_url'           => $source,
			'destination_url'      => $state['dest_home'],
			'wp_version'           => ! empty( $manifest['wp_version'] ) ? (string) $manifest['wp_version'] : '—',
			'php_version'          => ! empty( $manifest['php_version'] ) ? (string) $manifest['php_version'] : '—',
			'created_at'           => ! empty( $manifest['created_at'] ) ? (string) $manifest['created_at'] : '',
			'encrypted'            => ! empty( $state['encrypted'] ),
			'compression_type'     => isset( $state['compression_type'] ) ? (string) $state['compression_type'] : 'none',
			'multisite_warning'    => ! empty( $manifest['multisite'] ) && ! is_multisite(),
		);
	}

	/**
	 * Format step progress response for AJAX / CLI consumers.
	 *
	 * @param array $state Import job state.
	 * @return array
	 */
	public static function format_response( array $state ) {
		$resp = array(
			'job_id'         => $state['job_id'],
			'phase'          => $state['phase'],
			'progress'       => (int) $state['progress'],
			'message'        => $state['message'],
			'done'           => ! empty( $state['done'] ),
			'filename'       => $state['filename'],
			'files_restored' => (int) $state['files_restored'],
			'sr_updated'     => (int) $state['sr_updated'],
			'admin_url'      => admin_url( 'admin.php?page=wpbr' ),
			'home_url'       => home_url( '/' ),
			'permalinks_url' => admin_url( 'options-permalink.php' ),
		);

		if ( ! empty( $state['done'] ) && function_exists( 'wp_create_nonce' ) ) {
			$resp['new_nonce'] = wp_create_nonce( WPBR_Ajax::NONCE_ACTION );
		}

		return $resp;
	}
}
