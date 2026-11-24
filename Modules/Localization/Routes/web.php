<?php

use Illuminate\Support\Facades\Route;
use Modules\Localization\Http\Controllers\LocaleController;

/*
 * Localization endpoints — lang/api/* prefix.
 * The global CheckPermission ROUTE_MAP only inspects api/* paths, so
 * these never hit its fail-closed map; 'localization.enabled' applies
 * the per-company package gate instead. Dictionary reads are public —
 * the strings are what a user sees on the login page anyway.
 */
Route::prefix('lang/api')->middleware(['web', 'localization.enabled'])->group(function () {
    Route::get('locales', [LocaleController::class, 'locales']);
    Route::get('dictionary/{locale}', [LocaleController::class, 'dictionary']);
    Route::post('guest-locale', [LocaleController::class, 'guestLocale']);

    // Public read — a guest resolves to session/default the same way an
    // authed user resolves to their saved preference. Returning 200 for
    // guests also keeps this off the session-recovery interceptor's 401
    // path. The response carries `authenticated` so the SPA knows which
    // write endpoint applies.
    Route::get('locale', [LocaleController::class, 'show']);

    Route::middleware('auth')->group(function () {
        Route::post('locale', [LocaleController::class, 'update']);
    });
});
