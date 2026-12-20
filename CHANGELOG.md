# Changelog

## 2.3.1 — 2026-12-15
- Restore hardening: the carry-over of excluded files now resolves the parent folders of both source and destination with `realpath` and moves a file only when both stay inside the rollback keep and the site root (`PZS3B_Util::inside()`), so a symlinked parent directory cannot redirect a move outside those folders.
- The server check's "Key permissions" label for a limited-scope key no longer asserts that it is a dedicated key; it now states only that the checks found no access to other AWS services or buckets, consistent with the best-effort caveat (the permission probes cannot establish a dedicated scope).

## 2.3.0 — 2026-12-11
- Restore hardening: all paths taken from a backup `manifest` are validated. Archive/part names and excluded-file paths that contain parent-directory traversal (`..`) are refused (`PZS3B_Util::safe_rel()`), and directories kept outside the WordPress folder (ABSPATH) are restored only to the locations the site resolves at runtime via `extra_roots()` (`WP_CONTENT_DIR`, `WP_PLUGIN_DIR`, `wp_upload_dir()`), never to an absolute path recorded in the manifest. A crafted backup can no longer write or move files outside the work, site and rollback folders.
- The server check screen now reports the S3 key's permission scope as a best-effort estimate (AWS does not always reveal a key's full permissions), consistent with the admin help text. A key classified as "limited" is no longer presented as definitely dedicated.

## 2.2.0 — 2026-12-06
- Backups now include `WP_CONTENT_DIR`, the plugins directory and the uploads directory when any of them is located outside the WordPress folder (ABSPATH). Each such directory is stored as a separate archive (`ext-<name>.tar.gz`) and, on a restore to the same server, put back in its original place (the restore can still be undone). Sites with the standard layout are unaffected. A migration to another server does not place these directories automatically, because their paths differ there; it notes them so they can be placed by hand.
- The server check screen now reports these outside directories as included in the backup, instead of warning that they are left out.
- The restore refuses a backup `wp-config.php` whose path resolves outside the extraction folder (a symlinked parent directory is also caught).
- The directory swap during a restore falls back to copy-then-delete when a plain rename is not possible (for example, when the work folder and the site are on different file systems).
- The "Keys to accept" help text describes the "secure only" check more precisely: it is best-effort, because AWS does not always reveal a key's full permissions, so a strong key may still be accepted when its scope cannot be determined.

## 2.1.0 — 2026-11-30
- Renamed to "Plusum Backups for Amazon S3" (slug `plusum-backups-for-amazon-s3`) for the WordPress.org plugin directory. Your sites, backups, settings and schedule are kept.
- Settings are stored as JSON data instead of a generated PHP file; an existing `config.php` is migrated automatically on the next load.
- Restore is hardened against crafted archives: a hard link, symlink or `wp-config.php` whose target resolves outside the extraction/staging folder is refused instead of followed.
- A restore now keeps the previous site as a single rollback archive instead of loose files.
- Admin progress scripts are enqueued with `wp_add_inline_script()` instead of inline `<script>` tags.
- The notification email address is sanitized with `sanitize_email()` before it is stored or used.
- The server-cron line quotes the PHP and `wp-cron.php` paths, so paths containing spaces work.
- The server check screen warns when `WP_CONTENT_DIR`, the plugins directory or the uploads directory is located outside the WordPress folder (they were not yet included in the backup).

## 2.0.1 — 2026-11-26
- While a backup or restore is running, the progress notice stays at the top of the admin screen ("Restore in progress (going back to the backup …)"), even when you scroll down.
- When it finishes, the screen opens again with a notice at the top: "The restore has finished. The site is back to the state as of …", or what went wrong if it failed. The same for backups.
- "Last backup" and "Last restore" show "In progress", "Seems to have stopped (no progress for N minutes)" or "Stopped midway", instead of "Running (or it stopped midway)".
- If the progress cannot be read three times in a row (for example, the login expired when the database was switched), the screen opens again once (going to the login page if needed); after that it shows an "Open again" button instead of reloading repeatedly.
- The notice parameter is removed from the address after it is shown, so reloading does not show it again.

## 2.0.0 — 2026-11-26
- Rebuilt to work in PHP only, inside WordPress, for the WordPress.org plugin directory. No shell commands (tar, mysqldump, mysql, crontab), no direct database connections and no curl: the database is exported and loaded through `$wpdb`, files are packed into tar.gz in PHP, and S3 is reached through the WordPress HTTP API. The archive format is the same as 1.x, and backups made by 1.x can be restored.
- Backups, restores and migrations run in small steps (up to 25 seconds each, saved after every step). The next step is started by a request to the site itself, by the WordPress schedule, and from the admin screen while it is open. From the command line, the work runs to the end.
- Backups are uploaded to S3 in parts of about 16 MB, each deleted right after upload.
- Restores load the database into temporary tables while the site keeps running, then switch them over at the end. If a step stops midway, the load starts again from the beginning of that table.
- Migrations replace URLs and paths in PHP, keeping serialized data (including nested and object data) intact.
- The admin screen shows the progress, with a "Stop" button.
- The schedule uses WP-Cron. The settings screen shows a line to register in the server cron (`php wp-cron.php` every 15 minutes) and when it last ran. The plugin no longer changes the crontab. A 1.x schedule set to "Server cron" moves to the WordPress schedule automatically.
- After a restore, the WordPress schedule is rebuilt from the saved schedule.
- The work folder falls back to a protected folder under uploads when the server does not allow a folder outside the public folder.
- Only the newest saved states from before restores are kept (`keep_rollbacks`, 3 by default).
- The server check screen checks PHP, compression, the work folder, free space, the S3 connection, the key's permissions, requests to the site itself and the schedule.
- WP-CLI commands: `run`, `list`, `status`, `restore`, `migrate` (the new URL is `--new-url`), `rollback`, `continue`, `stop`, `prune`, `test`.
- Removed: the entry point that ran without WordPress (`bin/`), restoring from UpdraftPlus backups, backing up the databases of other WordPress installations in the public folder, the "Upload method" and "Part size" settings, and `Update URI`.
- Added readme.txt. The Japanese guide moved to docs/README.ja.md.

## 1.6.4 — 2026-11-26
- New introduction in the plugin description and at the top of the guides: "Automatic WordPress backups to Amazon S3. Restore your site from the admin screen, or move it to another server or domain. Useful for recovering from failures and for setting up test sites."
- The guides say that moving to the 2027 edition only means replacing the ZIP: settings, keys, schedule, records and the backups in S3 are carried over.

## 1.6.3 — 2026-11-26
- "Status and backups" starts with a summary: the result of the last backup, the last successful backup in S3, the schedule and the number of backups kept in S3. The settings table moved further down.
- The last button of a restore says what it does ("Overwrite this site and restore", "Overwrite this site and migrate", database or files only), and a note says it starts at once.
- "Back up now" shows that older backups are deleted after it succeeds.
- The descriptions of key permissions are accurate: a secure key writes and deletes only in its location but lists and reads the whole bucket; one key shared by several sites can read their backups; the 14 days need versioning and the lifecycle rule.
- The guides list the tested environments in detail.

## 1.6.2 — 2026-11-26
- Added the LICENSE file (GPLv2 or later), `License URI` and `Update URI: false` (so a plugin with the same name on WordPress.org is never offered as an update).
- Added the user guides (README.md in English, README.ja.md in Japanese) and this changelog.

## 1.6.1 — 2026-11-26
- The plugin name is now "S3 Backup (Plusum)" ("S3 バックアップ（プラズム）" in Japanese).

## 1.6.0 — 2026-11-26
- The admin screens are written in English and translated into Japanese (languages/).
- Times follow the site's time zone (Settings → General). Backup IDs and logs use it even when running without WordPress.
- The schedule is set in the site's time and written to the server cron in the server's time, following daylight saving time changes.
- Old backups are deleted in the order they were stored in S3 (not by ID), so changing the time zone never deletes the newest ones.

## 1.5.0 — 2026-11-24
- The plugin knows which WordPress and PHP versions it was tested with, and shows a notice on newer versions.

## 1.4.0 — 2026-11-20
- The schedule cleans itself up: deactivating removes the cron line (activating restores it); if the site is gone, the cron line is removed and an email is sent.

## 1.3.0 — 2026-11-17
- Simple and secure keys. The key's permission scope (root, administrator, all of S3, limited) is detected and shown; root keys are refused, and "accept only secure keys" can be chosen.

## 1.2.0 — 2026-11-17
- The S3 location, keys, schedule and number of backups to keep can be set in the admin screen.
- On servers with little space, backups are uploaded while being created, and restores extract while downloading.
- Added the "Server check" screen.

## 1.1.0 — 2026-11-17
- "Restore as a migration" and "Move from a backup in another location" in the admin screen.

## 1.0 — 2026-11-16
- Backup of the whole public folder and the database to Amazon S3, restore, undo of a restore, and migration over SSH.
