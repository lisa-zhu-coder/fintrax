<?php

use App\Http\Controllers\Api\Workforce\DeviceActivationController;
use App\Http\Controllers\Api\Workforce\PunchController;
use App\Http\Controllers\Api\Workforce\TerminalController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'deny.portal'])->get('/user', function (Request $request) {
    return $request->user();
});

Route::prefix('workforce')->group(function () {
    // Activación pública con código de un solo uso (no autentica como usuario admin)
    Route::post('devices/activate', [DeviceActivationController::class, 'activate'])
        ->middleware('throttle:10,1');

    Route::middleware(['workforce.device', 'throttle:120,1'])->group(function () {
        Route::get('terminal/bootstrap', [TerminalController::class, 'bootstrap']);
        Route::post('punches', [PunchController::class, 'store']);
        Route::post('sync', [PunchController::class, 'sync']);
    });
});
