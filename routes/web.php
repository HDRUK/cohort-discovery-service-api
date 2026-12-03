<?php

use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Middleware\AuditRequests;
use App\Http\Middleware\CollectionHostBasicAuth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('auth/callback', [AuthController::class, 'callback'])
    ->withoutMiddleware(AuditRequests::class);
Route::post('auth/callback/finalise', [AuthController::class, 'callbackFinalise'])
    ->name('auth.callback.finalise')
    ->withoutMiddleware(AuditRequests::class);

//note - not sure why this is here - may not be needed
Route::get('/link_connector_api/task/status/{collectionPid}', [TaskController::class, 'status'])
    ->name('link.task.status')
    ->middleware([
        'throttle:polling',
        CollectionHostBasicAuth::class,
    ]);
