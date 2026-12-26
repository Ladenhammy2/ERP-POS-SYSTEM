<?php

use Illuminate\Support\Facades\Route;
use Modules\Crm\Http\Controllers\CampaignController;
use Modules\Crm\Http\Controllers\ContactController;
use Modules\Crm\Http\Controllers\ContactLoginController;
use Modules\Crm\Http\Controllers\DashboardController;
use Modules\Crm\Http\Controllers\FollowupCategoryController;
use Modules\Crm\Http\Controllers\FollowupController;
use Modules\Crm\Http\Controllers\LifeStageController;
use Modules\Crm\Http\Controllers\PortalAuthController;
use Modules\Crm\Http\Controllers\PortalController;
use Modules\Crm\Http\Controllers\ProposalController;
use Modules\Crm\Http\Controllers\ProposalTemplateController;
use Modules\Crm\Http\Controllers\ReportController;
use Modules\Crm\Http\Controllers\SettingsController;
use Modules\Crm\Http\Controllers\SourceController;

/*
 * CRM module endpoints — crm/api/* prefix.
 * The global CheckPermission middleware only inspects api/* paths, so
 * per-route 'crm.permission:' middleware enforces the module's codes.
 */
Route::prefix('crm/api')->middleware(['web', 'auth'])->group(function () {

    // Dashboard / pipeline stats
    Route::get('dashboard', [DashboardController::class, 'index'])
        ->middleware('crm.permission:crm.view');

    // Contacts (leads & customers)
    Route::get('contacts', [ContactController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('contacts', [ContactController::class, 'store'])
        ->middleware('crm.permission:crm.leads.manage');
    // Static segment before the {contact} binding.
    Route::get('contacts/meta', [ContactController::class, 'meta'])
        ->middleware('crm.permission:crm.view');
    Route::get('contacts/{contact}', [ContactController::class, 'show'])
        ->middleware('crm.permission:crm.view');
    Route::put('contacts/{contact}', [ContactController::class, 'update'])
        ->middleware('crm.permission:crm.leads.manage');
    Route::delete('contacts/{contact}', [ContactController::class, 'destroy'])
        ->middleware('crm.permission:crm.leads.manage');
    Route::post('contacts/{contact}/convert', [ContactController::class, 'convert'])
        ->middleware('crm.permission:crm.leads.manage');
    Route::post('contacts/{contact}/assign', [ContactController::class, 'assign'])
        ->middleware('crm.permission:crm.leads.manage');

    // Follow-ups
    Route::get('followups', [FollowupController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('followups', [FollowupController::class, 'store'])
        ->middleware('crm.permission:crm.followups.manage');
    Route::put('followups/{followup}', [FollowupController::class, 'update'])
        ->middleware('crm.permission:crm.followups.manage');
    Route::put('followups/{followup}/status', [FollowupController::class, 'updateStatus'])
        ->middleware('crm.permission:crm.followups.manage');
    Route::delete('followups/{followup}', [FollowupController::class, 'destroy'])
        ->middleware('crm.permission:crm.followups.manage');

    // Proposal templates & proposals
    Route::get('proposal-templates', [ProposalTemplateController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('proposal-templates', [ProposalTemplateController::class, 'store'])
        ->middleware('crm.permission:crm.proposals.manage');
    // Static segment before the {proposalTemplate} binding.
    Route::post('proposal-templates/render', [ProposalTemplateController::class, 'render'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::put('proposal-templates/{proposalTemplate}', [ProposalTemplateController::class, 'update'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::delete('proposal-templates/{proposalTemplate}', [ProposalTemplateController::class, 'destroy'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::post('proposal-templates/upload', [ProposalTemplateController::class, 'uploadAttachment'])
        ->middleware(['crm.permission:crm.proposals.manage', 'throttle:upload']);
    Route::get('proposal-attachments/download', [ProposalTemplateController::class, 'downloadAttachment'])
        ->middleware('crm.permission:crm.view');
    Route::get('proposal-attachments/signed-download', [ProposalTemplateController::class, 'downloadAttachment'])
        ->middleware(['crm.permission:crm.view', 'signed'])
        ->name('crm.proposals.attachments.signedDownload');

    Route::get('proposals', [ProposalController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('proposals', [ProposalController::class, 'store'])
        ->middleware('crm.permission:crm.proposals.manage');
    // Static segment before the {proposal} binding.
    Route::post('proposals/send', [ProposalController::class, 'createAndSend'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::get('proposals/{proposal}', [ProposalController::class, 'show'])
        ->middleware('crm.permission:crm.view');
    Route::put('proposals/{proposal}', [ProposalController::class, 'update'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::delete('proposals/{proposal}', [ProposalController::class, 'destroy'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::put('proposals/{proposal}/status', [ProposalController::class, 'updateStatus'])
        ->middleware('crm.permission:crm.proposals.manage');
    Route::get('proposals/{proposal}/pdf', [ProposalController::class, 'pdf'])
        ->middleware('crm.permission:crm.view');
    Route::post('proposals/{proposal}/send', [ProposalController::class, 'send'])
        ->middleware('crm.permission:crm.proposals.manage');

    // Campaigns
    Route::get('campaigns', [CampaignController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('campaigns', [CampaignController::class, 'store'])
        ->middleware('crm.permission:crm.campaigns.manage');
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])
        ->middleware('crm.permission:crm.view');
    Route::put('campaigns/{campaign}', [CampaignController::class, 'update'])
        ->middleware('crm.permission:crm.campaigns.manage');
    Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])
        ->middleware('crm.permission:crm.campaigns.manage');
    Route::post('campaigns/{campaign}/launch', [CampaignController::class, 'launch'])
        ->middleware('crm.permission:crm.campaigns.manage');
    Route::post('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])
        ->middleware('crm.permission:crm.campaigns.manage');
    Route::get('campaigns/{campaign}/analytics', [CampaignController::class, 'analytics'])
        ->middleware('crm.permission:crm.view');

    // Metadata — sources, life stages, follow-up categories
    Route::get('sources', [SourceController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('sources', [SourceController::class, 'store'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::put('sources/{source}', [SourceController::class, 'update'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::delete('sources/{source}', [SourceController::class, 'destroy'])
        ->middleware('crm.permission:crm.settings.manage');

    Route::get('life-stages', [LifeStageController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('life-stages', [LifeStageController::class, 'store'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::put('life-stages/{lifeStage}', [LifeStageController::class, 'update'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::delete('life-stages/{lifeStage}', [LifeStageController::class, 'destroy'])
        ->middleware('crm.permission:crm.settings.manage');

    Route::get('followup-categories', [FollowupCategoryController::class, 'index'])
        ->middleware('crm.permission:crm.view');
    Route::post('followup-categories', [FollowupCategoryController::class, 'store'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::put('followup-categories/{followupCategory}', [FollowupCategoryController::class, 'update'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::delete('followup-categories/{followupCategory}', [FollowupCategoryController::class, 'destroy'])
        ->middleware('crm.permission:crm.settings.manage');

    // Settings
    Route::get('settings', [SettingsController::class, 'show'])
        ->middleware('crm.permission:crm.settings.manage');
    Route::put('settings', [SettingsController::class, 'update'])
        ->middleware('crm.permission:crm.settings.manage');

    // Reports
    Route::get('reports/followup-matrix', [ReportController::class, 'followupMatrix'])
        ->middleware('crm.permission:crm.reports.view');
    Route::get('reports/conversion-by-source', [ReportController::class, 'conversionBySource'])
        ->middleware('crm.permission:crm.reports.view');
    Route::get('reports/pipeline', [ReportController::class, 'pipeline'])
        ->middleware('crm.permission:crm.reports.view');

    // Portal credential management (admin side)
    Route::get('contact-logins', [ContactLoginController::class, 'index'])
        ->middleware('crm.permission:crm.portal.manage');
    Route::post('contact-logins', [ContactLoginController::class, 'store'])
        ->middleware('crm.permission:crm.portal.manage');
    Route::put('contact-logins/{contactLogin}', [ContactLoginController::class, 'update'])
        ->middleware('crm.permission:crm.portal.manage');
    Route::delete('contact-logins/{contactLogin}', [ContactLoginController::class, 'destroy'])
        ->middleware('crm.permission:crm.portal.manage');
});

/*
 * Client portal — public entry + session-authenticated contact APIs.
 * Portal users are CRM contacts, not system users, so no 'auth' middleware.
 */
Route::get('/crm/portal', fn () => view('crm::portal'))->middleware('web');

/*
 * Public campaign opt-out — token-scoped, no auth. GET renders a
 * confirm page; POST performs the unsubscribe (prefetch-safe).
 */
// Throttled per IP — GET reveals whether a token exists, so unbounded
// requests would be a token-enumeration oracle; nobody legitimately
// opts out more than a few times a minute.
Route::get('/crm/unsubscribe/{token}', [\Modules\Crm\Http\Controllers\UnsubscribeController::class, 'show'])
    ->middleware(['web', 'throttle:30,1,unsubscribe-view.'])->name('crm.unsubscribe');
Route::post('/crm/unsubscribe/{token}', [\Modules\Crm\Http\Controllers\UnsubscribeController::class, 'confirm'])
    ->middleware(['web', 'throttle:10,1,unsubscribe.']);

Route::prefix('crm/api/portal')->middleware('web')->group(function () {
    // Login keeps its own in-controller limiter (IP+username, 5/min).
    Route::post('login', [PortalAuthController::class, 'login']);

    Route::middleware(['crm.portal', 'throttle:crm-portal'])->group(function () {
        Route::post('logout', [PortalAuthController::class, 'logout']);
        Route::get('me', [PortalAuthController::class, 'me']);
        Route::get('profile', [PortalController::class, 'profile']);
        Route::get('invoices', [PortalController::class, 'invoices']);
        Route::get('invoices/{id}', [PortalController::class, 'invoiceShow']);
        Route::get('invoices/{id}/pdf', [PortalController::class, 'invoicePdf'])
            ->middleware('throttle:crm-portal-pdf');
        Route::get('ledger', [PortalController::class, 'ledger']);
        Route::get('followups', [PortalController::class, 'followups']);
    });
});
