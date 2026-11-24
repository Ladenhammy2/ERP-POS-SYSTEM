<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\GoodsReceivedNoteItem;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\Product;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PurchasePayment;
use App\Services\POSbot\WeightedAverageCostService;
use App\Support\AccountingPoster;
use App\Support\BatchExpiryPolicy;
use App\Support\Idempotent;
use App\Support\ReceiptStockGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class GoodsReceivedNoteController extends Controller
{
    /** Billed-vs-ordered cost deviation that warrants an audit flag. */
    private const COST_DEVIATION_THRESHOLD = 0.25;

    use ExportsTable, SortsTable;

    public function __construct(
        protected WeightedAverageCostService $wacService,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = GoodsReceivedNote::query()
            ->select('goods_received_notes.*')
            ->leftJoin('suppliers', 'goods_received_notes.supplier_id', '=', 'suppliers.id')
            ->leftJoin('purchase_orders', 'goods_received_notes.purchase_order_id', '=', 'purchase_orders.id')
            ->leftJoin('users as grn_receivers', 'goods_received_notes.received_by', '=', 'grn_receivers.id')
            ->with(['supplier:id,name,code', 'receiver:id,name', 'purchaseOrder:id,po_number']);

        if ($request->filled('supplier_id')) {
            $query->where('goods_received_notes.supplier_id', $request->supplier_id);
        }

        if ($request->filled('purchase_order_id')) {
            $query->where('goods_received_notes.purchase_order_id', $request->purchase_order_id);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('goods_received_notes.branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('goods_received_notes.branch_id', $branchId);
            }
        }

        if ($request->filled('added_by')) {
            $query->where('goods_received_notes.received_by', $request->added_by);
        }

        if ($request->filled('date_from')) {
            $query->where('goods_received_notes.received_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('goods_received_notes.received_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('goods_received_notes.grn_number', 'like', "%{$search}%")
                  ->orWhere('goods_received_notes.supplier_invoice_no', 'like', "%{$search}%")
                  ->orWhere('suppliers.name', 'like', "%{$search}%")
                  ->orWhere('suppliers.code', 'like', "%{$search}%")
                  ->orWhere('purchase_orders.po_number', 'like', "%{$search}%")
                  ->orWhere('grn_receivers.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'grn_number' => 'goods_received_notes.grn_number',
            'po_number' => 'purchase_orders.po_number',
            'supplier' => 'suppliers.name',
            'supplier_invoice_no' => 'goods_received_notes.supplier_invoice_no',
            'received_date' => 'goods_received_notes.received_date',
            'total_net_amount' => 'goods_received_notes.total_net_amount',
            'created_at' => 'goods_received_notes.created_at',
        ], 'goods_received_notes.created_at');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'goods-received-notes', 'Goods Received Notes')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'grn_number', 'label' => __('GRN Number'), 'accessor' => fn($row) => $row->grn_number],
            ['name' => 'po_number', 'label' => __('PO Reference'), 'accessor' => fn($row) => $row->purchaseOrder->po_number ?? ''],
            ['name' => 'supplier', 'label' => __('Supplier'), 'accessor' => fn($row) => $row->supplier->name ?? ''],
            ['name' => 'supplier_invoice_no', 'label' => __('Supplier Invoice'), 'accessor' => fn($row) => $row->supplier_invoice_no],
            ['name' => 'received_date', 'label' => __('Received Date'), 'accessor' => fn($row) => $row->received_date],
            ['name' => 'total_gross_amount', 'label' => __('Gross Amount'), 'accessor' => fn($row) => $row->total_gross_amount],
            ['name' => 'total_discount_amount', 'label' => __('Discount'), 'accessor' => fn($row) => $row->total_discount_amount],
            ['name' => 'total_net_amount', 'label' => __('Net Amount'), 'accessor' => fn($row) => $row->total_net_amount],
            ['name' => 'created_at', 'label' => __('Added On'), 'accessor' => fn($row) => $row->created_at],
        ];
    }

    public function show(GoodsReceivedNote $goodsReceivedNote): JsonResponse
    {
        return response()->json([
            'data' => $goodsReceivedNote->load([
                'supplier',
                'receiver:id,name',
                'purchaseOrder:id,po_number',
                'items.product:id,name,sku,lot_batch_tracking,expiry_tracking',
                'items.poItem:id,ordered_qty,unit_cost',
                'payments',
            ]),
        ]);
    }

    public function poForReceiving(PurchaseOrder $purchaseOrder): JsonResponse
    {
        if (!in_array($purchaseOrder->status, ['ORDERED', 'PARTIALLY_RECEIVED'])) {
            return response()->json([
                'message' => __('Only ordered or partially received POs can be received.'),
            ], 422);
        }

        $purchaseOrder->load([
            'supplier:id,name,code',
            'branch:id,name,code',
            'items.product:id,name,sku,lot_batch_tracking,expiry_tracking,track_stock',
        ]);

        return response()->json(['data' => $purchaseOrder]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(GoodsReceivedNote::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'purchase_order_id' => ['required', \App\Support\TenantRule::exists('purchase_orders')],
            'supplier_id' => ['required', \App\Support\TenantRule::existsForBranch('suppliers')],
            'supplier_invoice_no' => ['nullable', 'string', 'max:255'],
            'received_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.po_item_id' => ['required', \App\Support\TenantRule::existsForParent('purchase_order_items', 'purchase_orders', 'purchase_order_id')],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.receiving_now' => ['required', 'numeric', 'min:0.01'],
            'items.*.gross_unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            'items.*.batch_no' => ['nullable', 'string', 'max:255'],
            'items.*.mfg_date' => ['nullable', 'date'],
            'items.*.expiry_date' => ['nullable', 'date', 'after_or_equal:items.*.mfg_date'],
            'payment.enabled' => ['nullable', 'boolean'],
            'payment.method' => ['nullable', 'required_if:payment.enabled,true', 'in:CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED'],
            'payment.payment_account_id' => ['nullable', AccountingPoster::paymentAccountRule()],
            'payment.reference_no' => ['nullable', 'string', 'max:255'],
            'payment.amount' => ['nullable', 'required_if:payment.enabled,true', 'numeric', 'min:0'],
            'payment.date' => ['nullable', 'required_if:payment.enabled,true', 'date'],
            'payment.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $po = PurchaseOrder::findOrFail($validated['purchase_order_id']);
        if (!in_array($po->status, ['ORDERED', 'PARTIALLY_RECEIVED'])) {
            return response()->json([
                'message' => __('Only ordered or partially received POs can be received.'),
            ], 422);
        }

        // The GRN's supplier must be the PO's supplier — a mismatched id
        // would attribute stock and payable to the wrong vendor.
        if ((int) $validated['supplier_id'] !== (int) $po->supplier_id) {
            return response()->json([
                'supplier_mismatch' => true,
                'message' => __('The supplier does not match the purchase order.'),
            ], 422);
        }

        $receivedDate = $validated['received_date'];

        // Step 1: Validate batch dates & discount limits
        $itemProducts = Product::whereIn('id', collect($validated['items'])->pluck('product_id')->unique())
            ->get()->keyBy('id');
        foreach ($validated['items'] as $item) {
            // Expiry-tracked products cannot receive undated batches — the
            // flag exists to alert/block, which a NULL expiry silently bypasses.
            $product = $itemProducts->get($item['product_id']);
            if ($product) {
                BatchExpiryPolicy::assertExpiryRequired($product, $item['expiry_date'] ?? null);
            }
            if (!empty($item['mfg_date']) && $item['mfg_date'] > $receivedDate) {
                return response()->json([
                    'message' => __('MFG date cannot be later than received date for product ID :p1.', ['p1' => $item['product_id']]),
                ], 422);
            }
            if (!empty($item['mfg_date']) && !empty($item['expiry_date']) && $item['mfg_date'] >= $item['expiry_date']) {
                return response()->json([
                    'message' => __('MFG date must be before expiry date for product ID :p1.', ['p1' => $item['product_id']]),
                ], 422);
            }
            // A GRN never lands expired stock — a past expiry date is
            // rejected outright (no confirm/override). Dead stock that must
            // be booked for a return goes through a stock adjustment.
            if (!empty($item['expiry_date'])
                && \Carbon\Carbon::parse($item['expiry_date'])->lt(BatchExpiryPolicy::today())) {
                return response()->json([
                    'expired_expiry_date' => true,
                    'product_id' => $item['product_id'],
                    'message' => "Expiry date {$item['expiry_date']} for product {$product?->name} is already in the past. Expired stock cannot be received — correct the expiry date or reject the goods.",
                ], 422);
            }
            $grossLine = (float) $item['receiving_now'] * (float) $item['gross_unit_cost'];
            $discAmount = $this->calculateDiscountAmount(
                $grossLine,
                $item['discount_type'],
                (float) $item['discount_value']
            );
            if ($discAmount > $grossLine) {
                return response()->json([
                    'message' => __('Discount cannot exceed gross cost for product ID :p1.', ['p1' => $item['product_id']]),
                ], 422);
            }
        }

        $paymentEnabled = $validated['payment']['enabled'] ?? false;
        $paymentAmount = $paymentEnabled ? (float) ($validated['payment']['amount'] ?? 0) : 0;
        $incomingReceivedValue = 0.0;

        $incomingPoItems = PurchaseOrderItem::where('purchase_order_id', $po->id)
            ->get()
            ->keyBy('id');

        foreach ($validated['items'] as $item) {
            if ((float) $item['receiving_now'] <= 0) {
                continue;
            }

            $incomingPoItem = $incomingPoItems->get((int) $item['po_item_id']);
            if (! $incomingPoItem) {
                continue; // the in-transaction match check rejects with 422
            }

            $incomingReceivedValue += $this->receiptLineFinancials($item, $incomingPoItem, $po)['landedLine'];
        }

        if ($paymentEnabled && $paymentAmount > 0) {
            $poGrandTotal = PurchaseOrder::receivedValueFor($po->id) + $incomingReceivedValue;
            $currentPaid = (float) $po->total_paid;
            $balanceDue = max(0, round($poGrandTotal - $currentPaid, 4));
            if ($paymentAmount > $balanceDue + 0.01) {
                return response()->json([
                    'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $paymentAmount, 'p2' => $balanceDue]),
                ], 422);
            }
        }

        $grn = Idempotent::run($request, GoodsReceivedNote::class, fn () => DB::transaction(function () use ($request, $validated, $po, $receivedDate, $paymentEnabled, $paymentAmount) {
            $totalGross = 0;
            $totalDiscount = 0;
            $totalNet = 0;

            // Lock the PO row + its items: two concurrent receives must not
            // both pass the remaining-quantity check, and a concurrent PO
            // edit must not swap or delete line items mid-receipt.
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            if (!in_array($po->status, ['ORDERED', 'PARTIALLY_RECEIVED'])) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Only ordered or partially received POs can be received.'),
                ], 422));
            }
            if ((int) $validated['supplier_id'] !== (int) $po->supplier_id) {
                throw new HttpResponseException(response()->json([
                    'supplier_mismatch' => true,
                    'message' => __('The supplier does not match the purchase order.'),
                ], 422));
            }

            $poItems = PurchaseOrderItem::where('purchase_order_id', $po->id)
                ->lockForUpdate()->get()->keyBy('id');

            $poBranchId = $po->branch_id;

            // Step 2: Save GRN Header & Items — the number is minted here,
            // inside the transaction, so a failed receive (expired-stock
            // gate, batch conflicts, rollback) never burns a sequence slot.
            $grnNumber = GoodsReceivedNote::generateGrnNumber();
            $grn = GoodsReceivedNote::create([
                ...Idempotent::attribute($request),
                'grn_number' => $grnNumber,
                'purchase_order_id' => $validated['purchase_order_id'],
                'supplier_id' => $validated['supplier_id'],
                'supplier_invoice_no' => $validated['supplier_invoice_no'] ?? null,
                'received_date' => $receivedDate,
                'branch_id' => $poBranchId,
                'notes' => $validated['notes'] ?? null,
                'received_by' => Auth::id(),
            ]);

            $costDeviations = [];

            foreach ($validated['items'] as $item) {
                $recvQty = (float) $item['receiving_now'];

                // The line must belong to THIS PO and name the same product —
                // a foreign po_item_id would credit received_qty onto another
                // order while stocking a different product.
                $poItem = $poItems->get((int) $item['po_item_id']);
                if (! $poItem || (int) $poItem->product_id !== (int) $item['product_id']) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Each received line must match an item on this purchase order.'),
                    ], 422));
                }

                // Over-receipt cap — the locked row's received_qty already
                // reflects quantities taken earlier in this request, so a
                // duplicated line can't slip past the ceiling either.
                $remaining = (float) $poItem->ordered_qty - (float) $poItem->received_qty;
                if ($recvQty > $remaining + 0.0001) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Cannot receive :p1 for product ID :p2 — only :p3 outstanding on this order.', ['p1' => $recvQty, 'p2' => $item['product_id'], 'p3' => $remaining]),
                    ], 422));
                }

                $grossUnitCost = (float) $item['gross_unit_cost'];

                // P11 — cost tampering signal: billed cost deviating more
                // than the threshold from the ordered cost is recorded on
                // the GRN's audit trail (flagged, not blocked — negotiated
                // price changes are legitimate).
                $orderedCost = (float) $poItem->unit_cost;
                if ($orderedCost > 0) {
                    $deviation = abs($grossUnitCost - $orderedCost) / $orderedCost;
                    if ($deviation > self::COST_DEVIATION_THRESHOLD) {
                        $costDeviations[] = [
                            'product_id' => (int) $item['product_id'],
                            'ordered_cost' => $orderedCost,
                            'billed_cost' => $grossUnitCost,
                            'deviation_pct' => round($deviation * 100, 2),
                        ];
                    }
                }

                [
                    'grossLine' => $grossLine,
                    'discountAmount' => $discountAmount,
                    'invoiceDiscountShare' => $invoiceDiscountShare,
                    'orderTaxShare' => $orderTaxShare,
                    'shippingShare' => $shippingShare,
                    'landedLine' => $landedLine,
                ] = $this->receiptLineFinancials($item, $poItem, $po);
                $netUnitCost = $landedLine / $recvQty;

                $product = Product::find($item['product_id']);
                $batchId = null;

                // Step 3: Resolve the batch BEFORE writing the item — the
                // stored grn_items.batch_no must be the resolved number
                // (destroy() reverses stock by looking it up).
                //
                // Identity is (product, batch_number, branch): a matching
                // number with matching dates tops up; a matching number with
                // DIFFERENT dates is a different physical lot reusing the
                // supplier's number — mint a derived identity
                // ("B1" → "B1-GRN-0088") instead of rejecting.
                $batchNo = $item['batch_no'] ?? ('GRN-' . $grnNumber . '-' . $item['product_id']);
                $lookupBatch = fn ($no) => ProductBatch::where('product_id', $item['product_id'])
                    ->where('batch_number', $no)
                    ->where('branch_id', $poBranchId)
                    ->first();
                $datesConflict = fn (ProductBatch $b) =>
                    (!empty($item['expiry_date']) && $b->expiry_date
                        && $item['expiry_date'] !== $b->expiry_date->toDateString())
                    || (!empty($item['mfg_date']) && $b->mfg_date
                        && $item['mfg_date'] !== $b->mfg_date->toDateString());

                $batch = $lookupBatch($batchNo);
                if ($batch && $datesConflict($batch)) {
                    // A prior receipt may already have derived a lot for
                    // these exact dates ("B1-GRN-0088") — top it up so
                    // repeat receipts of the same physical lot accumulate
                    // on it instead of minting a new row each GRN.
                    $datesMatch = fn (ProductBatch $b) =>
                        ($item['expiry_date'] ?? null) === $b->expiry_date?->toDateString()
                        && ($item['mfg_date'] ?? null) === $b->mfg_date?->toDateString();
                    $derived = ProductBatch::where('product_id', $item['product_id'])
                        ->where('batch_number', 'LIKE', $batchNo . '-%')
                        ->where('branch_id', $poBranchId)
                        ->get()
                        ->first($datesMatch);

                    if ($derived) {
                        $batch = $derived;
                        $batchNo = $derived->batch_number;
                    } else {
                        $batchNo = substr($batchNo . '-' . $grnNumber, 0, 255);
                        $batch = $lookupBatch($batchNo);
                        if ($batch && $datesConflict($batch)) {
                            // A third same-named lot inside one GRN — pathological.
                            throw new HttpResponseException(response()->json([
                                'message' => __('Batch :p1 already exists with different dates.', ['p1' => $batchNo]),
                            ], 422));
                        }
                    }
                }

                // Topping up an expired batch adds dead stock — same hard
                // block as a past expiry date.
                if ($batch && BatchExpiryPolicy::isExpired($batch)) {
                    throw new HttpResponseException(response()->json([
                        'expired_expiry_date' => true,
                        'product_id' => $item['product_id'],
                        'message' => "Batch {$batchNo} already exists and has expired. Expired stock cannot be received — use a different batch number with a valid expiry date.",
                    ], 422));
                }

                GoodsReceivedNoteItem::create([
                    'goods_received_note_id' => $grn->id,
                    'po_item_id' => $item['po_item_id'],
                    'product_id' => $item['product_id'],
                    'quantity_received' => $recvQty,
                    'gross_unit_cost' => $grossUnitCost,
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'invoice_discount_share' => $invoiceDiscountShare,
                    'order_tax_share' => $orderTaxShare,
                    'shipping_share' => $shippingShare,
                    'net_unit_cost' => $netUnitCost,
                    'batch_no' => $batchNo,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                ]);

                $totalGross += $grossLine;
                $totalDiscount += $discountAmount + $invoiceDiscountShare;
                $totalNet += $landedLine;

                if ($batch) {
                    // Top-up — never re-dated; cost blends (batch-level WAC)
                    // and initial_quantity accumulates lifetime received so
                    // "consumed %" stays a real fraction.
                    $oldQty = (float) $batch->current_quantity;
                    if ($oldQty + $recvQty > 0) {
                        $batch->unit_cost = (($oldQty * (float) $batch->unit_cost) + ($recvQty * $netUnitCost))
                            / ($oldQty + $recvQty);
                    }
                    $batch->initial_quantity = (float) $batch->initial_quantity + $recvQty;
                    $batch->current_quantity = $oldQty + $recvQty;
                    if (empty($batch->mfg_date) && !empty($item['mfg_date'])) {
                        $batch->mfg_date = $item['mfg_date'];
                    }
                    if (empty($batch->expiry_date) && !empty($item['expiry_date'])) {
                        $batch->expiry_date = $item['expiry_date'];
                    }
                    $batch->save();
                } else {
                    $batch = ProductBatch::create([
                        'product_id' => $item['product_id'],
                        'batch_number' => $batchNo,
                        'branch_id' => $poBranchId,
                        'mfg_date' => $item['mfg_date'] ?? null,
                        'expiry_date' => $item['expiry_date'] ?? null,
                        'initial_quantity' => $recvQty,
                        'current_quantity' => $recvQty,
                        'unit_cost' => $netUnitCost,
                    ]);
                }

                $batchId = $batch->id;

                $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $poBranchId);
                $originalQty = (float) $masterStock->quantity;

                // Step 3.5: Recalculate weighted average cost for the product.
                // Must be called BEFORE addQuantity() so it reads the pre-receipt stock.
                // WAC is company-level — the service weighs total company stock.
                $newWac = $this->wacService->applyReceipt(
                    $item['product_id'],
                    $recvQty,
                    $netUnitCost
                );

                $masterStock->addQuantity($recvQty);

                // Step 4: Record Stock Movement Audit
                StockMovement::log([
                    'product_id' => $item['product_id'],
                    'batch_id' => $batchId,
                    'branch_id' => $poBranchId,
                    'movement_type' => 'PURCHASE_RECEIPT',
                    'reference_no' => $grnNumber,
                    'reference_type' => 'GRN',
                    'party_name' => $po->supplier?->name,
                    'original_qty' => $originalQty,
                    'quantity_delta' => $recvQty,
                    'new_qty' => (float) $masterStock->quantity,
                    'unit_cost' => $newWac,
                    'notes' => "GRN: {$grnNumber}, PO: {$po->po_number}, Batch: {$batchNo}",
                ]);

                // Step 5: Recalculate PO Status — increment received_qty on
                // the locked line (also feeds the cap for duplicate lines).
                $poItem->received_qty = (float) $poItem->received_qty + $recvQty;
                $poItem->save();
            }

            // Audit-trail any billed-vs-ordered cost deviations collected
            // during the item loop (P11 — silent WAC repricing becomes
            // visible to reviewers).
            if ($costDeviations) {
                AuditLog::create([
                    'company_id' => $grn->company_id,
                    'branch_id' => $grn->branch_id,
                    'user_id' => Auth::id(),
                    'module' => 'purchases',
                    'action' => 'cost_deviation',
                    'subject_type' => 'GoodsReceivedNote',
                    'subject_id' => $grn->id,
                    'subject_name' => $grn->grn_number,
                    'description' => "Received cost deviated >" . (int) (self::COST_DEVIATION_THRESHOLD * 100)
                        . "% from ordered cost on " . count($costDeviations) . " line(s)",
                    'new_values' => ['deviations' => $costDeviations],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            // Update GRN totals
            $grn->update([
                'total_gross_amount' => $totalGross,
                'total_discount_amount' => $totalDiscount,
                'total_net_amount' => $totalNet,
            ]);

            // Recalculate PO status
            $poItems = PurchaseOrderItem::where('purchase_order_id', $po->id)->get();
            $allReceived = $poItems->every(fn ($pi) => (float) $pi->received_qty >= (float) $pi->ordered_qty);
            $anyReceived = $poItems->contains(fn ($pi) => (float) $pi->received_qty > 0);

            $po->status = $allReceived ? 'FULLY_RECEIVED' : ($anyReceived ? 'PARTIALLY_RECEIVED' : $po->status);

            // Step 5: Record Payment & Recalculate Payment Status — cash out
            // of the till must move through the actor's open drawer (422
            // register_required otherwise) so the Z-report counts it.
            $grnPayment = null;
            if ($paymentEnabled && $paymentAmount > 0) {
                // Authoritative cap under the PO lock — received_qty was
                // bumped above, so receivedValueFor already includes this
                // receipt, and concurrent pays serialize on the PO row.
                $receivableTotal = PurchaseOrder::receivedValueFor($po->id);
                $balanceDue = max(0, round($receivableTotal - (float) $po->total_paid, 4));
                if ($paymentAmount > $balanceDue + 0.01) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Payment amount (:p1) exceeds remaining balance due (:p2).', ['p1' => $paymentAmount, 'p2' => $balanceDue]),
                    ], 422));
                }

                $drawer = PosRegister::assertDrawerForCash($validated['payment']['method']);
                $grnPayment = PurchasePayment::create([
                    'company_id' => $po->company_id,
                    'payment_no' => PurchasePayment::generatePaymentNo(),
                    'purchase_order_id' => $po->id,
                    'goods_received_note_id' => $grn->id,
                    'register_id' => $drawer?->id,
                    'payment_date' => $validated['payment']['date'],
                    'amount' => $paymentAmount,
                    'payment_method' => $validated['payment']['method'],
                    'payment_account_id' => $validated['payment']['payment_account_id'] ?? $drawer?->payment_account_id,
                    'reference_no' => $validated['payment']['reference_no'] ?? null,
                    'notes' => $validated['payment']['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);
            }

            $totalPaid = (float) PurchasePayment::where('purchase_order_id', $po->id)->sum('amount');
            $grandTotal = PurchaseOrder::receivedValueFor($po->id);
            $balanceDue = max(0, round($grandTotal - $totalPaid, 4));

            $po->total_paid = $totalPaid;
            $po->balance_due = $balanceDue;
            $po->payment_status = PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid);
            $po->save();

            // Accounting: Dr Inventory / Cr AP for the receipt, then
            // Dr AP / Cr tender for the immediate payment (if any).
            $poster = app(AccountingPoster::class);
            $poster->postGoodsReceived($grn->fresh());
            if ($grnPayment) {
                $poster->postPurchasePayment($grnPayment);
            }

            $this->logAudit('created', $grn, null, $grn->fresh()->getAttributes() + [
                'items' => $grn->items()->get()->toArray(),
            ]);

            return $grn;
        }));

        return $this->storeResponse($grn, ! $grn->wasRecentlyCreated);
    }

    private function storeResponse(GoodsReceivedNote $grn, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Goods received note created successfully. Stock updated.'),
            'replayed' => $replayed,
            'data' => $grn->load(['supplier:id,name', 'items.product:id,name,sku', 'payments']),
        ], 201);
    }

    public function destroy(GoodsReceivedNote $goodsReceivedNote): JsonResponse
    {
        $grn = $goodsReceivedNote->load(['items', 'purchaseOrder']);

        // Block only when a COMPLETED sale actually consumed this GRN's
        // stock — drafts, trashed sales, and sales drawn from other
        // batches must not freeze the receipt forever.
        $hasSoldStock = ReceiptStockGuard::soldFromReceipt(
            $grn->items, $grn->purchaseOrder?->branch_id ?? $grn->branch_id
        );

        if ($hasSoldStock) {
            return response()->json([
                'message' => __('Cannot delete, some stock sold.'),
            ], 422);
        }

        $po = $grn->purchaseOrder;

        $oldValues = $grn->getAttributes() + [
            'items' => $grn->items->toArray(),
        ];

        DB::transaction(function () use ($grn, $po, $oldValues) {
            $poBranchId = $po?->branch_id;

            foreach ($grn->items as $item) {
                $recvQty = (float) $item->quantity_received;
                $productId = $item->product_id;

                // Reverse batch stock
                if (!empty($item->batch_no)) {
                    $batch = ProductBatch::where('product_id', $productId)
                        ->where('batch_number', $item->batch_no)
                        ->when($poBranchId, fn ($q) => $q->where('branch_id', $poBranchId))
                        ->first();

                    if ($batch) {
                        $batch->current_quantity = max(0, (float) $batch->current_quantity - $recvQty);
                        $batch->save();
                    }
                }

                // Reverse master stock
                $masterStock = MasterProductStock::where('product_id', $productId)
                    ->when($poBranchId, fn ($q) => $q->where('branch_id', $poBranchId))
                    ->first();

                if ($masterStock) {
                    $originalQty = (float) $masterStock->quantity;
                    $masterStock->subtractQuantity($recvQty);

                    // Reverse the weighted average cost AFTER the stock
                    // subtraction — the service adds reversedQty back to
                    // reconstruct the pre-reversal basis.
                    $reversedWac = $this->wacService->reverseReceipt(
                        $productId,
                        $recvQty,
                        (float) $item->net_unit_cost
                    );

                    // Log stock movement for reversal
                    StockMovement::log([
                        'product_id' => $productId,
                        'batch_id' => $batch->id ?? null,
                        'branch_id' => $poBranchId,
                        'movement_type' => 'GRN_REVERSAL',
                        'reference_no' => $grn->grn_number,
                        'reference_type' => 'GRN_DELETE',
                        'party_name' => $po?->supplier?->name,
                        'original_qty' => $originalQty,
                        'quantity_delta' => -$recvQty,
                        'new_qty' => (float) $masterStock->quantity,
                        'unit_cost' => $reversedWac,
                        'notes' => "GRN deletion reversal: {$grn->grn_number}",
                    ]);
                } else {
                    // No stock row — nothing to subtract, but the WAC
                    // still absorbed this receipt and must be reversed
                    // (a missing row means the received units were never
                    // counted, so currentStock is already post-reversal).
                    $this->wacService->reverseReceipt(
                        $productId,
                        $recvQty,
                        (float) $item->net_unit_cost
                    );
                }

                // Reverse PO item received quantity
                if ($item->po_item_id) {
                    $poItem = PurchaseOrderItem::find($item->po_item_id);
                    if ($poItem) {
                        $poItem->received_qty = max(0, (float) $poItem->received_qty - $recvQty);
                        $poItem->save();
                    }
                }
            }

            // Void accounting journals, then delete GRN payments linked to this GRN
            $poster = app(AccountingPoster::class);
            foreach (PurchasePayment::where('goods_received_note_id', $grn->id)->get() as $grnPayment) {
                $poster->voidSource('purchase_payment', $grnPayment->id, $grn->company_id, "GRN {$grn->grn_number} deleted");
            }
            PurchasePayment::where('goods_received_note_id', $grn->id)->delete();

            // Delete GRN items
            $grn->items()->delete();

            // Delete the GRN
            $this->logAudit('deleted', $grn, $oldValues, null);
            $grn->delete();

            $poster->voidSource('goods_received', $grn->id, $grn->company_id, "GRN {$grn->grn_number} deleted");

            // Recalculate PO status
            if ($po) {
                $poItems = PurchaseOrderItem::where('purchase_order_id', $po->id)->get();
                $allReceived = $poItems->every(fn ($pi) => (float) $pi->received_qty >= (float) $pi->ordered_qty);
                $anyReceived = $poItems->contains(fn ($pi) => (float) $pi->received_qty > 0);

                $po->status = $allReceived ? 'FULLY_RECEIVED' : ($anyReceived ? 'PARTIALLY_RECEIVED' : 'ORDERED');

                $totalPaid = (float) PurchasePayment::where('purchase_order_id', $po->id)->sum('amount');
                $grandTotal = PurchaseOrder::receivedValueFor($po->id);
                $balanceDue = max(0, round($grandTotal - $totalPaid, 4));

                $po->total_paid = $totalPaid;
                $po->balance_due = $balanceDue;
                $po->payment_status = PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid);
                $po->save();
            }
        });

        return response()->json(['message' => __('Goods received note deleted. Stock reversed.')]);
    }

    /**
     * A receipt moves stock, reprices WAC, posts AP journals and can create
     * a payment — create/delete both write an audit row carrying the GRN
     * snapshot + line items.
     */
    private function logAudit(string $action, GoodsReceivedNote $grn, ?array $oldValues, ?array $newValues): void
    {
        AuditLog::create([
            'company_id' => $grn->company_id ?? session('current_company_id'),
            'branch_id' => $grn->branch_id,
            'user_id' => Auth::id(),
            'module' => 'purchases',
            'action' => $action,
            'subject_type' => 'GoodsReceivedNote',
            'subject_id' => $grn->id,
            'subject_name' => $grn->grn_number,
            'description' => "GRN {$grn->grn_number} {$action}",
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    public function nextGrnNumber(): JsonResponse
    {
        return response()->json([
            'data' => ['grn_number' => GoodsReceivedNote::peekGrnNumber()],
        ]);
    }

    private function calculateDiscountAmount(float $grossBase, string $discountType, float $discountValue): float
    {
        if ($discountType === 'NONE') {
            return 0;
        }

        if ($discountType === 'PERCENTAGE') {
            return min($grossBase, $grossBase * ($discountValue / 100));
        }

        if ($discountType === 'FIXED') {
            return min($grossBase, $discountValue);
        }

        return 0;
    }

    /**
     * Per-line receipt financials — the single computation shared by the
     * pre-lock payment cap (incoming payable estimate) and the in-
     * transaction item writer.
     *
     * Discount: percentage scales with the billed gross; a FIXED amount
     * belongs to the ordered line once, so it is prorated by received
     * ratio — otherwise every partial GRN would apply it again.
     *
     * Landed cost: billed net plus exclusive line tax and the line's
     * value-weighted share of the order-level charges (invoice discount
     * reduces cost; order tax and shipping add to it). net_unit_cost —
     * and therefore batch cost, WAC and the Dr Inventory / Cr AP journal
     * — carries the full cost of the goods, and cumulative receipts
     * allocate each header charge exactly once.
     *
     * @return array{grossLine: float, discountAmount: float, netLine: float,
     *     invoiceDiscountShare: float, orderTaxShare: float, shippingShare: float,
     *     landedLine: float}
     */
    private function receiptLineFinancials(array $item, PurchaseOrderItem $poItem, PurchaseOrder $po): array
    {
        $recvQty = (float) $item['receiving_now'];
        $grossLine = $recvQty * (float) $item['gross_unit_cost'];
        $recvRatio = (float) $poItem->ordered_qty > 0
            ? $recvQty / (float) $poItem->ordered_qty
            : 0.0;

        $discountAmount = match ($item['discount_type']) {
            'PERCENTAGE' => $this->calculateDiscountAmount(
                $grossLine,
                'PERCENTAGE',
                (float) $item['discount_value']
            ),
            'FIXED' => min($grossLine, (float) $item['discount_value'] * $recvRatio),
            default => 0.0,
        };
        $netLine = $grossLine - $discountAmount;

        $lineGrandTotal = (float) $po->net_subtotal + (float) $po->tax_total;
        $billedLineTotal = $netLine * (1 + (float) $poItem->tax_rate / 100);
        $headerWeight = $lineGrandTotal > 0
            ? $billedLineTotal / $lineGrandTotal
            : 0.0;
        $invoiceDiscountShare = round((float) $po->invoice_discount_amount * $headerWeight, 4);
        $orderTaxShare = round((float) $po->order_tax_amount * $headerWeight, 4);
        $shippingShare = round((float) $po->shipping_charges * $headerWeight, 4);
        $landedLine = round(
            $billedLineTotal - $invoiceDiscountShare + $orderTaxShare + $shippingShare,
            4
        );

        return compact(
            'grossLine',
            'discountAmount',
            'netLine',
            'invoiceDiscountShare',
            'orderTaxShare',
            'shippingShare',
            'landedLine'
        );
    }
}
