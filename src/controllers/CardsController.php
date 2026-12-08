<?php

declare(strict_types=1);

namespace webhubworks\backup\controllers;

use CraftCms\Cms\Utility\Utilities;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;
use webhubworks\backup\services\BackupCollector;
use webhubworks\backup\services\BackupHealthInspector;
use webhubworks\backup\services\BackupNotificationsInspector;
use webhubworks\backup\services\BackupScheduleInspector;
use webhubworks\backup\services\EncryptionDetector;
use webhubworks\backup\services\sanitize\CraftBackups;
use webhubworks\backup\services\sanitize\SanitizePreview;
use webhubworks\backup\services\sanitize\SanitizeStatus;
use webhubworks\backup\utilities\BackupUtility;

use function CraftCms\Cms\template;

/**
 * Renders the Backups utility's cards as HTML for utility.js to insert.
 */
readonly class CardsController
{
    public function __construct(Utilities $utilities)
    {
        if (! $utilities->checkAuthorization(BackupUtility::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function health(BackupHealthInspector $health, BackupScheduleInspector $schedule): Response
    {
        return $this->card('health', [...$health->inspect(), 'schedule' => $schedule->find()]);
    }

    public function checks(BackupHealthInspector $health): Response
    {
        return $this->card('checks', $health->inspect());
    }

    public function backups(BackupCollector $collector): Response
    {
        $folder = config('backup.backup.name').'-sanitized';
        $disks = $collector->collect();

        foreach ($disks as $diskName => $disk) {
            $disks[$diskName]['sanitized'] = $this->sanitizedCopy($diskName, $folder, $disk['isLocal']);
        }

        return $this->card('backups', [
            'disks' => $disks,
            'maxBytes' => BackupsController::MAX_DOWNLOAD_BYTES,
        ]);
    }

    public function notifications(BackupNotificationsInspector $notifications): Response
    {
        return $this->card('notifications', ['events' => $notifications->events()]);
    }

    public function sanitize(SanitizePreview $preview, CraftBackups $backups): Response
    {
        try {
            $description = $preview->describe();
        } catch (InvalidArgumentException $e) {
            return $this->card('sanitize', ['error' => $e->getMessage()]);
        }


        return $this->card('sanitize', [
            'error' => null,
            'preview' => $description,
            'problem' => $backups->scratchProblem(),
            'status' => SanitizeStatus::get(),
        ]);
    }

    /**
     * The newest sanitized copy on a disk, in the shape of a BackupCollector row.
     * SanitizedCopy keeps one per disk, named by its creation time.
     *
     * @return array{name:string, size:int, modified:int, encrypted:?bool}|null
     */
    private function sanitizedCopy(string $diskName, string $folder, bool $isLocal): ?array
    {
        try {
            $disk = Storage::disk($diskName);
            $path = collect($disk->files($folder))
                ->filter(fn (string $file) => preg_match('/\.zip$/i', $file) === 1)
                ->sort()
                ->last();

            if ($path === null) {
                return null;
            }

            return [
                'name' => basename($path),
                'size' => (int) $disk->size($path),
                'modified' => (int) $disk->lastModified($path),
                'encrypted' => $isLocal && $disk instanceof FilesystemAdapter
                    ? (new EncryptionDetector)->isEncrypted($disk->path($path))
                    : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function card(string $name, array $variables): Response
    {
        return response(template("backup/_card_$name", $variables));
    }
}
