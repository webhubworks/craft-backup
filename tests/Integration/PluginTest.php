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
        base_path('public/vendor/craft'),
        base_path('public/cpresources'),
        base_path('storage/runtime'),
        base_path('storage/backups'),
        base_path('storage/logs'),
    );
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
