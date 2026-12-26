<?php

use Illuminate\Support\Facades\Route;
use Modules\Superadmin\Http\Controllers\AffiliateController;
use Modules\Superadmin\Http\Controllers\BusinessController;
use Modules\Superadmin\Http\Controllers\CommunicatorController;
use Modules\Superadmin\Http\Controllers\ContactController;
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

    // Public: self-registration + the package list shown on the register page.
    // send-code/verify-code mint the single-use verification_token that
    // register() requires — proof-of-inbox before provisioning.
    Route::post('register', [RegistrationController::class, 'register'])
        ->middleware(['throttle:10,1,register.', 'throttle:upload']);
    Route::post('register/send-code', [RegistrationController::class, 'sendCode'])
        ->middleware('throttle:10,1,register-code.');
    Route::post('register/verify-code', [RegistrationController::class, 'verifyCode'])
        ->middleware('throttle:30,1,register-verify.');
    // Public reads for the register page — per-IP ceiling against scraping.
    Route::get('register/options', [RegistrationController::class, 'options'])
        ->middleware('throttle:60,1,public-catalog.');
    // Email verification — the signed MAC + sha1(email) hash are the
    // proof; no auth needed since the link itself is the credential.
    Route::get('verify-email/{user}/{hash}', [\Modules\Superadmin\Http\Controllers\EmailVerificationController::class, 'verify'])
        ->middleware('signed')
        ->name('sa.verify-email');
    // Hop 2 — the emailed link redirects here via the SPA; POST-only so
    // prefetching scanners can never activate an account.
    Route::post('verify-email/confirm/{user}/{hash}', [\Modules\Superadmin\Http\Controllers\EmailVerificationController::class, 'confirm'])
        ->middleware('signed')
        ->name('sa.verify-email-confirm');
    // Public resend — unverified owners get no session at login, so the
    // authenticated resend is unreachable for them. Non-enumerating
    // response; per-IP throttle + shared per-user limiter inside.
    Route::post('email/resend', [\Modules\Superadmin\Http\Controllers\EmailVerificationController::class, 'resendPublic'])
        ->middleware('throttle:5,1,resend-verify.');
    Route::get('packages/public', [PackageController::class, 'publicIndex'])
        ->middleware('throttle:60,1,public-catalog.');
    // Public landing-page contact — support details are a cheap read,
    // the send endpoint gets a tight per-IP limit since it fans out
    // to real mail.
    Route::get('contact-info', [ContactController::class, 'info'])
        ->middleware('throttle:60,1,public-catalog.');
    Route::post('contact', [ContactController::class, 'send'])
        ->middleware('throttle:5,1,contact.');

    Route::middleware('auth')->group(function () {

        // Tenant-facing — own subscription, checkout, payment proof, coupon
        Route::get('my/subscription', [MySubscriptionController::class, 'show'])
            ->middleware('superadmin.permission:subscription.view');
        Route::post('my/checkout', [MySubscriptionController::class, 'checkout'])
            ->middleware(['superadmin.permission:subscription.view', 'throttle:upload']);
        Route::post('my/payments/{payment}/proof', [MySubscriptionController::class, 'uploadProof'])
            ->middleware(['superadmin.permission:subscription.view', 'throttle:upload']);
        Route::get('my/payments/{payment}/proof', [MySubscriptionController::class, 'proof'])
            ->middleware('superadmin.permission:subscription.view');
        Route::get('my/payments/{payment}/signed-proof', [MySubscriptionController::class, 'proof'])
            ->middleware(['superadmin.permission:subscription.view', 'signed'])
            ->name('my.subscription.signedProof');
        Route::post('coupons/apply', [CouponController::class, 'apply'])
            ->middleware('superadmin.permission:subscription.view');

        // End impersonation — reachable by the impersonated session itself
        Route::post('impersonation/leave', [ImpersonationController::class, 'leave']);

        // Resend verification — needs the session so only the account
        // owner can request a re-mail; per-user rate limit inside.
        Route::post('email/resend-verification', [\Modules\Superadmin\Http\Controllers\EmailVerificationController::class, 'resend'])
            ->middleware('throttle:5,1');

        // Platform-owner console — is_superadmin only.
        // SA-05: every WRITE additionally requires `password.confirm` —
        // a fresh auth.password_confirmed_at marker (default 5-minute
        // window, AUTH_PASSWORD_TIMEOUT). The SPA's axios interceptor
        // answers the 423 with the re-auth modal and retries. Reads stay
        // confirm-free so the console still browses normally.
        Route::middleware('superadmin')->group(function () {
            Route::get('dashboard', [DashboardController::class, 'index']);

            Route::get('packages', [PackageController::class, 'index']);
            Route::post('packages', [PackageController::class, 'store'])->middleware('password.confirm');
            Route::put('packages/{package}', [PackageController::class, 'update'])->middleware('password.confirm');
            Route::delete('packages/{package}', [PackageController::class, 'destroy'])->middleware('password.confirm');

            Route::get('businesses', [BusinessController::class, 'index']);
            Route::post('businesses/{company}/suspend', [BusinessController::class, 'suspend'])->middleware('password.confirm');
            Route::post('businesses/{company}/activate', [BusinessController::class, 'activate'])->middleware('password.confirm');
            Route::post('businesses/{company}/impersonate', [BusinessController::class, 'impersonate'])->middleware('password.confirm');
            Route::post('businesses/{company}/assign-package', [BusinessController::class, 'assignPackage'])->middleware('password.confirm');

            Route::get('subscriptions', [SubscriptionController::class, 'index']);
            Route::get('payments', [SubscriptionController::class, 'payments']);
            Route::get('payments/{payment}/proof', [SubscriptionController::class, 'proof']);
            Route::get('payments/{payment}/signed-proof', [SubscriptionController::class, 'proof'])
                ->middleware('signed')->name('payments.signedProof');
            Route::post('payments/{payment}/approve', [SubscriptionController::class, 'approve'])->middleware('password.confirm');
            Route::post('payments/{payment}/reject', [SubscriptionController::class, 'reject'])->middleware('password.confirm');

            Route::get('settings', [SettingController::class, 'show']);
            Route::put('settings', [SettingController::class, 'update'])->middleware('password.confirm');

            Route::get('coupons', [CouponController::class, 'index']);
            Route::post('coupons', [CouponController::class, 'store'])->middleware('password.confirm');
            Route::put('coupons/{coupon}', [CouponController::class, 'update'])->middleware('password.confirm');
            Route::delete('coupons/{coupon}', [CouponController::class, 'destroy'])->middleware('password.confirm');

            Route::get('affiliates', [AffiliateController::class, 'index']);
            Route::post('affiliates', [AffiliateController::class, 'store'])->middleware('password.confirm');
            Route::put('affiliates/{affiliate}', [AffiliateController::class, 'update'])->middleware('password.confirm');
            Route::post('commissions/{commission}/pay', [AffiliateController::class, 'markPaid'])->middleware('password.confirm');

            // SA-09 — mass-mail is also a spam-relay primitive: bound the
            // dispatch rate per operator, not just the password window.
            Route::post('communicator/send', [CommunicatorController::class, 'send'])
                ->middleware(['password.confirm', 'throttle:10,1,communicator-send.']);
        });
    });
});
