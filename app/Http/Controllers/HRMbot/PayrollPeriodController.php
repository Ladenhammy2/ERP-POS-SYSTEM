<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\PayrollPeriod;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class PayrollPeriodController extends Controller
{
    use SortsTable, ExportsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);
        $query = PayrollPeriod::query()->withCount('payslips');

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . trim((string) $request->search) . '%');
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('from')) {
            $query->whereDate('end_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('start_date', '<=', $request->to);
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'start_date' => 'start_date',
            'end_date' => 'end_date',
            'status' => 'status',
            'created_at' => 'created_at',
        ], 'start_date');

        if ($response = $this->exportTable($request, clone $query, 'payroll_periods', [
            ['key' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['key' => 'start_date', 'label' => __('Start Date'), 'accessor' => fn ($row) => $row->start_date?->format('Y-m-d')],
            ['key' => 'end_date', 'label' => __('End Date'), 'accessor' => fn ($row) => $row->end_date?->format('Y-m-d')],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    /**
     * Lightweight search endpoint for payroll period autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = PayrollPeriod::query()->orderBy('start_date', 'desc');

        // Pickers only offer periods open to new payslips; filters that
        // report on history pass ?include_inactive=1 (same convention as
        // api/employees/search and api/departments/search).
        if (! $request->boolean('include_inactive')) {
            $query->where('status', 'active');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $periods = $query->limit($limit)->get(['id', 'name', 'start_date', 'end_date', 'status']);

        return response()->json(['data' => $periods]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules(true));

        $branchId = BranchScope::writableBranchId($request, session('current_branch_id') ? (int) session('current_branch_id') : null);

        // A restricted user must land on a real branch — a NULL period
        // covers the whole company, which is a company-level write.
        if ($branchId === null && BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch for this payroll period — company-level periods are restricted to company-level users.'),
                'errors' => ['branch_id' => ['branch_required']],
            ], 422);
        }

        if ($this->nameExists($validated['name'], null, $branchId)) {
            return response()->json([
                'message' => __('A payroll period with this name already exists for this branch.'),
            ], 422);
        }

        if ($clash = $this->overlappingPeriod($validated['start_date'], $validated['end_date'], null, $branchId)) {
            return response()->json([
                'message' => __("This period overlaps :name (:start → :end).", ['name' => $clash->name, 'start' => $clash->start_date->format('Y-m-d'), 'end' => $clash->end_date->format('Y-m-d')]),
            ], 422);
        }

        $validated['branch_id'] = $branchId;
        $period = PayrollPeriod::create($validated);

        $this->logAudit('created', $period, null, $period->getAttributes());

        return response()->json([
            'message' => __('Payroll period created successfully'),
            'data' => $period,
        ], 201);
    }

    public function show(PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->logAudit('viewed', $payrollPeriod);

        return response()->json(['data' => $payrollPeriod]);
    }

    /**
     * Unaudited label resolver for pickers: picking a period to attach a
     * payslip isn't a "view" event, and the payslip form calls this for
     * period dates on every employee change. Without this, GET show() was
     * writing a viewed audit row for every resolved label.
     */
    public function lookup(PayrollPeriod $payrollPeriod): JsonResponse
    {
        return response()->json(['data' => $payrollPeriod]);
    }

    public function update(Request $request, PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->assertWritable($payrollPeriod);

        $validated = $request->validate($this->validationRules(false));

        if ($this->nameExists($validated['name'], $payrollPeriod->id, $payrollPeriod->branch_id)) {
            return response()->json([
                'message' => __('A payroll period with this name already exists for this branch.'),
            ], 422);
        }

        if ($clash = $this->overlappingPeriod($validated['start_date'], $validated['end_date'], $payrollPeriod->id, $payrollPeriod->branch_id)) {
            return response()->json([
                'message' => __("This period overlaps :name (:start → :end).", ['name' => $clash->name, 'start' => $clash->start_date->format('Y-m-d'), 'end' => $clash->end_date->format('Y-m-d')]),
            ], 422);
        }

        $oldValues = $payrollPeriod->getAttributes();

        $payrollPeriod->update($validated);

        $this->logAudit('updated', $payrollPeriod, $oldValues, $payrollPeriod->fresh()->getAttributes());

        return response()->json([
            'message' => __('Payroll period updated successfully'),
            'data' => $payrollPeriod,
        ]);
    }

    public function destroy(PayrollPeriod $payrollPeriod): JsonResponse
    {
        $this->assertWritable($payrollPeriod);

        // Close (soft-delete) the period. The row is retained so every
        // attached payslip keeps its period label; it simply disappears from
        // pickers and active lists.
        $oldValues = $payrollPeriod->getAttributes();
        $periodName = $payrollPeriod->name;

        $payrollPeriod->delete();

        $this->logAudit('closed', null, $oldValues, null, $periodName);

        return response()->json([
            'message' => __('Payroll period closed successfully'),
        ]);
    }

    /**
     * Whether another payroll period already has the same name in the
     * same company/branch scope.
     */
    /**
     * Single source of truth for the period form's rules — the assistant's
     * get_form_schema tool reads this same method, so the two never diverge.
     */
    public function validationRules(bool $creating = true): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
        if ($creating) {
            // 0 = company-level period (covers every branch) — unrestricted
            // users only; a filled id is assertCanAccess-gated.
            $rules['branch_id'] = ['nullable', 'integer', 'min:0'];
        }

        return $rules;
    }

    private function nameExists(string $name, ?int $excludeId, ?int $branchId): bool
    {
        return PayrollPeriod::withoutGlobalScope('branch')
            ->where('name', $name)
            ->when($branchId !== null,
                fn ($q) => $q->where('branch_id', $branchId),
                fn ($q) => $q->whereNull('branch_id'))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();
    }

    /**
     * First period whose [start, end] window overlaps the given one.
     *
     * Overlap is only a real conflict when the same employees can land in
     * both periods: a company-level (NULL branch_id) period covers
     * everyone, so it conflicts with anything; a branch-owned period
     * conflicts with company-level periods and other periods of the same
     * branch. The global 'branch' scope is bypassed because
     * sharedRows=false would otherwise hide the very NULL-branch rows
     * that conflict.
     */
    private function overlappingPeriod(string $start, string $end, ?int $excludeId, ?int $branchId): ?PayrollPeriod
    {
        return PayrollPeriod::withoutGlobalScope('branch')
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->when($branchId !== null, fn ($q) => $q->where(function ($w) use ($branchId) {
                $w->whereNull('branch_id')->orWhere('branch_id', $branchId);
            }))
            ->first(['name', 'start_date', 'end_date']);
    }

    /**
     * Company-level (NULL-branch) periods cover every branch — writing one
     * is a company-level act, gated like every other module's masters.
     */
    private function assertWritable(PayrollPeriod $period): void
    {
        if ($period->branch_id === null) {
            BranchScope::assertCanViewCompanyLevel();
        }
    }

    private function logAudit(string $action, ?PayrollPeriod $period, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $period?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'payroll_period',
            'action' => $action,
            'subject_type' => 'PayrollPeriod',
            'subject_id' => $period?->id,
            'subject_name' => $subjectName ?? ($period?->name ?? null),
            'description' => $this->buildDescription($action, $period?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $periodName): string
    {
        $name = $periodName ?? 'Unknown payroll period';

        return match ($action) {
            'created' => "Created payroll period \"{$name}\"",
            'updated' => "Updated payroll period \"{$name}\"",
            'deleted' => "Deleted payroll period \"{$name}\"",
            'closed' => "Closed payroll period \"{$name}\"",
            'viewed' => "Viewed payroll period \"{$name}\"",
            default => "{$action} payroll period \"{$name}\"",
        };
    }
}
