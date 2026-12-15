# Release Notes for Craft Backup

## 3.0.0 - 2026-12-15

> **Breaking change:** 3.0 is a rewrite for Craft CMS 6 on top of `spatie/laravel-backup`. The config, the commands, the events, and the archive format change. To upgrade from 2.x, follow the [upgrade steps in the README for version 3](https://github.com/webhubworks/craft-backup/tree/3.x#upgrading-from-2x).

### Added
- Support for Craft CMS 6. Requires PHP 8.5.
- Backups, retention, health checks, and notifications come from `spatie/laravel-backup` 10.5, which installs with the plugin. Backups go to any Laravel disk.
- The plugin schedules `backup:clean`, `backup:run`, and `backup:monitor` every night. To schedule them yourself, set `schedule` to `false` in `config/craft/backup.php`.
- File backups leave out Craft's generated files: `public/vendor/craft`, `public/cpresources`, `storage/runtime`, `storage/backups`, and `storage/logs`.
- **Run backup** in the Backups utility runs a full backup or backs up only the database. Database backups go to every backup disk, under `<backup.name>-db/`. Each disk keeps the newest three. Cleanup, health checks, and notifications ignore them.
- The `backup:run`, `backup:download`, and `backup:sanitize` permissions for the actions in the Backups utility.

### Changed
- The Backups utility replaces Craft's Database Backup utility and takes over its `db-backup` ID, so users with access to Craft's utility keep access. It runs backups and sanitized copies as queue jobs with a timeout of 3600 seconds. Set the queue connection's `retry_after` to more than that, such as `DB_QUEUE_RETRY_AFTER=3700`.
- The utility downloads backups from every disk, up to 500 MB.
- Backup settings move to Spatie's `config/backup.php`. The plugin's own settings, `schedule` and `sanitize`, move to `config/craft/backup.php`.
- `php craft backup/sanitize` becomes `php artisan craft:backup:sanitize`. The other commands are Spatie's: `backup:run`, `backup:list`, `backup:clean`, and `backup:monitor`.
- Sanitized copies go to every backup disk, under `<backup.name>-sanitized/`, as zip files encrypted with `backup.password` when it's set.

### Removed
- The `targets` config and the `local`, `sftp`, and `fs` target drivers. Use Laravel disks instead.
- The `tar.gz` format and the `.tar.gz.enc` encryption. `scripts/decrypt.php` still opens 2.x archives.
- The signed JSON webhook. Spatie's webhook channel sends unsigned requests.
- Test notifications, upload throttling, low disk space notifications, and `x_send_file` downloads.
- The refusal to back up to public buckets and filesystems.
- All 2.x events. Use Spatie's events instead.
- The 2.x console commands, including `backup/publish-config` and `backup/decrypt`.
- The `sanitize.targets` setting.

## 2.9.0 - 2026-12-12

### Added
- The **Backup** button in the Backups utility opens a menu. **Craft DB backup** runs Craft's own database backup and downloads it, as before. **DB backup** and **Full backup** queue the plugin's `backup/run --only-db` and `backup/run`, which save to all targets and run the retention cleanup. The page follows the job and refreshes when it finishes.

### Changed
- The **Download backup** checkbox is gone. A **Sanitized copy** now always downloads when it's ready, if the browser can download it.

## 2.8.1 - 2026-12-09

### Changed
- When the database user can't create the scratch database for sanitized copies, the Backups utility explains why in an info icon next to the disabled **Sanitized copy** button. Before, it showed the reason and the `GRANT` statement as a long note next to the button.

## 2.8.0 - 2026-12-03

### Added
- Google Cloud Storage and Azure Blob Storage as backup targets. The `fs` target driver writes into their Craft filesystems from `craftcms/google-cloud` and `craftcms/azure-blob`, so the bucket and credentials stay in Craft's filesystem settings. See the README for the setup for each provider.
- Set a target to `null` or `false` in `config/backup.php` to remove it, including the bundled `local` target. Before, the bundled `local` target came back after the config merge, and a `null` target caused an error. ([#1](https://github.com/webhubworks/craft-backup/issues/1))

### Changed
- The README is reorganized: features and the comparison with `spatie/laravel-backup` come first, followed by setup, targets, and the rest of the configuration.

### Security
- The `fs` target driver refuses Google Cloud Storage filesystems with **Visibility** set to **Public**. With that setting, `craftcms/google-cloud` uploads every file with a public-read ACL, even when the filesystem has no public URLs. The driver now asks the filesystem which visibility it uploads with, so it refuses any filesystem that uploads files as public.

## 2.7.2 - 2026-11-30

### Added
- The Backups utility checks whether the database user can create the scratch database for sanitized copies. If it can't, the **Sanitized copy** button is disabled, and a note shows the `GRANT` statement for your database and user. The same note appears as a warning on the **Sanitized copy** card. A `backupCommand` or `restoreCommand` without the `{database}` token also disables the button. A passing check is cached for 24 hours; `php craft clear-caches/data` runs it again right away.

## 2.7.1 - 2026-11-30

### Security
- The `fs` target driver refuses Amazon S3 filesystems with **Make Uploads Public** turned on. `craftcms/aws-s3` turns this setting on by default and uploads every file with a public-read ACL, even when the filesystem has no public URLs. On a bucket that allows ACLs, 2.7.0 uploaded backups as publicly readable objects. If you used the `fs` driver with 2.7.0, turn the setting off and make the existing archives in the bucket private.
- The `fs` target driver refuses filesystems that an asset volume uses, so editors can't download backups from the asset index.

## 2.7.0 - 2026-11-30

### Added
- Amazon S3 as a backup target. The new `fs` target driver writes into any Craft filesystem, picked by its handle, so the bucket and credentials stay in Craft's filesystem settings. Install `craftcms/aws-s3` for S3. The driver refuses filesystems with public URLs. See the README for the setup.

### Changed
- Backups no longer copy the included files into the temp folder before archiving them. The archive reads each file from its original location, so a run needs less free space in the temp folder by the size of those files. For 20 GB of media, that's 20 GB less.

## 2.6.0 - 2026-11-24

> **Breaking change for custom target drivers:** `TargetInterface::list()` now takes a `string $kind = self::KIND_BACKUP` parameter. A driver registered through `EVENT_REGISTER_TARGET_DRIVERS` that still declares `list(): array` causes a fatal error after the update. Add the parameter and return only the files of that kind: `KIND_BACKUP`, `KIND_SANITIZED`, or `KIND_CRAFT`. The built-in `local` and `sftp` drivers are already updated.

### Added
- Sanitized copies: a database dump with personal data replaced by fake values and secrets removed, for developers and staging. Create one with `php craft backup/sanitize` or the new **Sanitized copy** button in the Backups utility. Users, addresses, the search index, sessions, tokens, and two-factor tables are covered without config. The `sanitize` config block adds rules for custom fields by handle, other tables, and tables to empty. Each target keeps only the newest copy, which appears under **Backups by target** with a **Sanitized** badge. See the README for how it works and what it doesn't cover.
- A collapsed **Sanitized copy** card in the Backups utility shows what a sanitized copy does with the current config: the targets that receive it, the user columns, password, and kept users, the rewritten tables and custom fields, and the emptied tables. It checks the rules against the database and warns about tables, columns, fields, and targets that don't exist.
- **Backups by target** also lists the dumps from Craft's own **Backup** button, with a **Craft** badge and a download. Retention and health checks ignore them.

### Changed
- Requires `fakerphp/faker`.
- `TargetInterface::list()` takes a `$kind` parameter, so targets can list sanitized copies and Craft's own dumps next to backups. See the breaking change note in this section.
- `EVENT_ARCHIVE_CREATED` also fires for sanitized copies, with `$event->kind` set to `sanitized`. Sanitized copies fire no other run events.

## 2.5.0 - 2026-11-23

### Added
- Events as extension points. `BackupRunner` fires `EVENT_BEFORE_RUN`, `EVENT_BEFORE_DB_DUMP`, `EVENT_ARCHIVE_CREATED`, `EVENT_AFTER_CLEANUP`, `EVENT_CLEANUP_FAILED`, `EVENT_AFTER_RUN`, `EVENT_RUN_FAILED`, and `EVENT_LOW_DISK_SPACE`. Handlers can cancel a whole run or the dump of one database connection. See the README for the payloads and examples.
- `EVENT_REGISTER_TARGET_DRIVERS` registers target drivers of your own, or replaces a built-in one. Runs, `backup/clean`, `backup/list`, `backup/monitor`, and the Backups utility all use the registered drivers.
- `BackupResult::$skipped` tells whether an event handler canceled the run. `backup/run` then prints "Skipped by an event handler." and exits with 0.

### Changed
- Mail, Slack, Discord, and webhook notifications are sent from listeners on `EVENT_AFTER_RUN` and `EVENT_LOW_DISK_SPACE` instead of from inside the runner.
- `backup/clean` cleans the remaining targets when one target fails, and reports every failure at the end.

### Deprecated
- `BackupRunner::list()`. Use `BackupRunner::status()`, which also returns disk usage and an error per target. `list()` now returns an empty list for a target that fails instead of throwing.

### Fixed
- One target with a broken config, such as a missing SFTP host or an unknown driver, no longer stops uploads and retention on the other targets. `backup/list` and the Backups utility show the error for that target and list the others.

## 2.4.0 - 2026-11-19

### Added
- Discord notifications. Set `BACKUP_DISCORD_WEBHOOK_URL` to post an embed with a colored sidebar (green for success, red for failure, amber for low disk space), the run ID, duration, size, per-target results, and errors. Messages show the Craft Backup logo as avatar. The `notifications.discord` block takes `username`, `avatar_url`, and the same per-event toggles as Slack.
- JSON webhook notifications. Set `BACKUP_WEBHOOK_URL` to receive a versioned JSON document (`"schema": 1`) for every enabled event. With `BACKUP_WEBHOOK_SECRET`, each request carries an `X-Craft-Backup-Signature` header with an HMAC-SHA256 of the body. See the README for the payload and how to verify the signature.
- Discord and the webhook appear on the Notifications card, each with a "Send test notification" link.
- Optional `host_fingerprint` for SFTP targets. When it's set, uploads fail if the server's host key doesn't match. When it's missing, every run logs a warning.

### Changed
- Notification messages list archive file names instead of absolute paths on the server, and show sizes in KB, MB, or GB.
- Requires `league/flysystem-sftp-v3` 3.36 or later, the first version that accepts OpenSSH `SHA256:` fingerprints.

### Fixed
- When a Slack notification failed, the logged error and the reply to "Send test notification" contained the full webhook URL, including its secret token. Delivery errors from all HTTP channels now show only the scheme, host, and port.
- Included files in a folder whose path starts with the project root's path, such as `/var/www2` next to a root of `/var/www`, were stored under a mangled path like `2/...` inside the archive. They now keep their full path, like any other file outside the project root.

## 2.3.5 - 2026-11-18

> **Heads-up:** Retention now keeps more backups than before, so targets use more disk after the update. If you rely on `delete_oldest_backups_when_using_more_megabytes_than`, check that the cap still fits.

### Fixed
- Retention kept about 11 months of history with the default settings instead of the documented ~2.5 years. Each range now starts where the newer one ends: daily after `keep_all_for_days`, weekly after daily, then monthly and yearly. The newest backup is never deleted, even when it is older than every range.
- Retention, `backup/list`, `backup/monitor`, and the Backups utility only consider archives whose filename starts with the configured `name`. Before, sites sharing a target root pruned each other's backups and counted them toward their own health checks, and the local target could prune `.zip` files written by Craft's own `db/backup --zip`. Sites that share a root need different `name` values. After changing `name`, archives written under the old name are no longer listed, pruned, or monitored.
- Uploads are written to a `.part` file and renamed once complete, so an interrupted upload no longer leaves a truncated archive that counts as the newest backup. Retention now skips targets whose upload failed in the same run.
- An encryption or archiving error no longer leaves an unencrypted archive in `storage/runtime/temp/craft-backup/`. Archives are built inside the per-run folder, which is removed after every run. An `encryption.key` that is not base64-encoded 32 bytes now fails config validation before the database dump starts.
- The Backups utility card endpoints and the Slack test action now require the Backups utility permission instead of control panel access only.

## 2.3.4 - 2026-05-08

### Fixed
- DB dumps no longer leave a copy in `storage/backups/`. `DbDumper` previously called Craft's `$db->backup()`, which always writes to `storage/backups/{sitename}--{date}--{version}.sql` first, then renamed the file into staging — leaving an orphan whenever the rename failed silently or the run was interrupted between the two calls. It now calls `$db->backupTo($target)` to write the dump straight into the staging directory.

## 2.3.3 - 2026-05-08

### Fixed
- Archives left behind in `storage/runtime/temp/craft-backup/` after every run. The runner removed the per-run staging subdirectory but not the archive file itself, which sits one level up; it's now unlinked in the same `finally` block. Dry runs still preserve the archive so its path stays inspectable.

## 2.3.2 - 2026-05-07

### Fixed
- Suppressed `Attempting to set settings on a plugin that doesn't have settings: backup` warnings logged on every request. Craft auto-merges `config/backup.php` into plugin settings and calls `setSettings()` during plugin construction; since the plugin loads its config independently via `BackupConfig::load()` and defines no settings model, `Plugin::setSettings()` is now a no-op.

## 2.3.1 - 2026-05-07

### Fixed
- Project config now overrides bundled defaults predictably for list-shaped values. Previously `yii\helpers\ArrayHelper::merge` appended numeric-indexed lists, so a project `monitor_backups` rule was added on top of the bundled default rule (causing duplicate per-target check rows) and project `source.include`/`exclude` paths inherited the bundled paths alongside their own. Lists now replace wholesale; maps still merge by key.

## 2.3.0 - 2026-05-07

### Added
- New `source.split_db_and_files` config option. When enabled, each run produces two archives — one containing the database dumps, one containing the included files — instead of a single combined archive. Both archives share a runId in their filenames (e.g. `…-a1b2c3d4-db.zip` and `…-a1b2c3d4-files.zip`) and are treated as one logical backup by retention (GFS bucketing, size cap) and health checks (`min_number_of_backups`).

### Changed
- `BackupResult::$archivePath` (single, nullable) replaced by `BackupResult::$archivePaths` (list). One entry for combined runs, two for split runs.

## 2.2.0 - 2026-05-07

### Added
- Craft CMS 4 support. The plugin now installs on Craft 4.4+ and Craft 5, on PHP 8.1+.

## 2.1.0 - 2026-05-01

### Added
- Per-row "Download" button on the "Backups by target" card for `local` targets. Clicking streams the backup file to the browser via a CSRF-protected POST. Gated by a new `backup:download` user permission (admins pass automatically); the button is hidden for users without the permission and for non-`local` targets.
- New `download` config block with `max_bytes` (default `'500MB'`), `x_send_file`, and `x_send_file_uri_prefix`. Files larger than `max_bytes` render the download control disabled with a tooltip showing the absolute on-server path so admins can fetch via SCP/SFTP. Setting `x_send_file` to `'X-Sendfile'` (Apache) or `'X-Accel-Redirect'` (nginx) hands the response off to the web server, bypasses the size cap, and frees the PHP-FPM worker immediately.

## 2.0.2 - 2026-04-29

### Changed
- Timestamps in the "Backup health" and "Backups by target" cards now render as a localized relative time (e.g. "2 hours ago") via Carbon's `diffForHumans()`, with the previously-shown absolute date surfaced as an instant tooltip on hover.

## 2.0.1 - 2026-04-29

### Added
- "Notifications" card on the Backup utility, collapsed by default. Lists each configured channel (mail, Slack) with the events it fires on — recipients per event for mail, enabled/disabled per event for Slack — plus the Slack channel override when set. The card hides itself entirely when no notification channels are configured.
- "Send test notification" link in the Slack row that posts a test message to the configured webhook, ignoring per-event flags. Used to confirm setup or debug silence.

## 2.0.0 - 2026-04-29

> ⚠️ **Breaking change.** Notification config has moved out of `logging` into a new top-level `notifications` block. Update your `config/backup.php`:
>
> - `logging.notify_on_failure` → `notifications.mail.on_failure`
> - `logging.notify_on_success` → `notifications.mail.on_success`
> - `logging.notify_on_low_disk_space` → `notifications.mail.on_low_disk_space`

### Added
- Slack notifications via Incoming Webhooks. Configure under `notifications.slack` with `webhook_url` (also overridable via `BACKUP_SLACK_WEBHOOK_URL`), optional `channel`/`username`/`icon`, and per-event `on_failure`/`on_success`/`on_low_disk_space` toggles. Slack receives the same content as the corresponding mail notification.

### Changed
- Notification config moved from `logging.notify_on_*` to `notifications.mail.on_*` (see breaking-change note above).

## 1.2.12 - 2026-04-28

### Added
- "Backups by target" disk usage bar now overlays a darker first segment showing how much of the volume's used space is taken up by the listed backup files, with a matching size in the legend (e.g. `8.42 GB backups`).

## 1.2.11 - 2026-04-28

### Added
- Optional `retention.delete_oldest_backups_when_using_more_megabytes_than`: hard size cap, in megabytes, applied after the GFS rules. If the total size of the kept backups exceeds the cap, the oldest are pruned one by one until the total fits. The newest backup is always retained, even if it alone exceeds the cap. Set to `null` to disable.

## 1.2.10 - 2026-04-28

### Changed
- Moved the per-target disk usage row to the bottom of the "Backups by target" card, separated from the file table and lock legend by a hairline divider so it reads as card metadata rather than a header.

## 1.2.9 - 2026-04-28

### Added
- `warn_when_disk_space_is_lower_than` now also accepts a percentage of total disk (e.g. `'20%'`, `'12.5%'`) in addition to absolute byte counts and shorthand. The "Backups by target" card surfaces the percent next to the resolved bytes in the legend and threshold marker tooltip (e.g. `warn below 11.22 GB free (20%)`).

## 1.2.8 - 2026-04-28

### Added
- Per-target disk usage bar above each tab in the "Backups by target" card, showing used/free space. Optional `warn_when_disk_space_is_lower_than` per `monitor_backups` rule (e.g. `'5GB'`, `'500MB'`, or a percentage like `'20%'`) draws a warn marker on the bar and turns it red once free space drops below the threshold. Only the `local` driver reports disk usage.
- `logging.notify_on_low_disk_space`: email recipients alerted after a backup run if any target's free space fell below its configured warn threshold.

### Changed
- Renamed the Utilities entry from "Backup" to "Backups".

## 1.2.7 - 2026-04-28

### Changed
- Backups-by-target table now also shows a grey open-lock icon for `.zip` files that are not password protected. On local target tabs the legend explains both lock states; non-local tabs only show the "zip detection is available for local targets only" note, so a missing icon no longer reads as "encryption unknown".

## 1.2.6 - 2026-04-28

### Added
- Per-target checks card now expands to reveal each individual check (target reachable, minimum backup count, youngest backup age) with pass/fail/skipped state. Failing targets auto-expand.
- "Show checks" toggle on the Backup health card surfaces high-level signals: monitoring configured, last run recorded, last run succeeded, a successful backup exists, all targets healthy.
- German translations (`src/translations/de/backup.php`) covering the full string catalog.

### Changed
- `BackupMonitor` now evaluates every configured check independently instead of bailing on first failure, and routes user-facing labels and reasons through `Craft::t('backup', …)` so the UI and `./craft backup/monitor` JSON output respect the active language.
- Duration formatting in monitor results uses integer-only composites (`3h 12min`, `2d 4h`) instead of decimal hours/days like `2.1h`.
- Backups-by-target table capped at 6.5 visible rows so the half-cut row hints at scrollability.
- Renamed the table column "Modified" to "Created" — backup files are written once, so the file's mtime is effectively its creation time.

## 1.2.5 - 2026-04-27

### Added
- Green lock icon next to password-protected `.zip` files in the "Backups by target" card, with a legend explaining that detection is available for local targets only.

## 1.2.4 - 2026-04-27

### Added
- Optional `date_time_format` config value applied to the timestamps shown in the "Backup health" and "Backups by target" cards.

### Changed
- Tightened status badge layout in the Backup utility cards so badges no longer hang-indent when wrapping and per-target check badges only take the width they need.

## 1.2.3 - 2026-04-26

### Changed
- Deferred per-card data loading on the status page so it now renders immediately with skeleton placeholders and isolates failures to individual cards.

## 1.2.2 - 2026-04-26

### Changed
- Renamed plugin to "Backup".
- Updated plugin icon.
- Moved backup health overview from a dedicated control panel section into a utility under Utilities.
- Reworked the status page layout into single cards and adjusted styling.

## 1.2.1 - 2026-04-25

### Security
- Pinned `phpseclib/phpseclib` to `^3.0.51` to pick up upstream security fixes.

## 1.2.0 - 2026-04-25

### Added
- Control panel status page showing last/next run, recent results, and per-target health.
- `BackupMonitor` health checks surfaced in the UI (translations, templates, asset bundle).
- `RunStateStore` to persist run state for the status page.

## 1.1.1 - 2026-04-24

### Added
- Health check documentation in the README.

## 1.1.0 - 2026-04-24

### Added
- `backup/monitor` console command for verifying that recent backups exist and meet freshness/size thresholds, including notifications on failure.

## 1.0.0 - 2026-04-24

Initial release.

### Added
- Console commands modelled after `spatie/laravel-backup`:
  - `backup/run` with `--only-db`, `--only-files`, `--only-to`, `--disable-cleanup`, `--dry-run`
  - `backup/list`
  - `backup/clean` with `--only-to`, `--dry-run`
  - `backup/publish-config`
  - `backup/decrypt`
- Target drivers: `local` and `sftp` (via `league/flysystem-sftp-v3`). Multiple targets per run, retention applied per target independently.
- Archive containers: `zip` (default, optional AES-256 password) and `tar.gz` (with optional custom AES-256-CBC + HMAC-SHA256 envelope).
- Dependency-free `scripts/decrypt.php` recovery script.
- Grandfather-Father-Son retention policy with configurable daily/weekly/monthly/yearly buckets.
- Mail notifications on success and failure via Craft's mailer.
- Optional upload throttling via streaming stream filter.
- Env-var overrides for all sensitive config keys (`BACKUP_NAME`, `BACKUP_ARCHIVE_PASSWORD`, `BACKUP_ENCRYPTION_ENABLED`, `BACKUP_ENCRYPTION_KEY`, `BACKUP_SFTP_*`).
