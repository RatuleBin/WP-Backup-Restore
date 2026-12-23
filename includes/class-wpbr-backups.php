<?php
/**
 * Backups manager: list, download (streaming + HTTP Range), delete, and inspect server backups.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Backups
 */
class WPBR_Backups {

	/**
	 * List all `.zip` and `.wpress` backups stored inside the backups directory, newest first.
	 *
	 * @return array[]
	 */
	public static function list_backups() {
		$dir = WPBR_FS::get_backups_dir();
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$entries = @scandir( $dir );
		if ( ! is_array( $entries ) ) {
			return array();
		}

		$backups = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || '.' === $entry[0] ) {
				continue;
			}
			$clean = WPBR_Util::sanitize_backup_filename( $entry );
			if ( false === $clean || $clean !== $entry ) {
				continue;
			}
			$full = $dir . '/' . $entry;
			if ( ! is_file( $full ) ) {
				continue;
			}
			$backups[] = self::inspect_backup_item( $full );
		}

		usort(
			$backups,
			function ( $a, $b ) {
				return $b['mtime'] - $a['mtime'];
			}
		);

		return $backups;
	}

	/**
	 * Build display metadata for a single backup file on disk.
	 *
	 * @param string $full_path Absolute path to backup file.
	 * @return array
	 */
	public static function inspect_backup_item( $full_path ) {
		$filename = basename( $full_path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$size  = (int) @filesize( $full_path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime = (int) @filemtime( $full_path );
		$ext   = WPBR_Util::ends_with( strtolower( $filename ), '.wpress' ) ? 'wpress' : 'zip';

		return array(
			'filename'       => $filename,
			'format'         => strtoupper( $ext ),
			'size'           => $size,
			'size_formatted' => WPBR_Util::format_bytes( $size ),
			'mtime'          => $mtime,
			'date_formatted' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $mtime ),
			'age_human'      => sprintf(
				/* translators: %s: human-readable time difference */
				__( '%s ago', 'wpbr' ),
				human_time_diff( $mtime, time() )
			),
			'download_url'   => self::get_download_url( $filename ),
		);
	}

	/**
	 * Resolve a safe full path inside the backups folder from a filename.
	 *
	 * @param string $filename Backup filename.
	 * @return string|WP_Error
	 */
	public static function resolve_backup_file( $filename ) {
		$clean = WPBR_Util::sanitize_backup_filename( $filename );
		if ( false === $clean ) {
			return new WP_Error( 'wpbr_invalid_filename', __( 'Invalid backup filename.', 'wpbr' ) );
		}

		$dir  = WPBR_FS::get_backups_dir();
		$full = $dir . '/' . $clean;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$real_dir  = @realpath( $dir );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$real_file = @realpath( $full );

		if ( false === $real_dir || false === $real_file ) {
			return new WP_Error( 'wpbr_backup_not_found', __( 'Backup file does not exist.', 'wpbr' ) );
		}

		$norm_dir  = WPBR_Util::normalize_path( $real_dir );
		$norm_file = WPBR_Util::normalize_path( $real_file );

		if ( ! WPBR_Util::starts_with( $norm_file, $norm_dir . '/' ) || ! is_file( $real_file ) ) {
			return new WP_Error( 'wpbr_path_escape', __( 'Access denied outside backup directory.', 'wpbr' ) );
		}

		return $norm_file;
	}

	/**
	 * Delete a backup file from the backups directory.
	 *
	 * @param string $filename Backup filename.
	 * @return true|WP_Error
	 */
	public static function delete_backup( $filename ) {
		$full = self::resolve_backup_file( $filename );
		if ( is_wp_error( $full ) ) {
			return $full;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @unlink( $full ) ) {
			return new WP_Error( 'wpbr_delete_failed', __( 'Could not delete backup file. Check file permissions.', 'wpbr' ) );
		}

		return true;
	}

	/**
	 * Build authenticated admin-post download URL for a backup file.
	 *
	 * @param string $filename Backup filename.
	 * @return string
	 */
	public static function get_download_url( $filename ) {
		$clean = WPBR_Util::sanitize_backup_filename( $filename );
		if ( false === $clean ) {
			return '';
		}

		/*
		 * Return a RAW URL (no HTML entities). wp_nonce_url() is intentionally not
		 * used here: it returns esc_html()-escaped output ("&" -> "&amp;"), which
		 * is only safe when echoed straight into HTML. This URL is also consumed
		 * by JavaScript (assigned to href / embedded via innerHTML), where the
		 * literal "&amp;" becomes the query-string separator and PHP then never
		 * parses the "file" parameter — producing "Invalid backup filename." on
		 * download. Callers must escape when rendering (e.g. esc_url()).
		 */
		return add_query_arg(
			array(
				'action'   => 'wpbr_download_backup',
				'file'     => rawurlencode( $clean ),
				'_wpnonce' => wp_create_nonce( 'wpbr_download_' . $clean ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Stream a backup file to the browser with full output-buffer clearing and HTTP Range support
	 * so multi-gigabyte downloads never exhaust PHP memory or break on resume.
	 */
	public static function handle_download_request() {
		if ( ! WPBR_Util::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to download backups.', 'wpbr' ), 403 );
		}

		/*
		 * `get_download_url()` rawurlencode()s the filename once and PHP already
		 * URL-decodes query parameters, so this value is the exact on-disk name.
		 * Do NOT rawurldecode() or otherwise transform it here (an extra decode
		 * corrupts names containing literal "%" sequences; sanitize_text_field()
		 * collapses whitespace and strips markup). Validation below plus the
		 * realpath containment check in resolve_backup_file() keep it safe.
		 */
		$raw_file = isset( $_GET['file'] ) ? wp_unslash( $_GET['file'] ) : '';
		$clean    = WPBR_Util::sanitize_backup_filename( $raw_file );
		if ( false === $clean ) {
			wp_die( esc_html__( 'Invalid backup filename.', 'wpbr' ), 400 );
		}

		check_admin_referer( 'wpbr_download_' . $clean );

		$full = self::resolve_backup_file( $clean );
		if ( is_wp_error( $full ) ) {
			wp_die( esc_html( $full->get_error_message() ), 404 );
		}

		// Close session if active and clear all PHP output buffers so large archives stream cleanly.
		if ( function_exists( 'session_write_close' ) && session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}
		while ( ob_get_level() > 0 ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@ob_end_clean();
		}
		if ( function_exists( 'apache_setenv' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@apache_setenv( 'no-gzip', '1' );
		}
		// phpcs:ignore WordPress.PHP.IniSet.Risky, WordPress.PHP.NoSilencedErrors.Discouraged
		@ini_set( 'zlib.output_compression', 'Off' );
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@set_time_limit( 0 );
		}

		$size  = (int) filesize( $full );
		$start = 0;
		$end   = max( 0, $size - 1 );

		$mime = WPBR_Util::ends_with( strtolower( $clean ), '.wpress' )
			? 'application/octet-stream'
			: 'application/zip';

		nocache_headers();
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Type: ' . $mime );
		// RFC 6266/5987: ASCII fallback plus UTF-8 encoded original filename.
		$ascii_name = preg_replace( '/[^\x20-\x7E]/', '_', str_replace( array( '"', '\\' ), '', $clean ) );
		header( "Content-Disposition: attachment; filename=\"{$ascii_name}\"; filename*=UTF-8''" . rawurlencode( $clean ) );
		header( 'X-Content-Type-Options: nosniff' );

		if ( isset( $_SERVER['HTTP_RANGE'] ) && $size > 0 ) {
			$range_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
			if ( preg_match( '/bytes=(\d*)-(\d*)/i', $range_header, $matches ) ) {
				$req_start = '' !== $matches[1] ? (int) $matches[1] : 0;
				$req_end   = '' !== $matches[2] ? (int) $matches[2] : $end;

				if ( '' === $matches[1] && '' !== $matches[2] ) {
					$req_start = max( 0, $size - (int) $matches[2] );
					$req_end   = $end;
				}

				if ( $req_start > $req_end || $req_start >= $size || $req_end >= $size ) {
					status_header( 416 );
					header( "Content-Range: bytes */{$size}" );
					exit;
				}

				$start  = $req_start;
				$end    = $req_end;
				$length = ( $end - $start ) + 1;

				status_header( 206 );
				header( "Content-Range: bytes {$start}-{$end}/{$size}" );
				header( 'Content-Length: ' . $length );
			} else {
				status_header( 200 );
				header( 'Content-Length: ' . $size );
			}
		} else {
			status_header( 200 );
			header( 'Content-Length: ' . $size );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $full, 'rb' );
		if ( ! $fp ) {
			exit;
		}

		if ( $start > 0 ) {
			fseek( $fp, $start );
		}

		$remaining = ( $size > 0 ) ? ( ( $end - $start ) + 1 ) : 0;
		while ( $remaining > 0 && ! feof( $fp ) && ! connection_aborted() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buf = fread( $fp, min( 65536, $remaining ) );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $buf;
			flush();
			$remaining -= strlen( $buf );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );
		exit;
	}

	/**
	 * Compute aggregate storage stats for the Backups dashboard header.
	 *
	 * @param array|null $backups Optional pre-fetched backup list.
	 * @return array{count:int,total_bytes:int,total_formatted:string,free_bytes:float|null,free_formatted:string}
	 */
	public static function get_storage_summary( $backups = null ) {
		if ( null === $backups ) {
			$backups = self::list_backups();
		}

		$total = 0;
		foreach ( $backups as $b ) {
			$total += isset( $b['size'] ) ? (int) $b['size'] : 0;
		}

		$free = WPBR_FS::get_free_disk_space();

		return array(
			'count'           => count( $backups ),
			'total_bytes'     => $total,
			'total_formatted' => WPBR_Util::format_bytes( $total ),
			'free_bytes'      => $free,
			'free_formatted'  => null !== $free ? WPBR_Util::format_bytes( $free ) : __( 'Unlimited / Unknown', 'wpbr' ),
		);
	}
}
