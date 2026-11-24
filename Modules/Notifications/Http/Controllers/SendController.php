<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Notifications\Services\DispatchService;
use Modules\Notifications\Support\ContextFactory;
use Modules\Notifications\Support\NtfAudit;

/**
 * Manual "Send Notification" + live preview endpoints.
 *
 * The caller passes a document type + id (e.g. sale/42); the service
 * resolves the model, builds context and renders/parses bodies.
 *
 * Abuse surface, gated below:
 *  - Recipient/subject/body overrides let anyone with notifications.send
 *    turn the company gateway into a phishing relay — they now require the
 *    separate notifications.override permission.
 *  - Outbound channels cost money and carry reputation — sends are
 *    rate-limited per user, per company and per recipient.
 */
class SendController extends Controller
{
    public function preview(Request $request): JsonResponse
    {
        if ($resp = $this->throttle('preview', $request, 60, 60)) {
            return $resp;
        }

        $validated = $request->validate([
            'trigger' => 'required|string|max:100',
            'document_type' => 'required|string|max:100',
            'document_id' => 'required|integer|min:1',
        ]);

        $model = $this->resolveDocument($validated['document_type'], $validated['document_id'], $validated['trigger']);

        return response()->json(
            app(DispatchService::class)->preview($validated['trigger'], $model)
        );
    }

    public function send(Request $request): JsonResponse
    {
        if ($resp = $this->throttle('send', $request, 30, 3600)) {
            return $resp;
        }

        $validated = $request->validate([
            'trigger' => 'required|string|max:100',
            'document_type' => 'required|string|max:100',
            'document_id' => 'required|integer|min:1',
            'channels' => 'required|array|min:1',
            'channels.*' => 'in:email,sms,whatsapp,in_app,push',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:40',
            'subject' => 'nullable|string|max:255',
            'bodies' => 'nullable|array|max:5',
            'bodies.*' => 'nullable|string|max:20000',
            'user_ids' => 'nullable|array|max:50',
            'user_ids.*' => ['integer', \App\Support\TenantRule::companyUser()],
        ]);

        $model = $this->resolveDocument($validated['document_type'], $validated['document_id'], $validated['trigger']);
        $service = app(DispatchService::class);

        // ── Override gate ────────────────────────────────────────────
        // Without notifications.override, the caller may only send the
        // template-rendered message to the document's own contact —
        // identical-body submissions from the modal pass through.
        if (! $this->canOverride($request)) {
            $this->assertNoOverrides($validated, $service->preview($validated['trigger'], $model));
        }

        // Per-recipient cap — the most expensive abuse is bombing a victim
        // through the company's paid gateway.
        $recipient = $validated['email'] ?? $validated['phone'] ?? '';
        if ($recipient !== '' && ($resp = $this->throttle('to:' . md5(strtolower($recipient)), $request, 10, 86400))) {
            return $resp;
        }

        $logIds = $service->sendManual(
            $validated['trigger'],
            $model,
            $validated['channels'],
            [
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'bodies' => $validated['bodies'] ?? [],
                'user_ids' => $validated['user_ids'] ?? [],
            ]
        );

        NtfAudit::log(
            'manual_sent',
            get_class($model),
            $model->getKey(),
            $validated['trigger'],
            "Manual notification '{$validated['trigger']}' sent via [" . implode(',', $validated['channels'])
                . "] on {$validated['document_type']}#{$validated['document_id']}",
            null,
            [
                'channels' => $validated['channels'],
                'overridden' => $this->canOverride($request) && (
                    ! empty($validated['email']) || ! empty($validated['phone'])
                    || ! empty($validated['subject']) || ! empty($validated['bodies'])),
                'logs' => count($logIds),
            ],
            $model->branch_id
        );

        return empty($logIds)
            ? response()->json(['message' => __('Nothing to send — no recipients for the chosen channels.')], 422)
            : response()->json(['message' => count($logIds).' notification(s) queued.', 'log_ids' => $logIds]);
    }

    private function canOverride(Request $request): bool
    {
        $user = $request->user();

        return $user->isAdmin() || $user->hasPermission('notifications.override');
    }

    /**
     * Reject anything that differs from what the template itself produces.
     */
    private function assertNoOverrides(array $validated, array $preview): void
    {
        $recipient = $preview['recipient'] ?? [];

        if (! empty($validated['email']) && $validated['email'] !== ($recipient['email'] ?? null)) {
            abort(403, __('Changing the recipient requires the notifications.override permission.'));
        }
        if (! empty($validated['phone']) && $validated['phone'] !== ($recipient['phone'] ?? null)) {
            abort(403, __('Changing the recipient requires the notifications.override permission.'));
        }
        if (! empty($validated['user_ids'])) {
            abort(403, __('Choosing in-app recipients requires the notifications.override permission.'));
        }
        if (! empty($validated['subject'])
            && $validated['subject'] !== ($preview['bodies']['email']['subject'] ?? '')
            && $validated['subject'] !== ($preview['bodies']['in_app']['subject'] ?? '')) {
            abort(403, __('Changing the subject requires the notifications.override permission.'));
        }
        foreach (($validated['bodies'] ?? []) as $channel => $body) {
            if ($body !== null && $body !== '' && $body !== ($preview['bodies'][$channel]['body'] ?? null)) {
                abort(403, __('Editing the message body requires the notifications.override permission.'));
            }
        }
    }

    /**
     * Layered bucket: per user per window for this endpoint, plus a
     * company-wide daily cap on real sends.
     */
    private function throttle(string $bucket, Request $request, int $maxAttempts, int $decaySeconds): ?JsonResponse
    {
        $key = "ntf:{$bucket}:user:" . $request->user()->id;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return response()->json([
                'message' => __('Too many requests — please wait before sending again.'),
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }

        RateLimiter::hit($key, $decaySeconds);

        if ($bucket === 'send') {
            $coKey = 'ntf:send:co:' . BranchScope::companyId();
            if (RateLimiter::tooManyAttempts($coKey, 500)) {
                return response()->json(['message' => __('Daily notification limit reached for this company.')], 429);
            }
            RateLimiter::hit($coKey, 86400);
        }

        return null;
    }

    private function resolveDocument(string $type, int $id, string $trigger): Model
    {
        // The trigger must exist and must accept this document type —
        // otherwise ContextFactory builders hit type-confused models.
        abort_unless(array_key_exists($trigger, ContextFactory::TRIGGERS), 422, 'Unknown notification trigger.');

        $allowed = ContextFactory::TRIGGER_DOCUMENTS[$trigger] ?? [];
        abort_unless(in_array($type, $allowed, true), 422, "Trigger '{$trigger}' cannot be sent against a {$type} document.");

        $class = ContextFactory::DOCUMENT_MODELS[$type] ?? null;
        abort_unless($class, 422, 'Unknown document type.');

        // Global scopes keep this inside the user's company/branch.
        $model = $class::find($id);
        abort_unless($model, 404, 'Document not found.');

        return $model;
    }
}
