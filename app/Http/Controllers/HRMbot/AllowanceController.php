<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\Allowance;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\PayslipItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\HRMbot\PayslipSyncService;

use App\Support\TableParams;

class AllowanceController extends Controller
{
    use SortsTable, ExportsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Allowance::withCount('employeeAllowances');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('currency_code')) {
            $query->where('currency_code', $request->currency_code);
        }
        if ($request->filled('is_recurring')) {
            $query->where('is_recurring', $request->boolean('is_recurring'));
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'code' => 'code',
            'type' => 'type',
            'amount' => 'amount',
            'currency_code' => 'currency_code',
            'employee_allowances_count' => 'employee_allowances_count',
            'status' => 'status',
            'created_at' => 'created_at',
        ], 'name');

        if ($response = $this->exportTable($request, clone $query, 'allowances', [
            ['key' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['key' => 'code', 'label' => __('Code'), 'accessor' => fn ($row) => $row->code],
            ['key' => 'type', 'label' => __('Type'), 'accessor' => fn ($row) => $row->type],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $row->type === 'fixed' ? $row->amount : $row->percentage],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $row->currency_code],
            ['key' => 'employee_allowances_count', 'label' => __('Employees'), 'accessor' => fn ($row) => $row->employee_allowances_count ?? 0],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    public function analytics(): JsonResponse
    {
        $companyId = session('current_company_id');
        $allowanceBase = Allowance::query();
        $assignmentBase = EmployeeAllowance::query()
            ->join('allowances', 'allowances.id', '=', 'employee_allowance.allowance_id')
            ->join('employees', 'employees.id', '=', 'employee_allowance.employee_id')
            ->where('allowances.company_id', $companyId)
            ->where('employees.company_id', $companyId);

        $periodStart = now()->subMonths(12)->startOfMonth()->toDateString();
        $monthly = (clone $assignmentBase)
            ->selectRaw("substr(coalesce(employee_allowance.start_date, employee_allowance.created_at), 1, 7) as month, coalesce(employee_allowance.currency_code, allowances.currency_code, 'USD') as currency, sum(coalesce(employee_allowance.amount, allowances.amount, 0)) as amount")
            ->whereRaw("coalesce(employee_allowance.start_date, employee_allowance.created_at) >= ?", [$periodStart])
            ->groupBy('month', 'currency')
            ->orderBy('month')
            ->get();

        return response()->json([
            'data' => [
                'total' => (clone $allowanceBase)->count(),
                'active' => (clone $allowanceBase)->where('status', 'active')->count(),
                'fixed' => (clone $allowanceBase)->where('type', 'fixed')->count(),
                'percentage' => (clone $allowanceBase)->where('type', 'percentage')->count(),
                'recurring' => (clone $allowanceBase)->where('is_recurring', true)->count(),
                'total_assignments' => (clone $assignmentBase)->count(),
                'employees_with_allowances' => (clone $assignmentBase)->distinct('employee_allowance.employee_id')->count('employee_allowance.employee_id'),
                'by_currency' => (clone $allowanceBase)->where('type', 'fixed')->selectRaw("currency_code, sum(amount) as total")->groupBy('currency_code')->pluck('total', 'currency_code'),
                'assignment_totals' => (clone $assignmentBase)->selectRaw("coalesce(employee_allowance.currency_code, allowances.currency_code, 'USD') as currency, sum(coalesce(employee_allowance.amount, allowances.amount, 0)) as total")->groupBy('currency')->pluck('total', 'currency'),
                'records_by_currency' => (clone $assignmentBase)->selectRaw("coalesce(employee_allowance.currency_code, allowances.currency_code, 'USD') as currency, count(*) as total")->groupBy('currency')->pluck('total', 'currency'),
                'top_allowances' => (clone $allowanceBase)->withCount('employeeAllowances')->orderByDesc('employee_allowances_count')->limit(5)->get(['id', 'name', 'employee_allowances_count']),
                'monthly_trend' => $monthly,
                'type_distribution' => (clone $assignmentBase)->selectRaw('allowances.name as label, count(*) as value')->groupBy('allowances.name')->orderByDesc('value')->get(),
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        $query = Allowance::select(['id', 'name', 'code', 'type', 'amount', 'currency_code']);

        // Picker consumers (assignment form, filters) use active definitions
        // by default. Pass ?include_inactive=1 to include inactive rows.
        if (!$request->boolean('include_inactive')) {
            $query->where('status', 'active');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $allowances = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $allowances]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules());

        $allowance = Allowance::create($validated);

        $this->logAudit('created', $allowance, null, $allowance->getAttributes());

        return response()->json([
            'message' => __('Allowance created successfully'),
            'data' => $allowance,
        ], 201);
    }

    public function show(Allowance $allowance): JsonResponse
    {
        $allowance->load(['employeeAllowances.employee']);

        $this->logAudit('viewed', $allowance);

        return response()->json(['data' => $allowance]);
    }

    public function update(Request $request, Allowance $allowance): JsonResponse
    {
        $validated = $request->validate($this->validationRules($allowance));

        $oldValues = $allowance->getAttributes();

        $allowance->update($validated);

        $this->logAudit('updated', $allowance, $oldValues, $allowance->fresh()->getAttributes());

        return response()->json([
            'message' => __('Allowance updated successfully'),
            'data' => $allowance->fresh(),
        ]);
    }

    public function destroy(Allowance $allowance): JsonResponse
    {
        // Never hard-delete an allowance that already reached processed
        // payslips — its history must survive. Payslip items link back
        // by type+name only (no FK), so match this type's name on items
        // belonging to payslips of employees who hold an assignment.
        $used = PayslipItem::where('type', 'allowance')
            ->where('name', $allowance->name)
            ->whereHas('payslip', fn ($q) => $q
                ->where('company_id', $allowance->company_id)
                ->whereIn('employee_id', $allowance->employeeAllowances()->select('employee_id'))
                ->where('status', '!=', 'draft'))
            ->exists();
        if ($used) {
            abort(422, "\"{$allowance->name}\" already appears on processed payslips — deactivate it (set status to inactive) instead of deleting, so history stays intact.");
        }

        $oldValues = $allowance->getAttributes();
        $allowanceName = $allowance->name;

        // Capture affected employees before the cascade deletes the assignments.
        $employeeIds = $allowance->employeeAllowances()->pluck('employee_id')->unique()->all();

        DB::transaction(function () use ($allowance, $oldValues, $allowanceName) {
            $allowance->delete();
            $this->logAudit('deleted', null, $oldValues, null, $allowanceName);
        });

        // Re-sync every affected employee's draft payslips so the removed
        // assignments (and any stale snapshot items) are rebuilt.
        foreach ($employeeIds as $employeeId) {
            $this->payslipSyncService->syncForEmployee($employeeId);
        }

        return response()->json(['message' => __('Allowance deleted successfully')]);
    }

    /**
     * Single source of truth for the allowance type form's rules — the
     * assistant's get_form_schema tool reads this same method, so the two
     * never diverge.
     */
    public function validationRules(?Allowance $allowance = null): array
    {
        $code = \App\Support\TenantRule::unique('allowances', 'code');
        if ($allowance) {
            $code->ignore($allowance->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', $code],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['fixed', 'percentage'])],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency_code' => ['required', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($allowance?->currency_code)],
            'calculation_base' => ['required', Rule::in(['basic_salary', 'gross_salary'])],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    private function logAudit(string $action, ?Allowance $allowance, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $allowance?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'allowance',
            'action' => $action,
            'subject_type' => 'Allowance',
            'subject_id' => $allowance?->id,
            'subject_name' => $subjectName ?? ($allowance?->name ?? null),
            'description' => $this->buildDescription($action, $allowance?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $allowanceName): string
    {
        $name = $allowanceName ?? 'Unknown allowance';

        return match ($action) {
            'created' => "Created allowance \"{$name}\"",
            'updated' => "Updated allowance \"{$name}\"",
            'deleted' => "Deleted allowance \"{$name}\"",
            'viewed' => "Viewed allowance \"{$name}\"",
            default => "{$action} allowance \"{$name}\"",
        };
    }
}
