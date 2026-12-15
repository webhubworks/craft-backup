<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupServiceProvider;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\jobs\RunBackupJob;
use webhubworks\backup\services\BackupCollector;
use webhubworks\backup\services\BackupStateStore;
use webhubworks\backup\services\DatabaseBackup;

beforeEach(function () {
    // mysqldump locks the tables, so it would wait for the test's open transaction forever.
    withoutTestTransaction();
    // Craft's test case skips package discovery, so spatie's config and commands are missing without this.
    config(['backup' => require dirname((string) (new ReflectionClass(BackupServiceProvider::class))->getFileName(), 2).'/config/backup.php']);
    app()->register(BackupServiceProvider::class);
    Notification::fake();
    Storage::fake('backups');
    config([
        'backup.backup.name' => 'site',
        'backup.backup.destination.disks' => ['backups'],
        'backup.backup.source.databases' => [config('database.default')],
    ]);
});

it('writes only the database to its own folder and keeps the newest three', function () {
    $disk = Storage::disk('backups');
    $disk->put('site/2026-01-01-01-30-00.zip', 'full');
    foreach ([1, 2, 3] as $day) {
        $disk->put("site-db/2026-01-0$day-12-00-00.zip", 'old');
        touch($disk->path("site-db/2026-01-0$day-12-00-00.zip"), strtotime("2026-01-0$day 12:00"));
    }

    (new DatabaseBackup)->run();

    $files = $disk->files('site-db');
    expect($files)->toHaveCount(3)
        ->not->toContain('site-db/2026-01-01-12-00-00.zip')
        ->and($disk->files('site'))->toBe(['site/2026-01-01-01-30-00.zip']);

    $zip = new ZipArchive;
    $zip->open($disk->path(end($files)));
    expect($zip->numFiles)->toBe(1)
        ->and($zip->getNameIndex(0))->toStartWith('db-dumps/');
});

it('lists full, database, and sanitized backups together, newest first', function () {
    $disk = Storage::disk('backups');
    foreach (['site-db/2.zip' => 200, 'site/1.zip' => 100, 'site-sanitized/4.zip' => 400, 'site/3.zip' => 300] as $file => $modified) {
        $disk->put($file, 'zip');
        touch($disk->path($file), $modified);
    }

    expect(array_column((new BackupCollector)->collect()['backups']['backups'], 'kind', 'name'))
        ->toBe(['4.zip' => 'sanitized', '3.zip' => null, '2.zip' => 'db', '1.zip' => null]);
});

it('leaves the last run alone and sends nothing, but doesn’t silence later full backups', function () {
    (new DatabaseBackup)->run();

    expect((new BackupStateStore)->read()['lastRun'])->toBeNull();
    Notification::assertNothingSent();

    event(new BackupWasSuccessful('backups', 'site'));

    expect((new BackupStateStore)->read()['lastRun']['status'])->toBe('ok');
    Notification::assertSentTimes(BackupWasSuccessfulNotification::class, 1);
});

it('fails without touching the last run when the dump fails', function () {
    config(['backup.backup.source.databases' => ['missing-connection']]);

    expect(fn () => (new DatabaseBackup)->run())->toThrow(BackupFailedException::class)
        ->and((new BackupStateStore)->read()['lastRun'])->toBeNull();
    Notification::assertNothingSent();
});

it('fails when a disk is missing the backup although spatie continues on failure', function () {
    config([
        'backup.backup.destination.disks' => ['backups', 'broken'],
        'backup.backup.destination.continue_on_failure' => true,
        'filesystems.disks.broken' => ['driver' => 'missing-driver'],
    ]);

    expect(fn () => (new DatabaseBackup)->run())->toThrow(BackupFailedException::class, 'broken: ')
        ->and(Storage::disk('backups')->files('site-db'))->toHaveCount(1);
});

it('still prunes the disks that got the backup when another disk fails the run', function () {
    config([
        'backup.backup.destination.disks' => ['backups', 'broken'],
        'filesystems.disks.broken' => ['driver' => 'missing-driver'],
    ]);
    $disk = Storage::disk('backups');
    foreach ([1, 2, 3] as $day) {
        $disk->put("site-db/$day.zip", 'old');
        touch($disk->path("site-db/$day.zip"), $day);
    }

    expect(fn () => (new DatabaseBackup)->run())->toThrow(BackupFailedException::class, 'Could not connect to disk broken')
        ->and($disk->files('site-db'))->toHaveCount(3)->not->toContain('site-db/1.zip');
});

it('tells the utility how the queued run ended', function () {
    (new RunBackupJob(onlyDb: true))->handle();
    expect(Cache::get(RunBackupJob::LAST_DB_RUN)['ok'])->toBeTrue();

    (new RunBackupJob(onlyDb: true))->failed(new Exception('killed'));
    expect(Cache::get(RunBackupJob::LAST_DB_RUN)['ok'])->toBeFalse();

    Cache::forget(RunBackupJob::LAST_DB_RUN);
    (new RunBackupJob)->failed(new Exception('killed'));
    expect(Cache::has(RunBackupJob::LAST_DB_RUN))->toBeFalse();
});
