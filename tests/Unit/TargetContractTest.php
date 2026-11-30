<?php

use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use craft\services\Fs;
use craft\services\Volumes;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\models\BackupConfig;
use webhubworks\backup\services\targets\FsTarget;
use webhubworks\backup\services\targets\TargetInterface;
use webhubworks\backup\services\targets\TargetFactory;

// Every built-in driver passes the same tests. SFTP runs against the `sftp` service from
// .ddev/docker-compose.sftp.yaml and is skipped where that host doesn't resolve.

const CONTRACT_BACKUP = 'site-2026-05-07_14-30-15-a1b2c3d4.tar.gz';
const CONTRACT_SANITIZED = 'site-2026-05-07_14-30-15-a1b2c3d4-sanitized.tar.gz';

/**
 * Makes Craft's filesystem service return $filesystems by handle, without project config.
 *
 * @param array<string, craft\base\FsInterface> $filesystems
 */
function fakeFilesystems(array $filesystems): void
{
    Craft::$app->set('fs', new class($filesystems) extends Fs {
        public function __construct(private readonly array $filesystems)
        {
            parent::__construct();
        }

        public function getFilesystemByHandle(string $handle): ?craft\base\FsInterface
        {
            return $this->filesystems[$handle] ?? null;
        }
    });
}

beforeEach(function() {
    $this->originalFs = Craft::$app->getFs();
    $this->root = sys_get_temp_dir() . '/craft-backup-contract-' . bin2hex(random_bytes(4));
    FileHelper::createDirectory($this->root);
    $this->config = BackupConfig::fromArray(['name' => 'site', 'encryption' => ['enabled' => false], 'targets' => ['any' => ['driver' => 'local']]]);
    $this->source = tempnam(sys_get_temp_dir(), 'cb');
    file_put_contents($this->source, 'archive');
});

afterEach(function() {
    foreach ([TargetInterface::KIND_BACKUP, TargetInterface::KIND_SANITIZED] as $kind) {
        foreach (isset($this->target) ? $this->target->list($kind) : [] as $entry) {
            $this->target->delete($entry['path']);
        }
    }
    Craft::$app->set('fs', $this->originalFs);
    FileHelper::removeDirectory($this->root);
    @unlink($this->source);
});

function contractTarget(string $driver, string $root): TargetInterface
{
    $definition = match ($driver) {
        'local' => ['driver' => 'local', 'root' => $root],
        'fs' => ['driver' => 'fs', 'handle' => 'backups'],
        'sftp' => ['driver' => 'sftp', 'host' => 'sftp', 'username' => 'backup', 'password' => 'backup', 'root' => '/backups/' . basename($root)],
    };
    if ($driver === 'fs') {
        fakeFilesystems(['backups' => new Local(['handle' => 'backups', 'path' => $root, 'hasUrls' => false])]);
    }
    if ($driver === 'sftp') {
        if (gethostbyname('sftp') === 'sftp') {
            test()->markTestSkipped('No SFTP server at host `sftp`. Run the tests with `ddev composer test`.');
        }
        // The driver expects its root to exist, like a configured server folder.
        $sftp = new phpseclib3\Net\SFTP('sftp');
        $sftp->login('backup', 'backup');
        $sftp->mkdir($definition['root']);
    }

    return (new TargetFactory())->make($definition, 'site');
}

function basenames(array $entries): array
{
    return array_map(fn(array $entry) => basename($entry['path']), $entries);
}

it('lists an upload under its final name with its size', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);
    $this->target->upload($this->source, CONTRACT_BACKUP, $this->config);

    $entries = $this->target->list();
    expect(basenames($entries))->toBe([CONTRACT_BACKUP])
        ->and($entries[0]['size'])->toBe(7)
        ->and($entries[0]['modified'])->toBeGreaterThan(0);
})->with(['local', 'fs', 'sftp']);

it('lists only its own files of the requested kind', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);
    foreach ([CONTRACT_BACKUP, CONTRACT_SANITIZED, 'other-2026-05-07_14-30-15-a1b2c3d4.tar.gz', CONTRACT_BACKUP . '.part'] as $name) {
        $this->target->upload($this->source, $name, $this->config);
    }

    expect(basenames($this->target->list()))->toBe([CONTRACT_BACKUP])
        ->and(basenames($this->target->list(TargetInterface::KIND_SANITIZED)))->toBe([CONTRACT_SANITIZED]);

    // Not listed, so afterEach can't remove them.
    $this->target->delete('other-2026-05-07_14-30-15-a1b2c3d4.tar.gz');
    $this->target->delete(CONTRACT_BACKUP . '.part');
})->with(['local', 'fs', 'sftp']);

it('deletes a listed file', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);
    $this->target->upload($this->source, CONTRACT_BACKUP, $this->config);

    $this->target->delete($this->target->list()[0]['path']);

    expect($this->target->list())->toBe([]);
})->with(['local', 'fs', 'sftp']);

it('fails an upload of a missing file and lists nothing', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);

    expect(fn() => $this->target->upload('/does/not/exist', CONTRACT_BACKUP, $this->config))->toThrow(Exception::class)
        ->and($this->target->list())->toBe([]);
})->with(['local', 'fs', 'sftp']);

it('refuses a filesystem with public URLs', function() {
    fakeFilesystems(['public' => new Local(['handle' => 'public', 'path' => $this->root, 'hasUrls' => true, 'url' => 'https://example.com'])]);

    expect(fn() => new FsTarget(['handle' => 'public'], 'site'))->toThrow(BackupFailedException::class, 'has public URLs');
});

it('refuses a filesystem that makes uploads public', function() {
    // Stands in for craftcms/aws-s3, whose Make Uploads Public setting defaults to on.
    fakeFilesystems(['s3' => new class(['handle' => 's3', 'path' => $this->root, 'hasUrls' => false]) extends Local {
        public bool $makeUploadsPublic = true;
    }]);

    expect(fn() => new FsTarget(['handle' => 's3'], 'site'))->toThrow(BackupFailedException::class, 'makes uploads public');
});

it('refuses a filesystem that an asset volume uses', function() {
    $volumes = Craft::$app->getVolumes();
    fakeFilesystems(['backups' => new Local(['handle' => 'backups', 'path' => $this->root, 'hasUrls' => false])]);
    Craft::$app->set('volumes', new class extends Volumes {
        public function getAllVolumes(): array
        {
            return [new Volume(['handle' => 'uploads', 'fsHandle' => 'backups'])];
        }
    });

    try {
        expect(fn() => new FsTarget(['handle' => 'backups'], 'site'))->toThrow(BackupFailedException::class, "used by the asset volume 'uploads'");
    } finally {
        Craft::$app->set('volumes', $volumes);
    }
});

it('fails on an unknown filesystem handle', function() {
    fakeFilesystems([]);

    expect(fn() => new FsTarget(['handle' => 'missing'], 'site'))->toThrow(BackupFailedException::class, "No filesystem with the handle 'missing'");
});
