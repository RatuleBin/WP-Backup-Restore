<?php
/**
 * Uninstall handler for WP Backup & Restore.
 *
 * Cleans up plugin options, active locks, staging tables, and temporary job directories
 * while keeping existing user backup archives unless `WPBR_DELETE_BACKUPS_ON_UNINSTALL` is defined true.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wpbr-util.php';
require_once __DIR__ . '/includes/class-wpbr-fs.php';
require_once __DIR__ . '/includes/class-wpbr-db.php';

global $wpdb;

delete_option( WPBR_Util::LOCK_OPTION );
delete_option( 'wpbr_last_backup' );

// Delete any leftover `wpbr_job_*` options.
$like = $wpdb->esc_like( WPBR_Util::JOB_OPTION_PREFIX ) . '%';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );

// Remove temporary working folder inside `wpbr-backups/.tmp`.
WPBR_FS::delete_recursive( WPBR_FS::get_tmp_dir() );

// Drop any leftover staging tables.
WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );

if ( defined( 'WPBR_DELETE_BACKUPS_ON_UNINSTALL' ) && WPBR_DELETE_BACKUPS_ON_UNINSTALL ) {
	WPBR_FS::delete_recursive( WPBR_FS::get_backups_dir() );
}
