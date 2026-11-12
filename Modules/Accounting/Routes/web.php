<?php

use Illuminate\Support\Facades\Route;
use Modules\Accounting\Http\Controllers\AccountController;
use Modules\Accounting\Http\Controllers\AccountMappingController;
use Modules\Accounting\Http\Controllers\AccountSubTypeController;
use Modules\Accounting\Http\Controllers\AccPeriodController;
use Modules\Accounting\Http\Controllers\AccountingIntegrityController;
use Modules\Accounting\Http\Controllers\AgeingReportController;
use Modules\Accounting\Http\Controllers\JournalController;
use Modules\Accounting\Http\Controllers\PaymentAccountController;
use Modules\Accounting\Http\Controllers\ReconciliationController;
use Modules\Accounting\Http\Controllers\ReportController;use Modules\Accounting\Http\Controllers\TransferController;

/*
 * Accounting module endpoints — accounting/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'accounting.permission:' middleware enforces the same codes
 * the core ROUTE_MAP used to.
 */
Route::prefix('accounting/api')->middleware(['web', 'auth'])->group(function () {

    // Chart of Accounts
    Route::get('accounts', [AccountController::class, 'index'])
        ->middleware('accounting.permission:accounting.view');
    Route::post('accounts', [AccountController::class, 'store'])
        ->middleware('accounting.permission:accounts.manage');
    Route::put('accounts/{account}', [AccountController::class, 'update'])
        ->middleware('accounting.permission:accounts.manage');
    Route::delete('accounts/{account}', [AccountController::class, 'destroy'])
        ->middleware('accounting.permission:accounts.manage');

    Route::get('account-sub-types', [AccountSubTypeController::class, 'index'])
        ->middleware('accounting.permission:accounting.view');
    Route::post('account-sub-types', [AccountSubTypeController::class, 'store'])
        ->middleware('accounting.permission:accounts.manage');
    Route::put('account-sub-types/{accountSubType}', [AccountSubTypeController::class, 'update'])
        ->middleware('accounting.permission:accounts.manage');
    Route::delete('account-sub-types/{accountSubType}', [AccountSubTypeController::class, 'destroy'])
        ->middleware('accounting.permission:accounts.manage');

    // Journals
    Route::get('journals/accounts', [JournalController::class, 'accounts'])
        ->middleware('accounting.permission:accounting.view');
    Route::post('journals/opening-balances', [JournalController::class, 'openingBalances'])
        ->middleware('accounting.permission:accounts.manage');
    Route::post('journals/{journal}/void', [JournalController::class, 'void'])
        ->middleware('accounting.permission:journals.void');
    Route::post('journals/{journal}/approve', [JournalController::class, 'approve'])
        ->middleware('accounting.permission:journals.approve');
    Route::delete('journals/{journal}', [JournalController::class, 'destroy'])
        ->middleware('accounting.permission:journals.create');
    Route::get('journals', [JournalController::class, 'index'])
        ->middleware('accounting.permission:journals.view');
    Route::post('journals', [JournalController::class, 'store'])
        ->middleware('accounting.permission:journals.create');
    Route::get('journals/{journal}', [JournalController::class, 'show'])
        ->middleware('accounting.permission:journals.view');

    // Transfers, mappings, periods
    Route::post('account-transfers', [TransferController::class, 'store'])
        ->middleware('accounting.permission:journals.create');
    Route::get('account-mappings', [AccountMappingController::class, 'index'])
        ->middleware('accounting.permission:accounting.mappings');
    Route::put('account-mappings', [AccountMappingController::class, 'update'])
        ->middleware('accounting.permission:accounting.mappings');
    Route::get('accounting-periods', [AccPeriodController::class, 'index'])
        ->middleware('accounting.permission:accounting.manage');
    Route::post('accounting-periods/close', [AccPeriodController::class, 'close'])
        ->middleware('accounting.permission:accounting.manage');
    Route::post('accounting-periods/reopen', [AccPeriodController::class, 'reopen'])
        ->middleware('accounting.permission:accounting.manage');

    // Reports
    Route::get('accounting/reports/trial-balance', [ReportController::class, 'trialBalance'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/profit-loss', [ReportController::class, 'profitLoss'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/balance-sheet', [ReportController::class, 'balanceSheet'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/ledger', [ReportController::class, 'ledger'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/ageing-receivable', [AgeingReportController::class, 'receivable'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/ageing-payable', [AgeingReportController::class, 'payable'])
        ->middleware('accounting.permission:accounting.reports');
    Route::get('accounting/reports/cash-flow', [ReportController::class, 'cashFlow'])
        ->middleware('accounting.permission:accounting.reports');

    // Payment accounts
    Route::get('payment-accounts', [PaymentAccountController::class, 'index'])
        ->middleware('accounting.permission:accounting.view');
    Route::get('payment-accounts/method-defaults', [PaymentAccountController::class, 'methodDefaults'])
        ->middleware('accounting.permission:accounting.view');
    Route::get('payment-accounts/unlinked', [PaymentAccountController::class, 'unlinked'])
        ->middleware('accounting.permission:accounting.view');
    Route::patch('payment-accounts/link', [PaymentAccountController::class, 'link'])
        ->middleware('accounting.permission:payments.manage');
    Route::post('payment-accounts/link-suspense', [PaymentAccountController::class, 'linkSuspense'])
        ->middleware('accounting.permission:payments.manage');
    Route::post('payment-accounts/deposit', [PaymentAccountController::class, 'deposit'])
        ->middleware('accounting.permission:payments.manage');
    Route::post('payment-accounts/withdraw', [PaymentAccountController::class, 'withdraw'])
        ->middleware('accounting.permission:payments.manage');

    // Statement reconciliation
    Route::get('reconciliations', [ReconciliationController::class, 'index'])
        ->middleware('accounting.permission:journals.view');
    Route::post('reconciliations', [ReconciliationController::class, 'store'])
        ->middleware('accounting.permission:journals.create');
    Route::get('reconciliations/{statement}', [ReconciliationController::class, 'show'])
        ->middleware('accounting.permission:journals.view');
    Route::post('reconciliations/{statement}/lines', [ReconciliationController::class, 'importLines'])
        ->middleware('accounting.permission:journals.create');
    Route::delete('reconciliations/{statement}/lines/{line}', [ReconciliationController::class, 'destroyLine'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/lines/{line}/write-off', [ReconciliationController::class, 'writeOff'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/lines/{line}/unbook', [ReconciliationController::class, 'unbook'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/auto-match', [ReconciliationController::class, 'autoMatch'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/match', [ReconciliationController::class, 'match'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/unmatch', [ReconciliationController::class, 'unmatch'])
        ->middleware('accounting.permission:journals.create');
    Route::post('reconciliations/{statement}/confirm', [ReconciliationController::class, 'confirm'])
        ->middleware('accounting.permission:journals.create');
    Route::delete('reconciliations/{statement}', [ReconciliationController::class, 'destroy'])
        ->middleware('accounting.permission:journals.create');

    // Integrity monitor
    Route::get('accounting/integrity/unposted', [AccountingIntegrityController::class, 'unposted'])
        ->middleware('accounting.permission:accounting.reports');
    Route::post('accounting/integrity/repost', [AccountingIntegrityController::class, 'repost'])
        ->middleware('accounting.permission:journals.create');
});
