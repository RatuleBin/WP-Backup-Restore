<?php
/**
 * Authenticated AJAX endpoints for export, upload, import, and backup management.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Ajax
 */
class WPBR_Ajax {

	/**
	 * Nonce action string.
	 */
	const NONCE_ACTION = 'wpbr_ajax_nonce';

	/**
	 * Register WordPress AJAX and admin-post hooks.
	 */
	public static function init() {
		$actions = array(
			'export_start',
			'export_step',
			'export_cancel',
			'upload_init',
			'upload_chunk',
			'upload_cancel',
			'import_prepare_backup',
			'import_prepare_server',
			'import_prepare_google_drive',
			'import_step',
			'import_cancel',
			'backups_list',
			'backups_delete',
			'force_unlock',
		);

		foreach ( $actions as $act ) {
			add_action( 'wp_ajax_wpbr_' . $act, array( __CLASS__, $act ) );
		}

		add_action( 'admin_post_wpbr_download_backup', array( 'WPBR_Backups', 'handle_download_request' ) );
	}

	/**
	 * Verify AJAX nonce and admin capability; terminate with JSON error on failure.
	 */
	private static function verify_request() {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error(
				array(
					'code'    => 'wpbr_invalid_nonce',
					'message' => __( 'Security token expired. Please refresh the page and try again.', 'wpbr' ),
				),
				403
			);
		}

		if ( ! WPBR_Util::current_user_can_manage() ) {
			wp_send_json_error(
				array(
					'code'    => 'wpbr_forbidden',
					'message' => __( 'You do not have permission to perform this action.', 'wpbr' ),
				),
				403
			);
		}
	}

	/**
	 * Send standardized JSON result from `WP_Error` or array payload.
	 *
	 * @param mixed $result Payload or WP_Error.
	 */
	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Start a new export job.
	 */
	public static function export_start() {
		self::verify_request();

		$raw_options = array();
		if ( isset( $_POST['options'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$posted = wp_unslash( $_POST['options'] );
			if ( is_string( $posted ) ) {
				$decoded = json_decode( $posted, true );
				if ( is_array( $decoded ) ) {
					$raw_options = $decoded;
				}
			} elseif ( is_array( $posted ) ) {
				$raw_options = $posted;
			}
		}

		self::respond( WPBR_Exporter::start( $raw_options ) );
	}

	/**
	 * Advance an export job by one step.
	 */
	public static function export_step() {
		self::verify_request();

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		self::respond( WPBR_Exporter::step( $job_id ) );
	}

	/**
	 * Cancel an export job.
	 */
	public static function export_cancel() {
		self::verify_request();

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		WPBR_Exporter::cancel( $job_id );
		self::respond( array( 'cancelled' => true ) );
	}

	/**
	 * Initialize chunked file upload.
	 */
	public static function upload_init() {
		self::verify_request();

		// Pass the filename through unchanged (no sanitize_text_field: it collapses
		// whitespace and strips markup, corrupting legitimate backup filenames);
		// WPBR_Util::sanitize_backup_filename() validates it downstream.
		$filename   = isset( $_POST['filename'] ) ? wp_unslash( $_POST['filename'] ) : '';
		$total_size = isset( $_POST['total_size'] ) ? (int) $_POST['total_size'] : 0;
		$store_only = ! empty( $_POST['store_only'] );

		self::respond( WPBR_Importer::init_upload( $filename, $total_size, $store_only ) );
	}

	/**
	 * Receive a single binary upload chunk.
	 */
	public static function upload_chunk() {
		self::verify_request();

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		$offset    = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;

		if ( empty( $_FILES['chunk'] ) || ! isset( $_FILES['chunk']['error'] ) ) {
			self::respond(
				new WP_Error(
					'wpbr_missing_chunk',
					__( 'Upload chunk payload missing (request may have exceeded server post_max_size).', 'wpbr' )
				)
			);
		}

		$err = (int) $_FILES['chunk']['error'];
		if ( UPLOAD_ERR_OK !== $err ) {
			self::respond(
				new WP_Error(
					'wpbr_php_upload_err',
					sprintf(
						/* translators: %d: PHP upload error code */
						__( 'PHP file upload error (code %d). Try lowering chunk size or importing from server path.', 'wpbr' ),
						$err
					)
				)
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tmp_name = $_FILES['chunk']['tmp_name'];
		if ( ! is_uploaded_file( $tmp_name ) ) {
			self::respond( new WP_Error( 'wpbr_invalid_upload_file', __( 'Invalid uploaded chunk file.', 'wpbr' ) ) );
		}

		self::respond( WPBR_Importer::receive_upload_chunk( $upload_id, $tmp_name, $offset ) );
	}

	/**
	 * Cancel an active upload session.
	 */
	public static function upload_cancel() {
		self::verify_request();

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		WPBR_Importer::cancel_upload( $upload_id );
		self::respond( array( 'cancelled' => true ) );
	}

	/**
	 * Prepare an existing backup from the Backups tab for restore (returns preflight summary).
	 */
	public static function import_prepare_backup() {
		self::verify_request();

		$filename = isset( $_POST['filename'] ) ? wp_unslash( $_POST['filename'] ) : '';
		$resolved = WPBR_Backups::resolve_backup_file( $filename );
		if ( is_wp_error( $resolved ) ) {
			self::respond( $resolved );
		}

		$preflight = WPBR_Importer::prepare_from_path( $resolved );
		if ( is_wp_error( $preflight ) ) {
			self::respond( $preflight );
		}

		self::respond(
			array(
				'preflight' => $preflight,
			)
		);
	}

	/**
	 * Prepare a backup from an arbitrary local server path (FTP/SFTP unlimited restore).
	 */
	public static function import_prepare_server() {
		self::verify_request();

		$server_path = isset( $_POST['server_path'] ) ? sanitize_text_field( wp_unslash( $_POST['server_path'] ) ) : '';
		$resolved    = WPBR_Importer::resolve_server_backup_path( $server_path );
		if ( is_wp_error( $resolved ) ) {
			self::respond( $resolved );
		}

		$preflight = WPBR_Importer::prepare_from_path( $resolved );
		if ( is_wp_error( $preflight ) ) {
			self::respond( $preflight );
		}

		self::respond( array( 'preflight' => $preflight ) );
	}

	/**
	 * Download and inspect a publicly shared Google Drive backup.
	 */
	public static function import_prepare_google_drive() {
		self::verify_request();
		$link     = isset( $_POST['drive_url'] ) ? esc_url_raw( wp_unslash( $_POST['drive_url'] ) ) : '';
		$result   = WPBR_Importer::prepare_from_google_drive_url( $link );
		if ( is_wp_error( $result ) ) {
			self::respond( $result );
		}
		self::respond( array( 'preflight' => $result ) );
	}

	/**
	 * Execute one step of a confirmed restore job.
	 */
	public static function import_step() {
		self::verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify_request() above.
		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$keep_admin = isset( $_POST['keep_admin_user'] ) ? ( '1' === (string) wp_unslash( $_POST['keep_admin_user'] ) ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- binary/UTF-8 password must not be stripped of special chars.
		$archive_password = isset( $_POST['archive_password'] ) ? (string) wp_unslash( $_POST['archive_password'] ) : null;

		self::respond( WPBR_Importer::step( $job_id, 7.0, $keep_admin, $archive_password ) );
	}

	/**
	 * Cancel a pending or running restore job.
	 */
	public static function import_cancel() {
		self::verify_request();

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		WPBR_Importer::cancel( $job_id );
		self::respond( array( 'cancelled' => true ) );
	}

	/**
	 * Fetch refreshed list of server backups + storage summary.
	 */
	public static function backups_list() {
		self::verify_request();

		$backups = WPBR_Backups::list_backups();
		self::respond(
			array(
				'backups' => $backups,
				'summary' => WPBR_Backups::get_storage_summary( $backups ),
			)
		);
	}

	/**
	 * Delete one or more backups from the server.
	 */
	public static function backups_delete() {
		self::verify_request();

		$filename = isset( $_POST['filename'] ) ? wp_unslash( $_POST['filename'] ) : '';
		$deleted  = WPBR_Backups::delete_backup( $filename );
		if ( is_wp_error( $deleted ) ) {
			self::respond( $deleted );
		}

		$backups = WPBR_Backups::list_backups();
		self::respond(
			array(
				'deleted' => $filename,
				'backups' => $backups,
				'summary' => WPBR_Backups::get_storage_summary( $backups ),
			)
		);
	}

	/**
	 * Clear a stuck active job lock on explicit admin request.
	 */
	public static function force_unlock() {
		self::verify_request();

		WPBR_Util::release_lock();
		WPBR_DB::drop_tables_with_prefix( WPBR_DB::TMP_PREFIX );
		self::respond( array( 'unlocked' => true ) );
	}
}
