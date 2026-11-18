<?php

use App\Http\Controllers\BeaconController;
use App\Http\Controllers\DeployController;
use Illuminate\Support\Facades\Route;

// Page-view beacons from rum.js (sent as text/plain to skip CORS preflight).
Route::post('/beacon', BeaconController::class);
Route::options('/beacon', fn () => response('', 204)->withHeaders(BeaconController::CORS));

// Release markers from CI: POST /api/deploys with "Authorization: Bearer <deploy token>".
Route::post('/deploys', DeployController::class);
