# WP Backup & Restore

Export, import, backup, and migrate your entire WordPress site — database, media, themes, plugins, and core files — in a single click with no plugin-imposed upload size limits.

## Key Features

- **One-Click Full Site Export (`.zip`)** — Packages `manifest.json`, `database.sql`, and WordPress files using chunked streaming steps that avoid PHP timeouts and file-descriptor exhaustion.
- **`.zip` & `.wpress` (v1 & v2) Import Support** — Native support for WP Backup & Restore `.zip` archives and All-in-One WP Migration `.wpress` backups (including v2 CRC32 headers/EOF blocks, chunked `zlib`/`gzip`/`bzip2` compression, and AES-256-CBC password-protected `.wpress` backups).
- **Unlimited Chunked Uploads + Server Path Restore** — Adaptive chunked uploads bypass `upload_max_filesize` and `post_max_size`, with automatic chunk downsizing on restrictive proxies and direct FTP/SFTP server-path imports.
- **Atomic Staging Database Restore** — Imports SQL into temporary `wpbrtmp_*` staging tables first, runs serialize-safe URL/path migration and automatic `$table_prefix` capability adjustments, and swaps tables atomically via `RENAME TABLE`.
- **Serialize-Safe Search & Replace** — Handles nested PHP serialized arrays, objects, `__PHP_Incomplete_Class` payloads, and JSON-escaped block/builder URLs without corrupting byte lengths.
- **Export Presets & Granular Exclusions** — Choose *Full Site*, *Database Only*, *Files Only*, or *Lean Migration*, or customize exclusions (spam comments, revisions, transients, cache, media, themes, inactive themes/plugins, mu-plugins, or wildcard path rules).
- **Backups Manager** — Search, upload, download (with HTTP `Range` resume support), restore, and delete stored backups in `wp-content/uploads/wpbr-backups/` (protected by `.htaccess`, `web.config`, and `index.php`).
- **WP-CLI Commands** — Full command-line automation via `wp wpbr export`, `wp wpbr import`, and `wp wpbr backups`.

## Installation

1. Copy the `wp-backup-restore` directory into `/wp-content/plugins/` (or upload the plugin ZIP via **Plugins → Add New → Upload Plugin**).
2. Activate **WP Backup & Restore** in **Plugins**.
3. Open **WP Backup & Restore** in the WordPress admin menu.

## WP-CLI Usage

```bash
# Export full site
wp wpbr export

# Export to custom path excluding media and spam comments
wp wpbr export --out=/tmp/site.zip --no-media --no-spam-comments

# Import a .zip or .wpress backup
wp wpbr import /path/to/backup.zip --yes

# List stored server backups
wp wpbr backups
```

## License

GPL-2.0-or-later
