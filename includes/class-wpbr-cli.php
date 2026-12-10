<?php
/**
 * WP-CLI commands for WP Backup & Restore (`wp wpbr export`, `wp wpbr import`, `wp wpbr backups`).
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_CLI_Command' ) ) {
	return;
}

/**
 * Export, import, and manage full-site WordPress backups (.zip and .wpress).
 */
class WPBR_CLI extends WP_CLI_Command {

	/**
	 * Register WP-CLI `wp wpbr` command namespace.
	 */
	public static function register() {
		WP_CLI::add_command( 'wpbr', __CLASS__ );
	}

	/**
	 * Export the WordPress site to a `.zip` backup file.
	 *
	 * ## OPTIONS
	 *
	 * [--out=<path>]
	 * : Optional output `.zip` file path. Defaults to `wp-content/uploads/wpbr-backups/`.
	 *
	 * [--no-media]
	 * : Exclude `wp-content/uploads` media library.
	 *
	 * [--no-themes]
	 * : Exclude all themes.
	 *
	 * [--no-inactive-themes]
	 * : Exclude inactive themes.
	 *
	 * [--no-plugins]
	 * : Exclude all plugins.
	 *
	 * [--no-inactive-plugins]
	 * : Exclude inactive plugins.
	 *
	 * [--no-mu-plugins]
	 * : Exclude must-use plugins.
	 *
	 * [--no-cache]
	 * : Exclude cache directories.
	 *
	 * [--no-spam-comments]
	 * : Exclude spam and trashed comments.
	 *
	 * [--no-revisions]
	 * : Exclude post revisions.
	 *
	 * [--no-transients]
	 * : Exclude transients from options table.
	 *
	 * [--no-database]
	 * : Exclude SQL database dump (files only).
	 *
	 * [--no-files]
	 * : Exclude WordPress files (database only).
	 *
	 * [--exclude=<paths>]
	 * : Comma-separated relative paths or patterns to exclude.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpbr export
	 *     wp wpbr export --out=/tmp/site.zip --no-media --no-spam-comments
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative flags.
	 */
	public function export( $args, $assoc_args ) {
		// Note: WP-CLI parses `--no-<flag>` as `$assoc_args['<flag>'] === false`!
		// Handle both `--no-media` (`media === false`) and explicit `--no-media=1` cleanly.
		$is_excluded = function ( $positive_key, $no_key ) use ( $assoc_args ) {
			if ( isset( $assoc_args[ $positive_key ] ) && false === $assoc_args[ $positive_key ] ) {
				return true;
			}
			return ! empty( $assoc_args[ $no_key ] );
		};

		$options = array(
			'exclude_media'            => $is_excluded( 'media', 'no-media' ),
			'exclude_themes'           => $is_excluded( 'themes', 'no-themes' ),
			'exclude_inactive_themes'  => $is_excluded( 'inactive-themes', 'no-inactive-themes' ),
			'exclude_plugins'          => $is_excluded( 'plugins', 'no-plugins' ),
			'exclude_inactive_plugins' => $is_excluded( 'inactive-plugins', 'no-inactive-plugins' ),
			'exclude_mu_plugins'       => $is_excluded( 'mu-plugins', 'no-mu-plugins' ),
			'exclude_cache'            => $is_excluded( 'cache', 'no-cache' ),
			'exclude_spam_comments'    => $is_excluded( 'spam-comments', 'no-spam-comments' ),
			'exclude_revisions'        => $is_excluded( 'revisions', 'no-revisions' ),
			'exclude_transients'       => $is_excluded( 'transients', 'no-transients' ),
			'exclude_database'         => $is_excluded( 'database', 'no-database' ),
			'exclude_files'            => $is_excluded( 'files', 'no-files' ),
		);

		if ( ! empty( $assoc_args['exclude'] ) ) {
			$options['exclude_paths'] = array_map( 'trim', explode( ',', (string) $assoc_args['exclude'] ) );
		}

		$out   = isset( $assoc_args['out'] ) ? (string) $assoc_args['out'] : '';
		$state = WPBR_Exporter::start( $options, $out );

		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}

		$job_id = $state['job_id'];
		WP_CLI::log( 'Starting WP Backup & Restore export...' );

		while ( empty( $state['done'] ) ) {
			$state = WPBR_Exporter::step( $job_id, 60.0 );
			if ( is_wp_error( $state ) ) {
				WP_CLI::error( $state->get_error_message() );
			}
			WP_CLI::log( sprintf( '[%3d%%] %s', $state['progress'], $state['message'] ) );
		}

		$target_path = '' !== $out ? WPBR_Util::normalize_path( $out ) : ( WPBR_FS::get_backups_dir() . '/' . $state['filename'] );
		WP_CLI::success( sprintf( 'Backup exported to %s (%s)', $target_path, $state['size_formatted'] ) );
	}

	/**
	 * Import and restore a `.zip` or `.wpress` backup archive.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to backup `.zip` or `.wpress` file (or filename inside `wpbr-backups/`).
	 *
	 * [--yes]
	 * : Skip interactive confirmation prompt.
	 *
	 * [--password=<password>]
	 * : Decryption password for encrypted `.wpress` backups.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpbr import /path/to/backup.zip --yes
	 *     wp wpbr import site-backup.wpress --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative flags.
	 */
	public function import( $args, $assoc_args ) {
		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'Please specify a .zip or .wpress backup file to import.' );
		}

		$resolved = WPBR_Importer::resolve_server_backup_path( $args[0] );
		if ( is_wp_error( $resolved ) ) {
			WP_CLI::error( $resolved->get_error_message() );
		}

		$preflight = WPBR_Importer::prepare_from_path( $resolved );
		if ( is_wp_error( $preflight ) ) {
			WP_CLI::error( $preflight->get_error_message() );
		}

		WP_CLI::log( sprintf( 'Backup File     : %s (%s, %s)', $preflight['filename'], $preflight['format'], $preflight['archive_size_human'] ) );
		WP_CLI::log( sprintf( 'Source URL      : %s', $preflight['source_url'] ) );
		WP_CLI::log( sprintf( 'Destination URL : %s', $preflight['destination_url'] ) );
		WP_CLI::log( sprintf( 'Files           : %d | Database: %s', $preflight['files_count'], $preflight['has_database'] ? 'Yes' : 'No' ) );

		WP_CLI::confirm( 'Proceed with restoring this backup? Current database and site files will be replaced.', $assoc_args );

		$job_id    = $preflight['job_id'];
		$password  = isset( $assoc_args['password'] ) ? (string) $assoc_args['password'] : null;
		$state     = array( 'done' => false );
		$first_run = true;

		while ( empty( $state['done'] ) ) {
			$state     = WPBR_Importer::step( $job_id, 60.0, null, $first_run ? $password : null );
			$first_run = false;
			if ( is_wp_error( $state ) ) {
				WP_CLI::error( $state->get_error_message() );
			}
			WP_CLI::log( sprintf( '[%3d%%] %s', $state['progress'], $state['message'] ) );
		}

		WP_CLI::success( 'Site restore completed!' );
	}

	/**
	 * List backups stored in `wp-content/uploads/wpbr-backups/`.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (`table`, `json`, `csv`, `yaml`).
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpbr backups
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative flags.
	 */
	public function backups( $args, $assoc_args ) {
		$items = WPBR_Backups::list_backups();
		if ( empty( $items ) ) {
			WP_CLI::log( 'No backups stored in ' . WPBR_FS::get_backups_dir() );
			return;
		}

		$rows = array();
		foreach ( $items as $item ) {
			$rows[] = array(
				'filename' => $item['filename'],
				'format'   => $item['format'],
				'size'     => $item['size_formatted'],
				'created'  => $item['date_formatted'],
			);
		}

		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		\WP_CLI\Utils\format_items( $format, $rows, array( 'filename', 'format', 'size', 'created' ) );
	}
}
