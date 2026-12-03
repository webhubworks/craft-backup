<?php

use craft\awss3\S3Client;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use craft\services\Fs;
use craft\services\Volumes;
use Google\Auth\Credentials\InsecureCredentials;
use Google\Cloud\Storage\StorageClient;
use MicrosoftAzure\Storage\Blob\BlobRestProxy;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\models\BackupConfig;
use webhubworks\backup\services\targets\FsTarget;
use webhubworks\backup\services\targets\TargetInterface;
use webhubworks\backup\services\targets\TargetFactory;

// Every built-in driver passes the same tests. SFTP runs against the `sftp` service from
// .ddev/docker-compose.sftp.yaml. The `fs` driver runs against Craft's Local filesystem and against
// the real S3, Google Cloud Storage, and Azure Blob filesystems, pointed at the emulators from
// .ddev/docker-compose.buckets.yaml. Each server-backed case is skipped where its host doesn't resolve.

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

const CONTRACT_BUCKET = 'backups';
const AZURITE_CONNECTION = 'DefaultEndpointsProtocol=http;AccountName=devstoreaccount1;AccountKey=Eby8vdM02xNOcqFlqUwJPLlmEtlCDXJ1OUzFT50uSRZ6IFsuFq2UVErCz4I6tq/K1SZFPTOtr/KBHBeksoGMGw==;BlobEndpoint=http://azurite:10000/devstoreaccount1;';

dataset('drivers', ['local', 'fs', 'sftp', 's3', 'gcs', 'azure']);

/** craftcms/aws-s3 has no endpoint setting, so the client points at the emulator instead. */
function emulatedS3Fs(string $subfolder): craft\awss3\Fs
{
    $fs = new class(['handle' => 'backups', 'bucket' => CONTRACT_BUCKET, 'subfolder' => $subfolder, 'region' => 'us-east-1', 'hasUrls' => false, 'makeUploadsPublic' => false]) extends craft\awss3\Fs {
        protected static function client(array $config = [], array $credentials = []): S3Client
        {
            return new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'endpoint' => 'http://s3:9090', 'use_path_style_endpoint' => true, 'credentials' => ['key' => 'backup', 'secret' => 'backup']]);
        }
    };
    $client = new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'endpoint' => 'http://s3:9090', 'use_path_style_endpoint' => true, 'credentials' => ['key' => 'backup', 'secret' => 'backup']]);
    if (!$client->doesBucketExistV2(CONTRACT_BUCKET)) {
        $client->createBucket(['Bucket' => CONTRACT_BUCKET]);
    }
    return $fs;
}

/** Same for craftcms/google-cloud: its client gets the emulator endpoint and no credentials. */
function emulatedGcsFs(string $subfolder): craft\googlecloud\Fs
{
    $fs = new class(['handle' => 'backups', 'projectId' => 'test', 'bucket' => CONTRACT_BUCKET, 'subfolder' => $subfolder, 'hasUrls' => false]) extends craft\googlecloud\Fs {
        protected static function client(array $config = []): StorageClient
        {
            return new StorageClient(['projectId' => 'test', 'apiEndpoint' => 'http://gcs:4443', 'credentialsFetcher' => new InsecureCredentials()]);
        }
    };
    $client = new StorageClient(['projectId' => 'test', 'apiEndpoint' => 'http://gcs:4443', 'credentialsFetcher' => new InsecureCredentials()]);
    if (!$client->bucket(CONTRACT_BUCKET)->exists()) {
        $client->createBucket(CONTRACT_BUCKET);
    }
    return $fs;
}

/** craftcms/azure-blob takes a connection string, which can point at Azurite directly. */
function emulatedAzureFs(string $subfolder): craft\azureblob\Fs
{
    $client = BlobRestProxy::createBlobService(AZURITE_CONNECTION);
    try {
        $client->createContainer(CONTRACT_BUCKET);
    } catch (MicrosoftAzure\Storage\Common\Exceptions\ServiceException $e) {
        if ($e->getCode() !== 409) {
            throw $e;
        }
    }
    return new craft\azureblob\Fs(['handle' => 'backups', 'connectionString' => AZURITE_CONNECTION, 'container' => CONTRACT_BUCKET, 'subfolder' => $subfolder, 'hasUrls' => false]);
}

function contractTarget(string $driver, string $root): TargetInterface
{
    $host = ['sftp' => 'sftp', 's3' => 's3', 'gcs' => 'gcs', 'azure' => 'azurite'][$driver] ?? null;
    if ($host !== null && gethostbyname($host) === $host) {
        test()->markTestSkipped("No server at host `{$host}`. Run the tests with `ddev composer test`.");
    }

    if ($driver === 'local') {
        return (new TargetFactory())->make(['driver' => 'local', 'root' => $root], 'site');
    }

    if ($driver === 'sftp') {
        $definition = ['driver' => 'sftp', 'host' => 'sftp', 'username' => 'backup', 'password' => 'backup', 'root' => '/backups/' . basename($root)];
        // The driver expects its root to exist, like a configured server folder.
        $sftp = new phpseclib3\Net\SFTP('sftp');
        $sftp->login('backup', 'backup');
        $sftp->mkdir($definition['root']);
        return (new TargetFactory())->make($definition, 'site');
    }

    // A subfolder per test keeps the bucket drivers' runs apart, like $root does for the others.
    fakeFilesystems(['backups' => match ($driver) {
        'fs' => new Local(['handle' => 'backups', 'path' => $root, 'hasUrls' => false]),
        's3' => emulatedS3Fs(basename($root)),
        'gcs' => emulatedGcsFs(basename($root)),
        'azure' => emulatedAzureFs(basename($root)),
    }]);
    return (new TargetFactory())->make(['driver' => 'fs', 'handle' => 'backups'], 'site');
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
})->with('drivers');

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
})->with('drivers');

it('deletes a listed file', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);
    $this->target->upload($this->source, CONTRACT_BACKUP, $this->config);

    $this->target->delete($this->target->list()[0]['path']);

    expect($this->target->list())->toBe([]);
})->with('drivers');

it('fails an upload of a missing file and lists nothing', function(string $driver) {
    $this->target = contractTarget($driver, $this->root);

    expect(fn() => $this->target->upload('/does/not/exist', CONTRACT_BACKUP, $this->config))->toThrow(Exception::class)
        ->and($this->target->list())->toBe([]);
})->with('drivers');

it('refuses a filesystem with public URLs', function() {
    fakeFilesystems(['public' => new Local(['handle' => 'public', 'path' => $this->root, 'hasUrls' => true, 'url' => 'https://example.com'])]);

    expect(fn() => new FsTarget(['handle' => 'public'], 'site'))->toThrow(BackupFailedException::class, 'has public URLs');
});

it('refuses an S3 filesystem that makes uploads public', function() {
    // craftcms/aws-s3 turns Make Uploads Public on by default.
    fakeFilesystems(['s3' => new craft\awss3\Fs(['handle' => 's3', 'bucket' => 'backups', 'hasUrls' => false])]);

    expect(fn() => new FsTarget(['handle' => 's3'], 'site'))->toThrow(BackupFailedException::class, 'makes uploads public');
});

it('refuses a Google Cloud Storage filesystem with public visibility', function() {
    fakeFilesystems(['gcs' => new craft\googlecloud\Fs(['handle' => 'gcs', 'bucket' => 'backups', 'hasUrls' => false, 'visibility' => 'public'])]);

    expect(fn() => new FsTarget(['handle' => 'gcs'], 'site'))->toThrow(BackupFailedException::class, 'makes uploads public');
});

it('accepts bucket filesystems that upload privately', function(craft\base\FsInterface $fs) {
    fakeFilesystems(['backups' => $fs]);

    expect(new FsTarget(['handle' => 'backups'], 'site'))->toBeInstanceOf(FsTarget::class);
})->with([
    'S3' => fn() => new craft\awss3\Fs(['handle' => 'backups', 'bucket' => 'backups', 'hasUrls' => false, 'makeUploadsPublic' => false]),
    'Google Cloud Storage' => fn() => new craft\googlecloud\Fs(['handle' => 'backups', 'bucket' => 'backups', 'hasUrls' => false]),
    'Azure Blob' => fn() => new craft\azureblob\Fs(['handle' => 'backups', 'container' => 'backups', 'connectionString' => 'UseDevelopmentStorage=true', 'hasUrls' => false]),
]);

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
