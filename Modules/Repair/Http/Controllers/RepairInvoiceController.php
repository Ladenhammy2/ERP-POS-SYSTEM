<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\StockMovement;
use App\Support\AccountingPoster;
use App\Models\POSbot\PosRegister;
use App\Support\BackdatePolicy;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Services\JobSheetService;
use Modules\Repair\Services\RepairInvoiceService;
use App\Support\TableParams;

class RepairInvoiceController extends Controller
{
    use ExportsTable;
    use SortsTable;

    protected function indexExportColumns(): array
    {
        return [
            ['key' => 'invoice_no', 'label' => __('Invoice')],
            ['key' => 'job_sheet_no', 'label' => __('Job Sheet')],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'sale_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'grand_total', 'label' => __('Total'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => __('Balance'), 'format' => 'money'],
            ['key' => 'payment_status', 'label' => __('Payment')],
            ['key' => 'due_date', 'label' => __('Due Date'), 'format' => 'date'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Sale::query()
            ->join('rep_job_sheets as job_sheets', 'sales.id', '=', 'job_sheets.sale_id')
            ->leftJoin('customers as customers', 'sales.customer_id', '=', 'customers.id')
            ->with(['customer:id,name,code,phone'])
            ->select('sales.*', 'job_sheets.job_sheet_no as job_sheet_no');

        if ($request->filled('payment_status')) {
            $query->where('sales.payment_status', $request->get('payment_status'));
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('sales.branch_id', $request->branch_id);
        }
        if ($request->filled('from')) {
            $query->whereDate('sales.sale_date', '>=', $request->get('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('sales.sale_date', '<=', $request->get('to'));
        }
        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('sales.invoice_no', 'like', "%{$search}%")
                    ->orWhere('customers.name', 'like', "%{$search}%")
                    ->orWhere('job_sheets.job_sheet_no', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'invoice_no' => 'sales.invoice_no',
            'job_sheet_no' => 'job_sheets.job_sheet_no',
            'customer' => 'customers.name',
            'sale_date' => 'sales.sale_date',
            'grand_total' => 'sales.grand_total',
            'balance_due' => 'sales.balance_due',
            'payment_status' => 'sales.payment_status',
            'due_date' => 'sales.due_date',
        ], 'sales.sale_date', 'desc');

        if (in_array($request->input('export'), ['csv', 'json', 'pdf', 'print'], true)) {
            abort_unless(Auth::user()->hasPermission('repair.export'), 403, 'Exporting repair records requires the repair.export permission.');
            \Modules\Repair\Services\RepairAudit::log('repair_invoices_exported', null,
                'Repair invoices exported ('.$request->input('export').')', null, [
                    'format' => $request->input('export'),
                    'rows' => (clone $query)->count(),
                    'filters' => $request->except(['export', 'page']),
                ], 'RepairInvoiceExport', 'Repair invoices');

            if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns(), 'repair-invoices', 'Repair Invoices')) {
                return $resp;
            }
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    /**
     * Convert a job sheet to a core Sale — guarded against double-billing.
     */
    public function store(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        // Replayed submission (double-click, network retry) — return the
        // invoice this request already created instead of billing again.
        if ($existing = Idempotent::existing(Sale::class, $request)) {
            return $this->invoiceResponse($existing, $jobSheet, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.product_id' => ['required_with:items', \App\Support\TenantRule::exists('products')],
            'items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.01', 'max:999999.9999'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0', 'max:99999999.9999'],
            'items.*.discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'charges' => ['nullable', 'array', 'max:10'],
            'charges.*.kind' => ['required_with:charges', 'in:labor,diagnostic'],
            'charges.*.amount' => ['required_with:charges', 'numeric', 'min:0', 'max:99999999.9999'],
            'charges.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'payments' => ['nullable', 'array', 'max:20'],
            'payments.*.method' => ['required_with:payments', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payments.*.date' => ['nullable', 'date'],
            'payments.*.payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(),
                AccountingPoster::paymentAccountBranchRule($jobSheet->branch_id)],
            'payments.*.reference_no' => ['nullable', 'string', 'max:255'],
            'payments.*.notes' => ['nullable', 'string', 'max:500'],
            'exclude_part_ids' => ['nullable', 'array', 'max:500'],
            'exclude_part_ids.*' => ['integer', 'min:1'],
            'parts_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        // Payment dates rewrite the daily/Z reports — past dates are gated;
        // cash must land in the collector's open drawer (422
        // register_required otherwise) so the Z-report counts it.
        foreach ($validated['payments'] ?? [] as $payment) {
            BackdatePolicy::assert($payment['date'] ?? null, 'payment date');
            if ((float) ($payment['amount'] ?? 0) > 0) {
                PosRegister::assertDrawerForCash($payment['method']);
            }
        }

        $sale = Idempotent::run($request, Sale::class, fn () => RepairInvoiceService::createFromJob(
            $jobSheet,
            $validated['items'] ?? [],
            $validated['charges'] ?? [],
            $validated['payments'] ?? [],
            $validated
        ));

        if ($sale->wasRecentlyCreated) {
            \Modules\Repair\Services\RepairAudit::log('invoice_created', $sale,
                "Repair invoice {$sale->invoice_no} created for {$jobSheet->job_sheet_no}: total {$sale->grand_total}, paid {$sale->amount_paid}",
                null, $sale->getAttributes(), 'Sale', $sale->invoice_no);
        }

        return $this->invoiceResponse($sale, $jobSheet, ! $sale->wasRecentlyCreated);
    }

    private function invoiceResponse(Sale $sale, RepJobSheet $jobSheet, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Invoice :invoice :state for :job.', ['invoice' => $sale->invoice_no, 'state' => $replayed ? __('already created') : __('created'), 'job' => $jobSheet->job_sheet_no]),
            'replayed' => $replayed,
            'data' => $sale->load(['items.product:id,name,sku', 'payments', 'customer:id,name,code']),
        ], $replayed ? 200 : 201);
    }

    /**
     * Collect a payment against the linked sale — same write path the core
     * SalePaymentController uses, so ledger/accounting/notifications align.
     */
    public function collectPayment(Request $request, Sale $sale): JsonResponse
    {
        $this->assertRepairSale($sale);

        if ($existing = Idempotent::existing(SalePayment::class, $request, ['sale_id' => $sale->id])) {
            return response()->json([
                'message' => __('Payment already recorded.'),
                'replayed' => true,
                'data' => $existing,
                'sale' => $sale->fresh(),
            ], 200);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.9999'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(),
                AccountingPoster::paymentAccountBranchRule($sale->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        // Past dates move money into closed days/Z-reports — gated.
        BackdatePolicy::assert($validated['payment_date'], 'payment date');

        $amount = (float) $validated['amount'];
        $isCash = in_array($validated['payment_method'], PosRegister::CASH_METHODS, true);

        // Cash must enter the collector's open drawer (422 register_required
        // otherwise) — a drawer-free cash payment reconciles nowhere.
        $register = PosRegister::assertDrawerForCash($validated['payment_method']);

        $payment = Idempotent::run($request, SalePayment::class, fn () => DB::transaction(function () use ($request, $sale, $validated, $amount, $isCash, $register) {
            // Balance is read under the sale row lock so two concurrent
            // collections can't both see the full balance.
            $locked = Sale::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->whereKey($sale->id)->lockForUpdate()->first();
            if (! $locked || $locked->trashed()) {
                throw new HttpResponseException(response()->json(['message' => __('This invoice has been voided.')], 422));
            }

            $grandTotal = (float) $locked->grand_total;
            $balanceDue = max(0, $grandTotal - (float) $locked->amount_paid);

            if ($balanceDue <= 0) {
                throw new HttpResponseException(response()->json(['message' => __('This sale is already fully paid.')], 422));
            }
            if (! $isCash && $amount > $balanceDue + 0.0001) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Payment amount (:amount) exceeds remaining balance due (:balance). Overpayment is only allowed for cash payments.', ['amount' => $amount, 'balance' => $balanceDue]),
                ], 422));
            }

            $applied = min($amount, $balanceDue);
            $payment = SalePayment::create([
                ...Idempotent::attribute($request),
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id,
                'payment_no' => SalePayment::generatePaymentNo(),
                'sale_id' => $locked->id,
                'payment_date' => $validated['payment_date'],
                'amount' => $applied,
                'tendered_amount' => $amount,
                'change_given' => round($amount - $applied, 4),
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id']
                    ?? ($validated['payment_method'] === 'CASH' ? $register?->payment_account_id : null),
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
                'collected_by' => Auth::id(),
            ]);

            $totalPaid = (float) SalePayment::withoutGlobalScopes()->where('sale_id', $locked->id)->sum('amount');
            $updates = [
                'amount_paid' => $totalPaid,
                'balance_due' => round(max(0, $grandTotal - $totalPaid), 4),
                'payment_status' => $totalPaid <= 0 ? 'UNPAID' : ($totalPaid >= $grandTotal - 0.0001 ? 'PAID' : 'PARTIALLY_PAID'),
            ];
            // Z-reports reconcile cash via sales.register_id — a sale billed
            // without a drawer is attributed to the drawer that took the cash.
            if ($register && $locked->register_id === null) {
                $updates['register_id'] = $register->id;
            }
            $locked->update($updates);

            app(AccountingPoster::class)->postSalePayment($payment);

            \App\Models\HRMbot\AuditLog::create([
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id,
                'user_id' => Auth::id(),
                'module' => 'repair',
                'action' => 'payment_recorded',
                'subject_type' => 'Sale',
                'subject_id' => $locked->id,
                'subject_name' => $locked->invoice_no,
                'description' => "Payment {$payment->payment_no} of {$applied} ({$validated['payment_method']}) on repair invoice {$locked->invoice_no}",
                'new_values' => $payment->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $payment;
        }), ['sale_id' => $sale->id]);

        if (! $payment->wasRecentlyCreated) {
            return response()->json(['message' => __('Payment already recorded.'), 'replayed' => true, 'data' => $payment, 'sale' => $sale->fresh()], 200);
        }

        app(\App\Support\NotificationDispatcher::class)->trigger('sale_payment_received', $payment->fresh());

        return response()->json([
            'message' => __('Payment recorded.'),
            'data' => $payment,
            'sale' => $sale->fresh(),
        ], 201);
    }

    /**
     * Void the linked sale: restore stock with compensating SALE_REVERSAL
     * movements (the POS_SALE history is kept), void the sale + payment
     * journals, soft-delete the sale, then unlink the job sheet so it can
     * be re-billed.
     *
     * Fraud guards: a dedicated permission (outside the repair.invoices
     * namespace, so repair.invoices.manage does not imply it), a mandatory
     * reason, creator ≠ voider, and no live payments — collected money
     * must be reversed through the audited sale-payment delete first, so
     * cash can never disappear with the invoice.
     */
    public function void(Request $request, Sale $sale): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $reason = trim($validated['reason']);
        $jobSheet = $this->assertRepairSale($sale);

        if ((int) $sale->created_by === (int) Auth::id() && ! Auth::user()->hasPermission('repair.manage')) {
            return response()->json(['message' => __('You cannot void an invoice you created — ask a manager.')], 422);
        }

        $oldValues = null;

        DB::transaction(function () use ($sale, $jobSheet, $reason, &$oldValues) {
            // Serialize concurrent voids / payments — the loser sees the
            // trashed row and is rejected, so stock is never restored twice.
            // withoutGlobalScopes also drops SoftDeletes, so a concurrently
            // trashed row is still found (and rejected) here.
            $locked = Sale::withoutGlobalScopes()
                ->where('company_id', $sale->company_id)
                ->whereKey($sale->id)->lockForUpdate()->first();
            if (! $locked || $locked->trashed()) {
                throw new HttpResponseException(response()->json(['message' => __('This invoice has already been voided.')], 422));
            }

            // Unscoped: a session-branch narrow must never hide a payment
            // and let a paid invoice through.
            // Applied deposits (DEPOSIT) are reversed back onto the deposit
            // below; only fresh money collected on the invoice blocks a void.
            $paid = SalePayment::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->where('sale_id', $locked->id)
                ->where('payment_method', '!=', 'DEPOSIT')
                ->sum('amount');
            if ((float) $paid > 0.0001) {
                throw new HttpResponseException(response()->json([
                    'message' => __('This invoice has collected payments (:amount). Reverse each payment from the sale\'s payment history first so the cash refund is recorded, then void.', ['amount' => round((float) $paid, 2)]),
                    'has_payments' => true,
                ], 422));
            }

            $oldValues = $locked->getAttributes();
            $locked->load('items.product');

            // Restore at the location the stock was actually deducted from
            // (the POS_SALE movement), not the sale's session-derived branch.
            $deductions = StockMovement::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->where('reference_no', $locked->invoice_no)
                ->where('reference_type', 'SALE')
                ->where('movement_type', 'POS_SALE')
                ->get(['product_id', 'branch_id', 'unit_cost'])
                ->keyBy('product_id');

            foreach ($locked->items as $item) {
                $product = $item->product;
                if (! $product || ! $product->track_stock) {
                    continue;
                }
                $qty = (float) $item->quantity;
                $deduction = $deductions->get($item->product_id);
                $branchId = $deduction ? $deduction->branch_id : ($jobSheet->branch_id ?? $locked->branch_id);

                if ($item->batch_id) {
                    ProductBatch::find($item->batch_id)?->addQuantity($qty);
                }
                $stock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $stock->addQuantity($qty);
                $stock->refresh();

                StockMovement::log([
                    'company_id' => $locked->company_id,
                    'product_id' => $item->product_id,
                    'batch_id' => $item->batch_id,
                    'branch_id' => $branchId,
                    'movement_type' => 'SALE_REVERSAL',
                    'reference_no' => $locked->invoice_no,
                    'reference_type' => 'SALE',
                    'party_name' => $jobSheet->customer?->name ?? 'Walk-in Customer',
                    'original_qty' => (float) $stock->quantity - $qty,
                    'quantity_delta' => $qty,
                    'new_qty' => (float) $stock->quantity,
                    'unit_cost' => (float) ($deduction->unit_cost ?? $item->unit_cost ?? 0),
                    'notes' => "Repair invoice void: {$locked->invoice_no} ({$jobSheet->job_sheet_no}) — {$reason}",
                ]);
            }

            // Sale document journal + every payment journal.
            app(AccountingPoster::class)->voidSale($locked, "Repair invoice {$locked->invoice_no} voided: {$reason}");

            // Deposit money returns to the deposits (re-billable / refundable).
            \Modules\Repair\Services\RepairDepositService::unapplyForSale($locked);

            $jobSheet->update(['sale_id' => null]);
            $jobSheet->parts()->where('status', 'used')->update(['status' => 'allocated']);
            // The returned units go back into the job's reservation — the
            // workshop still intends to use them on the reopened job.
            \Modules\Repair\Services\RepairStock::reserveAllAllocated($jobSheet);
            JobSheetService::logStatus($jobSheet, $jobSheet->status_id, $jobSheet->status_id, "Invoice {$locked->invoice_no} voided: {$reason}");

            $locked->delete();

            // Fail-closed: no audit row → the void rolls back.
            \App\Models\HRMbot\AuditLog::create([
                'company_id' => $locked->company_id,
                'branch_id' => $locked->branch_id,
                'user_id' => Auth::id(),
                'module' => 'repair',
                'action' => 'invoice_voided',
                'subject_type' => 'Sale',
                'subject_id' => $locked->id,
                'subject_name' => $locked->invoice_no,
                'description' => "Repair invoice {$locked->invoice_no} ({$jobSheet->job_sheet_no}) voided: {$reason}",
                'old_values' => $oldValues,
                'new_values' => ['reason' => $reason, 'job_sheet_no' => $jobSheet->job_sheet_no],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        });

        return response()->json(['message' => __('Invoice :invoice voided — job sheet is billable again.', ['invoice' => $sale->invoice_no])]);
    }

    /**
     * Print the invoice — delegates to the core sale PDF so the document is
     * identical to a POS invoice (branding, currency, layout), but gated on
     * repair.invoices.view so repair-only users never need sales.print.
     */
    public function printInvoice(Sale $sale)
    {
        $this->assertRepairSale($sale);

        return app(\App\Http\Controllers\POSbot\SaleController::class)->pdf($sale);
    }

    /**
     * Send the invoice to the customer via the Notifications dispatcher
     * (no-op when the module is absent).
     */
    public function sendNotification(Request $request, Sale $sale): JsonResponse
    {
        $this->assertRepairSale($sale);

        $validated = $request->validate([
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['in:email,sms,whatsapp'],
        ]);

        if (! app()->bound('notifications.dispatcher')) {
            return response()->json(['message' => __('Notifications module is not installed.')], 422);
        }

        $sale->loadMissing('customer');
        $result = app('notifications.dispatcher')->sendManual(
            'new_sale',
            $sale,
            $validated['channels'],
            [
                'email' => $sale->customer?->email,
                'phone' => $sale->customer?->phone,
            ]
        );

        return response()->json(['message' => __('Notification queued.'), 'data' => $result]);
    }

    private function assertRepairSale(Sale $sale): RepJobSheet
    {
        $jobSheet = RepJobSheet::withoutGlobalScopes()
            ->where('company_id', $sale->company_id)
            ->where('sale_id', $sale->id)
            ->first();

        abort_unless($jobSheet, 404, 'Not a repair invoice.');

        return $jobSheet;
    }
}
