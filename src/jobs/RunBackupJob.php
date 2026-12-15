<?php

declare(strict_types=1);

namespace webhubworks\backup\jobs;

use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\Plugin;
use webhubworks\backup\services\DatabaseBackup;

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

    // How the last database backup ended, for the utility: ['at' => Unix time, 'ok' => bool].
    public const LAST_DB_RUN = 'backup.last-db-run';

    // Also the scheduled backup:run's mutex name: spatie empties one temp directory at the start of every run, so two runs at once break each other.
    public const LOCK = 'backup.run';

    public function __construct(private readonly bool $onlyDb = false)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        // The job can't outlive its timeout, and a killed worker never reaches finally, so neither should the lock.
        $lock = Cache::lock(self::LOCK, $this->timeout);

        try {
            if (! $lock->get()) {
                throw new BackupFailedException('A backup is already running.');
            }

            if ($this->onlyDb) {
                app(DatabaseBackup::class)->run();
                Cache::put(self::LAST_DB_RUN, ['at' => time(), 'ok' => true]);

                return;
            }

            // backup:run catches its own exceptions and fires BackupHasFailed, so only the exit code tells us it failed.
            if (Artisan::call('backup:run') !== 0) {
                throw new BackupFailedException(trim(Artisan::output()));
            }
        } finally {
            // Only frees the lock if this job got it.
            $lock->release();
            Cache::forget(self::QUEUED);
        }
    }

    // Laravel calls this for exceptions and timeouts alike. A failed full backup is recorded from spatie's events instead.
    public function failed(?Throwable $e): void
    {
        if ($this->onlyDb) {
            Cache::put(self::LAST_DB_RUN, ['at' => time(), 'ok' => false]);
        }
    }

    protected function defaultDescription(): string
    {
        return $this->onlyDb
            ? I18N::prep('Backing up database', [], Plugin::HANDLE)
            : I18N::prep('Running backup', [], Plugin::HANDLE);
    }
}
