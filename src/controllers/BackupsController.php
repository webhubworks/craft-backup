<?php

declare(strict_types=1);

namespace webhubworks\backup\controllers;

use CraftCms\Cms\Utility\Utilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Spatie\Backup\BackupDestination\Backup;
use Symfony\Component\HttpFoundation\StreamedResponse;
use webhubworks\backup\jobs\RunBackupJob;
use webhubworks\backup\Plugin;
use webhubworks\backup\services\BackupStateStore;
use webhubworks\backup\utilities\BackupUtility;

use function CraftCms\Cms\t;

/**
 * Runs backups from the Backups utility and streams them back for download.
 */
readonly class BackupsController
{
    // shortcut: PHP streams every download and holds a worker for its whole length, so bigger archives must be fetched from the disk directly; add X-Sendfile or signed disk URLs when that hurts.
    public const int MAX_DOWNLOAD_BYTES = 500 * 1024 * 1024;

    public function __construct(Utilities $utilities)
    {
        if (! $utilities->checkAuthorization(BackupUtility::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    /**
     * When the last full and database backups finished, for the utility to notice a queued run is done.
     */
    public function show(BackupStateStore $state): JsonResponse
    {
        $dbRun = Cache::get(RunBackupJob::LAST_DB_RUN);

        return response()->json([
            'lastRunAt' => $state->read()['lastRun']['at'] ?? null,
            'lastDbRun' => $dbRun ? [
                'at' => $dbRun['at'],
                'message' => $dbRun['ok']
                    ? t('Database backup finished.', category: Plugin::HANDLE)
                    : t('The database backup failed. See the queue manager for details.', category: Plugin::HANDLE),
            ] : null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Cleared when the job ends; expires on its own if a worker dies mid-run.
        if (! Cache::add(RunBackupJob::QUEUED, true, 3600)) {
            return response()->json([
                'message' => t('A backup is already queued or running.', category: Plugin::HANDLE),
            ], 409);
        }

        // Taken before the dispatch, because a sync queue finishes the run inside it.
        $queuedAt = time();
        RunBackupJob::dispatch($request->boolean('onlyDb'));

        return response()->json([
            'message' => t('Backup queued. This page updates when it has run.', category: Plugin::HANDLE),
            // Server time, so the utility can tell the new run from older ones whatever the browser clock says.
            'queuedAt' => $queuedAt,
        ]);
    }

    public function download(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'disk' => ['required', 'string', Rule::in((array) config('backup.backup.destination.disks', []))],
            // A bare file name: no separators, no null byte, no leading dot.
            'file' => ['required', 'string', 'regex:/^[^.\/\\\\\x00][^\/\\\\\x00]*\.zip$/i'],
            'kind' => ['nullable', Rule::in(['db', 'sanitized'])],
        ]);

        $folder = config('backup.backup.name').(isset($data['kind']) ? "-{$data['kind']}" : '');
        $path = "$folder/{$data['file']}";
        $disk = Storage::disk($data['disk']);

        // Only what the utility lists: a zip directly inside the backup, database, or sanitized folder of a backup disk.
        abort_unless(in_array($path, $disk->files($folder), true), 404);

        $backup = new Backup($disk, $path);
        $size = (int) $backup->sizeInBytes();
        abort_if($size > self::MAX_DOWNLOAD_BYTES, 422, 'The backup is too large to download here.');

        $stream = $backup->stream();
        @set_time_limit(0);

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, $data['file'], [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $size,
        ]);
    }
}
