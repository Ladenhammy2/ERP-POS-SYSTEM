<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\SystemMonitor\Models\UserPresence;

/**
 * Presence heartbeat — any authenticated user reports their own current
 * page. Permission-free by design: the page an admin watches IS these
 * rows, so monitored users can't require a monitor grant.
 */
class PulseController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'page' => ['nullable', 'string', 'max:100'],
        ]);

        UserPresence::upsertForSession($request->session()->getId(), [
            'user_id' => $request->user()->id,
            'company_id' => session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'page' => $data['page'] ?? null,
        ]);

        return response()->noContent();
    }
}
