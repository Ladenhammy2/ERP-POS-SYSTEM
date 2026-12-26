<?php

use Illuminate\Support\Facades\Route;
use Modules\Assets\Http\Controllers\AssetAllocationController;
use Modules\Assets\Http\Controllers\AssetCategoryController;
use Modules\Assets\Http\Controllers\AssetController;
use Modules\Assets\Http\Controllers\AssetMaintenanceController;
use Modules\Assets\Http\Controllers\AssetSettingController;

/*
 * Assets module endpoints — asset/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'asset.permission:' middleware enforces the module's codes.
 */
Route::prefix('asset/api')->middleware(['web', 'auth'])->group(function () {

    Route::get('meta', [AssetController::class, 'meta'])
        ->middleware('asset.permission:asset.view');

    // Assets
    Route::get('assets', [AssetController::class, 'index'])
        ->middleware('asset.permission:asset.view');
    Route::post('assets', [AssetController::class, 'store'])
        ->middleware(['asset.permission:asset.create', 'throttle:upload']);
    Route::put('assets/{asset}', [AssetController::class, 'update'])
        ->middleware(['asset.permission:asset.edit', 'throttle:upload']);
    Route::post('assets/{asset}', [AssetController::class, 'update']) // multipart edit
        ->middleware(['asset.permission:asset.edit', 'throttle:upload']);
    Route::delete('assets/{asset}', [AssetController::class, 'destroy'])
        ->middleware('asset.permission:asset.delete');
    Route::get('assets/{asset}/image', [AssetController::class, 'image'])
        ->middleware('asset.permission:asset.view');
    Route::post('assets/{asset}/allocate', [AssetController::class, 'allocate'])
        ->middleware('asset.permission:asset.allocate');
    Route::post('assets/{asset}/maintenance', [AssetController::class, 'sendToMaintenance'])
        ->middleware('asset.permission:asset.maintenance');

    // Allocations
    Route::get('allocations', [AssetAllocationController::class, 'index'])
        ->middleware('asset.permission:asset.view');
    Route::get('allocations/revoked', [AssetAllocationController::class, 'revoked'])
        ->middleware('asset.permission:asset.view');
    Route::post('allocations/{allocation}/revoke', [AssetAllocationController::class, 'revoke'])
        ->middleware('asset.permission:asset.allocate');

    // Maintenance
    Route::get('maintenances', [AssetMaintenanceController::class, 'index'])
        ->middleware('asset.permission:asset.view,asset.maintenance');
    Route::put('maintenances/{maintenance}', [AssetMaintenanceController::class, 'update'])
        ->middleware(['asset.permission:asset.maintenance', 'throttle:upload']);
    Route::post('maintenances/{maintenance}', [AssetMaintenanceController::class, 'update']) // multipart
        ->middleware(['asset.permission:asset.maintenance', 'throttle:upload']);
    Route::post('maintenances/{maintenance}/complete', [AssetMaintenanceController::class, 'complete'])
        ->middleware('asset.permission:asset.maintenance');
    Route::get('maintenances/{maintenance}/attachment', [AssetMaintenanceController::class, 'attachment'])
        ->middleware('asset.permission:asset.view,asset.maintenance');
    Route::get('maintenances/{maintenance}/signed-attachment', [AssetMaintenanceController::class, 'attachment'])
        ->middleware(['asset.permission:asset.view,asset.maintenance', 'signed'])
        ->name('asset.maintenance.signedAttachment');

    // Categories
    Route::get('categories', [AssetCategoryController::class, 'index'])
        ->middleware('asset.permission:asset.view');
    Route::post('categories', [AssetCategoryController::class, 'store'])
        ->middleware('asset.permission:asset.manage');
    Route::put('categories/{category}', [AssetCategoryController::class, 'update'])
        ->middleware('asset.permission:asset.manage');
    Route::delete('categories/{category}', [AssetCategoryController::class, 'destroy'])
        ->middleware('asset.permission:asset.manage');

    // Settings
    Route::get('settings', [AssetSettingController::class, 'show'])
        ->middleware('asset.permission:asset.manage');
    Route::put('settings', [AssetSettingController::class, 'update'])
        ->middleware('asset.permission:asset.manage');
});
