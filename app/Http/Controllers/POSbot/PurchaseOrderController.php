<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\GoodsReceivedNoteItem;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Support\AccountingPoster;
use App\Support\Idempotent;
use App\Support\NumberSequence;
use App\Support\ReceiptStockGuard;
use App\Support\StateLock;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PurchaseOrderController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function purchaseOrderExportColumns(): array
    {
        return [
            ['key' => 'po_number', 'label' => __('PO Number')],
            ['key' => 'order_date', 'label' => __('Order Date'), 'format' => 'date'],
            ['key' => 'supplier.name', 'label' => __('Supplier')],
            ['key' => 'branch.name', 'label' => __('Branch'), 'value' => fn ($row) => $row->branch->name ?? 'Company-level'],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'payment_methods', 'label' => __('Payment Methods')],
            ['key' => 'grand_total', 'label' => __('Grand Total'), 'format' => 'money'],
            ['key' => 'total_paid', 'label' => __('Paid'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => __('Balance Due'), 'format' => 'money'],
            ['key' => 'creator.name', 'label' => __('Added By')],
            ['key' => 'created_at', 'label' => __('Added On'), 'format' => 'datetime'],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = PurchaseOrder::query()
            ->with(['supplier:id,name,code', 'creator:id,name', 'branch:id,name,code', 'items:id,purchase_order_id,ordered_qty,received_qty,line_total', 'payments:id,purchase_order_id,payment_method', 'grns:id,purchase_order_id,grn_number']);

        if ($request->boolean('completed_only')) {
            $query->whereIn('status', ['FULLY_RECEIVED', 'PARTIALLY_RECEIVED', 'CANCELLED']);
        }

        if ($request->filled('status')) {
            $statuses = array_filter(array_map('trim', explode(',', (string) $request->status)));
            count($statuses) > 1 ? $query->whereIn('status', $statuses) : $query->where('status', $request->status);
        }

        if ($request->filled('payment_method')) {
            $method = $request->payment_method;
            $query->whereHas('payments', fn ($q) => $q->where('payment_method', $method));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                \App\Support\BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('branch_id');
            } else {
                \App\Support\BranchScope::assertCanAccess($branchId);
                $query->where('branch_id', $branchId);
            }
        }

        if ($request->filled('added_by')) {
            $query->where('created_by', $request->added_by);
        }

        if ($request->filled('date_from')) {
            $query->where('order_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('order_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                  ->orWhereHas('supplier', function ($sq) use ($search) {
                      $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                  })
                  ->orWhereHas('grns', function ($gq) use ($search) {
                      $gq->where('grn_number', 'like', "%{$search}%");
                  });
            });
        }

        $this->applySort($query, $request, [
            'po_number' => 'purchase_orders.po_number',
            'order_date' => 'purchase_orders.order_date',
            'grand_total' => 'purchase_orders.grand_total',
            'total_paid' => 'purchase_orders.total_paid',
            'balance_due' => 'purchase_orders.balance_due',
            'payment_status' => 'purchase_orders.payment_status',
            'status' => 'purchase_orders.status',
            'created_at' => 'purchase_orders.created_at',
        ]);

        if ($resp = $this->maybeExport($request, $query, $this->purchaseOrderExportColumns(), 'purchase-orders', 'Purchase Orders')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 50);
        $orders = $query->paginate($perPage);

        if ($request->boolean('with_counts')) {
            $counts = PurchaseOrder::query()
                ->when($request->filled('date_from'), fn ($q) => $q->where('order_date', '>=', $request->date_from))
                ->when($request->filled('date_to'), fn ($q) => $q->where('order_date', '<=', $request->date_to))
                ->selectRaw('status, COUNT(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

            return response()->json(array_merge($orders->toArray(), ['status_counts' => $counts]));
        }

        return response()->json($orders);
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return response()->json([
            'data' => $purchaseOrder->load([
                'supplier',
                'branch:id,name,code',
                'creator:id,name',
                'items.product:id,name,sku,track_stock',
                'grns.receiver:id,name',
                'grns.items.product:id,name,sku',
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(PurchaseOrder::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'supplier_id' => ['required', \App\Support\TenantRule::existsForBranch('suppliers')],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:PENDING,ORDERED'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.ordered_qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            // tax_rate is a legacy client field — accepted for compat but
            // never trusted; the applied rate is resolved from tax_rates.
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'order_tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'shipping_charges' => ['nullable', 'numeric', 'min:0'],
            'shipping_status' => ['nullable', 'in:PENDING,IN_TRANSIT,DELIVERED,CANCELLED'],
            'delivered_to' => ['nullable', 'string', 'max:255'],
            'delivery_person' => ['nullable', 'string', 'max:255'],
            'shipping_document' => ['nullable', 'string', 'max:255'],
        ]);

        // Inactive parties/products are hidden from pickers but remain
        // valid exists targets — a crafted request could order from a
        // deactivated supplier or order discontinued stock.
        \App\Support\TenantRule::assertActive('suppliers', [$validated['supplier_id']]);
        \App\Support\TenantRule::assertActive('products', array_column($validated['items'], 'product_id'));

        $itemTaxRates = $this->resolveItemTaxes($validated);
        $orderTaxRateModel = !empty($validated['order_tax_rate_id'])
            ? \App\Support\TaxResolver::find((int) $validated['order_tax_rate_id']) : null;

        $invoiceDiscountType = $validated['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($validated['invoice_discount_value'] ?? 0);
        $orderTaxRate = $orderTaxRateModel ? $orderTaxRateModel->effectiveRate() : 0;
        $shippingCharges = (float) ($validated['shipping_charges'] ?? 0);

        $poNumber = PurchaseOrder::generatePoNumber();
        $branchId = \App\Support\BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        // A branch-restricted user with no working location would create an
        // unattributed company-level (NULL branch) order they cannot see.
        if (!$branchId && \App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before creating a purchase order.'),
                'branch_required' => true,
            ], 422);
        }

        $order = Idempotent::run($request, PurchaseOrder::class, fn () => DB::transaction(function () use ($request, $validated, $poNumber, $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRate, $orderTaxRateModel, $itemTaxRates, $shippingCharges, $branchId) {
            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $lineGrandTotal = 0;

            $order = PurchaseOrder::create([
                ...Idempotent::attribute($request),
                'po_number' => $poNumber,
                'branch_id' => $branchId,
                'supplier_id' => $validated['supplier_id'],
                'order_date' => $validated['order_date'],
                'expected_date' => $validated['expected_date'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'order_tax_rate' => $orderTaxRate,
                'order_tax_rate_id' => $orderTaxRateModel?->id,
                'shipping_address' => $validated['shipping_address'] ?? null,
                'shipping_charges' => $shippingCharges,
                'shipping_status' => $validated['shipping_status'] ?? 'PENDING',
                'delivered_to' => $validated['delivered_to'] ?? null,
                'delivery_person' => $validated['delivery_person'] ?? null,
                'shipping_document' => $validated['shipping_document'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $i => $item) {
                $grossBase = (float) $item['ordered_qty'] * (float) $item['unit_cost'];
                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $item['discount_type'],
                    (float) $item['discount_value']
                );
                $netCost = $grossBase - $discountAmount;
                // Purchase tax is always exclusive (supplier cost + tax on
                // top); the rate comes from tax_rates, never the request.
                $itemTaxRateModel = $itemTaxRates[$i] ?? null;
                $itemTaxRate = $itemTaxRateModel ? $itemTaxRateModel->effectiveRate() : 0.0;
                $taxAmount = $netCost * ($itemTaxRate / 100);
                $lineTotal = $netCost + $taxAmount;

                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'ordered_qty' => $item['ordered_qty'],
                    'received_qty' => 0,
                    'unit_cost' => $item['unit_cost'],
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $itemTaxRate,
                    'tax_rate_id' => $itemTaxRateModel?->id,
                    'tax_amount' => $taxAmount,
                    'net_cost' => $netCost,
                    'line_total' => $lineTotal,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netCost;
                $taxTotal += $taxAmount;
                $lineGrandTotal += $lineTotal;
            }

            // Apply invoice-level discount on the line-item grand total
            $invoiceDiscountAmount = $this->calculateDiscountAmount($lineGrandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = $lineGrandTotal - $invoiceDiscountAmount;

            // Apply order tax after invoice discount
            $orderTaxAmount = $afterInvoiceDiscount * ($orderTaxRate / 100);

            // Final grand total = line total - invoice discount + order tax + shipping
            $finalGrandTotal = $afterInvoiceDiscount + $orderTaxAmount + $shippingCharges;

            $order->update([
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $finalGrandTotal,
                'balance_due' => $finalGrandTotal,
            ]);

            $this->logAudit('created', $order->fresh('items'));

            return $order;
        }));

        if (! $order->wasRecentlyCreated) {
            return $this->storeResponse($order, true);
        }

        app(\App\Support\NotificationDispatcher::class)->trigger('purchase_order', $order->fresh());

        return $this->storeResponse($order, false);
    }

    private function storeResponse(PurchaseOrder $order, bool $replayed): JsonResponse
    {
        return response()->json([
            'replayed' => $replayed,
            'data' => $order->load(['supplier:id,name', 'items.product:id,name,sku']),
        ], 201);
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        if (!in_array($purchaseOrder->status, ['PENDING', 'ORDERED'])) {
            return response()->json([
                'message' => __('Cannot edit a purchase order that has been received or cancelled.'),
            ], 422);
        }

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'supplier_id' => ['required', \App\Support\TenantRule::existsForBranch('suppliers')],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:PENDING,ORDERED'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.ordered_qty' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.discount_type' => ['required', 'in:NONE,FIXED,PERCENTAGE'],
            'items.*.discount_value' => ['required', 'numeric', 'min:0'],
            // tax_rate is a legacy client field — accepted for compat but
            // never trusted; the applied rate is resolved from tax_rates.
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'invoice_discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'invoice_discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'order_tax_rate_id' => ['nullable', \App\Support\TenantRule::exists('tax_rates')->where('is_active', 1)],
            'shipping_address' => ['nullable', 'string', 'max:500'],
            'shipping_charges' => ['nullable', 'numeric', 'min:0'],
            'shipping_status' => ['nullable', 'in:PENDING,IN_TRANSIT,DELIVERED,CANCELLED'],
            'delivered_to' => ['nullable', 'string', 'max:255'],
            'delivery_person' => ['nullable', 'string', 'max:255'],
            'shipping_document' => ['nullable', 'string', 'max:255'],
        ]);

        // Keeping the PO's existing supplier/lines is tolerated (the doc
        // predates deactivation) — swapping to an inactive one is refused.
        \App\Support\TenantRule::assertActive(
            'suppliers', [$validated['supplier_id']], [$purchaseOrder->supplier_id]);
        \App\Support\TenantRule::assertActive(
            'products',
            array_column($validated['items'], 'product_id'),
            $purchaseOrder->items()->pluck('product_id')->all());

        $itemTaxRates = $this->resolveItemTaxes($validated);
        // Key absent → keep the stored order tax; explicit null clears it.
        $orderTaxRateModel = array_key_exists('order_tax_rate_id', $validated)
            ? ($validated['order_tax_rate_id'] ? \App\Support\TaxResolver::find((int) $validated['order_tax_rate_id']) : null)
            : ($purchaseOrder->order_tax_rate_id ? \App\Support\TaxResolver::find((int) $purchaseOrder->order_tax_rate_id) : null);

        $invoiceDiscountType = $validated['invoice_discount_type'] ?? 'NONE';
        $invoiceDiscountValue = (float) ($validated['invoice_discount_value'] ?? 0);
        $orderTaxRate = $orderTaxRateModel ? $orderTaxRateModel->effectiveRate() : 0;
        $shippingCharges = (float) ($validated['shipping_charges'] ?? 0);
        $branchId = \App\Support\BranchScope::writableBranchId($request, $purchaseOrder->branch_id);

        $oldValues = $purchaseOrder->getAttributes()
            + ['items' => $purchaseOrder->items()->get()->toArray()];

        DB::transaction(function () use ($validated, $purchaseOrder, $invoiceDiscountType, $invoiceDiscountValue, $orderTaxRate, $orderTaxRateModel, $itemTaxRates, $shippingCharges, $branchId, $oldValues) {
            // Lock the PO row before deleting/recreating items — a GRN
            // receive commits under the same lock, so it either lands
            // before the update (rejected: items carry received_qty) or
            // after (sees the new lines). Without it, a racing receipt
            // leaves stock on deleted item rows and receivedValueFor
            // collapses while the payments remain.
            StateLock::assert($purchaseOrder, ['PENDING', 'ORDERED'],
                'This purchase order was modified by another request. Reload and try again.');

            // grn_items carry a cascading po_item_id — any receipt record
            // pins the PO lines, even a zero-quantity one (received_qty
            // alone would miss it).
            if ($purchaseOrder->items()->where('received_qty', '>', 0)->exists()
                || $purchaseOrder->grns()->exists()) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Cannot edit a purchase order that has received items.'),
                ], 422));
            }

            $grossSubtotal = 0;
            $discountTotal = 0;
            $netSubtotal = 0;
            $taxTotal = 0;
            $lineGrandTotal = 0;

            $purchaseOrder->items()->delete();

            foreach ($validated['items'] as $i => $item) {
                $grossBase = (float) $item['ordered_qty'] * (float) $item['unit_cost'];
                $discountAmount = $this->calculateDiscountAmount(
                    $grossBase,
                    $item['discount_type'],
                    (float) $item['discount_value']
                );
                $netCost = $grossBase - $discountAmount;
                $itemTaxRateModel = $itemTaxRates[$i] ?? null;
                $itemTaxRate = $itemTaxRateModel ? $itemTaxRateModel->effectiveRate() : 0.0;
                $taxAmount = $netCost * ($itemTaxRate / 100);
                $lineTotal = $netCost + $taxAmount;

                PurchaseOrderItem::create([
                    'purchase_order_id' => $purchaseOrder->id,
                    'product_id' => $item['product_id'],
                    'ordered_qty' => $item['ordered_qty'],
                    'received_qty' => 0,
                    'unit_cost' => $item['unit_cost'],
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $discountAmount,
                    'tax_rate' => $itemTaxRate,
                    'tax_rate_id' => $itemTaxRateModel?->id,
                    'tax_amount' => $taxAmount,
                    'net_cost' => $netCost,
                    'line_total' => $lineTotal,
                ]);

                $grossSubtotal += $grossBase;
                $discountTotal += $discountAmount;
                $netSubtotal += $netCost;
                $taxTotal += $taxAmount;
                $lineGrandTotal += $lineTotal;
            }

            // Apply invoice-level discount on the line-item grand total
            $invoiceDiscountAmount = $this->calculateDiscountAmount($lineGrandTotal, $invoiceDiscountType, $invoiceDiscountValue);
            $afterInvoiceDiscount = $lineGrandTotal - $invoiceDiscountAmount;

            // Apply order tax after invoice discount
            $orderTaxAmount = $afterInvoiceDiscount * ($orderTaxRate / 100);

            // Final grand total = line total - invoice discount + order tax + shipping
            $finalGrandTotal = $afterInvoiceDiscount + $orderTaxAmount + $shippingCharges;

            // Preserve existing payments: balance_due = grand_total - total_paid
            $totalPaid = (float) $purchaseOrder->total_paid;
            $balanceDue = round($finalGrandTotal - $totalPaid, 4);
            $paymentStatus = $totalPaid <= 0 ? 'UNPAID' : ($totalPaid >= $finalGrandTotal ? 'PAID' : 'PARTIALLY_PAID');

            $purchaseOrder->update([
                'branch_id' => $branchId,
                'supplier_id' => $validated['supplier_id'],
                'order_date' => $validated['order_date'],
                'expected_date' => $validated['expected_date'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $discountTotal,
                'invoice_discount_type' => $invoiceDiscountType,
                'invoice_discount_value' => $invoiceDiscountValue,
                'invoice_discount_amount' => $invoiceDiscountAmount,
                'net_subtotal' => $netSubtotal,
                'tax_total' => $taxTotal,
                'order_tax_rate' => $orderTaxRate,
                'order_tax_rate_id' => $orderTaxRateModel?->id,
                'order_tax_amount' => $orderTaxAmount,
                'grand_total' => $finalGrandTotal,
                'shipping_address' => $validated['shipping_address'] ?? null,
                'shipping_charges' => $shippingCharges,
                'shipping_status' => $validated['shipping_status'] ?? 'PENDING',
                'delivered_to' => $validated['delivered_to'] ?? null,
                'delivery_person' => $validated['delivery_person'] ?? null,
                'shipping_document' => $validated['shipping_document'] ?? null,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
            ]);

            $this->logAudit('updated', $purchaseOrder->fresh('items'), $oldValues);
        });

        return response()->json([
            'data' => $purchaseOrder->fresh(['supplier:id,name', 'items.product:id,name,sku']),
        ]);
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $po = $purchaseOrder->load(['items', 'supplier']);

        // Check if the PO has any GRNs / received quantity
        $grns = GoodsReceivedNote::where('purchase_order_id', $po->id)->get();
        $hasReceivedQty = PurchaseOrderItem::where('purchase_order_id', $po->id)
            ->where('received_qty', '>', 0)
            ->exists();

        if ($grns->isNotEmpty() || $hasReceivedQty) {
            // Block only when a COMPLETED sale consumed this PO's received
            // stock — drafts, trashed sales, and sales drawn from other
            // batches must not freeze the order forever.
            $grnIds = $grns->pluck('id');
            $grnItemsForCheck = GoodsReceivedNoteItem::whereIn('goods_received_note_id', $grnIds)->get();

            $hasSoldStock = ReceiptStockGuard::soldFromReceipt($grnItemsForCheck, $po->branch_id);

            if ($hasSoldStock) {
                return response()->json([
                    'message' => __('Cannot delete received purchase, some stock are sold.'),
                ], 422);
            }

            // No stock sold — reverse all stock and delete GRNs, then delete PO
            DB::transaction(function () use ($po, $grns) {
                $poBranchId = $po->branch_id;
                $grnNumbers = $grns->pluck('grn_number')->all();

                foreach ($grns as $grn) {
                    $grnItems = GoodsReceivedNoteItem::where('goods_received_note_id', $grn->id)->get();

                    foreach ($grnItems as $item) {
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

                            StockMovement::log([
                                'product_id' => $productId,
                                'batch_id' => $batch->id ?? null,
                                'branch_id' => $poBranchId,
                                'movement_type' => 'GRN_REVERSAL',
                                'reference_no' => $grn->grn_number,
                                'reference_type' => 'PO_DELETE',
                                'party_name' => $po->supplier?->name,
                                'original_qty' => $originalQty,
                                'quantity_delta' => -$recvQty,
                                'new_qty' => (float) $masterStock->quantity,
                                'unit_cost' => (float) $item->net_unit_cost,
                                'notes' => "PO deletion reversal: {$po->po_number}, GRN: {$grn->grn_number}",
                            ]);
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
                }

                // Void the ledger BEFORE the rows are trashed — the GRN and
                // payment rows stay for restore, but their journals must not
                // keep claiming inventory/AP/cash while the PO is gone.
                $poster = app(AccountingPoster::class);
                foreach ($grns as $grn) {
                    $poster->voidSource('goods_received', $grn->id, $po->company_id, "PO {$po->po_number} deleted");
                }
                foreach (PurchasePayment::where('purchase_order_id', $po->id)->pluck('id') as $paymentId) {
                    $poster->voidSource('purchase_payment', $paymentId, $po->company_id, "PO {$po->po_number} deleted");
                }

                // Soft-delete GRNs (preserve for recycle bin)
                foreach ($grns as $grn) {
                    $grn->delete();
                }

                // Soft-delete the PO (preserve items & payments for recycle bin restore)
                $this->logAudit('deleted', $po, $po->getAttributes() + [
                    'items' => $po->items()->get()->toArray(),
                    'reversed_grns' => $grnNumbers,
                ]);
                $po->delete();
            });

            return response()->json(['message' => __('Purchase order moved to recycle bin. Stock reversed.')]);
        }

        // No received quantity — simple soft-delete (void payment journals
        // defensively; an unreceived PO shouldn't carry any, but stale data
        // must not leave live ledger entries behind).
        if (!in_array($po->status, ['PENDING', 'ORDERED'])) {
            return response()->json([
                'message' => __('Only pending or ordered purchase orders with no received quantity can be deleted.'),
            ], 422);
        }

        // Journal voids + soft-delete + audit commit together — a void
        // failure must not leave a live ledger entry on a trashed PO.
        DB::transaction(function () use ($po) {
            $poster = app(AccountingPoster::class);
            foreach (PurchasePayment::where('purchase_order_id', $po->id)->pluck('id') as $paymentId) {
                $poster->voidSource('purchase_payment', $paymentId, $po->company_id, "PO {$po->po_number} deleted");
            }

            $this->logAudit('deleted', $po, $po->getAttributes() + [
                'items' => $po->items()->get()->toArray(),
            ]);
            $po->delete();
        });

        return response()->json(['message' => __('Purchase order moved to recycle bin.')]);
    }

    public function nextPoNumber(): JsonResponse
    {
        $companyId = session('current_company_id');
        $prefix = "PO-".now()->year."-";
        $key = 'posbot.purchase_order:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new PurchaseOrder)->getTable(), 'po_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return response()->json([
            'data' => ['po_number' => $prefix.str_pad($next, 4, '0', STR_PAD_LEFT)],
        ]);
    }

    /**
     * Return the most recent unit cost paid to a given supplier for one or
     * more products. Used by the purchase order creation form to display
     * "previous price" hints below the unit cost field.
     *
     * Prefers Goods Received Note items (the actual cost billed on receipt)
     * and falls back to Purchase Order items (the ordered cost) when no GRN
     * exists yet for that product+supplier.
     */
    public function supplierProductPrice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', \App\Support\TenantRule::existsForBranch('suppliers')],
            'product_ids' => ['required', 'string', 'max:2000'],
        ]);

        $supplierId = (int) $validated['supplier_id'];
        $productIds = collect(explode(',', $validated['product_ids']))
            ->map(fn ($id) => (int) trim($id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return response()->json(['data' => []]);
        }

        // 1) Latest GRN item unit cost per product (actual received cost).
        $grnItems = GoodsReceivedNoteItem::query()
            ->select(
                'goods_received_note_items.id',
                'goods_received_note_items.goods_received_note_id',
                'goods_received_note_items.product_id',
                'goods_received_note_items.gross_unit_cost',
                'goods_received_note_items.net_unit_cost',
                'goods_received_note_items.quantity_received',
                'goods_received_note_items.discount_type',
                'goods_received_note_items.discount_value'
            )
            ->join('goods_received_notes', 'goods_received_notes.id', '=', 'goods_received_note_items.goods_received_note_id')->whereNull('goods_received_notes.deleted_at')
            ->where('goods_received_notes.company_id', \App\Support\BranchScope::companyId())
            ->whereIn('goods_received_note_items.product_id', $productIds)
            ->where('goods_received_notes.supplier_id', $supplierId)
            ->orderByDesc('goods_received_notes.received_date')
            ->orderByDesc('goods_received_note_items.id')
            ->with(['goodsReceivedNote:id,grn_number,received_date'])
            ->get();

        $latestByProduct = [];
        foreach ($grnItems as $item) {
            $pid = $item->product_id;
            if (!isset($latestByProduct[$pid])) {
                $latestByProduct[$pid] = [
                    'product_id' => $pid,
                    'unit_cost' => (float) $item->gross_unit_cost,
                    'net_unit_cost' => (float) $item->net_unit_cost,
                    'quantity' => (float) $item->quantity_received,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'document_no' => $item->goodsReceivedNote?->grn_number,
                    'document_date' => $item->goodsReceivedNote?->received_date,
                    'source' => 'grn',
                ];
            }
        }

        // 2) Fall back to PO items for products with no GRN history.
        $missingProductIds = array_values(array_diff($productIds, array_keys($latestByProduct)));
        if (!empty($missingProductIds)) {
            $poItems = PurchaseOrderItem::query()
                ->select(
                    'purchase_order_items.id',
                    'purchase_order_items.purchase_order_id',
                    'purchase_order_items.product_id',
                    'purchase_order_items.unit_cost',
                    'purchase_order_items.received_qty',
                    'purchase_order_items.discount_type',
                    'purchase_order_items.discount_value'
                )
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->whereNull('purchase_orders.deleted_at')
                ->where('purchase_orders.company_id', \App\Support\BranchScope::companyId())
                ->whereIn('purchase_order_items.product_id', $missingProductIds)
                ->where('purchase_orders.supplier_id', $supplierId)
                ->where('purchase_order_items.received_qty', '>', 0)
                ->orderByDesc('purchase_orders.order_date')
                ->orderByDesc('purchase_order_items.id')
                ->with(['purchaseOrder:id,po_number,order_date'])
                ->get();

            foreach ($poItems as $item) {
                $pid = $item->product_id;
                if (!isset($latestByProduct[$pid])) {
                    $latestByProduct[$pid] = [
                        'product_id' => $pid,
                        'unit_cost' => (float) $item->unit_cost,
                        'net_unit_cost' => (float) $item->unit_cost,
                        'quantity' => (float) $item->received_qty,
                        'discount_type' => $item->discount_type,
                        'discount_value' => (float) $item->discount_value,
                        'document_no' => $item->purchaseOrder?->po_number,
                        'document_date' => $item->purchaseOrder?->order_date,
                        'source' => 'received_po',
                    ];
                }
            }
        }

        return response()->json(['data' => array_values($latestByProduct)]);
    }

    /**
     * Resolve the tax rate applied to each submitted purchase line.
     *
     * A submitted tax_rate_id wins (any configured active rate in this company —
     * supplier invoices legitimately carry different rates); otherwise the
     * product's configured default; otherwise untaxed. The numeric tax_rate
     * request field is never trusted.
     *
     * @return array<int, \App\Models\POSbot\TaxRate|null>
     */
    private function resolveItemTaxes(array $validated): array
    {
        $products = Product::whereIn('id',
            collect($validated['items'])->pluck('product_id')->unique()->all()
        )->with('taxRate.subTaxes:id,rate,is_active')->get()->keyBy('id');

        $resolved = [];
        foreach ($validated['items'] as $i => $item) {
            $submitted = !empty($item['tax_rate_id']) ? (int) $item['tax_rate_id'] : null;
            $rate = $submitted
                ? \App\Support\TaxResolver::find($submitted)
                : $products->get((int) $item['product_id'])?->taxRate;
            $resolved[$i] = ($rate && $rate->is_active) ? $rate : null;
        }

        return $resolved;
    }

    /**
     * The PO lifecycle drives stock receipts, supplier liability and
     * payments — every mutation writes an audit row carrying the order
     * snapshot (+ line items) so deleted/edited orders stay traceable.
     */
    private function logAudit(string $action, PurchaseOrder $order, ?array $oldValues = null): void
    {
        $descriptions = [
            'created' => "Purchase order {$order->po_number} created",
            'updated' => "Purchase order {$order->po_number} updated",
            'deleted' => "Purchase order {$order->po_number} deleted",
        ];

        AuditLog::create([
            'company_id' => $order->company_id ?? session('current_company_id'),
            'branch_id' => $order->branch_id,
            'user_id' => Auth::id(),
            'module' => 'purchases',
            'action' => $action,
            'subject_type' => 'PurchaseOrder',
            'subject_id' => $order->id,
            'subject_name' => $order->po_number,
            'description' => $descriptions[$action] ?? "Purchase order {$order->po_number} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'deleted' ? null : $order->getAttributes() + [
                'items' => $order->items->toArray(),
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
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
}
