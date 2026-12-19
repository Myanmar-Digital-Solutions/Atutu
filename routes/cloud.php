<?php

use App\Http\Middleware\RejectBannedUsers;
use App\Modules\Cloud\Http\Controllers\CloudController;
use App\Modules\Cloud\Http\Controllers\CloudFileController;
use App\Modules\Cloud\Http\Controllers\CloudFolderController;
use App\Modules\Users\Http\Middleware\TouchLastSeen;
use Illuminate\Support\Facades\Route;

/*
 * The paid locker lives in its own route file rather than inside routes/api.php, so the
 * whole money-and-bytes surface can be reviewed, throttled or switched off as one unit,
 * and so a change here does not sit in the same hunk as everyone else's.
 *
 * Money moves get the payments throttle, uploads get it too (a large body is the
 * expensive request), and reads share the catalog limiter. The middleware stack is the
 * one every member endpoint runs, so a locker cannot be reached by a token the rest of
 * the API would refuse.
 *
 * The client sends an `Idempotency-Key` on every call it may retry, so the calls that
 * would cost twice — a window, a renewal, a stored upload — carry the platform's replay
 * middleware, and a cancellation replays too rather than leaning on the notice's own
 * dedupe key to look like one answer. The rest are already idempotent in their own
 * right: trashing a trashed file returns the same row, and a rename or a favourite is a
 * value written, not work done.
 */
Route::middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, TouchLastSeen::class])
    ->group(function () {
        Route::get('cloud', [CloudController::class, 'index'])
            ->middleware('throttle:catalog-read');
        Route::get('cloud/plans', [CloudController::class, 'plans'])
            ->middleware('throttle:catalog-read');
        Route::post('cloud/quote', [CloudController::class, 'quote'])
            ->middleware('throttle:catalog-read');

        Route::post('cloud/purchase', [CloudController::class, 'purchase'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cloud/renew', [CloudController::class, 'renew'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cloud/cancel', [CloudController::class, 'cancel'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cloud/auto-renew', [CloudController::class, 'autoRenew'])
            ->middleware('throttle:payments');

        Route::get('cloud/files', [CloudFileController::class, 'index'])
            ->middleware('throttle:catalog-read');
        // Literal segments before the {file} wildcard, so "trash" never reads as an id.
        Route::post('cloud/files', [CloudFileController::class, 'store'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('cloud/files/save', [CloudFileController::class, 'save'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::delete('cloud/trash', [CloudFileController::class, 'emptyTrash'])
            ->middleware('throttle:payments');

        Route::get('cloud/files/{file}', [CloudFileController::class, 'show'])->whereNumber('file');
        Route::patch('cloud/files/{file}', [CloudFileController::class, 'update'])->whereNumber('file');
        Route::delete('cloud/files/{file}', [CloudFileController::class, 'destroy'])->whereNumber('file');
        Route::post('cloud/files/{file}/trash', [CloudFileController::class, 'trash'])->whereNumber('file');
        Route::post('cloud/files/{file}/restore', [CloudFileController::class, 'restore'])->whereNumber('file');
        Route::get('cloud/files/{file}/download', [CloudFileController::class, 'download'])
            ->whereNumber('file')
            ->middleware('throttle:catalog-read');
        Route::get('cloud/files/{file}/preview', [CloudFileController::class, 'preview'])
            ->whereNumber('file')
            ->middleware('throttle:catalog-read');

        Route::get('cloud/folders', [CloudFolderController::class, 'index'])
            ->middleware('throttle:catalog-read');
        Route::post('cloud/folders', [CloudFolderController::class, 'store'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::patch('cloud/folders/{folder}', [CloudFolderController::class, 'update'])->whereNumber('folder');
        Route::delete('cloud/folders/{folder}', [CloudFolderController::class, 'destroy'])->whereNumber('folder');
    });
