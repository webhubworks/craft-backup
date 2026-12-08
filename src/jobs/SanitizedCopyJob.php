<?php

declare(strict_types=1);

namespace webhubworks\backup\jobs;

use CraftCms\Cms\Queue\Job;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\services\sanitize\SanitizedCopy;
use webhubworks\backup\services\sanitize\SanitizeStatus;

use function CraftCms\Cms\t;

/**
 * Builds a sanitized copy from the Backups utility. Runs in the queue
 * because a dump, restore, and rewrite take longer than a web request should.
 */
class SanitizedCopyJob extends Job
{
    // A dump, restore, and rewrite of a large database outlasts Craft's default of five minutes.
    public int $timeout = 3600;

    // A second attempt would only repeat the same failure on the same database.
    public int $tries = 1;

    public function handle(SanitizedCopy $copy): void
    {
        SanitizeStatus::running();

        $result = $copy->run(fn (int $percent) => $this->setProgress($percent));

        if ($result->errors !== []) {
            throw new BackupFailedException('The sanitized copy reached only some disks. '.implode('; ', $result->errors));
        }

        SanitizeStatus::finished($result);
    }

    // Laravel calls this for exceptions and timeouts alike, so the utility never waits on a dead run.
    public function failed(?Throwable $e): void
    {
        // Any other failure already left run()'s finally, which released the lock.
        if ($e instanceof TimeoutExceededException) {
            // The worker kills this run before its finally runs; the next run cleans up its leftovers.
            Cache::lock(SanitizedCopy::LOCK)->forceRelease();
        } elseif ($e instanceof MaxAttemptsExceededException) {
            // A worker that picks the job up again after retry_after fails it while the first run still holds the lock.
            $probe = Cache::lock(SanitizedCopy::LOCK, 1);
            if (! $probe->get()) {
                return;
            }
            $probe->release();
        }

        SanitizeStatus::failed($e?->getMessage() ?? 'The job failed.');
    }

    protected function defaultDescription(): string
    {
        return t('Creating sanitized copy', category: 'backup');
    }
}
