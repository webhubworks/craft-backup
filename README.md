# Backup

**Database and file backups for Craft CMS 6, built on `spatie/laravel-backup`.** The plugin sets up Spatie's package for Craft. It schedules the nightly backup, cleanup, and health check, keeps Craft's generated files out of the archive, and adds a Backups utility to the control panel. It also creates sanitized database copies with personal data replaced, for developers and staging.

Backups, retention, health checks, and notifications all come from Spatie's package. You configure them in Spatie's `config/backup.php`, and [Spatie's documentation](https://spatie.be/docs/laravel-backup) applies as written. The plugin is free.

Version 3 is for Craft CMS 6. For Craft 4 and 5, use version 2.

## Features

- **Backups to any Laravel disk**, such as a local folder, Amazon S3, or an SFTP server, with Spatie's retention, health checks, and notifications by mail, Slack, Discord, or webhook.
- **Craft-aware file backups** that leave out generated files, such as `public/cpresources` and `storage/runtime`.
- **A nightly schedule** for backup, cleanup, and health check. Laravel's scheduler is all it needs.
- **Backups utility** in the control panel: backup health, health checks for each disk, the backups on each disk with downloads, and the configured notifications. It replaces Craft's Database Backup utility.
- **Sanitized copies:** a database dump with personal data replaced by fake values, for developers and staging.

## Requirements

- Craft CMS 6
- PHP 8.5 or later
- The PHP `zip` extension
- The dump tool for your database on the `PATH`: `mysqldump` for MySQL and MariaDB, `pg_dump` for PostgreSQL
- For sanitized copies, also the database client on the `PATH`: `mysql` for MySQL and MariaDB, `psql` for PostgreSQL
- Laravel's scheduler and a queue worker

The plugin installs `spatie/laravel-backup` 10.5 or later as a dependency.

## Installation

1. Install the plugin:

    ```bash
    composer require webhubworks/craft-backup
    php artisan craft:plugin:install backup
    ```

2. Publish Spatie's config to `config/backup.php`:

    ```bash
    php artisan vendor:publish --provider="Spatie\Backup\BackupServiceProvider"
    ```

    Set at least the destination disks in `backup.destination.disks` and the mail recipient in `notifications.mail.to`. For details, see [Configuration](#configuration).

3. Run Laravel's scheduler every minute, for example from cron:

    ```
    * * * * * cd /path/to/site && php artisan schedule:run >> /dev/null 2>&1
    ```

    The plugin's nightly commands run on one server only, so the default cache store has to support atomic locks, such as `database`, `redis`, or `memcached`.

4. Set the queue connection's `retry_after` to more than 3600 seconds. The utility runs backups and sanitized copies as queue jobs that can take up to an hour. With a lower `retry_after`, a worker starts a long job a second time, and the queue manager shows the job as failed while it still runs. For the `database` queue connection, set it in `.env`:

    ```
    DB_QUEUE_RETRY_AFTER=3700
    ```

5. Test the setup with a database-only backup:

    ```bash
    php artisan backup:run --only-db
    ```

## Configuration

### Spatie's config

`config/backup.php` is Spatie's config file. It sets what to back up, where to, the retention, the health checks, and the notifications. For every option, see [Spatie's documentation](https://spatie.be/docs/laravel-backup).

Destinations are Laravel disks from `config/filesystems.php`. Amazon S3 needs `league/flysystem-aws-s3-v3`, SFTP needs `league/flysystem-sftp-v3`, and Slack notifications need `laravel/slack-notification-channel`.

An archive holds your database and, by default, your `.env`. The plugin doesn't check whether a disk is public, so back up to a private bucket or a folder outside the web root, and set an archive password in `BACKUP_ARCHIVE_PASSWORD`.

### What gets backed up

Spatie's defaults back up the default database connection and the project folder, `base_path()`, without `vendor`, `node_modules`, and `storage/framework`. The plugin adds these folders to `backup.source.files.exclude` at runtime, so you don't need to list them:

- Craft's generated files: `vendor/craft` and `cpresources` in the web root, `public_path()`, and `runtime`, `backups`, and `logs` in `storage_path()`
- Spatie's temporary directory, `backup.temporary_directory` or `storage/app/backup-temp`, where sanitized copies are built
- The `<backup name>-sanitized` folder of sanitized copies on every destination disk with the `local` driver

### Plugin config

To change the plugin's own settings, publish its config to `config/craft/backup.php`:

```bash
php artisan vendor:publish --tag=backup
```

The file has two keys: `schedule` and `sanitize`. For `sanitize`, see [Sanitized copy](#sanitized-copy).

### Schedule

With `schedule` set to `true`, the default, the plugin schedules these commands every day:

| Time | Command | Notes |
|---|---|---|
| 01:00 | `backup:clean` | Deletes old backups by Spatie's `cleanup` rules. |
| 01:30 | `backup:run` | Skips the run while an earlier one still runs. |
| 03:00 | `backup:monitor` | Checks the `monitor_backups` rules and sends a notification. |

Each command runs on one server only. To pick your own times, set `schedule` to `false` and schedule the commands in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:clean')->dailyAt('02:00')->onOneServer();
Schedule::command('backup:run')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
Schedule::command('backup:monitor')->dailyAt('04:00')->onOneServer();
```

## Backups utility

The Backups utility, under **Utilities** > **Backups**, replaces Craft's Database Backup utility and takes over its ID, `db-backup`. If you had access to Craft's Database Backup utility, you keep access to the Backups utility.

The utility shows the following:

- **Health:** the last run, the last successful run, the schedule, and the result of the last health check.
- **Checks:** Spatie's health checks for each disk.
- **Backups:** the full and database backups on each disk, with the disk usage.
- **Notifications:** the configured channels and the events each one receives.
- **Sanitized copy:** the newest copy, and what a copy does with your config.

Each action in the utility needs its own permission:

| Action | Permission | Notes |
|---|---|---|
| Run a backup | `backup:run` | **Full backup** queues a job that runs `backup:run`. **Database only** queues a [database backup](#database-backups). |
| Download a backup | `backup:download` | Works for every disk. Files over 500 MB are refused; get those from the disk directly. |
| Create a sanitized copy | `backup:sanitize` | Queues a job. |

### Database backups

To save a snapshot of the database before a deployment or a migration, select **Run backup** > **Database only** in the Backups utility. The backup goes to every disk in `backup.destination.disks`, into a `<backup.name>-db/` folder. Each disk keeps the newest three.

A database backup doesn't replace a full backup, so Spatie's cleanup and health checks ignore it, and the utility doesn't count it as the last run. It sends no notifications. If it fails, the utility says so, and the queue manager shows the error.

This applies only to backups from the utility. If you run `php artisan backup:run --only-db` yourself, Spatie stores the archive with the full backups and counts it as one.

## Sanitized copy

A sanitized copy is a database dump with personal data replaced by fake values and secrets removed. Hand it to developers or load it into staging instead of a production dump. It isn't a backup: never restore production from it.

Create one with `php artisan craft:backup:sanitize`, or from the Backups utility, which queues a job. The copy goes to every disk in `backup.destination.disks`, into a `<backup.name>-sanitized/` folder. Each disk keeps only the newest copy. Spatie's cleanup and health checks ignore sanitized copies.

### How it works

1. The plugin dumps the site database.
2. It restores the dump into a scratch database on the same server, named `<db>_sanitize_<runId>`.
3. It rewrites the scratch database.
4. It dumps the scratch database and drops it, even when a step fails.
5. It zips the dump, encrypted with AES-256 when `backup.password` is set, and writes it to every disk.

The plugin only reads the live database. The database user needs to create, fill, and drop the scratch database. A grant on the scratch databases' names is enough, so the live database's grants stay as they are. On MySQL and MariaDB:

```sql
GRANT ALL PRIVILEGES ON `<db>\_sanitize\_%`.* TO '<user>'@'<host>';
```

On PostgreSQL, the user needs `CREATEDB`: `ALTER ROLE <user> CREATEDB;`. On ddev, run the grant with:

```bash
ddev mysql -uroot -proot -e "GRANT ALL PRIVILEGES ON \`db\_sanitize\_%\`.* TO 'db'@'%';"
```

When it opens, the Backups utility checks the privileges by creating and dropping a database named `<db>_sanitize_probe`. Without the privileges, it disables sanitized copies and shows the grant for your database and user. A passing check is cached for 24 hours. If the privileges are revoked in that time, the next run fails with an error. To check again right away, clear the application cache:

```bash
php artisan cache:clear
```

If you set Craft's `backupCommand` or `restoreCommand`, both need the `{database}` token, so the plugin can point them at the scratch database. Sanitized copies can't run when either is `false`.

### What's sanitized without any config

- **Users:** email, unverified email, username, first, last, and full name, the last login IP, the remember token, and the password. Every sanitized user gets the password from `sanitize.password`, `password` by default, so you can log in as anyone on staging. To keep the original password hashes, set it to `null`. Admins stay as they are; to change that, set `sanitize.keep_users`.
- **Addresses:** names, organization, tax ID, street lines, postal code, sorting code, and coordinates.
- **Emptied tables:** the search index, sessions, caches, the queue, tokens, two-factor authentication, SSO identities, OAuth tokens and device codes, AI agent conversations, and element activity. Also the Craft 4 `content` and `matrixcontent_*` tables, if an earlier upgrade left them behind.
- **GraphQL tokens:** replaced, except the public schema's token.

### Your own rules

Add your rules to `sanitize` in `config/craft/backup.php`. A rule is a [Faker formatter](https://fakerphp.org/formatters/) name or a closure that returns the new value. Empty values are never passed to a rule.

```php
'sanitize' => [
    // Locale for the fake values.
    'faker_locale' => 'de_DE',
    // Custom fields by handle, across all element types.
    'fields' => [
        'phone' => 'phoneNumber',
        'notes' => fn (\Faker\Generator $faker, mixed $value) => $faker->sentence(),
    ],
    // Columns of other tables. Use names without the table prefix.
    'tables' => [
        'commerce_orders' => ['email' => 'safeEmail'],
    ],
    // Tables whose rows are deleted. The table structure stays. Glob patterns match many tables.
    'empty_tables' => ['formie_submissions', 'freeform_submissions*'],
    // Users left as they are. Receives the users row as an array.
    'keep_users' => fn (array $user) => str_ends_with($user['email'], '@example.com'),
],
```

A closure receives the Faker generator, the current value, and the row with the values earlier rules already produced. Field rules with a formatter name only touch text values; for fields that store arrays, such as Table or Link fields, use a closure. Rules for tables, columns, or fields that don't exist are skipped with a warning in the log, and the Backups utility lists them.

### What it doesn't cover

- Free text, such as rich text bodies or entry titles, can still name people.
- Plugin settings in the `projectconfig` table can hold API keys in plain text.
- Plugin tables, such as Formie, Freeform, or Commerce data, need your own `empty_tables` or `tables` rules.

Check a copy before you share it outside your team.

## Commands

The backup commands are Spatie's. For all their options, see [Spatie's documentation](https://spatie.be/docs/laravel-backup).

```bash
php artisan backup:run                     # Back up the database and files to every disk
php artisan backup:run --only-db           # Skip the files
php artisan backup:run --only-files        # Skip the database
php artisan backup:run --only-to-disk=s3   # Back up to the disk named "s3" only
php artisan backup:list                    # List the backups on each disk
php artisan backup:clean                   # Delete old backups by the cleanup rules
php artisan backup:monitor                 # Check the monitor_backups rules
php artisan craft:backup:sanitize          # Create a sanitized copy of the database
```

## Upgrading from 2.x

Version 3 runs on `spatie/laravel-backup`, so the config, the commands, the events, and the archive format change.

1. Save a copy of your 2.x `config/backup.php`. Craft 6 reads that path as Spatie's config, so the 2.x file can't stay.
2. Update the plugin:

    ```bash
    composer require webhubworks/craft-backup:^3.0
    ```

3. Publish Spatie's config, and carry your settings over with the [config map](#config-map).
4. For each 2.x target, add a disk to `config/filesystems.php` and list it in `backup.destination.disks`.
5. Publish the plugin config, and move your `sanitize` block into `config/craft/backup.php`.
6. Replace the `craft backup/run` cron job with Laravel's scheduler, and set the queue's `retry_after`. For both, see [Installation](#installation).
7. Replace your event listeners with Spatie's. For details, see [Events](#events).
8. If the site has a separate viewer package for Spatie's backups, remove it. Such a package usually registers a second listener for Spatie's events and a `/backups` route, which conflict with the plugin.

The 2.x archives stay where they are. Spatie only lists, cleans, and checks backups in the `<backup.name>` folder of each disk, so it ignores them. Delete them by hand when you no longer need them.

### What's gone

- The `local`, `sftp`, and `fs` target drivers, and the `targets` config. Use Laravel disks.
- The `.tar.gz` format and the `.tar.gz.enc` encryption. Archives are zip files, encrypted with `backup.password`.
- The signed JSON webhook and its `X-Craft-Backup-Signature` header. Spatie's webhook channel sends unsigned requests.
- The test notification links in the utility.
- Upload throttling.
- The refusal to back up to public buckets. Keep your disks private.
- Low disk space notifications.
- All 2.x events, including the cancellable `EVENT_BEFORE_RUN`.
- The 2.x console commands.

To open a 2.x `.tar.gz.enc` archive, use the standalone script. It needs only PHP. If you leave out the key, it reads `BACKUP_ENCRYPTION_KEY` from the environment:

```bash
php vendor/webhubworks/craft-backup/scripts/decrypt.php archive.tar.gz.enc archive.tar.gz "$KEY"
tar -xzf archive.tar.gz
```

### Commands map

| 2.x | 3.x |
|---|---|
| `craft backup/run` | `artisan backup:run` |
| `craft backup/run --only-to=<target>` | `artisan backup:run --only-to-disk=<disk>` |
| `craft backup/list` | `artisan backup:list` |
| `craft backup/clean` | `artisan backup:clean` |
| `craft backup/monitor` | `artisan backup:monitor` |
| `craft backup/sanitize` | `artisan craft:backup:sanitize` |
| `craft backup/publish-config` | `artisan vendor:publish --provider="Spatie\Backup\BackupServiceProvider"` |
| `craft backup/decrypt` | `scripts/decrypt.php` |

### Config map

In this table, keys without a file name are in Spatie's `config/backup.php`. The 2.x `BACKUP_*` environment variables are no longer read, except `BACKUP_ARCHIVE_PASSWORD`. Read the others with `env()` in Spatie's config or in `config/filesystems.php`.

| 2.x key | 3.x |
|---|---|
| `name` | `backup.name`. Spatie's default is `APP_NAME`. |
| `source.databases` | `backup.source.databases`, with Laravel connection names |
| `source.include` | `backup.source.files.include`, with absolute paths |
| `source.exclude` | `backup.source.files.exclude`, with absolute paths or glob patterns |
| `source.follow_symlinks` | `backup.source.files.follow_links` |
| `source.split_db_and_files` | Dropped |
| `compression.format` | Dropped. Archives are zip files. |
| `compression.level` | `backup.destination.compression_level` |
| `compression.password` | `backup.password`, read from `BACKUP_ARCHIVE_PASSWORD` |
| `encryption` | Dropped |
| `throttle` | Dropped |
| `targets` | `backup.destination.disks`, with disks from `config/filesystems.php` |
| `retention.keep_all_for_days` | `cleanup.default_strategy.keep_all_backups_for_days` |
| `retention.keep_daily_for_days` | `cleanup.default_strategy.keep_daily_backups_for_days` |
| `retention.keep_weekly_for_weeks` | `cleanup.default_strategy.keep_weekly_backups_for_weeks` |
| `retention.keep_monthly_for_months` | `cleanup.default_strategy.keep_monthly_backups_for_months` |
| `retention.keep_yearly_for_years` | `cleanup.default_strategy.keep_yearly_backups_for_years` |
| `retention.delete_oldest_backups_when_using_more_megabytes_than` | `cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than` |
| `logging.channel` | `log_channel` |
| `logging.level` | Dropped |
| `notifications.*.on_failure` | `notifications.notifications`, for `BackupHasFailedNotification`, `UnhealthyBackupWasFoundNotification`, and `CleanupHasFailedNotification` |
| `notifications.*.on_success` | `notifications.notifications`, for `BackupWasSuccessfulNotification` |
| `notifications.*.on_low_disk_space` | Dropped |
| `notifications.mail` | `notifications.mail.to`, one recipient list for all events |
| `notifications.slack` | `notifications.slack`, with the same `webhook_url`, `channel`, `username`, and `icon` keys |
| `notifications.discord` | `notifications.discord`, with the same `webhook_url`, `username`, and `avatar_url` keys |
| `notifications.webhook.url` | `notifications.webhook.url`, with Spatie's payload |
| `notifications.webhook.secret` | Dropped |
| `monitor_backups[].target` | `monitor_backups[].disks` |
| `monitor_backups[].youngest_backup_should_be_within_the_last` | `monitor_backups[].health_checks`, with `MaximumAgeInDays` in days |
| `monitor_backups[].youngest_backup_grace` | Dropped |
| `monitor_backups[].min_number_of_backups` | Dropped. To check it, write a custom Spatie health check. |
| `monitor_backups[].warn_when_disk_space_is_lower_than` | Dropped |
| `date_time_format` | Dropped |
| `download` | Dropped. Downloads in the utility stop at 500 MB. |
| `sanitize` | `sanitize` in `config/craft/backup.php` |
| `sanitize.targets` | Dropped. The copy goes to every backup disk. |

### Events

The plugin fires no events of its own. Listen to Spatie's events from `Spatie\Backup\Events` instead, for example in a service provider's `boot()` method:

| 2.x constant on `BackupRunner` | Spatie event |
|---|---|
| `EVENT_BEFORE_RUN` | None. See the following note. |
| `EVENT_BEFORE_DB_DUMP` | `DumpingDatabase`, with the `DbDumper`. It can't skip the dump. |
| `EVENT_ARCHIVE_CREATED` | `BackupZipWasCreated`, with `$pathToZip`. `BackupManifestWasCreated` fires before the zip is built. |
| `EVENT_AFTER_RUN` | `BackupWasSuccessful`, once for each disk, or `BackupHasFailed` |
| `EVENT_RUN_FAILED` | `BackupHasFailed` |
| `EVENT_AFTER_CLEANUP` | `CleanupWasSuccessful` |
| `EVENT_CLEANUP_FAILED` | `CleanupHasFailed` |
| `EVENT_LOW_DISK_SPACE` | None |
| `EVENT_REGISTER_TARGET_DRIVERS` | None. Add a Laravel filesystem driver with `Storage::extend()`. |

`backup:monitor` also fires `HealthyBackupWasFound` and `UnhealthyBackupWasFound` for each disk.

To skip backups outside production, which 2.x did with `EVENT_BEFORE_RUN`, set `schedule` to `false` and add `->environments('production')` to your own schedule.

Ping a heartbeat URL after every successful backup:

```php
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Spatie\Backup\Events\BackupWasSuccessful;

Event::listen(function (BackupWasSuccessful $event) {
    Http::get('https://heartbeat.example.com/ping');
});
```

## Development

The tests need MySQL or PostgreSQL and a database user that can create databases. They run `migrate:fresh`, so they use a database of their own, `craft_backup_tests`. The repository ships a ddev project that creates it. Without ddev, set the `DB_*` environment variables from `phpunit.xml` for your server. Before you tag a release, run all checks:

```bash
ddev start
ddev composer install
ddev composer check
```

`composer check` runs Pint, Larastan, and the Pest tests.

## Changelog

For the release history, see the [changelog](CHANGELOG.md).

## Security

For our security policy and how to report a vulnerability, see [SECURITY.md](SECURITY.md).

## Credits

- [Spatie](https://spatie.be/) for `laravel-backup`, which this plugin builds on
- [Marven Thieme](https://github.com/marventhieme)

## License

The MIT License (MIT). For details, see the [license file](LICENSE.md).
