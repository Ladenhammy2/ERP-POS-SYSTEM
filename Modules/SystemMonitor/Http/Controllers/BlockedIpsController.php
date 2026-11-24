<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\SystemMonitor\Models\BlockedIp;
use Modules\SystemMonitor\Services\IpBlockService;

/**
 * Manual IP blocklist management — list active blocks, ban an address,
 * lift a block. Manage-only mutations; every write is transaction-bound
 * to its audit row inside IpBlockService.
 */
class BlockedIpsController extends Controller
{
    public function index(Request $request, IpBlockService $blocks)
    {
        $rows = $blocks->active();

        // The list is deliberately box-wide (a shared threat signal), but
        // tenant viewers never learn WHICH company/platform actor placed a
        // block — attribution stays with the superadmin.
        if (! $request->user()?->isSuperadmin()) {
            $rows->transform(fn ($r) => tap($r, function ($r) {
                unset($r->company_name, $r->created_by_name);
            }));
        }

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, IpBlockService $blocks)
    {
        // A `manual` ban is enforced globally by BlockBannedIp — pre-auth,
        // on every web request — so minting one is a platform decision.
        // Tenant holders of system_monitor.manage cannot place blocks that
        // reach other tenants (or the superadmin's own login IP).
        abort_unless($request->user()?->isSuperadmin(), 403, 'IP blocking is a platform-level control');

        $data = $request->validate([
            'ip_address' => ['required', 'string', 'max:45'],
            'reason' => ['nullable', 'string', 'max:255'],
            'minutes' => ['nullable', 'integer', 'min:0'], // 0/absent = permanent
        ]);

        $ip = trim($data['ip_address']);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return response()->json(['message' => __('Not a valid IP address.')], 422);
        }
        if ($blocks->isAllowlisted($ip)) {
            return response()->json(['message' => __('That address is allowlisted and cannot be blocked.')], 422);
        }

        $block = $blocks->ban(
            $ip,
            $data['reason'] ?: 'Manually blocked',
            'manual',
            session('current_company_id'),
            (int) ($data['minutes'] ?? 0),
            $request->user()?->id
        );

        return response()->json(['data' => $block], 201);
    }

    public function destroy(BlockedIp $blockedIp, Request $request, IpBlockService $blocks)
    {
        // Blocks apply globally — lifting one is likewise platform-only.
        abort_unless($request->user()?->isSuperadmin(), 403, 'IP blocking is a platform-level control');

        $blocks->revoke($blockedIp, $request->user()?->id);

        return response()->json(['message' => __('Block removed')]);
    }
}
