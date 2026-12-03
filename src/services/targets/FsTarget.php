<?php

namespace webhubworks\backup\services\targets;

use Craft;
use craft\base\Fs;
use craft\base\FsInterface;
use ReflectionMethod;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\models\BackupConfig;
use webhubworks\backup\services\BackupGrouper;
use webhubworks\backup\services\Throttler;

/**
 * Writes into a Craft filesystem, picked by its handle. Works with any filesystem
 * type, such as Amazon S3 from craftcms/aws-s3. Credentials stay in the
 * filesystem's settings.
 */
class FsTarget implements TargetInterface
{
    private readonly FsInterface $fs;

    public function __construct(array $def, private readonly string $backupName)
    {
        $handle = (string) ($def['handle'] ?? '');
        if ($handle === '') {
            throw new BackupFailedException("Filesystem target is missing required field 'handle'.");
        }

        $fs = Craft::$app->getFs()->getFilesystemByHandle($handle)
            ?? throw new BackupFailedException("No filesystem with the handle '{$handle}' exists.");

        // A dump in a public bucket can be downloaded by anyone who guesses the URL, so there's no override.
        if ($fs instanceof Fs ? $fs->hasUrls : $fs->getRootUrl() !== null) {
            throw new BackupFailedException("The filesystem '{$handle}' has public URLs. Turn off \"Files in this filesystem have public URLs\" in its settings, or use a filesystem without public URLs for backups.");
        }
        // Flysystem filesystems upload with this visibility whatever the caller asks for, as a public-read ACL on
        // buckets that allow ACLs: craftcms/aws-s3 when Make Uploads Public is on, craftcms/google-cloud when its
        // visibility is public.
        if (method_exists($fs, 'visibility') && (new ReflectionMethod($fs, 'visibility'))->invoke($fs) === 'public') {
            throw new BackupFailedException("The filesystem '{$handle}' makes uploads public. Turn off \"Make Uploads Public\" (Amazon S3) or set \"Visibility\" to Private (Google Cloud Storage) in its settings.");
        }
        // Editors with access to the volume could download the dumps from the asset index.
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if ($volume->getFsHandle() === $handle) {
                throw new BackupFailedException("The filesystem '{$handle}' is used by the asset volume '{$volume->handle}'. Use a filesystem of its own for backups.");
            }
        }

        $this->fs = $fs;
    }

    public function upload(string $localPath, string $remoteFilename, BackupConfig $config): void
    {
        $stream = @fopen($localPath, 'rb');
        if ($stream === false) {
            throw new BackupFailedException("Could not open {$localPath} for upload.");
        }

        if ($config->throttleEnabled) {
            (new Throttler())->throttle($stream, $config->throttleBytesPerSecond);
        }

        // Write under a name list() ignores, so an interrupted upload never counts as a backup.
        $partial = $remoteFilename . '.part';
        try {
            $this->fs->writeFileFromStream($partial, $stream);
            $this->fs->renameFile($partial, $remoteFilename);
            // Craft's Local filesystem ignores a failed rename.
            if (!$this->fs->fileExists($remoteFilename)) {
                throw new BackupFailedException("Could not rename {$partial} to {$remoteFilename}.");
            }
        } catch (Throwable $e) {
            try {
                $this->fs->deleteFile($partial);
            } catch (Throwable) {
            }
            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function list(string $kind = self::KIND_BACKUP): array
    {
        $out = [];
        foreach ($this->fs->getFileList('', false) as $item) {
            if ($item->getIsDir() || BackupGrouper::kindOf($item->getBasename(), $this->backupName) !== $kind) {
                continue;
            }
            $out[] = [
                // Only the root is listed, so the basename is the path.
                'path' => $item->getBasename(),
                'size' => $item->getFileSize() ?? 0,
                'modified' => $item->getDateModified() ?? 0,
                'encrypted' => null,
            ];
        }
        return $out;
    }

    public function delete(string $path): void
    {
        $this->fs->deleteFile($path);
    }

    public function diskUsage(): ?array
    {
        return null;
    }
}
