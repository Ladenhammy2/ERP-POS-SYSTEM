<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\HRMbot\PayslipSyncService;
use App\Support\BranchScope;
use App\Support\TableParams;

class LeaveTypeController extends Controller
{
    use ExportsTable, SortsTable;

    public function __construct(protected PayslipSyncService $payslipSyncService) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        // Include soft-deleted requests in the count — deleting a type
        // cascade-wipes its request rows physically, so any request
        // (live or trashed) must block the delete.
        $query = LeaveType::withCount(['leaveRequests' => fn ($q) => $q->withTrashed()]);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('is_paid')) {
            $query->where('is_paid', $request->boolean('is_paid'));
        }

        if ($request->filled('is_carry_forward')) {
            $query->where('is_carry_forward', $request->boolean('is_carry_forward'));
        }

        $this->applySort($query, $request, [
            'name' => 'leave_types.name',
            'code' => 'leave_types.code',
            'default_days' => 'leave_types.default_days',
            'leave_requests_count' => 'leave_requests_count',
            'status' => 'leave_types.status',
        ], 'leave_types.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'leave-types', 'Leave Types')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'value' => fn($row) => $row->code],
            ['name' => 'default_days', 'label' => __('Default Days'), 'value' => fn($row) => $row->default_days],
            ['name' => 'is_paid', 'label' => __('Paid'), 'value' => fn($row) => $row->is_paid ? 'Yes' : 'No'],
            ['name' => 'is_carry_forward', 'label' => __('Carry Forward'), 'value' => fn($row) => $row->is_carry_forward ? 'Yes' : 'No'],
            ['name' => 'leave_requests_count', 'label' => __('Requests'), 'value' => fn($row) => $row->leave_requests_count],
            ['name' => 'status', 'label' => __('Status'), 'value' => fn($row) => $row->status],
        ];
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        $query = LeaveType::select(['id', 'name', 'code', 'default_days', 'is_paid', 'status']);

        // Creation pickers only offer active types; pass
        // ?include_inactive=1 from filters that must still match
        // historical requests/balances on inactive types.
        if (!$request->boolean('include_inactive')) {
            $query->where('status', 'active');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $leaveTypes = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $leaveTypes]);
    }

    /**
     * Lightweight label resolution for async selects — open like
     * search() so permissionless portal sessions (My Leave) can resolve
     * a chosen type's label without needing leave.view or a `viewed`
     * audit row per resolution.
     */
    public function lookup(LeaveType $leaveType): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $leaveType->id,
            'name' => $leaveType->name,
            'code' => $leaveType->code,
            'default_days' => $leaveType->default_days,
            'is_paid' => $leaveType->is_paid,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        // Leave types are company-level config used by every branch's
        // balances — restricted holders read but never mutate them.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', \App\Support\TenantRule::unique('leave_types', 'code')],
            'description' => ['nullable', 'string', 'max:2000'],
            'default_days' => ['nullable', 'numeric', 'min:0'],
            'is_paid' => ['boolean'],
            'is_carry_forward' => ['boolean'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $leaveType = LeaveType::create(array_merge($validated, ['branch_id' => null]));

        $this->logAudit('created', $leaveType, null, $leaveType->getAttributes());

        return response()->json([
            'message' => __('Leave type created successfully'),
            'data' => $leaveType,
        ], 201);
    }

    public function show(LeaveType $leaveType): JsonResponse
    {
        $leaveType->load(['leaveBalances.employee', 'leaveRequests.employee']);

        $this->logAudit('viewed', $leaveType);

        return response()->json(['data' => $leaveType]);
    }

    public function update(Request $request, LeaveType $leaveType): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', \App\Support\TenantRule::unique('leave_types', 'code')->ignore($leaveType->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'default_days' => ['nullable', 'numeric', 'min:0'],
            'is_paid' => ['boolean'],
            'is_carry_forward' => ['boolean'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $oldValues = $leaveType->getAttributes();

        $leaveType->update($validated);

        $this->logAudit('updated', $leaveType, $oldValues, $leaveType->fresh()->getAttributes());

        // A paid/unpaid flip changes what approved leave deducts from
        // payslips — re-sync every draft payslip of employees holding
        // approved requests of this type.
        if ($leaveType->wasChanged('is_paid')) {
            $employeeIds = LeaveRequest::where('leave_type_id', $leaveType->id)
                ->where('status', 'approved')
                ->distinct()
                ->pluck('employee_id');
            foreach ($employeeIds as $employeeId) {
                $this->payslipSyncService->syncForEmployee((int) $employeeId);
            }
        }

        return response()->json([
            'message' => __('Leave type updated successfully'),
            'data' => $leaveType->fresh(),
        ]);
    }

    public function destroy(LeaveType $leaveType): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        // withTrashed: a type whose requests were all soft-deleted still
        // can't be deleted — the FK cascade would hard-delete the
        // preserved history.
        $requestCount = $leaveType->leaveRequests()->withTrashed()->count();
        if ($requestCount > 0) {
            return response()->json([
                'message' => sprintf(
                    'Cannot delete "%s" — %d leave request(s) exist on it. Set the type inactive instead.',
                    $leaveType->name,
                    $requestCount,
                ),
            ], 422);
        }

        DB::transaction(function () use ($leaveType) {
            $oldValues = $leaveType->getAttributes();
            $leaveTypeName = $leaveType->name;

            $leaveType->delete();

            $this->logAudit('deleted', null, $oldValues, null, $leaveTypeName);
        });

        return response()->json(['message' => __('Leave type deleted successfully')]);
    }

    private function logAudit(string $action, ?LeaveType $leaveType, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $leaveType?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'leave_type',
            'action' => $action,
            'subject_type' => 'LeaveType',
            'subject_id' => $leaveType?->id,
            'subject_name' => $subjectName ?? ($leaveType?->name ?? null),
            'description' => $this->buildDescription($action, $leaveType?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $leaveTypeName): string
    {
        $name = $leaveTypeName ?? 'Unknown leave type';

        return match ($action) {
            'created' => "Created leave type \"{$name}\"",
            'updated' => "Updated leave type \"{$name}\"",
            'deleted' => "Deleted leave type \"{$name}\"",
            'viewed' => "Viewed leave type \"{$name}\"",
            default => "{$action} leave type \"{$name}\"",
        };
    }
}
