<?php

declare(strict_types=1);

use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use CraftCms\Cms\Utility\UtilityTypes;
use Illuminate\Console\Scheduling\Schedule;
use webhubworks\backup\Plugin;

it('installs', function () {
    expect(app(Plugins::class)->getPlugin('backup'))->toBeInstanceOf(Plugin::class);
});

it('adds the Craft excludes to the file backup', function () {
    expect(config('backup.backup.source.files.exclude'))->toContain(
        public_path('vendor/craft'),
        public_path('cpresources'),
        storage_path('runtime'),
        storage_path('backups'),
        storage_path('logs'),
    );
});

it('excludes the temporary directory, sanitized copies, and database backups on local disks', function () {
    config([
        'backup.backup.name' => 'site',
        'backup.backup.temporary_directory' => null,
        'backup.backup.destination.disks' => ['local-backups', 'cloud-backups'],
        'filesystems.disks.local-backups' => ['driver' => 'local', 'root' => '/srv/backups/'],
        'filesystems.disks.cloud-backups' => ['driver' => 's3', 'root' => '/cloud'],
    ]);
    app(Plugins::class)->getPlugin('backup')->register();

    expect(config('backup.backup.source.files.exclude'))
        ->toContain(storage_path('app/backup-temp'), '/srv/backups/site-sanitized', '/srv/backups/site-db')
        ->not->toContain('/cloud/site-sanitized')
        ->not->toContain('/cloud/site-db');
});

it('schedules clean, run, and monitor', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('backup:clean')
        ->expectsOutputToContain('backup:run')
        ->expectsOutputToContain('backup:monitor')
        ->assertSuccessful();
});

it('schedules nothing when the schedule setting is off', function () {
    config(['craft.backup.schedule' => false]);
    app()->forgetInstance(Schedule::class);

    $this->artisan('schedule:list')
        ->doesntExpectOutputToContain('backup:')
        ->assertSuccessful();
});

it('registers the permissions', function () {
    $group = app(UserPermissions::class)->getAllPermissions()->firstWhere('handle', 'plugin:backup');

    expect($group?->keys)->toBe(['backup:download', 'backup:run', 'backup:sanitize']);
});

it('replaces Craft’s database backup utility', function () {
    expect(app(UtilityTypes::class)->types())->not->toContain(DbBackup::class);
});
