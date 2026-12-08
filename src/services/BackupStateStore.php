<?php

declare(strict_types=1);

namespace webhubworks\backup\services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Adapted from webhubworks/laravel-backup-viewer (MIT), Services/BackupStateStore.php.
 *
 * Persists a small JSON record of backup activity so the Backups utility can
 * surface "last run", "last successful run", and per-destination monitor
 * results without rerunning checks on every request.
 *
 * Storage location, in priority order:
 *   1. First disk listed in config('backup.backup.destination.disks'), local
 *      or remote, written to <backupName>/craft-backup-state.json so the file
 *      lives next to the .zip backups it describes. On a remote disk every
 *      server sees the same state, so a scheduler on one server and the
 *      utility on another agree, and a deploy doesn't wipe it. spatie only
 *      counts .zip files, so backup:clean and the monitor ignore it.
 *   2. storage_path('app/craft-backup/craft-backup-state.json') fallback when
 *      no backup disk resolves.
 *
 * Writes go to a temp file that is then moved into place, so a reader never
 * sees a half-written file on a local disk.
 *
 * Shape:
 * {
 *   "lastRun":           {"at": int, "status": "ok"|"failed", "diskName": string|null, "backupName": string|null, "errors": string[]} | null,
 *   "lastSuccessfulRun": {"at": int, "diskName": string|null, "backupName": string|null} | null,
 *   "lastMonitor": {
 *     "at": int,
 *     "destinations": {
 *       "<disk>|<name>": {
 *         "diskName": string,
 *         "backupName": string,
 *         "isHealthy": bool,
 *         "amountOfBackups": int|null,
 *         "newestBackupAt": int|null,
 *         "usedStorageBytes": int|null,
 *         "failures": [{"check": string, "message": string}, ...],
 *         "checkedAt": int
 *       }
 *     }
 *   } | null
 * }
 */
class BackupStateStore
{
    public const FILENAME = 'craft-backup-state.json';

    public function read(): array
    {
        [$disk, $relative] = $this->resolveLocation();

        try {
            $data = json_decode((string) $disk->get($relative), true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->empty();
        }

        if (! is_array($data)) {
            return $this->empty();
        }

        return array_replace($this->empty(), $data);
    }

    public function recordBackupSuccess(string $diskName, string $backupName, ?int $at = null): void
    {
        $at ??= time();
        $state = $this->read();

        $state['lastRun'] = [
            'at' => $at,
            'status' => 'ok',
            'diskName' => $diskName,
            'backupName' => $backupName,
            'errors' => [],
        ];

        $state['lastSuccessfulRun'] = [
            'at' => $at,
            'diskName' => $diskName,
            'backupName' => $backupName,
        ];

        $this->write($state);
    }

    public function recordBackupFailure(?string $diskName, ?string $backupName, string $error, ?int $at = null): void
    {
        $at ??= time();
        $state = $this->read();

        $state['lastRun'] = [
            'at' => $at,
            'status' => 'failed',
            'diskName' => $diskName,
            'backupName' => $backupName,
            'errors' => [$error],
        ];

        $this->write($state);
    }

    /**
     * @param  array{
     *     isHealthy: bool,
     *     amountOfBackups: int|null,
     *     newestBackupAt: int|null,
     *     usedStorageBytes: int|null,
     *     failures: array<int, array{check:string, message:string}>
     * }  $result
     */
    public function recordMonitorResult(string $diskName, string $backupName, array $result, ?int $at = null): void
    {
        $at ??= time();
        $state = $this->read();

        $key = $this->destinationKey($diskName, $backupName);

        $monitor = $state['lastMonitor'] ?? ['at' => $at, 'destinations' => []];
        $monitor['at'] = $at;
        $monitor['destinations'][$key] = array_merge($result, [
            'diskName' => $diskName,
            'backupName' => $backupName,
            'checkedAt' => $at,
        ]);

        $state['lastMonitor'] = $monitor;
        $this->write($state);
    }

    public function destinationKey(string $diskName, string $backupName): string
    {
        return $diskName.'|'.$backupName;
    }

    /**
     * Path of the state JSON on its disk, prefixed with the disk's root or
     * bucket. Public for tests and to surface the location when debugging.
     */
    public function absolutePath(): string
    {
        [$disk, $relative] = $this->resolveLocation();

        return $disk->path($relative);
    }

    /**
     * @return array{0: FilesystemAdapter, 1: string} [disk, relativePath]
     */
    private function resolveLocation(): array
    {
        $disks = (array) config('backup.backup.destination.disks', []);
        $backupName = (string) config('backup.backup.name', config('app.name', 'laravel-backup'));

        foreach ($disks as $diskName) {
            try {
                $disk = Storage::disk((string) $diskName);
            } catch (Throwable) {
                continue;
            }

            if ($disk instanceof FilesystemAdapter) {
                return [$disk, $backupName.'/'.self::FILENAME];
            }
        }

        return [Storage::build(['driver' => 'local', 'root' => storage_path('app/craft-backup')]), self::FILENAME];
    }

    private function empty(): array
    {
        return [
            'lastRun' => null,
            'lastSuccessfulRun' => null,
            'lastMonitor' => null,
        ];
    }

    private function write(array $state): void
    {
        [$disk, $relative] = $this->resolveLocation();
        $tmp = $relative.'.tmp.'.bin2hex(random_bytes(4));

        try {
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            if ($disk->put($tmp, $json) && ! $disk->move($tmp, $relative)) {
                $disk->delete($tmp);
            }
        } catch (Throwable) {
            // A failed write only costs the utility its status, so it never breaks the backup run.
        }
    }
}
