<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CoopController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\IntegrationV2Controller;
use App\Http\Controllers\Api\LightingController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\SensorController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\UserController;
use App\Http\Middleware\LoadStagingProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [ProfileController::class, 'show']);
        Route::get('profile', [ProfileController::class, 'show']);
        Route::put('profile', [ProfileController::class, 'update']);
        Route::put('profile/password', [ProfileController::class, 'password']);
        Route::middleware('admin')->group(function () {
            Route::apiResource('users', UserController::class)->only(['index', 'store', 'show', 'update']);
            Route::patch('users/{user}/status', [UserController::class, 'status']);
            Route::post('coops', [CoopController::class, 'store']);
            Route::put('coops/{coop}', [CoopController::class, 'update']);
            Route::put('coops/{coop}/users', [CoopController::class, 'assignUsers']);
            Route::post('coops/{coop}/devices', [DeviceController::class, 'store']);
            Route::put('devices/{device}', [DeviceController::class, 'update']);
        });
        Route::get('coops', [CoopController::class, 'index']);
        Route::get('coops/{coop}', [CoopController::class, 'show']);
        Route::get('coops/{coop}/devices', [DeviceController::class, 'index']);
        Route::get('devices/{device}', [DeviceController::class, 'show']);
        Route::get('coops/{coop}/sensors/latest', [SensorController::class, 'latest']);
        Route::get('coops/{coop}/sensors/indoor', [SensorController::class, 'indoor']);
        Route::get('coops/{coop}/sensors/history', [SensorController::class, 'history']);
        Route::get('coops/{coop}/sensors/chart', [SensorController::class, 'chart']);
        Route::get('coops/{coop}/sensors/export', [SensorController::class, 'export']);
        Route::get('coops/{coop}/settings', [SettingsController::class, 'show']);
        Route::put('coops/{coop}/settings', [SettingsController::class, 'update']);
        Route::get('coops/{coop}/lighting', [LightingController::class, 'show']);
        Route::put('coops/{coop}/lighting/settings', [LightingController::class, 'update']);
        Route::post('coops/{coop}/lighting/commands', [LightingController::class, 'command']);
        Route::get('coops/{coop}/integration/deliveries', [IntegrationController::class, 'delivery']);
        Route::get('coops/{coop}/integration/monitoring', [IntegrationController::class, 'monitoring']);
        Route::post('coops/{coop}/actuator/commands', [IntegrationController::class, 'command']);
        Route::get('coops/{coop}/integration/v2/configuration', [IntegrationV2Controller::class, 'configuration'])->middleware(LoadStagingProfile::class);
        Route::put('coops/{coop}/integration/v2/configuration', [IntegrationV2Controller::class, 'update'])->middleware(LoadStagingProfile::class);
        Route::post('coops/{coop}/integration/v2/light/commands', [IntegrationV2Controller::class, 'command'])->middleware(LoadStagingProfile::class);
        Route::get('coops/{coop}/integration/v2/monitoring', [IntegrationV2Controller::class, 'monitoring'])->middleware(LoadStagingProfile::class);
        Route::get('coops/{coop}/integration/v2/deliveries', [IntegrationV2Controller::class, 'deliveries'])->middleware(LoadStagingProfile::class);
        Route::get('coops/{coop}/integration/v2/notifications', [IntegrationV2Controller::class, 'notifications'])->middleware(LoadStagingProfile::class);
        Route::post('push/tokens', [PushTokenController::class, 'store']);
        Route::delete('push/tokens/{token}', [PushTokenController::class, 'destroy']);
        Route::get('push/deliveries', [PushTokenController::class, 'deliveries']);
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::patch('notifications/read-all', [NotificationController::class, 'readAll']);
        Route::patch('notifications/{notification}/read', [NotificationController::class, 'read']);
        Route::get('coops/{coop}/events', [EventController::class, 'index']);
    });
});
