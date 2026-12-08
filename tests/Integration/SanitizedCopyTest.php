<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\jobs\SanitizedCopyJob;
use webhubworks\backup\services\sanitize\CraftBackups;
use webhubworks\backup\services\sanitize\SanitizedCopy;
use webhubworks\backup\services\sanitize\SanitizeStatus;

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

    // keep_users is off, so the install's admin is rewritten too. pg_dump's plain format loads rows with COPY.
    expect($sql)->toContain(DB::connection()->isPgsql() ? 'COPY public.users ' : 'INSERT INTO `users`')->not->toContain('support@craftcms.com');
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

it('keeps the shell command, and the password in it, out of a failed dump’s message', function () {
    Cms::config()->backups->command = 'echo boom >&2; exit 3 # {database} {password}';
    $file = sys_get_temp_dir().'/craft-backup-failing-dump.sql';

    try {
        (new CraftBackups)->dumpSource($file, []);
        $this->fail('The dump should have failed.');
    } catch (BackupFailedException $e) {
        expect($e->getMessage())->toBe('Dumping the site database failed with exit code 3: boom')
            ->and($e->getPrevious())->toBeNull();
    } finally {
        @unlink($file);
    }
});

it('frees the lock of a dead job, but not of a run still going', function (Throwable $e, bool $freed) {
    Cache::lock(SanitizedCopy::LOCK, 60)->get();

    (new SanitizedCopyJob)->failed($e);

    $probe = Cache::lock(SanitizedCopy::LOCK, 1);
    expect($probe->get())->toBe($freed);
    $probe->release();
})->with([
    'an exception, after run() released its own lock' => [new RuntimeException('dump failed'), false],
    'a timeout' => [new TimeoutExceededException('timed out'), true],
    'a retry while the first run works' => [new MaxAttemptsExceededException('attempted too many times'), false],
]);

it('lets a queued or running status expire, but keeps a finished one', function () {
    SanitizeStatus::running();
    $this->travel(3701)->seconds();
    expect(SanitizeStatus::get())->toBeNull();

    SanitizeStatus::failed('boom');
    $this->travel(30)->days();
    expect(SanitizeStatus::get())->toMatchArray(['state' => 'failed', 'message' => 'boom']);
});
