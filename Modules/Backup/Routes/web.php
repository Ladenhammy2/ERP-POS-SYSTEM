<?php

use Illuminate\Support\Facades\Route;
use Modules\Backup\Http\Controllers\BackupController;

/*
 * Backup module endpoints — backup/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'backup.permission:' middleware enforces the module's codes.
 */
Route::prefix('backup/api')->middleware(['web', 'auth'])->group(function () {

    Route::get('backups', [BackupController::class, 'index'])
        ->middleware('backup.permission:backup.view');
    Route::post('backups/run', [BackupController::class, 'run'])
        ->middleware('backup.permission:backup.manage');
    Route::get('backups/{filename}/download', [BackupController::class, 'download'])
        ->middleware('backup.permission:backup.download,backup.manage')
        ->middleware('throttle:10,60,backup-download.');
    Route::post('backups/{filename}/verify', [BackupController::class, 'verify'])
        ->middleware('backup.permission:backup.manage');
    Route::delete('backups/{filename}', [BackupController::class, 'destroy'])
        ->middleware('backup.permission:backup.manage');

    Route::get('settings', [BackupController::class, 'settingsShow'])
        ->middleware('backup.permission:backup.view');
    Route::put('settings', [BackupController::class, 'settingsUpdate'])
        ->middleware('backup.permission:backup.manage');
    Route::get('status', [BackupController::class, 'status'])
        ->middleware('backup.permission:backup.view');
});
