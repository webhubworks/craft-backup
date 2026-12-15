<?php

declare(strict_types=1);

namespace webhubworks\backup;

use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use CraftCms\Cms\Utility\UtilityTypes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use webhubworks\backup\console\SanitizeCommand;
use webhubworks\backup\jobs\RunBackupJob;
use webhubworks\backup\listeners\RecordBackupEvents;
use webhubworks\backup\utilities\BackupUtility;

use function CraftCms\Cms\t;

/**
 * Backups for Craft CMS 6, built on spatie/laravel-backup.
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'backup';

    protected array $commands = [
        SanitizeCommand::class,
    ];

    protected array $utilities = [
        BackupUtility::class,
    ];

    // Craft-generated files that don't belong in a file backup, relative to storage_path() and public_path().
    private const array STORAGE_EXCLUDES = ['runtime', 'backups', 'logs'];

    private const array PUBLIC_EXCLUDES = ['vendor/craft', 'cpresources'];

    // Craft passes config/craft/backup.php in as settings; the plugin reads it via config('craft.backup') and has no settings model, so skip the warning.
    public function setSettings(array $settings): void {}

    // Craft registers plugins in an app booted callback, so spatie has merged its config defaults by now and nothing has resolved its scoped Config yet.
    public function register(): void
    {
        // BackupUtility takes over the db-backup id, and Craft registers plugin utilities before boot() runs.
        app(UtilityTypes::class)->remove(DbBackup::class);

        // Sanitized copies and database backups on a local disk sit next to spatie's folder, which spatie excludes, but not in it.
        $ownFolders = [];
        foreach ((array) config('backup.backup.destination.disks', []) as $disk) {
            if (config("filesystems.disks.{$disk}.driver") === 'local') {
                $folder = rtrim((string) config("filesystems.disks.{$disk}.root"), '/').'/'.config('backup.backup.name');
                array_push($ownFolders, $folder.'-sanitized', $folder.'-db');
            }
        }

        config(['backup.backup.source.files.exclude' => array_values(array_unique([
            ...config('backup.backup.source.files.exclude', []),
            ...array_map(storage_path(...), self::STORAGE_EXCLUDES),
            ...array_map(public_path(...), self::PUBLIC_EXCLUDES),
            // spatie excludes only its own run's folder in here, not the sanitize-* folders that hold unsanitized dumps.
            rtrim((string) (config('backup.backup.temporary_directory') ?: storage_path('app/backup-temp')), '/'),
            ...$ownFolders,
        ]))]);
    }

    public function boot(): void
    {
        Event::subscribe(RecordBackupEvents::class);
    }

    protected function schedule(Schedule $schedule): void
    {
        if (! config('craft.backup.schedule', true)) {
            return;
        }

        $schedule->command('backup:clean')->dailyAt('01:00')->onOneServer();
        $schedule->command('backup:run')->dailyAt('01:30')->withoutOverlapping()->onOneServer()->createMutexNameUsing(RunBackupJob::LOCK);
        $schedule->command('backup:monitor')->dailyAt('03:00')->onOneServer();
    }

    protected function getPermissions(): array
    {
        return [
            new Permission('backup:download', t('Download backups from the Backups utility', category: self::HANDLE)),
            new Permission('backup:run', t('Run backups from the Backups utility', category: self::HANDLE)),
            new Permission('backup:sanitize', t('Create sanitized copies from the Backups utility', category: self::HANDLE)),
        ];
    }
}
