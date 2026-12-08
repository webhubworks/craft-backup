<?php

declare(strict_types=1);

namespace webhubworks\backup\jobs;

use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\Plugin;

/**
 * Runs `backup:run` from the queue, so events and notifications match the scheduled run.
 */
class RunBackupJob extends Job
{
    // Backups of large sites outlast Craft's 5-minute default.
    // shortcut: the queue connection's retry_after (Craft's floor is 360s) must exceed this, or a long backup is reserved again and fails; documented in the README, revisit if Craft lets a job raise it.
    public int $timeout = 3600;

    // spatie retries on its own (`backup.backup.tries`); a queue retry would start a second full backup.
    public int $tries = 1;

    public const QUEUED = 'backup.run-queued';

    public function handle(): void
    {
        try {
            // backup:run catches its own exceptions and fires BackupHasFailed, so only the exit code tells us it failed.
            if (Artisan::call('backup:run') !== 0) {
                throw new BackupFailedException(trim(Artisan::output()));
            }
        } finally {
            Cache::forget(self::QUEUED);
        }
    }

    protected function defaultDescription(): string
    {
        return I18N::prep('Running backup', [], Plugin::HANDLE);
    }
}
