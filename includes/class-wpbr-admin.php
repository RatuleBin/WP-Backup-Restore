<?php
/**
 * Admin UI controller, navigation, and screen renderer for WP Backup & Restore.
 *
 * @package WP_Backup_Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPBR_Admin
 */
class WPBR_Admin {

	/**
	 * Register admin menu and asset hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ) );
		add_action( 'network_admin_menu', array( __CLASS__, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Register top-level WP Backup & Restore menu and Export / Import / Backups submenus.
	 */
	public static function register_menus() {
		if ( ! WPBR_Util::current_user_can_manage() ) {
			return;
		}

		$cap = is_multisite() && is_network_admin() ? 'manage_network' : ( current_user_can( 'manage_options' ) ? 'manage_options' : WPBR_Util::capability() );

		add_menu_page(
			__( 'WP Backup & Restore', 'wpbr' ),
			__( 'WP Backup & Restore', 'wpbr' ),
			$cap,
			'wpbr',
			array( __CLASS__, 'render_export_page' ),
			'dashicons-backup',
			76
		);

		add_submenu_page(
			'wpbr',
			__( 'Export Site — WP Backup & Restore', 'wpbr' ),
			__( 'Export', 'wpbr' ),
			$cap,
			'wpbr',
			array( __CLASS__, 'render_export_page' )
		);

		add_submenu_page(
			'wpbr',
			__( 'Import Backup — WP Backup & Restore', 'wpbr' ),
			__( 'Import', 'wpbr' ),
			$cap,
			'wpbr-import',
			array( __CLASS__, 'render_import_page' )
		);

		add_submenu_page(
			'wpbr',
			__( 'Backups — WP Backup & Restore', 'wpbr' ),
			__( 'Backups', 'wpbr' ),
			$cap,
			'wpbr-backups',
			array( __CLASS__, 'render_backups_page' )
		);
	}

	/**
	 * Check whether the current admin screen belongs to WP Backup & Restore.
	 *
	 * @param string $hook_suffix Current admin hook suffix.
	 * @return bool
	 */
	private static function is_plugin_screen( $hook_suffix ) {
		if ( false !== strpos( (string) $hook_suffix, 'wpbr' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return in_array( $page, array( 'wpbr', 'wpbr-import', 'wpbr-backups' ), true );
	}

	/**
	 * Enqueue CSS and JS assets only on WPBR admin screens.
	 *
	 * @param string $hook_suffix Admin hook suffix.
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( ! self::is_plugin_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			'wpbr-admin',
			WPBR_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			WPBR_VERSION
		);

		wp_enqueue_script(
			'wpbr-admin',
			WPBR_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			WPBR_VERSION,
			true
		);

		$chunk_size = WPBR_Util::get_optimal_chunk_size();

		wp_localize_script(
			'wpbr-admin',
			'wpbrData',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( WPBR_Ajax::NONCE_ACTION ),
				'chunkSize'       => $chunk_size,
				'chunkSizeHuman'  => WPBR_Util::format_bytes( $chunk_size ),
				'backupsDir'      => WPBR_FS::get_backups_dir(),
				'homeUrl'         => home_url( '/' ),
				'adminUrl'        => admin_url( 'admin.php?page=wpbr' ),
				'importPageUrl'   => admin_url( 'admin.php?page=wpbr-import' ),
				'backupsPageUrl'  => admin_url( 'admin.php?page=wpbr-backups' ),
				'i18n'            => array(
					'startingExport'     => __( 'Initializing backup engine...', 'wpbr' ),
					'cancelling'         => __( 'Cancelling operation...', 'wpbr' ),
					'cancelled'          => __( 'Operation cancelled.', 'wpbr' ),
					'uploadingChunk'     => __( 'Uploading backup (%1$s of %2$s — %3$d%%)...', 'wpbr' ),
					'verifyingArchive'   => __( 'Verifying backup integrity and reading manifest...', 'wpbr' ),
					'startingRestore'    => __( 'Preparing staging environment and starting restore...', 'wpbr' ),
					'confirmDelete'      => __( 'Permanently delete "%s" from the server? This cannot be undone.', 'wpbr' ),
					'invalidFileType'    => __( 'Please select a valid .zip or .wpress backup file.', 'wpbr' ),
					'emptyServerPath'    => __( 'Please enter the server file path to your .zip or .wpress backup.', 'wpbr' ),
					'networkRetry'       => __( 'Temporary network hiccup — retrying step (%1$d/%2$d)...', 'wpbr' ),
					'unexpectedError'    => __( 'An unexpected server error occurred. Check PHP error logs or try again.', 'wpbr' ),
					'uploadComplete'     => __( 'Backup uploaded to server.', 'wpbr' ),
					'copied'             => __( 'Copied!', 'wpbr' ),
					'noBackupsYet'       => __( 'No backups stored on this server yet.', 'wpbr' ),
				),
			)
		);
	}

	/**
	 * Render Export tab.
	 */
	public static function render_export_page() {
		self::render_shell( 'export' );
	}

	/**
	 * Render Import tab.
	 */
	public static function render_import_page() {
		self::render_shell( 'import' );
	}

	/**
	 * Render Backups tab.
	 */
	public static function render_backups_page() {
		self::render_shell( 'backups' );
	}

	/**
	 * Render unified WP Backup & Restore shell with header, status metrics, tab bar, active view, and modal dialogs.
	 *
	 * @param string $default_tab Default active tab ('export', 'import', 'backups').
	 */
	private static function render_shell( $default_tab = 'export' ) {
		if ( ! WPBR_Util::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpbr' ) );
		}

		WPBR_FS::ensure_backups_dir();
		$backups     = WPBR_Backups::list_backups();
		$summary     = WPBR_Backups::get_storage_summary( $backups );
		$backups_dir = WPBR_FS::get_backups_dir();
		$writable    = wp_is_writable( $backups_dir );
		$chunk_human = WPBR_Util::format_bytes( WPBR_Util::get_optimal_chunk_size() );
		$php_max_up  = ini_get( 'upload_max_filesize' );
		$has_zip     = WPBR_Archive::has_ziparchive();
		$last_backup = get_option( 'wpbr_last_backup', array() );

		// Allow URL `?tab=` override while keeping submenu slugs clean.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab     = in_array( $req_tab, array( 'export', 'import', 'backups' ), true ) ? $req_tab : $default_tab;
		?>
		<div class="wrap wpbr-wrap" data-active-tab="<?php echo esc_attr( $tab ); ?>">
			<!-- Top Hero Header -->
			<header class="wpbr-header">
				<div class="wpbr-header-brand">
					<div class="wpbr-logo" aria-hidden="true">
						<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
							<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
							<polyline points="7 10 12 15 17 10"/>
							<line x1="12" y1="15" x2="12" y2="3"/>
						</svg>
					</div>
					<div>
						<div class="wpbr-kicker">
							<span><?php esc_html_e( 'Migration & Backup Suite', 'wpbr' ); ?></span>
							<span class="wpbr-version-pill">v<?php echo esc_html( WPBR_VERSION ); ?></span>
						</div>
						<h1><?php esc_html_e( 'WP Backup & Restore', 'wpbr' ); ?></h1>
						<p class="wpbr-subtitle">
							<?php esc_html_e( 'Export your entire WordPress site into a portable ZIP archive, or restore from .zip and All-in-One WP Migration .wpress backups with zero upload size limits.', 'wpbr' ); ?>
						</p>
					</div>
				</div>

				<div class="wpbr-header-badges">
					<span class="wpbr-health-pill <?php echo $writable ? 'is-ok' : 'is-warn'; ?>">
						<span class="wpbr-dot"></span>
						<?php echo $writable ? esc_html__( 'Storage Ready & Protected', 'wpbr' ) : esc_html__( 'Storage Not Writable', 'wpbr' ); ?>
					</span>
				</div>
			</header>

			<?php if ( ! $writable ) : ?>
				<div class="wpbr-alert wpbr-alert-error" role="alert">
					<strong><?php esc_html_e( 'Backup directory is not writable:', 'wpbr' ); ?></strong>
					<code><?php echo esc_html( $backups_dir ); ?></code>
					<span><?php esc_html_e( 'Please grant write permissions to your WordPress uploads folder before creating or uploading backups.', 'wpbr' ); ?></span>
				</div>
			<?php endif; ?>

			<!-- Quick Telemetry Strip -->
			<section class="wpbr-stats-grid" aria-label="<?php esc_attr_e( 'Backup Environment Summary', 'wpbr' ); ?>">
				<div class="wpbr-stat-card">
					<span class="wpbr-stat-label"><?php esc_html_e( 'Stored Backups', 'wpbr' ); ?></span>
					<strong class="wpbr-stat-value" id="wpbr-stat-count"><?php echo esc_html( number_format_i18n( $summary['count'] ) ); ?></strong>
					<small class="wpbr-stat-meta" id="wpbr-stat-size">
						<?php
						printf(
							/* translators: %s: formatted total backup size */
							esc_html__( '%s total on server', 'wpbr' ),
							esc_html( $summary['total_formatted'] )
						);
						?>
					</small>
				</div>

				<div class="wpbr-stat-card">
					<span class="wpbr-stat-label"><?php esc_html_e( 'Upload Size Limit', 'wpbr' ); ?></span>
					<strong class="wpbr-stat-value wpbr-text-accent"><?php esc_html_e( 'Unlimited', 'wpbr' ); ?></strong>
					<small class="wpbr-stat-meta">
						<?php
						printf(
							/* translators: 1: chunk size, 2: PHP upload_max_filesize */
							esc_html__( '%1$s chunks (PHP max: %2$s)', 'wpbr' ),
							esc_html( $chunk_human ),
							esc_html( $php_max_up ? $php_max_up : 'N/A' )
						);
						?>
					</small>
				</div>

				<div class="wpbr-stat-card">
					<span class="wpbr-stat-label"><?php esc_html_e( 'Available Disk Space', 'wpbr' ); ?></span>
					<strong class="wpbr-stat-value" id="wpbr-stat-free"><?php echo esc_html( $summary['free_formatted'] ); ?></strong>
					<small class="wpbr-stat-meta">
						<?php echo $has_zip ? esc_html__( 'Engine: Native ZipArchive + .wpress', 'wpbr' ) : esc_html__( 'Engine: PclZip Fallback + .wpress', 'wpbr' ); ?>
					</small>
				</div>

				<div class="wpbr-stat-card">
					<span class="wpbr-stat-label"><?php esc_html_e( 'Current Site URL', 'wpbr' ); ?></span>
					<strong class="wpbr-stat-value wpbr-truncate" title="<?php echo esc_attr( home_url() ); ?>"><?php echo esc_html( preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) ) ); ?></strong>
					<small class="wpbr-stat-meta">
						<?php
						if ( ! empty( $last_backup['created_at'] ) ) {
							printf(
								/* translators: %s: human time diff */
								esc_html__( 'Last export %s ago', 'wpbr' ),
								esc_html( human_time_diff( (int) $last_backup['created_at'], time() ) )
							);
						} else {
							esc_html_e( 'Serialize-safe URL migration', 'wpbr' );
						}
						?>
					</small>
				</div>
			</section>

			<!-- Navigation Tabs -->
			<nav class="wpbr-tabs" role="tablist" aria-label="<?php esc_attr_e( 'WP Backup & Restore Sections', 'wpbr' ); ?>">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpbr' ) ); ?>"
					class="wpbr-tab <?php echo 'export' === $tab ? 'is-active' : ''; ?>"
					role="tab"
					aria-selected="<?php echo 'export' === $tab ? 'true' : 'false'; ?>"
					data-tab-target="export">
					<span class="dashicons dashicons-download" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Export Site', 'wpbr' ); ?></span>
				</a>

				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpbr-import' ) ); ?>"
					class="wpbr-tab <?php echo 'import' === $tab ? 'is-active' : ''; ?>"
					role="tab"
					aria-selected="<?php echo 'import' === $tab ? 'true' : 'false'; ?>"
					data-tab-target="import">
					<span class="dashicons dashicons-upload" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Import Backup', 'wpbr' ); ?></span>
				</a>

				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wpbr-backups' ) ); ?>"
					class="wpbr-tab <?php echo 'backups' === $tab ? 'is-active' : ''; ?>"
					role="tab"
					aria-selected="<?php echo 'backups' === $tab ? 'true' : 'false'; ?>"
					data-tab-target="backups">
					<span class="dashicons dashicons-archive" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Backups', 'wpbr' ); ?></span>
					<span class="wpbr-tab-badge" id="wpbr-tab-count"><?php echo esc_html( number_format_i18n( $summary['count'] ) ); ?></span>
				</a>
			</nav>

			<!-- Global Toast / Inline Feedback Banner -->
			<div id="wpbr-toast" class="wpbr-toast" role="status" aria-live="polite" hidden></div>

			<!-- TAB 1: EXPORT -->
			<section id="wpbr-panel-export" class="wpbr-panel <?php echo 'export' === $tab ? 'is-active' : ''; ?>" role="tabpanel" <?php echo 'export' !== $tab ? 'hidden' : ''; ?>>
				<div class="wpbr-layout-two-col">
					<div class="wpbr-col-main">
						<div class="wpbr-card">
							<div class="wpbr-card-header">
								<div>
									<h2><?php esc_html_e( 'Create Full Site Backup', 'wpbr' ); ?></h2>
									<p><?php esc_html_e( 'Packages your database, media library, themes, plugins, and WordPress files into a portable ZIP archive.', 'wpbr' ); ?></p>
								</div>
								<span class="wpbr-format-tag">.ZIP</span>
							</div>

							<!-- Quick Presets -->
							<div class="wpbr-presets" role="group" aria-label="<?php esc_attr_e( 'Backup Presets', 'wpbr' ); ?>">
								<button type="button" class="wpbr-preset is-selected" data-preset="full">
									<strong><?php esc_html_e( 'Full Site', 'wpbr' ); ?></strong>
									<span><?php esc_html_e( 'Database + all files', 'wpbr' ); ?></span>
								</button>
								<button type="button" class="wpbr-preset" data-preset="db_only">
									<strong><?php esc_html_e( 'Database Only', 'wpbr' ); ?></strong>
									<span><?php esc_html_e( 'Fast SQL snapshot', 'wpbr' ); ?></span>
								</button>
								<button type="button" class="wpbr-preset" data-preset="files_only">
									<strong><?php esc_html_e( 'Files Only', 'wpbr' ); ?></strong>
									<span><?php esc_html_e( 'Themes, plugins & media', 'wpbr' ); ?></span>
								</button>
								<button type="button" class="wpbr-preset" data-preset="lean">
									<strong><?php esc_html_e( 'Lean Migration', 'wpbr' ); ?></strong>
									<span><?php esc_html_e( 'Skip cache, spam, revisions', 'wpbr' ); ?></span>
								</button>
							</div>

							<form id="wpbr-export-form" class="wpbr-form">
								<!-- Custom Find & Replace Accordion -->
								<details class="wpbr-accordion">
									<summary>
										<span class="wpbr-accordion-title">
											<span class="dashicons dashicons-search" aria-hidden="true"></span>
											<?php esc_html_e( 'Custom Find & Replace in Database', 'wpbr' ); ?>
										</span>
										<span class="wpbr-accordion-hint"><?php esc_html_e( 'Serialize-safe', 'wpbr' ); ?></span>
									</summary>
									<div class="wpbr-accordion-body">
										<p class="wpbr-help-text">
											<?php esc_html_e( 'Site URLs are automatically updated during import. Add extra rules below only if you want custom text or domain replacements baked into the exported SQL.', 'wpbr' ); ?>
										</p>
										<div id="wpbr-replace-rows" class="wpbr-replace-rows">
											<div class="wpbr-replace-row">
												<input type="text" name="find[]" class="wpbr-input" placeholder="<?php esc_attr_e( 'Find text (e.g. staging-brand)', 'wpbr' ); ?>">
												<span class="wpbr-arrow" aria-hidden="true">→</span>
												<input type="text" name="replace[]" class="wpbr-input" placeholder="<?php esc_attr_e( 'Replace with (e.g. live-brand)', 'wpbr' ); ?>">
												<button type="button" class="wpbr-icon-btn wpbr-remove-replace" title="<?php esc_attr_e( 'Remove row', 'wpbr' ); ?>" aria-label="<?php esc_attr_e( 'Remove row', 'wpbr' ); ?>">&times;</button>
											</div>
										</div>
										<button type="button" id="wpbr-add-replace" class="button button-secondary wpbr-btn-sm">
											+ <?php esc_html_e( 'Add Find & Replace Pair', 'wpbr' ); ?>
										</button>
									</div>
								</details>

								<!-- Advanced Exclusion Options Accordion -->
								<details class="wpbr-accordion" id="wpbr-export-advanced">
									<summary>
										<span class="wpbr-accordion-title">
											<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
											<?php esc_html_e( 'Advanced Exclusion Options', 'wpbr' ); ?>
										</span>
										<span class="wpbr-accordion-hint" id="wpbr-exclusion-counter"><?php esc_html_e( '0 active', 'wpbr' ); ?></span>
									</summary>
									<div class="wpbr-accordion-body">
										<div class="wpbr-checkbox-grid">
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_spam_comments" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude spam & trashed comments', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Keeps comment tables clean', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_revisions" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude post revisions', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Reduces wp_posts table size', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_transients" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude transients', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips temporary cached options', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_cache" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude cache directories', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips wp-content/cache & page caches', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_media" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude media library', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips wp-content/uploads', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_themes" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude all themes', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips wp-content/themes', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_inactive_themes" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude inactive themes', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Keeps active & parent theme only', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_plugins" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude all plugins', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips wp-content/plugins', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_inactive_plugins" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude inactive plugins', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Keeps active plugins only', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_mu_plugins" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude must-use plugins', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Skips wp-content/mu-plugins', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_database" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude database (SQL)', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Export WordPress files only', 'wpbr' ); ?></small>
												</span>
											</label>
											<label class="wpbr-check-item">
												<input type="checkbox" name="exclude_files" value="1">
												<span>
													<strong><?php esc_html_e( 'Exclude site files', 'wpbr' ); ?></strong>
													<small><?php esc_html_e( 'Export SQL database only', 'wpbr' ); ?></small>
												</span>
											</label>
										</div>

										<div class="wpbr-field-block">
											<label for="wpbr-exclude-paths" class="wpbr-label">
												<?php esc_html_e( 'Exclude custom paths or wildcard patterns (one per line)', 'wpbr' ); ?>
											</label>
											<textarea id="wpbr-exclude-paths" name="exclude_paths" rows="3" class="wpbr-textarea" placeholder="wp-content/uploads/huge-videos&#10;*.log&#10;wp-content/backups"></textarea>
										</div>
									</div>
								</details>

								<div class="wpbr-cta-bar">
									<button type="submit" id="wpbr-export-btn" class="wpbr-btn wpbr-btn-primary wpbr-btn-lg" <?php disabled( ! $writable ); ?>>
										<span class="dashicons dashicons-download" aria-hidden="true"></span>
										<span><?php esc_html_e( 'Export To File (.zip)', 'wpbr' ); ?></span>
									</button>
									<span class="wpbr-cta-note">
										<?php esc_html_e( 'wp-config.php is automatically excluded so destination database credentials stay safe.', 'wpbr' ); ?>
									</span>
								</div>
							</form>

							<!-- Export Progress & Result Drawer -->
							<div id="wpbr-export-progress-wrap" class="wpbr-progress-box" hidden>
								<div class="wpbr-progress-header">
									<strong id="wpbr-export-phase"><?php esc_html_e( 'Preparing export...', 'wpbr' ); ?></strong>
									<span id="wpbr-export-pct" class="wpbr-progress-pct">0%</span>
								</div>
								<div class="wpbr-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="wpbr-export-bar-wrap">
									<div class="wpbr-progress-fill" id="wpbr-export-bar" style="width: 0%"></div>
								</div>
								<div class="wpbr-progress-footer">
									<span id="wpbr-export-detail" class="wpbr-muted-sm"></span>
									<button type="button" id="wpbr-export-cancel" class="button-link wpbr-danger-link">
										<?php esc_html_e( 'Cancel export', 'wpbr' ); ?>
									</button>
								</div>
							</div>

							<div id="wpbr-export-done-wrap" class="wpbr-complete-box" hidden>
								<div class="wpbr-complete-icon" aria-hidden="true">&#10003;</div>
								<div class="wpbr-complete-body">
									<h3 id="wpbr-export-done-title"><?php esc_html_e( 'Your backup is ready!', 'wpbr' ); ?></h3>
									<p id="wpbr-export-done-meta"></p>
									<div class="wpbr-complete-actions">
										<a id="wpbr-export-download-link" href="#" class="wpbr-btn wpbr-btn-success">
											<span class="dashicons dashicons-download" aria-hidden="true"></span>
											<span id="wpbr-export-download-label"><?php esc_html_e( 'Download Backup (.zip)', 'wpbr' ); ?></span>
										</a>
										<button type="button" class="button" data-switch-tab="backups">
											<?php esc_html_e( 'View in Backups Manager', 'wpbr' ); ?>
										</button>
									</div>
								</div>
							</div>
						</div>
					</div>

					<aside class="wpbr-col-side">
						<div class="wpbr-card wpbr-side-card">
							<h3><?php esc_html_e( 'What’s Included', 'wpbr' ); ?></h3>
							<ul class="wpbr-check-list">
								<li><?php esc_html_e( 'Complete MySQL database tables & views', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'Media uploads, themes, plugins & mu-plugins', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'Backup manifest for automatic domain migration', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'Chunked execution to avoid PHP timeouts', 'wpbr' ); ?></li>
							</ul>
						</div>

						<div class="wpbr-card wpbr-side-card wpbr-cli-card">
							<h3><?php esc_html_e( 'WP-CLI Ready', 'wpbr' ); ?></h3>
							<p><?php esc_html_e( 'Automate backups over SSH or cron without browser limits:', 'wpbr' ); ?></p>
							<code>wp wpbr export</code>
							<code>wp wpbr import /path/site.zip --yes</code>
						</div>
					</aside>
				</div>
			</section>

			<!-- TAB 2: IMPORT -->
			<section id="wpbr-panel-import" class="wpbr-panel <?php echo 'import' === $tab ? 'is-active' : ''; ?>" role="tabpanel" <?php echo 'import' !== $tab ? 'hidden' : ''; ?>>
				<div class="wpbr-layout-two-col">
					<div class="wpbr-col-main">
						<div class="wpbr-card">
							<div class="wpbr-card-header">
								<div>
									<h2><?php esc_html_e( 'Import & Restore Site', 'wpbr' ); ?></h2>
									<p><?php esc_html_e( 'Upload a WP Backup & Restore .zip file or an All-in-One WP Migration .wpress archive.', 'wpbr' ); ?></p>
								</div>
								<div class="wpbr-format-tags">
									<span class="wpbr-format-tag">.ZIP</span>
									<span class="wpbr-format-tag wpbr-tag-purple">.WPRESS</span>
								</div>
							</div>

							<!-- Drag & Drop Upload Zone -->
							<div id="wpbr-dropzone" class="wpbr-dropzone" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Select or drag and drop a .zip or .wpress backup file', 'wpbr' ); ?>">
								<input type="file" id="wpbr-import-file" accept=".zip,.wpress" hidden>
								<div class="wpbr-dropzone-icon" aria-hidden="true">
									<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
										<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
										<polyline points="17 8 12 3 7 8"/>
										<line x1="12" y1="3" x2="12" y2="15"/>
									</svg>
								</div>
								<div class="wpbr-dropzone-copy">
									<strong id="wpbr-dropzone-title"><?php esc_html_e( 'Drag & drop your .zip or .wpress backup here', 'wpbr' ); ?></strong>
									<span id="wpbr-dropzone-sub"><?php esc_html_e( 'or click to browse from your computer — No upload size limit (chunked transfer)', 'wpbr' ); ?></span>
								</div>
								<div id="wpbr-selected-file" class="wpbr-selected-pill" hidden>
									<span id="wpbr-selected-name"></span>
									<button type="button" id="wpbr-clear-file" class="wpbr-pill-clear" aria-label="<?php esc_attr_e( 'Remove selected file', 'wpbr' ); ?>">&times;</button>
								</div>
							</div>

							<label class="wpbr-check-item wpbr-mt-12">
								<input type="checkbox" id="wpbr-auto-restore-cb" checked>
								<span>
									<strong><?php esc_html_e( 'Automatically restore & activate site immediately after upload', 'wpbr' ); ?></strong>
									<small><?php esc_html_e( 'Extracts themes, plugins, media, and database right away (just like All-in-One WP Migration) while keeping your admin login active.', 'wpbr' ); ?></small>
								</span>
							</label>

							<div class="wpbr-cta-bar">
								<button type="button" id="wpbr-upload-import-btn" class="wpbr-btn wpbr-btn-primary wpbr-btn-lg" disabled>
									<span class="dashicons dashicons-upload" aria-hidden="true"></span>
									<span id="wpbr-upload-import-label"><?php esc_html_e( 'Upload & Restore Backup', 'wpbr' ); ?></span>
								</button>
								<span class="wpbr-cta-note">
									<?php
									printf(
										/* translators: %s: adaptive chunk size */
										esc_html__( 'Selecting or dropping a file starts automatically (%s chunks, no size limit).', 'wpbr' ),
										esc_html( $chunk_human )
									);
									?>
								</span>
							</div>

							<!-- Server Path Import (FTP / SFTP Unlimited) -->
							<details class="wpbr-accordion wpbr-mt-18">
								<summary>
									<span class="wpbr-accordion-title">
										<span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
										<?php esc_html_e( 'Import directly from server path (FTP / SFTP)', 'wpbr' ); ?>
									</span>
									<span class="wpbr-accordion-hint"><?php esc_html_e( 'Zero upload time', 'wpbr' ); ?></span>
								</summary>
								<div class="wpbr-accordion-body">
									<p class="wpbr-help-text">
										<?php esc_html_e( 'For multi-gigabyte backups uploaded over FTP/SFTP/SSH, paste the full server path (or path relative to WordPress root) to inspect and restore immediately.', 'wpbr' ); ?>
									</p>
									<div class="wpbr-server-path-row">
										<input type="text" id="wpbr-server-path" class="wpbr-input" placeholder="<?php echo esc_attr( $backups_dir . '/my-site-backup.wpress' ); ?>">
										<button type="button" id="wpbr-server-import-btn" class="wpbr-btn wpbr-btn-secondary">
											<?php esc_html_e( 'Inspect Server File', 'wpbr' ); ?>
										</button>
									</div>
								</div>
							</details>

							<!-- Google Drive public share link -->
							<details class="wpbr-accordion wpbr-mt-18">
								<summary>
									<span class="wpbr-accordion-title"><span class="dashicons dashicons-cloud" aria-hidden="true"></span><?php esc_html_e( 'Restore from Google Drive link', 'wpbr' ); ?></span>
									<span class="wpbr-accordion-hint"><?php esc_html_e( 'Public links', 'wpbr' ); ?></span>
								</summary>
								<div class="wpbr-accordion-body">
									<p class="wpbr-help-text"><?php esc_html_e( 'Paste a Google Drive file share link. Set General access to “Anyone with the link” as Viewer. The backup downloads directly to this server before restore; private files and Drive folders are not supported.', 'wpbr' ); ?></p>
									<div class="wpbr-server-path-row">
										<input type="url" id="wpbr-google-drive-url" class="wpbr-input" placeholder="https://drive.google.com/file/d/.../view">
										<button type="button" id="wpbr-google-drive-import-btn" class="wpbr-btn wpbr-btn-secondary"><?php esc_html_e( 'Download & Inspect', 'wpbr' ); ?></button>
									</div>
								</div>
							</details>

							<!-- Upload / Restore Live Progress -->
							<div id="wpbr-import-progress-wrap" class="wpbr-progress-box" hidden>
								<div class="wpbr-stepper" id="wpbr-import-stepper" aria-hidden="true">
									<span class="wpbr-step-chip is-active" data-step="upload"><?php esc_html_e( '1. Upload', 'wpbr' ); ?></span>
									<span class="wpbr-step-chip" data-step="files"><?php esc_html_e( '2. Files', 'wpbr' ); ?></span>
									<span class="wpbr-step-chip" data-step="db"><?php esc_html_e( '3. Database', 'wpbr' ); ?></span>
									<span class="wpbr-step-chip" data-step="finalize"><?php esc_html_e( '4. Finalize', 'wpbr' ); ?></span>
								</div>
								<div class="wpbr-progress-header">
									<strong id="wpbr-import-phase"><?php esc_html_e( 'Uploading backup...', 'wpbr' ); ?></strong>
									<span id="wpbr-import-pct" class="wpbr-progress-pct">0%</span>
								</div>
								<div class="wpbr-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="wpbr-import-bar-wrap">
									<div class="wpbr-progress-fill" id="wpbr-import-bar" style="width: 0%"></div>
								</div>
								<div class="wpbr-progress-footer">
									<span id="wpbr-import-detail" class="wpbr-muted-sm"></span>
									<button type="button" id="wpbr-import-cancel" class="button-link wpbr-danger-link">
										<?php esc_html_e( 'Cancel', 'wpbr' ); ?>
									</button>
								</div>
							</div>

							<!-- Restore Complete Box -->
							<div id="wpbr-import-done-wrap" class="wpbr-complete-box" hidden>
								<div class="wpbr-complete-icon" aria-hidden="true">&#10003;</div>
								<div class="wpbr-complete-body">
									<h3><?php esc_html_e( 'Site Restore Complete!', 'wpbr' ); ?></h3>
									<p id="wpbr-import-done-meta"></p>
									<div class="wpbr-complete-actions">
										<a id="wpbr-visit-site-btn" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener" class="wpbr-btn wpbr-btn-success">
											<?php esc_html_e( 'Visit Restored Site', 'wpbr' ); ?>
										</a>
										<a id="wpbr-permalinks-btn" href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>" class="button">
											<?php esc_html_e( 'Review Permalinks', 'wpbr' ); ?>
										</a>
									</div>
								</div>
							</div>
						</div>
					</div>

					<aside class="wpbr-col-side">
						<div class="wpbr-card wpbr-side-card wpbr-safety-card">
							<h3><?php esc_html_e( 'Safe Staging Restore', 'wpbr' ); ?></h3>
							<ul class="wpbr-check-list">
								<li><?php esc_html_e( 'SQL imports into temporary staging tables first — live database swaps atomically only after full verification.', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'wp-config.php and your database credentials are never overwritten.', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'Table prefixes & user role capabilities adapt automatically.', 'wpbr' ); ?></li>
								<li><?php esc_html_e( 'Serialize-safe URL & path updates preserve widgets, Elementor, and theme options.', 'wpbr' ); ?></li>
							</ul>
						</div>
					</aside>
				</div>
			</section>

			<!-- TAB 3: BACKUPS MANAGER -->
			<section id="wpbr-panel-backups" class="wpbr-panel <?php echo 'backups' === $tab ? 'is-active' : ''; ?>" role="tabpanel" <?php echo 'backups' !== $tab ? 'hidden' : ''; ?>>
				<div class="wpbr-card">
					<div class="wpbr-card-header wpbr-backups-toolbar">
						<div>
							<h2><?php esc_html_e( 'Server Backups Manager', 'wpbr' ); ?></h2>
							<p class="wpbr-dir-line">
								<?php esc_html_e( 'Protected folder:', 'wpbr' ); ?>
								<code id="wpbr-backups-path"><?php echo esc_html( $backups_dir ); ?></code>
								<button type="button" id="wpbr-copy-path" class="wpbr-link-btn"><?php esc_html_e( 'Copy path', 'wpbr' ); ?></button>
							</p>
						</div>

						<div class="wpbr-toolbar-actions">
							<input type="search" id="wpbr-backup-search" class="wpbr-input wpbr-search-input" placeholder="<?php esc_attr_e( 'Filter backups...', 'wpbr' ); ?>" aria-label="<?php esc_attr_e( 'Filter backups', 'wpbr' ); ?>">
							<input type="file" id="wpbr-backups-upload-input" accept=".zip,.wpress" hidden>
							<button type="button" id="wpbr-backups-upload-btn" class="wpbr-btn wpbr-btn-secondary" <?php disabled( ! $writable ); ?>>
								<span class="dashicons dashicons-upload" aria-hidden="true"></span>
								<span><?php esc_html_e( 'Upload Backup', 'wpbr' ); ?></span>
							</button>
							<button type="button" class="wpbr-btn wpbr-btn-primary" data-switch-tab="export">
								+ <?php esc_html_e( 'Create Backup', 'wpbr' ); ?>
							</button>
						</div>
					</div>

					<!-- Chunked Upload Bar inside Backups Manager -->
					<div id="wpbr-backups-upload-progress" class="wpbr-progress-box wpbr-mb-16" hidden>
						<div class="wpbr-progress-header">
							<strong id="wpbr-backups-upload-label"><?php esc_html_e( 'Uploading backup to server...', 'wpbr' ); ?></strong>
							<span id="wpbr-backups-upload-pct" class="wpbr-progress-pct">0%</span>
						</div>
						<div class="wpbr-progress-track">
							<div class="wpbr-progress-fill" id="wpbr-backups-upload-bar" style="width: 0%"></div>
						</div>
					</div>

					<div class="wpbr-complete-actions" id="wpbr-backups-upload-done" hidden>
						<span id="wpbr-backups-upload-done-text" class="wpbr-muted-sm"></span>
						<button type="button" id="wpbr-backups-restore-uploaded-btn" class="wpbr-btn wpbr-btn-primary">
							<?php esc_html_e( 'Restore This Backup Now', 'wpbr' ); ?>
						</button>
					</div>

					<div class="wpbr-table-wrap">
						<table class="wpbr-table" id="wpbr-backups-table" <?php echo empty( $backups ) ? 'hidden' : ''; ?>>
							<thead>
								<tr>
									<th><?php esc_html_e( 'Backup File', 'wpbr' ); ?></th>
									<th><?php esc_html_e( 'Format', 'wpbr' ); ?></th>
									<th><?php esc_html_e( 'Created', 'wpbr' ); ?></th>
									<th><?php esc_html_e( 'Size', 'wpbr' ); ?></th>
									<th class="wpbr-col-actions"><?php esc_html_e( 'Actions', 'wpbr' ); ?></th>
								</tr>
							</thead>
							<tbody id="wpbr-backups-tbody">
								<?php foreach ( $backups as $b ) : ?>
									<tr data-filename="<?php echo esc_attr( strtolower( $b['filename'] ) ); ?>">
										<td class="wpbr-cell-name">
											<strong><?php echo esc_html( $b['filename'] ); ?></strong>
										</td>
										<td>
											<span class="wpbr-format-tag <?php echo 'WPRESS' === $b['format'] ? 'wpbr-tag-purple' : ''; ?>">
												.<?php echo esc_html( $b['format'] ); ?>
											</span>
										</td>
										<td>
											<span><?php echo esc_html( $b['date_formatted'] ); ?></span>
											<small class="wpbr-block-muted"><?php echo esc_html( $b['age_human'] ); ?></small>
										</td>
										<td><strong><?php echo esc_html( $b['size_formatted'] ); ?></strong></td>
										<td class="wpbr-col-actions">
											<div class="wpbr-row-actions">
												<a href="<?php echo esc_url( $b['download_url'] ); ?>" class="button button-small">
													<?php esc_html_e( 'Download', 'wpbr' ); ?>
												</a>
												<button type="button" class="button button-small button-primary wpbr-restore-row-btn" data-filename="<?php echo esc_attr( $b['filename'] ); ?>">
													<?php esc_html_e( 'Restore', 'wpbr' ); ?>
												</button>
												<button type="button" class="button button-small wpbr-btn-danger-outline wpbr-delete-row-btn" data-filename="<?php echo esc_attr( $b['filename'] ); ?>">
													<?php esc_html_e( 'Delete', 'wpbr' ); ?>
												</button>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>

						<div id="wpbr-backups-empty" class="wpbr-empty-state" <?php echo ! empty( $backups ) ? 'hidden' : ''; ?>>
							<div class="wpbr-empty-icon" aria-hidden="true">
								<span class="dashicons dashicons-archive"></span>
							</div>
							<h3><?php esc_html_e( 'No backups stored yet', 'wpbr' ); ?></h3>
							<p><?php esc_html_e( 'Create a one-click site export or upload an existing .zip / .wpress archive to manage and restore it anytime.', 'wpbr' ); ?></p>
							<div class="wpbr-empty-actions">
								<button type="button" class="wpbr-btn wpbr-btn-primary" data-switch-tab="export">
									<?php esc_html_e( 'Create First Backup', 'wpbr' ); ?>
								</button>
								<button type="button" class="button" data-switch-tab="import">
									<?php esc_html_e( 'Import Backup', 'wpbr' ); ?>
								</button>
							</div>
						</div>
					</div>
				</div>
			</section>

			<!-- PREFLIGHT RESTORE CONFIRMATION MODAL -->
			<div id="wpbr-preflight-modal" class="wpbr-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="wpbr-modal-title" hidden>
				<div class="wpbr-modal">
					<div class="wpbr-modal-header">
						<h2 id="wpbr-modal-title"><?php esc_html_e( 'Confirm Site Restore', 'wpbr' ); ?></h2>
						<button type="button" id="wpbr-modal-close" class="wpbr-icon-btn" aria-label="<?php esc_attr_e( 'Close modal', 'wpbr' ); ?>">&times;</button>
					</div>

					<div class="wpbr-modal-body">
						<div class="wpbr-warning-banner">
							<strong><?php esc_html_e( 'Heads up:', 'wpbr' ); ?></strong>
							<?php esc_html_e( 'Restoring this backup will replace your current database content, themes, plugins, and media files. Your wp-config.php and existing backups folder will remain untouched.', 'wpbr' ); ?>
						</div>

						<div id="wpbr-multisite-warn" class="wpbr-alert wpbr-alert-error" hidden>
							<?php esc_html_e( 'Note: This backup originated from a WordPress Multisite network, while the current installation is a single site.', 'wpbr' ); ?>
						</div>

						<div id="wpbr-password-wrap" class="wpbr-modal-option" hidden>
							<label for="wpbr-archive-password" style="display:block;font-weight:600;margin-bottom:6px;">
								<?php esc_html_e( 'Password-Protected Backup (.wpress)', 'wpbr' ); ?>
							</label>
							<input type="password" id="wpbr-archive-password" class="wpbr-input" autocomplete="off" placeholder="<?php esc_attr_e( 'Enter .wpress decryption password...', 'wpbr' ); ?>">
							<small class="wpbr-help-text" style="display:block;margin-top:4px;">
								<?php esc_html_e( 'This archive is encrypted with AES-256. Enter the password set during backup creation.', 'wpbr' ); ?>
							</small>
						</div>

						<dl class="wpbr-preflight-grid">
							<div>
								<dt><?php esc_html_e( 'Backup File', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-filename">—</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Archive Format & Size', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-size">—</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Source Site URL', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-source">—</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Destination Site URL', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-dest">—</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Contents', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-contents">—</dd>
							</div>
							<div>
								<dt><?php esc_html_e( 'Source WP / PHP', 'wpbr' ); ?></dt>
								<dd id="wpbr-pf-env">—</dd>
							</div>
						</dl>

						<label class="wpbr-check-item wpbr-modal-option">
							<input type="checkbox" id="wpbr-keep-admin-cb" checked>
							<span>
								<strong><?php esc_html_e( 'Keep my current administrator account & stay signed in', 'wpbr' ); ?></strong>
								<small><?php esc_html_e( 'Recommended when restoring a backup from another site so you do not get locked out after the database swap.', 'wpbr' ); ?></small>
							</span>
						</label>
					</div>

					<div class="wpbr-modal-footer">
						<button type="button" id="wpbr-modal-cancel" class="button">
							<?php esc_html_e( 'Cancel', 'wpbr' ); ?>
						</button>
						<button type="button" id="wpbr-modal-confirm" class="wpbr-btn wpbr-btn-primary">
							<?php esc_html_e( 'Restore Backup Now', 'wpbr' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
