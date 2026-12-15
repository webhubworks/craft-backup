# Backup

> [!NOTE]
> This README covers version 2, for Craft CMS 4 and 5. For Craft CMS 6, use version 3 and follow the [README for version 3](https://github.com/webhubworks/craft-backup/tree/3.x#readme).

**Database and file backups for Craft CMS, modeled on `spatie/laravel-backup`.** A nightly cron job dumps the database, archives your files, encrypts the archive, and ships it to your own server over SFTP, to Amazon S3, Google Cloud Storage, or Azure Blob Storage. A retention policy prunes old archives, and you get a message when a backup fails or goes stale.

If you've used `laravel-backup` on a Laravel project, you already know the commands and the config shape. The plugin is free.

## Features

- **Database and files** in one archive, or in two separate ones.
- **Off-site targets:** a local folder, SFTP with host key pinning, and any Craft filesystem, such as Amazon S3, Google Cloud Storage, or Azure Blob Storage.
- **Encryption:** a password-protected AES-256 zip, or an authenticated `tar.gz` envelope with a dependency-free decrypt script for disaster recovery.
- **GFS retention** keeps every recent backup and thins out older ones to daily, weekly, monthly, and yearly archives.
- **Notifications** by mail, Slack, Discord, or a signed JSON webhook.
- **Health checks** with `backup/monitor`, for cron, uptime monitors, and Oh Dear.
- **Backups utility** in the control panel: backup health, the archives on each target with downloads, and test links for each notification channel.
- **Sanitized copies:** a database dump with personal data replaced by fake values, for developers and staging.
- **Events** to skip runs, react to results, and add target drivers of your own.

## Compared to spatie/laravel-backup

The plugin mirrors the commands and the config shape of [spatie/laravel-backup](https://github.com/spatie/laravel-backup), so Laravel developers land on familiar ground.

| Feature | `webhubworks/craft-backup` | `spatie/laravel-backup` |
|---|---|---|
| Database and file backups | Yes | Yes |
| Targets | Local folder, SFTP, and any Craft filesystem, such as Amazon S3, Google Cloud Storage, and Azure Blob Storage | Any Laravel filesystem disk |
| Encryption | AES-256 zip password, or an authenticated `tar.gz` envelope | AES-256 zip password |
| GFS retention | Yes | Yes |
| Health checks | `backup/monitor`, plus an Oh Dear check | `backup:monitor` |
| Notifications | Mail, Slack, Discord, and a signed JSON webhook | Mail, Slack, Discord, and any Laravel notification channel |
| Events | Yes | Yes |
| Control panel | Backups utility | Command line only |
| Sanitized database copies | Yes | No |

| `webhubworks/craft-backup` | `spatie/laravel-backup` |
|---|---|
| `craft backup/run` | `artisan backup:run` |
| `craft backup/run --only-db` | `artisan backup:run --only-db` |
| `craft backup/run --only-files` | `artisan backup:run --only-files` |
| `craft backup/run --only-to=offsite` | `artisan backup:run --only-to-disk=s3` |
| `craft backup/list` | `artisan backup:list` |
| `craft backup/clean` | `artisan backup:clean` |
| `craft backup/monitor` | `artisan backup:monitor` |
| `config/backup.php` | `config/backup.php` |

## Requirements

- Craft CMS 4.4 or later, including Craft 5
- PHP 8.1 or later
- A database that Craft supports, with its dump tool on the `PATH`. The plugin dumps through `Craft::$app->db->backup()`.

| Engine | Versions | Dump tool |
|---|---|---|
| MySQL | 5.7.8 or later, 8.0.5 or later | `mysqldump` |
| MariaDB | 10.4.6 or later | `mysqldump` |
| PostgreSQL | 13 or later | `pg_dump` |

Encryption, SFTP, and archives use only PHP extensions that Craft itself requires.

## Installation

1. Install the plugin:

    ```bash
    composer require webhubworks/craft-backup
    php craft plugin/install backup
    ```

2. Copy the default config into `config/backup.php`:

    ```bash
    php craft backup/publish-config
    ```

3. Add a [target](#targets), and test the setup with a database-only run:

    ```bash
    php craft backup/run --only-db
    ```

4. [Schedule](#schedule) `backup/run` from cron.

`config/backup.php` is multi-environment aware, with `'*'`, `'dev'`, and `'production'` keys like `general.php`. Encryption is off by default. To turn it on, see [Archive format and encryption](#archive-format-and-encryption).

## Targets

Each entry under `targets` maps a name of your choice to a driver config. A run uploads to every target, and retention prunes each target on its own. To restrict `backup/run` or `backup/clean` to one target, pass `--only-to=<name>`.

| Driver | Writes to | Required keys | Optional keys |
|---|---|---|---|
| `local` | A folder on the same server | `root`, a path or `@alias` | None |
| `sftp` | A remote server over SSH | `host`, `username`, and either `password` or `private_key` | `port` (22), `passphrase`, `root` (`/backups`), `timeout` (30), `host_fingerprint` |
| `fs` | A Craft filesystem, such as Amazon S3, Google Cloud Storage, or Azure Blob Storage | `handle` | None |

The bundled config has a `local` target that writes into `@storage/backups`. Set a target to `null` to remove it, including the bundled one: `'local' => null`.

### SFTP

```php
'targets' => [
    'offsite' => [
        'driver' => 'sftp',
        'host' => App::env('BACKUP_SFTP_HOST'),
        'username' => App::env('BACKUP_SFTP_USERNAME'),
        'private_key' => App::env('BACKUP_SFTP_PRIVATE_KEY'),
        'root' => App::env('BACKUP_SFTP_ROOT') ?: '/backups',
        'host_fingerprint' => App::env('BACKUP_SFTP_HOST_FINGERPRINT'),
    ],
],
```

Set `host_fingerprint` so the plugin only sends backups to your server. Without it, any server that answers on the configured host receives the backup, and every run logs a warning. To get the fingerprint, run this on a machine that you trust:

```bash
ssh-keyscan -t ed25519 backup.example.com | ssh-keygen -lf - -E sha256
```

Copy the `SHA256:...` part of the output into `host_fingerprint`. When the server's host key doesn't match, the upload fails and the run reports the target as failed.

### Amazon S3, Google Cloud Storage, and Azure Blob Storage

The `fs` driver writes into any Craft filesystem, so the bucket, the credentials, and the subfolder stay in Craft's filesystem settings. Set up the filesystem first:

1. Install Craft's plugin for your provider:

    | Provider | Plugin |
    |---|---|
    | Amazon S3 | `composer require craftcms/aws-s3` and `php craft plugin/install aws-s3` |
    | Google Cloud Storage | `composer require craftcms/google-cloud` and `php craft plugin/install google-cloud` |
    | Azure Blob Storage | `composer require craftcms/azure-blob` and `php craft plugin/install azure-blob` |

2. Create a private bucket or container at your provider:

    - **Amazon S3:** turn on **Block all public access**.
    - **Google Cloud Storage:** turn on **Enforce public access prevention**.
    - **Azure Blob Storage:** set the container's public access level to **Private**.

3. In **Settings** > **Filesystems**, add a filesystem for that bucket, for example with the handle `backups`. Turn off **Files in this filesystem have public URLs**. On Amazon S3, also turn off **Make Uploads Public**. On Google Cloud Storage, set **Visibility** to **Private** or leave it automatic.

4. Add the target to `config/backup.php`:

    ```php
    'targets' => [
        'cloud' => [
            'driver' => 'fs',
            'handle' => 'backups',
        ],
    ],
    ```

The driver refuses a filesystem that has public URLs, uploads files as public, or is used by an asset volume, because each of these would let someone download your database. It can't see the bucket's or the container's own access settings, so keep them private. Archives go to the root of the filesystem, or to its subfolder if one is set.

The driver uploads by stream, so large archives don't load into memory. It can't tell how much space is left, so `warn_when_disk_space_is_lower_than` works only for `local` targets.

## Schedule

Run `backup/run` from your crontab. This example runs it every night at 3 AM:

```
0 3 * * * cd /path/to/site && php craft backup/run >> storage/logs/backup.log 2>&1
```

To pick another schedule, see [crontab.guru](https://crontab.guru/#0_3_*_*_*).

## Notifications

Each channel under `notifications` has the same three events: `on_failure`, `on_success`, and `on_low_disk_space`. Mail takes a list of recipients per event. The other channels take `true` or `false` per event and stay off until you set their URL.

| Channel | Turn on with | Format |
|---|---|---|
| `mail` | Recipient addresses per event | Plain-text email |
| `slack` | `BACKUP_SLACK_WEBHOOK_URL` | Message in a Slack channel |
| `discord` | `BACKUP_DISCORD_WEBHOOK_URL` | Embed with a colored sidebar: green for success, red for failure, amber for low disk space |
| `webhook` | `BACKUP_WEBHOOK_URL` | JSON document for your own tooling |

The **Notifications** card in the Backups utility lists every configured channel. For Slack, Discord, and the webhook, it has a **Send test notification** link.

### JSON webhook

The webhook POSTs a JSON document like this one:

```json
{
    "schema": 1,
    "event": "on_failure",
    "status": "failure",
    "site": "My Site",
    "timestamp": "2026-11-26T03:00:42+00:00",
    "run_id": "ead13fb4",
    "duration_seconds": 42.1,
    "archives": [{"name": "craft-backup-2026-11-26_03-00-00-ead13fb4.tar.gz.enc", "bytes": 1300000}],
    "targets": {
        "local": {"status": "ok", "error": null},
        "offsite": {"status": "failed", "error": "Connection refused"}
    },
    "low_disk_targets": {},
    "errors": ["target offsite: Connection refused"]
}
```

`status` is `success`, `failure`, `low_disk_space`, or `test`. Archive names never include server paths. `schema` changes only when a field changes meaning or goes away, so check it before you parse.

When you set `BACKUP_WEBHOOK_SECRET`, each request carries an `X-Craft-Backup-Signature` header: `sha256=` followed by the hex HMAC-SHA256 of the raw request body, keyed with the secret. Verify it before you trust the body:

```php
$expected = 'sha256=' . hash_hmac('sha256', file_get_contents('php://input'), $secret);
$valid = hash_equals($expected, $_SERVER['HTTP_X_CRAFT_BACKUP_SIGNATURE'] ?? '');
```

## Monitoring

A backup that silently stops running is worse than none, because you count on it. `backup/monitor` checks the rules under `monitor_backups` in `config/backup.php`, prints a JSON report, and exits with a non-zero code on failure, so external health checks can call it.

Each rule checks one or more conditions on a named target:

```php
'monitor_backups' => [
    [
        'target' => 'local',
        'min_number_of_backups' => 1,
        'youngest_backup_should_be_within_the_last' => '6h', // s, m, h, or d
    ],
],
```

`target` is required and must match an entry under `targets`. Both conditions are optional; leave one out to skip it. To get each condition reported on its own, repeat the target in several rules.

On success, the report looks like this:

```json
{"status":"ok","checks":[{"target":"local","status":"ok"}]}
```

On failure:

```json
{"status":"failure","checks":[{"target":"local","status":"failure","reason":"Youngest backup on 'local' is 2.3d old; max allowed is 6h."}]}
```

### With Oh Dear

If you use [Oh Dear](https://ohdear.app/) for uptime monitoring, the [craft-ohdear](https://github.com/webhubworks/craft-ohdear) plugin has a `Check::backupHealth()` check that wraps `backup/monitor`. Oh Dear then alerts you by email, Slack, or its other channels as soon as a rule fails.

## Retention

The plugin prunes old archives with a GFS (grandfather, father, son) scheme from the days of tape backups: it keeps every recent backup, some daily and weekly ones, and a few monthly and yearly ones. The defaults keep the following:

| Setting | Default | Keeps |
|---|---|---|
| `keep_all_for_days` | 7 | Every backup of the last 7 days |
| `keep_daily_for_days` | 16 | Then the newest backup of each day for 16 more days |
| `keep_weekly_for_weeks` | 8 | Then one per week for 8 more weeks |
| `keep_monthly_for_months` | 4 | Then one per month for 4 more months |
| `keep_yearly_for_years` | 2 | Then one per year for 2 more years |

GFS has two practical benefits:

- **Storage stays bounded.** Nightly backups without pruning pile up a year of full-site archives. GFS caps that without manual cleanup.
- **The history matches how problems surface.** You usually need yesterday or last week. Sometimes a slow data corruption shows up after a month, and a legal or accounting question can reach back a year. GFS covers all three without keeping hundreds of archives.

To prune without backing up, run `php craft backup/clean`. Add `--dry-run` to see what it would delete.

## Archive format and encryption

Pick the archive format with `compression.format`:

| Format | File name | Encryption |
|---|---|---|
| `zip` (default) | `<name>-<timestamp>-<runid>.zip` | `compression.password`, AES-256 |
| `tar.gz` | `<name>-<timestamp>-<runid>.tar.gz[.enc]` | `encryption` block, AES-256-CBC with HMAC-SHA256 |

`zip` is the default because any archive tool opens it. `tar.gz` compresses better and pairs with an authenticated encryption envelope that detects tampering. Encryption is off by default, so a run writes a plain `.zip` until you set it up.

### Encrypt a zip with a password

Set a password in `.env`. The published `config/backup.php` reads it with `App::env()`:

```
BACKUP_ARCHIVE_PASSWORD=<a strong password>
```

To open the archive, use a tool that supports AES-256 zip encryption, such as 7-Zip: `7z x my-site-2026-04-24_03-00-00-abc123.zip`.

### Encrypt a tar.gz with a key

Use this mode for authenticated encryption, which fails on decrypt when an archive was tampered with or cut short. The archive ends in `.tar.gz.enc`, and tools like `openssl enc` or `gpg` can't open it. You decrypt it with the plugin's command or with the standalone script.

1. Generate a base64-encoded 32-byte key once, and store it where you won't lose it, such as a password manager or a team vault:

    ```bash
    php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
    ```

2. Turn on encryption in `.env`:

    ```
    BACKUP_ENCRYPTION_ENABLED=true
    BACKUP_ENCRYPTION_KEY=<the base64 key>
    ```

3. In `config/backup.php`, set `compression.format` to `tar.gz`.

Without the key, nobody can recover the archive, you included.

To decrypt on a machine with Craft, the plugin, and the key in `.env`:

```bash
php craft backup/decrypt my-site-2026-04-24_03-00-00-abc123.tar.gz.enc
tar -xzf my-site-2026-04-24_03-00-00-abc123.tar.gz
```

For disaster recovery on any machine with PHP, without Craft:

```bash
php vendor/webhubworks/craft-backup/scripts/decrypt.php archive.tar.gz.enc archive.tar.gz "$KEY"
```

`scripts/decrypt.php` has no dependencies. Copy it to the recovery machine together with the archive and the key.

### Restore the contents

Both formats extract to a `db-db.sql` at the root and a `files/` tree that mirrors your `source.include` paths, relative to `@root`. Import the SQL with your database's own tool, such as `mysql < db-db.sql` or `psql -f db-db.sql`, and copy the files back into place.

## Sanitized copy

A sanitized copy is a database dump with personal data replaced by fake values and secrets removed. Hand it to developers or load it into staging instead of a production dump. It isn't a backup: never restore production from it.

Create one with `php craft backup/sanitize`, or with the **Sanitized copy** button next to **Backup** in the Backups utility. The button queues a job, and the copy shows up under **Backups by target** with a **Sanitized** badge when the job finishes. Each target keeps only the newest sanitized copy. Retention and health checks ignore sanitized copies.

### How it works

1. The plugin dumps the site database.
2. It restores the dump into a scratch database on the same server, named `<db>_sanitize_<runId>`.
3. It rewrites the scratch database.
4. It dumps the scratch database and drops it, even when a step fails.
5. It packs the dump with the same format, password, and encryption as your backups and uploads it to the targets.

The plugin only reads the live database. The database user needs to create, fill, and drop the scratch database. A grant on the scratch databases' names is enough, so the live database's grants stay as they are. On MySQL and MariaDB:

```sql
GRANT ALL PRIVILEGES ON `<db>\_sanitize\_%`.* TO '<user>'@'<host>';
```

On PostgreSQL, the user needs `CREATEDB`: `ALTER ROLE <user> CREATEDB;`. On ddev, run the grant with:

```bash
ddev mysql -uroot -proot -e "GRANT ALL PRIVILEGES ON \`db\_sanitize\_%\`.* TO 'db'@'%';"
```

When it opens, the Backups utility checks the privileges by creating and dropping a database named `<db>_sanitize_probe`. Without the privileges, it disables the **Sanitized copy** button and shows the grant for your database and user. A passing check is cached for 24 hours. If the privileges are revoked in that time, the next run fails with an error and the button is disabled again. To check again right away, clear Craft's data caches:

```bash
php craft clear-caches/data
```

The collapsed **Sanitized copy** card in the Backups utility shows what a copy does with your config, and warns about rules that match nothing.

### What's sanitized without any config

- **Users:** email, username, first, last, and full name, the last login IP, and the password. Every sanitized user gets the password from `sanitize.password`, `password` by default, so you can log in as anyone on staging. Admins stay as they are; to change that, set `sanitize.keep_users`.
- **Addresses:** names, organization, tax ID, street lines, postal code, and coordinates.
- **Emptied tables:** the search index, sessions, the queue, tokens, two-factor authentication, SSO identities, and OAuth tokens. From Craft 5 on, also the Craft 4 `content` and `matrixcontent_*` tables, which the Craft 5 upgrade leaves behind with their old data.
- **GraphQL tokens:** replaced, except the public schema's token.

### Your own rules

A rule is a [Faker formatter](https://fakerphp.org/formatters/) name or a closure that returns the new value. Empty values are never passed to a rule.

```php
'sanitize' => [
    // Custom fields by handle, across all element types. Craft 5 and later.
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

A closure receives the Faker generator, the current value, and the row with the values earlier rules already produced. Field rules with a formatter name only touch text values; for fields that store arrays, such as Table or Link fields, use a closure. Rules for tables, columns, or fields that don't exist are skipped with a warning in the log.

On Craft 4, custom field values live in the `content` and `matrixcontent_*` tables, so `fields` has no effect there. Use `tables` rules for those columns instead.

### What it doesn't cover

- Free text, such as rich text bodies or entry titles, can still name people.
- Plugin settings in the `projectconfig` table can hold API keys in plain text.
- Plugin tables, such as Formie, Freeform, or Commerce data, need your own `empty_tables` or `tables` rules.

Check a copy before you share it outside your team.

## Events

The backup runner fires events at each step, so a module or plugin can react to a run, skip parts of it, or add its own target drivers. Register listeners on the class, for example in your module's `init()`. The built-in notifications use the same events.

| Constant on `BackupRunner` | Event class | Fires |
|---|---|---|
| `EVENT_BEFORE_RUN` | `RunEvent` | Before a run starts. Set `$event->isValid = false` to skip the run. |
| `EVENT_BEFORE_DB_DUMP` | `DbDumpEvent` | Before each database connection is dumped. Set `$event->isValid = false` to skip it. |
| `EVENT_ARCHIVE_CREATED` | `ArchiveEvent` | After each archive is built and encrypted. Split runs fire it twice. |
| `EVENT_AFTER_CLEANUP` | `CleanupEvent` | After retention ran on a target, in a run or in `backup/clean`. |
| `EVENT_CLEANUP_FAILED` | `CleanupEvent` | When retention failed on a target. `$event->exception` says why. |
| `EVENT_AFTER_RUN` | `RunResultEvent` | After every run, whether it succeeded or not. |
| `EVENT_RUN_FAILED` | `RunResultEvent` | After `EVENT_AFTER_RUN`, when the run failed or at least one target failed. |
| `EVENT_LOW_DISK_SPACE` | `RunResultEvent` | After `EVENT_AFTER_RUN`, when targets fell below their free-disk warning threshold. |
| `EVENT_REGISTER_TARGET_DRIVERS` | `RegisterTargetDriversEvent` | When target drivers are resolved, for runs, `backup/list`, and `backup/monitor`. |

The event classes live in `webhubworks\backup\events`. A dry run fires only `EVENT_BEFORE_RUN`, `EVENT_BEFORE_DB_DUMP`, and `EVENT_ARCHIVE_CREATED`, each with `$event->dryRun` set to `true`. `backup/clean --dry-run` fires no events.

Skip backups outside production:

```php
use craft\helpers\App;
use webhubworks\backup\events\RunEvent;
use webhubworks\backup\services\BackupRunner;
use yii\base\Event;

Event::on(BackupRunner::class, BackupRunner::EVENT_BEFORE_RUN, function(RunEvent $event) {
    if (App::env('CRAFT_ENVIRONMENT') !== 'production') {
        $event->isValid = false;
    }
});
```

Ping a heartbeat URL after every successful run:

```php
use webhubworks\backup\events\RunResultEvent;

Event::on(BackupRunner::class, BackupRunner::EVENT_AFTER_RUN, function(RunResultEvent $event) {
    if ($event->result->isSuccessful()) {
        Craft::createGuzzleClient()->get(App::env('BACKUP_HEARTBEAT_URL'));
    }
});
```

Add a target driver of your own. The class implements `webhubworks\backup\services\targets\TargetInterface`, and its constructor takes the target's config array and the backup `name`. Its `list()` takes a `$kind`, one of the `TargetInterface::KIND_*` constants, and returns only the files of that kind. Registering a built-in name such as `sftp` replaces that driver.

```php
use webhubworks\backup\events\RegisterTargetDriversEvent;

Event::on(BackupRunner::class, BackupRunner::EVENT_REGISTER_TARGET_DRIVERS, function(RegisterTargetDriversEvent $event) {
    $event->drivers['dropbox'] = DropboxTarget::class;
});
```

Then use it under `targets` in `config/backup.php`, for example `'dropbox' => ['driver' => 'dropbox', 'token' => App::env('DROPBOX_TOKEN')]`.

## Commands

```bash
php craft backup/run                     # Database and files, compress, encrypt, upload, prune
php craft backup/run --only-db           # Skip the files
php craft backup/run --only-files        # Skip the database dump
php craft backup/run --only-to=offsite   # Only the target named "offsite"
php craft backup/run --disable-cleanup   # Skip retention
php craft backup/run --dry-run           # Show the plan, change nothing
php craft backup/list                    # List the backups on each target
php craft backup/clean                   # Apply retention without backing up
php craft backup/clean --only-to=offsite # Apply retention on the target named "offsite"
php craft backup/clean --dry-run         # Show what retention would delete
php craft backup/monitor                 # Check the monitor_backups rules, print JSON, exit non-zero on failure
php craft backup/publish-config          # Copy the default config into config/backup.php
php craft backup/decrypt <in> [out]      # Decrypt a .tar.gz.enc archive to .tar.gz
php craft backup/sanitize                # Create a sanitized copy of the database
php craft backup/sanitize --to=local     # Send the sanitized copy only to the target named "local"
```

## Environment variables

The published `config/backup.php` reads these from `.env` with `App::env()`, so secrets stay out of version control. Set any of them, or none: unset values fall back to the defaults in the config file.

| Variable | Maps to | Purpose |
|---|---|---|
| `BACKUP_NAME` | `name` | Prefix for archive file names |
| `BACKUP_ARCHIVE_PASSWORD` | `compression.password` | AES-256 password when `compression.format` is `zip` |
| `BACKUP_ENCRYPTION_ENABLED` | `encryption.enabled` | `true`, `false`, `1`, or `0`. Turns on the `.tar.gz.enc` envelope. |
| `BACKUP_ENCRYPTION_KEY` | `encryption.key` | Base64-encoded 32 bytes, required when encryption is on |
| `BACKUP_SFTP_HOST` | `targets.<name>.host` | SFTP host name |
| `BACKUP_SFTP_PORT` | `targets.<name>.port` | SFTP port, `22` by default |
| `BACKUP_SFTP_USERNAME` | `targets.<name>.username` | SFTP user name |
| `BACKUP_SFTP_PASSWORD` | `targets.<name>.password` | SFTP password, instead of the private key |
| `BACKUP_SFTP_PRIVATE_KEY` | `targets.<name>.private_key` | Path to the SSH private key file |
| `BACKUP_SFTP_PASSPHRASE` | `targets.<name>.passphrase` | Passphrase for the private key |
| `BACKUP_SFTP_ROOT` | `targets.<name>.root` | Remote folder for the backups |
| `BACKUP_SFTP_HOST_FINGERPRINT` | `targets.<name>.host_fingerprint` | Host key fingerprint, for example `SHA256:...` |
| `BACKUP_SLACK_WEBHOOK_URL` | `notifications.slack.webhook_url` | Slack incoming webhook URL |
| `BACKUP_SLACK_CHANNEL` | `notifications.slack.channel` | Optional Slack channel override |
| `BACKUP_DISCORD_WEBHOOK_URL` | `notifications.discord.webhook_url` | Discord channel webhook URL |
| `BACKUP_WEBHOOK_URL` | `notifications.webhook.url` | URL that receives the JSON webhook |
| `BACKUP_WEBHOOK_SECRET` | `notifications.webhook.secret` | Optional key for the `X-Craft-Backup-Signature` header |

## Why another backup plugin

At webhub, we build on Craft CMS and Laravel, and we want backups to work the same way on every project, whatever it runs on. On Laravel projects, we use Spatie's `laravel-backup`, and we wanted the same reliable setup on Craft. With Craft 5 on Yii and Craft 6 on Laravel, Craft developers will maintain projects on both stacks, so a backup tool that behaves the same on all of them matters. This plugin follows our [Oh Dear](https://plugins.craftcms.com/ohdear) and [Flare](https://plugins.craftcms.com/craft-flare) plugins in closing that gap.

## Development

The repository ships a ddev project, because the test suite boots Craft. Before you commit to `main` or tag a release, run all checks:

```bash
ddev start
ddev composer install
ddev composer check
```

`composer check` runs the coding standard (ECS), static analysis (PHPStan), and the Pest tests. On the first run, the tests install Craft into the ddev database. The target contract tests run every driver against servers that ddev starts next to the database: an SFTP server, and emulators for Amazon S3, Google Cloud Storage, and Azure Blob Storage. Outside ddev, these tests are skipped.

Before a release, also start the **Checks** workflow by hand on GitHub, under **Actions**. It runs `composer check` on Craft 4 and 5, PHP 8.2 to 8.4, and MySQL and PostgreSQL. It has no push trigger.

## Changelog

For the release history, see the [changelog](CHANGELOG.md).

## Security

For our security policy and how to report a vulnerability, see [SECURITY.md](SECURITY.md).

## Credits

- [Spatie](https://spatie.be/) for the inspiration and the Laravel version of this plugin
- [Marven Thieme](https://github.com/marventhieme)

## License

The MIT License (MIT). For details, see the [license file](LICENSE.md).
