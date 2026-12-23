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

> ⚠️ **This is a plugin, NOT a theme.** Do **not** install it via
> **Appearance → Themes → Add New → Upload Theme** — WordPress will reject it
> with *"The theme is missing the `style.css` stylesheet"*, because themes
> require a `style.css` with a `Theme Name:` header and this package has none
> (by design). Always install it via **Plugins → Add New → Upload Plugin**.

### Option A — Upload the plugin ZIP (recommended)

1. Get a plugin ZIP — either the `wp-backup-restore.zip` release asset, or
   build one yourself (see [Building a plugin ZIP](#building-a-plugin-zip)).
   > **GitHub "Download ZIP" note:** `WP-Backup-Restore-main.zip` downloaded
   > from **Code → Download ZIP** also works, but upload it via **Plugins**
   > (not Themes). WordPress will install it into
   > `wp-content/plugins/WP-Backup-Restore-main/` and detect
   > `wp-backup-restore.php` inside it. The folder name does not need to be
   > exactly `wp-backup-restore`.
2. In wp-admin go to **Plugins → Add New → Upload Plugin → Choose File**,
   select the ZIP, and click **Install Now**.
3. Click **Activate Plugin**.
4. Open **WP Backup & Restore** in the WordPress admin menu.

### Option B — Manual / FTP install

1. Unzip the package on your computer.
2. Copy the extracted folder (containing `wp-backup-restore.php`) to
   `/wp-content/plugins/` on your server, e.g. via FTP/SFTP:
   `/wp-content/plugins/wp-backup-restore/wp-backup-restore.php`.
3. Activate **WP Backup & Restore** in **Plugins**.
4. Open **WP Backup & Restore** in the WordPress admin menu.

### Building a plugin ZIP

Run the included script from the repository root:

```bash
bash bin/build-plugin-zip.sh
# → creates build/wp-backup-restore.zip
```

The script packages only the plugin files under a single top-level
`wp-backup-restore/` folder (the layout WordPress expects for plugin uploads),
excluding `.git`, CI config, and build output. Upload the resulting
`build/wp-backup-restore.zip` via **Plugins → Add New → Upload Plugin**.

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
