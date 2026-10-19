<?php

use Illuminate\Support\Facades\Route;
use Modules\SystemMonitor\Http\Controllers\ActivityController;
use Modules\SystemMonitor\Http\Controllers\AlertsController;
use Modules\SystemMonitor\Http\Controllers\BlockedIpsController;
use Modules\SystemMonitor\Http\Controllers\MetricsController;
use Modules\SystemMonitor\Http\Controllers\OverviewController;
use Modules\SystemMonitor\Http\Controllers\PresenceController;
use Modules\SystemMonitor\Http\Controllers\PulseController;
use Modules\SystemMonitor\Http\Controllers\SecurityController;
use Modules\SystemMonitor\Http\Controllers\TerminalsController;

/*
 * System Monitor endpoints — system-monitor/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'system_monitor.permission:' middleware enforces module codes.
 */
Route::prefix('system-monitor/api')->middleware(['web', 'auth'])->group(function () {

    // Presence heartbeat — every authenticated user reports their own page;
    // deliberately permission-free so monitored users need no grant.
    // Numeric throttles share ONE bucket per user (sha1(user_id) — the
    // route isn't in the key), so every route declares a prefix to keep
    // its counter isolated.
    Route::post('pulse', [PulseController::class, 'store'])->middleware('throttle:20,1,pulse.');

    Route::get('overview', [OverviewController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');

    Route::get('presence', [PresenceController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');
    Route::delete('presence/{presence}', [PresenceController::class, 'destroy'])
        ->middleware('system_monitor.permission:system_monitor.manage');

    Route::get('terminals', [TerminalsController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');

    Route::get('activity', [ActivityController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');

    Route::get('alerts', [AlertsController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');
    Route::post('alerts/{alert}/acknowledge', [AlertsController::class, 'acknowledge'])
        ->middleware('system_monitor.permission:system_monitor.manage');
    Route::post('alerts/{alert}/resolve', [AlertsController::class, 'resolve'])
        ->middleware('system_monitor.permission:system_monitor.manage');

    Route::get('security', [SecurityController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');

    Route::get('blocked-ips', [BlockedIpsController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');
    Route::post('blocked-ips', [BlockedIpsController::class, 'store'])
        ->middleware('system_monitor.permission:system_monitor.manage');
    Route::delete('blocked-ips/{blockedIp}', [BlockedIpsController::class, 'destroy'])
        ->middleware('system_monitor.permission:system_monitor.manage');

    Route::get('metrics', [MetricsController::class, 'index'])
        ->middleware('system_monitor.permission:system_monitor.view');
});
