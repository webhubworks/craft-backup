<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\HealthyBackupWasFound;
use Spatie\Backup\Events\UnhealthyBackupWasFound;
use webhubworks\backup\services\BackupStateStore;

beforeEach(function () {
    Storage::fake('test-local');
    config([
        'backup.backup.destination.disks' => ['test-local'],
        'backup.backup.name' => 'fixture-app',
    ]);
});

it('records a successful backup', function () {
    event(new BackupWasSuccessful('test-local', 'fixture-app'));

    expect((new BackupStateStore)->read()['lastRun'])->toMatchArray([
        'status' => 'ok',
        'diskName' => 'test-local',
        'backupName' => 'fixture-app',
    ]);
});

it('records a failed backup, with or without a destination', function (?string $disk) {
    event(new BackupHasFailed(new Exception('disk full'), $disk, $disk ? 'fixture-app' : null));

    expect((new BackupStateStore)->read()['lastRun'])->toMatchArray([
        'status' => 'failed',
        'diskName' => $disk,
        'errors' => ['disk full'],
    ]);
})->with(['with destination' => 'test-local', 'without destination' => null]);

it('records a healthy monitor result with the destination stats', function () {
    Storage::disk('test-local')->put('fixture-app/2026-01-01-01-30-00.zip', 'zip');

    event(new HealthyBackupWasFound('test-local', 'fixture-app'));

    expect((new BackupStateStore)->read()['lastMonitor']['destinations']['test-local|fixture-app'])->toMatchArray([
        'isHealthy' => true,
        'failures' => [],
        'amountOfBackups' => 1,
        'usedStorageBytes' => 3,
    ]);
});

it('records an unhealthy monitor result with the failing checks', function () {
    event(new UnhealthyBackupWasFound('test-local', 'fixture-app', collect([
        ['check' => 'Maximum age', 'message' => 'backup is too old'],
    ])));

    expect((new BackupStateStore)->read()['lastMonitor']['destinations']['test-local|fixture-app'])->toMatchArray([
        'isHealthy' => false,
        'failures' => [['check' => 'Maximum age', 'message' => 'backup is too old']],
    ]);
});
