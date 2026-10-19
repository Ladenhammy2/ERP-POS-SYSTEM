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
    public function index(IpBlockService $blocks)
    {
        return response()->json(['data' => $blocks->active()]);
    }

    public function store(Request $request, IpBlockService $blocks)
    {
        $data = $request->validate([
            'ip_address' => ['required', 'string', 'max:45'],
            'reason' => ['nullable', 'string', 'max:255'],
            'minutes' => ['nullable', 'integer', 'min:0'], // 0/absent = permanent
        ]);

        $ip = trim($data['ip_address']);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return response()->json(['message' => 'Not a valid IP address.'], 422);
        }
        if ($blocks->isAllowlisted($ip)) {
            return response()->json(['message' => 'That address is allowlisted and cannot be blocked.'], 422);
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
        $blocks->revoke($blockedIp, $request->user()?->id);

        return response()->json(['message' => 'Block removed']);
    }
}
