<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use Illuminate\Support\Facades\DB;
use webhubworks\backup\services\sanitize\CraftBackups;

it('reports a backup or restore command without the database token', function (string $property, string $setting) {
    Cms::config()->backups->{$property} = 'mysql db < {file}';

    expect((new CraftBackups)->scratchProblem())->toMatchArray(['fix' => null])
        ->and((new CraftBackups)->scratchProblem()['reason'])->toContain($setting);
})->with([['command', 'backupCommand'], ['restoreCommand', 'restoreCommand']]);

it('reports a disabled backup or restore command', function (string $property, string $setting) {
    Cms::config()->backups->{$property} = false;

    expect((new CraftBackups)->scratchProblem())->toBe(['reason' => "The {$setting} general config setting is disabled, so sanitized copies can't run.", 'fix' => null]);
})->with([['command', 'backupCommand'], ['restoreCommand', 'restoreCommand']]);

describe('without the privileges', function () {
    // A user with rights on the test database only, as on most hosting. Root grants and revokes.
    beforeEach(function () {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The grant check runs on MySQL only; PostgreSQL needs CREATEDB, which a superuser always has.');
        }

        withoutTestTransaction();
        $this->root = DB::connection();
        $database = $this->root->getDatabaseName();
        $this->root->statement("CREATE USER IF NOT EXISTS 'craft_backup_probe'@'%' IDENTIFIED BY 'probe'");
        $this->root->statement("GRANT ALL PRIVILEGES ON `{$database}`.* TO 'craft_backup_probe'@'%'");

        $this->defaultConnection = config('database.default');
        config([
            'database.connections.probe' => [...$this->root->getConfig(), 'name' => 'probe', 'username' => 'craft_backup_probe', 'password' => 'probe'],
            'database.default' => 'probe',
        ]);
        CraftBackups::forgetProbe();
    });

    afterEach(function () {
        if (isset($this->defaultConnection)) {
            DB::purge('probe');
            config(['database.default' => $this->defaultConnection]);
            $this->root->statement("DROP USER IF EXISTS 'craft_backup_probe'@'%'");
        }
    });

    it('reports the grant that fixes them, and passes once it ran', function () {
        $pattern = addcslashes(CraftBackups::scratchName($this->root->getDatabaseName(), ''), '_%').'%';
        $problem = (new CraftBackups)->scratchProblem();

        expect($problem['fix'])->toBe("GRANT ALL PRIVILEGES ON `{$pattern}`.* TO 'craft_backup_probe'@'%';");

        $this->root->statement($problem['fix']);

        expect((new CraftBackups)->scratchProblem())->toBeNull()
            ->and($this->root->select('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [CraftBackups::scratchName($this->root->getDatabaseName(), 'probe')]))->toBe([]);

        // A pass is cached: a revoke goes unnoticed until the cache is cleared or a run fails.
        $this->root->statement("REVOKE ALL PRIVILEGES ON `{$pattern}`.* FROM 'craft_backup_probe'@'%'");
        expect((new CraftBackups)->scratchProblem())->toBeNull();

        CraftBackups::forgetProbe();
        expect((new CraftBackups)->scratchProblem())->not->toBeNull();
    });
});
