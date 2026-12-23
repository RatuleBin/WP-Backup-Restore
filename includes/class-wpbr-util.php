<?php
/**
 * Utility helpers for WP Backup & Restore.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Util
 */
class WPBR_Util {

	/**
	 * Option prefix for job state storage.
	 */
	const JOB_OPTION_PREFIX = 'wpbr_job_';

	/**
	 * Active lock option name.
	 */
	const LOCK_OPTION = 'wpbr_active_lock';

	/**
	 * Required capability to manage backups/migrations.
	 *
	 * @return string
	 */
	public static function capability() {
		if ( is_multisite() ) {
			return 'manage_network';
		}
		return 'export';
	}

	/**
	 * Check whether the current user can manage backups.
	 *
	 * @return bool
	 */
	public static function current_user_can_manage() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return current_user_can( 'manage_options' ) || current_user_can( self::capability() );
	}

	/**
	 * Normalize filesystem path with forward slashes and no trailing slash (except root).
	 *
	 * @param string $path Path to normalize.
	 * @return string
	 */
	public static function normalize_path( $path ) {
		$path = (string) $path;
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );
		if ( '/' !== $path && ! preg_match( '#^[A-Za-z]:/$#', $path ) ) {
			$path = rtrim( $path, '/' );
		}
		return $path;
	}

	/**
	 * Validate a relative path inside an archive to block path traversal.
	 *
	 * @param string $rel_path Relative path.
	 * @return string|false Clean relative path or false if unsafe.
	 */
	public static function sanitize_relative_path( $rel_path ) {
		$rel_path = str_replace( '\\', '/', (string) $rel_path );
		$rel_path = ltrim( $rel_path, '/' );

		if ( '' === $rel_path || false !== strpos( $rel_path, "\0" ) ) {
			return false;
		}

		// Block Windows drive letters or stream wrappers.
		if ( preg_match( '#^[A-Za-z]:#', $rel_path ) || false !== strpos( $rel_path, '://' ) ) {
			return false;
		}

		$parts = explode( '/', $rel_path );
		$clean = array();
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				return false;
			}
			$clean[] = $part;
		}

		if ( empty( $clean ) ) {
			return false;
		}

		return implode( '/', $clean );
	}

	/**
	 * Validate a backup filename.
	 *
	 * Returns the bare basename unchanged when it is a safe, supported backup
	 * file (a `.zip` or `.wpress` file with no path traversal / NUL bytes),
	 * or `false` otherwise.
	 *
	 * IMPORTANT: This method deliberately does NOT rewrite the filename. The
	 * name returned here MUST match the real file on disk so that listings,
	 * download URLs, and filesystem resolution all stay consistent. Backups
	 * created by other plugins or uploaded via FTP/SFTP often contain spaces,
	 * parentheses, `@`, etc.; rejecting or transforming those names here would
	 * make the file unresolvable and surface "Invalid backup filename" errors.
	 *
	 * Use {@see sanitize_backup_filename_for_storage()} when generating a clean
	 * name for a brand-new upload.
	 *
	 * @param string $filename Raw filename.
	 * @return string|false
	 */
	public static function sanitize_backup_filename( $filename ) {
		$filename = (string) $filename;

		// Reject empty input, NUL bytes, and control characters (header safety).
		if ( '' === $filename || preg_match( '/[\x00-\x1F\x7F]/', $filename ) ) {
			return false;
		}

		// Reduce to a bare basename so directory separators can't sneak in.
		$filename = basename( str_replace( '\\', '/', $filename ) );
		$filename = trim( $filename );

		if ( '' === $filename ) {
			return false;
		}

		// Only .zip and .wpress backups are supported.
		$lower = strtolower( $filename );
		if ( ! self::ends_with( $lower, '.zip' ) && ! self::ends_with( $lower, '.wpress' ) ) {
			return false;
		}

		return $filename;
	}

	/**
	 * Produce a filesystem-safe backup filename for STORING a new upload.
	 *
	 * Unlike {@see sanitize_backup_filename()} (which only validates an existing
	 * file), this rewrites unsupported characters to `-` so uploads get a clean,
	 * portable name while keeping the original `.zip` / `.wpress` extension.
	 *
	 * @param string $filename Raw upload filename.
	 * @return string|false
	 */
	public static function sanitize_backup_filename_for_storage( $filename ) {
		$filename = (string) $filename;

		if ( '' === $filename || false !== strpos( $filename, "\0" ) ) {
			return false;
		}

		$filename = basename( str_replace( '\\', '/', $filename ) );
		$filename = preg_replace( '/[^A-Za-z0-9._-]/', '-', $filename );
		$filename = trim( $filename, '.-' );

		if ( '' === $filename ) {
			return false;
		}

		$lower = strtolower( $filename );
		if ( ! self::ends_with( $lower, '.zip' ) && ! self::ends_with( $lower, '.wpress' ) ) {
			return false;
		}

		return $filename;
	}

	/**
	 * Generate a clean, timestamped backup filename for the current site.
	 *
	 * @param string $ext Extension ('zip' or 'wpress').
	 * @return string
	 */
	public static function generate_backup_filename( $ext = 'zip' ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $host ) ) {
			$host = 'wordpress-site';
		}
		$slug   = preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $host ) );
		$slug   = trim( $slug, '-' );
		$stamp  = gmdate( 'Ymd-His' );
		$random = strtolower( wp_generate_password( 6, false, false ) );
		$ext    = ltrim( strtolower( $ext ), '.' );

		return sprintf( '%s-%s-%s.%s', $slug ? $slug : 'site', $stamp, $random, $ext );
	}

	/**
	 * Generate a unique job ID.
	 *
	 * @return string
	 */
	public static function generate_job_id() {
		return strtolower( wp_generate_password( 20, false, false ) );
	}

	/**
	 * Validate a job ID format.
	 *
	 * @param string $job_id Job ID.
	 * @return string|false
	 */
	public static function sanitize_job_id( $job_id ) {
		$job_id = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $job_id );
		if ( strlen( $job_id ) < 12 || strlen( $job_id ) > 40 ) {
			return false;
		}
		return $job_id;
	}

	/**
	 * Save job state in options (non-autoloaded).
	 *
	 * @param string $job_id Job ID.
	 * @param array  $state  Job state data.
	 * @return bool
	 */
	public static function save_job( $job_id, array $state ) {
		$job_id = self::sanitize_job_id( $job_id );
		if ( ! $job_id ) {
			return false;
		}
		$state['updated_at'] = time();
		return update_option( self::JOB_OPTION_PREFIX . $job_id, $state, false );
	}

	/**
	 * Retrieve job state.
	 *
	 * @param string $job_id Job ID.
	 * @return array|false
	 */
	public static function get_job( $job_id ) {
		$job_id = self::sanitize_job_id( $job_id );
		if ( ! $job_id ) {
			return false;
		}
		$state = get_option( self::JOB_OPTION_PREFIX . $job_id, false );
		return is_array( $state ) ? $state : false;
	}

	/**
	 * Delete job state option.
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public static function delete_job( $job_id ) {
		$job_id = self::sanitize_job_id( $job_id );
		if ( ! $job_id ) {
			return false;
		}
		return delete_option( self::JOB_OPTION_PREFIX . $job_id );
	}

	/**
	 * Acquire an operation lock (expires automatically if stale).
	 *
	 * @param string $job_id Job ID.
	 * @param string $type   Job type ('export' or 'import').
	 * @param int    $ttl    Lock TTL in seconds.
	 * @return bool
	 */
	public static function acquire_lock( $job_id, $type, $ttl = 300 ) {
		$existing = get_option( self::LOCK_OPTION, false );
		$now      = time();
		if ( is_array( $existing ) && ! empty( $existing['job_id'] ) && $existing['job_id'] !== $job_id ) {
			$expires = isset( $existing['expires_at'] ) ? (int) $existing['expires_at'] : 0;
			if ( $expires > $now ) {
				return false;
			}
		}

		update_option(
			self::LOCK_OPTION,
			array(
				'job_id'     => $job_id,
				'type'       => $type,
				'expires_at' => $now + max( 60, (int) $ttl ),
			),
			false
		);
		return true;
	}

	/**
	 * Refresh lock TTL for active job.
	 *
	 * @param string $job_id Job ID.
	 * @param string $type   Job type.
	 * @param int    $ttl    TTL seconds.
	 */
	public static function refresh_lock( $job_id, $type, $ttl = 300 ) {
		update_option(
			self::LOCK_OPTION,
			array(
				'job_id'     => $job_id,
				'type'       => $type,
				'expires_at' => time() + max( 60, (int) $ttl ),
			),
			false
		);
	}

	/**
	 * Release operation lock if owned by $job_id (or unconditionally if null).
	 *
	 * @param string|null $job_id Job ID.
	 */
	public static function release_lock( $job_id = null ) {
		if ( null === $job_id ) {
			delete_option( self::LOCK_OPTION );
			return;
		}
		$existing = get_option( self::LOCK_OPTION, false );
		if ( is_array( $existing ) && isset( $existing['job_id'] ) && $existing['job_id'] === $job_id ) {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Parse PHP shorthand byte values (e.g. 128M, 2G) into integer bytes.
	 *
	 * @param string|int $val Value from ini_get().
	 * @return int Bytes (-1 if unlimited).
	 */
	public static function parse_hr_size( $val ) {
		if ( is_numeric( $val ) ) {
			return (int) $val;
		}
		$val = trim( (string) $val );
		if ( '' === $val || '-1' === $val ) {
			return -1;
		}
		$last = strtolower( substr( $val, -1 ) );
		$num  = (float) substr( $val, 0, -1 );
		switch ( $last ) {
			case 'g':
				$num *= 1024;
				// Fall through.
			case 'm':
				$num *= 1024;
				// Fall through.
			case 'k':
				$num *= 1024;
				break;
			default:
				$num = (float) $val;
				break;
		}
		return (int) round( $num );
	}

	/**
	 * Compute safe adaptive upload chunk size based on PHP upload_max_filesize and post_max_size.
	 *
	 * @return int Chunk size in bytes (between 512 KB and 8 MB).
	 */
	public static function get_optimal_chunk_size() {
		$default = 5 * 1024 * 1024; // 5 MB default.
		$limits  = array();

		$upload_max = self::parse_hr_size( ini_get( 'upload_max_filesize' ) );
		if ( $upload_max > 0 ) {
			$limits[] = $upload_max;
		}

		$post_max = self::parse_hr_size( ini_get( 'post_max_size' ) );
		if ( $post_max > 0 ) {
			$limits[] = $post_max;
		}

		if ( empty( $limits ) ) {
			return $default;
		}

		// Leave 256 KB headroom for multipart headers and POST form fields.
		$min_limit = min( $limits );
		$safe      = $min_limit - ( 256 * 1024 );
		if ( $safe < 256 * 1024 ) {
			$safe = max( 64 * 1024, (int) floor( $min_limit * 0.75 ) );
		}

		return min( 8 * 1024 * 1024, max( 64 * 1024, $safe ) );
	}

	/**
	 * Format bytes as human-readable size.
	 *
	 * @param int|float $bytes     Byte count.
	 * @param int       $precision Decimal places.
	 * @return string
	 */
	public static function format_bytes( $bytes, $precision = 2 ) {
		$bytes = max( 0, (float) $bytes );
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$pow   = $bytes > 0 ? floor( log( $bytes, 1024 ) ) : 0;
		$pow   = min( $pow, count( $units ) - 1 );
		$val   = $bytes / pow( 1024, $pow );
		return round( $val, 0 === (int) $pow ? 0 : $precision ) . ' ' . $units[ $pow ];
	}

	/**
	 * Attempt to raise execution time and memory limits gently.
	 */
	public static function prepare_execution_environment() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) && ! ini_get( 'safe_mode' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@set_time_limit( 120 );
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
	}

	/**
	 * Check if the step timer has exceeded budget.
	 *
	 * @param float $start_time Microtime start.
	 * @param float $budget     Max seconds per HTTP step.
	 * @return bool
	 */
	public static function time_exceeded( $start_time, $budget = 8.0 ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		return ( microtime( true ) - $start_time ) >= $budget;
	}

	/**
	 * Serialize-safe recursive search & replace.
	 *
	 * Safely handles nested serialized arrays, stdClass, __PHP_Incomplete_Class,
	 * JSON-like strings inside arrays, and plain strings without corrupting byte counts.
	 *
	 * @param array  $search_replace Map of search => replace pairs.
	 * @param mixed  $data           Input value.
	 * @param bool   $serialized     Internal flag indicating data was unserialized.
	 * @param int    $depth          Current recursion depth.
	 * @return mixed
	 */
	public static function recursive_replace( array $search_replace, $data, $serialized = false, $depth = 0 ) {
		if ( empty( $search_replace ) || $depth > 30 ) {
			return $data;
		}

		$searches = array_keys( $search_replace );
		$replaces = array_values( $search_replace );

		if ( is_string( $data ) ) {
			// Fast exit if none of the search terms appear in the raw string.
			$matched = false;
			foreach ( $searches as $needle ) {
				if ( '' !== $needle && false !== strpos( $data, (string) $needle ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				return $data;
			}

			if ( self::is_serialized_string( $data ) ) {
				$unserialized = self::safe_unserialize( $data );
				if ( false !== $unserialized || 'b:0;' === trim( $data ) ) {
					$updated = self::recursive_replace( $search_replace, $unserialized, true, $depth + 1 );
					return serialize( $updated );
				}
				// If unserialize failed on a serialized string, avoid corrupting byte lengths;
				// fall back to serialized token fixup.
				return self::replace_in_broken_serialized( $search_replace, $data );
			}

			return self::str_replace_once_pass( $search_replace, $data );
		}

		if ( is_array( $data ) ) {
			$result = array();
			foreach ( $data as $key => $value ) {
				$new_key            = is_string( $key ) ? self::str_replace_once_pass( $search_replace, $key ) : $key;
				$result[ $new_key ] = self::recursive_replace( $search_replace, $value, false, $depth + 1 );
			}
			return $result;
		}

		if ( is_object( $data ) ) {
			// Avoid touching incomplete classes directly via reflection if not stdClass;
			// convert serialized object properties via array cast or public property iteration.
			if ( $data instanceof __PHP_Incomplete_Class ) {
				// Re-serialize and adjust string token lengths safely.
				$raw = serialize( $data );
				$raw = self::replace_in_broken_serialized( $search_replace, $raw );
				$res = self::safe_unserialize( $raw );
				return false !== $res ? $res : $data;
			}

			$props = get_object_vars( $data );
			foreach ( $props as $prop => $val ) {
				$data->$prop = self::recursive_replace( $search_replace, $val, false, $depth + 1 );
			}
			return $data;
		}

		return $data;
	}

	/**
	 * Check whether a string looks like PHP serialized data.
	 *
	 * @param string $value String to inspect.
	 * @return bool
	 */
	public static function is_serialized_string( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		if ( function_exists( 'is_serialized' ) ) {
			return is_serialized( $value );
		}
		$value = trim( $value );
		if ( 'N;' === $value ) {
			return true;
		}
		if ( strlen( $value ) < 4 || ':' !== $value[1] ) {
			return false;
		}
		return (bool) preg_match( '/^([adObis]):/', $value );
	}

	/**
	 * Unserialize safely without instantiating arbitrary classes that may have magic wakeup side-effects,
	 * except stdClass. Other classes become __PHP_Incomplete_Class which preserves all class/property names.
	 *
	 * @param string $data Serialized string.
	 * @return mixed
	 */
	public static function safe_unserialize( $data ) {
		if ( PHP_VERSION_ID >= 70000 ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
			return @unserialize( $data, array( 'allowed_classes' => array( 'stdClass' ) ) );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		return @unserialize( $data );
	}

	/**
	/**
	 * Perform single-pass string replacement so earlier replacement outputs cannot be re-matched by later keys.
	 *
	 * @param array  $search_replace Map of search => replace strings.
	 * @param string $subject        Input string.
	 * @return string
	 */
	public static function str_replace_once_pass( array $search_replace, $subject ) {
		if ( empty( $search_replace ) || '' === $subject ) {
			return $subject;
		}
		return strtr( $subject, $search_replace );
	}

	/**
	 * Replace strings inside raw PHP serialized payloads while recalculating `s:LEN:"...";` byte lengths.
	 * Used for __PHP_Incomplete_Class (private/protected properties) or edge-case serialized strings.
	 *
	 * @param array  $search_replace Search => replace pairs.
	 * @param string $serialized     Raw serialized string.
	 * @return string
	 */
	public static function replace_in_broken_serialized( array $search_replace, $serialized ) {
		return preg_replace_callback(
			'/s:(\d+):"(.*?)";/s',
			function ( $matches ) use ( $search_replace ) {
				$orig_len = (int) $matches[1];
				$str      = $matches[2];
				if ( strlen( $str ) !== $orig_len ) {
					return $matches[0];
				}
				$replaced = self::str_replace_once_pass( $search_replace, $str );
				return 's:' . strlen( $replaced ) . ':"' . $replaced . '";';
			},
			$serialized
		);
	}

	/**
	 * Build standard URL/path replacement pairs for migrating from $source_url/$source_path to destination.
	 *
	 * @param string $source_url       Source site/home URL.
	 * @param string $dest_url         Destination site/home URL.
	 * @param string $source_home_url  Optional distinct source home URL.
	 * @param string $dest_home_url    Optional distinct destination home URL.
	 * @param string $source_abspath   Optional source ABSPATH.
	 * @param string $dest_abspath     Optional destination ABSPATH.
	 * @return array
	 */
	public static function build_migration_replacements(
		$source_url,
		$dest_url,
		$source_home_url = '',
		$dest_home_url = '',
		$source_abspath = '',
		$dest_abspath = '',
		$source_content_dir = '',
		$dest_content_dir = ''
	) {
		$pairs = array();

		$add_url_pair = function ( $from, $to ) use ( &$pairs ) {
			$from = untrailingslashit( trim( (string) $from ) );
			$to   = untrailingslashit( trim( (string) $to ) );
			if ( '' === $from || '' === $to || $from === $to ) {
				return;
			}

			// Replace both http:// and https:// AND www / non-www variants of the source URL (matching All-in-One WP Migration)
			// so hardcoded Elementor/Gutenberg/theme assets and mixed-content links migrate cleanly!
			$base_urls = array( $from );
			if ( false !== stripos( $from, '://www.' ) ) {
				$base_urls[] = str_ireplace( '://www.', '://', $from );
			} else {
				$base_urls[] = preg_replace( '#^(https?://)#i', '$1www.', $from );
			}

			$from_variants = array();
			foreach ( $base_urls as $b_url ) {
				if ( '' === $b_url ) {
					continue;
				}
				$from_variants[] = $b_url;
				if ( 0 === stripos( $b_url, 'https://' ) ) {
					$from_variants[] = 'http://' . substr( $b_url, 8 );
				} elseif ( 0 === stripos( $b_url, 'http://' ) ) {
					$from_variants[] = 'https://' . substr( $b_url, 7 );
				}
			}
			$from_variants = array_values( array_unique( $from_variants ) );

			foreach ( $from_variants as $variant ) {
				if ( $variant === $to ) {
					continue;
				}
				$pairs[ $variant ] = $to;

				// JSON-escaped URLs (Gutenberg blocks, Elementor, Breakdance, Bricks, theme.json).
				$v_escaped  = str_replace( '/', '\\/', $variant );
				$to_escaped = str_replace( '/', '\\/', $to );
				if ( $v_escaped !== $to_escaped ) {
					$pairs[ $v_escaped ] = $to_escaped;
				}

				// URL-encoded variants (`rawurlencode` and `urlencode` for redirects, query strings, builder shortcodes).
				$v_rawenc  = rawurlencode( $variant );
				$to_rawenc = rawurlencode( $to );
				if ( $v_rawenc !== $to_rawenc ) {
					$pairs[ $v_rawenc ] = $to_rawenc;
				}
				$v_urlenc  = urlencode( $variant );
				$to_urlenc = urlencode( $to );
				if ( $v_urlenc !== $to_urlenc ) {
					$pairs[ $v_urlenc ] = $to_urlenc;
				}
			}

			// Protocol-relative //host/path (both www and non-www) if hosts/paths differ.
			$to_schemeless = preg_replace( '#^https?:#i', '', $to );
			foreach ( $base_urls as $b_url ) {
				$from_schemeless = preg_replace( '#^https?:#i', '', $b_url );
				if ( '' !== $from_schemeless && $from_schemeless !== $to_schemeless ) {
					$pairs[ $from_schemeless ]                            = $to_schemeless;
					$pairs[ str_replace( '/', '\\/', $from_schemeless ) ] = str_replace( '/', '\\/', $to_schemeless );
				}
			}
		};

		// Longer URLs first so subdirectory URLs match before root domain URLs.
		$url_sets = array();
		if ( '' !== $source_url && '' !== $dest_url ) {
			$url_sets[] = array( $source_url, $dest_url );
		}
		if ( '' !== $source_home_url && '' !== $dest_home_url && $source_home_url !== $source_url ) {
			$url_sets[] = array( $source_home_url, $dest_home_url );
		}
		usort(
			$url_sets,
			function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
		foreach ( $url_sets as $set ) {
			$add_url_pair( $set[0], $set[1] );
		}

		// Longer filesystem paths first (`WP_CONTENT_DIR` before `ABSPATH`), plus JSON-escaped paths for Elementor/builders.
		$source_content_dir = self::normalize_path( $source_content_dir );
		$dest_content_dir   = self::normalize_path( $dest_content_dir );
		if ( '' !== $source_content_dir && '/' !== $source_content_dir && '' !== $dest_content_dir && $source_content_dir !== $dest_content_dir ) {
			$pairs[ $source_content_dir ]                            = $dest_content_dir;
			$pairs[ str_replace( '/', '\\/', $source_content_dir ) ] = str_replace( '/', '\\/', $dest_content_dir );
		}

		$source_abspath = self::normalize_path( $source_abspath );
		$dest_abspath   = self::normalize_path( $dest_abspath );
		if ( '' !== $source_abspath && '/' !== $source_abspath && '' !== $dest_abspath && $source_abspath !== $dest_abspath ) {
			$pairs[ $source_abspath ]                            = $dest_abspath;
			$pairs[ str_replace( '/', '\\/', $source_abspath ) ] = str_replace( '/', '\\/', $dest_abspath );
		}

		return $pairs;
	}

	/**
	 * Polyfill for str_starts_with (PHP 7.2 compatible).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	public static function starts_with( $haystack, $needle ) {
		if ( '' === $needle ) {
			return true;
		}
		return 0 === strncmp( (string) $haystack, (string) $needle, strlen( $needle ) );
	}

	/**
	 * Polyfill for str_ends_with (PHP 7.2 compatible).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	public static function ends_with( $haystack, $needle ) {
		$needle = (string) $needle;
		if ( '' === $needle ) {
			return true;
		}
		$haystack = (string) $haystack;
		$len      = strlen( $needle );
		if ( strlen( $haystack ) < $len ) {
			return false;
		}
		return 0 === substr_compare( $haystack, $needle, -$len, $len );
	}
}
