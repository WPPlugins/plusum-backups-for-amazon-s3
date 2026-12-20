# Plusum Backups for Amazon S3

**Automatic WordPress backups to Amazon S3.** Restore your site from the admin screen, or move it to another server or domain. Useful for recovering from failures and for setting up test sites.

You need your own AWS account, and you pay the S3 costs.

日本語: [docs/README.ja.md](docs/README.ja.md)

## Please read first

- **This is the free edition.** A paid yearly edition is planned for 2027. This free edition keeps working without it.
- **No support is included.** This software is for people who can set it up themselves by reading this guide.
- The plugin shows the WordPress and PHP versions it was tested with, and shows a notice on newer versions. Please decide whether to use it based on that notice.
- **It is provided as is, without warranty.** Restoring and migrating overwrite the site. Please keep other backups too (for example, your hosting company's backups).
- You need your own AWS account, and you pay the S3 costs (storage and data transfer).

## What it does

- Sends the whole public folder (WordPress itself, wp-config.php, .htaccess and any other files, except caches) and the database of this WordPress to Amazon S3.
- Keeps the number of backups you choose; older ones are deleted after a successful backup.
- "Restore to this point" from the admin screen (everything, database only or files only). The current state is saved on the server first, so you can go back with "Undo the restore".
- Moves a backup of another site to this site (migration), replacing URLs and paths in the database, including serialized data.
- Works in PHP only, inside WordPress. It does not run shell commands, connect to the database on its own, or change the server's crontab.
- Has no remote-control features (no remote management, no REST API).
- The screens are in English and Japanese (following the WordPress user's language).

## How it works

- **Small steps.** Backups and restores run in steps of up to 25 seconds (shorter if PHP's time limit is short). Each step saves its progress, and the next one continues from there. The next step is started by a request to the site itself, by the WordPress schedule, and, while the admin screen is open, from the screen. From the command line (WP-CLI, or `php wp-cron.php` from the server cron) there is no time limit, so the work runs to the end.
- **Backups use little disk space.** The archive is written in parts of about 16 MB, and each part is uploaded to S3 and deleted right away.
- **The site keeps running during a restore.** The database is loaded into temporary tables, and the tables are switched over at the end in one go. The files are switched by renaming folders.
- **If a step stops midway,** the next step continues from the last saved point. If the database load stopped, it starts again from the beginning of that table. After five failures in a row at the same point, the work stops and an email is sent.

## Requirements

| Item | Required |
|---|---|
| WordPress | 6.2 or later |
| PHP | 8.0 or later, with zlib |
| Network | The server can reach AWS (S3, STS, IAM) over https |
| Disk | For backups, room for one or two parts (about 32 MB). For restores, room for the downloaded backup and its extracted files |

### Environments tested by the author (November 2026)

| Version | Host | OS | PHP | Database | WordPress |
|---|---|---|---|---|---|
| 2.0.0 | Xserver (Japan) | Rocky Linux 8 | 8.3.37 | MariaDB 10.11 | 7.1.5 |
| 1.x | Xserver, Sakura Internet (Japan) | Rocky Linux 8, FreeBSD 11.2 | 8.3 | MariaDB 10.11, MySQL 5.7 | 7.1.5 |

- With 2.0.0: backup, restore (also of backups made by 1.x), undo, migration to another URL, work split into small steps and resuming after a forced stop were tested on test sites.
- On other hosts, check "Tools → S3 Backup → Server check" after installing. It checks PHP, compression, the work folder, free space, the S3 connection, the key's permissions, requests to the site itself and the schedule. It only reads; nothing is changed.

## Getting started

1. Install and activate the plugin.
2. Open "Tools → S3 Backup → Server check" to see whether it works on your server.
3. Follow "4. AWS setup" in "Settings" to create an S3 bucket and an IAM user for backups (see "AWS setup" below).
4. In "1. S3 location and backups to keep", save the bucket name, region, number of backups and the email address for failures.
5. Enter the access key in "2. S3 keys" (only on a page opened over https). Before saving, listing, writing and reading in S3 are tested, and the key owner and permission scope are shown.
6. Choose daily or weekly and the time in "3. Automatic backup schedule". To run it on time, register the line shown there in your server's cron.
7. Click "Back up now" in "Status and backups", follow the progress, and check that the backup appears in the list.

## AWS setup

"4. AWS setup" on the settings screen shows the steps and a policy JSON with your bucket name filled in.

- Create the bucket with "Block all public access" on.
- We recommend turning on "Bucket Versioning" and adding the lifecycle rule shown on the screen (noncurrent versions are deleted after 14 days, incomplete uploads after 7 days). With versioning alone, deleted backups stay as previous versions forever (and you pay for them); the lifecycle rule cleans them up after 14 days.
- You can choose between two kinds of keys.

| | Key | Reach if the key leaks |
|---|---|---|
| Simple | A key of an IAM user you already have (recommended: a user with only the AWS-managed "AmazonS3FullAccess") | All S3 buckets (the whole AWS account for an administrator key) |
| Secure | A key of an IAM user just for this bucket (paste the JSON shown on the screen) | Writing and deleting only in this location; listing and reading the whole bucket (to move backups between sites). It cannot delete permanently, so with versioning and the lifecycle rule, deleted backups can be recovered for 14 days |
| Not accepted | The root key of the AWS account | Refused |

If your organization uses only dedicated keys, set "Keys to accept" to "secure only".

One key can be shared by several sites, but then each site can also read the other sites' backups that the key can reach. To keep sites apart, make one IAM user (and key) per site.

## Schedule

- Automatic backups use the WordPress schedule (WP-Cron), which runs when the site gets a visit. The time is set in the site's time ("Settings → General → Timezone").
- **To run on time (recommended),** register the line shown on the settings screen in your server's cron. It runs `wp-cron.php` every 15 minutes from the command line, so backups start close to the set time and large sites are not cut off by the time limit of web pages. If you cannot register a command, set an external cron service to open `https://<your site>/wp-cron.php` every 15 minutes.
- The plugin does not change the crontab. When you delete the site, also delete that line from the server cron.
- Deactivating the plugin removes the WordPress schedule; activating restores it.

## Restoring and migrating

- In the S3 list in "Status and backups", "Restore to this point…" opens a confirmation screen. **Clicking it does not restore anything yet.** It runs only after you type this site's domain name.
- Restoring removes changes made after that backup (posts, images, settings, contact form records, etc.). Login information also goes back to that point, so you may need to log in again.
- The current state is saved in the work folder (`rollback/`) first. If something goes wrong, use "Undo the restore". Each saved state uses the space of one site; the newest 3 are kept.
- To move a backup of another site here, install WordPress and this plugin on this server first (its database and wp-config.php connection settings are used). Enter `s3://bucket-name/wpbackup/` in "Move from a backup in another location".
- If WordPress itself is broken, install a fresh WordPress and this plugin, enter the same bucket and key, and restore or migrate from the list.

## WP-CLI

```
wp s3backup run                 # back up
wp s3backup list                # backups in S3
wp s3backup status              # settings, last backup, work in progress, saved states
wp s3backup restore <id> [--only=db|files]
wp s3backup migrate <id> --from=s3://bucket-name/wpbackup/ --new-url=https://new-domain [--noindex]
wp s3backup rollback [<point>]  # undo the restore
wp s3backup continue            # finish work that is running
wp s3backup stop                # stop work that is running
wp s3backup prune --dry-run     # delete old backups
wp s3backup test                # test the S3 connection
```

`--url` is a global option of WP-CLI, so the new URL of a migration is given with `--new-url`.

## Where settings and keys are stored

- Settings and keys are stored **in a work folder outside the public folder**, not in the database (the settings file has permission 600). Only the last 4 characters of the key are shown on screen.
  - If the public folder is named `public_html`: `s3backup/` next to it
  - Otherwise: `s3backup/<public folder name>/` in your home folder
  - If the server does not allow writing there: a folder with a random name under `wp-content/uploads/`, protected from the web by `.htaccess` and `index.php`
- The work folder holds the settings (`config.php`), logs (`logs/`, cleaned up after 90 days), state (`state/`) and the states saved before restores (`rollback/`).

## Limitations

- Only the database of the WordPress where this plugin is installed is backed up. Other WordPress installations inside the public folder are included as files only.
- A backup is not a snapshot of one moment, because it is made in steps. Sites that keep changing during the backup may have small differences between tables.
- Moving a site to a different folder in the URL (for example from `/` to `/blog/`) is not supported.
- Multisite has not been tested.
- Restoring from UpdraftPlus backups is not supported (it was available in 1.x).

## Upgrading from 1.x

- Replace the plugin. The settings, keys, schedule and records in the work folder are carried over, and backups made by 1.x can be restored by 2.0.
- 1.x ran backups from a line in the server cron (`bin/s3backup.php … run`). That file no longer exists, so **remove that line** and, if you want, register the new line shown on the settings screen. A schedule set to "Server cron" in 1.x moves to the WordPress schedule automatically.

## Removing the plugin

- Deactivating removes the WordPress schedule.
- **Deleting the plugin leaves the work folder and the backups in S3.** The work folder contains the settings file with the key, so delete it with your hosting file manager or over SSH when you no longer need it. Delete the backups in S3 from the AWS console.
- Deactivate or delete access keys you no longer use in AWS IAM.

## License

GPLv2 or later ([LICENSE](LICENSE)). No warranty.

See [CHANGELOG.md](CHANGELOG.md) for changes.

© 2026 Plusum
