<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\AccountingPoster;
use App\Support\BranchScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use App\Models\POSbot\Sale;
use App\Models\POSbot\Product;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Expense;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\StockTransfer;
use App\Models\POSbot\OpeningStockHeader;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\GoodsReceivedNote;

use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\GoodsReceivedNoteItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\SalePayment;
use App\Support\TableParams;

class TrashController extends Controller
{
    use SortsTable;
    /**
     * Map of trash types to their model classes and display config.
     */
    private const TYPE_MAP = [
        'sales'               => Sale::class,
        'products'            => Product::class,
        'customers'           => Customer::class,
        'suppliers'           => Supplier::class,
        'quotations'          => Quotation::class,
        'proformas'           => Proforma::class,
        'purchases'           => PurchaseOrder::class,
        'expenses'            => Expense::class,
        'sales_returns'       => SalesReturn::class,
        'stock_transfers'     => StockTransfer::class,
        'stock_adjustments'  => StockAdjustmentHeader::class,
        'grns'                => GoodsReceivedNote::class,
        'opening_stock'       => OpeningStockHeader::class,
    ];

    /**
     * Display fields per type for the listing.
     */
    private const DISPLAY_FIELDS = [
        'sales' => ['number' => 'invoice_no', 'date' => 'sale_date', 'label' => 'Invoice'],
        'products' => ['number' => 'sku', 'date' => null, 'label' => 'SKU', 'name' => 'name'],
        'customers' => ['number' => 'code', 'date' => null, 'label' => 'Code', 'name' => 'name'],
        'suppliers' => ['number' => 'code', 'date' => null, 'label' => 'Code', 'name' => 'name'],
        'quotations' => ['number' => 'quote_number', 'date' => 'quote_date', 'label' => 'Quote'],
        'proformas' => ['number' => 'proforma_number', 'date' => 'proforma_date', 'label' => 'Proforma'],
        'purchases' => ['number' => 'po_number', 'date' => 'order_date', 'label' => 'PO'],
        'expenses' => ['number' => 'expense_number', 'date' => 'expense_date', 'label' => 'Expense'],
        'sales_returns' => ['number' => 'return_number', 'date' => 'return_date', 'label' => 'Return'],
        'stock_transfers' => ['number' => 'transfer_number', 'date' => 'dispatch_date', 'label' => 'Transfer'],
        'stock_adjustments' => ['number' => 'reference_no', 'date' => 'adjustment_date', 'label' => 'Adjustment'],
        'grns' => ['number' => 'grn_number', 'date' => 'received_date', 'label' => 'GRN'],
        'opening_stock' => ['number' => 'reference_no', 'date' => 'entry_date', 'label' => 'Opening Stock'],
    ];

    /**
     * List trashed records, optionally filtered by type.
     */
    public function index(Request $request): JsonResponse
    {
        $type = $request->get('type', 'sales');
        $search = $request->get('search', '');
        $perPage = TableParams::perPage($request, 15);

        if (!isset(self::TYPE_MAP[$type])) {
            return response()->json(['message' => __('Invalid trash type.')], 422);
        }

        $modelClass = self::TYPE_MAP[$type];
        $display = self::DISPLAY_FIELDS[$type];

        $query = $modelClass::withoutGlobalScopes(['company', 'branch'])
            ->onlyTrashed()
            ->whereNotNull('deleted_at');

        // Apply company scope manually — no session company means nothing
        // is visible (fail closed, never another tenant's trash).
        $companyId = session('current_company_id');
        if (!$companyId) {
            return response()->json(array_merge(
                (new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage))->toArray(),
                ['type' => $type, 'display' => $display]
            ));
        }
        $query->where('company_id', $companyId);

        // Apply branch scope manually
        $table = (new $modelClass())->getTable();
        if (Schema::hasColumn($table, 'branch_id')) {
            BranchScope::constrain($query, 'branch_id');
        }

        // Search
        if ($search) {
            $query->where(function ($q) use ($search, $display, $table) {
                $numberCol = $display['number'] ?? null;
                if ($numberCol && Schema::hasColumn($table, $numberCol)) {
                    $q->orWhere($numberCol, 'like', "%{$search}%");
                }
                $nameCol = $display['name'] ?? null;
                if ($nameCol && Schema::hasColumn($table, $nameCol)) {
                    $q->orWhere($nameCol, 'like', "%{$search}%");
                }
            });
        }

        $sortable = [
            'id' => "{$table}.id",
            'deleted_at' => "{$table}.deleted_at",
        ];
        foreach (array_filter([$display['number'] ?? null, $display['date'] ?? null, $display['name'] ?? null, 'status', 'grand_total', 'amount']) as $column) {
            if (Schema::hasColumn($table, $column)) {
                $sortable[$column] = "{$table}.{$column}";
            }
        }

        $this->applySort($query, $request, $sortable, "{$table}.deleted_at");

        $perPage = min(max($perPage, 1), 100);
        $records = $query->paginate($perPage);

        return response()->json(array_merge($records->toArray(), [
            'type' => $type,
            'display' => $display,
        ]));
    }

    /**
     * Get counts of trashed records per type.
     */
    public function counts(): JsonResponse
    {
        $companyId = session('current_company_id');
        $counts = [];

        foreach (self::TYPE_MAP as $type => $modelClass) {
            $query = $modelClass::withoutGlobalScopes(['company', 'branch'])
                ->onlyTrashed();

            if ($companyId) {
                $query->where('company_id', $companyId);
            }

            $table = (new $modelClass())->getTable();
            if (Schema::hasColumn($table, 'branch_id')) {
                BranchScope::constrain($query, 'branch_id');
            }

            $counts[$type] = $query->count();
        }

        return response()->json(['data' => $counts]);
    }

    /**
     * Restore a soft-deleted record.
     */
    public function restore(Request $request, string $type, int $id): JsonResponse
    {
        if (!isset(self::TYPE_MAP[$type])) {
            return response()->json(['message' => __('Invalid trash type.')], 422);
        }

        $modelClass = self::TYPE_MAP[$type];

        $record = $modelClass::withoutGlobalScopes(['company', 'branch'])
            ->onlyTrashed()
            ->find($id);

        if (!$record) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        // Verify company access — missing session company must also fail.
        $companyId = session('current_company_id');
        if (!$companyId || $record->company_id != $companyId) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        // Verify branch access (restricted users may only touch their branches)
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null && (! $record->branch_id || ! in_array((int) $record->branch_id, $accessible, true))) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        try {
            DB::transaction(function () use ($record, $type) {
            // For sales: re-deduct stock since the original delete reversed stock
            if ($type === 'sales') {
                $this->reDeductSaleStock($record);
            }

            // For purchase orders with GRNs: re-add stock since the original delete reversed stock
            if ($type === 'purchases') {
                $this->reAddPurchaseStock($record);
            }

            // For stock adjustments: re-apply stock since the original delete reversed stock
            if ($type === 'stock_adjustments') {
                $this->reApplyAdjustmentStock($record);
            }

            // Restore GRNs linked to this PO
            if ($type === 'purchases') {
                GoodsReceivedNote::withoutGlobalScopes(['company', 'branch'])
                    ->onlyTrashed()
                    ->where('purchase_order_id', $record->id)
                    ->restore();
            }

            $record->restore();

            // A restored COMPLETED sale goes back into the ledger — its
            // pos_sale + payment journals were voided on delete. Payment
            // journals repost first so postSale skips them as external.
            if ($type === 'sales' && $record->status === 'COMPLETED') {
                app(AccountingPoster::class)->repostSale($record->fresh());
            }

            // A restored PO brings its GRNs and payments back into the
            // ledger — all were voided when the PO was deleted. Both posts
            // are repost-idempotent (void-then-post on the same source).
            if ($type === 'purchases') {
                $poster = app(AccountingPoster::class);
                foreach (GoodsReceivedNote::where('purchase_order_id', $record->id)->get() as $grn) {
                    $poster->postGoodsReceived($grn);
                }
                foreach (PurchasePayment::where('purchase_order_id', $record->id)->get() as $payment) {
                    $poster->postPurchasePayment($payment);
                }
            }

            $this->logTrashAudit('restored', $type, $record);
        });
        } catch (QueryException $e) {
            // A trashed product frees its SKU/barcode for reuse — if a new
            // product took it, the restore collides with the unique index.
            // Translate that into a 422 instead of a raw 500; FK errors and
            // anything else still propagate untouched.
            $isUnique = ($e->errorInfo[1] ?? null) === 1062
                || str_contains($e->getMessage(), 'UNIQUE constraint failed');
            if ($type === 'products' && $isUnique) {
                $field = str_contains($e->getMessage(), 'barcode_live') ? 'barcode' : 'sku';
                $msg = "Cannot restore: another product already uses this {$field}.";

                return response()->json([
                    'message' => $msg,
                    'errors' => [$field => [$msg]],
                ], 422);
            }
            throw $e;
        }

        return response()->json(['message' => __('Record restored successfully.')]);
    }

    /**
     * Permanently delete a soft-deleted record.
     */
    public function forceDelete(Request $request, string $type, int $id): JsonResponse
    {
        if (!isset(self::TYPE_MAP[$type])) {
            return response()->json(['message' => __('Invalid trash type.')], 422);
        }

        $modelClass = self::TYPE_MAP[$type];

        $record = $modelClass::withoutGlobalScopes(['company', 'branch'])
            ->onlyTrashed()
            ->find($id);

        if (!$record) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        // Verify company access — missing session company must also fail.
        $companyId = session('current_company_id');
        if (!$companyId || $record->company_id != $companyId) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        // Verify branch access (restricted users may only touch their branches)
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null && (! $record->branch_id || ! in_array((int) $record->branch_id, $accessible, true))) {
            return response()->json(['message' => __('Record not found in trash.')], 404);
        }

        // Snapshot before the child deletes — force-delete leaves the
        // audit row as the only trace of what was erased.
        $oldValues = $record->getAttributes() + [
            'items' => method_exists($record, 'items')
                ? $record->items()->get()->toArray() : [],
        ];

        DB::transaction(function () use ($record, $type, $oldValues) {
            // A trashed sale already voided its journals on soft-delete, but
            // voiding again is a no-op on non-posted journals — this also
            // covers rows trashed before the cascade void existed. Hard-
            // deleting payment rows without it orphans their journals.
            if ($type === 'sales') {
                app(AccountingPoster::class)->voidSale($record, "Sale {$record->invoice_no} permanently deleted");

                // Loyalty survives the bin (restore reposts it) but not
                // permanent deletion — claw the earn / restore the redeem.
                // Net-aware no-op when the sale never posted or was already
                // reversed by a draft/convert transition.
                if (app()->bound('loyalty.service')) {
                    app('loyalty.service')->reverseSale($record, "Sale {$record->invoice_no} permanently deleted");
                }
            }

            // Same for purchase-side sources: a trashed PO/GRN voided its
            // journals on soft-delete, but rows trashed before that cascade
            // existed can still carry live journals into force-delete.
            if ($type === 'purchases' || $type === 'grns') {
                $poster = app(AccountingPoster::class);
                $reason = $type === 'purchases'
                    ? "PO {$record->po_number} permanently deleted"
                    : "GRN {$record->grn_number} permanently deleted";
                $paymentQuery = $type === 'purchases'
                    ? PurchasePayment::where('purchase_order_id', $record->id)
                    : PurchasePayment::where('goods_received_note_id', $record->id);
                foreach ($paymentQuery->pluck('id') as $paymentId) {
                    $poster->voidSource('purchase_payment', $paymentId, $record->company_id, $reason);
                }
                if ($type === 'grns') {
                    $poster->voidSource('goods_received', $record->id, $record->company_id, $reason);
                }
            }

            // sales_returns / sale_refunds cascade on original_sale_id and
            // sales_return_items cascade on sale_items — force-deleting a
            // sale with returns would silently erase the return and refund
            // records. Returns have no delete path, so such a sale is
            // permanent history.
            if ($type === 'sales' && $record->salesReturns()->withTrashed()->exists()) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Cannot permanently delete a sale that has recorded returns.'),
                ], 422));
            }

            // Every transactional item/movement table cascades on
            // product_id — a hard delete would erase line history from live
            // documents across the whole module. Refuse when any reference
            // exists.
            if ($type === 'products') {
                $referenced = collect([
                    'sale_items', 'sales_return_items', 'purchase_order_items',
                    'goods_received_note_items', 'stock_adjustment_items',
                    'stock_transfer_items', 'opening_stock_headers',
                    'opening_stock_items', 'quotation_items', 'proforma_items',
                    'stock_movements', 'master_product_stocks', 'product_batches',
                ])->contains(fn ($table) => DB::table($table)->where('product_id', $record->id)->exists());
                if ($referenced) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Cannot permanently delete a product that has transaction history.'),
                    ], 422));
                }
            }

            // Delete child records
            if (method_exists($record, 'items')) {
                $record->items()->delete();
            }
            if (method_exists($record, 'payments')) {
                $record->payments()->delete();
            }

            // For purchases: also force-delete linked GRNs
            if ($type === 'purchases') {
                $grns = GoodsReceivedNote::withoutGlobalScopes(['company', 'branch'])
                    ->onlyTrashed()
                    ->where('purchase_order_id', $record->id)
                    ->get();
                foreach ($grns as $grn) {
                    $poster->voidSource('goods_received', $grn->id, $record->company_id, "PO {$record->po_number} permanently deleted");
                    if (method_exists($grn, 'items')) {
                        $grn->items()->delete();
                    }
                    if (method_exists($grn, 'payments')) {
                        $grn->payments()->delete();
                    }
                    $grn->forceDelete();
                }
            }

            $this->logTrashAudit('permanently_deleted', $type, $record, $oldValues);
            $record->forceDelete();
        });

        return response()->json(['message' => __('Record permanently deleted.')]);
    }

    /**
     * Trash mutations resurrect erased records or erase them for good —
     * both are privileged, and force-delete especially must leave a trace
     * (the audit snapshot is all that survives a hard delete).
     */
    private function logTrashAudit(string $action, string $type, $record, ?array $oldValues = null): void
    {
        $numberCol = self::DISPLAY_FIELDS[$type]['number'] ?? null;
        $subjectName = ($numberCol && isset($record->{$numberCol}))
            ? (string) $record->{$numberCol}
            : "#{$record->id}";

        \App\Models\HRMbot\AuditLog::create([
            'company_id' => $record->company_id ?? session('current_company_id'),
            'branch_id' => $record->branch_id ?? null,
            'user_id' => \Illuminate\Support\Facades\Auth::id(),
            'module' => 'trash',
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $record->id,
            'subject_name' => $subjectName,
            'description' => "{$type} {$subjectName} {$action}",
            'old_values' => $oldValues,
            'new_values' => $action === 'restored' ? $record->getAttributes() : null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Re-deduct stock when restoring a sale.
     */
    private function reDeductSaleStock(Sale $sale): void
    {
        $sale->load(['items.product', 'items.batch', 'items.batchSplits.batch']);
        $branchId = $sale->branch_id ?: session('current_branch_id');

        foreach ($sale->items as $item) {
            $product = $item->product;
            if (!$product || !$product->track_stock) {
                continue;
            }

            $qty = (float) $item->quantity;

            // Deduct from master stock — guarded: restoring a sale whose
            // stock has since been sold elsewhere must fail with a reason,
            // not silently clamp at zero and overstate inventory.
            $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
            if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Cannot restore sale :p1: insufficient stock for product :p2. Available: ', ['p1' => $sale->invoice_no, 'p2' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Needed: {$qty}",
                ], 422));
            }

            // Re-deduct per recorded portion — each split drains the lot it
            // actually came from. Draining the full line from batch_id alone
            // over-deducts the first batch on multi-lot lines. Legacy items
            // (no split rows) fall back to the line's batch_id.
            $splits = $item->batchSplits;
            $portions = $splits->isNotEmpty()
                ? $splits->map(fn ($s) => [
                    'batch_id' => $s->batch_id,
                    'quantity' => (float) $s->quantity,
                    'batch_number' => $s->batch?->batch_number,
                ])->all()
                : ($item->batch_id
                    ? [['batch_id' => $item->batch_id, 'quantity' => $qty,
                        'batch_number' => $item->batch?->batch_number]]
                    : []);

            foreach ($portions as $portion) {
                $batch = ProductBatch::find($portion['batch_id']);
                if ($batch && ! $batch->subtractQuantityIfAvailable($portion['quantity'])) {
                    throw new HttpResponseException(response()->json([
                        'message' => "Cannot restore sale {$sale->invoice_no}: insufficient stock in batch {$batch->batch_number} for product {$product->name}. Available: ".(float) $batch->fresh()->current_quantity.", Needed: {$portion['quantity']}",
                    ], 422));
                }
            }

            foreach (\App\Models\POSbot\SaleItemBatch::movementPayloads($portions, $qty, (float) $masterStock->quantity, [
                'product_id' => $item->product_id,
                'branch_id' => $branchId,
                'movement_type' => 'POS_SALE',
                'reference_no' => $sale->invoice_no,
                'reference_type' => 'SALE',
                'party_name' => $sale->customer?->name ?? 'Walk-in Customer',
                'unit_cost' => (float) $item->unit_cost,
                'notes' => "Restored sale: {$sale->invoice_no}",
            ]) as $movementPayload) {
                StockMovement::log($movementPayload);
            }
        }
    }

    /**
     * Re-add stock when restoring a purchase order (with GRNs).
     */
    private function reAddPurchaseStock(PurchaseOrder $po): void
    {
        // The PO's delete trashed its GRNs too — the relation's SoftDeletes
        // scope hides them, so load withTrashed or the re-add silently
        // no-ops (GRNs are un-trashed later in the restore transaction).
        $grns = GoodsReceivedNote::withTrashed()
            ->where('purchase_order_id', $po->id)
            ->with('items')
            ->get();
        $branchId = $po->branch_id ?: session('current_branch_id');

        foreach ($grns as $grn) {
            foreach ($grn->items as $item) {
                $recvQty = (float) $item->quantity_received;
                $productId = $item->product_id;

                // Re-add to batch stock
                if (!empty($item->batch_no)) {
                    $batch = ProductBatch::where('product_id', $productId)
                        ->where('batch_number', $item->batch_no)
                        ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                        ->first();
                    if ($batch) {
                        $batch->addQuantity($recvQty);
                    }
                }

                // Re-add to master stock — create the row if it vanished
                // since the delete rather than silently dropping the re-add.
                $masterStock = MasterProductStock::where('product_id', $productId)
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->first()
                    ?? MasterProductStock::getOrCreateForProduct($productId, $branchId);

                $originalQty = (float) $masterStock->quantity;
                $masterStock->addQuantity($recvQty);

                StockMovement::log([
                    'product_id' => $productId,
                    'batch_id' => $batch->id ?? null,
                    'branch_id' => $branchId,
                    'movement_type' => 'PURCHASE_RECEIPT',
                    'reference_no' => $grn->grn_number,
                    'reference_type' => 'PO_RESTORE',
                    'party_name' => $po->supplier?->name,
                    'original_qty' => $originalQty,
                    'quantity_delta' => $recvQty,
                    'new_qty' => (float) $masterStock->quantity,
                    'unit_cost' => (float) $item->net_unit_cost,
                    'notes' => "Restored PO: {$po->po_number}, GRN: {$grn->grn_number}",
                ]);

                // Re-add received quantity to PO items
                if ($item->po_item_id) {
                    $poItem = PurchaseOrderItem::find($item->po_item_id);
                    if ($poItem) {
                        $poItem->received_qty = (float) $poItem->received_qty + $recvQty;
                        $poItem->save();
                    }
                }
            }
        }
    }

    /**
     * Re-apply stock when restoring a posted stock adjustment.
     */
    private function reApplyAdjustmentStock(StockAdjustmentHeader $adjustment): void
    {
        if ($adjustment->status !== 'posted') {
            return;
        }

        $adjustment->load(['items.product']);
        $branchId = $adjustment->branch_id ?: session('current_branch_id');

        foreach ($adjustment->items as $item) {
            $product = $item->product;
            if (!$product || !$product->track_stock) {
                continue;
            }

            $qty = (float) $item->adjusted_quantity;
            $isAdd = $item->direction === 'ADD';

            $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
            $originalQty = (float) $masterStock->quantity;

            if ($isAdd) {
                $masterStock->addQuantity($qty);
                $delta = $qty;
            } else {
                // Guarded — restoring a SUBTRACT the stock can no longer
                // cover must fail with a reason, not clamp at zero.
                if (! $masterStock->subtractQuantityIfAvailable($qty)) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Cannot restore adjustment :p1: insufficient stock for product :p2. Available: ', ['p1' => $adjustment->reference_no, 'p2' => $product->name]).(float) $masterStock->fresh()->available_quantity.", Needed: {$qty}",
                    ], 422));
                }
                $delta = -$qty;
            }

            // Re-apply the batch-level effect the original post recorded —
            // item.batch_id is the batch the post resolved and bound.
            if ($item->batch_id) {
                $batch = ProductBatch::find($item->batch_id);
                if ($batch) {
                    if ($isAdd) {
                        $batch->addQuantity($qty);
                    } elseif (! $batch->subtractQuantityIfAvailable($qty)) {
                        throw new HttpResponseException(response()->json([
                            'message' => "Cannot restore adjustment {$adjustment->reference_no}: insufficient stock in batch {$batch->batch_number} for product {$product->name}. Available: ".(float) $batch->fresh()->current_quantity.", Needed: {$qty}",
                        ], 422));
                    }
                }
            }

            StockMovement::log([
                'product_id' => $item->product_id,
                'batch_id' => $item->batch_id ?? null,
                'branch_id' => $branchId,
                'movement_type' => $isAdd ? 'ADJUSTMENT_ADD' : 'ADJUSTMENT_SUBTRACT',
                'reference_no' => $adjustment->reference_no,
                'reference_type' => 'ADJUSTMENT_RESTORE',
                'original_qty' => $originalQty,
                'quantity_delta' => $delta,
                'new_qty' => (float) $masterStock->quantity,
                'notes' => "Restored adjustment: {$adjustment->reference_no}",
            ]);
        }
    }
}
