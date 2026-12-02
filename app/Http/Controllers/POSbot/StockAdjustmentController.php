<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\NumberSequence;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\StockAdjustmentItem;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\Product;
use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Support\AccountingPoster;
use App\Support\BatchExpiryPolicy;
use App\Support\Idempotent;
use App\Support\StateLock;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class StockAdjustmentController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockAdjustmentHeader::query()
            ->select('stock_adjustment_headers.*')
            ->leftJoin('branches', 'stock_adjustment_headers.branch_id', '=', 'branches.id')
            ->leftJoin('users as adjustment_creators', 'stock_adjustment_headers.created_by', '=', 'adjustment_creators.id')
            ->with(['items.product:id,name,sku,cost_price', 'items.batch:id,unit_cost', 'creator:id,name', 'branch:id,name,code']);

        if ($request->filled('status')) {
            $query->where('stock_adjustment_headers.status', $request->status);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('stock_adjustment_headers.branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('stock_adjustment_headers.branch_id', $branchId);
            }
        }

        if ($request->filled('added_by')) {
            $query->where('stock_adjustment_headers.created_by', $request->added_by);
        }

        if ($request->filled('product_id')) {
            $query->whereHas('items', function ($q) use ($request) {
                $q->where('stock_adjustment_items.product_id', $request->product_id);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('stock_adjustment_headers.adjustment_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('stock_adjustment_headers.adjustment_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('stock_adjustment_headers.reference_no', 'like', "%{$search}%")
                    ->orWhere('stock_adjustment_headers.notes', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%")
                    ->orWhere('branches.code', 'like', "%{$search}%")
                    ->orWhere('adjustment_creators.name', 'like', "%{$search}%")
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->where('stock_adjustment_items.reason', 'like', "%{$search}%")
                            ->orWhereHas('product', function ($pq) use ($search) {
                                $pq->where('products.name', 'like', "%{$search}%")
                                    ->orWhere('products.sku', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $this->applySort($query, $request, [
            'reference_no' => 'stock_adjustment_headers.reference_no',
            'adjustment_date' => 'stock_adjustment_headers.adjustment_date',
            'branch' => 'branches.name',
            'total_items' => 'stock_adjustment_headers.total_items',
            'net_quantity' => 'stock_adjustment_headers.net_quantity',
            'created_by' => 'adjustment_creators.name',
            'status' => 'stock_adjustment_headers.status',
            'created_at' => 'stock_adjustment_headers.created_at',
        ], 'stock_adjustment_headers.created_at');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'stock_adjustments', 'Stock Adjustments')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'reference_no', 'label' => __('Reference #'), 'accessor' => fn($row) => $row->reference_no],
            ['name' => 'adjustment_date', 'label' => __('Adjustment Date'), 'accessor' => fn($row) => $row->adjustment_date],
            ['name' => 'branch', 'label' => __('Branch / Location'), 'accessor' => fn($row) => $row->branch->name ?? 'Head Office'],
            ['name' => 'total_items', 'label' => __('Items'), 'accessor' => fn($row) => $row->total_items],
            ['name' => 'net_quantity', 'label' => __('Net Qty'), 'accessor' => fn($row) => $row->net_quantity],
            ['name' => 'total_value', 'label' => __('Adj. Value'), 'accessor' => fn($row) => $row->total_value],
            ['name' => 'created_by', 'label' => __('Added By'), 'accessor' => fn($row) => $row->creator->name ?? ''],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'created_at', 'label' => __('Added On'), 'accessor' => fn($row) => $row->created_at],
        ];
    }

    public function show(StockAdjustmentHeader $stockAdjustmentHeader): JsonResponse
    {
        return response()->json([
            'data' => $stockAdjustmentHeader->load(['items.product', 'items.batch', 'creator:id,name']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(StockAdjustmentHeader::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'adjustment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,posted'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.direction' => ['required', 'in:ADD,SUBTRACT'],
            'items.*.adjusted_quantity' => ['required', 'numeric', 'min:0.0001', 'max:999999999.9999'],
            'items.*.reason' => ['required', 'in:DAMAGED,EXPIRED,FOUND,SHRINKAGE,INTERNAL_USE,CORRECTION'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['status'] === 'posted'
            && ! Auth::user()->hasPermission('stock_adjustment.post')) {
            return response()->json([
                'message' => __('Posting an adjustment requires the stock_adjustment.post permission.'),
            ], 403);
        }

        $referenceNo = $this->generateReferenceNo();
        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        // A branch-restricted user with no working location would create an
        // unattributed company-level (NULL branch) adjustment they cannot see.
        if (!$branchId && BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before creating a stock adjustment.'),
                'branch_required' => true,
            ], 422);
        }

        $header = Idempotent::run($request, StockAdjustmentHeader::class, fn () => DB::transaction(function () use ($request, $validated, $referenceNo, $branchId) {
            $totalItems = count($validated['items']);
            $netQuantity = collect($validated['items'])->sum(function ($item) {
                $delta = (float) $item['adjusted_quantity'];
                return $item['direction'] === 'SUBTRACT' ? -$delta : $delta;
            });

            $header = StockAdjustmentHeader::create([
                ...Idempotent::attribute($request),
                'reference_no' => $referenceNo,
                'adjustment_date' => $validated['adjustment_date'],
                'branch_id' => $branchId,
                'total_items' => $totalItems,
                'net_quantity' => $netQuantity,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
                'created_by' => Auth::id(),
                'approved_by' => $validated['status'] === 'posted' ? Auth::id() : null,
            ]);

            foreach ($validated['items'] as $item) {
                $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                $currentQty = (float) $masterStock->quantity;
                $adjQty = (float) $item['adjusted_quantity'];

                if ($item['direction'] === 'ADD') {
                    $newQty = $currentQty + $adjQty;
                } else {
                    $newQty = $currentQty - $adjQty;
                    if ($newQty < 0) {
                        throw new \Illuminate\Validation\ValidationException(
                            validator([], []),
                            response()->json([
                                'message' => __('Cannot subtract :p1 from product ID :p2: current stock is :p3', ['p1' => $adjQty, 'p2' => $item['product_id'], 'p3' => $currentQty]),
                            ], 422)
                        );
                    }
                }

                StockAdjustmentItem::create([
                    'stock_adjustment_header_id' => $header->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'direction' => $item['direction'],
                    'current_quantity' => $currentQty,
                    'adjusted_quantity' => $adjQty,
                    'new_quantity' => $newQty,
                    'reason' => $item['reason'],
                    'notes' => $item['notes'] ?? null,
                ]);

                if ($validated['status'] === 'posted') {
                    $this->applyAdjustmentItemStock($item, $branchId, $referenceNo);
                }
            }

            if ($validated['status'] === 'posted') {
                app(AccountingPoster::class)->postStockAdjustment($header->fresh());
            }

            $this->logAudit($validated['status'] === 'posted' ? 'posted' : 'created', $header);

            return $header;
        }));

        return $this->storeResponse($header, ! $header->wasRecentlyCreated);
    }

    private function storeResponse(StockAdjustmentHeader $header, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => $header->status === 'posted'
                ? 'Stock adjustment posted successfully'
                : 'Stock adjustment saved as draft',
            'replayed' => $replayed,
            'data' => $header->load(['items.product']),
        ], 201);
    }

    public function update(Request $request, StockAdjustmentHeader $stockAdjustmentHeader): JsonResponse
    {
        if ($stockAdjustmentHeader->status !== 'draft') {
            return response()->json([
                'message' => __('Posted adjustments are immutable — create a new adjustment to correct them.'),
            ], 422);
        }

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'adjustment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,posted'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.direction' => ['required', 'in:ADD,SUBTRACT'],
            'items.*.adjusted_quantity' => ['required', 'numeric', 'min:0.0001', 'max:999999999.9999'],
            'items.*.reason' => ['required', 'in:DAMAGED,EXPIRED,FOUND,SHRINKAGE,INTERNAL_USE,CORRECTION'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['status'] === 'posted'
            && ! Auth::user()->hasPermission('stock_adjustment.post')) {
            return response()->json([
                'message' => __('Posting an adjustment requires the stock_adjustment.post permission.'),
            ], 403);
        }

        if ($validated['status'] === 'posted'
            && (int) $stockAdjustmentHeader->created_by === Auth::id()
            && ! Auth::user()->hasPermission('stock_adjustment.manage')) {
            return response()->json([
                'message' => __('The creator of an adjustment cannot post it.'),
            ], 422);
        }

        $branchId = BranchScope::writableBranchId($request, $stockAdjustmentHeader->branch_id);
        $willBePosted = $validated['status'] === 'posted';

        DB::transaction(function () use ($validated, $stockAdjustmentHeader, $branchId, $willBePosted) {
            StateLock::assert($stockAdjustmentHeader, 'draft', 'This adjustment was modified by another request.');
            $oldPayload = $this->adjustmentAuditPayload($stockAdjustmentHeader);

            $totalItems = count($validated['items']);
            $netQuantity = collect($validated['items'])->sum(function ($item) {
                $delta = (float) $item['adjusted_quantity'];
                return $item['direction'] === 'SUBTRACT' ? -$delta : $delta;
            });

            $stockAdjustmentHeader->update([
                'adjustment_date' => $validated['adjustment_date'],
                'branch_id' => $branchId,
                'total_items' => $totalItems,
                'net_quantity' => $netQuantity,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
                'approved_by' => $willBePosted ? Auth::id() : null,
            ]);

            $stockAdjustmentHeader->items()->delete();

            foreach ($validated['items'] as $item) {
                $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
                $currentQty = (float) $masterStock->quantity;
                $adjQty = (float) $item['adjusted_quantity'];

                if ($item['direction'] === 'ADD') {
                    $newQty = $currentQty + $adjQty;
                } else {
                    $newQty = $currentQty - $adjQty;
                    if ($newQty < 0) {
                        throw new \Illuminate\Validation\ValidationException(
                            validator([], []),
                            response()->json([
                                'message' => __('Cannot subtract :p1 from product ID :p2: current stock is :p3', ['p1' => $adjQty, 'p2' => $item['product_id'], 'p3' => $currentQty]),
                            ], 422)
                        );
                    }
                }

                StockAdjustmentItem::create([
                    'stock_adjustment_header_id' => $stockAdjustmentHeader->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'direction' => $item['direction'],
                    'current_quantity' => $currentQty,
                    'adjusted_quantity' => $adjQty,
                    'new_quantity' => $newQty,
                    'reason' => $item['reason'],
                    'notes' => $item['notes'] ?? null,
                ]);

                if ($willBePosted) {
                    $this->applyAdjustmentItemStock($item, $branchId, $stockAdjustmentHeader->reference_no);
                }
            }

            if ($willBePosted) {
                app(AccountingPoster::class)->postStockAdjustment($stockAdjustmentHeader->fresh());
            }

            $this->logAudit($willBePosted ? 'posted' : 'updated', $stockAdjustmentHeader, $oldPayload);
        });

        return response()->json([
            'message' => $willBePosted
                ? 'Stock adjustment posted successfully'
                : 'Stock adjustment updated',
            'data' => $stockAdjustmentHeader->fresh()->load(['items.product']),
        ]);
    }

    public function destroy(StockAdjustmentHeader $stockAdjustmentHeader): JsonResponse
    {
        if ($stockAdjustmentHeader->status !== 'draft') {
            return response()->json([
                'message' => __('Only draft adjustments can be deleted — correct posted adjustments with a compensating adjustment.'),
            ], 422);
        }

        DB::transaction(function () use ($stockAdjustmentHeader) {
            $oldPayload = $this->adjustmentAuditPayload($stockAdjustmentHeader);

            // Soft-delete (preserve items for recycle bin restore)
            $stockAdjustmentHeader->delete();

            $this->logAudit('deleted', $stockAdjustmentHeader, $oldPayload);
        });

        return response()->json([
            'message' => __('Stock adjustment draft deleted successfully'),
        ]);
    }

    /**
     * Resolve an explicitly supplied batch and prove it belongs to the given
     * product at the given location — otherwise the adjustment would mutate a
     * foreign batch while master stock moves here.
     */
    private function resolveBoundBatch(int $batchId, int $productId, ?int $branchId): ProductBatch
    {
        $batch = ProductBatch::find($batchId);
        if (! $batch
            || (int) $batch->product_id !== $productId
            || (int) ($batch->branch_id ?? 0) !== (int) ($branchId ?? 0)) {
            throw new HttpResponseException(response()->json([
                'message' => __('The selected batch does not belong to this product at the selected location.'),
            ], 422));
        }

        return $batch;
    }

    /**
     * Apply the stock impact of a single adjustment item (ADD or SUBTRACT).
     * Updates master stock, batch quantities, and logs a stock movement.
     */
    private function applyAdjustmentItemStock(array $item, ?int $branchId, string $referenceNo): void
    {
        $masterStock = MasterProductStock::getOrCreateForProduct($item['product_id'], $branchId);
        $currentQty = (float) $masterStock->quantity;
        $adjQty = (float) $item['adjusted_quantity'];
        $batchId = $item['batch_id'] ?? null;

        if ($item['direction'] === 'ADD') {
            $masterStock->addQuantity($adjQty);

            if ($batchId) {
                $batch = $this->resolveBoundBatch($batchId, $item['product_id'], $branchId);
                $batch->increment('current_quantity', $adjQty);
            } else {
                // Expiry-tracked products can't auto-create an undated
                // ADJ batch — added stock must land on an existing dated
                // batch, or it bypasses every expiry alert/guard.
                $product = Product::find($item['product_id']);
                if ($product?->expiry_tracking) {
                    throw new HttpResponseException(response()->json([
                        'message' => __(':p1 is expiry-tracked — select the batch this stock belongs to instead of auto-creating an undated one.', ['p1' => $product->name]),
                        'expiry_required' => true,
                    ], 422));
                }
                $batch = ProductBatch::firstOrCreate(
                    [
                        'product_id' => $item['product_id'],
                        'batch_number' => 'ADJ-' . $referenceNo . '-' . $item['product_id'],
                        'branch_id' => $branchId,
                    ],
                    [
                        'mfg_date' => null,
                        'expiry_date' => null,
                        'initial_quantity' => 0,
                        'current_quantity' => 0,
                        'unit_cost' => (float) ($product?->cost_price ?? 0),
                    ]
                );
                $batch->increment('current_quantity', $adjQty);
                $batchId = $batch->id;
            }

            StockMovement::log([
                'product_id' => $item['product_id'],
                'batch_id' => $batchId,
                'branch_id' => $branchId,
                'movement_type' => 'ADJUSTMENT_ADD',
                'reference_no' => $referenceNo,
                'reference_type' => 'ADJUSTMENT',
                'original_qty' => $currentQty,
                'quantity_delta' => $adjQty,
                'new_qty' => $currentQty + $adjQty,
                'notes' => $item['notes'] ?? null,
            ]);
        } else {
            if (! $masterStock->subtractQuantityIfAvailable($adjQty)) {
                throw new HttpResponseException(response()->json([
                    'message' => __('Insufficient stock for this subtraction — current stock is :p1.', ['p1' => $currentQty]),
                ], 422));
            }

            $runningQty = $currentQty;
            $logSubtract = function (?int $movementBatchId, float $delta) use (&$runningQty, $item, $branchId, $referenceNo): void {
                StockMovement::log([
                    'product_id' => $item['product_id'],
                    'batch_id' => $movementBatchId,
                    'branch_id' => $branchId,
                    'movement_type' => 'ADJUSTMENT_SUBTRACT',
                    'reference_no' => $referenceNo,
                    'reference_type' => 'ADJUSTMENT',
                    'original_qty' => $runningQty,
                    'quantity_delta' => -$delta,
                    'new_qty' => $runningQty - $delta,
                    'notes' => $item['notes'] ?? null,
                ]);
                $runningQty -= $delta;
            };

            if ($batchId) {
                $batch = $this->resolveBoundBatch($batchId, $item['product_id'], $branchId);
                if (! $batch->subtractQuantityIfAvailable($adjQty)) {
                    throw new HttpResponseException(response()->json([
                        'message' => __('Batch :p1 holds :p2 — cannot write off :p3.', ['p1' => $batch->batch_number, 'p2' => $batch->current_quantity, 'p3' => $adjQty]),
                    ], 422));
                }
                $logSubtract($batchId, $adjQty);
                return;
            }

            // No batch specified — consume FIFO (earliest expiry first) across
            // batches; a batch is never decremented past its own balance.
            $remaining = $adjQty;
            foreach (ProductBatch::where('product_id', $item['product_id'])
                ->where('branch_id', $branchId)
                ->where('current_quantity', '>', 0)
                ->orderByRaw('expiry_date IS NULL')
                ->orderBy('expiry_date', 'asc')
                ->orderBy('id', 'asc')
                ->get() as $fifoBatch) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, (float) $fifoBatch->current_quantity);
                if (! $fifoBatch->subtractQuantityIfAvailable($take)) {
                    continue; // raced — try the next batch
                }
                $logSubtract($fifoBatch->id, $take);
                $remaining -= $take;
            }
            if ($remaining > 0) {
                // The batch ledger doesn't cover the master-level write-off —
                // record the balance as an unbatched movement.
                $logSubtract(null, $remaining);
            }
        }
    }

    public function post(StockAdjustmentHeader $stockAdjustmentHeader): JsonResponse
    {
        if ($stockAdjustmentHeader->status !== 'draft') {
            return response()->json(['message' => __('Only draft stock adjustments can be posted')], 422);
        }

        abort_if(
            (int) $stockAdjustmentHeader->created_by === Auth::id()
                && ! Auth::user()->hasPermission('stock_adjustment.manage'),
            422,
            'The creator of an adjustment cannot post it.'
        );

        if ($stockAdjustmentHeader->items()->count() === 0) {
            return response()->json(['message' => __('Cannot post an adjustment with no items')], 422);
        }

        $branchId = $stockAdjustmentHeader->branch_id;
        $referenceNo = $stockAdjustmentHeader->reference_no;

        DB::transaction(function () use ($stockAdjustmentHeader, $branchId, $referenceNo) {
            StateLock::assert($stockAdjustmentHeader, 'draft', 'Only draft stock adjustments can be posted');
            $oldPayload = $this->adjustmentAuditPayload($stockAdjustmentHeader);

            foreach ($stockAdjustmentHeader->items as $item) {
                $masterStock = MasterProductStock::getOrCreateForProduct($item->product_id, $branchId);
                $currentQty = (float) $masterStock->quantity;
                $adjQty = (float) $item->adjusted_quantity;

                if ($item->direction === 'ADD') {
                    $newQty = $currentQty + $adjQty;
                } else {
                    $newQty = $currentQty - $adjQty;
                    if ($newQty < 0) {
                        throw new \Illuminate\Validation\ValidationException(
                            validator([], []),
                            response()->json([
                                'message' => __('Cannot subtract :p1 from product ID :p2: current stock is :p3', ['p1' => $adjQty, 'p2' => $item->product_id, 'p3' => $currentQty]),
                            ], 422)
                        );
                    }
                }

                // Sync the item's current/new quantities to the live stock state.
                $item->update([
                    'current_quantity' => $currentQty,
                    'new_quantity' => $newQty,
                ]);

                $this->applyAdjustmentItemStock([
                    'product_id' => $item->product_id,
                    'batch_id' => $item->batch_id,
                    'direction' => $item->direction,
                    'adjusted_quantity' => $adjQty,
                    'notes' => $item->notes,
                ], $branchId, $referenceNo);
            }

            $stockAdjustmentHeader->update([
                'status' => 'posted',
                'approved_by' => Auth::id(),
            ]);

            app(AccountingPoster::class)->postStockAdjustment($stockAdjustmentHeader->fresh());

            $this->logAudit('posted', $stockAdjustmentHeader, $oldPayload);
        });

        return response()->json([
            'message' => __('Stock adjustment posted successfully'),
            'data' => $stockAdjustmentHeader->fresh()->load(['items.product', 'branch:id,name,code', 'creator:id,name']),
        ]);
    }

    public function cancel(StockAdjustmentHeader $stockAdjustmentHeader): JsonResponse
    {
        if (!in_array($stockAdjustmentHeader->status, ['draft'], true)) {
            return response()->json(['message' => __('Only draft stock adjustments can be cancelled')], 422);
        }

        $oldPayload = $this->adjustmentAuditPayload($stockAdjustmentHeader);

        // Compare-and-set: a concurrent post() that already applied the
        // stock changes must not be silently overwritten by 'cancelled'.
        $cancelled = DB::transaction(function () use ($stockAdjustmentHeader, $oldPayload) {
            $cancelled = StockAdjustmentHeader::whereKey($stockAdjustmentHeader->id)
                ->where('status', 'draft')
                ->update(['status' => 'cancelled']);

            if ($cancelled > 0) {
                $this->logAudit('cancelled', $stockAdjustmentHeader, $oldPayload);
            }

            return $cancelled;
        });

        if ($cancelled === 0) {
            return response()->json(['message' => __('Only draft stock adjustments can be cancelled')], 422);
        }

        return response()->json([
            'message' => __('Stock adjustment cancelled successfully'),
            'data' => $stockAdjustmentHeader->fresh()->load(['items.product', 'branch:id,name,code', 'creator:id,name']),
        ]);
    }

    public function pdf(StockAdjustmentHeader $stockAdjustmentHeader)
    {
        $stockAdjustmentHeader->load([
            'items.product:id,name,sku,barcode,cost_price',
            'items.batch:id,batch_number,mfg_date,expiry_date,unit_cost',
            'branch:id,name,code,phone,email,address,city,state',
            'creator:id,name',
        ]);

        $company = Company::find($stockAdjustmentHeader->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        $location = $stockAdjustmentHeader->branch ?? ($company ? [
            'name' => $company->name . ' (Head Office)',
            'code' => 'HO',
            'phone' => $company->phone,
            'email' => $company->email,
            'address' => $company->address,
            'city' => $company->city,
            'state' => $company->state,
        ] : null);

        $pdf = Pdf::loadView('stock-adjustments.pdf', [
            'adjustment' => $stockAdjustmentHeader,
            'company' => $company,
            'location' => $location,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("adjustment-{$stockAdjustmentHeader->reference_no}.pdf");
    }

    private function resolveCompanyBranding(?Company $company): array
    {
        $logoBase64 = null;
        $logoMime = 'image/png';

        if ($company) {
            [$logoBase64, $logoMime] = $this->loadBrandingAsset(
                $company->getAttributes()['logo_path'] ?? null,
                'logos',
                $logoMime,
            );
        }

        return [
            'logoBase64' => $logoBase64,
            'logoMime' => $logoMime,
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

    public function nextReference(): JsonResponse
    {
        return response()->json(['data' => ['reference_no' => $this->peekReferenceNo()]]);
    }

    public function productStock(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        // '0' resolves to company-level (Head Office) stock — writableBranchId
        // 403s restricted users on it; absent → null → same guard below.
        $branchId = BranchScope::writableBranchId($request);

        // Restricted users may only inspect stock at their own branches.
        if ($branchId === null) {
            abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
        }

        $masterStock = MasterProductStock::getOrCreateForProduct($request->product_id, $branchId);

        // Every batch holding stock is listed — including expired ones:
        // batch-targeted write-off is the remediation path for expiry.
        $batches = ProductBatch::where('product_id', $request->product_id)
            ->where('current_quantity', '>', 0)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'batch_number', 'expiry_date', 'current_quantity', 'unit_cost']);

        return response()->json([
            'data' => [
                'current_stock' => (float) $masterStock->quantity,
                'available_stock' => (float) $masterStock->available_quantity,
                'cost_price' => (float) (Product::find($request->product_id)?->cost_price ?? 0),
                'batches' => $batches,
            ],
        ]);
    }

    private function generateReferenceNo(): string
    {
        $date = now()->format('Ymd');
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "posbot.stock_adjustment:{$companyId}:{$date}",
            (new StockAdjustmentHeader)->getTable(),
            'reference_no',
            "ADJ-{$date}-",
            ['company_id' => $companyId]
        );

        return 'ADJ-' . $date . '-' . str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    private function peekReferenceNo(): string
    {
        $date = now()->format('Ymd');
        $companyId = session('current_company_id');
        $next = NumberSequence::peekForColumn(
            "posbot.stock_adjustment:{$companyId}:{$date}",
            (new StockAdjustmentHeader)->getTable(),
            'reference_no',
            "ADJ-{$date}-",
            ['company_id' => $companyId]
        );

        return 'ADJ-' . $date . '-' . str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    private function adjustmentAuditPayload(StockAdjustmentHeader $header): array
    {
        return $header->getAttributes() + [
            'items' => $header->items()->with('product:id,name')->get()->map(fn ($i) => [
                'product_id' => $i->product_id,
                'product' => $i->product?->name,
                'batch_id' => $i->batch_id,
                'direction' => $i->direction,
                'current_quantity' => (float) $i->current_quantity,
                'adjusted_quantity' => (float) $i->adjusted_quantity,
                'new_quantity' => (float) $i->new_quantity,
                'reason' => $i->reason,
            ])->all(),
        ];
    }

    private function logAudit(string $action, StockAdjustmentHeader $header, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $header->company_id ?? session('current_company_id'),
            'branch_id' => $header->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'stock_adjustment',
            'action' => $action,
            'subject_type' => 'StockAdjustmentHeader',
            'subject_id' => $header->id,
            'subject_name' => $header->reference_no,
            'description' => "Stock adjustment {$header->reference_no} {$action}",
            'old_values' => $oldValues,
            'new_values' => $this->adjustmentAuditPayload($header->fresh()),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
