<?php

use Illuminate\Support\Facades\Route;
use Modules\Labels\Http\Controllers\LabelDataController;
use Modules\Labels\Http\Controllers\LabelSettingController;

/*
 * Labels module endpoints — labels/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'label.permission:' middleware enforces the module's codes.
 */
Route::prefix('labels/api')->middleware(['web', 'auth'])->group(function () {

    Route::get('settings', [LabelSettingController::class, 'index'])
        ->middleware('label.permission:label.view');
    Route::post('settings', [LabelSettingController::class, 'store'])
        ->middleware('label.permission:label.manage');
    Route::put('settings/{labelSetting}', [LabelSettingController::class, 'update'])
        ->middleware('label.permission:label.manage');
    Route::delete('settings/{labelSetting}', [LabelSettingController::class, 'destroy'])
        ->middleware('label.permission:label.manage');
    Route::post('settings/{labelSetting}/default', [LabelSettingController::class, 'setDefault'])
        ->middleware('label.permission:label.manage');

    Route::get('meta', [LabelDataController::class, 'meta'])
        ->middleware('label.permission:label.view');
    Route::get('products/search', [LabelDataController::class, 'productsSearch'])
        ->middleware('label.permission:label.view');
    Route::get('purchases/search', [LabelDataController::class, 'purchasesSearch'])
        ->middleware('label.permission:label.view');
    Route::get('purchases/{purchaseOrder}/items', [LabelDataController::class, 'purchaseItems'])
        ->middleware('label.permission:label.view');
    Route::get('grns/{grn}/items', [LabelDataController::class, 'grnItems'])
        ->middleware('label.permission:label.view');
});
