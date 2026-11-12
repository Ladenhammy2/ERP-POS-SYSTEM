<?php

use Illuminate\Support\Facades\Route;
use Modules\Notifications\Http\Controllers\LogController;
use Modules\Notifications\Http\Controllers\PushTokenController;
use Modules\Notifications\Http\Controllers\SendController;
use Modules\Notifications\Http\Controllers\SettingController;
use Modules\Notifications\Http\Controllers\TemplateController;

/*
 * Notifications module endpoints — notifications/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'notification.permission:' middleware enforces module codes.
 */
Route::prefix('notifications/api')->middleware(['web', 'auth'])->group(function () {

    // Templates — template edits shape every future message (phishing
    // surface), so writes need a fresh password like other console
    // mutations (NTF-08). The 423 retry+modal is handled app-wide.
    Route::get('templates', [TemplateController::class, 'index'])
        ->middleware('notification.permission:notifications.center');
    Route::put('templates/{trigger}', [TemplateController::class, 'update'])
        ->middleware(['notification.permission:notifications.manage', 'password.confirm']);

    // Settings + test email — gateway changes redirect every message
    // AND its credentials; test-email is send-capable. Both confirmed.
    Route::get('settings', [SettingController::class, 'show'])
        ->middleware('notification.permission:notifications.center');
    Route::put('settings', [SettingController::class, 'update'])
        ->middleware(['notification.permission:notifications.manage', 'password.confirm']);
    Route::post('settings/test-email', [SettingController::class, 'testEmail'])
        ->middleware(['notification.permission:notifications.manage', 'password.confirm']);

    // Delivery logs + resend — resend re-fires a stored message.
    Route::get('logs', [LogController::class, 'index'])
        ->middleware('notification.permission:notifications.logs');
    Route::post('logs/{log}/resend', [LogController::class, 'resend'])
        ->middleware(['notification.permission:notifications.manage', 'password.confirm']);

    // Manual send + preview — send is the phishing/spam primitive.
    Route::post('preview', [SendController::class, 'preview'])
        ->middleware('notification.permission:notifications.send');
    Route::post('send', [SendController::class, 'send'])
        ->middleware(['notification.permission:notifications.send', 'password.confirm']);

    // Mobile push — a user registers/removes their own device only.
    Route::post('push-tokens', [PushTokenController::class, 'store'])->middleware('throttle:20,1,push-tokens.');
    Route::delete('push-tokens', [PushTokenController::class, 'destroy'])->middleware('throttle:20,1,push-tokens.');
});
