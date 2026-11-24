<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Support\AccountingPoster;
use App\Support\Idempotent;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PosRegisterController extends Controller
{
    use ExportsTable, SortsTable;

    /**
     * Open a new register for the current user + branch.
     */
    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opening_float' => ['nullable', 'numeric', 'min:0'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule()],
            'branch_id' => ['nullable', 'integer', 'min:0'], // '0' = Head Office sentinel
            'opening_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // A register always runs at a location: explicit branch_id wins
        // ('0' = Head Office, gated by assertCanViewCompanyLevel), else the
        // session's working branch. Branch-restricted users must pin a
        // location; company-level users may open a Head Office drawer
        // (branch_id NULL) while working on "All Branches".
        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        $hasBranches = \App\Models\Branch::where('company_id', session('current_company_id'))
            ->where('is_active', true)
            ->exists();

        if ($hasBranches && $branchId === null && BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before opening a register.'),
                'branch_required' => true,
            ], 422);
        }

        // The register's settlement account holds THIS location's cash —
        // a foreign-branch till would post journals onto the wrong ledger.
        AccountingPoster::assertPaymentAccountForBranch($validated['payment_account_id'] ?? null, $branchId);

        // One OPEN register per user+location. The check and the insert run
        // under a row lock on the user's open registers so two concurrent
        // "Open Register" clicks cannot both pass the check.
        $register = DB::transaction(function () use ($validated, $branchId) {
            $existing = PosRegister::where('user_id', Auth::id())
                ->where('status', 'OPEN')
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return null;
            }

            $register = PosRegister::create([
                'register_no' => PosRegister::generateRegisterNo(),
                'user_id' => Auth::id(),
                'status' => 'OPEN',
                'opened_at' => now(),
                'branch_id' => $branchId,
                'opening_float' => $validated['opening_float'] ?? 0,
                'payment_account_id' => $validated['payment_account_id'] ?? null,
                'opening_notes' => $validated['opening_notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->logRegisterAudit('opened', $register, null, $register->getAttributes());

            return $register;
        });

        if (! $register) {
            return response()->json([
                'message' => __('You already have an open register at this location. Close it before opening a new one.'),
            ], 422);
        }

        return response()->json([
            'message' => __('Register opened successfully'),
            'data' => $register->load(['user:id,name', 'branch:id,name']),
        ], 201);
    }

    /**
     * Get the active register for the current user.
     */
    public function active(): JsonResponse
    {
        $register = PosRegister::getActiveForUser();
        if (!$register) {
            return response()->json(['data' => null], 200);
        }

        $summary = $this->computeRegisterSummary($register);
        return response()->json(['data' => array_merge($register->toArray(), $summary)]);
    }

    /**
     * Close the active register.
     */
    public function close(Request $request, PosRegister $posRegister): JsonResponse
    {
        if ($posRegister->status !== 'OPEN') {
            return response()->json(['message' => __('Register is already closed.')], 422);
        }

        if ((int) $posRegister->user_id !== Auth::id()) {
            return response()->json(['message' => __('You can only close your own register.')], 422);
        }

        $validated = $request->validate([
            'closing_cash_count' => ['required', 'numeric', 'min:0'],
            'closing_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $summary = $this->computeRegisterSummary($posRegister);
        $expectedCash = $summary['expected_cash'];
        $closingCash = (float) $validated['closing_cash_count'];
        $variance = round($closingCash - $expectedCash, 4);

        // Compare-and-set on status: a second concurrent close finds no OPEN
        // row to flip and must not post a second variance journal. The flip,
        // the variance journal, and the audit row commit atomically — a
        // journal failure must not leave a closed register with no posting.
        $closed = DB::transaction(function () use ($posRegister, $closingCash, $expectedCash, $variance, $summary, $validated) {
            $flipped = PosRegister::whereKey($posRegister->id)
                ->where('status', 'OPEN')
                ->update([
                    'status' => 'CLOSED',
                    'closed_at' => now(),
                    'closing_cash_count' => $closingCash,
                    'expected_cash' => $expectedCash,
                    'variance' => $variance,
                    'total_sales' => $summary['total_sales'],
                    'total_cash_sales' => $summary['total_cash_sales'],
                    'total_refunds' => $summary['total_refunds'],
                    'total_payouts' => $summary['total_payouts'],
                    'total_payins' => $summary['total_payins'],
                    'closing_notes' => $validated['closing_notes'] ?? null,
                ]);

            if ($flipped === 0) {
                return 0;
            }

            app(AccountingPoster::class)->postRegisterVariance($posRegister->fresh());

            $this->logRegisterAudit('closed', $posRegister->fresh(), null, [
                'closing_cash_count' => $closingCash,
                'expected_cash' => $expectedCash,
                'variance' => $variance,
                'total_sales' => $summary['total_sales'],
                'total_cash_sales' => $summary['total_cash_sales'],
                'total_refunds' => $summary['total_refunds'],
                'total_payouts' => $summary['total_payouts'],
                'total_payins' => $summary['total_payins'],
            ]);

            return 1;
        });

        if ($closed === 0) {
            return response()->json(['message' => __('Register is already closed.')], 422);
        }

        return response()->json([
            'message' => __('Register closed successfully'),
            'data' => $posRegister->fresh()->load(['user:id,name', 'branch:id,name']),
        ]);
    }

    /**
     * List all registers (history).
     */
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = PosRegister::query()
            ->select('pos_registers.*')
            ->leftJoin('users as register_users', 'pos_registers.user_id', '=', 'register_users.id')
            ->leftJoin('branches as register_branches', 'pos_registers.branch_id', '=', 'register_branches.id')
            ->with(['user:id,name', 'branch:id,name']);

        if ($request->filled('status')) {
            $query->where('pos_registers.status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->where('pos_registers.opened_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('pos_registers.opened_at', '<=', $request->date_to . ' 23:59:59');
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('pos_registers.branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('pos_registers.branch_id', $branchId);
            }
        }

        if ($request->filled('user_id')) {
            $query->where('pos_registers.user_id', $request->user_id);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('pos_registers.register_no', 'like', "%{$search}%")
                    ->orWhere('pos_registers.opening_notes', 'like', "%{$search}%")
                    ->orWhere('pos_registers.closing_notes', 'like', "%{$search}%")
                    ->orWhere('register_users.name', 'like', "%{$search}%")
                    ->orWhere('register_branches.name', 'like', "%{$search}%")
                    ->orWhere('register_branches.code', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'register_no' => 'pos_registers.register_no',
            'status' => 'pos_registers.status',
            'user_name' => 'register_users.name',
            'branch_name' => 'register_branches.name',
            'opened_at' => 'pos_registers.opened_at',
            'closed_at' => 'pos_registers.closed_at',
            'opening_float' => 'pos_registers.opening_float',
            'total_cash_sales' => 'pos_registers.total_cash_sales',
            'total_payins' => 'pos_registers.total_payins',
            'total_payouts' => 'pos_registers.total_payouts',
            'expected_cash' => 'pos_registers.expected_cash',
            'closing_cash_count' => 'pos_registers.closing_cash_count',
            'variance' => 'pos_registers.variance',
        ], 'pos_registers.opened_at');

        if ($request->filled('export')) {
            $rows = $this->hydrateOpenRegisters($query->get());
            if ($response = $this->maybeExport($request, $rows, $this->exportColumns(), 'registry-report', 'Registry Report')) {
                return $response;
            }
        }

        $perPage = TableParams::perPage($request, 25);
        $registers = $query->paginate($perPage);
        $registers->setCollection($this->hydrateOpenRegisters($registers->getCollection()));

        return response()->json($registers);
    }

    private function hydrateOpenRegisters($registers)
    {
        return $registers->transform(function ($register) {
            if ($register->status === 'OPEN') {
                $summary = $this->computeRegisterSummary($register);
                $register->expected_cash = $summary['expected_cash'];
                $register->total_sales = $summary['total_sales'];
                $register->total_cash_sales = $summary['total_cash_sales'];
                $register->total_payins = $summary['total_payins'];
                $register->total_payouts = $summary['total_payouts'];
            }
            return $register;
        });
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'register_no', 'label' => __('Register #'), 'accessor' => fn($row) => $row->register_no],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'user_name', 'label' => __('Cashier'), 'accessor' => fn($row) => $row->user->name ?? ''],
            ['name' => 'branch_name', 'label' => __('Branch'), 'accessor' => fn($row) => $row->branch->name ?? ''],
            ['name' => 'opened_at', 'label' => __('Opened'), 'accessor' => fn($row) => $row->opened_at],
            ['name' => 'closed_at', 'label' => __('Closed'), 'accessor' => fn($row) => $row->closed_at],
            ['name' => 'opening_float', 'label' => __('Opening Float'), 'accessor' => fn($row) => $row->opening_float],
            ['name' => 'total_cash_sales', 'label' => __('Cash Sales'), 'accessor' => fn($row) => $row->total_cash_sales],
            ['name' => 'total_payins', 'label' => __('Pay-ins'), 'accessor' => fn($row) => $row->total_payins],
            ['name' => 'total_payouts', 'label' => __('Payouts'), 'accessor' => fn($row) => $row->total_payouts],
            ['name' => 'expected_cash', 'label' => __('Expected Cash'), 'accessor' => fn($row) => $row->expected_cash],
            ['name' => 'closing_cash_count', 'label' => __('Counted Cash'), 'accessor' => fn($row) => $row->closing_cash_count],
            ['name' => 'variance', 'label' => __('Variance'), 'accessor' => fn($row) => $row->variance],
        ];
    }

    /**
     * Summary for the registry report KPIs.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = PosRegister::query();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->where('opened_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('opened_at', '<=', $request->date_to . ' 23:59:59');
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('branch_id', $branchId);
            }
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        $total = $query->count();
        $openCount = (clone $query)->where('status', 'OPEN')->count();
        $closedCount = (clone $query)->where('status', 'CLOSED')->count();

        $totalOpeningFloat = (float) (clone $query)->sum('opening_float');
        $totalCashSales = (float) (clone $query)->sum('total_cash_sales');
        $totalPayins = (float) (clone $query)->sum('total_payins');
        $totalPayouts = (float) (clone $query)->sum('total_payouts');

        // For closed registers, sum the stored variance
        $closedQuery = (clone $query)->where('status', 'CLOSED');
        $totalVariance = (float) $closedQuery->sum('variance');
        $totalExpectedCash = (float) $closedQuery->sum('expected_cash');
        $totalClosingCash = (float) $closedQuery->sum('closing_cash_count');

        return response()->json([
            'data' => [
                'total_registers' => $total,
                'open_count' => $openCount,
                'closed_count' => $closedCount,
                'total_opening_float' => $totalOpeningFloat,
                'total_cash_sales' => $totalCashSales,
                'total_payins' => $totalPayins,
                'total_payouts' => $totalPayouts,
                'total_expected_cash' => $totalExpectedCash,
                'total_closing_cash' => $totalClosingCash,
                'total_variance' => $totalVariance,
            ],
        ]);
    }

    /**
     * Show a single register with summary.
     */
    public function show(PosRegister $posRegister): JsonResponse
    {
        $summary = $this->computeRegisterSummary($posRegister);
        $posRegister->load(['user:id,name', 'branch:id,name', 'movements.creator:id,name']);

        return response()->json([
            'data' => array_merge($posRegister->toArray(), $summary),
        ]);
    }

    /**
     * Add a PAYIN or PAYOUT movement.
     */
    public function addMovement(Request $request, PosRegister $posRegister): JsonResponse
    {
        if ($posRegister->status !== 'OPEN') {
            return response()->json(['message' => __('Cannot add movements to a closed register.')], 422);
        }

        if ((int) $posRegister->user_id !== Auth::id()) {
            return response()->json(['message' => __('You can only modify your own register.')], 422);
        }

        if ($existing = Idempotent::existing(PosRegisterMovement::class, $request, ['register_id' => $posRegister->id])) {
            return $this->movementResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'type' => ['required', 'in:PAYIN,PAYOUT'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($posRegister->branch_id === null ? null : (int) $posRegister->branch_id)],
            'contra_account_id' => ['nullable', AccountingPoster::accountRule()],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        // Cash leaving the drawer without a stated purpose is unauditable —
        // payouts always need a reason.
        if ($validated['type'] === 'PAYOUT'
            && trim((string) ($validated['reason'] ?? '')) === '') {
            return response()->json([
                'message' => __('A reason is required for cash payouts.'),
            ], 422);
        }

        $movement = Idempotent::run($request, PosRegisterMovement::class, fn () => DB::transaction(function () use ($request, $validated, $posRegister) {
            // Serialize movements on this drawer so two concurrent payouts
            // cannot both pass the expected-cash check.
            $register = PosRegister::whereKey($posRegister->id)->lockForUpdate()->firstOrFail();

            // A drawer can't dispense cash it doesn't hold.
            if ($validated['type'] === 'PAYOUT') {
                $expectedCash = $this->computeRegisterSummary($register)['expected_cash'];
                if ((float) $validated['amount'] > $expectedCash + 0.0001) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Payout of :p1 exceeds the cash currently in the drawer (:p2).', ['p1' => $validated['amount'], 'p2' => $expectedCash]),
                    ], 422));
                }
            }

            $movement = PosRegisterMovement::create([
                ...Idempotent::attribute($request),
                'register_id' => $posRegister->id,
                'branch_id' => $posRegister->branch_id,
                'payment_account_id' => $validated['payment_account_id'] ?? null,
                'contra_account_id' => $validated['contra_account_id'] ?? null,
                'type' => $validated['type'],
                'amount' => $validated['amount'],
                'reason' => $validated['reason'] ?? null,
                'created_by' => Auth::id(),
            ]);

            app(AccountingPoster::class)->postRegisterMovement($movement);

            $this->logAudit('register_' . strtolower($movement->type), $register, $movement);

            return $movement;
        }), ['register_id' => $posRegister->id]);

        return $this->movementResponse($movement, ! $movement->wasRecentlyCreated);
    }

    /**
     * Register lifecycle audits — open/close are the cash-control events:
     * who opened a drawer with what float, and who closed it counted vs
     * expected (the variance is the fraud signal).
     */
    private function logRegisterAudit(string $action, PosRegister $register, ?array $oldValues, ?array $newValues): void
    {
        $descriptions = [
            'opened' => "Register {$register->register_no} opened with float {$register->opening_float}",
            'closed' => "Register {$register->register_no} closed — counted {$register->closing_cash_count}, expected {$register->expected_cash}, variance {$register->variance}",
        ];

        AuditLog::create([
            'company_id' => $register->company_id ?? session('current_company_id'),
            'branch_id' => $register->branch_id,
            'user_id' => Auth::id(),
            'module' => 'pos_register',
            'action' => $action,
            'subject_type' => 'PosRegister',
            'subject_id' => $register->id,
            'subject_name' => $register->register_no,
            'description' => $descriptions[$action] ?? "Register {$register->register_no} {$action}",
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Cash movements are how a drawer gets drained — every pay-in/payout
     * writes an audit row with the amount, reason, actor, and register.
     */
    private function logAudit(string $action, PosRegister $register, PosRegisterMovement $movement): void
    {
        AuditLog::create([
            'company_id' => $movement->company_id ?? session('current_company_id'),
            'branch_id' => $register->branch_id,
            'user_id' => Auth::id(),
            'module' => 'pos_register',
            'action' => $action,
            'subject_type' => 'PosRegisterMovement',
            'subject_id' => $movement->id,
            'subject_name' => $register->register_no,
            'description' => "{$movement->type} of {$movement->amount} on register {$register->register_no}",
            'old_values' => null,
            'new_values' => $movement->getAttributes() + [
                'register_no' => $register->register_no,
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function movementResponse(PosRegisterMovement $movement, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => $movement->type === 'PAYIN' ? 'Cash added to register' : 'Cash removed from register',
            'replayed' => $replayed,
            'data' => $movement,
        ], 201);
    }

    /**
     * Compute the running summary for a register.
     */
    private function computeRegisterSummary(PosRegister $register): array
    {
        $openingFloat = (float) $register->opening_float;

        // Total sales (grand_total) for completed sales linked to this register
        $totalSales = (float) Sale::where('register_id', $register->id)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->sum('grand_total');

        // Cash payments for sales linked to this register
        $totalCashSales = (float) SalePayment::whereHas('sale', function ($q) use ($register) {
            $q->where('register_id', $register->id)
              ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
        })->whereIn('payment_method', ['CASH', 'CASH_UNLINKED'])->sum('amount');

        // Cash refunds paid out of this drawer — refunds linked directly to
        // the register, or refunds for sales originally rung up on it.
        $totalRefunds = (float) \App\Models\POSbot\SaleRefund::where(function ($q) use ($register) {
            $q->where('register_id', $register->id)
                ->orWhereHas('originalSale', fn ($s) => $s->where('register_id', $register->id));
        })->whereIn('payment_method', ['CASH', 'CASH_UNLINKED'])->sum('amount');

        // Movements
        $totalPayins = (float) PosRegisterMovement::where('register_id', $register->id)
            ->where('type', 'PAYIN')->sum('amount');
        $totalPayouts = (float) PosRegisterMovement::where('register_id', $register->id)
            ->where('type', 'PAYOUT')->sum('amount');

        // Cash paid OUT of this drawer to suppliers / for expenses —
        // register-linked on the payment rows (cash payouts require an
        // open drawer, so these always carry register_id when cash).
        $totalPurchasePayouts = (float) PurchasePayment::where('register_id', $register->id)
            ->whereIn('payment_method', PosRegister::CASH_METHODS)->sum('amount');
        $totalExpensePayouts = (float) ExpensePayment::where('register_id', $register->id)
            ->whereIn('payment_method', PosRegister::CASH_METHODS)->sum('amount');

        $expectedCash = round(
            $openingFloat + $totalCashSales - $totalRefunds + $totalPayins
                - $totalPayouts - $totalPurchasePayouts - $totalExpensePayouts,
            4
        );

        return [
            'total_sales' => $totalSales,
            'total_cash_sales' => $totalCashSales,
            'total_refunds' => $totalRefunds,
            'total_payins' => $totalPayins,
            'total_payouts' => $totalPayouts,
            'total_purchase_payouts' => $totalPurchasePayouts,
            'total_expense_payouts' => $totalExpensePayouts,
            'expected_cash' => $expectedCash,
        ];
    }
}
