<?php

use Illuminate\Support\Facades\Route;
use Modules\Superadmin\Http\Controllers\AffiliateController;
use Modules\Superadmin\Http\Controllers\BusinessController;
use Modules\Superadmin\Http\Controllers\CommunicatorController;
use Modules\Superadmin\Http\Controllers\CouponController;
use Modules\Superadmin\Http\Controllers\DashboardController;
use Modules\Superadmin\Http\Controllers\ImpersonationController;
use Modules\Superadmin\Http\Controllers\MySubscriptionController;
use Modules\Superadmin\Http\Controllers\PackageController;
use Modules\Superadmin\Http\Controllers\RegistrationController;
use Modules\Superadmin\Http\Controllers\SettingController;
use Modules\Superadmin\Http\Controllers\SubscriptionController;

/*
 * Superadmin module endpoints — superadmin/api/* prefix so the global
 * CheckPermission ROUTE_MAP (which fail-closes unmapped api/* paths)
 * never sees them. Console routes are gated by the `superadmin`
 * middleware (is_superadmin flag); tenant subscription routes by
 * `superadmin.permission:subscription.view`.
 */
Route::prefix('superadmin/api')->middleware(['web'])->group(function () {

    // Public: self-registration + the package list shown on the register page
    Route::post('register', [RegistrationController::class, 'register'])
        ->middleware('throttle:10,1,register.');
    // Public reads for the register page — per-IP ceiling against scraping.
    Route::get('register/options', [RegistrationController::class, 'options'])
        ->middleware('throttle:60,1,public-catalog.');
    Route::get('packages/public', [PackageController::class, 'publicIndex'])
        ->middleware('throttle:60,1,public-catalog.');

    Route::middleware('auth')->group(function () {

        // Tenant-facing — own subscription, checkout, payment proof, coupon
        Route::get('my/subscription', [MySubscriptionController::class, 'show'])
            ->middleware('superadmin.permission:subscription.view');
        Route::post('my/checkout', [MySubscriptionController::class, 'checkout'])
            ->middleware('superadmin.permission:subscription.view');
        Route::post('my/payments/{payment}/proof', [MySubscriptionController::class, 'uploadProof'])
            ->middleware('superadmin.permission:subscription.view');
        Route::get('my/payments/{payment}/proof', [MySubscriptionController::class, 'proof'])
            ->middleware('superadmin.permission:subscription.view');
        Route::post('coupons/apply', [CouponController::class, 'apply'])
            ->middleware('superadmin.permission:subscription.view');

        // End impersonation — reachable by the impersonated session itself
        Route::post('impersonation/leave', [ImpersonationController::class, 'leave']);

        // Platform-owner console — is_superadmin only
        Route::middleware('superadmin')->group(function () {
            Route::get('dashboard', [DashboardController::class, 'index']);

            Route::get('packages', [PackageController::class, 'index']);
            Route::post('packages', [PackageController::class, 'store']);
            Route::put('packages/{package}', [PackageController::class, 'update']);
            Route::delete('packages/{package}', [PackageController::class, 'destroy']);

            Route::get('businesses', [BusinessController::class, 'index']);
            Route::post('businesses/{company}/suspend', [BusinessController::class, 'suspend']);
            Route::post('businesses/{company}/activate', [BusinessController::class, 'activate']);
            Route::post('businesses/{company}/impersonate', [BusinessController::class, 'impersonate']);

            Route::get('subscriptions', [SubscriptionController::class, 'index']);
            Route::get('payments', [SubscriptionController::class, 'payments']);
            Route::get('payments/{payment}/proof', [SubscriptionController::class, 'proof']);
            Route::post('payments/{payment}/approve', [SubscriptionController::class, 'approve']);
            Route::post('payments/{payment}/reject', [SubscriptionController::class, 'reject']);

            Route::get('settings', [SettingController::class, 'show']);
            Route::put('settings', [SettingController::class, 'update']);

            Route::get('coupons', [CouponController::class, 'index']);
            Route::post('coupons', [CouponController::class, 'store']);
            Route::put('coupons/{coupon}', [CouponController::class, 'update']);
            Route::delete('coupons/{coupon}', [CouponController::class, 'destroy']);

            Route::get('affiliates', [AffiliateController::class, 'index']);
            Route::post('affiliates', [AffiliateController::class, 'store']);
            Route::put('affiliates/{affiliate}', [AffiliateController::class, 'update']);
            Route::post('commissions/{commission}/pay', [AffiliateController::class, 'markPaid']);

            Route::post('communicator/send', [CommunicatorController::class, 'send']);
        });
    });
});
