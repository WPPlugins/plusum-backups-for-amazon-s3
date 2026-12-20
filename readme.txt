=== Plusum Backups for Amazon S3 ===
Contributors: plusum
Tags: backup, amazon s3, restore, migration, s3
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 2.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic WordPress backups to Amazon S3. Restore from the admin screen, or move your site to another server or domain.

== Description ==

**Automatic WordPress backups to Amazon S3.** Restore your site from the admin screen, or move it to another server or domain. Useful for recovering from failures and for setting up test sites.

You need your own AWS account and S3 bucket, and you pay the S3 costs.

= What it does =

* Backs up the whole public folder (except caches) and the database of this WordPress to your S3 bucket, on a schedule or with "Back up now".
* Keeps the number of backups you choose and deletes older ones.
* Restores a backup from the admin screen: everything, the database only, or the files only.
* Moves a backup to another site (another server or domain). URLs and paths in the database are replaced, including serialized data, and the database connection settings of the new server are kept.
* Saves the current state before restoring, so you can undo the restore.
* Works in PHP only, inside WordPress. It does not run shell commands, and it does not change the server's crontab.

= How it works =

* Large sites are handled in small steps. Each step saves its progress, and the next step continues from there (started by a request to the site itself and by the WordPress schedule). Files are uploaded to S3 in parts of about 16 MB, so the server only needs a little free space for backups.
* While a restore loads the database, the site keeps running. The tables are switched over at the end in one go.
* Settings and keys are stored in a file outside the public folder (or, when the server does not allow that, in a protected folder under uploads). They are not stored in the database.
* Automatic backups use the WordPress schedule (WP-Cron). To run them on time, register the line shown on the settings screen in your server's cron (it runs wp-cron.php every 15 minutes).

= WP-CLI =

`wp s3backup run`, `list`, `status`, `restore <id>`, `migrate <id> --from=s3://bucket/prefix/ --new-url=https://example.com`, `rollback`, `continue`, `stop`, `prune`, `test`. From the command line, work runs without the time limit of web pages.

= Limitations =

* Only the database of the WordPress where this plugin is installed is backed up. Other WordPress installations inside the public folder are included as files only.
* To restore, the server needs free space for the downloaded backup and its extracted files.
* Multisite has not been tested.

= Plans =

A paid yearly edition is planned for 2027. This free edition keeps working without it.

== External services ==

This plugin connects to Amazon Web Services (AWS), operated by Amazon Web Services, Inc., only with the bucket and access key that you enter on the settings screen.

* **Amazon S3** (`<bucket>.s3.<region>.amazonaws.com`): backups (the files and the database of this site) are uploaded, listed, downloaded and deleted, when a backup, restore or migration runs, when you open the backup list, and when you save or check the settings.
* **AWS Security Token Service** (`sts.<region>.amazonaws.com`): asks who owns the access key (GetCallerIdentity), when you save the key and on the server check screen.
* **AWS Identity and Access Management** (`iam.amazonaws.com`) and the S3 bucket list (`s3.<region>.amazonaws.com`): read-only requests that tell how far the key reaches, when you save the key and on the server check screen.

Requests are signed with your key. Nothing is sent to the plugin's author.

AWS Customer Agreement: https://aws.amazon.com/agreement/
AWS Service Terms: https://aws.amazon.com/service-terms/
AWS Privacy Notice: https://aws.amazon.com/privacy/

== Installation ==

1. Install and activate the plugin.
2. Open Tools → S3 Backup → Settings. If this is your first time with AWS, follow "AWS setup" on that screen (create a bucket and a key).
3. Enter the bucket, region and keys, and save.
4. Choose the schedule. To run it on time, register the line shown there in your server's cron.
5. Click "Back up now" once and check that it succeeds.

== Frequently Asked Questions ==

= Where are the keys stored? =

In a settings file outside the public folder (permission 600). On servers that do not allow writing outside the public folder, in a folder under uploads with a random name, protected by .htaccess. Keys are not stored in the database and are not shown on screen after saving.

= Can I restore when WordPress itself is broken? =

The restore runs inside WordPress. If the site is broken, install a fresh WordPress and this plugin, enter the same bucket and key, and restore (or migrate) from the list.

= What happens if a step stops midway? =

The next step continues from the last saved point. If the database load stopped midway, it starts again from the beginning of that table. If the same step fails five times in a row, the work stops and an email is sent to the notification address.

= Does it back up to other storage? =

No. It is for Amazon S3 only.

== Changelog ==

= 2.3.1 =
* The restore validates the resolved parent folders of carried-over excluded files, so a symlinked parent cannot move a file outside the site or the rollback folder.
* The server check wording for a limited-scope S3 key no longer calls it a dedicated key, matching the best-effort note (the check cannot prove the scope).

= 2.3.0 =
* Hardening: the restore now validates every path taken from a backup's manifest. Archive names and excluded-file paths that contain parent-directory traversal are refused, and folders kept outside the WordPress folder are restored only to the locations this site resolves at runtime, never to a path recorded in the backup.
* The server check screen describes the S3 key scope as a best-effort estimate, because AWS does not always reveal a key's full permissions.

= 2.2.0 =
* Backups now include wp-content, the plugins folder and the uploads folder when any of them is kept outside the WordPress folder. Each is stored as a separate archive and, on a restore to the same server, put back in its original place (the restore can still be undone). Sites with the standard layout are unaffected; a migration to another server notes these folders instead of placing them, because their paths differ there.
* The server check screen now reports these outside folders as included, instead of warning that they are left out.
* The restore is further hardened against crafted archives, and the file swap falls back to copy-then-delete when the work folder and the site are on different file systems.
* The "Keys to accept" help text is more precise: the "secure only" check is best-effort, because AWS does not always reveal a key's full permissions.

= 2.1.0 =
* Renamed to "Plusum Backups for Amazon S3". Your sites, backups, settings and schedule are kept.
* Settings are stored as JSON data instead of a generated PHP file (an existing one is migrated automatically on the next load).
* The restore is hardened against crafted archives: a hard link, symlink or wp-config.php whose target resolves outside the extraction folder is refused instead of followed. The previous site is kept as a single rollback archive.
* Admin progress scripts are enqueued with wp_add_inline_script() instead of inline script tags, the notification email is sanitized, and the server-cron line quotes paths so paths with spaces work.

= 2.0.1 =
* While a backup or restore is running, a notice stays at the top of the admin screen ("Restore in progress"), even when you scroll down.
* When it finishes, the screen opens again with a notice at the top ("The restore has finished", or the error if it failed).
* The result in "Last backup" and "Last restore" tells apart "In progress", "Seems to have stopped" and "Stopped midway" (it used to say "Running (or it stopped midway)").
* If the progress cannot be read (for example, the login expired when the database was switched), the screen opens again once, then shows a button to open it again.

= 2.0.0 =
* Rebuilt to work in PHP only, inside WordPress: the database is exported and loaded through $wpdb, files are packed into tar.gz in PHP, and S3 is reached through the WordPress HTTP API. No shell commands, no direct database connections and no crontab changes.
* Backups, restores and migrations run in small steps, with progress on the admin screen and a "Stop" button.
* Restores load the database into temporary tables while the site keeps running, then switch them over at the end.
* URL replacement for migrations is done in PHP and keeps serialized data intact.
* The schedule uses WP-Cron. The settings screen shows a cron line to run it on time.
* WP-CLI commands: run, list, status, restore, migrate (with --new-url), rollback, continue, stop, prune, test.
* Restoring from UpdraftPlus backups was removed.
* Only the newest saved states from before restores are kept (3 by default).

= 1.6.4 =
* New introduction text in the plugin description and the guides.

== Upgrade Notice ==

= 2.3.1 =
Further restore hardening and clearer key-scope wording. No change for normal use.

= 2.3.0 =
Security hardening of the restore against crafted backups. No change for normal use.

= 2.2.0 =
Backups now also cover wp-content, plugins and uploads folders that are kept outside the WordPress folder.

= 2.1.0 =
Renamed to "Plusum Backups for Amazon S3". Your sites, backups, settings and schedule are kept. Settings move to a JSON file automatically.

= 2.0.1 =
Clearer progress and completion notices on the admin screen during backups and restores.

= 2.0.0 =
Works in PHP only. If you registered the command line of version 1.x in your server's cron, remove it and register the new line shown on the settings screen.
