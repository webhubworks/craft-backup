<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\jobs\RunBackupJob;

it('refuses to run while another backup holds the lock, and leaves that lock alone', function () {
    Cache::lock(RunBackupJob::LOCK, 60)->get();
    Cache::put(RunBackupJob::QUEUED, true);

    expect(fn () => (new RunBackupJob)->handle())->toThrow(BackupFailedException::class, 'A backup is already running.')
        ->and(Cache::has(RunBackupJob::QUEUED))->toBeFalse()
        ->and(Cache::lock(RunBackupJob::LOCK, 1)->get())->toBeFalse();
});

it('shares the lock with the scheduled backup:run', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'backup:run'));

    expect($event?->mutexName())->toBe(RunBackupJob::LOCK);
});
