<?php

use Illuminate\Support\Facades\Route;
use Modules\Repair\Http\Controllers\BrandController;
use Modules\Repair\Http\Controllers\ImeiFlagController;
use Modules\Repair\Http\Controllers\JobSheetController;
use Modules\Repair\Http\Controllers\LookupController;
use Modules\Repair\Http\Controllers\RepairDepositController;
use Modules\Repair\Http\Controllers\RepairInvoiceController;
use Modules\Repair\Http\Controllers\RepairSettingController;

/*
 * Repair module endpoints — repair/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'repair.permission:' middleware enforces module codes.
 */
Route::prefix('repair/api')->middleware(['web', 'auth'])->group(function () {

    // Job sheets
    Route::get('job-sheets', [JobSheetController::class, 'index'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('job-sheets', [JobSheetController::class, 'store'])
        ->middleware('repair.permission:repair.job_sheets.manage');
    Route::get('job-sheets/{jobSheet}', [JobSheetController::class, 'show'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage');
    Route::put('job-sheets/{jobSheet}', [JobSheetController::class, 'update'])
        ->middleware('repair.permission:repair.job_sheets.manage');
    // Archiving a ticket is how an off-book repair vanishes — own code.
    Route::delete('job-sheets/{jobSheet}', [JobSheetController::class, 'destroy'])
        ->middleware('repair.permission:repair.archive_jobs');
    // View-only users can't move jobs. repair.job_sheets.status (technicians)
    // covers in-progress moves; closing/releasing is checked in the service.
    Route::post('job-sheets/{jobSheet}/status', [JobSheetController::class, 'changeStatus'])
        ->middleware('repair.permission:repair.job_sheets.status');
    // POST (never cached/prefetched), dedicated code outside job_sheets.*
    // so intake clerks with manage don't inherit it, throttled per user.
    Route::post('job-sheets/{jobSheet}/reveal-credentials', [JobSheetController::class, 'revealCredentials'])
        ->middleware(['repair.permission:repair.reveal_credentials', 'throttle:10,60,reveal-credentials.']);
    Route::get('job-sheets/{jobSheet}/print', [JobSheetController::class, 'printReceipt'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage');

    // Optional deposits — taking money is a billing act; refunds are segregated.
    Route::get('job-sheets/{jobSheet}/deposits', [RepairDepositController::class, 'index'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage,repair.invoices.manage');
    Route::post('job-sheets/{jobSheet}/deposits', [RepairDepositController::class, 'store'])
        ->middleware('repair.permission:repair.invoices.manage');
    Route::post('deposits/{deposit}/refund', [RepairDepositController::class, 'refund'])
        ->middleware('repair.permission:repair.refund_deposits');

    // Invoices — billing converts a job sheet to a core Sale
    Route::get('invoices', [RepairInvoiceController::class, 'index'])
        ->middleware('repair.permission:repair.invoices.view,repair.invoices.manage');
    Route::post('job-sheets/{jobSheet}/invoice', [RepairInvoiceController::class, 'store'])
        ->middleware('repair.permission:repair.invoices.manage');
    Route::post('invoices/{sale}/payments', [RepairInvoiceController::class, 'collectPayment'])
        ->middleware('repair.permission:repair.invoices.manage');
    Route::post('invoices/{sale}/send-notification', [RepairInvoiceController::class, 'sendNotification'])
        ->middleware('repair.permission:repair.invoices.manage');
    // Module-scoped print — repair viewers must not need core sales.print.
    Route::get('invoices/{sale}/print', [RepairInvoiceController::class, 'printInvoice'])
        ->middleware('repair.permission:repair.invoices.view,repair.invoices.manage');
    // Dedicated code outside the repair.invoices namespace — invoices.manage
    // (billing clerks) must not imply void.
    Route::post('invoices/{sale}/void', [RepairInvoiceController::class, 'void'])
        ->middleware('repair.permission:repair.void_invoices');

    // Brands + models
    Route::get('brands', [BrandController::class, 'index'])
        ->middleware('repair.permission:repair.brands.manage,repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('brands', [BrandController::class, 'store'])
        ->middleware('repair.permission:repair.brands.manage');
    Route::put('brands/{brand}', [BrandController::class, 'update'])
        ->middleware('repair.permission:repair.brands.manage');
    Route::delete('brands/{brand}', [BrandController::class, 'destroy'])
        ->middleware('repair.permission:repair.brands.manage');
    Route::get('models', [BrandController::class, 'allModels'])
        ->middleware('repair.permission:repair.brands.manage,repair.job_sheets.view,repair.job_sheets.manage');
    Route::get('brands/{brand}/models', [BrandController::class, 'models'])
        ->middleware('repair.permission:repair.brands.manage,repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('brands/{brand}/models', [BrandController::class, 'storeModel'])
        ->middleware('repair.permission:repair.brands.manage');
    Route::put('models/{model}', [BrandController::class, 'updateModel'])
        ->middleware('repair.permission:repair.brands.manage');
    Route::delete('models/{model}', [BrandController::class, 'destroyModel'])
        ->middleware('repair.permission:repair.brands.manage');

    // Settings, statuses, checklists
    Route::get('settings', [RepairSettingController::class, 'show'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::put('settings', [RepairSettingController::class, 'update'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::get('statuses', [RepairSettingController::class, 'statuses'])
        ->middleware('repair.permission:repair.settings.manage,repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('statuses', [RepairSettingController::class, 'storeStatus'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::put('statuses/{status}', [RepairSettingController::class, 'updateStatus'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::delete('statuses/{status}', [RepairSettingController::class, 'destroyStatus'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::get('checklists', [RepairSettingController::class, 'checklists'])
        ->middleware('repair.permission:repair.settings.manage,repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('checklists', [RepairSettingController::class, 'storeChecklist'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::put('checklists/{checklist}', [RepairSettingController::class, 'updateChecklist'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::delete('checklists/{checklist}', [RepairSettingController::class, 'destroyChecklist'])
        ->middleware('repair.permission:repair.settings.manage');

    // IMEI/serial blocklist — flagged devices are refused at intake.
    Route::get('imei-flags', [ImeiFlagController::class, 'index'])
        ->middleware('repair.permission:repair.settings.manage,repair.job_sheets.manage');
    Route::post('imei-flags', [ImeiFlagController::class, 'store'])
        ->middleware('repair.permission:repair.settings.manage');
    Route::delete('imei-flags/{imeiFlag}', [ImeiFlagController::class, 'destroy'])
        ->middleware('repair.permission:repair.settings.manage');

    // Intake lookups (module-scoped alternatives to core api/* endpoints)
    Route::get('lookup/customers', [LookupController::class, 'customers'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage');
    Route::post('lookup/customers', [LookupController::class, 'storeCustomer'])
        ->middleware('repair.permission:repair.job_sheets.manage');
    Route::get('lookup/technicians', [LookupController::class, 'technicians'])
        ->middleware('repair.permission:repair.job_sheets.view,repair.job_sheets.manage');
    Route::get('lookup/products', [LookupController::class, 'products'])
        ->middleware('repair.permission:repair.job_sheets.manage,repair.invoices.manage');
});
