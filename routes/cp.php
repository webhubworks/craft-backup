<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use webhubworks\backup\controllers\BackupsController;
use webhubworks\backup\controllers\CardsController;
use webhubworks\backup\controllers\SanitizeController;

// Craft adds the CP prefix and the web, craft, craft.cp, auth, and can:accessCp middleware.
// Every controller also checks the utility permission itself.
Route::prefix('backup')->group(function () {
    Route::get('cards/health', [CardsController::class, 'health']);
    Route::get('cards/checks', [CardsController::class, 'checks']);
    Route::get('cards/backups', [CardsController::class, 'backups']);
    Route::get('cards/notifications', [CardsController::class, 'notifications']);
    Route::get('cards/sanitize', [CardsController::class, 'sanitize']);

    Route::get('run', [BackupsController::class, 'show']);
    Route::post('run', [BackupsController::class, 'store'])->middleware('can:backup:run');
    Route::post('download', [BackupsController::class, 'download'])->middleware('can:backup:download');

    Route::get('sanitize', [SanitizeController::class, 'show']);
    Route::post('sanitize', [SanitizeController::class, 'store'])->middleware('can:backup:sanitize');
});
