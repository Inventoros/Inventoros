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
| the generous throttle.
|
*/

Route::prefix('scan')->name('scan.')->middleware('throttle:600,1')->group(function () {
    Route::post('/resolve', [StationController::class, 'resolve'])->name('resolve');
    Route::post('/sessions', [StationController::class, 'open'])->name('sessions.store');
    Route::get('/sessions/{session}', [StationController::class, 'show'])->whereNumber('session')->name('sessions.show');
    Route::post('/sessions/{session}/scans', [StationController::class, 'commit'])->whereNumber('session')->name('sessions.scans');
    Route::post('/sessions/{session}/complete', [StationController::class, 'complete'])->whereNumber('session')->name('sessions.complete');
    Route::post('/sessions/{session}/cancel', [StationController::class, 'cancel'])->whereNumber('session')->name('sessions.cancel');
    Route::post('/scans/{scan}/undo', [StationController::class, 'undo'])->whereNumber('scan')->name('scans.undo');
    Route::post('/sessions/{session}/unreadable/{scan}/serial', [StationController::class, 'resolveUnreadable'])
        ->whereNumber(['session', 'scan'])
        ->name('sessions.unreadable.serial');
});

Route::prefix('scan')->name('scan.')->middleware('permission:view_products')->group(function () {
    Route::get('/', [StationPageController::class, 'station'])->name('station');
    Route::get('/commands', [StationPageController::class, 'commandSheet'])->name('commands');
    Route::get('/history', [StationPageController::class, 'history'])->name('history');
});
