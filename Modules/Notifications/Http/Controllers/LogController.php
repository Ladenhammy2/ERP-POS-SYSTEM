<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Notifications\Jobs\SendNotificationJob;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Support\NtfAudit;
use App\Support\TableParams;

class LogController extends Controller
{
    use ExportsTable;
    use SortsTable;

    /** Resend guardrails — a delivered message can't be re-blasted at will. */
    private const MAX_RESENDS = 3;
    private const RESEND_COOLDOWN_HOURS = 24;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'created_at', 'label' => __('Date'), 'format' => 'datetime'],
            ['key' => 'channel', 'label' => __('Channel')],
            ['key' => 'template_for', 'label' => __('Trigger')],
            ['label' => __('Recipient'), 'value' => fn ($row) => $row->recipient_name ?: $row->recipient_address],
            ['key' => 'subject', 'label' => __('Subject')],
            ['key' => 'status', 'label' => __('Status')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = NtfLog::query()
            ->select('ntf_logs.*')
            ->selectRaw("COALESCE(NULLIF(ntf_logs.recipient_name, ''), ntf_logs.recipient_address) as recipient_sort");

        // Restricted (branch-only) users only see their own branches' sends —
        // message bodies carry customer PII and financials, not a
        // company-wide broadcast.
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null) {
            $query->whereIn('ntf_logs.branch_id', $accessible ?: [0]);
        }

        if ($request->filled('channel')) {
            $query->where('channel', $request->channel);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('template_for')) {
            $query->where('template_for', $request->template_for);
        }
        if ($request->filled('search')) {
            $term = '%'.$request->search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('recipient_address', 'like', $term)
                    ->orWhere('recipient_name', 'like', $term)
                    ->orWhere('subject', 'like', $term);
            });
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $this->applySort($query, $request, [
            'created_at' => 'ntf_logs.created_at',
            'channel' => 'ntf_logs.channel',
            'template_for' => 'ntf_logs.template_for',
            'recipient' => 'recipient_sort',
            'subject' => 'ntf_logs.subject',
            'status' => 'ntf_logs.status',
        ], 'ntf_logs.created_at', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'notification-logs', 'Notification Logs')) {
            return $resp;
        }

        $logs = $query->paginate(TableParams::perPage($request, 15));

        return response()->json($logs);
    }

    /**
     * Requeue a failed (or stale) log row for delivery. Bounded: a 'sent'
     * row less than a day old can't be resent, and no row resends forever —
     * resending is how a nuisance message becomes harassment.
     */
    public function resend(Request $request, NtfLog $log): JsonResponse
    {
        $accessible = BranchScope::accessibleIds();
        // NULL branch = company-level send — also outside a restricted
        // slice, so it's 403 just like a foreign branch's row.
        abort_if($accessible !== null
            && ! in_array($log->branch_id, $accessible, true), 403,
            __('You do not have access to this notification.'));

        // NTF-04 — an in-flight row already has a delivery claimant;
        // re-queueing it would let a second job deliver the same message.
        if (in_array($log->status, ['queued', 'sending'], true)) {
            return response()->json([
                'message' => __('This notification is already queued for delivery — wait for the attempt to finish.'),
            ], 422);
        }

        if ($log->status === 'sent'
            && $log->created_at->gt(now()->subHours(self::RESEND_COOLDOWN_HOURS))) {
            return response()->json([
                'message' => __('This notification was delivered less than :hours hours ago — resend is only for failed or stale deliveries.', ['hours' => self::RESEND_COOLDOWN_HOURS]),
            ], 422);
        }

        if ((int) $log->resend_count >= self::MAX_RESENDS) {
            return response()->json([
                'message' => __('Resend limit reached (:max) — investigate the delivery failure instead.', ['max' => self::MAX_RESENDS]),
            ], 422);
        }

        $key = 'ntf:resend:user:' . $request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['message' => __('Too many resends — try again later.')], 429);
        }
        RateLimiter::hit($key, 3600);

        $log->update([
            'status' => 'queued',
            'error_message' => null,
            'resend_count' => (int) $log->resend_count + 1,
        ]);
        SendNotificationJob::dispatch($log->id);

        NtfAudit::log('log_resent', 'NtfLog', $log->id, $log->template_for,
            "Notification #{$log->id} re-queued to {$log->recipient_address} (attempt #{$log->resend_count})",
            null,
            ['channel' => $log->channel, 'recipient' => $log->recipient_address],
            $log->branch_id);

        return response()->json(['message' => __('Notification re-queued.')]);
    }
}
