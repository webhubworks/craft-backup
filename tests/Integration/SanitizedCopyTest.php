<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\services\sanitize\CraftBackups;
use webhubworks\backup\services\sanitize\SanitizedCopy;

beforeEach(function () {
    Storage::fake('backups');
    config([
        'backup.backup.name' => 'craft-backup-tests',
        'backup.backup.destination.disks' => ['backups'],
    ]);
});

/**
 * @return list<string> Scratch databases next to the test database.
 */
function scratchDatabases(): array
{
    $db = DB::connection();
    $names = $db->getDriverName() === 'pgsql'
        ? array_column($db->select('SELECT datname AS name FROM pg_database'), 'name')
        : array_map(fn (object $row) => array_values((array) $row)[0], $db->select('SHOW DATABASES'));

    return array_values(array_filter($names, fn (string $name) => str_starts_with($name, CraftBackups::scratchName($db->getDatabaseName(), ''))));
}

it('writes a sanitized zip, keeps only the newest, and drops the scratch database', function () {
    withoutTestTransaction();
    config(['craft.backup.sanitize' => ['keep_users' => null]]);
    $disk = Storage::disk('backups');
    $disk->put('craft-backup-tests-sanitized/2020-01-01-00-00-00.zip', 'older copy');

    $this->artisan('craft:backup:sanitize')->assertExitCode(0);

    $files = $disk->files('craft-backup-tests-sanitized');
    expect($files)->toHaveCount(1)
        ->and($files[0])->not->toBe('craft-backup-tests-sanitized/2020-01-01-00-00-00.zip')
        ->and(scratchDatabases())->toBe([]);

    $zip = new ZipArchive;
    $zip->open($disk->path($files[0]));
    $sql = $zip->getFromName('db-sanitized.sql');
    $zip->close();

    // keep_users is off, so the install's admin is rewritten too.
    expect($sql)->toContain('INSERT INTO `users`')->not->toContain('support@craftcms.com');
});

it('fails when a disk didn’t receive the copy, but keeps it on the others', function () {
    withoutTestTransaction();
    config(['backup.backup.destination.disks' => ['backups', 'missing']]);

    $this->artisan('craft:backup:sanitize')->assertExitCode(1);

    expect(Storage::disk('backups')->files('craft-backup-tests-sanitized'))->toHaveCount(1)
        ->and(scratchDatabases())->toBe([]);
});

it('refuses to run while another run holds the lock', function () {
    Cache::lock(SanitizedCopy::LOCK, 60)->get();

    expect(fn () => app(SanitizedCopy::class)->run())->toThrow(BackupFailedException::class, 'Another sanitized copy');
    $this->artisan('craft:backup:sanitize')->assertExitCode(1);
});

it('fails without a backup disk', function () {
    config(['backup.backup.destination.disks' => []]);

    $this->artisan('craft:backup:sanitize')
        ->expectsOutputToContain('No disk is configured')
        ->assertExitCode(1);
});
