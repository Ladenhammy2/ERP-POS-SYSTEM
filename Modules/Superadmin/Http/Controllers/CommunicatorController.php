<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaSubscription;

/**
 * Bulk mailer to business owners, filtered by package or subscription
 * status. Dispatches queued SendEmail jobs per recipient.
 */
class CommunicatorController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'body' => 'required|string',
            'package_id' => 'nullable|exists:sa_packages,id',
            'subscription_status' => 'nullable|in:trial,active,pending,expired,cancelled',
            'active_only' => 'boolean',
        ]);

        // Latest subscription per company, filtered by the requested scope
        $latestIds = SaSubscription::selectRaw('MAX(id)')->groupBy('company_id');
        $subscriptions = SaSubscription::with('company:id,name')
            ->whereIn('id', $latestIds)
            ->when($validated['package_id'] ?? null, fn ($q, $id) => $q->where('package_id', $id))
            ->when($validated['subscription_status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($validated['active_only'] ?? false, fn ($q) => $q->whereHas('company', fn ($c) => $c->where('is_active', true)))
            ->get();

        $owners = SaCompanyMeta::with('owner:id,name,email')
            ->whereIn('company_id', $subscriptions->pluck('company_id'))
            ->get()
            ->map(fn ($meta) => $meta->owner)
            ->filter()
            ->unique('id');

        $sent = 0;
        foreach ($owners as $owner) {
            SendEmail::dispatch($owner->email, $validated['subject'], $validated['body']);
            $sent++;
        }

        return response()->json([
            'message' => "Message queued to {$sent} business owner(s).",
            'recipients' => $sent,
        ]);
    }
}
