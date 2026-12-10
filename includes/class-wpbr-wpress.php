<?php
/**
 * All-in-One WP Migration `.wpress` binary archive reader and chunked extractor (v1 & v2 formats).
 *
 * `.wpress` format specification (ServMask v1 & v2):
 * Each file record has a fixed 4377-byte header followed by file payload bytes:
 *   - Bytes 0..254     (255)  : Filename (null-padded)
 *   - Bytes 255..268   (14)   : Payload size in ASCII decimal digits (null/space-padded)
 *   - Bytes 269..280   (12)   : Modification timestamp (ASCII decimal)
 *   - Bytes 281..4376  (4096) : v1 relative directory prefix (`.` for archive root, or e.g. `plugins/akismet`), null-padded
 *     OR in v2 format:
 *   - Bytes 281..4368  (4088) : v2 relative directory prefix (null-padded)
 *   - Bytes 4369..4376 (8)    : v2 per-file CRC32 hex string (8 hex chars)
 *
 * End-of-archive marker (4377 bytes):
 *   - v1 EOF: all 4377 bytes are `\0`.
 *   - v2 EOF: bytes 0..254 are all `\0` (empty filename), bytes 255..268 contain ASCII size digits,
 *             bytes 269..4368 are `\0`, and bytes 4369..4376 contain an 8-char hex archive CRC32!
 *
 * Compression & Encryption (`package.json`):
 *   - `package.json` and `multisite.json` are always stored uncompressed and unencrypted.
 *   - When `Compression.Enabled` is true (`Type`: `"zlib"`, `"gzip"`, or `"bzip2"`), every data file
 *     (including `database.sql`) is stored as a stream of `[4-byte big-endian uint32 chunkSize][compressedChunk]`.
 *   - When `Encrypted` is true, AES-256-CBC is applied with `key = substr(sha1($password, true), 0, 16) . str_repeat("\0", 16)`
 *     and a 16-byte leading IV per chunk (either 512,032-byte raw chunks when uncompressed, or inside each 4-byte-prefixed chunk when compressed).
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
	 * Uncompressed encrypted chunk size (`512000` plaintext + `16` IV + `16` PKCS7 padding).
	 */
	const ENCRYPTED_CHUNK_SIZE = 512032;

	/**
	 * Safely seek to a 64-bit byte offset even on platforms where `fseek()` struggles above 2 GB.
	 *
	 * @param resource  $fp     Open binary file handle.
	 * @param int|float $offset Target byte offset from start of file.
	 * @return bool
	 */
	private static function seek_stream( $fp, $offset ) {
		if ( 0 === fseek( $fp, $offset, SEEK_SET ) ) {
			return true;
		}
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
	 * Check whether a filename is an always-plain `.wpress` config entry (`package.json` or `multisite.json`).
	 *
	 * @param string $rel_path Relative entry path or filename.
	 * @return bool
	 */
	public static function is_config_file( $rel_path ) {
		$base = strtolower( basename( str_replace( '\\', '/', (string) $rel_path ) ) );
		return in_array( $base, array( 'package.json', 'multisite.json', 'blogs.json', 'settings.json' ), true );
	}

	/**
	 * Parse truthy boolean values in `package.json` (`true`, `"true"`, `"1"`, `1`).
	 *
	 * @param mixed $val JSON value.
	 * @return bool
	 */
	private static function json_bool( $val ) {
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) || is_float( $val ) ) {
			return 0 !== (int) $val;
		}
		if ( is_string( $val ) ) {
			$s = strtolower( trim( $val ) );
			return ( 'true' === $s || '1' === $s || 'yes' === $s );
		}
		return false;
	}

	/**
	 * Detect whether the `.wpress` file uses the v2 format (with 8-byte CRC32 at offset 4369).
	 *
	 * @param resource  $fp           Open file handle.
	 * @param int|float $archive_size Total archive byte size.
	 * @return bool
	 */
	private static function detect_v2_format( $fp, $archive_size ) {
		if ( $archive_size < self::HEADER_SIZE ) {
			return false;
		}

		// Check final 4377-byte EOF block first (matches ServMask Qtraktor `BackupFile::isValid()`).
		if ( self::seek_stream( $fp, $archive_size - self::HEADER_SIZE ) ) {
			$tail = self::read_exact( $fp, self::HEADER_SIZE );
			self::seek_stream( $fp, 0 );
			if ( strlen( $tail ) === self::HEADER_SIZE && self::is_v2_eof_block( $tail ) ) {
				return true;
			}
		}

		// Also inspect first header's last 8 bytes `[4369..4376]`: in v2, bytes 4369..4376 hold an 8-char hex CRC32
		// preceded by `\0` padding at byte 4368.
		self::seek_stream( $fp, 0 );
		$first = self::read_exact( $fp, self::HEADER_SIZE );
		self::seek_stream( $fp, 0 );
		if ( strlen( $first ) === self::HEADER_SIZE && "\0" === $first[4368] ) {
			$crc_candidate = substr( $first, 4369, 8 );
			if ( 1 === preg_match( '/^[0-9a-fA-F]{8}$/', $crc_candidate ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Inspect a `.wpress` file by walking headers (seeking past file payloads in O(entries) without reading file contents).
	 *
	 * Also transparently detects ZIP archives that were renamed to `.wpress`!
	 *
	 * @param string $wpress_path Absolute path to `.wpress` file.
	 * @return array|WP_Error Archive metadata compatible with `WPBR_Archive::inspect_zip()`.
	 */
	public static function inspect( $wpress_path ) {
		if ( ! is_file( $wpress_path ) || ! is_readable( $wpress_path ) ) {
			return new WP_Error( 'wpbr_wpress_not_found', __( 'Backup .wpress file does not exist or is not readable.', 'wpbr' ) );
		}

		$archive_size = filesize( $wpress_path );
		if ( false === $archive_size || $archive_size < 4 ) {
			return new WP_Error( 'wpbr_invalid_wpress', __( 'The selected .wpress file is empty or too small.', 'wpbr' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $wpress_path, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_wpress_open_failed', __( 'Could not open .wpress archive for reading.', 'wpbr' ) );
		}

		// Detect if the `.wpress` file is actually a standard ZIP archive (`PK\x03\x04`) renamed to `.wpress`!
		$magic = self::read_exact( $fp, 4 );
		if ( "PK\x03\x04" === $magic || "PK\x05\x06" === $magic ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return WPBR_Archive::inspect_zip( $wpress_path );
		}

		if ( $archive_size < self::HEADER_SIZE ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return new WP_Error( 'wpbr_invalid_wpress', __( 'The selected .wpress file is smaller than a single 4377-byte header.', 'wpbr' ) );
		}

		$is_v2 = self::detect_v2_format( $fp, $archive_size );
		self::seek_stream( $fp, 0 );

		$package_json = array();
		$sql_offset   = -1;
		$sql_size     = 0;
		$files_count  = 0;
		$num_entries  = 0;
		$uncompressed = 0;
		$curr_pos     = 0;

		while ( ! feof( $fp ) && $curr_pos < $archive_size ) {
			if ( ( $archive_size - $curr_pos ) < self::HEADER_SIZE ) {
				if ( $num_entries > 0 ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_corrupt_wpress', __( 'Unexpected end of .wpress header (archive may be incomplete).', 'wpbr' ) );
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
				return new WP_Error( 'wpbr_corrupt_wpress', __( 'Unexpected end of .wpress header (archive may be incomplete).', 'wpbr' ) );
			}

			if ( self::is_eof_block( $header ) ) {
				break;
			}

			$parsed = self::parse_header( $header, $is_v2 );
			if ( false === $parsed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error(
					'wpbr_invalid_wpress_header',
					sprintf(
						/* translators: %s: byte offset */
						__( 'Invalid .wpress archive header at byte offset %s (backup download or upload may have been corrupted).', 'wpbr' ),
						number_format_i18n( $curr_pos )
					)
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
				return new WP_Error(
					'wpbr_truncated_wpress',
					sprintf(
						/* translators: %s: entry relative path */
						__( 'The .wpress archive is incomplete or truncated inside "%s". Please re-export or re-upload the full .wpress file.', 'wpbr' ),
						$rel_path
					)
				);
			}

			if ( 'package.json' === strtolower( basename( $rel_path ) ) && $entry_size > 0 && $entry_size <= 16 * 1024 * 1024 ) {
				$raw_pkg = self::read_exact( $fp, (int) $entry_size );
				$raw_pkg = preg_replace( '/^\xEF\xBB\xBF/', '', $raw_pkg );
				$raw_pkg = trim( $raw_pkg, "\0 \t\r\n" );
				$decoded = json_decode( $raw_pkg, true );
				if ( is_array( $decoded ) ) {
					$package_json = $decoded;
				}
				self::seek_stream( $fp, $next_pos );
			} elseif ( 'database.sql' === strtolower( $rel_path ) || 'database.sql' === strtolower( basename( $rel_path ) ) && '' === $parsed['prefix'] ) {
				$sql_offset = $data_offset;
				$sql_size   = $entry_size;
				self::seek_stream( $fp, $next_pos );
			} else {
				if ( ! self::is_config_file( $rel_path ) ) {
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

		// Detect compression (`none`, `zlib`, `bzip2`) and encryption (`Encrypted: true`) from `package.json`.
		$is_encrypted     = isset( $package_json['Encrypted'] ) && self::json_bool( $package_json['Encrypted'] );
		$compression_type = 'none';
		if ( ! empty( $package_json['Compression'] ) && is_array( $package_json['Compression'] ) ) {
			$comp_enabled = isset( $package_json['Compression']['Enabled'] ) && self::json_bool( $package_json['Compression']['Enabled'] );
			if ( $comp_enabled && ! empty( $package_json['Compression']['Type'] ) ) {
				$raw_type = strtolower( trim( (string) $package_json['Compression']['Type'] ) );
				if ( 'zlib' === $raw_type || 'gzip' === $raw_type || 'deflate' === $raw_type ) {
					$compression_type = 'zlib';
				} elseif ( 'bzip2' === $raw_type || 'bz2' === $raw_type ) {
					$compression_type = 'bzip2';
				}
			}
		}

		if ( 'bzip2' === $compression_type && ! function_exists( 'bzdecompress' ) ) {
			return new WP_Error(
				'wpbr_bzip2_missing',
				__( 'This .wpress backup is compressed with bzip2, which requires the PHP bz2 extension on your server.', 'wpbr' )
			);
		}
		if ( 'zlib' === $compression_type && ! function_exists( 'gzinflate' ) && ! function_exists( 'zlib_decode' ) ) {
			return new WP_Error(
				'wpbr_zlib_missing',
				__( 'This .wpress backup is compressed with zlib, which requires the PHP zlib extension on your server.', 'wpbr' )
			);
		}

		$pkg_prefix = '';
		if ( ! empty( $package_json['WordPress']['Prefix'] ) && is_string( $package_json['WordPress']['Prefix'] ) ) {
			$pkg_prefix = $package_json['WordPress']['Prefix'];
		}

		$manifest = array(
			'plugin_version'   => isset( $package_json['Plugin']['Version'] ) ? (string) $package_json['Plugin']['Version'] : 'wpress',
			'wp_version'       => isset( $package_json['WordPress']['Version'] ) ? (string) $package_json['WordPress']['Version'] : '',
			'php_version'      => isset( $package_json['PHP']['Version'] ) ? (string) $package_json['PHP']['Version'] : '',
			'site_url'         => isset( $package_json['SiteURL'] ) ? (string) $package_json['SiteURL'] : '',
			'home_url'         => isset( $package_json['HomeURL'] ) ? (string) $package_json['HomeURL'] : '',
			'abspath'          => isset( $package_json['WordPress']['Absolute'] ) ? (string) $package_json['WordPress']['Absolute'] : '',
			'wp_content_dir'   => isset( $package_json['WordPress']['Content'] ) ? (string) $package_json['WordPress']['Content'] : '',
			'uploads_dir'      => isset( $package_json['WordPress']['Uploads'] ) ? (string) $package_json['WordPress']['Uploads'] : '',
			'uploads_url'      => isset( $package_json['WordPress']['UploadsURL'] ) ? (string) $package_json['WordPress']['UploadsURL'] : '',
			'themes_dirs'      => isset( $package_json['WordPress']['Themes'] ) && is_array( $package_json['WordPress']['Themes'] ) ? $package_json['WordPress']['Themes'] : array(),
			'plugins_dir'      => isset( $package_json['WordPress']['Plugins'] ) ? (string) $package_json['WordPress']['Plugins'] : '',
			'stylesheet'       => isset( $package_json['WordPress']['Stylesheet'] ) ? (string) $package_json['WordPress']['Stylesheet'] : '',
			'template'         => isset( $package_json['WordPress']['Template'] ) ? (string) $package_json['WordPress']['Template'] : '',
			'active_plugins'   => isset( $package_json['Plugins'] ) && is_array( $package_json['Plugins'] ) ? $package_json['Plugins'] : array(),
			'table_prefix'     => $pkg_prefix,
			'multisite'        => ! empty( $package_json['Multisite'] ),
			'replace'          => isset( $package_json['Replace'] ) && is_array( $package_json['Replace'] ) ? $package_json['Replace'] : array(),
			'wpress_v2'        => $is_v2,
			'encrypted'        => $is_encrypted,
			'compression_type' => $compression_type,
			'raw_package'      => $package_json,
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
			'wpress_v2'         => $is_v2,
			'encrypted'         => $is_encrypted,
			'compression_type'  => $compression_type,
			'manifest'          => $manifest,
		);
	}

	/**
	 * Decompress a single compressed `.wpress` chunk (`zlib`/`gzip` or `bzip2`).
	 *
	 * @param string $chunk            Compressed bytes.
	 * @param string $compression_type `'zlib'` or `'bzip2'`.
	 * @return string|WP_Error
	 */
	private static function decompress_chunk( $chunk, $compression_type ) {
		if ( '' === $chunk ) {
			return '';
		}

		if ( 'zlib' === $compression_type ) {
			// ServMask uses `gzcompress()` (RFC 1950 zlib header `0x78 ...`) or occasionally `gzencode()` (`0x1f 0x8b`).
			if ( function_exists( 'zlib_decode' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$out = @zlib_decode( $chunk );
				if ( false !== $out ) {
					return $out;
				}
			}
			if ( function_exists( 'gzuncompress' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$out = @gzuncompress( $chunk );
				if ( false !== $out ) {
					return $out;
				}
			}
			if ( strlen( $chunk ) >= 2 && "\x1f\x8b" === substr( $chunk, 0, 2 ) && function_exists( 'gzdecode' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$out = @gzdecode( $chunk );
				if ( false !== $out ) {
					return $out;
				}
			}
			if ( function_exists( 'gzinflate' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$out = @gzinflate( $chunk );
				if ( false !== $out ) {
					return $out;
				}
			}
			return new WP_Error( 'wpbr_wpress_zlib_error', __( 'Failed to decompress zlib-compressed .wpress chunk.', 'wpbr' ) );
		}

		if ( 'bzip2' === $compression_type ) {
			if ( ! function_exists( 'bzdecompress' ) ) {
				return new WP_Error( 'wpbr_bzip2_missing', __( 'PHP bz2 extension is required to extract this .wpress archive.', 'wpbr' ) );
			}
			$out = bzdecompress( $chunk );
			if ( ! is_string( $out ) ) {
				return new WP_Error( 'wpbr_wpress_bz2_error', __( 'Failed to decompress bzip2-compressed .wpress chunk.', 'wpbr' ) );
			}
			return $out;
		}

		return $chunk;
	}

	/**
	 * Decrypt a single ServMask AES-256-CBC encrypted chunk (`16-byte IV + ciphertext + PKCS7 padding`).
	 *
	 * Key derivation (matches ServMask All-in-One WP Migration & Qtraktor):
	 *   `key32 = substr( sha1( $password, true ), 0, 16 ) . str_repeat( "\0", 16 )`
	 *
	 * @param string $encrypted_chunk Encrypted bytes starting with 16-byte IV.
	 * @param string $password        Archive password.
	 * @return string|WP_Error
	 */
	public static function decrypt_chunk( $encrypted_chunk, $password ) {
		if ( '' === $password ) {
			return new WP_Error(
				'wpbr_wpress_password_required',
				__( 'This .wpress backup is password-protected. Please enter the backup password to restore it.', 'wpbr' )
			);
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error(
				'wpbr_openssl_missing',
				__( 'PHP OpenSSL extension is required to decrypt password-protected .wpress archives.', 'wpbr' )
			);
		}

		$len = strlen( $encrypted_chunk );
		if ( $len < 32 ) {
			return new WP_Error( 'wpbr_wpress_bad_cipher', __( 'Encrypted .wpress chunk is too short (missing IV or cipher block).', 'wpbr' ) );
		}

		$iv         = substr( $encrypted_chunk, 0, 16 );
		$ciphertext = substr( $encrypted_chunk, 16 );
		if ( 0 !== ( strlen( $ciphertext ) % 16 ) ) {
			return new WP_Error( 'wpbr_wpress_bad_cipher_len', __( 'Invalid encrypted .wpress block alignment.', 'wpbr' ) );
		}

		$key32     = substr( sha1( $password, true ), 0, 16 ) . str_repeat( "\0", 16 );
		$decrypted = openssl_decrypt( $ciphertext, 'AES-256-CBC', $key32, OPENSSL_RAW_DATA, $iv );
		if ( false === $decrypted ) {
			return new WP_Error(
				'wpbr_wpress_wrong_password',
				__( 'Incorrect .wpress backup password (decryption failed). Please check your password and try again.', 'wpbr' )
			);
		}

		return $decrypted;
	}

	/**
	 * Stream-copy (and transparently decrypt / decompress if configured) a single `.wpress` entry payload
	 * from `$in` (already positioned at `$data_start`) into open file handle `$out`.
	 *
	 * @param resource $in               Input `.wpress` stream positioned at payload start.
	 * @param int      $entry_size       Payload byte count stored in header.
	 * @param resource $out              Destination file stream.
	 * @param string   $rel_path         Entry relative path.
	 * @param string   $compression_type `'none'`, `'zlib'`, or `'bzip2'`.
	 * @param bool     $is_encrypted     Whether archive is AES-256-CBC encrypted.
	 * @param string   $password         Optional decryption password.
	 * @return true|WP_Error
	 */
	private static function stream_entry_payload( $in, $entry_size, $out, $rel_path, $compression_type = 'none', $is_encrypted = false, $password = '' ) {
		if ( $entry_size <= 0 ) {
			return true;
		}

		$is_plain_cfg  = self::is_config_file( $rel_path );
		$is_compressed = ! $is_plain_cfg && 'none' !== $compression_type && '' !== $compression_type;
		$use_encrypt   = ! $is_plain_cfg && $is_encrypted;

		// Case 1: Plain uncompressed & unencrypted payload -> direct 64 KB stream copy.
		if ( ! $is_compressed && ! $use_encrypt ) {
			$remaining = $entry_size;
			while ( $remaining > 0 && ! feof( $in ) ) {
				$buf = self::read_exact( $in, (int) min( 65536, $remaining ) );
				if ( '' === $buf ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = fwrite( $out, $buf );
				if ( false === $written ) {
					return new WP_Error( 'wpbr_wpress_disk_full', __( 'Disk write failed while extracting .wpress archive (disk may be full).', 'wpbr' ) );
				}
				$remaining -= strlen( $buf );
			}
			return true;
		}

		// Case 2: Encrypted WITHOUT compression -> fixed 512,032-byte chunks (`16 IV + 512000 + 16 pad`), no 4-byte length prefix.
		if ( $use_encrypt && ! $is_compressed ) {
			$remaining = $entry_size;
			while ( $remaining > 0 && ! feof( $in ) ) {
				$chunk_len = (int) min( self::ENCRYPTED_CHUNK_SIZE, $remaining );
				$enc_chunk = self::read_exact( $in, $chunk_len );
				if ( strlen( $enc_chunk ) !== $chunk_len ) {
					return new WP_Error( 'wpbr_wpress_eof_enc', __( 'Unexpected end of encrypted .wpress entry.', 'wpbr' ) );
				}
				$remaining -= $chunk_len;

				$dec = self::decrypt_chunk( $enc_chunk, $password );
				if ( is_wp_error( $dec ) ) {
					return $dec;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( false === fwrite( $out, $dec ) ) {
					return new WP_Error( 'wpbr_wpress_disk_full', __( 'Disk write failed while extracting decrypted .wpress entry.', 'wpbr' ) );
				}
			}
			return true;
		}

		// Case 3: Compressed (`zlib` or `bzip2`), optionally encrypted -> `[4-byte big-endian uint32 chunkSize][chunkBytes]` loop!
		$consumed = 0;
		while ( $consumed < $entry_size ) {
			if ( ( $entry_size - $consumed ) < 4 ) {
				return new WP_Error( 'wpbr_wpress_bad_chunk_hdr', __( 'Incomplete 4-byte compression chunk header in .wpress archive.', 'wpbr' ) );
			}
			$len_bytes = self::read_exact( $in, 4 );
			if ( strlen( $len_bytes ) < 4 ) {
				return new WP_Error( 'wpbr_wpress_bad_chunk_hdr', __( 'Could not read 4-byte compression chunk header in .wpress archive.', 'wpbr' ) );
			}
			$consumed += 4;

			$unpacked   = unpack( 'Nlen', $len_bytes );
			$chunk_size = isset( $unpacked['len'] ) ? (int) $unpacked['len'] : 0;

			// Also support native little-endian 4-byte prefix if a custom generator wrote host-order uint32 and big-endian overflows `$entry_size`.
			if ( ( $chunk_size <= 0 || ( $consumed + $chunk_size ) > $entry_size ) && 4 <= strlen( $len_bytes ) ) {
				$le_unpack = unpack( 'Vlen', $len_bytes );
				$le_size   = isset( $le_unpack['len'] ) ? (int) $le_unpack['len'] : 0;
				if ( $le_size > 0 && ( $consumed + $le_size ) <= $entry_size ) {
					$chunk_size = $le_size;
				}
			}

			if ( $chunk_size <= 0 || ( $consumed + $chunk_size ) > $entry_size ) {
				return new WP_Error( 'wpbr_wpress_bad_chunk_size', __( 'Invalid compressed chunk length inside .wpress archive.', 'wpbr' ) );
			}

			$payload = self::read_exact( $in, $chunk_size );
			if ( strlen( $payload ) !== $chunk_size ) {
				return new WP_Error( 'wpbr_wpress_chunk_trunc', __( 'Truncated compressed chunk inside .wpress archive.', 'wpbr' ) );
			}
			$consumed += $chunk_size;

			if ( $use_encrypt ) {
				$payload = self::decrypt_chunk( $payload, $password );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
			}

			$decompressed = self::decompress_chunk( $payload, $compression_type );
			if ( is_wp_error( $decompressed ) ) {
				return $decompressed;
			}

			if ( '' !== $decompressed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( false === fwrite( $out, $decompressed ) ) {
					return new WP_Error( 'wpbr_wpress_disk_full', __( 'Disk write failed while writing decompressed .wpress file.', 'wpbr' ) );
				}
			}
		}

		return true;
	}

	/**
	 * Extract `database.sql` from a `.wpress` archive to a temporary disk file using its known byte offset and size,
	 * transparently decompressing (`zlib`/`bzip2`) and decrypting (`AES-256-CBC`) if needed!
	 *
	 * @param string $wpress_path      Path to `.wpress` file.
	 * @param int    $sql_offset       Byte offset where SQL payload starts.
	 * @param int    $sql_size         Byte length of SQL payload in archive.
	 * @param string $dest_file        Destination SQL file path.
	 * @param string $compression_type `'none'`, `'zlib'`, or `'bzip2'`.
	 * @param bool   $is_encrypted     Whether archive is encrypted.
	 * @param string $password         Optional password for encrypted archives.
	 * @return true|WP_Error
	 */
	public static function extract_sql_to_disk( $wpress_path, $sql_offset, $sql_size, $dest_file, $compression_type = 'none', $is_encrypted = false, $password = '' ) {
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

		$res = self::stream_entry_payload( $in, $sql_size, $out, 'database.sql', $compression_type, $is_encrypted, $password );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in );

		return $res;
	}

	/**
	 * Extract `wp-content` files from a `.wpress` archive in resumable byte-offset chunks,
	 * supporting both v1 and v2 headers, zlib/bzip2 compression, and optional AES-256-CBC decryption.
	 *
	 * @param string $wpress_path      Path to `.wpress` file.
	 * @param int    $byte_offset      Current header byte offset in `.wpress` file.
	 * @param float  $time_budget      Max seconds per HTTP step.
	 * @param bool   $is_v2            Whether archive uses v2 headers (8-byte CRC at offset 4369).
	 * @param string $compression_type `'none'`, `'zlib'`, or `'bzip2'`.
	 * @param bool   $is_encrypted     Whether archive is encrypted.
	 * @param string $password         Optional password for encrypted archives.
	 * @return array{done:bool,next_offset:int,total_bytes:int,restored_count:int}|WP_Error
	 */
	public static function extract_files_step( $wpress_path, $byte_offset, $time_budget = 7.0, $is_v2 = false, $compression_type = 'none', $is_encrypted = false, $password = '' ) {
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

			$parsed = self::parse_header( $header, $is_v2 );
			if ( false === $parsed ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return new WP_Error( 'wpbr_wpress_bad_header', __( 'Corrupted header encountered during .wpress extraction.', 'wpbr' ) );
			}

			$data_start = $curr_offset + self::HEADER_SIZE;
			$entry_size = $parsed['size'];
			$rel_path   = $parsed['rel_path'];
			$next_entry = $data_start + $entry_size;

			// Skip root metadata and SQL dump (SQL is imported separately; never drop `package.json`/`blogs.json` into `wp-content/`).
			$lower_rel = strtolower( $rel_path );
			if ( 'database.sql' === $lower_rel || ( '' === $parsed['prefix'] && self::is_config_file( $lower_rel ) ) ) {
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

			if ( is_file( $dest ) && ! is_writable( $dest ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged
				@chmod( $dest, 0644 );
				if ( ! is_writable( $dest ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
					@unlink( $dest );
				}
			}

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

			$stream_res = self::stream_entry_payload( $fp, $entry_size, $out, $rel_path, $compression_type, $is_encrypted, $password );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );

			if ( is_wp_error( $stream_res ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return $stream_res;
			}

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
	 * Extract a NUL-terminated string field from a fixed-width `.wpress` header slice
	 * (stops at the FIRST `\0` byte, matching C `strncpy` / ServMask Qtraktor `parseNullTerminatedString`).
	 *
	 * @param string $header Header block.
	 * @param int    $offset Field byte offset.
	 * @param int    $length Field byte length.
	 * @param bool   $trim   Whether to trim ASCII whitespace after NUL truncation.
	 * @return string
	 */
	private static function parse_nul_field( $header, $offset, $length, $trim = false ) {
		$slice   = substr( $header, $offset, $length );
		$nul_pos = strpos( $slice, "\0" );
		if ( false !== $nul_pos ) {
			$slice = substr( $slice, 0, $nul_pos );
		}
		return $trim ? trim( $slice ) : $slice;
	}

	/**
	 * Parse a 4377-byte `.wpress` entry header (both v1 and v2 formats).
	 *
	 * @param string $header Raw 4377-byte header.
	 * @param bool   $is_v2  True if v2 format (`filepath` = 4088 bytes at 281, `crc32` = 8 bytes at 4369).
	 * @return array{name:string,size:int|float,mtime:int,prefix:string,crc32:string,rel_path:string}|false
	 */
	public static function parse_header( $header, $is_v2 = false ) {
		if ( strlen( $header ) !== self::HEADER_SIZE ) {
			return false;
		}

		$name   = trim( self::parse_nul_field( $header, 0, 255, false ), " \t\r\n" );
		$size_s = self::parse_nul_field( $header, 255, 14, true );
		$mtime  = self::parse_nul_field( $header, 269, 12, true );

		if ( $is_v2 ) {
			$prefix = trim( self::parse_nul_field( $header, 281, 4088, false ), " \t\r\n" );
			$crc32  = self::parse_nul_field( $header, 4369, 8, true );
		} else {
			$prefix = trim( self::parse_nul_field( $header, 281, 4096, false ), " \t\r\n" );
			$crc32  = '';
			// Auto-guard: if `$is_v2` was false (e.g. truncated v2 archive missing EOF block), ensure a 4096-char read
			// never appends an 8-char CRC if byte 4368 was `\0` (`parse_nul_field` already stops at first `\0`!).
		}

		if ( '' === $name ) {
			return false;
		}

		// Parse size (usually base-10 ASCII digits; also tolerate octal if padded with leading 0s).
		if ( '' === $size_s ) {
			$size = 0;
		} elseif ( 1 === preg_match( '/^\d+$/', $size_s ) ) {
			$size = (int) $size_s;
		} else {
			return false;
		}

		$mtime_val = ( '' !== $mtime && 1 === preg_match( '/^\d+$/', $mtime ) ) ? (int) $mtime : 0;

		$prefix = str_replace( '\\', '/', $prefix );
		while ( WPBR_Util::starts_with( $prefix, './' ) ) {
			$prefix = substr( $prefix, 2 );
		}
		$prefix = trim( $prefix, '/' );

		// Strip redundant `wp-content/` prefix if archive stored paths as `wp-content/themes/...` (like Qtraktor fixtures).
		if ( 'wp-content' === $prefix ) {
			$prefix = '';
		} elseif ( WPBR_Util::starts_with( $prefix, 'wp-content/' ) ) {
			$prefix = substr( $prefix, strlen( 'wp-content/' ) );
		}

		if ( '.' === $prefix || '' === $prefix ) {
			$rel_path = $name;
		} else {
			$rel_path = $prefix . '/' . $name;
		}

		while ( false !== strpos( $rel_path, '//' ) ) {
			$rel_path = str_replace( '//', '/', $rel_path );
		}

		return array(
			'name'     => $name,
			'size'     => $size,
			'mtime'    => $mtime_val,
			'prefix'   => $prefix,
			'crc32'    => $crc32,
			'rel_path' => $rel_path,
		);
	}

	/**
	 * Check whether a 4377-byte block is a v1 (all-NUL) OR v2 (empty filename + size + 8-hex CRC32) EOF block!
	 *
	 * @param string $block 4377-byte header block.
	 * @return bool
	 */
	public static function is_eof_block( $block ) {
		if ( strlen( $block ) !== self::HEADER_SIZE ) {
			return false;
		}
		if ( '' === trim( $block, "\0" ) ) {
			return true;
		}
		return self::is_v2_eof_block( $block );
	}

	/**
	 * Check whether a 4377-byte block matches the ServMask `.wpress` v2 EOF block format:
	 *   - Bytes `0..254`: all `\0` (empty filename)
	 *   - Bytes `255..268`: non-empty ASCII size string
	 *   - Bytes `4369..4376`: 8 hexadecimal CRC32 characters (`[0-9a-fA-F]{8}`)
	 *
	 * @param string $block 4377-byte header block.
	 * @return bool
	 */
	public static function is_v2_eof_block( $block ) {
		if ( strlen( $block ) !== self::HEADER_SIZE ) {
			return false;
		}
		// Filename (first 255 bytes) MUST be all NUL bytes.
		if ( '' !== trim( substr( $block, 0, 255 ), "\0" ) ) {
			return false;
		}
		$size_field = self::parse_nul_field( $block, 255, 14, true );
		if ( '' === $size_field ) {
			return false;
		}
		$crc_field = substr( $block, 4369, 8 );
		if ( 1 === preg_match( '/^[0-9a-fA-F]{8}$/', $crc_field ) ) {
			return true;
		}
		// Even if CRC field is NUL/spaces on an unverified v2 writer, empty filename (255 NULs) + numeric size is EOF.
		return ( 1 === preg_match( '/^\d+$/', $size_field ) && '' === trim( substr( $block, 281, 4088 ), "\0" ) );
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
