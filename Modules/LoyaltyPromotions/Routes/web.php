<?php

use Illuminate\Support\Facades\Route;
use Modules\LoyaltyPromotions\Http\Controllers\LoyaltyAccountController;
use Modules\LoyaltyPromotions\Http\Controllers\LoyaltyPosApiController;
use Modules\LoyaltyPromotions\Http\Controllers\LoyaltyProgramController;
use Modules\LoyaltyPromotions\Http\Controllers\LoyaltyReportController;
use Modules\LoyaltyPromotions\Http\Controllers\PromoCodeController;
use Modules\LoyaltyPromotions\Http\Controllers\PromotionController;

Route::middleware(['web', 'auth'])->prefix('loyalty/api')->group(function () {
    // POS Terminal Endpoints (Gated on loyalty.view or sales.create)
    Route::middleware('loyalty.permission:loyalty.view,loyalty.manage,sales.create')->group(function () {
        Route::get('pos/sync', [LoyaltyPosApiController::class, 'sync']);
        Route::get('pos/lookup-customer', [LoyaltyPosApiController::class, 'lookupCustomer']);
        Route::post('pos/validate-code', [LoyaltyPosApiController::class, 'validateCode']);
    });

    // Promotions CRUD
    Route::middleware('loyalty.permission:loyalty.view,loyalty.manage')->group(function () {
        Route::get('promotions', [PromotionController::class, 'index']);
        Route::get('promotions/{promotion}', [PromotionController::class, 'show']);
        Route::post('promotions/simulate', [PromotionController::class, 'simulate']);

        Route::post('promotions', [PromotionController::class, 'store'])->middleware('loyalty.permission:loyalty.manage');
        Route::put('promotions/{promotion}', [PromotionController::class, 'update'])->middleware('loyalty.permission:loyalty.manage');
        Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])->middleware('loyalty.permission:loyalty.manage');

        // Promo Codes
        Route::get('promo-codes', [PromoCodeController::class, 'index']);
        Route::post('promo-codes', [PromoCodeController::class, 'store'])->middleware('loyalty.permission:loyalty.manage');
        Route::put('promo-codes/{promoCode}', [PromoCodeController::class, 'update'])->middleware('loyalty.permission:loyalty.manage');
        Route::delete('promo-codes/{promoCode}', [PromoCodeController::class, 'destroy'])->middleware('loyalty.permission:loyalty.manage');
        Route::get('promo-codes/export', [PromoCodeController::class, 'export'])->middleware('loyalty.permission:loyalty.export,loyalty.manage');

        // Loyalty Program & Tiers
        Route::get('program', [LoyaltyProgramController::class, 'show']);
        Route::put('program', [LoyaltyProgramController::class, 'update'])->middleware('loyalty.permission:loyalty.manage');
        Route::post('tiers', [LoyaltyProgramController::class, 'storeTier'])->middleware('loyalty.permission:loyalty.manage');
        Route::put('tiers/{tier}', [LoyaltyProgramController::class, 'updateTier'])->middleware('loyalty.permission:loyalty.manage');
        Route::delete('tiers/{tier}', [LoyaltyProgramController::class, 'destroyTier'])->middleware('loyalty.permission:loyalty.manage');

        // Customer Accounts
        Route::get('accounts', [LoyaltyAccountController::class, 'index']);
        Route::get('accounts/{customerId}', [LoyaltyAccountController::class, 'show']);
        Route::post('accounts/{customerId}/adjust', [LoyaltyAccountController::class, 'adjust'])->middleware('loyalty.permission:loyalty.adjust,loyalty.manage');

        // Reports & Audits
        Route::get('reports/overview', [LoyaltyReportController::class, 'overview']);
        Route::get('reports/audits', [LoyaltyReportController::class, 'audits']);
        Route::post('reports/audits/{audit}/resolve', [LoyaltyReportController::class, 'resolveAudit'])->middleware('loyalty.permission:loyalty.manage');
    });
});
