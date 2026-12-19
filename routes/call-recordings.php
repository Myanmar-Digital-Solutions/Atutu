<?php

use App\Http\Middleware\RejectBannedUsers;
use App\Modules\Calls\Http\Controllers\CallRecordingController;
use App\Modules\Users\Http\Middleware\TouchLastSeen;
use Illuminate\Support\Facades\Route;

/*
 * Call recording routes live here, and are registered by CallRecordingServiceProvider,
 * rather than sitting in the block inside routes/api.php. Recording touches a person's
 * voice, so it ships switched off; a separate file means the surface can be reviewed,
 * moved or dropped without editing the route table another change is already sitting in.
 *
 * The middleware is the same stack every member endpoint runs, so a recording cannot be
 * reached by a token that the rest of the API would refuse.
 */
Route::middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, TouchLastSeen::class])
    ->group(function () {
        Route::get('calls/{call}/recordings', [CallRecordingController::class, 'index'])
            ->whereNumber('call');
        Route::post('calls/{call}/recordings', [CallRecordingController::class, 'store'])
            ->whereNumber('call')
            ->middleware('throttle:user-api');

        // Declared before the id-bound routes below so the literal segments win.
        Route::get('call-recordings/meta', [CallRecordingController::class, 'meta'])
            ->middleware('throttle:catalog-read');
        Route::get('call-recordings/owed', [CallRecordingController::class, 'owed']);

        Route::post('call-recordings/{recording}/stop', [CallRecordingController::class, 'stop'])
            ->whereNumber('recording')
            ->middleware('throttle:user-api');
        // The capture arrives after the call, in one body, so it is throttled apart
        // from ordinary traffic and bounded by the upload limit itself.
        Route::post('call-recordings/{recording}/file', [CallRecordingController::class, 'upload'])
            ->whereNumber('recording')
            ->middleware('throttle:payments');
        Route::get('call-recordings/{recording}/file', [CallRecordingController::class, 'file'])
            ->whereNumber('recording')
            ->middleware('throttle:catalog-read');
        Route::delete('call-recordings/{recording}', [CallRecordingController::class, 'destroy'])
            ->whereNumber('recording');
    });
