<?php

declare(strict_types=1);

namespace webhubworks\backup\controllers;

use CraftCms\Cms\Utility\Utilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use webhubworks\backup\jobs\SanitizedCopyJob;
use webhubworks\backup\Plugin;
use webhubworks\backup\services\sanitize\SanitizeStatus;
use webhubworks\backup\utilities\BackupUtility;

use function CraftCms\Cms\t;

/**
 * Queues sanitized copies from the Backups utility and reports their state.
 */
readonly class SanitizeController
{
    public function __construct(Utilities $utilities)
    {
        if (! $utilities->checkAuthorization(BackupUtility::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function show(): JsonResponse
    {
        return response()->json(['status' => SanitizeStatus::get()]);
    }

    public function store(): JsonResponse
    {
        // Two requests at once would both see no pending copy and queue two jobs.
        $dispatched = Cache::lock('backup.sanitize-dispatch', 10)->get(function () {
            if (in_array(SanitizeStatus::get()['state'] ?? null, ['queued', 'running'], true)) {
                return false;
            }

            SanitizeStatus::queued();
            SanitizedCopyJob::dispatch();

            return true;
        });

        if (! $dispatched) {
            return response()->json([
                'message' => t('A sanitized copy is already being created.', category: Plugin::HANDLE),
            ], 409);
        }

        return $this->show();
    }
}
