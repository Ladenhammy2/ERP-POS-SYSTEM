<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Support\AccountingPoster;
use App\Support\CreditPolicy;
use App\Support\Idempotent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalePaymentController extends Controller
{
    public function index(Sale $sale): JsonResponse
    {
        $payments = $sale->payments()
            ->with(['creator:id,name', 'collector:id,name'])
            ->when(AccountingPoster::available(), fn ($q) => $q->with('paymentAccount:id,account_number,name'))
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'data' => $payments,
            // Refunds paid back against this invoice — listed as negative
            // rows so the ledger reconciles to amount_paid (which refunds
            // reduce at return-completion).
            'refunds' => $sale->refunds()
                ->with(['creator:id,name', 'salesReturn:id,return_number'])
                ->orderBy('refund_date', 'desc')
                ->orderBy('id', 'desc')
                ->get(),
            'summary' => [
                'grand_total' => (float) $sale->grand_total,
                'amount_paid' => (float) $sale->amount_paid,
                'balance_due' => (float) $sale->balance_due,
                'payment_status' => $sale->payment_status,
            ],
        ]);
    }

    public function store(Request $request, Sale $sale): JsonResponse
    {
        // Replayed submission — return the payment already recorded for
        // this request instead of collecting it twice.
        if ($existing = Idempotent::existing(SalePayment::class, $request, ['sale_id' => $sale->id])) {
            return $this->storeResponse($existing, $sale->fresh(), true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED,STORE_CREDIT'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($sale->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'collected_by' => $this->collectedByRule($sale),
        ]);

        // collected_by identifies whose drawer took the money — non-managers
        // can only attribute a payment to themselves.
        if (! empty($validated['collected_by'])
            && (int) $validated['collected_by'] !== (int) Auth::id()
            && ! Auth::user()->hasPermission('sales.manage')) {
            return response()->json([
                'message' => __('Attributing a payment to another collector requires the sales.manage permission.'),
            ], 403);
        }

        // Store credit is held per customer — a walk-in has none to spend.
        if ($validated['payment_method'] === 'STORE_CREDIT' && ! $sale->customer_id) {
            return response()->json([
                'message' => __('Store credit payments require a named customer on the sale.'),
            ], 422);
        }

        \App\Support\BackdatePolicy::assert($validated['payment_date'], 'payment date');

        $grandTotal = (float) $sale->grand_total;
        $currentPaid = (float) $sale->amount_paid;
        // Returned goods shrink what is owed — payments must bill against the
        // return-adjusted total, never the original invoice amount.
        $effectiveTotal = $this->effectiveTotal($sale);
        $balanceDue = max(0, $effectiveTotal - $currentPaid);
        $amount = (float) $validated['amount'];
        $isCash = in_array($validated['payment_method'], ['CASH', 'CASH_UNLINKED'], true);

        if ($balanceDue <= 0) {
            return response()->json([
                'message' => __('This sale is already fully paid.'),
            ], 422);
        }

        // Cash must enter an open drawer — otherwise it lands in no
        // register's expected-cash and reconciles nowhere.
        $activeRegister = null;
        if ($isCash) {
            $activeRegister = PosRegister::assertDrawerForCash($validated['payment_method']);
        }

        if (!$isCash && $amount > $balanceDue + 0.01) {
            return response()->json([
                'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2). Overpayment is only allowed for cash payments.', ['p1' => $amount, 'p2' => $balanceDue]),
            ], 422);
        }

        // The amount applied to the sale is capped at the balance due; any
        // excess cash tendered is recorded as change given to the customer.
        $appliedAmount = min($amount, $balanceDue);
        $changeGiven = round($amount - $appliedAmount, 4);

        try {
            $payment = Idempotent::run($request, SalePayment::class, fn () => DB::transaction(function () use ($request, $sale, $validated, $appliedAmount, $amount, $changeGiven, $effectiveTotal, $activeRegister) {
            $payment = SalePayment::create([
                ...Idempotent::attribute($request),
                'company_id' => $sale->company_id,
                'branch_id' => $sale->branch_id,
                'payment_no' => SalePayment::generatePaymentNo(),
                'sale_id' => $sale->id,
                'payment_date' => $validated['payment_date'],
                'amount' => $appliedAmount,
                'tendered_amount' => $amount,
                'change_given' => $changeGiven,
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_method'] === 'STORE_CREDIT'
                    ? null
                    : ($validated['payment_account_id']
                        ?? ($validated['payment_method'] === 'CASH' ? $activeRegister?->payment_account_id : null)),
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
                'collected_by' => $validated['collected_by'] ?? Auth::id(),
            ]);

            // Store credit redemption debits the customer's held balance —
            // insufficient credit aborts the whole payment transaction.
            if ($payment->payment_method === 'STORE_CREDIT' && $appliedAmount > 0) {
                app(\App\Services\POSbot\CustomerCreditService::class)->redeem(
                    $sale->customer,
                    $appliedAmount,
                    'sale_payment',
                    $payment->id,
                    "Store credit redeemed on {$sale->invoice_no}",
                    $sale->branch_id
                );
            }

            $totalPaid = (float) SalePayment::where('sale_id', $sale->id)->sum('amount');
            $balanceDue = round(max(0, $effectiveTotal - $totalPaid), 4);

            // Cash collected into this drawer must reconcile on its
            // Z-report — attribute register-less sales to the drawer that
            // physically received the money.
            if ($activeRegister && $sale->register_id === null) {
                $sale->register_id = $activeRegister->id;
            }
            $sale->amount_paid = $totalPaid;
            $sale->balance_due = $balanceDue;
            $sale->payment_status = $totalPaid <= 0 ? 'UNPAID' : ($totalPaid >= $effectiveTotal ? 'PAID' : 'PARTIALLY_PAID');
            $sale->save();

            app(AccountingPoster::class)->postSalePayment($payment);

            $this->logAudit('payment_recorded', $sale, $payment);

            return $payment;
            }), ['sale_id' => $sale->id]);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! $payment->wasRecentlyCreated) {
            return $this->storeResponse($payment, $sale->fresh(), true);
        }

        app(\App\Support\NotificationDispatcher::class)->trigger('sale_payment_received', $payment->fresh());

        return $this->storeResponse($payment, $sale->fresh(), false);
    }

    /**
     * Payments drawn from money held elsewhere (repair DEPOSIT, store
     * credit) cannot be edited here — the owning balance would drift.
     * Delete a STORE_CREDIT payment instead (its credit is restored);
     * DEPOSIT rows are reversed by their owning document.
     */
    private function denyDepositApplication(SalePayment $payment): ?JsonResponse
    {
        if ($payment->payment_method === 'STORE_CREDIT') {
            return response()->json([
                'message' => __('Store credit payments cannot be edited — delete it to restore the credit, or void the owning document.'),
                'deposit_application' => true,
            ], 422);
        }

        return $payment->payment_method === 'DEPOSIT'
            ? response()->json([
                'message' => __('This payment applies a customer deposit and is managed by its source document — void that document to reverse it.'),
                'deposit_application' => true,
            ], 422)
            : null;
    }

    private function storeResponse(SalePayment $payment, Sale $sale, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Payment recorded successfully.'),
            'replayed' => $replayed,
            'data' => $payment,
            'summary' => [
                'grand_total' => (float) $sale->grand_total,
                'amount_paid' => (float) $sale->amount_paid,
                'balance_due' => (float) $sale->balance_due,
                'change_given' => (float) $payment->change_given,
                'payment_status' => $sale->payment_status,
            ],
        ], 201);
    }

    public function update(Request $request, Sale $sale, SalePayment $payment): JsonResponse
    {
        if ((int) $payment->sale_id !== (int) $sale->id) {
            return response()->json(['message' => __('Payment does not belong to this sale.')], 404);
        }
        if ($deny = $this->denyDepositApplication($payment)) {
            return $deny;
        }

        $validated = $request->validate([
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule(), AccountingPoster::paymentAccountBranchRule($sale->branch_id)],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'collected_by' => $this->collectedByRule($sale),
        ]);

        if (! empty($validated['collected_by'])
            && (int) $validated['collected_by'] !== (int) Auth::id()
            && ! Auth::user()->hasPermission('sales.manage')) {
            return response()->json([
                'message' => __('Attributing a payment to another collector requires the sales.manage permission.'),
            ], 403);
        }

        \App\Support\BackdatePolicy::assert($validated['payment_date'], 'payment date');

        $effectiveTotal = $this->effectiveTotal($sale);
        $otherPaymentsTotal = (float) SalePayment::where('sale_id', $sale->id)
            ->where('id', '!=', $payment->id)
            ->sum('amount');
        $newAmount = (float) $validated['amount'];
        $projectedTotalPaid = $otherPaymentsTotal + $newAmount;

        if ($projectedTotalPaid > $effectiveTotal + 0.01) {
            $remaining = $effectiveTotal - $otherPaymentsTotal;
            return response()->json([
                'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $newAmount, 'p2' => $remaining]),
            ], 422);
        }

        // New cash on a register-less sale reconciles nowhere — gate it on the
        // same open drawer (or cash_without_register override) the create path
        // requires. Register-linked sales skip this: the money stays attributed
        // to the drawer that physically holds it, whatever the editor has open.
        $activeRegister = null;
        if (in_array($validated['payment_method'], ['CASH', 'CASH_UNLINKED'], true)
            && $sale->register_id === null) {
            $activeRegister = PosRegister::assertDrawerForCash($validated['payment_method']);
        }

        DB::transaction(function () use ($sale, $payment, $validated, $newAmount, $activeRegister, $effectiveTotal, $projectedTotalPaid) {
            // Serialize against concurrent payments/deletes on this sale.
            $sale->newQuery()->whereKey($sale->id)->lockForUpdate()->first();

            // Shrinking the payment re-extends credit — the restored due
            // must fit the customer's ceiling, same as checkout.
            CreditPolicy::assertCanExtend(
                $sale->customer_id,
                round(max(0, $effectiveTotal - $projectedTotalPaid), 4),
                $sale->id,
                (float) $sale->balance_due
            );

            $oldValues = $payment->getAttributes();

            $payment->update([
                'payment_date' => $validated['payment_date'],
                'amount' => $newAmount,
                'payment_method' => $validated['payment_method'],
                'payment_account_id' => $validated['payment_account_id'] ?? null,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'collected_by' => $validated['collected_by'] ?? $payment->collected_by,
            ]);

            if ($activeRegister && $sale->register_id === null) {
                $sale->register_id = $activeRegister->id;
            }
            $this->recalculateSaleTotals($sale);

            app(AccountingPoster::class)->postSalePayment($payment->fresh());

            $this->logAudit('payment_updated', $sale, $payment, $oldValues);
        });

        $payment->load(['creator:id,name', 'collector:id,name']);

        return response()->json([
            'message' => __('Payment updated successfully.'),
            'data' => $payment,
            'summary' => [
                'grand_total' => (float) $sale->grand_total,
                'amount_paid' => (float) $sale->amount_paid,
                'balance_due' => (float) $sale->balance_due,
                'payment_status' => $sale->payment_status,
            ],
        ]);
    }

    public function destroy(Sale $sale, SalePayment $payment): JsonResponse
    {
        if ((int) $payment->sale_id !== (int) $sale->id) {
            return response()->json(['message' => __('Payment does not belong to this sale.')], 404);
        }
        // STORE_CREDIT payments CAN be deleted — the credit is restored
        // below. DEPOSIT payments stay locked to their source document.
        if ($payment->payment_method === 'DEPOSIT') {
            return $this->denyDepositApplication($payment);
        }

        DB::transaction(function () use ($sale, $payment) {
            $sale->newQuery()->whereKey($sale->id)->lockForUpdate()->first();

            // Deleting a payment re-extends credit — the restored due
            // must fit the customer's ceiling, same as checkout.
            $effectiveTotal = $this->effectiveTotal($sale);
            $otherPaymentsTotal = (float) SalePayment::where('sale_id', $sale->id)
                ->where('id', '!=', $payment->id)->sum('amount');
            CreditPolicy::assertCanExtend(
                $sale->customer_id,
                round(max(0, $effectiveTotal - $otherPaymentsTotal), 4),
                $sale->id,
                (float) $sale->balance_due
            );

            $oldValues = $payment->getAttributes();

            // Deleting a store-credit redemption hands the money back to
            // the customer's held balance — same transaction as the row
            // delete so neither half can commit alone.
            if ($payment->payment_method === 'STORE_CREDIT' && $sale->customer) {
                app(\App\Services\POSbot\CustomerCreditService::class)->restore(
                    $sale->customer,
                    (float) $payment->amount,
                    'sale_payment_delete',
                    $payment->id,
                    "Store credit restored — payment {$payment->payment_no} deleted",
                    $sale->branch_id
                );
            }

            $payment->delete();

            $this->recalculateSaleTotals($sale);

            app(AccountingPoster::class)->voidSource('pos_sale_payment', $payment->id, $payment->company_id, "Sale payment {$payment->payment_no} deleted");

            $this->logAudit('payment_deleted', $sale, $payment, $oldValues);
        });

        return response()->json([
            'message' => __('Payment deleted successfully.'),
            'summary' => [
                'grand_total' => (float) $sale->grand_total,
                'amount_paid' => (float) $sale->amount_paid,
                'balance_due' => (float) $sale->balance_due,
                'payment_status' => $sale->payment_status,
            ],
        ]);
    }

    public function pdf(Sale $sale, SalePayment $payment)
    {
        if ((int) $payment->sale_id !== (int) $sale->id) {
            return response()->json(['message' => __('Payment does not belong to this sale.')], 404);
        }

        $payment->loadMissing([
            'sale.customer', 'sale.branch:id,name,code',
            'branch:id,name,code', 'creator:id,name', 'collector:id,name',
        ]);
        if (AccountingPoster::available()) {
            $payment->loadMissing('paymentAccount:id,name,account_number');
        }

        $company = Company::find($payment->company_id);
        $branding = $this->resolveCompanyBranding($company);

        $pdf = Pdf::loadView('sale-payments.receipt', [
            'payment' => $payment,
            'company' => $company,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'letterheadBase64' => $branding['letterheadBase64'],
            'letterheadMime' => $branding['letterheadMime'],
            'currencyCode' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
        ]);

        return $pdf->stream("receipt-{$payment->payment_no}.pdf");
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';
        $letterheadBase64 = null;
        $letterheadMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null, 'logos', $logoMime,
            );
            [$letterheadBase64, $letterheadMime] = $this->loadBrandingAsset(
                $company->getAttributes()['letterhead_path'] ?? null, 'letterheads', $letterheadMime,
            );
        }

        return [
            'logoBase64' => $logoBase64, 'logoMime' => $logoMime,
            'letterheadBase64' => $letterheadBase64, 'letterheadMime' => $letterheadMime,
        ];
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

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $fullPath);
        finfo_close($finfo);

        return [base64_encode(file_get_contents($fullPath)), $detectedMime ?: $defaultMime];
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

        return preg_replace('#^public/#', '', $path);
    }

    private function recalculateSaleTotals(Sale $sale): void
    {
        $effectiveTotal = $this->effectiveTotal($sale);
        $totalPaid = (float) SalePayment::where('sale_id', $sale->id)->sum('amount');
        $balanceDue = round(max(0, $effectiveTotal - $totalPaid), 4);

        $sale->amount_paid = $totalPaid;
        $sale->balance_due = $balanceDue;
        $sale->payment_status = $totalPaid <= 0 ? 'UNPAID' : ($totalPaid >= $effectiveTotal ? 'PAID' : 'PARTIALLY_PAID');
        $sale->save();
    }

    /**
     * What the sale can actually bill — the invoice total less returned
     * goods. Returns reduce the receivable; payments must never charge for
     * items the customer gave back.
     */
    private function effectiveTotal(Sale $sale): float
    {
        return max(0, (float) $sale->grand_total - (float) $sale->total_returned_amount);
    }

    /**
     * Money moves need non-repudiation: every payment mutation writes an
     * audit row carrying the full payment snapshot + the sale it belongs to.
     */
    private function logAudit(string $action, Sale $sale, SalePayment $payment, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $payment->company_id ?? session('current_company_id'),
            'branch_id' => $payment->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'sales',
            'action' => $action,
            'subject_type' => 'SalePayment',
            'subject_id' => $payment->id,
            'subject_name' => $payment->payment_no,
            'description' => "Payment {$payment->payment_no} {$action} on sale {$sale->invoice_no}",
            'old_values' => $oldValues,
            'new_values' => $payment->getAttributes() + [
                'sale_id' => $sale->id,
                'invoice_no' => $sale->invoice_no,
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * collected_by must reference a user of the payment's company — either a
     * direct company member or a user attached to one of its branches.
     */
    private function collectedByRule(Sale $sale): array
    {
        return ['nullable', Rule::exists('users', 'id')->where(function ($query) use ($sale) {
            $query->whereExists(function ($sub) use ($sale) {
                $sub->select(DB::raw(1))->from('company_user')
                    ->whereColumn('company_user.user_id', 'users.id')
                    ->where('company_user.company_id', $sale->company_id);
            })->orWhereExists(function ($sub) use ($sale) {
                $sub->select(DB::raw(1))->from('branch_user')
                    ->join('branches', 'branches.id', '=', 'branch_user.branch_id')
                    ->whereColumn('branch_user.user_id', 'users.id')
                    ->where('branches.company_id', $sale->company_id);
            });
        })];
    }
}
