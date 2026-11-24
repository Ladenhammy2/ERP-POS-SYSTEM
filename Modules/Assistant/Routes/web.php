<?php

use Illuminate\Support\Facades\Route;
use Modules\Assistant\Http\Controllers\AssistantController;

Route::prefix('assistant/api')->middleware(['web', 'auth'])->group(function () {
    Route::post('ask', [AssistantController::class, 'ask'])
        ->middleware(['assistant.permission:assistant.view', 'throttle:20,1,assistant-ask.']);

    // Conversation CRUD — no explicit throttle: the blanket ApiRateLimit
    // middleware already applies api-read (GET) / api-write (PATCH/DELETE)
    // ceilings to every <module>/api/* route.
    Route::middleware('assistant.permission:assistant.view')->group(function () {
        Route::post('users/create-confirm', [AssistantController::class, 'confirmUserCreation']);
        Route::post('users/password-reset-confirm', [AssistantController::class, 'confirmUserPasswordReset']);
        Route::get('conversations', [AssistantController::class, 'conversations']);
        Route::get('conversations/{conversation}', [AssistantController::class, 'show'])->whereNumber('conversation');
        Route::patch('conversations/{conversation}', [AssistantController::class, 'update'])->whereNumber('conversation');
        Route::delete('conversations/{conversation}', [AssistantController::class, 'destroy'])->whereNumber('conversation');
        // Short-lived signed payslip PDF link — every download is audited.
        Route::get('payslips/{payslip}/pdf', [AssistantController::class, 'payslipPdf'])
            ->name('assistant.payslip.pdf')->middleware('signed');
    });
});
