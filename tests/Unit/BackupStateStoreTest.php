<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use webhubworks\backup\services\BackupStateStore;

beforeEach(function () {
    Storage::fake('test-local');
    config([
        'backup.backup.destination.disks' => ['test-local'],
        'backup.backup.name' => 'fixture-app',
    ]);
});

it('returns an empty shape when the state file is missing', function () {
    expect((new BackupStateStore)->read())->toBe([
        'lastRun' => null,
        'lastSuccessfulRun' => null,
        'lastMonitor' => null,
    ]);
});

it('writes the state file next to the backups on the first disk', function () {
    (new BackupStateStore)->recordBackupSuccess('test-local', 'fixture-app', 1_700_000_000);

    expect(Storage::disk('test-local')->allFiles())->toBe(['fixture-app/'.BackupStateStore::FILENAME]);
});

it('records a successful run as lastRun and lastSuccessfulRun', function () {
    $store = new BackupStateStore;
    $store->recordBackupSuccess('test-local', 'fixture-app', 1_700_000_000);

    $state = $store->read();

    expect($state['lastRun'])->toBe([
        'at' => 1_700_000_000,
        'status' => 'ok',
        'diskName' => 'test-local',
        'backupName' => 'fixture-app',
        'errors' => [],
    ])->and($state['lastSuccessfulRun'])->toBe([
        'at' => 1_700_000_000,
        'diskName' => 'test-local',
        'backupName' => 'fixture-app',
    ]);
});

it('records a failed run without touching lastSuccessfulRun', function () {
    $store = new BackupStateStore;
    $store->recordBackupSuccess('test-local', 'fixture-app', 1_700_000_000);
    $store->recordBackupFailure('test-local', 'fixture-app', 'disk full', 1_700_000_500);

    $state = $store->read();

    expect($state['lastRun']['status'])->toBe('failed')
        ->and($state['lastRun']['errors'])->toBe(['disk full'])
        ->and($state['lastSuccessfulRun']['at'])->toBe(1_700_000_000);
});

it('replaces monitor results per disk and backup name', function () {
    $store = new BackupStateStore;
    $result = ['isHealthy' => true, 'amountOfBackups' => 5, 'newestBackupAt' => 1_700_000_000, 'usedStorageBytes' => 1234, 'failures' => []];
    $store->recordMonitorResult('test-local', 'fixture-app', $result, 1_700_000_100);
    $store->recordMonitorResult('test-local', 'fixture-app', [
        ...$result,
        'isHealthy' => false,
        'failures' => [['check' => 'Is Reachable', 'message' => 'nope']],
    ], 1_700_000_200);

    $monitor = $store->read()['lastMonitor'];

    expect($monitor['at'])->toBe(1_700_000_200)
        ->and($monitor['destinations'])->toHaveCount(1)
        ->and($monitor['destinations']['test-local|fixture-app'])->toMatchArray([
            'isHealthy' => false,
            'amountOfBackups' => 5,
            'failures' => [['check' => 'Is Reachable', 'message' => 'nope']],
            'checkedAt' => 1_700_000_200,
        ]);
});

it('returns the empty shape for a corrupt state file', function () {
    Storage::disk('test-local')->put('fixture-app/'.BackupStateStore::FILENAME, '{not valid json');

    expect((new BackupStateStore)->read()['lastRun'])->toBeNull();
});

it('keeps the state on the first backup disk when that disk is remote', function () {
    Storage::fake('test-remote');
    config(['backup.backup.destination.disks' => ['test-remote', 'test-local']]);

    (new BackupStateStore)->recordBackupSuccess('test-remote', 'fixture-app', 1_700_000_000);

    expect(Storage::disk('test-remote')->allFiles())->toBe(['fixture-app/'.BackupStateStore::FILENAME])
        ->and(Storage::disk('test-local')->allFiles())->toBe([])
        ->and((new BackupStateStore)->read()['lastSuccessfulRun']['at'])->toBe(1_700_000_000);
});
