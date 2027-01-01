<?php

use App\Http\Controllers\Scanning\StationController;
use App\Http\Controllers\Scanning\StationPageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Scan station
|--------------------------------------------------------------------------
|
| The station's pages (the station, the printable command sheet and the
| scan history) need view_products.
|
| The station's JSON actions. Each one checks the workflow's core
| permissions on the server (StationPermissions), so no permission
| middleware is set here; resolve needs view_products, like the other
| barcode lookups. A handheld scanner sends many requests a minute, hence
| the generous throttle, with a counter of its own so that scanning does
| not use up the limits of the user's other routes. Ids are at most 18
| digits, so one too large for an integer is not found rather than failing
| the controller's int parameter.
|
*/

Route::prefix('scan')->name('scan.')->middleware('throttle:600,1,scan')->group(function () {
    Route::post('/resolve', [StationController::class, 'resolve'])->name('resolve');
    Route::post('/sessions', [StationController::class, 'open'])->name('sessions.store');
    Route::get('/sessions/{session}', [StationController::class, 'show'])->where('session', '[0-9]{1,18}')->name('sessions.show');
    Route::post('/sessions/{session}/scans', [StationController::class, 'commit'])->where('session', '[0-9]{1,18}')->name('sessions.scans');
    Route::post('/sessions/{session}/complete', [StationController::class, 'complete'])->where('session', '[0-9]{1,18}')->name('sessions.complete');
    Route::post('/sessions/{session}/cancel', [StationController::class, 'cancel'])->where('session', '[0-9]{1,18}')->name('sessions.cancel');
    Route::post('/scans/{scan}/undo', [StationController::class, 'undo'])->where('scan', '[0-9]{1,18}')->name('scans.undo');
    Route::post('/sessions/{session}/unreadable/{scan}/serial', [StationController::class, 'resolveUnreadable'])
        ->where(['session' => '[0-9]{1,18}', 'scan' => '[0-9]{1,18}'])
        ->name('sessions.unreadable.serial');
});

Route::prefix('scan')->name('scan.')->middleware('permission:view_products')->group(function () {
    Route::get('/', [StationPageController::class, 'station'])->name('station');
    Route::get('/commands', [StationPageController::class, 'commandSheet'])->name('commands');
    Route::get('/history', [StationPageController::class, 'history'])->name('history');
});
