<?php

declare(strict_types=1);

namespace webhubworks\backup\services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Notifications\EventHandler;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\listeners\RecordBackupEvents;

/**
 * Backs up only the database, with spatie's `backup:run --only-db`.
 *
 * The archives live under their own backup name, `<backup name>-db`, so
 * spatie's cleanup never keeps one in place of a full backup, and its monitor
 * never takes one for a full backup. Each disk keeps the newest three.
 */
class DatabaseBackup
{
    private const int KEEP = 3;

    /**
     * @throws BackupFailedException When the run failed or a disk didn't receive the backup.
     */
    public function run(): void
    {
        $folder = config('backup.backup.name').'-db';
        $filename = now()->format('Y-m-d-H-i-s').'.zip';

        RecordBackupEvents::$paused = true;
        try {
            $exitCode = Artisan::call('backup:run', [
                '--only-db' => true,
                '--destination-path' => $folder,
                '--filename' => $filename,
                '--disable-notifications' => true,
            ]);
        } finally {
            RecordBackupEvents::$paused = false;
            // spatie disables them for the whole process, so a queue worker would stay silent for later full backups too.
            EventHandler::enable();
        }

        // Also after a failed run: the disks that got the backup still need pruning. And with `continue_on_failure`,
        // backup:run succeeds although a disk is missing the backup.
        $path = $folder.'/'.config('backup.backup.destination.filename_prefix').$filename;
        $errors = [];
        foreach ((array) config('backup.backup.destination.disks', []) as $disk) {
            try {
                if (! Storage::disk($disk)->exists($path)) {
                    throw new BackupFailedException('The backup is missing.');
                }
                $this->prune($disk, $folder);
            } catch (Throwable $e) {
                $errors[] = "{$disk}: {$e->getMessage()}";
            }
        }

        if ($exitCode !== 0) {
            throw new BackupFailedException(trim(Artisan::output()));
        }

        if ($errors !== []) {
            throw new BackupFailedException('The database backup had problems on some disks. '.implode('; ', $errors));
        }
    }

    private function prune(string $disk, string $folder): void
    {
        $storage = Storage::disk($disk);

        collect($storage->files($folder))
            ->filter(fn (string $file) => preg_match('/\.zip$/i', $file) === 1)
            ->sortByDesc(fn (string $file) => $storage->lastModified($file))
            ->skip(self::KEEP)
            ->each(fn (string $file) => $storage->delete($file));
    }
}
