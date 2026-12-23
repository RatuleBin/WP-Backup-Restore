=== WP Backup & Restore ===
Contributors: wpbackuprestore
Tags: migration, backup, restore, export, import, move site
Requires at least: 5.2
Tested up to: 6.8
Requires PHP: 7.2
Stable tag: 1.0.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export, import, backup, and migrate your entire WordPress site in a single click. No size limits.

== Description ==

WP Backup & Restore is an all-in-one WordPress migration and backup plugin. Export your entire site — database, media, themes, plugins, and core files — into a single portable ZIP backup. Import it on any WordPress install to restore or migrate.

**Core features**

* **One-click export** – Package your whole site into a single downloadable `.zip` backup.
* **Import `.wpress` backups** – Restore sites from All-in-One WP Migration `.wpress` files as well as `.zip` backups.
* **Drag & drop import** – Upload a backup (`.zip` or `.wpress`) and restore with a guided flow.
* **No upload size limit** – Chunked browser uploads bypass `upload_max_filesize` / `post_max_size`. For extremely large backups, import directly from a server path (FTP/SFTP) for a fully unlimited restore.
* **Chunked uploads** – Uploads are split into small chunks to bypass per-request limits.
* **Database + files** – Full database export plus all WordPress files.
* **Serialize-safe search & replace** – Automatically updates site URLs during migration (handles serialized PHP data correctly).
* **Advanced export options** – Exclude spam comments, post revisions, media, themes, plugins, mu-plugins, cache, inactive themes/plugins, transients, or custom paths.
* **Find & replace** – Add custom find/replace pairs during export.
* **Backups manager** – List, download, restore, and delete backups stored on the server.
* **Progress tracking** – Real-time progress for export, upload, and restore.
* **WP-CLI support** – Export/import from the command line.
* **Secure by default** – Capability checks, nonces, protected backup directory, and safe path handling.

== Installation ==

IMPORTANT: This is a plugin, NOT a theme. Do NOT install it via Appearance > Themes > Add New > Upload Theme. WordPress will reject it with "The theme is missing the style.css stylesheet" because themes require a style.css with a Theme Name header and this package has none (by design). Always install it via Plugins > Add New > Upload Plugin.

1. Install the ZIP via Plugins > Add New > Upload Plugin > Choose File > Install Now. (A GitHub "Download ZIP" file such as WP-Backup-Restore-main.zip also works when uploaded this way; WordPress installs it into wp-content/plugins/WP-Backup-Restore-main/ and detects wp-backup-restore.php inside it.) Alternatively, upload the `wp-backup-restore` folder to `/wp-content/plugins/` via FTP/SFTP.
2. Activate the plugin through the **Plugins** menu.
3. Go to **WP Backup & Restore** in the admin sidebar.

== Usage ==

= Export =
1. Go to **WP Backup & Restore > Export**.
2. (Optional) Open **Advanced options** to exclude content or add find/replace rules.
3. Click **Export To File**.
4. Download the generated `.zip` backup when complete.

= Import =
1. Go to **WP Backup & Restore > Import**.
2. Drag and drop your backup (`.zip` or `.wpress`) or click to browse.
3. Click **Upload & Import** (chunked upload, no plugin size limit).
4. Review the detected source URL and details, then click **Restore backup**.
5. Log in again if prompted.

**Very large backups (unlimited):** Upload the `.zip` or `.wpress` file to the server via FTP/SFTP (e.g. into `wp-content/uploads/wpbr-backups/`), then either restore it from the **Backups** tab or paste the server path into **Import > Import from server path**.

= Backups =
* Go to **WP Backup & Restore > Backups** to download, restore, or delete existing backups.
* You can also upload a `.zip` backup to the server from this screen.

== WP-CLI ==

Export:
`wp wpbr export`
`wp wpbr export --out=/tmp/site.zip --no-media --no-spam-comments`

Import:
`wp wpbr import /path/to/backup.zip --yes`

List backups:
`wp wpbr backups`

== Frequently Asked Questions ==

= Where are backups stored? =
Backups are stored in `wp-content/uploads/wpbr-backups/`. The directory is protected with an `.htaccess` (and `web.config`) rule.

= Does it overwrite wp-config.php on import? =
No. `wp-config.php` is excluded from exports and is never overwritten during import, so your destination database credentials and salts remain intact.

= Can I migrate to a different domain? =
Yes. During import, the plugin detects the source site URL from the backup manifest and replaces it with the destination site URL (serialize-safe).

= Does it support large sites / unlimited upload size? =
Yes. There is no plugin-imposed size limit. Export, upload, and import are processed in chunks to reduce timeouts and memory issues. Browser uploads are chunked to bypass PHP `upload_max_filesize` / `post_max_size`. For extremely large backups (or restrictive hosts), upload the file via FTP/SFTP and use **Import from server path** (or restore from the Backups tab) for a fully unlimited import.

= What format is the backup? =
Exports are created as a standard `.zip` file containing a `manifest.json`, a `database.sql`, and a `files/` directory with your WordPress files.

The importer also supports **`.wpress`** backups (All-in-One WP Migration format) for easy migration from AIO WP Migration.

== Changelog ==

= 1.0.9 =
* Fixed "Invalid backup filename." when downloading a backup: the download URL was built with `wp_nonce_url()`, which returns HTML-escaped output (`&` → `&amp;`). When the URL was used from JavaScript (the post-export Download button and search-refreshed backup rows), the literal `&amp;` became the query-string separator, PHP never saw the `file` parameter, and the request was rejected. Download URLs are now plain (escaped at render time) and work from both PHP-rendered links and JavaScript.
* Backup files with spaces, parentheses, or non-ASCII characters in their names (e.g. backups from other plugins or uploaded via FTP/SFTP) are now listed and downloadable. Filename validation no longer rewrites the name — it must match the real file on disk; new uploads still get a clean, portable stored name.
* Download requests no longer double URL-decode the filename (which corrupted names containing literal `%` sequences), and `Content-Disposition` now sends an RFC 6266 UTF-8 filename.

= 1.0.8 =
* Added restore directly from publicly shared Google Drive file links (Anyone with the link). Downloads the backup server-side, verifies it through the existing archive inspector, and presents the standard restore confirmation. Private Drive files and folders are not supported.

= 1.0.7 =
* Fixed blank/broken frontend after `.wpress` restore: All-in-One WP Migration intentionally exports `stylesheet` and `template` in `database.sql` as empty strings (`''`) and `active_plugins` as `a:0:{}` while storing the real theme at the top level of `package.json` (`$package['Stylesheet']` / `$package['Template']`), NOT under `WordPress.Stylesheet`! Reading only `WordPress.Stylesheet` left the restored site with an empty `stylesheet` option (`''` -> completely blank white screen).
* Added automatic theme recovery fallback: if `stylesheet` is ever empty or missing in a backup, auto-discovers the restored theme from `theme_mods_*` options and `wp-content/themes/` (including child-theme `Template:` parent detection from `style.css`).
* Fixed `.wpress` database prefix & usermeta capability migration when `$old_prefix` differs or when `SERVMASK_PREFIX_` (`SERVMASK_PREFIX_mainsite_`, `SERVMASK_PREFIX_basesite_`) is used without `*_user_roles`.
* Added `www` / non-`www` URL inversion, `InternalSiteURL` / `InternalHomeURL`, and custom `UploadsURL` replacement (matching All-in-One WP Migration) so hardcoded Elementor, Gutenberg, and media URLs never break.
* Added complete Elementor postmeta CSS cache invalidation (`_elementor_css`, `_elementor_element_cache`, `_elementor_page_assets`), automatic deactivation of SSL-forcer / login-hider plugins (`really-simple-ssl`, `wps-hide-login`, etc.) on non-HTTPS destinations, and hard `.htaccess` permalink rule flushing (`flush_rewrite_rules( true )`).

= 1.0.6 =
* Fixed `Invalid .wpress archive header` error on modern All-in-One WP Migration `.wpress` v2 backups: added full `.wpress` v2 format support (`4088`-byte prefix + `8`-byte per-file CRC32 at offset `4369`, and v2 EOF block `a255(\0) + a14(size) + a4100(\0) + a8(crc32)`).
* Fixed `.wpress` header field parsing (`parse_nul_field`) to slice at the first `\0` byte (matching ServMask's `Qtraktor` specification) so v2 CRC32 trailers or null-padded buffers never leak into file paths.
* Added streaming `.wpress` chunked decompression (`Compression.Enabled`: `zlib` / `gzip` / `bzip2` with 4-byte chunk headers) for both `database.sql` and `wp-content` files.
* Added native AES-256-CBC password decryption support (`Encrypted: true` in `package.json`, with modal password prompt and `--password` WP-CLI flag) plus transparent detection for `.zip` archives renamed to `.wpress`.

= 1.0.5 =
* Added automatic upload + restore workflow on `.wpress` and `.zip` file selection/drop (matching All-in-One WP Migration UX) plus a direct "Restore This Backup Now" action after uploading in the Backups tab.
* Fixed `.wpress` table-prefix & capability migration: `SERVMASK_PREFIX_` in `database.sql` was previously rewritten to `wpbrtmp_user_roles` / `wpbrtmp_capabilities` and double-updated only when `wp_user_roles` matched; auto-detects both `SERVMASK_PREFIX_` and real table prefixes (`wp_`, custom prefixes) in `.wpress` SQL dumps.
* Added automatic theme (`stylesheet` / `template`) and plugin (`active_plugins`) activation from `.wpress` `package.json` metadata, plus `wp_clean_themes_cache()`, `wp_clean_plugins_cache()`, and `opcache_reset()` on finalize so restored themes, plugins, and media appear immediately.
* Fixed `.wpress` 64-bit stream offset tracking (`seek_stream`) and `WP_PLUGIN_DIR` / `WPMU_PLUGIN_DIR` / `wp_upload_dir` destination path routing, and surfaced filesystem permission errors instead of silently skipping files.

= 1.0.4 =
* Fixed Import & Restore pipeline end-to-end across `.zip` (including single-folder wrapped ZIPs and generic WordPress backups) and `.wpress` backups.
* Added automatic source URL verification directly from staged `wpbrtmp_options` (`siteurl` / `home`) so domain & path replacements never miss when `manifest.json` is absent or incomplete.
* Added optional "Keep my current administrator account & stay signed in" setting during restore with automatic post-swap cookie & AJAX nonce refresh so admins are not logged out mid-session.
* Hardened SQL staging rewriter (`mysqldump` conditional `/*!40101 ... */` handling, `LOCK/UNLOCK TABLES` & transaction stripping, `DEFINER` stripping, foreign-key `REFERENCES` rewriting, and orphan destination table cleanup).
* Improved serialize-safe single-pass (`strtr`) URL & `WP_CONTENT_DIR`/`ABSPATH` replacement (including `http`/`https` mixed-content variants, `guid` columns, stale `upload_path` clearing, and Elementor CSS cache invalidation).

= 1.0.3 =
* Restored and hardened all core includes (`includes/class-wpbr-*.php`) and admin assets (`assets/css/admin.css`, `assets/js/admin.js`) so plugin activation and execution never fatal-error.
* Added atomic staging-table SQL import (`wpbrtmp_*` + `RENAME TABLE` swap) so live sites remain intact if an import is interrupted.
* Added automatic table-prefix and user-role capability migration (`*_user_roles`, `*_capabilities`, `*_user_level`).
* Improved `.wpress` binary archive header parser, offset-based streaming SQL/file extractor, and encrypted archive detection.
* Improved UI with live environment telemetry cards, instant tab switching, one-click export presets, preflight restore confirmation modal, step-by-step progress indicator, backup search filter, and chunked upload fallback.
* Added `uninstall.php`, deactivation lock cleanup, and HTTP Range resumable backup downloads.

= 1.0.2 =
* Added `.wpress` import support (All-in-One WP Migration backup format).
* Restore/migrate from `.wpress` files via drag-and-drop, backups tab, or server-path import.
* Backups manager now lists and manages `.wpress` files alongside `.zip` backups.

= 1.0.1 =
* Improved unlimited upload/import support.
* Added chunked upload for Backups tab uploads.
* Added "Import from server path" option (FTP/SFTP bypass for truly unlimited imports).
* Clearer "no upload size limit" messaging and adaptive chunk sizing.

= 1.0.0 =
* Initial release.
* Full-site export/import (database + files).
* Chunked export/import/upload.
* Drag-and-drop import UI.
* Advanced export options and find/replace.
* Backups manager.
* WP-CLI commands.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
