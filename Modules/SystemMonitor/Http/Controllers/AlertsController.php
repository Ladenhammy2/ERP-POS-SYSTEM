<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;
use Modules\SystemMonitor\Models\SystemAlert;

/**
 * Alert list + acknowledge/resolve workflow. Reads take the view code;
 * state changes take the manage code and write an audit row inside the
 * same transaction (fail-closed per the audit convention).
 */
class AlertsController extends Controller
{
    use ScopeCompanies;

    public function index(Request $request)
    {
        $companies = $this->scopeCompanyIds($request);

        $rows = SystemAlert::query()
            ->leftJoin('companies as c', 'c.id', '=', 'sm_system_alerts.company_id')
            ->leftJoin('users as ack', 'ack.id', '=', 'sm_system_alerts.acknowledged_by')
            ->select('sm_system_alerts.*', 'c.name as company_name', 'ack.name as acknowledged_by_name')
            ->when($companies !== null, fn ($q) => $q->where(function ($w) use ($companies) {
                $w->whereIn('sm_system_alerts.company_id', $companies)
                    ->orWhereNull('sm_system_alerts.company_id'); // server-level alerts visible to tenant viewers too
            }))
            ->when($request->filled('status'), fn ($q) => $q->where('sm_system_alerts.status', $request->string('status')))
            ->when($request->filled('severity'), fn ($q) => $q->where('sm_system_alerts.severity', $request->string('severity')))
            ->orderByDesc('sm_system_alerts.triggered_at')
            ->paginate($request->integer('per_page', 25));

        // Top-level paginator keys — useServerTable reads them directly.
        return response()->json(array_merge($rows->toArray(), [
            'captured_at' => now()->toIso8601String(),
        ]));
    }

    public function acknowledge(Request $request, int $alert)
    {
        return $this->transition($request, $alert, SystemAlert::STATUS_ACK, 'alert_acknowledged');
    }

    public function resolve(Request $request, int $alert)
    {
        return $this->transition($request, $alert, SystemAlert::STATUS_RESOLVED, 'alert_resolved');
    }

    private function transition(Request $request, int $id, string $status, string $action)
    {
        $row = SystemAlert::findOrFail($id);
        $user = $request->user();
        $companies = $this->scopeCompanyIds($request);

        // NULL-company alerts are platform state — reading them is
        // deliberately open to tenant viewers, mutating them is not.
        if ($row->company_id === null && ! $user->isSuperadmin()) {
            return response()->json(['message' => __('This is a server-level alert.')], 403);
        }
        if ($companies !== null && $row->company_id !== null && ! in_array($row->company_id, $companies)) {
            return response()->json(['message' => __('This alert belongs to another company.')], 403);
        }
        if ($row->status === SystemAlert::STATUS_RESOLVED) {
            return response()->json(['message' => __('Alert is already resolved.')], 422);
        }

        DB::transaction(function () use ($row, $status, $user, $action) {
            $row->update([
                'status' => $status,
                'acknowledged_by' => $status === SystemAlert::STATUS_ACK ? $user->id : $row->acknowledged_by,
                'acknowledged_at' => $status === SystemAlert::STATUS_ACK ? now() : $row->acknowledged_at,
                'resolved_at' => $status === SystemAlert::STATUS_RESOLVED ? now() : null,
            ]);

            DB::table('audit_logs')->insert([
                'company_id' => $row->company_id ?? session('current_company_id'),
                'user_id' => $user->id,
                'module' => 'system_monitor',
                'action' => $action,
                'subject_type' => SystemAlert::class,
                'subject_id' => $row->id,
                'description' => "{$action}: {$row->rule} — {$row->message}",
                'ip_address' => request()->ip(),
                'user_agent' => substr((string) request()->userAgent(), 0, 1000),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => __('Alert updated.'), 'status' => $status]);
    }
}
