<?php

use App\Http\Controllers\Api\NativeLocationController;
use Illuminate\Support\Facades\Route;

Route::post('/native/location-sync', [NativeLocationController::class, 'sync'])
    ->middleware('throttle:120,1')
    ->name('api.native.location-sync');
