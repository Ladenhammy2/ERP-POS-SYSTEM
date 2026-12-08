<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\AuditLog;
use App\Services\HRMbot\PayslipSyncService;
use App\Support\AccountingPoster;
use App\Support\BranchScope;
use App\Support\NumberSequence;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TableParams;

class PayslipController extends Controller
{
    use ExportsTable, SortsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
    ) {}
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = Payslip::with(['employee.department', 'payrollPeriod', 'items'])
            ->select('payslips.*')
            ->leftJoin('employees', 'employees.id', '=', 'payslips.employee_id')
            ->leftJoin('payroll_periods', 'payroll_periods.id', '=', 'payslips.payroll_period_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('payslips.payslip_number', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('payroll_periods.name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('payslips.employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('payroll_period_id')) {
            $query->where('payslips.payroll_period_id', $request->integer('payroll_period_id'));
        }
        if ($request->filled('status')) {
            $query->where('payslips.status', $request->input('status'));
        }
        if ($request->filled('currency_code')) {
            $query->where('payslips.currency_code', $request->input('currency_code'));
        }

        $this->applySort($query, $request, [
            'payslip_number' => 'payslips.payslip_number',
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'payroll_period' => 'payroll_periods.name',
            'gross_pay' => 'payslips.gross_pay',
            'net_pay' => 'payslips.net_pay',
            'status' => 'payslips.status',
            'created_at' => 'payslips.created_at',
        ], 'payslips.created_at', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'payslips', 'Payslips')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'payslip_number', 'label' => __('Payslip #'), 'accessor' => fn($row) => $row->payslip_number],
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'payroll_period', 'label' => __('Period'), 'accessor' => fn($row) => $row->payrollPeriod?->name],
            ['name' => 'gross_pay', 'label' => __('Gross'), 'accessor' => fn($row) => trim($row->gross_pay . ' ' . $row->currency_code)],
            ['name' => 'allowances', 'label' => __('Allowances'), 'accessor' => fn($row) => trim($row->total_allowances . ' ' . $row->currency_code)],
            ['name' => 'deductions', 'label' => __('Deductions'), 'accessor' => fn($row) => trim($row->total_deductions . ' ' . $row->currency_code)],
            ['name' => 'net_pay', 'label' => __('Net Pay'), 'accessor' => fn($row) => trim($row->net_pay . ' ' . $row->currency_code)],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'pay_date', 'label' => __('Pay Date'), 'accessor' => fn($row) => $row->pay_date],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        // The money leaves the employee's branch — the payment account must
        // match it or be company-level (same contract as the posting gate).
        $paymentAccountBranch = Employee::find($request->integer('employee_id'))?->branch_id;

        $validated = $request->validate($this->payslipValidationRules($paymentAccountBranch));

        // Prevent duplicate: one payslip per employee per payroll period
        $existing = Payslip::where('employee_id', $validated['employee_id'])
            ->where('payroll_period_id', $validated['payroll_period_id'])
            ->exists();

        if ($existing) {
            return response()->json([
                'message' => __('A payslip already exists for this employee in the selected payroll period.'),
            ], 409);
        }

        // Inactive periods take no new payslips — same gate as generate().
        if (PayrollPeriod::findOrFail($validated['payroll_period_id'])->status !== 'active') {
            return response()->json([
                'message' => __('Cannot create a payslip in an inactive payroll period.'),
            ], 422);
        }

        $employee = Employee::findOrFail($validated['employee_id']);
        if ($employee->status !== 'active') {
            return response()->json([
                'message' => __('Only active employees can be processed — :name is :status.', ['name' => $employee->name, 'status' => $employee->status]),
            ], 422);
        }

        return DB::transaction(function () use ($validated, $employee) {
            $payslipNumber = $this->generatePayslipNumber();

            $payslip = Payslip::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee->branch_id,
                'payroll_period_id' => $validated['payroll_period_id'] ?? null,
                'payslip_number' => $payslipNumber,
                'basic_salary' => $validated['basic_salary'],
                'currency_code' => $validated['currency_code'],
                'basic_salary_2' => $validated['basic_salary_2'] ?? 0,
                'currency_code_2' => $validated['currency_code_2'] ?? null,
                'tax_amount' => $validated['tax_amount'] ?? 0,
                'tax_amount_2' => $validated['tax_amount_2'] ?? 0,
                'pay_date' => $validated['pay_date'] ?? null,
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id'] ?? null,
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'generated_at' => now(),
                'created_by' => Auth::id(),
            ]);

            if (!empty($validated['items'])) {
                foreach ($validated['items'] as $item) {
                    $payslip->items()->create([
                        'type' => $item['type'],
                        'branch_id' => $payslip->branch_id,
                        'name' => $item['name'],
                        'amount' => $item['amount'],
                        'currency_code' => $item['currency_code'],
                        'is_percentage' => $item['is_percentage'] ?? false,
                        'calculation_base' => $item['calculation_base'] ?? null,
                        // Unmarked rows are treated as manual — auto rows are
                        // flagged by the form's assignment autofill.
                        'is_manual' => $item['is_manual'] ?? true,
                    ]);
                }
            }

            $payslip->recalculate();

            $this->logAudit('created', $payslip, null, $payslip->fresh()->getAttributes());

            return response()->json([
                'message' => __('Payslip created successfully'),
                'data' => $payslip->load(['employee.department', 'payrollPeriod', 'items']),
            ], 201);
        });
    }

    public function show(Payslip $payslip): JsonResponse
    {
        $this->logAudit('viewed', $payslip);

        return response()->json([
            'data' => $payslip->load(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    /**
     * Edit-form payload — same shape as show() but deliberately unaudited:
     * loading the record to edit it isn't a "viewed" event, and the
     * eventual save writes the real `updated` audit row.
     */
    public function edit(Payslip $payslip): JsonResponse
    {
        return response()->json([
            'data' => $payslip->load(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    public function update(Request $request, Payslip $payslip): JsonResponse
    {
        if (in_array($payslip->status, ['paid', 'cancelled'])) {
            return response()->json([
                'message' => __('Cannot edit a paid or cancelled payslip'),
            ], 403);
        }

        $paymentAccountBranch = Employee::find($request->integer('employee_id'))?->branch_id;

        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'payroll_period_id' => ['required', \App\Support\TenantRule::existsForBranch('payroll_periods')],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['required', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($payslip->currency_code)],
            'basic_salary_2' => ['nullable', 'numeric', 'min:0'],
            'currency_code_2' => ['nullable', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($payslip->currency_code_2)],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_amount_2' => ['nullable', 'numeric', 'min:0'],
            'pay_date' => ['nullable', 'date'],
            'payment_method' => ['required', 'in:bank_transfer,cash,cheque,mobile_money'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($paymentAccountBranch)],
            // Edits never move the lifecycle — approve / mark-paid are the
            // only governed transitions (with their permission + SoD checks).
            'status' => ['sometimes', 'in:' . $payslip->status],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array', 'max:500'],
            'items.*.type' => ['required', 'in:allowance,deduction'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],
            'items.*.currency_code' => ['required', 'string', 'size:3'],
            'items.*.is_manual' => ['nullable', 'boolean'],
        ]);

        // Same dedup as store, excluding self — an edit can change the
        // employee/period pair and must not collide with another payslip.
        $existing = Payslip::where('employee_id', $validated['employee_id'])
            ->where('payroll_period_id', $validated['payroll_period_id'])
            ->where('id', '!=', $payslip->id)
            ->exists();

        if ($existing) {
            return response()->json([
                'message' => __('A payslip already exists for this employee in the selected payroll period.'),
            ], 409);
        }

        // A payslip may not be moved into an inactive period; one already
        // sitting in one stays editable so it can be corrected or moved out.
        if ((int) $validated['payroll_period_id'] !== (int) $payslip->payroll_period_id
            && PayrollPeriod::findOrFail($validated['payroll_period_id'])->status !== 'active') {
            return response()->json([
                'message' => __('Cannot move a payslip into an inactive payroll period.'),
            ], 422);
        }

        $oldValues = $payslip->getAttributes();
        $employee = Employee::findOrFail($validated['employee_id']);

        DB::transaction(function () use ($validated, $payslip, $request, $employee, $oldValues) {
            $payslip->update([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee->branch_id,
                'payroll_period_id' => $validated['payroll_period_id'] ?? null,
                'basic_salary' => $validated['basic_salary'],
                'currency_code' => $validated['currency_code'],
                'basic_salary_2' => $validated['basic_salary_2'] ?? 0,
                'currency_code_2' => $validated['currency_code_2'] ?? null,
                'tax_amount' => $validated['tax_amount'] ?? 0,
                'tax_amount_2' => $validated['tax_amount_2'] ?? 0,
                'pay_date' => $validated['pay_date'] ?? $payslip->pay_date,
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id'] ?? null,
                'status' => $payslip->status,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($request->has('items')) {
                $payslip->items()->delete();
                foreach ($validated['items'] as $item) {
                    $payslip->items()->create([
                        'type' => $item['type'],
                        'branch_id' => $payslip->branch_id,
                        'name' => $item['name'],
                        'amount' => $item['amount'],
                        'currency_code' => $item['currency_code'],
                        'is_percentage' => $item['is_percentage'] ?? false,
                        'calculation_base' => $item['calculation_base'] ?? null,
                        'is_manual' => $item['is_manual'] ?? true,
                    ]);
                }
            }

            $payslip->recalculate();

            // Keep the ledger in sync with the (unchanged) status — editing
            // an approved payslip's amounts must re-post its accrual. paid
            // and cancelled payslips can't reach update() (403 above), so
            // no payment posting ever happens here. Runs inside the same
            // transaction: PostingService::safely commits its failure flag
            // atomically with the operation, and accounting.required's 422
            // genuinely rolls the edit back.
            $poster = app(AccountingPoster::class);
            if ($payslip->status === 'approved') {
                $poster->postPayslipAccrual($payslip->fresh());
            } else {
                $poster->voidSource('payslip_accrual', $payslip->id, $payslip->company_id, 'Payslip ' . $payslip->payslip_number . ' ' . $payslip->status);
            }

            $this->logAudit('updated', $payslip, $oldValues, $payslip->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Payslip updated successfully'),
            'data' => $payslip->fresh(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    public function destroy(Payslip $payslip): JsonResponse
    {
        if ($payslip->status === 'paid') {
            return response()->json(['message' => __('Cannot delete a paid payslip')], 403);
        }

        $oldValues = $payslip->getAttributes();
        $payslipNumber = $payslip->payslip_number;

        DB::transaction(function () use ($payslip, $payslipNumber, $oldValues) {
            app(AccountingPoster::class)->voidSource('payslip_accrual', $payslip->id, $payslip->company_id, "Payslip {$payslipNumber} deleted");

            $payslip->delete();

            $this->logAudit('deleted', null, $oldValues, null, $payslipNumber);
        });

        return response()->json(['message' => __('Payslip deleted successfully')]);
    }

    public function approve(Payslip $payslip): JsonResponse
    {
        if ($payslip->status !== 'draft') {
            return response()->json(['message' => __('Only draft payslips can be approved')], 403);
        }

        // F5 segregation of duties — the approver must not be the user who
        // generated the payslip. payslip.manage is the deliberate bypass;
        // legacy rows (NULL creator) stay approvable by anyone holding
        // payslip.approve.
        if ($payslip->created_by !== null
            && (int) $payslip->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('payslip.manage')) {
            return response()->json(['message' => __('You cannot approve a payslip you generated.')], 422);
        }

        $oldValues = $payslip->getAttributes();

        // A non-base leg needs a configured company rate — getExchangeRate()
        // falls back to 1.0 for unconfigured currencies, which would freeze a
        // phantom rate onto the payslip and post raw cross-currency sums to
        // the ledger. And a single fx_rate can't describe two foreign legs.
        $company = \App\Models\Company::withoutGlobalScopes()->find($payslip->company_id);
        $baseCurrency = $company?->default_currency_code ?? 'USD';
        $foreignLegs = collect([$payslip->currency_code, $payslip->currency_code_2])
            ->filter(fn ($c) => $c && $c !== $baseCurrency)
            ->unique()
            ->values();

        if ($foreignLegs->count() > 1) {
            return response()->json([
                'message' => __('Payslip has two non-base currencies — one leg must be in the company default currency.'),
            ], 422);
        }
        if ($foreignLegs->isNotEmpty()) {
            $code = $foreignLegs->first();
            $rate = $company?->exchange_rates[$code] ?? null;
            if (empty($rate['rate_to_base']) && empty($rate['base_to_rate'])) {
                return response()->json([
                    'message' => __('Exchange rate for :currency is not configured — set it in company currency settings before approving.', ['currency' => $code]),
                ], 422);
            }
        }

        DB::transaction(function () use ($payslip, $oldValues, $company) {
            $fxRate = $payslip->fx_rate;
            if (!$fxRate && $company) {
                if ($payslip->currency_code_2 && $payslip->currency_code_2 !== $company->default_currency_code) {
                    $fxRate = $company->getExchangeRate($payslip->currency_code_2);
                } elseif ($payslip->currency_code && $payslip->currency_code !== $company->default_currency_code) {
                    $fxRate = $company->getExchangeRate($payslip->currency_code);
                }
            }

            $payslip->update([
                'status' => 'approved',
                'pay_date' => $payslip->pay_date ?? now(),
                'fx_rate' => $fxRate,
            ]);

            app(AccountingPoster::class)->postPayslipAccrual($payslip->fresh());

            $this->logAudit('approved', $payslip, $oldValues, $payslip->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Payslip approved successfully'),
            'data' => $payslip->fresh(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    /**
     * Un-approve: approved → draft. The posted accrual journal is voided
     * via a mirror reversal — the original stays 'voided' and linked, so
     * payroll expense/payable unwind with the audit trail intact and a
     * re-approval posts a fresh accrual. Paid payslips can't reach draft:
     * the money already moved — cancel() owns that unwind.
     */
    public function returnToDraft(Payslip $payslip): JsonResponse
    {
        if ($payslip->status !== 'approved') {
            return response()->json(['message' => __('Only approved payslips can be returned to draft')], 403);
        }

        // Same segregation of duties as approve()/cancel() — undoing an
        // approval reverses a posted journal, so the generator can't
        // unwind their own run. payslip.manage is the deliberate bypass.
        if ($payslip->created_by !== null
            && (int) $payslip->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('payslip.manage')) {
            return response()->json(['message' => __('You cannot return a payslip you generated to draft.')], 422);
        }

        $oldValues = $payslip->getAttributes();

        DB::transaction(function () use ($payslip, $oldValues) {
            app(AccountingPoster::class)->voidSource(
                'payslip_accrual',
                $payslip->id,
                $payslip->company_id,
                "Payslip {$payslip->payslip_number} returned to draft"
            );

            // fx_rate is stamped by approve() — clear it so re-approval
            // re-resolves the company rate. pay_date stays: it may be
            // user-entered and remains editable on the draft form.
            $payslip->update([
                'status' => 'draft',
                'fx_rate' => null,
            ]);

            $this->logAudit('returned_to_draft', $payslip, $oldValues, $payslip->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Payslip returned to draft'),
            'data' => $payslip->fresh(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    public function markPaid(Request $request, Payslip $payslip): JsonResponse
    {
        if ($payslip->status !== 'approved') {
            return response()->json(['message' => __('Only approved payslips can be marked as paid')], 403);
        }

        $validated = $request->validate([
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($payslip->branch_id)],
            'payment_account_id_2' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($payslip->branch_id)],
        ]);

        $oldValues = $payslip->getAttributes();

        DB::transaction(function () use ($payslip, $validated, $oldValues) {
            $payslip->update([
                'status' => 'paid',
                'pay_date' => $payslip->pay_date ?? now(),
                'payment_account_id' => $validated['payment_account_id'] ?? $payslip->payment_account_id,
                'payment_account_id_2' => $validated['payment_account_id_2'] ?? $payslip->payment_account_id_2,
            ]);

            app(AccountingPoster::class)->postPayslipPayment($payslip->fresh());

            $this->logAudit('updated', $payslip, $oldValues, $payslip->fresh()->getAttributes(), null, 'Marked payslip as paid');
        });

        return response()->json([
            'message' => __('Payslip marked as paid'),
            'data' => $payslip->fresh(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    public function cancel(Payslip $payslip): JsonResponse
    {
        if ($payslip->status === 'cancelled') {
            return response()->json(['message' => __('Payslip is already cancelled')], 403);
        }

        // Approved/paid cancellations reverse posted journals, so the same
        // maker-checker as approve applies — the generator can't void their
        // own run. payslip.manage is the deliberate bypass. Drafts post no
        // journal, so a plain payslip.cancel holder may clear them.
        if ($payslip->status !== 'draft'
            && $payslip->created_by !== null
            && (int) $payslip->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('payslip.manage')) {
            return response()->json(['message' => __('You cannot cancel a payslip you generated.')], 422);
        }

        $oldValues = $payslip->getAttributes();

        DB::transaction(function () use ($payslip, $oldValues) {
            $poster = app(AccountingPoster::class);
            $memo = "Payslip {$payslip->payslip_number} cancelled";

            if ($payslip->status === 'paid') {
                $poster->voidSource('payslip_payment', $payslip->id, $payslip->company_id, $memo);
            }
            if (in_array($payslip->status, ['approved', 'paid'])) {
                $poster->voidSource('payslip_accrual', $payslip->id, $payslip->company_id, $memo);
            }

            $payslip->update(['status' => 'cancelled']);

            $this->logAudit('cancelled', $payslip, $oldValues, $payslip->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Payslip cancelled successfully'),
            'data' => $payslip->fresh(['employee.department', 'payrollPeriod', 'items']),
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payroll_period_id' => ['required', \App\Support\TenantRule::existsForBranch('payroll_periods')],
            'employee_ids' => ['nullable', 'array', 'max:2000'],
            'employee_ids.*' => [\App\Support\TenantRule::existsForBranch('employees')],
        ]);

        $period = PayrollPeriod::findOrFail($validated['payroll_period_id']);

        if ($period->status !== 'active') {
            return response()->json([
                'message' => __('Cannot generate payslips into an inactive payroll period.'),
            ], 422);
        }

        $employeeQuery = Employee::where('status', 'active');
        if (!empty($validated['employee_ids'])) {
            $employeeQuery->whereIn('id', $validated['employee_ids']);
        }
        $employees = $employeeQuery->get();

        $created = 0;
        $skipped = 0;
        $droppedItems = [];

        DB::transaction(function () use ($employees, $period, &$created, &$skipped, &$droppedItems) {
            foreach ($employees as $employee) {
                $existing = Payslip::where('employee_id', $employee->id)
                    ->where('payroll_period_id', $period->id)
                    ->first();

                if ($existing) {
                    $skipped++;
                    continue;
                }

                $payslip = Payslip::create([
                    'employee_id' => $employee->id,
                    'branch_id' => $employee->branch_id,
                    'payroll_period_id' => $period->id,
                    'payslip_number' => $this->generatePayslipNumber(),
                    'basic_salary' => $employee->salary_1 ?? 0,
                    'currency_code' => $employee->currency_1 ?? 'USD',
                    'basic_salary_2' => $employee->salary_2 ?? 0,
                    'currency_code_2' => $employee->currency_2 ?? null,
                    'tax_amount' => 0,
                    'tax_amount_2' => 0,
                    'pay_date' => null,
                    'payment_method' => 'bank_transfer',
                    'status' => 'draft',
                    'generated_at' => now(),
                    'created_by' => Auth::id(),
                ]);

                // Auto-populate items from the employee's assignments —
                // the same populate+recalculate PayslipSyncService runs
                // for regenerate (single implementation, incl. the
                // gross_salary percentage base).
                $this->payslipSyncService->syncPayslip($payslip, $employee);
                foreach ($this->payslipSyncService->skipped() as $item) {
                    $droppedItems[] = $item + ['employee' => $employee->name, 'employee_id' => $employee->id];
                }
                $created++;
            }
        });

        return response()->json([
            'message' => __('Generated :p1 payslip(s), skipped :p2 existing.', ['p1' => $created, 'p2' => $skipped]),
            'data' => ['created' => $created, 'skipped' => $skipped, 'dropped_items' => $droppedItems],
        ]);
    }

    /**
     * Re-sync draft payslips from current employee allowances and deductions.
     * Only payslips with status 'draft' are affected.
     */
    public function regenerate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payroll_period_id' => ['nullable', \App\Support\TenantRule::existsForBranch('payroll_periods')],
            'employee_ids' => ['nullable', 'array', 'max:2000'],
            'employee_ids.*' => [\App\Support\TenantRule::existsForBranch('employees')],
        ]);

        if (!empty($validated['payroll_period_id'])) {
            $targetPeriod = PayrollPeriod::findOrFail($validated['payroll_period_id']);
            if ($targetPeriod->status !== 'active') {
                return response()->json([
                    'message' => __('Cannot regenerate payslips in an inactive payroll period.'),
                ], 422);
            }
        }

        $query = Payslip::where('status', 'draft')
            // Closed periods freeze their drafts — only active (or legacy
            // unperioded) payslips re-sync.
            ->where(function ($q) {
                $q->whereNull('payroll_period_id')
                    ->orWhereHas('payrollPeriod', fn ($p) => $p->where('status', 'active'));
            })
            // Only active employees are processed — leavers' drafts are
            // settled manually, not auto-synced.
            ->whereHas('employee', fn ($q) => $q->where('status', 'active'));

        if (!empty($validated['payroll_period_id'])) {
            $query->where('payroll_period_id', $validated['payroll_period_id']);
        }

        if (!empty($validated['employee_ids'])) {
            $query->whereIn('employee_id', $validated['employee_ids']);
        }

        $payslips = $query->get();
        $synced = 0;
        $droppedItems = [];

        DB::transaction(function () use ($payslips, &$synced, &$droppedItems) {
            foreach ($payslips as $payslip) {
                $this->payslipSyncService->syncPayslip($payslip);
                foreach ($this->payslipSyncService->skipped() as $item) {
                    $droppedItems[] = $item + ['employee' => $payslip->employee?->name, 'employee_id' => $payslip->employee_id];
                }
                $synced++;
            }
        });

        return response()->json([
            'message' => __('Regenerated :p1 draft payslip(s) from current allowances and deductions.', ['p1' => $synced]),
            'data' => ['synced' => $synced, 'dropped_items' => $droppedItems],
        ]);
    }

    /**
     * Single source of truth for the payslip form's rules — the assistant's
     * get_form_schema tool reads this same method, so the two never diverge.
     * $paymentAccountBranch mirrors what store() computes from employee_id.
     */
    public function payslipValidationRules(?int $paymentAccountBranch = null): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            // Required — an unperioded payslip dodges the dedup guard and
            // the assignment date-windowing, so every payslip must belong
            // to a period (legacy NULL rows are grandfathered).
            'payroll_period_id' => ['required', \App\Support\TenantRule::existsForBranch('payroll_periods')],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'currency_code' => ['required', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode()],
            'basic_salary_2' => ['nullable', 'numeric', 'min:0'],
            'currency_code_2' => ['nullable', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode()],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_amount_2' => ['nullable', 'numeric', 'min:0'],
            'pay_date' => ['nullable', 'date'],
            'payment_method' => ['required', 'in:bank_transfer,cash,cheque,mobile_money'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($paymentAccountBranch)],
            // Payslips are born as drafts — forward transitions go through
            // the governed approve / mark-paid endpoints, never the form.
            'status' => ['sometimes', 'in:draft'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array', 'max:500'],
            'items.*.type' => ['required', 'in:allowance,deduction'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],
            'items.*.currency_code' => ['required', 'string', 'size:3'],
            'items.*.is_manual' => ['nullable', 'boolean'],
        ];
    }

    private function logAudit(string $action, ?Payslip $payslip, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $payslip?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'payslip',
            'action' => $action,
            'subject_type' => 'Payslip',
            'subject_id' => $payslip?->id,
            'subject_name' => $subjectName ?? ($payslip?->payslip_number ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $payslip?->payslip_number ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $payslipNumber): string
    {
        $name = $payslipNumber ?? 'Unknown payslip';

        return match ($action) {
            'created' => "Created payslip \"{$name}\"",
            'updated' => "Updated payslip \"{$name}\"",
            'deleted' => "Deleted payslip \"{$name}\"",
            'viewed' => "Viewed payslip \"{$name}\"",
            'approved' => "Approved payslip \"{$name}\"",
            'returned_to_draft' => "Returned payslip \"{$name}\" to draft",
            default => "{$action} payslip \"{$name}\"",
        };
    }

    public function pdf(Payslip $payslip)
    {
        // Draft payslips are still mutable and cancelled ones are voided —
        // neither is printable; the PDF exists only once approved.
        if (! in_array($payslip->status, ['approved', 'paid'], true)) {
            abort(422, __('Only approved or paid payslips can be printed.'));
        }

        $payslip->load(['employee.department', 'payrollPeriod', 'items', 'company']);

        [$logoBase64, $logoMime] = $this->loadBrandingAsset(
            $payslip->company ? ($payslip->company->getAttributes()['logo_path'] ?? null) : null,
            'logos',
            'image/png',
        );

        $pdf = Pdf::loadView('payslips.pdf', [
            'payslip' => $payslip,
            'company' => $payslip->company,
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
        ]);

        return $pdf->stream("payslip-{$payslip->payslip_number}.pdf");
    }

    private function generatePayslipNumber(): string
    {
        $year = now()->year;
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "hrmbot.payslip:{$companyId}:{$year}",
            (new Payslip)->getTable(),
            'payslip_number',
            "PAY-{$year}-",
            ['company_id' => $companyId]
        );

        return 'PAY-' . $year . '-' . str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    private function loadBrandingAsset(?string $rawPath, string $folder, string $defaultMime): array
    {
        if (!$rawPath) {
            return [null, $defaultMime];
        }

        $relativePath = $this->normalizeBrandingAssetPath($rawPath, $folder);
        $fullPath = public_path($relativePath);

        if (!file_exists($fullPath)) {
            $fullPath = storage_path('app/public/' . $relativePath);
        }

        if (!file_exists($fullPath)) {
            return [null, $defaultMime];
        }

        $base64 = base64_encode(file_get_contents($fullPath));
        $mime = $defaultMime;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $fullPath);
        finfo_close($finfo);
        if ($detectedMime) {
            $mime = $detectedMime;
        }

        return [$base64, $mime];
    }

    private function normalizeBrandingAssetPath(string $path, string $folder): string
    {
        if (str_starts_with($path, '//')) {
            $path = 'https:' . $path;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            $path = parse_url($path, PHP_URL_PATH) ?: $path;
        }

        if (preg_match('#(?:^|/)storage/' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)
            || preg_match('#(?:^|/)' . preg_quote($folder, '#') . '/(.+)$#', $path, $matches)) {
            return $folder . '/' . $matches[1];
        }

        $path = ltrim($path, '/');
        $path = preg_replace('#^storage/#', '', $path);
        $path = preg_replace('#^public/#', '', $path);

        return $path;
    }
}
