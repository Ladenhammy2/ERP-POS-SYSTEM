<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Support\TableParams;

class AuditLogController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AuditLog::with('user:id,name,email', 'impersonator:id,name')->select('audit_logs.*');

        if ($request->filled('module')) {
            $query->where('audit_logs.module', $request->module);
        }

        if ($request->filled('action')) {
            $query->where('audit_logs.action', $request->action);
        }

        if ($request->filled('user_id')) {
            $query->where('audit_logs.user_id', $request->user_id);
        }

        if ($request->filled('from')) {
            $query->whereDate('audit_logs.created_at', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->whereDate('audit_logs.created_at', '<=', $request->to);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('audit_logs.module', 'like', "%{$search}%")
                    ->orWhere('audit_logs.action', 'like', "%{$search}%")
                    ->orWhere('audit_logs.subject_type', 'like', "%{$search}%")
                    ->orWhere('audit_logs.subject_name', 'like', "%{$search}%")
                    ->orWhere('audit_logs.description', 'like', "%{$search}%")
                    ->orWhere('audit_logs.ip_address', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('users.name', 'like', "%{$search}%")
                            ->orWhere('users.email', 'like', "%{$search}%");
                    });
            });
        }

        $this->applySort($query, $request, [
            'user' => fn($q, $dir) => $q
                ->leftJoin('users as audit_users', 'audit_users.id', '=', 'audit_logs.user_id')
                ->orderBy('audit_users.name', $dir),
            'module' => 'audit_logs.module',
            'action' => 'audit_logs.action',
            'subject_name' => 'audit_logs.subject_name',
            'created_at' => 'audit_logs.created_at',
        ], 'audit_logs.created_at');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'audit-trail', 'Audit Trail')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'user', 'label' => __('User'), 'accessor' => fn($row) => $row->user?->name ?: 'System'],
            ['name' => 'impersonator', 'label' => __('Impersonated By'), 'accessor' => fn($row) => $row->impersonator?->name ?: ''],
            ['name' => 'module', 'label' => __('Module'), 'accessor' => fn($row) => $row->module],
            ['name' => 'action', 'label' => __('Action'), 'accessor' => fn($row) => $row->action],
            ['name' => 'subject', 'label' => __('Subject'), 'accessor' => fn($row) => $row->subject_name],
            ['name' => 'description', 'label' => __('Description'), 'accessor' => fn($row) => $row->description],
            ['name' => 'ip_address', 'label' => __('IP Address'), 'accessor' => fn($row) => $row->ip_address],
            ['name' => 'created_at', 'label' => __('Date & Time'), 'accessor' => fn($row) => $row->created_at],
        ];
    }
}
