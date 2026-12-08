<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Psr\Log\LoggerInterface;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;
use ZipArchive;

/**
 * Builds a sanitized copy of the site database: dump, restore into a scratch
 * database, rewrite, dump again, zip, and write it to every backup disk.
 *
 * The copy lives under its own backup name, `<backup name>-sanitized`, so
 * spatie's cleanup and monitor never count it. Each disk keeps only the
 * newest copy.
 */
class SanitizedCopy
{
    public const LOCK = 'backup.sanitize-run';

    // A CLI run has no timeout, so the lock must outlast the slowest dump and restore; a dead queue run frees it in SanitizedCopyJob::failed().
    public const LOCK_TTL = 6 * 3600;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly CraftSchema $schema,
        private readonly CraftBackups $backups,
    ) {}

    /**
     * @param  (callable(int): void)|null  $onProgress  Called with a percentage after each step.
     *
     * @throws BackupFailedException When no disk received the copy, or another run holds the lock.
     */
    public function run(?callable $onProgress = null): SanitizedCopyResult
    {
        // Each run deletes older copies, so a second run at the same time could delete this one's zip.
        $lock = Cache::lock(self::LOCK, self::LOCK_TTL);
        if (! $lock->get()) {
            throw new BackupFailedException('Another sanitized copy is being created. Try again when it has finished.');
        }

        try {
            return $this->runLocked($onProgress);
        } finally {
            $lock->release();
        }
    }

    private function runLocked(?callable $onProgress): SanitizedCopyResult
    {
        $runId = bin2hex(random_bytes(4));
        $progress = $onProgress ?? fn (int $percent) => null;
        $settings = (array) config('craft.backup.sanitize', []);
        $rules = SanitizeRules::fromConfig($settings, $this->schema);

        $disks = array_values((array) config('backup.backup.destination.disks', []));
        if ($disks === []) {
            throw new BackupFailedException('No disk is configured in backup.backup.destination.disks.');
        }

        $path = config('backup.backup.name').'-sanitized/'.now()->format('Y-m-d-H-i-s').'.zip';
        $tempRoot = rtrim((string) (config('backup.backup.temporary_directory') ?: storage_path('app/backup-temp')), '/');
        $tempDir = "{$tempRoot}/sanitize-{$runId}";

        // A worker killed mid-run skips the finally blocks below. The lock is held, so anything left is stale.
        foreach (File::glob("{$tempRoot}/sanitize-*") as $stale) {
            File::deleteDirectory($stale);
        }
        $this->backups->dropStaleScratches();

        File::ensureDirectoryExists($tempDir, 0700);
        $this->logger->info('Sanitized copy starting', ['run' => $runId]);

        try {
            $sourceDump = "{$tempDir}/source.sql";
            // mysqldump and pg_dump don't take patterns, so those tables are emptied in the scratch copy only.
            $this->backups->dumpSource($sourceDump, array_values(array_filter($rules->emptyTables, fn (string $table) => ! str_contains($table, '*'))));
            $progress(20);

            $scratch = $this->backups->createScratch($runId);
            try {
                $scratch->restore($sourceDump);
                unlink($sourceDump);
                $progress(40);

                (new Sanitizer($this->logger, $this->schema, (string) ($settings['faker_locale'] ?? 'de_DE')))->sanitize($scratch, $rules);
                $progress(60);

                $scratch->dump("{$tempDir}/db-sanitized.sql");
            } finally {
                $scratch->drop();
            }

            $zip = "{$tempDir}/sanitized.zip";
            $this->zip("{$tempDir}/db-sanitized.sql", $zip);
            $progress(80);

            $statuses = [];
            $errors = [];
            foreach ($disks as $disk) {
                try {
                    $this->write($disk, $path, $zip);
                    $statuses[$disk] = 'ok';
                } catch (Throwable $e) {
                    $statuses[$disk] = 'failed: '.$e->getMessage();
                    $errors[] = "disk {$disk}: ".$e->getMessage();
                    $this->logger->error("Writing the sanitized copy to disk {$disk} failed", ['run' => $runId, 'error' => $e->getMessage()]);
                }
            }
            $result = new SanitizedCopyResult($path, (int) filesize($zip), $statuses, $errors);
        } catch (Throwable $e) {
            $this->logger->error('Sanitized copy failed', ['run' => $runId, 'error' => $e->getMessage()]);
            throw $e;
        } finally {
            // Also removes the unsanitized source dump when the run failed before deleting it.
            if (! File::deleteDirectory($tempDir)) {
                $this->logger->critical("Could not delete {$tempDir}; it may hold an unsanitized dump. Delete it by hand.", ['run' => $runId]);
            }
        }

        if (! in_array('ok', $statuses, true)) {
            throw new BackupFailedException('No disk received the sanitized copy. '.implode('; ', $errors));
        }

        $this->logger->info('Sanitized copy finished', ['run' => $runId, 'path' => $path, 'disks' => $statuses]);
        $progress(100);

        return $result;
    }

    private function zip(string $sql, string $zip): void
    {
        $archive = new ZipArchive;
        if ($archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true || ! $archive->addFile($sql, 'db-sanitized.sql')) {
            throw new BackupFailedException('Could not create the zip archive for the sanitized copy.');
        }
        // Same password as spatie's backups, so the copy is no easier to open than they are.
        $password = config('backup.backup.password');
        if (is_string($password) && $password !== '') {
            $archive->setEncryptionName('db-sanitized.sql', ZipArchive::EM_AES_256, $password);
        }
        if (! $archive->close()) {
            throw new BackupFailedException('Could not write the zip archive for the sanitized copy.');
        }
    }

    /**
     * Writes the zip, then deletes every older copy in the folder on that disk.
     */
    private function write(string $disk, string $path, string $zip): void
    {
        $storage = Storage::disk($disk);
        $stream = fopen($zip, 'rb');
        try {
            // Disks with `throw => false` report a failed write as false instead of throwing.
            if ($stream === false || $storage->writeStream($path, $stream) === false) {
                throw new BackupFailedException("Could not write {$path}.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        foreach ($storage->files(dirname($path)) as $file) {
            if ($file !== $path) {
                $storage->delete($file);
            }
        }
    }
}
