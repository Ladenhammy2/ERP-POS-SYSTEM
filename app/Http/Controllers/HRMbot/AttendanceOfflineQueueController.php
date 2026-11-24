<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceOfflineQueue;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

/**
 * Viewer for the mobile-offline sync queue — every submitted event lands a
 * row here (PENDING → SYNCED or REJECTED) before touching attendance_events.
 */
class AttendanceOfflineQueueController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceOfflineQueue::with(['employee.department'])
            ->select('attendance_offline_queue.*')
            ->leftJoin('employees', 'employees.id', '=', 'attendance_offline_queue.employee_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('attendance_offline_queue.sync_status', 'like', "%{$search}%")
                    ->orWhere('attendance_offline_queue.rejection_reason', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_offline_queue.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('sync_status')) {
            $query->where('attendance_offline_queue.sync_status', $request->input('sync_status'));
        }

        if ($request->filled('signature_verified') && $request->input('signature_verified') !== '') {
            $query->where('attendance_offline_queue.signature_verified', $request->boolean('signature_verified'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_offline_queue.created_at', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_offline_queue.created_at', '<=', $request->input('to_date'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'client_timestamp' => 'attendance_offline_queue.client_timestamp',
            'sync_status' => 'attendance_offline_queue.sync_status',
            'signature_verified' => 'attendance_offline_queue.signature_verified',
            'created_at' => 'attendance_offline_queue.created_at',
        ], 'attendance_offline_queue.created_at', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-offline-queue', 'Attendance Sync Queue')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'value' => fn($row) => $row->employee?->name],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'value' => fn($row) => $row->employee?->employee_number],
            ['name' => 'event_type', 'label' => __('Event'), 'value' => fn($row) => $row->payload['event_type'] ?? null],
            ['name' => 'client_timestamp', 'label' => __('Client Time'), 'value' => fn($row) => $row->client_timestamp, 'format' => 'datetime'],
            ['name' => 'signature_verified', 'label' => __('Signature'), 'value' => fn($row) => $row->signature_verified ? 'Verified' : 'Unverified'],
            ['name' => 'sync_status', 'label' => __('Status'), 'value' => fn($row) => $row->sync_status],
            ['name' => 'rejection_reason', 'label' => __('Rejection Reason'), 'value' => fn($row) => $row->rejection_reason],
            ['name' => 'created_at', 'label' => __('Received'), 'value' => fn($row) => $row->created_at, 'format' => 'datetime'],
        ];
    }
}
