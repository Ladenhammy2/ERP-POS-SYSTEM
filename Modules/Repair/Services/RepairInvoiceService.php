<?php

namespace Modules\Repair\Services;

use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\StockMovement;
use App\Support\AccountingPoster;
use App\Support\CreditPolicy;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Models\RepStatus;

/**
 * Converts a job sheet into a normal core Sale.
 *
 * Billing is deliberately NOT a parallel invoice engine: the Sale, its
 * SaleItems, SalePayments, stock movements, accounting postings and the
 * new_sale notification all go through the same code paths a POS sale
 * uses — so registers, reports, the customer ledger and Accounting see a
 * repair invoice exactly like any other sale. The one-way link lives on
 * rep_job_sheets.sale_id; the sales table is untouched.
 */
class RepairInvoiceService
{
    /**
     * @param  array  $items   sale lines: [{product_id, quantity, unit_price, discount_type, discount_value, tax_rate, batch_id?}]
     * @param  array  $charges service lines: [{kind: 'labor'|'diagnostic', amount, product_id?}]
     * @param  array  $payments [{method, amount, date, payment_account_id?, reference_no?, notes?}]
     */
    public static function createFromJob(RepJobSheet $jobSheet, array $items, array $charges, array $payments, array $flags = []): Sale
    {
        if ($jobSheet->sale_id) {
            throw new HttpResponseException(response()->json([
                'message' => __('An invoice (:invoice) already exists for job sheet :job.', ['invoice' => $jobSheet->sale?->invoice_no, 'job' => $jobSheet->job_sheet_no]),
            ], 422));
        }

        $settings = RepSetting::forCompany($jobSheet->company_id);
        $branchId = $jobSheet->branch_id ?: session('current_branch_id');

        // _job_part_id is an internal marker for "this line consumes a job
        // part" — never accept it from the caller.
        $items = array_map(fn ($i) => array_diff_key($i, ['_job_part_id' => true]), $items);

        // Map charges onto their service products — never stock-tracked.
        foreach ($charges as $charge) {
            $productId = $charge['product_id']
                ?? ($charge['kind'] === 'diagnostic' ? $settings->diagnostic_product_id : $settings->labor_product_id);
            if (! $productId) {
                continue; // no service product configured — skip the line
            }
            $items[] = [
                'product_id' => (int) $productId,
                'quantity' => 1,
                'unit_price' => (float) $charge['amount'],
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => (float) ($charge['tax_rate'] ?? 0),
                'notes' => $charge['kind'] === 'diagnostic'
                    ? "Diagnostic fee — {$jobSheet->job_sheet_no}"
                    : "Labor charge — {$jobSheet->job_sheet_no}",
            ];
        }

        // Allocated/used parts become invoice lines unless the caller
        // explicitly excluded the part (technician didn't use it).
        $excludePartIds = array_map('intval', $flags['exclude_part_ids'] ?? []);
        $jobSheet->loadMissing(['parts.product']);
        $excludedParts = [];
        foreach ($jobSheet->parts as $part) {
            if (! in_array($part->status, ['estimated', 'allocated'], true)) {
                continue; // used/cancelled lines are never re-billed
            }
            if (in_array((int) $part->id, $excludePartIds, true)) {
                $excludedParts[] = $part;
                continue;
            }
            $items[] = [
                'product_id' => $part->product_id,
                'quantity' => (float) ($part->quantity),
                'unit_price' => (float) $part->unit_price,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => (float) ($flags['parts_tax_rate'] ?? 0),
                '_job_part_id' => $part->id,
                // The allocated part's units are already reserved for this
                // job — billing converts the reservation to a deduction.
                '_reserved' => $part->status === 'allocated',
            ];
        }

        if ($items === []) {
            throw new HttpResponseException(response()->json([
                'message' => __('Nothing to invoice — add labor, diagnostic, or parts lines.'),
            ], 422));
        }

        // Pre-validate stock before opening the transaction (UX fast-path;
        // the authoritative check is the atomic decrement inside the tx).
        // Units this job already reserved count as available *to it* —
        // they're unavailable to everyone else only because we hold them.
        $ownReserved = collect($items)
            ->filter(fn ($i) => ! empty($i['_reserved']))
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum('quantity'));
        foreach ($items as $item) {
            $product = Product::find($item['product_id']);
            if (! $product || ! $product->track_stock) {
                continue;
            }
            $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
            // Only a billed allocated part may count its own reservation —
            // other lines must live on genuinely free stock.
            $availableToThisJob = (float) $masterStock->available_quantity
                + (! empty($item['_reserved']) ? (float) ($ownReserved[$item['product_id']] ?? 0) : 0);
            if ($availableToThisJob < (float) $item['quantity']) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Insufficient stock for product :name. Available: :available, Requested: :requested', ['name' => $product->name, 'available' => $masterStock->available_quantity, 'requested' => $item['quantity']]),
                ], 422));
            }
        }

        $invoiceDiscountType = $flags['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($flags['invoice_discount_value'] ?? 0);
        $orderTaxRate = (float) ($flags['order_tax_rate'] ?? 0);

        $sale = null;

        DB::transaction(function () use (
            $jobSheet, $items, $payments, $flags, $branchId, $settings, $excludedParts,
            $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRate, &$sale
        ) {
            // Double-billing guard: re-read the job under a row lock. Two
            // concurrent "Create Invoice" clicks both pass the pre-check;
            // the second blocks here until the first commits, then sees
            // sale_id and is rejected — one sale, one stock deduction.
            $lockedJob = RepJobSheet::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->whereKey($jobSheet->id)->lockForUpdate()->first();
            if (! $lockedJob || $lockedJob->sale_id) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Job sheet :no has already been invoiced.', ['no' => $jobSheet->job_sheet_no]),
                ], 422));
            }

            $invoiceNo = Sale::generateInvoiceNo();
            $register = PosRegister::getActiveForUser();

            // Explicit location: the sale belongs where the stock was taken
            // (the job's branch) — never the clerk's session branch, or
            // branch reports, voids and returns would hit the wrong shelf.
            $sale = Sale::create([
                'client_request_id' => $flags['client_request_id'] ?? null,
                'company_id' => $jobSheet->company_id,
                'branch_id' => $branchId,
                'invoice_no' => $invoiceNo,
                'customer_id' => $jobSheet->customer_id,
                'sales_person_id' => $jobSheet->technician_id,
                'sale_date' => now(),
                'due_date' => $flags['due_date'] ?? null,
                'price_type' => $flags['price_type'] ?? 'retail',
                'status' => 'COMPLETED',
                'notes' => trim(($flags['notes'] ?? '')." Repair job {$jobSheet->job_sheet_no}"),
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'order_tax_rate' => $orderTaxRate,
                'shipping_status' => 'PENDING',
                'register_id' => $register?->id,
                'created_by' => Auth::id(),
            ]);

            $grossSubtotal = $discountTotal = $netSubtotal = $taxTotal = $grandTotal = 0;

            foreach ($items as $item) {
                $qty = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];
                $grossBase = $qty * $unitPrice;

                $discountAmount = self::discountAmount($grossBase, $item['discount_type'] ?? 'NONE', (float) ($item['discount_value'] ?? 0));
                $netBase = $grossBase - $discountAmount;
                $taxRate = (float) ($item['tax_rate'] ?? 0);
                $taxAmount = $netBase * ($taxRate / 100);
                $lineTotal = $netBase + $taxAmount;

                $product = Product::find($item['product_id']);
                $wac = (float) ($product?->weighted_average_cost ?? 0);
                $unitCost = $wac > 0 ? $wac : (float) ($product?->cost_price ?? 0);

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'discount_type' => $item['discount_type'] ?? 'NONE',
                    'discount_value' => $item['discount_value'] ?? 0,
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'net_base' => $netBase,
                    'line_total' => $lineTotal,
                    'notes' => $item['notes'] ?? null,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netBase;
                $taxTotal += $taxAmount;
                $grandTotal += $lineTotal;

                if (! $product || ! $product->track_stock) {
                    continue; // service/labor lines never touch stock
                }

                // Atomic guarded decrements — a concurrent checkout that
                // drained the row gets 0 rows affected → 422 → rollback.
                $batch = null;
                if (! empty($item['batch_id'])) {
                    $batch = ProductBatch::find($item['batch_id']);
                    // Never deduct a batch belonging to another product or
                    // another location than the job sheet's branch.
                    if ($batch && ((int) $batch->product_id !== (int) $item['product_id']
                        || (int) ($batch->branch_id ?? 0) !== (int) ($branchId ?? 0))) {
                        throw new HttpResponseException(response()->json([
                            'message' => __('Batch :batch does not belong to product :name at this location.', ['batch' => $batch->batch_number, 'name' => $product->name]),
                        ], 422));
                    }
                    if (! $batch || ! $batch->subtractQuantityIfAvailable($qty)) {
                        throw new HttpResponseException(response()->json([
                            'message' => __('Insufficient stock in batch :batch for product :name. Requested: :qty', ['batch' => $batch?->batch_number, 'name' => $product->name, 'qty' => $qty]),
                        ], 422));
                    }
                }

                $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                // A billed allocated part: its reservation converts to the
                // real deduction exactly once — release first, then take.
                if (! empty($item['_reserved'])) {
                    $masterStock->releaseReservation($qty);
                }
                if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Insufficient stock for product :name. Available: :available, Requested: :qty', ['name' => $product->name, 'available' => (float) $masterStock->fresh()->available_quantity, 'qty' => $qty]),
                    ], 422));
                }

                StockMovement::log([
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'branch_id' => $branchId,
                    'movement_type' => 'POS_SALE',
                    'reference_no' => $invoiceNo,
                    'reference_type' => 'SALE',
                    'party_name' => $jobSheet->customer?->name ?? 'Walk-in Customer',
                    'original_qty' => (float) $masterStock->quantity + $qty,
                    'quantity_delta' => -$qty,
                    'new_qty' => (float) $masterStock->quantity,
                    'unit_cost' => $unitCost,
                    'notes' => "Repair invoice: {$invoiceNo} ({$jobSheet->job_sheet_no})",
                ]);
            }

            $invoiceDiscountAmount = self::discountAmount($grandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterDiscount = $grandTotal - $invoiceDiscountAmount;
            $orderTaxAmount = $afterDiscount * ($orderTaxRate / 100);
            $finalTotal = $afterDiscount + $orderTaxAmount;

            // Held deposits settle the invoice first (DEPOSIT payments — no
            // drawer cash); fresh payments then cover what's left.
            $amountPaid = RepairDepositService::applyToSale($jobSheet, $sale, $finalTotal);
            foreach ($payments as $payment) {
                $amount = (float) ($payment['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                $method = $payment['method'] ?? 'CASH';
                $applied = min($amount, max(0, $finalTotal - $amountPaid));
                $change = round($amount - $applied, 4);

                SalePayment::create([
                    'company_id' => $sale->company_id,
                    'branch_id' => $sale->branch_id,
                    'payment_no' => SalePayment::generatePaymentNo(),
                    'sale_id' => $sale->id,
                    'payment_date' => $payment['date'] ?? now(),
                    'amount' => $applied,
                    'tendered_amount' => $amount,
                    'change_given' => $change,
                    'payment_method' => $method,
                    'payment_account_id' => $payment['payment_account_id']
                        ?? ($method === 'CASH' ? $register?->payment_account_id : null),
                    'reference_no' => $payment['reference_no'] ?? null,
                    'notes' => $payment['notes'] ?? null,
                    'created_by' => Auth::id(),
                    'collected_by' => Auth::id(),
                ]);
                $amountPaid += $applied;
            }

            $balanceDue = round(max(0, $finalTotal - $amountPaid), 4);
            $sale->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $finalTotal,
                'amount_paid' => $amountPaid,
                'balance_due' => $balanceDue,
                'payment_status' => $amountPaid <= 0 ? 'UNPAID' : ($amountPaid >= $finalTotal - 0.0001 ? 'PAID' : 'PARTIALLY_PAID'),
            ]);

            // A COMPLETED invoice carrying a balance extends credit — same
            // hard ceiling as every POS checkout (no permission bypasses).
            CreditPolicy::assertCanExtend($jobSheet->customer_id, $balanceDue, $sale->id);

            // Link + lifecycle bookkeeping — all inside the same transaction.
            $jobSheet->update(['sale_id' => $sale->id]);

            // Only parts actually billed (and therefore deducted from stock)
            // become 'used'. Excluded parts stay 'allocated' — marking them
            // used would record consumption that never left inventory,
            // hiding a part that walked out of the store.
            $billedPartIds = array_values(array_filter(array_column($items, '_job_part_id')));
            if ($billedPartIds !== []) {
                $jobSheet->parts()->whereIn('id', $billedPartIds)->update(['status' => 'used']);
            }

            if ($excludedParts !== []) {
                $summary = collect($excludedParts)
                    ->map(fn ($p) => ($p->product?->name ?? "#{$p->product_id}").' ×'.(float) $p->quantity)
                    ->implode(', ');
                JobSheetService::logStatus($jobSheet, $jobSheet->status_id, $jobSheet->status_id,
                    "Parts excluded from invoice {$invoiceNo} (not used, still allocated): {$summary}");
                \App\Models\HRMbot\AuditLog::create([
                    'company_id' => $jobSheet->company_id,
                    'branch_id' => $jobSheet->branch_id,
                    'user_id' => Auth::id(),
                    'module' => 'repair',
                    'action' => 'parts_excluded_from_invoice',
                    'subject_type' => 'JobSheet',
                    'subject_id' => $jobSheet->id,
                    'subject_name' => $jobSheet->job_sheet_no,
                    'description' => "Parts excluded from invoice {$invoiceNo}: {$summary}",
                    'new_values' => [
                        'invoice_no' => $invoiceNo,
                        'parts' => collect($excludedParts)->map(fn ($p) => [
                            'part_id' => $p->id, 'product_id' => $p->product_id,
                            'quantity' => (float) $p->quantity, 'unit_price' => (float) $p->unit_price,
                        ])->all(),
                    ],
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);
            }

            if ($settings->post_invoice_status_id ?? null) {
                $post = RepStatus::withoutGlobalScopes()->find($settings->post_invoice_status_id);
                // Never auto-release a device on an invoice that still owes
                // money — a release status needs a fully paid invoice.
                $releaseBlocked = $post?->releases_device && $balanceDue > 0.0001;
                if ($post && $post->company_id === $jobSheet->company_id && $post->id !== $jobSheet->status_id && ! $releaseBlocked) {
                    $from = $jobSheet->status_id;
                    $jobSheet->update(['status_id' => $post->id]);
                    JobSheetService::logStatus($jobSheet, $from, $post->id, 'Invoice created');
                }
            }

            // Optional bridges — both no-op when the modules are absent.
            app(AccountingPoster::class)->postSale($sale->fresh());
            app(\App\Support\NotificationDispatcher::class)->trigger('new_sale', $sale->fresh());
        });

        // Status-change customer notification fires after commit so the
        // dispatcher never reads a half-written sale.
        $jobSheet->refresh();
        RepairNotifier::statusChanged($jobSheet);

        return $sale;
    }

    private static function discountAmount(float $base, string $type, float $value): float
    {
        return match ($type) {
            'PERCENTAGE' => min($base, $base * ($value / 100)),
            'FIXED' => min($base, $value),
            default => 0,
        };
    }
}
