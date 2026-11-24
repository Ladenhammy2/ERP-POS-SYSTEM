<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\PayslipItem;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\HRMbot\PayslipSyncService;
use App\Support\TableParams;

class DeductionController extends Controller
{
    use SortsTable, ExportsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Deduction::withCount('employeeDeductions');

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
            'employee_deductions_count' => 'employee_deductions_count',
            'status' => 'status',
            'created_at' => 'created_at',
        ], 'name');

        if ($response = $this->exportTable($request, clone $query, 'deductions', [
            ['key' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['key' => 'code', 'label' => __('Code'), 'accessor' => fn ($row) => $row->code],
            ['key' => 'type', 'label' => __('Type'), 'accessor' => fn ($row) => $row->type],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $row->type === 'fixed' ? $row->amount : $row->percentage],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $row->currency_code],
            ['key' => 'employee_deductions_count', 'label' => __('Employees'), 'accessor' => fn ($row) => $row->employee_deductions_count ?? 0],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    public function analytics(): JsonResponse
    {
        $companyId = session('current_company_id');
        $deductionBase = Deduction::query();
        $assignmentBase = EmployeeDeduction::query()
            ->join('deductions', 'deductions.id', '=', 'employee_deduction.deduction_id')
            ->join('employees', 'employees.id', '=', 'employee_deduction.employee_id')
            ->where('deductions.company_id', $companyId)
            ->where('employees.company_id', $companyId);

        return response()->json([
            'data' => [
                'total' => (clone $deductionBase)->count(),
                'active' => (clone $deductionBase)->where('status', 'active')->count(),
                'fixed' => (clone $deductionBase)->where('type', 'fixed')->count(),
                'percentage' => (clone $deductionBase)->where('type', 'percentage')->count(),
                'recurring' => (clone $deductionBase)->where('is_recurring', true)->count(),
                'pretax' => (clone $deductionBase)->where('is_pretax', true)->count(),
                'total_assignments' => (clone $assignmentBase)->count(),
                'by_currency' => (clone $deductionBase)->where('type', 'fixed')->selectRaw('currency_code, sum(amount) as total')->groupBy('currency_code')->pluck('total', 'currency_code'),
                'assignment_totals' => (clone $assignmentBase)->selectRaw("coalesce(employee_deduction.currency_code, deductions.currency_code, 'USD') as currency, sum(coalesce(employee_deduction.amount, deductions.amount, 0)) as total")->groupBy('currency')->pluck('total', 'currency'),
                'monthly_trend' => (clone $assignmentBase)
                    ->selectRaw("substr(coalesce(employee_deduction.start_date, employee_deduction.created_at), 1, 7) as month, coalesce(employee_deduction.currency_code, deductions.currency_code, 'USD') as currency, sum(coalesce(employee_deduction.amount, deductions.amount, 0)) as amount")
                    ->whereRaw("coalesce(employee_deduction.start_date, employee_deduction.created_at) >= ?", [now()->subMonths(12)->startOfMonth()->toDateString()])
                    ->groupBy('month', 'currency')
                    ->orderBy('month')
                    ->get(),
                'type_distribution' => (clone $assignmentBase)->selectRaw('deductions.name as label, count(*) as value')->groupBy('deductions.name')->orderByDesc('value')->get(),
                'currency_distribution' => (clone $assignmentBase)->selectRaw("coalesce(employee_deduction.currency_code, deductions.currency_code, 'USD') as label, count(*) as value")->groupBy('label')->orderByDesc('value')->get(),
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        $query = Deduction::select(['id', 'name', 'code', 'type', 'amount', 'currency_code']);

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

        $deductions = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $deductions]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules());

        $deduction = Deduction::create($validated);

        $this->logAudit('created', $deduction, null, $deduction->getAttributes());

        return response()->json([
            'message' => __('Deduction created successfully'),
            'data' => $deduction,
        ], 201);
    }

    public function show(Deduction $deduction): JsonResponse
    {
        $deduction->load(['employeeDeductions.employee']);

        $this->logAudit('viewed', $deduction);

        return response()->json(['data' => $deduction]);
    }

    public function update(Request $request, Deduction $deduction): JsonResponse
    {
        $validated = $request->validate($this->validationRules($deduction));

        $oldValues = $deduction->getAttributes();

        $deduction->update($validated);

        $this->logAudit('updated', $deduction, $oldValues, $deduction->fresh()->getAttributes());

        return response()->json([
            'message' => __('Deduction updated successfully'),
            'data' => $deduction->fresh(),
        ]);
    }

    public function destroy(Deduction $deduction): JsonResponse
    {
        // Never hard-delete a deduction that already reached processed
        // payslips — items link by type+name only, so match this type's
        // name on payslips of employees who hold an assignment.
        $used = PayslipItem::where('type', 'deduction')
            ->where('name', $deduction->name)
            ->whereHas('payslip', fn ($q) => $q
                ->where('company_id', $deduction->company_id)
                ->whereIn('employee_id', $deduction->employeeDeductions()->select('employee_id'))
                ->where('status', '!=', 'draft'))
            ->exists();
        if ($used) {
            abort(422, "\"{$deduction->name}\" already appears on processed payslips — deactivate it (set status to inactive) instead of deleting, so history stays intact.");
        }

        $oldValues = $deduction->getAttributes();
        $deductionName = $deduction->name;

        // Capture affected employees before the cascade deletes the assignments.
        $employeeIds = $deduction->employeeDeductions()->pluck('employee_id')->unique()->all();

        DB::transaction(function () use ($deduction, $oldValues, $deductionName) {
            $deduction->delete();
            $this->logAudit('deleted', null, $oldValues, null, $deductionName);
        });

        // Re-sync every affected employee's draft payslips so the removed
        // assignments (and any stale snapshot items) are rebuilt.
        foreach ($employeeIds as $employeeId) {
            $this->payslipSyncService->syncForEmployee($employeeId);
        }

        return response()->json(['message' => __('Deduction deleted successfully')]);
    }

    /**
     * Single source of truth for the deduction type form's rules — the
     * assistant's get_form_schema tool reads this same method, so the two
     * never diverge.
     */
    public function validationRules(?Deduction $deduction = null): array
    {
        $code = \App\Support\TenantRule::unique('deductions', 'code');
        if ($deduction) {
            $code->ignore($deduction->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', $code],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['fixed', 'percentage'])],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency_code' => ['required', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($deduction?->currency_code)],
            'calculation_base' => ['required', Rule::in(['basic_salary', 'gross_salary'])],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    private function logAudit(string $action, ?Deduction $deduction, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $deduction?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'deduction',
            'action' => $action,
            'subject_type' => 'Deduction',
            'subject_id' => $deduction?->id,
            'subject_name' => $subjectName ?? ($deduction?->name ?? null),
            'description' => $this->buildDescription($action, $deduction?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $deductionName): string
    {
        $name = $deductionName ?? 'Unknown deduction';

        return match ($action) {
            'created' => "Created deduction \"{$name}\"",
            'updated' => "Updated deduction \"{$name}\"",
            'deleted' => "Deleted deduction \"{$name}\"",
            'viewed' => "Viewed deduction \"{$name}\"",
            default => "{$action} deduction \"{$name}\"",
        };
    }
}
