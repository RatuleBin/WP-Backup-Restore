<?php
/**
 * Database export, import, and serialize-safe migration routines.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_DB
 */
class WPBR_DB {

	/**
	 * Temporary table prefix used during atomic restore swaps.
	 */
	const TMP_PREFIX = 'wpbrtmp_';

	/**
	 * List all WordPress database tables (base tables first, views second) matching the site prefix.
	 *
	 * @param bool $only_prefix Only export tables starting with $wpdb->base_prefix.
	 * @return array{tables:string[],views:string[]}
	 */
	public static function get_tables( $only_prefix = true ) {
		global $wpdb;

		$tables = array();
		$views  = array();
		$prefix = $wpdb->base_prefix;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N );
		if ( ! is_array( $rows ) ) {
			return array(
				'tables' => array(),
				'views'  => array(),
			);
		}

		foreach ( $rows as $row ) {
			$name = isset( $row[0] ) ? (string) $row[0] : '';
			$type = isset( $row[1] ) ? strtoupper( (string) $row[1] ) : 'BASE TABLE';

			if ( '' === $name ) {
				continue;
			}

			// Always skip leftover temporary tables from interrupted runs.
			if ( WPBR_Util::starts_with( $name, self::TMP_PREFIX ) ) {
				continue;
			}

			if ( $only_prefix && '' !== $prefix && ! WPBR_Util::starts_with( $name, $prefix ) ) {
				continue;
			}

			if ( 'VIEW' === $type ) {
				$views[] = $name;
			} else {
				$tables[] = $name;
			}
		}

		return array(
			'tables' => $tables,
			'views'  => $views,
		);
	}

	/**
	 * Write the SQL file header (charset, foreign_key_checks, sql_mode).
	 *
	 * @param string $sql_file Path to SQL dump file.
	 * @return true|WP_Error
	 */
	public static function write_sql_header( $sql_file ) {
		global $wpdb;

		$charset = ! empty( $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
		$header  = "-- WP Backup & Restore SQL Dump\n";
		$header .= '-- Plugin Version: ' . WPBR_VERSION . "\n";
		$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= '-- Host: ' . home_url() . "\n\n";
		$header .= "SET NAMES {$charset};\n";
		$header .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
		$header .= "SET time_zone = '+00:00';\n";
		$header .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === @file_put_contents( $sql_file, $header ) ) {
			return new WP_Error( 'wpbr_sql_write_failed', __( 'Failed to initialize database dump file.', 'wpbr' ) );
		}
		return true;
	}

	/**
	 * Write the SQL file footer (views + restore foreign_key_checks).
	 *
	 * @param string   $sql_file Path to SQL dump file.
	 * @param string[] $views    View names to append.
	 * @return true|WP_Error
	 */
	public static function write_sql_footer( $sql_file, array $views = array() ) {
		global $wpdb;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'ab' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_sql_footer_failed', __( 'Failed to finalize database dump file.', 'wpbr' ) );
		}

		foreach ( $views as $view ) {
			$escaped_view = self::quote_ident( $view );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$create_row = $wpdb->get_row( "SHOW CREATE VIEW {$escaped_view}", ARRAY_N );
			if ( is_array( $create_row ) && ! empty( $create_row[1] ) ) {
				$create_sql = preg_replace( '/DEFINER=`[^`]+`@`[^`]+`\s+/i', '', $create_row[1] );
				$chunk      = "\n-- View structure for {$escaped_view}\n";
				$chunk     .= "DROP TABLE IF EXISTS {$escaped_view};\n";
				$chunk     .= "DROP VIEW IF EXISTS {$escaped_view};\n";
				$chunk     .= $create_sql . ";\n";
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, $chunk );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite( $fp, "\nSET FOREIGN_KEY_CHECKS = 1;\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return true;
	}

	/**
	 * Export a chunk of rows from a single table into $sql_file.
	 *
	 * Supports keyset pagination on single integer primary keys (O(1) per batch) and falls back
	 * to LIMIT/OFFSET on composite or non-numeric keys.
	 *
	 * @param string $sql_file       Destination SQL file.
	 * @param string $table          Table name.
	 * @param array  $cursor         Mutable cursor state for this table (`initialized`, `offset`, `last_pk`, `pk_col`).
	 * @param array  $options        Export options (exclusions & custom find/replace).
	 * @param int    $rows_per_batch Rows per query batch.
	 * @return array{done:bool,cursor:array,rows_exported:int}|WP_Error
	 */
	public static function export_table_step( $sql_file, $table, array $cursor, array $options = array(), $rows_per_batch = 500 ) {
		global $wpdb;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'ab' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_sql_open_failed', __( 'Could not open database dump file for writing.', 'wpbr' ) );
		}

		$quoted_table = self::quote_ident( $table );

		// Step 1: Write DROP TABLE + CREATE TABLE DDL once per table.
		if ( empty( $cursor['initialized'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$create = $wpdb->get_row( "SHOW CREATE TABLE {$quoted_table}", ARRAY_N );
			if ( ! is_array( $create ) || empty( $create[1] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				return array(
					'done'          => true,
					'cursor'        => $cursor,
					'rows_exported' => 0,
				);
			}

			$ddl  = "\n-- --------------------------------------------------------\n";
			$ddl .= "-- Table structure for table {$quoted_table}\n";
			$ddl .= "-- --------------------------------------------------------\n";
			$ddl .= "DROP TABLE IF EXISTS {$quoted_table};\n";
			$ddl .= $create[1] . ";\n\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $fp, $ddl );

			// Detect columns and integer primary key for fast keyset pagination.
			$col_meta              = self::inspect_table_columns( $table );
			$cursor['initialized'] = true;
			$cursor['offset']      = 0;
			$cursor['last_pk']     = null;
			$cursor['pk_col']      = $col_meta['int_pk'];
			$cursor['binary_cols'] = $col_meta['binary_cols'];
			$cursor['numeric_cols'] = $col_meta['numeric_cols'];
		}

		if ( ! empty( $options['exclude_database'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return array(
				'done'          => true,
				'cursor'        => $cursor,
				'rows_exported' => 0,
			);
		}

		$where_clauses = self::build_export_where_clauses( $table, $options );
		$pk_col        = ! empty( $cursor['pk_col'] ) ? $cursor['pk_col'] : '';

		if ( '' !== $pk_col ) {
			$quoted_pk = self::quote_ident( $pk_col );
			if ( null !== $cursor['last_pk'] ) {
				$where_clauses[] = $wpdb->prepare( "{$quoted_pk} > %d", (int) $cursor['last_pk'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$where_sql = ! empty( $where_clauses ) ? 'WHERE ' . implode( ' AND ', $where_clauses ) : '';
			$query     = "SELECT * FROM {$quoted_table} {$where_sql} ORDER BY {$quoted_pk} ASC LIMIT " . (int) $rows_per_batch;
		} else {
			$where_sql = ! empty( $where_clauses ) ? 'WHERE ' . implode( ' AND ', $where_clauses ) : '';
			$offset    = isset( $cursor['offset'] ) ? (int) $cursor['offset'] : 0;
			$query     = "SELECT * FROM {$quoted_table} {$where_sql} LIMIT " . (int) $offset . ', ' . (int) $rows_per_batch;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( empty( $rows ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
			return array(
				'done'          => true,
				'cursor'        => $cursor,
				'rows_exported' => 0,
			);
		}

		$replacements = array();
		if ( ! empty( $options['find_replace'] ) && is_array( $options['find_replace'] ) ) {
			$replacements = $options['find_replace'];
		}

		$binary_cols  = isset( $cursor['binary_cols'] ) && is_array( $cursor['binary_cols'] ) ? $cursor['binary_cols'] : array();
		$numeric_cols = isset( $cursor['numeric_cols'] ) && is_array( $cursor['numeric_cols'] ) ? $cursor['numeric_cols'] : array();

		$col_names   = array_keys( $rows[0] );
		$quoted_cols = implode( ', ', array_map( array( __CLASS__, 'quote_ident' ), $col_names ) );
		$insert_head = "INSERT INTO {$quoted_table} ({$quoted_cols}) VALUES\n";

		$batch_values = array();
		$batch_bytes  = 0;
		$max_packet   = 512 * 1024; // Keep each extended INSERT under ~512 KB for universal MySQL max_allowed_packet safety.

		foreach ( $rows as $row ) {
			if ( '' !== $pk_col && isset( $row[ $pk_col ] ) ) {
				$cursor['last_pk'] = (int) $row[ $pk_col ];
			}

			$vals = array();
			foreach ( $row as $col => $val ) {
				if ( null === $val ) {
					$vals[] = 'NULL';
					continue;
				}
				if ( isset( $binary_cols[ $col ] ) ) {
					$vals[] = '' === $val ? "''" : '0x' . bin2hex( $val );
					continue;
				}
				if ( isset( $numeric_cols[ $col ] ) && is_numeric( $val ) && ! preg_match( '/^0\d+/', (string) $val ) ) {
					$vals[] = (string) $val;
					continue;
				}
				if ( ! empty( $replacements ) && is_string( $val ) ) {
					$val = WPBR_Util::recursive_replace( $replacements, $val );
				}
				$vals[] = "'" . self::escape_sql_value( (string) $val ) . "'";
			}

			$tuple          = '(' . implode( ',', $vals ) . ')';
			$batch_values[] = $tuple;
			$batch_bytes   += strlen( $tuple );

			if ( $batch_bytes >= $max_packet ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fwrite( $fp, $insert_head . implode( ",\n", $batch_values ) . ";\n" );
				$batch_values = array();
				$batch_bytes  = 0;
			}
		}

		if ( ! empty( $batch_values ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $fp, $insert_head . implode( ",\n", $batch_values ) . ";\n" );
		}

		$exported         = count( $rows );
		$cursor['offset'] = ( isset( $cursor['offset'] ) ? (int) $cursor['offset'] : 0 ) + $exported;
		$done             = $exported < $rows_per_batch;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'          => $done,
			'cursor'        => $cursor,
			'rows_exported' => $exported,
		);
	}

	/**
	 * Inspect columns of a table to detect single integer primary key, binary columns, and numeric columns.
	 *
	 * @param string $table Table name.
	 * @return array{int_pk:string,binary_cols:array<string,bool>,numeric_cols:array<string,bool>}
	 */
	public static function inspect_table_columns( $table ) {
		global $wpdb;

		$quoted = self::quote_ident( $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$quoted}", ARRAY_A );
		if ( ! is_array( $cols ) ) {
			return array(
				'int_pk'       => '',
				'binary_cols'  => array(),
				'numeric_cols' => array(),
			);
		}

		$pk_cols      = array();
		$pk_is_int    = false;
		$binary_cols  = array();
		$numeric_cols = array();

		foreach ( $cols as $col ) {
			$field = isset( $col['Field'] ) ? (string) $col['Field'] : '';
			$type  = isset( $col['Type'] ) ? strtolower( (string) $col['Type'] ) : '';
			$key   = isset( $col['Key'] ) ? strtoupper( (string) $col['Key'] ) : '';

			if ( 'PRI' === $key ) {
				$pk_cols[] = $field;
				if ( preg_match( '/^(tiny|small|medium|big)?int\b/', $type ) ) {
					$pk_is_int = true;
				} else {
					$pk_is_int = false;
				}
			}

			if ( preg_match( '/\b(blob|tinyblob|mediumblob|longblob|binary|varbinary|geometry|point|linestring|polygon)\b/', $type ) ) {
				$binary_cols[ $field ] = true;
			} elseif ( preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint|float|double|decimal|numeric|bit)\b/', $type ) ) {
				$numeric_cols[ $field ] = true;
			}
		}

		return array(
			'int_pk'       => ( 1 === count( $pk_cols ) && $pk_is_int ) ? $pk_cols[0] : '',
			'binary_cols'  => $binary_cols,
			'numeric_cols' => $numeric_cols,
		);
	}

	/**
	 * Build SQL WHERE clauses to honor export exclusions (spam comments, post revisions, transients).
	 *
	 * @param string $table   Table name.
	 * @param array  $options Export options.
	 * @return string[]
	 */
	private static function build_export_where_clauses( $table, array $options ) {
		global $wpdb;

		$clauses = array();
		$prefix  = $wpdb->base_prefix;

		// Match both single-site (`wp_posts`) and multisite (`wp_2_posts`) tables.
		$suffix = WPBR_Util::starts_with( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : '';
		$suffix = preg_replace( '/^\d+_/', '', $suffix );

		if ( ! empty( $options['exclude_revisions'] ) && 'posts' === $suffix ) {
			$clauses[] = "`post_type` != 'revision'";
		}

		if ( ! empty( $options['exclude_spam_comments'] ) && 'comments' === $suffix ) {
			$clauses[] = "`comment_approved` NOT IN ('spam', 'trash')";
		}

		if ( ! empty( $options['exclude_comment_meta_orphans'] ) && ! empty( $options['exclude_spam_comments'] ) && 'commentmeta' === $suffix ) {
			$comments_table = substr( $table, 0, -strlen( 'commentmeta' ) ) . 'comments';
			$quoted_c       = self::quote_ident( $comments_table );
			$clauses[]      = "`comment_id` IN (SELECT `comment_ID` FROM {$quoted_c} WHERE `comment_approved` NOT IN ('spam', 'trash'))";
		}

		if ( 'options' === $suffix ) {
			// Always exclude WPBR active job/lock options from exports so restored sites don't inherit stale locks.
			$clauses[] = "`option_name` NOT LIKE 'wpbr\\_%'";

			if ( ! empty( $options['exclude_transients'] ) ) {
				$clauses[] = "`option_name` NOT LIKE '\\_transient\\_%'";
				$clauses[] = "`option_name` NOT LIKE '\\_site\\_transient\\_%'";
			}
		}

		if ( ! empty( $options['exclude_transients'] ) && 'sitemeta' === $suffix ) {
			$clauses[] = "`meta_key` NOT LIKE '\\_site\\_transient\\_%'";
		}

		return $clauses;
	}

	/**
	 * Stream-execute an SQL file in resumable byte-offset chunks, rewriting source table prefixes to a temporary
	 * staging prefix (`wpbrtmp_`) so the live site stays intact until the final atomic table swap.
	 *
	 * @param string $sql_file      Absolute path to SQL dump.
	 * @param int    $byte_offset   Byte offset in SQL file to resume from.
	 * @param string $source_prefix Source table prefix in dump (e.g. `wp_` or `SERVMASK_PREFIX_`).
	 * @param float  $time_budget   Max seconds per step.
	 * @return array{done:bool,offset:int,total_bytes:int,queries_run:int}|WP_Error
	 */
	public static function import_sql_step( $sql_file, $byte_offset, $source_prefix = '', $time_budget = 7.0 ) {
		global $wpdb;

		if ( ! is_file( $sql_file ) || ! is_readable( $sql_file ) ) {
			return new WP_Error( 'wpbr_sql_missing', __( 'Database SQL file is missing or unreadable.', 'wpbr' ) );
		}

		$total_bytes = (int) filesize( $sql_file );
		if ( $byte_offset >= $total_bytes ) {
			return array(
				'done'        => true,
				'offset'      => $total_bytes,
				'total_bytes' => $total_bytes,
				'queries_run' => 0,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'wpbr_sql_open_error', __( 'Unable to open database SQL file.', 'wpbr' ) );
		}

		if ( $byte_offset > 0 ) {
			fseek( $fp, $byte_offset );
		}

		// Disable foreign key checks and strict zero-date checks on this connection before importing chunk.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );
		if ( ! empty( $wpdb->charset ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "SET NAMES {$wpdb->charset}" );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'SET NAMES utf8mb4' );
		}

		$start_time  = microtime( true );
		$queries_run = 0;
		$curr_offset = $byte_offset;

		while ( ! feof( $fp ) ) {
			$stmt_info = self::read_next_sql_statement( $fp );
			$curr_offset = (int) ftell( $fp );

			if ( null === $stmt_info ) {
				break;
			}

			$statement = trim( $stmt_info );
			if ( '' === $statement ) {
				continue;
			}

			$statement = self::rewrite_statement_for_staging( $statement, $source_prefix );
			if ( '' === $statement ) {
				continue;
			}

			$wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$result = $wpdb->query( $statement );
			$err    = $wpdb->last_error;
			$wpdb->suppress_errors( false );

			if ( false === $result && '' !== $err ) {
				// Retry once if unknown collation (e.g. utf8mb4_0900_ai_ci on MariaDB / MySQL 5.7).
				if ( stripos( $err, 'Unknown collation' ) !== false || stripos( $err, 'Unknown character set' ) !== false ) {
					$fallback = self::normalize_collation_for_target( $statement );
					$wpdb->suppress_errors( true );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$result = $wpdb->query( $fallback );
					$err    = $wpdb->last_error;
					$wpdb->suppress_errors( false );
				}

				if ( false === $result && '' !== $err ) {
					// Ignore non-fatal variable SET warnings, fail on real DDL/DML errors.
					if ( ! preg_match( '/^(SET|LOCK|UNLOCK)\b/i', $statement ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $fp );
						return new WP_Error(
							'wpbr_sql_exec_error',
							sprintf(
								/* translators: %s: database error message */
								__( 'Database import error: %s', 'wpbr' ),
								$err
							)
						);
					}
				}
			}

			++$queries_run;

			if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
				break;
			}
		}

		$is_eof = feof( $fp ) || $curr_offset >= $total_bytes;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		return array(
			'done'        => $is_eof,
			'offset'      => $is_eof ? $total_bytes : $curr_offset,
			'total_bytes' => $total_bytes,
			'queries_run' => $queries_run,
		);
	}

	/**
	 * Read the next semicolon-terminated SQL statement from an open file stream,
	 * respecting single quotes, double quotes, backticks, backslash escapes, `--` comments, `#` comments, and `/* ... * /` blocks.
	 *
	 * @param resource $fp Open file pointer.
	 * @return string|null SQL statement (without trailing semicolon) or null on EOF.
	 */
	public static function read_next_sql_statement( $fp ) {
		$buffer      = '';
		$in_string   = false;
		$quote_char  = '';
		$in_block_cm = false;
		$in_exec_cm  = false;
		$escaped     = false;

		while ( ! feof( $fp ) ) {
			$line_start_pos = (int) ftell( $fp );
			$line           = fgets( $fp, 65536 );
			if ( false === $line ) {
				break;
			}

			// Fast skip pure comment / empty lines when outside strings and block comments.
			if ( ! $in_string && ! $in_block_cm && ! $in_exec_cm ) {
				$trimmed = ltrim( $line );
				if ( '' === $trimmed || WPBR_Util::starts_with( $trimmed, '-- ' ) || "--\n" === $trimmed || "--\r\n" === $trimmed || WPBR_Util::starts_with( $trimmed, '#' ) ) {
					continue;
				}
			}

			$len = strlen( $line );
			for ( $i = 0; $i < $len; $i++ ) {
				$ch   = $line[ $i ];
				$next = ( $i + 1 < $len ) ? $line[ $i + 1 ] : '';

				if ( $in_block_cm ) {
					if ( '*' === $ch && '/' === $next ) {
						$in_block_cm = false;
						++$i;
					}
					continue;
				}

				if ( $in_exec_cm ) {
					$buffer .= $ch;
					if ( '*' === $ch && '/' === $next ) {
						$buffer    .= $next;
						$in_exec_cm = false;
						++$i;
					}
					continue;
				}

				if ( $in_string ) {
					$buffer .= $ch;
					if ( $escaped ) {
						$escaped = false;
					} elseif ( '\\' === $ch && '`' !== $quote_char ) {
						$escaped = true;
					} elseif ( $ch === $quote_char ) {
						// Handle doubled quote escape `''`, `""`, or `` ` ``.
						if ( $next === $quote_char ) {
							$buffer .= $next;
							++$i;
						} else {
							$in_string  = false;
							$quote_char = '';
						}
					}
					continue;
				}

				// Outside string and block comment:
				if ( '/' === $ch && '*' === $next ) {
					$third = ( $i + 2 < $len ) ? $line[ $i + 2 ] : '';
					if ( '!' === $third ) {
						// Preserve MySQL executable conditional comment `/*!40101 ... */`.
						$in_exec_cm = true;
						$buffer    .= '/*';
						++$i;
						continue;
					}
					$in_block_cm = true;
					++$i;
					continue;
				}

				if ( ( '-' === $ch && '-' === $next && ( $i + 2 >= $len || ctype_space( $line[ $i + 2 ] ) ) ) || '#' === $ch ) {
					// Line comment runs until the next newline. Only break if `fgets` actually reached `\n`!
					if ( "\n" === $line[ $len - 1 ] ) {
						break;
					}
					// If `fgets` hit its 64KB chunk boundary mid-comment, consume to `\n`.
					while ( ! feof( $fp ) ) {
						$rest = fgets( $fp, 65536 );
						if ( false === $rest || "\n" === substr( $rest, -1 ) ) {
							break;
						}
					}
					break;
				}

				if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
					$in_string  = true;
					$quote_char = $ch;
					$buffer    .= $ch;
					continue;
				}

				if ( ';' === $ch ) {
					// Seek stream cursor right after this exact `;` byte in case multiple statements share a line.
					fseek( $fp, $line_start_pos + $i + 1 );
					return $buffer;
				}

				$buffer .= $ch;
			}
		}

		$buffer = trim( $buffer );
		return '' !== $buffer ? $buffer : null;
	}

	/**
	 * Rewrite table identifiers in DDL/DML statements to use the temporary staging prefix (`wpbrtmp_`)
	 * so active WordPress requests and job state options continue functioning during multi-step imports.
	 *
	 * Supports standard prefixes (`wp_`), All-in-One WP Migration's `SERVMASK_PREFIX_` placeholder,
	 * UpdraftPlus/Duplicator/mysqldump statements, and inline FOREIGN KEY `REFERENCES` clauses.
	 *
	 * @param string $sql           Raw SQL statement.
	 * @param string $source_prefix Source DB prefix from manifest (or `SERVMASK_PREFIX_`).
	 * @return string
	 */
	public static function rewrite_statement_for_staging( $sql, $source_prefix ) {
		// Unwrap standalone MySQL executable comments like `/*!40101 SET ... */` or `/*!50001 CREATE VIEW ... */`
		// if the entire statement is one executable comment, otherwise skip pure `/*!40000 ALTER TABLE ... KEYS */` locks.
		if ( preg_match( '/^\s*\/\*!(\d{5})?\s*(.*?)\*\/\s*$/is', $sql, $cm ) ) {
			$inner = trim( $cm[2] );
			if ( '' === $inner ) {
				return '';
			}
			// Skip mysqldump session/variable save-restore comments (`SET @OLD_...`, `SET SQL_MODE=@OLD_...`, `LOCK/UNLOCK`).
			if ( preg_match( '/^(?:SET\s+@|SET\s+(?:NAMES|CHARACTER_SET|SQL_MODE|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|TIME_ZONE|AUTOCOMMIT)\b|LOCK\s+TABLES|UNLOCK\s+TABLES)/i', $inner ) ) {
				return '';
			}
			// Unwrap `/*!50001 CREATE VIEW ... */` or `/*!40000 ALTER TABLE ... */` so table prefix rewriting applies cleanly!
			$sql = $inner;
		}

		// Skip session/transaction locking and mysqldump variable statements that interfere across HTTP requests.
		if ( preg_match( '/^\s*(?:LOCK\s+TABLES|UNLOCK\s+TABLES|START\s+TRANSACTION|BEGIN\b|COMMIT\b|ROLLBACK\b|USE\s+|CREATE\s+DATABASE|SET\s+@|SET\s+(?:SQL_MODE|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|AUTOCOMMIT)\b)/i', $sql ) ) {
			return '';
		}

		// Strip DEFINER clauses on views/triggers so restores never fail when DB user differs between servers.
		if ( false !== stripos( $sql, 'DEFINER' ) ) {
			$sql = preg_replace( '/DEFINER\s*=\s*(?:`[^`]+`|[^\s@]+)\s*@\s*(?:`[^`]+`|[^\s]+)\s+/i', '', $sql );
		}

		// Handle SERVMASK_PREFIX_ placeholder used in All-in-One WP Migration .wpress database.sql files:
		// rewrite DDL/DML table names (`SERVMASK_PREFIX_posts` -> `wpbrtmp_posts`) AND option/usermeta prefix keys
		// (`'SERVMASK_PREFIX_user_roles'`, `'SERVMASK_PREFIX_capabilities'`, `'SERVMASK_PREFIX_user_level'`).
		if ( false !== strpos( $sql, 'SERVMASK_PREFIX_' ) ) {
			return str_replace( 'SERVMASK_PREFIX_', self::TMP_PREFIX, $sql );
		}

		// Fallback auto-detection: if $source_prefix matches nothing or is `'SERVMASK_PREFIX_'` on a dump that uses real prefixes,
		// detect the prefix directly from core WordPress table names in this statement!
		if ( 'SERVMASK_PREFIX_' === $source_prefix ) {
			$source_prefix = '';
		}
		if ( '' === $source_prefix && preg_match( '/^\s*(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO)\s+`?([a-zA-Z0-9_]+_)(?:options|posts|postmeta|users|usermeta|terms|term_taxonomy|term_relationships|comments|commentmeta)`?\b/i', $sql, $auto_m ) ) {
			$source_prefix = $auto_m[1];
		}

		$quoted_prefix = '' !== $source_prefix ? preg_quote( $source_prefix, '/' ) : '';

		// Rewrite table names in DDL/DML header positions (never touching string values inside VALUES (...)).
		if ( '' !== $quoted_prefix ) {
			$matched_prefixed = false;
			$patterns         = array(
				'/^(\s*(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|DROP\s+VIEW(?:\s+IF\s+EXISTS)?|INSERT(?:\s+LOW_PRIORITY|\s+DELAYED|\s+HIGH_PRIORITY)?(?:\s+IGNORE)?\s+INTO|REPLACE(?:\s+LOW_PRIORITY|\s+DELAYED)?\s+INTO|TRUNCATE(?:\s+TABLE)?|ALTER\s+TABLE)\s+)`?' . $quoted_prefix . '([a-zA-Z0-9_]+)`?/i',
				'/^(\s*CREATE(?:\s+OR\s+REPLACE)?(?:\s+ALGORITHM\s*=\s*\w+)?(?:\s+SQL\s+SECURITY\s+\w+)?\s+VIEW\s+)`?' . $quoted_prefix . '([a-zA-Z0-9_]+)`?/i',
			);

			foreach ( $patterns as $regex ) {
				$count = 0;
				$sql   = preg_replace_callback(
					$regex,
					function ( $m ) {
						return $m[1] . '`' . self::TMP_PREFIX . $m[2] . '`';
					},
					$sql,
					1,
					$count
				);
				if ( $count > 0 ) {
					$matched_prefixed = true;
				}
			}

			// Skip non-prefixed tables in the dump so staging never drops or writes directly to live unprefixed DB tables!
			if ( ! $matched_prefixed && preg_match( '/^\s*(?:CREATE\s+TABLE|DROP\s+TABLE|DROP\s+VIEW|CREATE(?:\s+OR\s+REPLACE)?(?:\s+ALGORITHM\s*=\s*\w+)?(?:\s+SQL\s+SECURITY\s+\w+)?\s+VIEW|INSERT\b|REPLACE\b|TRUNCATE\b|ALTER\s+TABLE)\b/i', $sql ) ) {
				return '';
			}

			// Rewrite table references inside CREATE VIEW SELECT body as well.
			if ( preg_match( '/^\s*CREATE(?:\s+OR\s+REPLACE)?(?:\s+ALGORITHM\s*=\s*\w+)?(?:\s+SQL\s+SECURITY\s+\w+)?\s+VIEW\b/i', $sql ) ) {
				$sql = preg_replace( '/`' . $quoted_prefix . '([a-zA-Z0-9_]+)`/', '`' . self::TMP_PREFIX . '$1`', $sql );
			}

			// Also rewrite FOREIGN KEY `REFERENCES \`<source_prefix>table\`` in CREATE/ALTER TABLE DDL!
			if ( preg_match( '/^\s*(?:CREATE\s+TABLE|ALTER\s+TABLE)\b/i', $sql ) && false !== stripos( $sql, 'REFERENCES' ) ) {
				$sql = preg_replace_callback(
					'/(\bREFERENCES\s+)`?' . $quoted_prefix . '([a-zA-Z0-9_]+)`?/i',
					function ( $m ) {
						return $m[1] . '`' . self::TMP_PREFIX . $m[2] . '`';
					},
					$sql
				);
			}
		} else {
			// Empty source table prefix (`$table_prefix = ''` on source site): prepend `wpbrtmp_` to every table identifier in DDL/DML headers.
			$patterns_empty = array(
				'/^(\s*(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|DROP\s+VIEW(?:\s+IF\s+EXISTS)?|INSERT(?:\s+LOW_PRIORITY|\s+DELAYED|\s+HIGH_PRIORITY)?(?:\s+IGNORE)?\s+INTO|REPLACE(?:\s+LOW_PRIORITY|\s+DELAYED)?\s+INTO|TRUNCATE(?:\s+TABLE)?|ALTER\s+TABLE)\s+)`?([a-zA-Z0-9_]+)`?/i',
			);
			foreach ( $patterns_empty as $regex ) {
				$sql = preg_replace_callback(
					$regex,
					function ( $m ) {
						$tbl = $m[2];
						if ( WPBR_Util::starts_with( $tbl, self::TMP_PREFIX ) ) {
							return $m[0];
						}
						return $m[1] . '`' . self::TMP_PREFIX . $tbl . '`';
					},
					$sql,
					1
				);
			}
		}

		return $sql;
	}

	/**
	 * Replace MySQL 8.0-specific collations with universal utf8mb4_unicode_ci when importing onto MariaDB / MySQL 5.7.
	 *
	 * @param string $sql SQL statement.
	 * @return string
	 */
	private static function normalize_collation_for_target( $sql ) {
		$sql = preg_replace( '/utf8mb4_0900_[a-z0-9_]+/i', 'utf8mb4_unicode_ci', $sql );
		$sql = preg_replace( '/utf8mb4_unicode_520_ci/i', 'utf8mb4_unicode_ci', $sql );
		return $sql;
	}

	/**
	 * Perform chunked serialize-safe URL & path replacement across all staged (`wpbrtmp_*`) tables.
	 *
	 * @param array $tables       List of staged table names (`wpbrtmp_*`).
	 * @param int   $table_idx    Current index into $tables.
	 * @param array $cursor       Pagination cursor within current table.
	 * @param array $replacements Map of search => replace pairs.
	 * @param float $time_budget  Max seconds per step.
	 * @return array{done:bool,table_idx:int,cursor:array,updated_rows:int}
	 */
	public static function search_replace_staged_step( array $tables, $table_idx, array $cursor, array $replacements, $time_budget = 7.0 ) {
		global $wpdb;

		if ( empty( $replacements ) || $table_idx >= count( $tables ) ) {
			return array(
				'done'         => true,
				'table_idx'    => count( $tables ),
				'cursor'       => array(),
				'updated_rows' => 0,
			);
		}

		$start_time   = microtime( true );
		$updated_rows = 0;
		$total_tables = count( $tables );

		while ( $table_idx < $total_tables ) {
			$table = $tables[ $table_idx ];
			$res   = self::search_replace_single_table_batch( $table, $cursor, $replacements, 300 );

			$updated_rows += $res['updated'];
			$cursor        = $res['cursor'];

			if ( $res['done'] ) {
				++$table_idx;
				$cursor = array();
			}

			if ( WPBR_Util::time_exceeded( $start_time, $time_budget ) ) {
				break;
			}
		}

		return array(
			'done'         => $table_idx >= $total_tables,
			'table_idx'    => $table_idx,
			'cursor'       => $cursor,
			'updated_rows' => $updated_rows,
		);
	}

	/**
	 * Run serialize-safe search & replace on one batch of rows in a single table.
	 *
	 * @param string $table        Table name.
	 * @param array  $cursor       Cursor state.
	 * @param array  $replacements Search => replace map.
	 * @param int    $batch_size   Batch size.
	 * @return array{done:bool,cursor:array,updated:int}
	 */
	private static function search_replace_single_table_batch( $table, array $cursor, array $replacements, $batch_size = 300 ) {
		global $wpdb;

		$quoted_table = self::quote_ident( $table );

		if ( empty( $cursor['initialized'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$cols = $wpdb->get_results( "SHOW COLUMNS FROM {$quoted_table}", ARRAY_A );
			if ( ! is_array( $cols ) ) {
				return array(
					'done'    => true,
					'cursor'  => $cursor,
					'updated' => 0,
				);
			}

			$pk_cols   = array();
			$text_cols = array();
			$pk_is_int = false;

			foreach ( $cols as $col ) {
				$field = (string) $col['Field'];
				$type  = strtolower( (string) $col['Type'] );
				$key   = strtoupper( (string) $col['Key'] );

				if ( 'PRI' === $key ) {
					$pk_cols[] = $field;
					$pk_is_int = (bool) preg_match( '/^(tiny|small|medium|big)?int\b/', $type );
				}

				if ( preg_match( '/\b(char|varchar|tinytext|text|mediumtext|longtext|json)\b/', $type ) ) {
					// Include `guid` so Elementor / WooCommerce / Media Library attachment GUIDs migrate cleanly to the destination domain.
					if ( 'PRI' !== $key ) {
						$text_cols[] = $field;
					}
				}
			}

			if ( empty( $text_cols ) || empty( $pk_cols ) ) {
				return array(
					'done'    => true,
					'cursor'  => $cursor,
					'updated' => 0,
				);
			}

			$cursor['initialized'] = true;
			$cursor['pk_cols']     = $pk_cols;
			$cursor['int_pk']      = ( 1 === count( $pk_cols ) && $pk_is_int ) ? $pk_cols[0] : '';
			$cursor['text_cols']   = $text_cols;
			$cursor['last_pk']     = null;
			$cursor['offset']      = 0;
		}

		$pk_cols   = $cursor['pk_cols'];
		$int_pk    = $cursor['int_pk'];
		$text_cols = $cursor['text_cols'];

		$select_cols = array_values( array_unique( array_merge( $pk_cols, $text_cols ) ) );
		$quoted_sel  = implode( ', ', array_map( array( __CLASS__, 'quote_ident' ), $select_cols ) );

		if ( '' !== $int_pk ) {
			$q_pk  = self::quote_ident( $int_pk );
			$where = null !== $cursor['last_pk'] ? $wpdb->prepare( "WHERE {$q_pk} > %d", (int) $cursor['last_pk'] ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$query = "SELECT {$quoted_sel} FROM {$quoted_table} {$where} ORDER BY {$q_pk} ASC LIMIT " . (int) $batch_size;
		} else {
			$offset = (int) $cursor['offset'];
			$query  = "SELECT {$quoted_sel} FROM {$quoted_table} LIMIT {$offset}, " . (int) $batch_size;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( empty( $rows ) ) {
			return array(
				'done'    => true,
				'cursor'  => $cursor,
				'updated' => 0,
			);
		}

		$updated = 0;
		foreach ( $rows as $row ) {
			if ( '' !== $int_pk && isset( $row[ $int_pk ] ) ) {
				$cursor['last_pk'] = (int) $row[ $int_pk ];
			}

			$changes = array();
			foreach ( $text_cols as $col ) {
				if ( ! isset( $row[ $col ] ) || '' === $row[ $col ] ) {
					continue;
				}
				$old_val = $row[ $col ];
				$new_val = WPBR_Util::recursive_replace( $replacements, $old_val );
				if ( $new_val !== $old_val ) {
					$changes[ $col ] = $new_val;
				}
			}

			if ( ! empty( $changes ) ) {
				$where_map = array();
				foreach ( $pk_cols as $pk_col ) {
					$where_map[ $pk_col ] = $row[ $pk_col ];
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, $changes, $where_map );
				++$updated;
			}
		}

		$count            = count( $rows );
		$cursor['offset'] = (int) $cursor['offset'] + $count;

		return array(
			'done'    => $count < $batch_size,
			'cursor'  => $cursor,
			'updated' => $updated,
		);
	}

	/**
	 * List all staged `wpbrtmp_*` base tables currently in the database (excluding views unless `$include_views` is true).
	 *
	 * @param bool $include_views Whether to include SQL views.
	 * @return string[]
	 */
	public static function get_staged_tables( $include_views = false ) {
		global $wpdb;

		$like = $wpdb->esc_like( self::TMP_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$tables = array();
		foreach ( $rows as $row ) {
			$name = $row[0];
			$type = isset( $row[1] ) ? strtoupper( (string) $row[1] ) : 'BASE TABLE';
			if ( ! $include_views && 'VIEW' === $type ) {
				continue;
			}
			$tables[] = $name;
		}
		return $tables;
	}

	/**
	 * Atomically swap staged `wpbrtmp_*` tables into the destination `$wpdb->base_prefix` tables,
	 * preserving table-prefix differences (e.g. `wp_` -> `site_`) and updating user_roles / usermeta prefix keys!
	 *
	 * @param string $dest_siteurl   Destination siteurl to enforce after swap.
	 * @param string $dest_home      Destination home URL to enforce after swap.
	 * @param array  $preserve_admin Optional initiator admin user array (`login`, `email`, `pass`) to keep/preserve.
	 * @param array  $manifest       Optional backup manifest (`package.json` / `manifest.json`) for active plugins & theme activation.
	 * @return true|WP_Error
	 */
	public static function finalize_staged_swap( $dest_siteurl, $dest_home, array $preserve_admin = array(), array $manifest = array() ) {
		global $wpdb;

		$staged = self::get_staged_tables( true );
		if ( empty( $staged ) ) {
			return new WP_Error( 'wpbr_no_staged_tables', __( 'No staged database tables were found to finalize.', 'wpbr' ) );
		}

		$dest_prefix = $wpdb->base_prefix;

		// Update prefix-dependent option/usermeta keys inside staged tables BEFORE swapping (e.g. `wp_user_roles` -> `custom_user_roles`).
		self::update_staged_prefix_keys( $dest_prefix );

		// Ensure WP Backup & Restore stays active AND restore theme/plugin activation from `manifest` (`package.json`) if missing in SQL.
		self::ensure_plugin_active_in_staged_options( $dest_siteurl, $dest_home, $manifest );

		// Optionally preserve the current destination administrator account if requested, and re-authenticate cleanly after swap.
		$reauth_user_id = 0;
		if ( ! empty( $preserve_admin['login'] ) && ! empty( $preserve_admin['pass'] ) ) {
			$reauth_user_id = self::ensure_admin_user_in_staged_tables( $preserve_admin, $dest_prefix );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		$old_backup_prefix = 'wpbrold_';
		self::drop_tables_with_prefix( $old_backup_prefix );

		// Inspect all tables and views currently in the database.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$full_rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N );
		$type_map  = array();
		$existing  = array();
		if ( is_array( $full_rows ) ) {
			foreach ( $full_rows as $r ) {
				$type_map[ $r[0] ] = isset( $r[1] ) ? strtoupper( (string) $r[1] ) : 'BASE TABLE';
				$existing[ $r[0] ] = true;
			}
		}

		$rename_pairs     = array();
		$old_to_drop      = array();
		$swapped_dest_set = array();

		foreach ( $staged as $tmp_table ) {
			$suffix     = substr( $tmp_table, strlen( self::TMP_PREFIX ) );
			$dest_table = $dest_prefix . $suffix;

			if ( isset( $type_map[ $tmp_table ] ) && 'VIEW' === $type_map[ $tmp_table ] ) {
				// Views are recreated after base tables are swapped.
				continue;
			}

			$swapped_dest_set[ $dest_table ] = true;

			if ( isset( $existing[ $dest_table ] ) ) {
				if ( isset( $type_map[ $dest_table ] ) && 'VIEW' === $type_map[ $dest_table ] ) {
					$q_dest = self::quote_ident( $dest_table );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( "DROP VIEW IF EXISTS {$q_dest}" );
				} else {
					$old_table      = $old_backup_prefix . $suffix;
					$rename_pairs[] = self::quote_ident( $dest_table ) . ' TO ' . self::quote_ident( $old_table );
					$old_to_drop[]  = $old_table;
				}
			}

			$rename_pairs[] = self::quote_ident( $tmp_table ) . ' TO ' . self::quote_ident( $dest_table );
		}

		if ( ! empty( $rename_pairs ) ) {
			$rename_sql = 'RENAME TABLE ' . implode( ', ', $rename_pairs );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$res = $wpdb->query( $rename_sql );
			if ( false === $res ) {
				return new WP_Error(
					'wpbr_swap_failed',
					sprintf(
						/* translators: %s: database error */
						__( 'Atomic database table swap failed: %s', 'wpbr' ),
						$wpdb->last_error
					)
				);
			}
		}

		// Drop old replaced tables AND any orphan destination tables (with `$dest_prefix`) that did not exist in the backup.
		foreach ( array_keys( $existing ) as $existing_table ) {
			if (
				'' !== $dest_prefix &&
				WPBR_Util::starts_with( $existing_table, $dest_prefix ) &&
				! WPBR_Util::starts_with( $existing_table, self::TMP_PREFIX ) &&
				! WPBR_Util::starts_with( $existing_table, $old_backup_prefix ) &&
				! isset( $swapped_dest_set[ $existing_table ] )
			) {
				$q_extra = self::quote_ident( $existing_table );
				if ( isset( $type_map[ $existing_table ] ) && 'VIEW' === $type_map[ $existing_table ] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( "DROP VIEW IF EXISTS {$q_extra}" );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( "DROP TABLE IF EXISTS {$q_extra}" );
				}
			}
		}

		foreach ( $old_to_drop as $old_table ) {
			$q_old = self::quote_ident( $old_table );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS {$q_old}" );
		}

		// Recreate any staged views with destination table references and drop staged views.
		foreach ( $staged as $tmp_table ) {
			if ( isset( $type_map[ $tmp_table ] ) && 'VIEW' === $type_map[ $tmp_table ] ) {
				$suffix     = substr( $tmp_table, strlen( self::TMP_PREFIX ) );
				$dest_view  = $dest_prefix . $suffix;
				$q_tmp      = self::quote_ident( $tmp_table );
				$q_dest_v   = self::quote_ident( $dest_view );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$view_row = $wpdb->get_row( "SHOW CREATE VIEW {$q_tmp}", ARRAY_N );
				if ( is_array( $view_row ) && ! empty( $view_row[1] ) ) {
					$view_sql = preg_replace( '/DEFINER=`[^`]+`@`[^`]+`\s+/i', '', $view_row[1] );
					$view_sql = str_replace( self::TMP_PREFIX, $dest_prefix, $view_sql );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( "DROP TABLE IF EXISTS {$q_dest_v}" );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( "DROP VIEW IF EXISTS {$q_dest_v}" );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$wpdb->query( $view_sql );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "DROP VIEW IF EXISTS {$q_tmp}" );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		// Refresh auth cookies against the newly swapped users/usermeta tables so the admin stays signed in!
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && function_exists( 'wp_set_auth_cookie' ) && ! headers_sent() ) {
			$target_uid = $reauth_user_id;
			if ( $target_uid <= 0 ) {
				$target_uid = self::find_first_admin_user_id( $dest_prefix );
			}
			if ( $target_uid > 0 ) {
				wp_set_current_user( $target_uid );
				wp_set_auth_cookie( $target_uid, true );
			}
		}

		return true;
	}

	/**
	 * Update table-prefix-bound option names (`*_user_roles`) and usermeta keys (`*_capabilities`, `*_user_level`)
	 * inside staged tables when migrating between sites with different `$table_prefix` values.
	 *
	 * @param string $dest_prefix Destination `$wpdb->base_prefix`.
	 */
	private static function update_staged_prefix_keys( $dest_prefix ) {
		global $wpdb;

		$options_table  = self::TMP_PREFIX . 'options';
		$usermeta_table = self::TMP_PREFIX . 'usermeta';

		$q_options = self::quote_ident( $options_table );
		// Detect source prefix from `*_user_roles` option in staged options table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$role_opt   = $wpdb->get_var( "SELECT `option_name` FROM {$q_options} WHERE `option_name` LIKE '%\\_user\\_roles' LIMIT 1" );
		$old_prefix = '';
		if ( is_string( $role_opt ) && WPBR_Util::ends_with( $role_opt, 'user_roles' ) ) {
			$old_prefix = substr( $role_opt, 0, -strlen( 'user_roles' ) );
		}

		// Update options table `*_user_roles` -> `{$dest_prefix}user_roles` AND any other `wpbrtmp_*` prefixed option names!
		if ( '' !== $old_prefix && $old_prefix !== $dest_prefix ) {
			$opt_like    = $wpdb->esc_like( $old_prefix ) . '%';
			$opt_old_len = strlen( $old_prefix ) + 1;
			// If `$old_prefix` is `wpbrtmp_` (from `SERVMASK_PREFIX_`), rewrite ALL `wpbrtmp_*` option names (e.g. `wpbrtmp_user_roles`).
			if ( self::TMP_PREFIX === $old_prefix ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$q_options} SET `option_name` = CONCAT(%s, SUBSTRING(`option_name`, %d)) WHERE `option_name` LIKE %s",
						$dest_prefix,
						$opt_old_len,
						$opt_like
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$options_table,
					array( 'option_name' => $dest_prefix . 'user_roles' ),
					array( 'option_name' => $role_opt )
				);
			}
		}

		// Update usermeta keys starting with `$old_prefix` OR `wpbrtmp_` (`wp_capabilities`, `wp_user_level`, `wpbrtmp_capabilities`, etc.).
		$q_usermeta = self::quote_ident( $usermeta_table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_usermeta = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $usermeta_table ) );
		if ( $has_usermeta ) {
			$prefixes_to_fix = array_unique( array_filter( array( $old_prefix, self::TMP_PREFIX ) ) );
			foreach ( $prefixes_to_fix as $pfx ) {
				if ( '' === $pfx || $pfx === $dest_prefix ) {
					continue;
				}
				$like    = $wpdb->esc_like( $pfx ) . '%';
				$old_len = strlen( $pfx ) + 1;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$q_usermeta} SET `meta_key` = CONCAT(%s, SUBSTRING(`meta_key`, %d)) WHERE `meta_key` LIKE %s",
						$dest_prefix,
						$old_len,
						$like
					)
				);
			}
		}
	}

	/**
	 * Guarantee `siteurl`, `home`, restored theme (`template`/`stylesheet`), and `active_plugins` inside the staged options table.
	 *
	 * @param string $dest_siteurl Destination WordPress URL.
	 * @param string $dest_home    Destination Home URL.
	 * @param array  $manifest     Optional manifest (`active_plugins`, `stylesheet`, `template`).
	 */
	private static function ensure_plugin_active_in_staged_options( $dest_siteurl, $dest_home, array $manifest = array() ) {
		global $wpdb;

		$options_table = self::TMP_PREFIX . 'options';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) );
		if ( ! $exists ) {
			return;
		}

		if ( '' !== $dest_siteurl ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $options_table, array( 'option_value' => untrailingslashit( $dest_siteurl ) ), array( 'option_name' => 'siteurl' ) );
		}
		if ( '' !== $dest_home ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $options_table, array( 'option_value' => untrailingslashit( $dest_home ) ), array( 'option_name' => 'home' ) );
		}

		$q_options = self::quote_ident( $options_table );

		// Activate restored theme from `.wpress` `package.json` (`Stylesheet` / `Template` or `WordPress.Stylesheet` / `WordPress.Template`),
		// OR auto-recover if `stylesheet`/`template` in SQL is empty (`''`)!
		$themes_root = function_exists( 'get_theme_root' ) ? WPBR_Util::normalize_path( get_theme_root() ) : ( WPBR_Util::normalize_path( WP_CONTENT_DIR ) . '/themes' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$db_sheet = $wpdb->get_var( "SELECT `option_value` FROM {$q_options} WHERE `option_name` = 'stylesheet' LIMIT 1" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$db_tmpl  = $wpdb->get_var( "SELECT `option_value` FROM {$q_options} WHERE `option_name` = 'template' LIMIT 1" );

		$target_sheet = '';
		$target_tmpl  = '';

		if ( ! empty( $manifest['stylesheet'] ) ) {
			$cand_s = basename( str_replace( '\\', '/', (string) $manifest['stylesheet'] ) );
			$cand_t = ! empty( $manifest['template'] ) ? basename( str_replace( '\\', '/', (string) $manifest['template'] ) ) : $cand_s;
			if ( '' !== $cand_s && is_dir( $themes_root . '/' . $cand_s ) ) {
				$target_sheet = $cand_s;
				$target_tmpl  = is_dir( $themes_root . '/' . $cand_t ) ? $cand_t : $cand_s;
			}
		}

		// Check if DB already has a valid existing theme when manifest didn't specify one.
		if ( '' === $target_sheet && is_string( $db_sheet ) && '' !== trim( $db_sheet ) && is_dir( $themes_root . '/' . trim( $db_sheet ) ) ) {
			$target_sheet = trim( $db_sheet );
			$target_tmpl  = ( is_string( $db_tmpl ) && '' !== trim( $db_tmpl ) && is_dir( $themes_root . '/' . trim( $db_tmpl ) ) ) ? trim( $db_tmpl ) : $target_sheet;
		}

		// Fallback auto-discovery: if `stylesheet` is STILL empty or points to a missing folder (causing a completely blank white screen!),
		// check `theme_mods_*` in staged options first, then scan `wp-content/themes/`!
		if ( '' === $target_sheet ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$mod_rows = $wpdb->get_col( "SELECT `option_name` FROM {$q_options} WHERE `option_name` LIKE 'theme\\_mods\\_%'" );
			if ( is_array( $mod_rows ) ) {
				foreach ( $mod_rows as $mod_opt ) {
					$slug = substr( (string) $mod_opt, strlen( 'theme_mods_' ) );
					if ( '' !== $slug && is_dir( $themes_root . '/' . $slug ) && is_file( $themes_root . '/' . $slug . '/style.css' ) ) {
						$target_sheet = $slug;
						break;
					}
				}
			}
		}

		if ( '' === $target_sheet && is_dir( $themes_root ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$theme_dirs = @scandir( $themes_root );
			if ( is_array( $theme_dirs ) ) {
				$non_default = '';
				$any_valid   = '';
				foreach ( $theme_dirs as $td ) {
					if ( '.' === $td || '..' === $td || ! is_dir( $themes_root . '/' . $td ) || ! is_file( $themes_root . '/' . $td . '/style.css' ) ) {
						continue;
					}
					if ( '' === $any_valid ) {
						$any_valid = $td;
					}
					if ( 0 !== strpos( $td, 'twenty' ) ) {
						$non_default = $td;
						break;
					}
				}
				$target_sheet = '' !== $non_default ? $non_default : $any_valid;
			}
		}

		// Detect parent `Template:` header from `style.css` if `$target_tmpl` wasn't explicitly set (child theme support!).
		if ( '' !== $target_sheet && '' === $target_tmpl ) {
			$target_tmpl = $target_sheet;
			$style_file  = $themes_root . '/' . $target_sheet . '/style.css';
			if ( is_file( $style_file ) && is_readable( $style_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
				$style_head = (string) @file_get_contents( $style_file, false, null, 0, 8192 );
				if ( preg_match( '/^[ \t\/*#@]*Template\s*:\s*([^\r\n*]+)/mi', $style_head, $tm ) ) {
					$parent_slug = trim( $tm[1] );
					if ( '' !== $parent_slug && is_dir( $themes_root . '/' . $parent_slug ) ) {
						$target_tmpl = $parent_slug;
					}
				}
			}
		}

		if ( '' !== $target_sheet ) {
			if ( null === $db_sheet ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $options_table, array( 'option_name' => 'stylesheet', 'option_value' => $target_sheet, 'autoload' => 'yes' ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $options_table, array( 'option_value' => $target_sheet ), array( 'option_name' => 'stylesheet' ) );
			}

			if ( null === $db_tmpl ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $options_table, array( 'option_name' => 'template', 'option_value' => $target_tmpl, 'autoload' => 'yes' ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $options_table, array( 'option_value' => $target_tmpl ), array( 'option_name' => 'template' ) );
			}
		}

		// Ensure all plugins listed in `.wpress` `package.json` `Plugins` (that exist on disk) + WP Backup & Restore are active,
		// while skipping SSL-redirect / login-hider / firewall plugins that break migrated sites on HTTP or local/new domains!
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$raw_active = $wpdb->get_var( "SELECT `option_value` FROM {$q_options} WHERE `option_name` = 'active_plugins' LIMIT 1" );
		$plugins    = is_string( $raw_active ) ? WPBR_Util::safe_unserialize( $raw_active ) : array();
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		$plugins_root = defined( 'WP_PLUGIN_DIR' ) ? WPBR_Util::normalize_path( WP_PLUGIN_DIR ) : ( WPBR_Util::normalize_path( WP_CONTENT_DIR ) . '/plugins' );

		// Merge plugins from `.wpress` `package.json` `Plugins` array (All-in-One WP Migration exports `active_plugins` as `a:0:{}` in SQL!).
		if ( ! empty( $manifest['active_plugins'] ) && is_array( $manifest['active_plugins'] ) ) {
			foreach ( $manifest['active_plugins'] as $pkg_plugin ) {
				$pkg_plugin = ltrim( str_replace( '\\', '/', (string) $pkg_plugin ), '/' );
				if ( '' !== $pkg_plugin && is_file( $plugins_root . '/' . $pkg_plugin ) && ! in_array( $pkg_plugin, $plugins, true ) ) {
					$plugins[] = $pkg_plugin;
				}
			}
		}

		$is_dest_https = ( 0 === stripos( (string) $dest_home, 'https://' ) ) || ( function_exists( 'is_ssl' ) && is_ssl() );
		$skip_slugs    = array(
			'invisible-recaptcha',
			'wps-hide-login',
			'hide-my-wp',
			'hide-my-wordpress',
			'lockdown-wp-admin',
			'rename-wp-login',
			'wp-simple-firewall',
			'wordpress-mu-domain-mapping',
			'wordpress-starter',
		);
		if ( ! $is_dest_https ) {
			$skip_slugs[] = 'really-simple-ssl';
			$skip_slugs[] = 'wordpress-https';
			$skip_slugs[] = 'wp-force-ssl';
			$skip_slugs[] = 'force-https-littlebizzy';
			// Also disable WooCommerce forced SSL checkout when destination is HTTP.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $options_table, array( 'option_value' => 'no' ), array( 'option_name' => 'woocommerce_force_ssl_checkout' ) );
		}

		// Filter out missing plugins and migration-hostile lock/SSL redirect plugins while keeping WP Backup & Restore active.
		$valid_plugins = array();
		foreach ( $plugins as $plg ) {
			$plg  = ltrim( str_replace( '\\', '/', (string) $plg ), '/' );
			$slug = false !== strpos( $plg, '/' ) ? strtolower( dirname( $plg ) ) : strtolower( basename( $plg, '.php' ) );
			if ( in_array( $slug, $skip_slugs, true ) ) {
				continue;
			}
			if ( WPBR_PLUGIN_BASENAME === $plg || is_file( $plugins_root . '/' . $plg ) ) {
				$valid_plugins[] = $plg;
			}
		}
		if ( ! in_array( WPBR_PLUGIN_BASENAME, $valid_plugins, true ) ) {
			$valid_plugins[] = WPBR_PLUGIN_BASENAME;
		}

		$valid_plugins = array_values( array_unique( $valid_plugins ) );
		sort( $valid_plugins );

		if ( null === $raw_active ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$options_table,
				array(
					'option_name'  => 'active_plugins',
					'option_value' => serialize( $valid_plugins ),
					'autoload'     => 'yes',
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$options_table,
				array( 'option_value' => serialize( $valid_plugins ) ),
				array( 'option_name' => 'active_plugins' )
			);
		}

		// Clear stale custom `upload_path` / `upload_url_path` from old host filesystem paths so restored media loads properly!
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $options_table, array( 'option_value' => '' ), array( 'option_name' => 'upload_path' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $options_table, array( 'option_value' => '' ), array( 'option_name' => 'upload_url_path' ) );
	}

	/**
	 * Ensure an administrator account matching `$preserve_admin` exists in `wpbrtmp_users` / `wpbrtmp_usermeta`
	 * (or return matching restored admin ID) so the user performing the restore does not get locked out.
	 *
	 * @param array  $preserve_admin Array with `login`, `email`, `pass`.
	 * @param string $dest_prefix    Destination `$wpdb->base_prefix`.
	 * @return int Restored/preserved user ID in the new `users` table (0 if unavailable).
	 */
	private static function ensure_admin_user_in_staged_tables( array $preserve_admin, $dest_prefix ) {
		global $wpdb;

		$users_table    = self::TMP_PREFIX . 'users';
		$usermeta_table = self::TMP_PREFIX . 'usermeta';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_users = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $users_table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_meta = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $usermeta_table ) );
		if ( ! $has_users || ! $has_meta ) {
			return 0;
		}

		$q_users = self::quote_ident( $users_table );
		$login   = (string) $preserve_admin['login'];
		$email   = isset( $preserve_admin['email'] ) ? (string) $preserve_admin['email'] : '';
		$pass    = (string) $preserve_admin['pass'];

		// Check if user_login or user_email already exists in the restored users table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT `ID` FROM {$q_users} WHERE `user_login` = %s LIMIT 1", $login ) );
		if ( $existing_id <= 0 && '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT `ID` FROM {$q_users} WHERE `user_email` = %s LIMIT 1", $email ) );
		}

		$cap_key   = $dest_prefix . 'capabilities';
		$level_key = $dest_prefix . 'user_level';
		$admin_cap = serialize( array( 'administrator' => true ) );

		if ( $existing_id > 0 ) {
			// Ensure existing matching user has administrator capabilities on the destination prefix.
			$q_meta = self::quote_ident( $usermeta_table );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$has_cap = $wpdb->get_var( $wpdb->prepare( "SELECT `umeta_id` FROM {$q_meta} WHERE `user_id` = %d AND `meta_key` = %s LIMIT 1", $existing_id, $cap_key ) );
			if ( ! $has_cap ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert(
					$usermeta_table,
					array(
						'user_id'    => $existing_id,
						'meta_key'   => $cap_key,
						'meta_value' => $admin_cap,
					)
				);
			}
			return $existing_id;
		}

		// Insert current destination admin user so they can stay logged in with their current credentials if backup had a different admin username.
		$nicename = sanitize_title( $login );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$users_table,
			array(
				'user_login'          => $login,
				'user_pass'           => $pass,
				'user_nicename'       => $nicename ? $nicename : 'admin',
				'user_email'          => $email,
				'user_url'            => '',
				'user_registered'     => gmdate( 'Y-m-d H:i:s' ),
				'user_activation_key' => '',
				'user_status'         => 0,
				'display_name'        => $login,
			)
		);

		if ( ! $inserted ) {
			return 0;
		}

		$new_uid = (int) $wpdb->insert_id;
		if ( $new_uid > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$usermeta_table,
				array(
					'user_id'    => $new_uid,
					'meta_key'   => $cap_key,
					'meta_value' => $admin_cap,
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$usermeta_table,
				array(
					'user_id'    => $new_uid,
					'meta_key'   => $level_key,
					'meta_value' => '10',
				)
			);
		}

		return $new_uid;
	}

	/**
	 * Find the first administrator user ID in the newly swapped destination tables.
	 *
	 * @param string $dest_prefix Destination `$wpdb->base_prefix`.
	 * @return int
	 */
	private static function find_first_admin_user_id( $dest_prefix ) {
		global $wpdb;

		$usermeta_table = $dest_prefix . 'usermeta';
		$q_meta         = self::quote_ident( $usermeta_table );
		$cap_key        = $dest_prefix . 'capabilities';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$uid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT `user_id` FROM {$q_meta} WHERE `meta_key` = %s AND `meta_value` LIKE %s ORDER BY `user_id` ASC LIMIT 1",
				$cap_key,
				'%administrator%'
			)
		);
		return $uid > 0 ? $uid : 0;
	}

	/**
	 * Drop all tables matching a given prefix (used for cleaning up `wpbrtmp_` or `wpbrold_` tables).
	 *
	 * @param string $prefix Prefix to drop.
	 */
	public static function drop_tables_with_prefix( $prefix = self::TMP_PREFIX ) {
		global $wpdb;

		if ( '' === $prefix ) {
			return;
		}

		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
		if ( empty( $rows ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		foreach ( $rows as $row ) {
			$name = $row[0];
			$type = isset( $row[1] ) ? strtoupper( (string) $row[1] ) : 'BASE TABLE';
			$q    = self::quote_ident( $name );
			if ( 'VIEW' === $type ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "DROP VIEW IF EXISTS {$q}" );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "DROP TABLE IF EXISTS {$q}" );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
	}

	/**
	 * Detect source siteurl, home URL, and table prefix directly from an SQL file if `manifest.json` is absent.
	 *
	 * @param string $sql_file Path to SQL dump.
	 * @return array{site_url:string,home_url:string,table_prefix:string}
	 */
	public static function sniff_sql_metadata( $sql_file ) {
		$meta = array(
			'site_url'     => '',
			'home_url'     => '',
			'table_prefix' => '',
		);

		if ( ! is_file( $sql_file ) || ! is_readable( $sql_file ) ) {
			return $meta;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $sql_file, 'rb' );
		if ( ! $fp ) {
			return $meta;
		}

		$bytes_read = 0;
		$max_scan   = 32 * 1024 * 1024; // Scan up to 32 MB for table prefix & options metadata.

		while ( ! feof( $fp ) && $bytes_read < $max_scan ) {
			$line = fgets( $fp, 65536 );
			if ( false === $line ) {
				break;
			}
			$bytes_read += strlen( $line );

			if ( '' === $meta['table_prefix'] ) {
				if ( false !== strpos( $line, 'SERVMASK_PREFIX_' ) ) {
					$meta['table_prefix'] = 'SERVMASK_PREFIX_';
				} elseif ( preg_match( '/(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+`?([a-zA-Z0-9_]*?)(?:options|posts|users|usermeta|postmeta|terms)`?\b/i', $line, $m ) ) {
					$meta['table_prefix'] = $m[1];
				}
			}

			if ( '' === $meta['site_url'] && preg_match( "/'siteurl'\s*,\s*'((?:\\\\'|''|[^'])*)'/", $line, $m ) ) {
				$meta['site_url'] = str_replace( array( "\\'", "''", '\\\\' ), array( "'", "'", '\\' ), $m[1] );
			}
			if ( '' === $meta['home_url'] && preg_match( "/'home'\s*,\s*'((?:\\\\'|''|[^'])*)'/", $line, $m ) ) {
				$meta['home_url'] = str_replace( array( "\\'", "''", '\\\\' ), array( "'", "'", '\\' ), $m[1] );
			}

			if ( '' !== $meta['table_prefix'] && '' !== $meta['site_url'] && '' !== $meta['home_url'] ) {
				break;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( '' === $meta['home_url'] && '' !== $meta['site_url'] ) {
			$meta['home_url'] = $meta['site_url'];
		}

		return $meta;
	}

	/**
	 * Query `siteurl` and `home` directly from the staged `wpbrtmp_options` table after SQL import.
	 *
	 * @return array{site_url:string,home_url:string}
	 */
	public static function read_staged_urls() {
		global $wpdb;

		$result = array(
			'site_url' => '',
			'home_url' => '',
		);

		$options_table = self::TMP_PREFIX . 'options';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) );
		if ( ! $exists ) {
			return $result;
		}

		$q_options = self::quote_ident( $options_table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT `option_name`, `option_value` FROM {$q_options} WHERE `option_name` IN ('siteurl', 'home')", ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( 'siteurl' === $row['option_name'] && ! empty( $row['option_value'] ) ) {
					$result['site_url'] = untrailingslashit( trim( (string) $row['option_value'] ) );
				} elseif ( 'home' === $row['option_name'] && ! empty( $row['option_value'] ) ) {
					$result['home_url'] = untrailingslashit( trim( (string) $row['option_value'] ) );
				}
			}
		}

		if ( '' === $result['home_url'] && '' !== $result['site_url'] ) {
			$result['home_url'] = $result['site_url'];
		}
		if ( '' === $result['site_url'] && '' !== $result['home_url'] ) {
			$result['site_url'] = $result['home_url'];
		}

		return $result;
	}

	/**
	 * Escape a MySQL identifier with backticks.
	 *
	 * @param string $ident Column or table identifier.
	 * @return string
	 */
	public static function quote_ident( $ident ) {
		return '`' . str_replace( '`', '``', (string) $ident ) . '`';
	}

	/**
	 * Escape string literal for SQL single-quoted string safely (binary/UTF-8 safe, independent of wpdb placeholder quirks).
	 *
	 * @param string $str Raw string.
	 * @return string
	 */
	public static function escape_sql_value( $str ) {
		return strtr(
			$str,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}
}
