<?php
/**
 * Plugin Name:       WP Backup & Restore
 * Plugin URI:        https://example.com/wp-backup-restore
 * Description:       Export, import, backup, and migrate your entire WordPress site — database, media, themes, and plugins — in a single click. No size limits.
 * Version:           1.0.7
 * Author:            WP Backup & Restore
 * Author URI:        https://example.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpbr
 * Domain Path:       /languages
 * Requires at least: 5.2
 * Requires PHP:      7.2
 * Network:           true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPBR_VERSION', '1.0.7' );
define( 'WPBR_PLUGIN_FILE', __FILE__ );
define( 'WPBR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPBR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPBR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WPBR_MIN_PHP', '7.2' );
define( 'WPBR_MIN_WP', '5.2' );

/**
 * Minimum requirements check.
 */
function wpbr_requirements_met() {
	if ( version_compare( PHP_VERSION, WPBR_MIN_PHP, '<' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: current PHP version */
					__( 'WPBR requires PHP %1$s or higher. You are running PHP %2$s.', 'wpbr' ),
					WPBR_MIN_PHP,
					PHP_VERSION
				)
			);
			echo '</p></div>';
		} );
		return false;
	}

	global $wp_version;
	if ( version_compare( $wp_version, WPBR_MIN_WP, '<' ) ) {
		add_action( 'admin_notices', function () use ( $wp_version ) {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required WP version, 2: current WP version */
					__( 'WPBR requires WordPress %1$s or higher. You are running WordPress %2$s.', 'wpbr' ),
					WPBR_MIN_WP,
					$wp_version
				)
			);
			echo '</p></div>';
		} );
		return false;
	}

	return true;
}

/**
 * Load plugin classes.
 */
function wpbr_load() {
	if ( ! wpbr_requirements_met() ) {
		return;
	}

	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-util.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-fs.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-db.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-archive.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-wpress.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-exporter.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-importer.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-backups.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-ajax.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-admin.php';

	WPBR_Admin::init();
	WPBR_Ajax::init();

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-cli.php';
		WPBR_CLI::register();
	}
}
add_action( 'plugins_loaded', 'wpbr_load' );

/**
 * Activation hook: create backups directory and protect it.
 */
function wpbr_activate() {
	if ( ! wpbr_requirements_met() ) {
		return;
	}
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-util.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-fs.php';
	WPBR_FS::ensure_backups_dir();
	WPBR_FS::protect_backups_dir();
}
register_activation_hook( __FILE__, 'wpbr_activate' );

/**
 * Deactivation hook: clear active locks and temporary work directories.
 */
function wpbr_deactivate() {
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-util.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-fs.php';
	require_once WPBR_PLUGIN_DIR . 'includes/class-wpbr-db.php';
	WPBR_Util::release_lock();
	WPBR_FS::cleanup_stale_tmp( 0 );
	WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );
}
register_deactivation_hook( __FILE__, 'wpbr_deactivate' );

/**
 * Add settings link on plugins page.
 */
function wpbr_plugin_action_links( $links ) {
	$export_url  = is_multisite() && is_network_admin() ? network_admin_url( 'admin.php?page=wpbr' ) : admin_url( 'admin.php?page=wpbr' );
	$backups_url = is_multisite() && is_network_admin() ? network_admin_url( 'admin.php?page=wpbr-backups' ) : admin_url( 'admin.php?page=wpbr-backups' );
	$links       = array_merge(
		array(
			'<a href="' . esc_url( $export_url ) . '">' . esc_html__( 'Export / Import', 'wpbr' ) . '</a>',
			'<a href="' . esc_url( $backups_url ) . '">' . esc_html__( 'Backups', 'wpbr' ) . '</a>',
		),
		$links
	);
	return $links;
}
add_filter( 'plugin_action_links_' . WPBR_PLUGIN_BASENAME, 'wpbr_plugin_action_links' );
add_filter( 'network_admin_plugin_action_links_' . WPBR_PLUGIN_BASENAME, 'wpbr_plugin_action_links' );
