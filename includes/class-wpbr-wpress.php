<?php
/**
 * All-in-One WP Migration `.wpress` binary archive reader and chunked extractor.
 *
 * `.wpress` format specification (ServMask):
 * Each file record has a fixed 4377-byte header followed by raw uncompressed file bytes:
 *   - Bytes 0..254     (255) : Filename (null-padded)
 *   - Bytes 255..268   (14)  : File size in ASCII decimal digits (null/space-padded)
 *   - Bytes 269..280   (12)  : Modification timestamp (ASCII decimal)
 *   - Bytes 281..4376  (4096): Relative directory prefix (`.` for archive root, or e.g. `plugins/akismet`), null-padded
 * End-of-archive marker: a 4377-byte block of all `\0` bytes (or EOF).
 *
 * Root entries typically include `package.json` (metadata: SiteURL, HomeURL, ABSPATH, WordPress/Plugin info)
 * and `database.sql` (often using `SERVMASK_PREFIX_` table prefix placeholder), while remaining entries
 * live relative to `wp-content/`.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Wpress
 */
class WPBR_Wpress {

	/**
	 * Fixed `.wpress` header block size in bytes.
	 */
	const HEADER_SIZE = 4377;

	/**
	 * Safely seek to a 64-bit byte offset even on platforms where `fseek()` struggles above 2 GB.
	 *
	 * @param resource $fp     Open binary file handle.
	 * @param int|float $offset Target byte offset from start of file.
	 * @return bool
	 */
	private static function seek_stream( $fp, $offset ) {
		if ( 0 === fseek( $fp, $offset, SEEK_SET ) ) {
			return true;
		}
		// Fallback incremental seek for 32-bit `fseek` builds when offset > PHP_INT_MAX / 2 GB.
		if ( 0 !== fseek( $fp, 0, SEEK_SET ) ) {
			return false;
		}
		$rem = $offset;
		$max = 1073741824; // 1 GB step.
		while ( $rem > 0 ) {
			$step = $rem > $max ? $max : (int) $rem;
			if ( 0 !== fseek( $fp, $step, SEEK_CUR ) ) {
				return false;
			}
			$rem -= $step;
		}
		return true;
	}

	/**
	 * Inspect a `.wpress` file by walking headers (seeking past file payloads in O(entries) without reading file contents).
	 *
	 * @param string $wpress_path Absolute path to `.wpress` file.
	 * @return array|WP_Error Archive metadata compatible with `WPBR_Archive::inspect_zip()`.
	 */
	public static function inspect( $wpress_path ) {
		if ( ! is_file( $wpress_path ) || ! is_readable( $wpress_path ) ) {
			return new WP_Error( 'wpbr_wpress_not_found', __( 'Backup .wpress file does not exist or is not readable.', 'wpbr' ) );
		}

		$archive_size = filesize( $wpress_path );
		if ( false === $archive_size || $archive_size < self::HEADER_SIZE ) {
			return new WP_Error( 'wpbr_invalid_wpress', __( 'The selected .wpress file is too small or corrupted.', 'wpbr' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $wpress_path, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_wpress_open_failed', __( 'Could not open .wpress archive for reading.', 'wpbr' ) );
		}

		$package_json = array();
		$sql_offset   = -1;
		$sql_size     = 0;
		$files_count  = 0;
		$num_entries  = 0;
		$uncompressed = 0;
		$curr_pos     = 0;

		while ( ! feof( $fp ) && $curr_pos < $archive_size ) {
			if ( ( $archive_size - $curr_pos ) < self::HEADER_SIZE ) {
				// Ignore harmless trailing bytes if archive already yielded valid entries, otherwise report corrupt header.
				if ( $num_entries > 0 ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_corrupt_wpress', __( 'Unexpected end of .wpress header (archive may be incomplete or encrypted).', 'wpbr' ) );
			}

			$header = self::read_exact( $fp, self::HEADER_SIZE );
			if ( '' === $header ) {
				break;
			}
			if ( strlen( $header ) < self::HEADER_SIZE ) {
				if ( $num_entries > 0 ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_corrupt_wpress', __( 'Unexpected end of .wpress header (archive may be incomplete or encrypted).', 'wpbr' ) );
			}

			if ( self::is_eof_block( $header ) ) {
				break;
			}

			$parsed = self::parse_header( $header );
			if ( false === $parsed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error(
					'wpbr_invalid_wpress_header',
					__( 'Invalid .wpress archive header. Note: password-encrypted .wpress archives must be decrypted before import.', 'wpbr' )
				);
			}

			$data_offset   = $curr_pos + self::HEADER_SIZE;
			$entry_size    = $parsed['size'];
			$rel_path      = $parsed['rel_path'];
			$next_pos      = $data_offset + $entry_size;
			$uncompressed += $entry_size;
			++$num_entries;

			if ( $next_pos > $archive_size ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_truncated_wpress', __( 'The .wpress archive appears truncated or incomplete.', 'wpbr' ) );
			}

			if ( 'package.json' === $rel_path && $entry_size > 0 && $entry_size <= 8 * 1024 * 1024 ) {
				$raw_pkg = self::read_exact( $fp, (int) $entry_size );
				// Strip UTF-8 BOM or trailing NUL padding if present.
				$raw_pkg = preg_replace( '/^\xEF\xBB\xBF/', '', $raw_pkg );
				$raw_pkg = trim( $raw_pkg, "\0 \t\r\n" );
				$decoded = json_decode( $raw_pkg, true );
				if ( is_array( $decoded ) ) {
					$package_json = $decoded;
				}
				self::seek_stream( $fp, $next_pos );
			} elseif ( 'database.sql' === $rel_path ) {
				$sql_offset = $data_offset;
				$sql_size   = $entry_size;
				self::seek_stream( $fp, $next_pos );
			} else {
				if ( 'multisite.json' !== $rel_path ) {
					++$files_count;
				}
				self::seek_stream( $fp, $next_pos );
			}

			$curr_pos = $next_pos;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( 0 === $num_entries ) {
			return new WP_Error( 'wpbr_empty_wpress', __( 'The .wpress archive contains no restorable entries.', 'wpbr' ) );
		}

		if ( ! empty( $package_json['Encrypted'] ) ) {
			return new WP_Error( 'wpbr_encrypted_wpress', __( 'Password-encrypted .wpress backups are not supported. Please export an unencrypted backup.', 'wpbr' ) );
		}

		// Normalize ServMask `package.json` keys into standard WPBR manifest structure.
		// Note: Do NOT hardcode `SERVMASK_PREFIX_` if `package.json` exposes `WordPress.Prefix` or if the dump uses a real prefix;
		// leave `table_prefix` empty unless known so `WPBR_DB::sniff_sql_metadata()` detects `SERVMASK_PREFIX_` or `wp_` accurately!
		$pkg_prefix = '';
		if ( ! empty( $package_json['WordPress']['Prefix'] ) && is_string( $package_json['WordPress']['Prefix'] ) ) {
			$pkg_prefix = $package_json['WordPress']['Prefix'];
		}

		$manifest = array(
			'plugin_version' => isset( $package_json['Plugin']['Version'] ) ? (string) $package_json['Plugin']['Version'] : 'wpress',
			'wp_version'     => isset( $package_json['WordPress']['Version'] ) ? (string) $package_json['WordPress']['Version'] : '',
			'php_version'    => isset( $package_json['PHP']['Version'] ) ? (string) $package_json['PHP']['Version'] : '',
			'site_url'       => isset( $package_json['SiteURL'] ) ? (string) $package_json['SiteURL'] : '',
			'home_url'       => isset( $package_json['HomeURL'] ) ? (string) $package_json['HomeURL'] : '',
			'abspath'        => isset( $package_json['WordPress']['Absolute'] ) ? (string) $package_json['WordPress']['Absolute'] : '',
			'wp_content_dir' => isset( $package_json['WordPress']['Content'] ) ? (string) $package_json['WordPress']['Content'] : '',
			'uploads_dir'    => isset( $package_json['WordPress']['Uploads'] ) ? (string) $package_json['WordPress']['Uploads'] : '',
			'uploads_url'    => isset( $package_json['WordPress']['UploadsURL'] ) ? (string) $package_json['WordPress']['UploadsURL'] : '',
			'themes_dirs'    => isset( $package_json['WordPress']['Themes'] ) && is_array( $package_json['WordPress']['Themes'] ) ? $package_json['WordPress']['Themes'] : array(),
			'plugins_dir'    => isset( $package_json['WordPress']['Plugins'] ) ? (string) $package_json['WordPress']['Plugins'] : '',
			'stylesheet'     => isset( $package_json['WordPress']['Stylesheet'] ) ? (string) $package_json['WordPress']['Stylesheet'] : '',
			'template'       => isset( $package_json['WordPress']['Template'] ) ? (string) $package_json['WordPress']['Template'] : '',
			'active_plugins' => isset( $package_json['Plugins'] ) && is_array( $package_json['Plugins'] ) ? $package_json['Plugins'] : array(),
			'table_prefix'   => $pkg_prefix,
			'multisite'      => ! empty( $package_json['Multisite'] ),
			'replace'        => isset( $package_json['Replace'] ) && is_array( $package_json['Replace'] ) ? $package_json['Replace'] : array(),
			'raw_package'    => $package_json,
		);

		if ( '' === $manifest['home_url'] && '' !== $manifest['site_url'] ) {
			$manifest['home_url'] = $manifest['site_url'];
		}

		return array(
			'format'            => 'wpress',
			'archive_size'      => $archive_size,
			'uncompressed_size' => $uncompressed,
			'num_entries'       => $num_entries,
			'files_count'       => $files_count,
			'sql_entry'         => $sql_offset >= 0 ? 'database.sql' : '',
			'sql_offset'        => $sql_offset,
			'sql_size'          => $sql_size,
			'manifest'          => $manifest,
		);
	}

	/**
	 * Extract `database.sql` from a `.wpress` archive to a temporary disk file using its known byte offset and size.
	 *
	 * @param string $wpress_path Path to `.wpress` file.
	 * @param int    $sql_offset  Byte offset where SQL payload starts.
	 * @param int    $sql_size    Byte length of SQL payload.
	 * @param string $dest_file   Destination SQL file path.
	 * @return true|WP_Error
	 */
	public static function extract_sql_to_disk( $wpress_path, $sql_offset, $sql_size, $dest_file ) {
		if ( $sql_offset < 0 || $sql_size <= 0 ) {
			return true;
		}

		wp_mkdir_p( dirname( $dest_file ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$in = @fopen( $wpress_path, 'rb' );
		if ( ! $in ) {
			return new WP_Error( 'wpbr_wpress_open_failed', __( 'Could not open .wpress file for SQL extraction.', 'wpbr' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $dest_file, 'wb' );
		if ( ! $out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
			return new WP_Error( 'wpbr_wpress_sql_dest_failed', __( 'Could not create temporary SQL file.', 'wpbr' ) );
		}

		self::seek_stream( $in, $sql_offset );
		$remaining = $sql_size;

		while ( $remaining > 0 && ! feof( $in ) ) {
			$read_len = min( 65536, $remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buf = fread( $in, $read_len );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $out, $buf );
			$remaining -= strlen( $buf );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in );

		return true;
	}

	/**
	 * Extract `wp-content` files from a `.wpress` archive in resumable byte-offset chunks.
	 *
	 * @param string $wpress_path Path to `.wpress` file.
	 * @param int    $byte_offset Current header byte offset in `.wpress` file.
	 * @param float  $time_budget Max seconds per HTTP step.
	 * @return array{done:bool,next_offset:int,total_bytes:int,restored_count:int}|WP_Error
	 */
	public static function extract_files_step( $wpress_path, $byte_offset, $time_budget = 7.0 ) {
		if ( ! is_file( $wpress_path ) || ! is_readable( $wpress_path ) ) {
			return new WP_Error( 'wpbr_wpress_missing', __( 'Backup .wpress file is missing.', 'wpbr' ) );
		}

		$archive_size = filesize( $wpress_path );
		if ( false === $archive_size || $byte_offset >= $archive_size ) {
			return array(
				'done'           => true,
				'next_offset'    => (int) $archive_size,
				'total_bytes'    => (int) $archive_size,
				'restored_count' => 0,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $wpress_path, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_wpress_open_failed', __( 'Could not open .wpress archive for extraction.', 'wpbr' ) );
		}

		if ( $byte_offset > 0 ) {
			self::seek_stream( $fp, $byte_offset );
		}

		$start_time     = microtime( true );
		$restored_count = 0;
		$curr_offset    = $byte_offset;
		$reached_eof    = false;

		while ( ! feof( $fp ) ) {
			if ( $curr_offset >= $archive_size || ( $archive_size - $curr_offset ) < self::HEADER_SIZE ) {
				$reached_eof = true;
				$curr_offset = $archive_size;
				break;
			}

			$header = self::read_exact( $fp, self::HEADER_SIZE );
			if ( '' === $header || strlen( $header ) < self::HEADER_SIZE || self::is_eof_block( $header ) ) {
				$reached_eof = true;
				$curr_offset = $archive_size;
				break;
			}

			$parsed = self::parse_header( $header );
			if ( false === $parsed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_wpress_bad_header', __( 'Corrupted header encountered during .wpress extraction.', 'wpbr' ) );
			}

			$data_start = $curr_offset + self::HEADER_SIZE;
			$entry_size = $parsed['size'];
			$rel_path   = $parsed['rel_path'];
			$next_entry = $data_start + $entry_size;

			// Skip root metadata and SQL dump (SQL is imported separately).
			if ( 'package.json' === $rel_path || 'database.sql' === $rel_path || 'multisite.json' === $rel_path ) {
				self::seek_stream( $fp, $next_entry );
				$curr_offset = $next_entry;
				continue;
			}

			$dest = WPBR_FS::resolve_restore_destination( $rel_path, true );
			if ( false === $dest ) {
				self::seek_stream( $fp, $next_entry );
				$curr_offset = $next_entry;
				continue;
			}

			$parent = dirname( $dest );
			if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error(
					'wpbr_wpress_mkdir_failed',
					sprintf(
						/* translators: %s: directory path */
						__( 'Could not create directory while restoring files: %s (check wp-content write permissions).', 'wpbr' ),
						$parent
					)
				);
			}

			// If destination exists as a read-only file, make it writable or unlink before overwriting.
			if ( is_file( $dest ) && ! is_writable( $dest ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged
				@chmod( $dest, 0644 );
				if ( ! is_writable( $dest ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
					@unlink( $dest );
				}
			}

			// Stream payload to destination file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$out = @fopen( $dest, 'wb' );
			if ( ! $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error(
					'wpbr_wpress_write_failed',
					sprintf(
						/* translators: %s: file path */
						__( 'Could not write restored file to disk: %s (check wp-content permissions).', 'wpbr' ),
						$dest
					)
				);
			}

			$remaining = $entry_size;
			while ( $remaining > 0 && ! feof( $fp ) ) {
				$buf = self::read_exact( $fp, min( 65536, $remaining ) );
				if ( '' === $buf ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = fwrite( $out, $buf );
				if ( false === $written ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $out );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $fp );
					return new WP_Error( 'wpbr_wpress_disk_full', __( 'Disk write failed while extracting .wpress archive (disk may be full).', 'wpbr' ) );
				}
				$remaining -= strlen( $buf );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );
			if ( $parsed['mtime'] > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.touch_touch, WordPress.PHP.NoSilencedErrors.Discouraged
				@touch( $dest, $parsed['mtime'] );
			}
			++$restored_count;

			self::seek_stream( $fp, $next_entry );
			$curr_offset = $next_entry;

			if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
				break;
			}
		}

		if ( feof( $fp ) || $curr_offset >= $archive_size ) {
			$reached_eof = true;
			$curr_offset = $archive_size;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'           => $reached_eof,
			'next_offset'    => $curr_offset,
			'total_bytes'    => $archive_size,
			'restored_count' => $restored_count,
		);
	}

	/**
	 * Parse a 4377-byte `.wpress` entry header.
	 *
	 * @param string $header Raw 4377-byte header.
	 * @return array{name:string,size:int,mtime:int,prefix:string,rel_path:string}|false
	 */
	public static function parse_header( $header ) {
		if ( strlen( $header ) !== self::HEADER_SIZE ) {
			return false;
		}

		$name_raw   = substr( $header, 0, 255 );
		$size_raw   = substr( $header, 255, 14 );
		$mtime_raw  = substr( $header, 269, 12 );
		$prefix_raw = substr( $header, 281, 4096 );

		$name   = rtrim( $name_raw, "\0" );
		$size_s = trim( $size_raw, "\0 " );
		$mtime  = trim( $mtime_raw, "\0 " );
		$prefix = rtrim( $prefix_raw, "\0" );

		if ( '' === $name || ( '' !== $size_s && ! ctype_digit( $size_s ) ) ) {
			return false;
		}

		$size  = '' === $size_s ? 0 : (int) $size_s;
		$mtime = ctype_digit( $mtime ) ? (int) $mtime : 0;

		$prefix = str_replace( '\\', '/', $prefix );
		// Strip leading `./` segments safely without stripping leading dots on directory names like `.well-known`!
		while ( WPBR_Util::starts_with( $prefix, './' ) ) {
			$prefix = substr( $prefix, 2 );
		}
		$prefix = trim( $prefix, '/' );

		if ( '.' === $prefix || '' === $prefix ) {
			$rel_path = $name;
		} else {
			$rel_path = $prefix . '/' . $name;
		}

		return array(
			'name'     => $name,
			'size'     => $size,
			'mtime'    => $mtime,
			'prefix'   => $prefix,
			'rel_path' => $rel_path,
		);
	}

	/**
	 * Check whether a 4377-byte block is the all-null EOF block.
	 *
	 * @param string $block Header bytes.
	 * @return bool
	 */
	private static function is_eof_block( $block ) {
		return '' === trim( $block, "\0" );
	}

	/**
	 * Read exact number of bytes from stream unless EOF is reached.
	 *
	 * @param resource $fp     File handle.
	 * @param int      $length Bytes to read.
	 * @return string
	 */
	private static function read_exact( $fp, $length ) {
		$data = '';
		while ( strlen( $data ) < $length && ! feof( $fp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $fp, $length - strlen( $data ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$data .= $chunk;
		}
		return $data;
	}
}
