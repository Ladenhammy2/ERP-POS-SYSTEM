<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BatchExpiryPolicy;
use App\Support\BranchScope;
use App\Support\Idempotent;
use App\Support\StateLock;
use App\Models\POSbot\StockTransfer;
use App\Models\POSbot\StockTransferItem;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Services\POSbot\WeightedAverageCostService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use App\Support\TableParams;

class StockTransferController extends Controller
{
    use ExportsTable, SortsTable;

    public function __construct(
        protected WeightedAverageCostService $wacService,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockTransfer::withoutGlobalScope('branch')
            ->select('stock_transfers.*')
            ->leftJoin('branches as source_branches', 'stock_transfers.source_branch_id', '=', 'source_branches.id')
            ->leftJoin('branches as destination_branches', 'stock_transfers.destination_branch_id', '=', 'destination_branches.id')
            ->leftJoin('users as transfer_creators', 'stock_transfers.created_by', '=', 'transfer_creators.id')
            ->with([
                'branch:id,name,code',
                'sourceBranch:id,name,code',
                'destinationBranch:id,name,code',
                'creator:id,name',
                'receiver:id,name',
                'items:id,stock_transfer_id,product_id,quantity_transferred,quantity_received',
                'items.product:id,name,sku',
            ]);

        // Restricted users see transfers touching any of their branches —
        // owning branch, source, or destination.
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null) {
            $query->where(function ($q) use ($accessible) {
                $q->whereIn('stock_transfers.branch_id', $accessible)
                    ->orWhereIn('stock_transfers.source_branch_id', $accessible)
                    ->orWhereIn('stock_transfers.destination_branch_id', $accessible);
            });
        }

        if ($request->filled('branch_id')) {
            $locationId = (int) $request->branch_id;
            if ($locationId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->where(function ($q) {
                    $q->whereNull('stock_transfers.branch_id')
                        ->orWhereNull('stock_transfers.source_branch_id')
                        ->orWhereNull('stock_transfers.destination_branch_id');
                });
            } else {
                BranchScope::assertCanAccess($locationId);
                $query->where(function ($q) use ($locationId) {
                    $q->where('stock_transfers.branch_id', $locationId)
                        ->orWhere('stock_transfers.source_branch_id', $locationId)
                        ->orWhere('stock_transfers.destination_branch_id', $locationId);
                });
            }
        }

        if ($request->filled('status')) {
            $query->where('stock_transfers.status', $request->status);
        }

        if ($request->filled('added_by')) {
            $query->where('stock_transfers.created_by', $request->added_by);
        }

        if ($request->filled('source_branch_id')) {
            BranchScope::assertCanAccess((int) $request->source_branch_id);
            $query->where('stock_transfers.source_branch_id', $request->source_branch_id);
        }

        if ($request->filled('destination_branch_id')) {
            BranchScope::assertCanAccess((int) $request->destination_branch_id);
            $query->where('stock_transfers.destination_branch_id', $request->destination_branch_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('stock_transfers.dispatch_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('stock_transfers.dispatch_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('stock_transfers.transfer_number', 'like', "%{$search}%")
                    ->orWhere('stock_transfers.reference_no', 'like', "%{$search}%")
                    ->orWhere('stock_transfers.carrier_name', 'like', "%{$search}%")
                    ->orWhere('source_branches.name', 'like', "%{$search}%")
                    ->orWhere('source_branches.code', 'like', "%{$search}%")
                    ->orWhere('destination_branches.name', 'like', "%{$search}%")
                    ->orWhere('destination_branches.code', 'like', "%{$search}%")
                    ->orWhere('transfer_creators.name', 'like', "%{$search}%")
                    ->orWhereHas('items.product', function ($iq) use ($search) {
                        $iq->where('products.name', 'like', "%{$search}%")
                            ->orWhere('products.sku', 'like', "%{$search}%");
                    });
            });
        }

        $this->applySort($query, $request, [
            'transfer_number' => 'stock_transfers.transfer_number',
            'source_branch' => 'source_branches.name',
            'destination_branch' => 'destination_branches.name',
            'dispatch_date' => 'stock_transfers.dispatch_date',
            'received_date' => 'stock_transfers.received_date',
            'total_quantity' => 'stock_transfers.total_quantity',
            'total_value' => 'stock_transfers.total_value',
            'status' => 'stock_transfers.status',
            'created_by' => 'transfer_creators.name',
            'created_at' => 'stock_transfers.created_at',
        ], 'stock_transfers.created_at');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'stock_transfers', 'Stock Transfers')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $transfers = $query->paginate($perPage);

        // Append company name for company-level (null branch) source/destination
        $companyCache = [];
        $transfers->getCollection()->each(function ($t) use (&$companyCache) {
            if ($t->source_branch_id === null || $t->destination_branch_id === null) {
                if (!isset($companyCache[$t->company_id])) {
                    $companyCache[$t->company_id] = Company::find($t->company_id, ['id', 'name']);
                }
                $company = $companyCache[$t->company_id];
                if ($t->source_branch_id === null) {
                    $t->setRelation('sourceBranch', $company ? ['name' => $company->name . ' (HO)', 'code' => 'HO'] : null);
                }
                if ($t->destination_branch_id === null) {
                    $t->setRelation('destinationBranch', $company ? ['name' => $company->name . ' (HO)', 'code' => 'HO'] : null);
                }
            }
        });

        return response()->json($transfers);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'transfer_number', 'label' => __('Transfer #'), 'accessor' => fn($row) => $row->transfer_number],
            ['name' => 'branch', 'label' => __('Branch'), 'accessor' => fn($row) => $row->branch->name ?? 'Company-level'],
            ['name' => 'source_branch', 'label' => __('From'), 'accessor' => fn($row) => $row->sourceBranch->name ?? 'Head Office'],
            ['name' => 'destination_branch', 'label' => 'To', 'accessor' => fn($row) => $row->destinationBranch->name ?? 'Head Office'],
            ['name' => 'dispatch_date', 'label' => __('Dispatch Date'), 'accessor' => fn($row) => $row->dispatch_date],
            ['name' => 'received_date', 'label' => __('Received Date'), 'accessor' => fn($row) => $row->received_date],
            ['name' => 'total_quantity', 'label' => __('Total Qty'), 'accessor' => fn($row) => $row->total_quantity],
            ['name' => 'total_value', 'label' => __('Total Value'), 'accessor' => fn($row) => $row->total_value],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'created_by', 'label' => __('Added By'), 'accessor' => fn($row) => $row->creator->name ?? ''],
            ['name' => 'created_at', 'label' => __('Added On'), 'accessor' => fn($row) => $row->created_at],
        ];
    }

    public function nextTransferNo(): JsonResponse
    {
        return response()->json([
            'data' => ['transfer_number' => StockTransfer::peekTransferNo()],
        ]);
    }

    public function getBranches(): JsonResponse
    {
        $companyId = session('current_company_id');

        $company = Company::find($companyId);

        $accessible = BranchScope::accessibleIds();

        $branches = Branch::where('company_id', $companyId)
            ->where('is_active', true)
            ->when($accessible !== null, fn ($q) => $q->whereIn('id', $accessible))
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(function ($b) {
                return [
                    'id' => $b->id,
                    'name' => $b->name,
                    'code' => $b->code,
                    'type' => 'branch',
                ];
            });

        // Prepend the company itself as a location option (id = 0 means
        // company-level) — unrestricted users only.
        if ($company && $accessible === null) {
            $branches->prepend([
                'id' => 0,
                'name' => $company->name . ' (Head Office)',
                'code' => 'HO',
                'type' => 'company',
            ]);
        }

        return response()->json(['data' => $branches]);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        $search = trim($request->get('search') ?? $request->get('q') ?? '');
        // Explicit id list = draft-edit rehydration (each item needs its
        // source batches + available qty without a text search).
        $productIds = array_values(array_filter(array_map('intval', (array) $request->input('product_ids', []))));
        if ($search === '' && empty($productIds)) {
            return response()->json(['data' => []]);
        }

        $sourceBranchIdRaw = $request->get('source_branch_id');
        if ($sourceBranchIdRaw === null || $sourceBranchIdRaw === '') {
            return response()->json(['data' => [], 'message' => __('Source location is required')], 422);
        }

        // 0 means company-level (branch_id = null)
        $sourceBranchId = (int) $sourceBranchIdRaw;
        $companyId = session('current_company_id');

        // Restricted users may only browse stock at their own branches —
        // company-level (0) or a foreign branch is rejected.
        if ($sourceBranchId === 0) {
            abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
        } else {
            BranchScope::assertCanAccess($sourceBranchId);
        }

        $products = Product::query()
            ->when($productIds, fn ($q) => $q->whereIn('id', $productIds))
            ->where(function ($q) use ($search, $productIds) {
                if (empty($productIds)) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('sku', 'like', "%{$search}%")
                      ->orWhere('barcode', 'like', "%{$search}%");
                }
            })
            ->limit(20)
            ->get(['id', 'name', 'sku', 'barcode', 'cost_price', 'track_stock', 'lot_batch_tracking', 'expiry_tracking']);

        $result = $products->map(function ($product) use ($sourceBranchId, $companyId) {
            // For company-level (branch_id = 0), query directly with null branch_id
            if ($sourceBranchId === 0) {
                $masterStock = MasterProductStock::withoutGlobalScope('branch')
                    ->where('company_id', $companyId)
                    ->where('product_id', $product->id)
                    ->whereNull('branch_id')
                    ->first();
                if (!$masterStock) {
                    $masterStock = new MasterProductStock([
                        'company_id' => $companyId,
                        'branch_id' => null,
                        'product_id' => $product->id,
                        'quantity' => 0,
                        'reserved_quantity' => 0,
                        'available_quantity' => 0,
                    ]);
                }
            } else {
                $masterStock = MasterProductStock::getOrCreateForProduct($product->id, $sourceBranchId);
            }
            $availableQty = (float) $masterStock->available_quantity;

            $batches = [];
            if ($product->lot_batch_tracking || $product->expiry_tracking) {
                // Only sellable lots are offered — an expired batch can't be
                // transferred anyway, so showing it just invites a 422.
                $batchQuery = ProductBatch::where('product_id', $product->id)
                    ->where('current_quantity', '>', 0)
                    ->orderByRaw('expiry_date IS NULL')
                    ->orderBy('expiry_date', 'asc');
                BatchExpiryPolicy::scopeSellable($batchQuery);

                if ($sourceBranchId === 0) {
                    $batchQuery->whereNull('branch_id');
                } else {
                    $batchQuery->where('branch_id', $sourceBranchId);
                }

                $batches = $batchQuery->get(['id', 'batch_number', 'mfg_date', 'expiry_date', 'current_quantity', 'unit_cost'])
                    ->map(function ($b) {
                        return [
                            'id' => $b->id,
                            'batch_number' => $b->batch_number,
                            'mfg_date' => $b->mfg_date?->format('Y-m-d'),
                            'expiry_date' => $b->expiry_date?->format('Y-m-d'),
                            'current_quantity' => (float) $b->current_quantity,
                            'unit_cost' => (float) $b->unit_cost,
                        ];
                    });
            }

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'cost_price' => (float) $product->cost_price,
                'track_stock' => (bool) $product->track_stock,
                'lot_batch_tracking' => (bool) $product->lot_batch_tracking,
                'expiry_tracking' => (bool) $product->expiry_tracking,
                'available_qty' => $availableQty,
                'batches' => $batches,
            ];
        });

        return response()->json(['data' => $result]);
    }

    /**
     * Any batch row holding stock for the product at the source location.
     * A batch-tracked product with lot rows must ship a named batch —
     * batchless would drain master while the lots keep phantom qty.
     * Batchless only stays legitimate for a genuinely unbatched remainder.
     */
    private function sourceHasBatchStock(int $productId, int $sourceLocationId): bool
    {
        $q = ProductBatch::where('product_id', $productId)
            ->where('current_quantity', '>', 0);
        $sourceLocationId === 0
            ? $q->whereNull('branch_id')
            : $q->where('branch_id', $sourceLocationId);

        return $q->exists();
    }

    private function batchRequiredError(Product $product): JsonResponse
    {
        return response()->json([
            'message' => __('Select a source batch for :p1 — batch-tracked stock must ship from a named lot.', ['p1' => $product->name]),
        ], 422);
    }

    /**
     * FEFO allocation plan over sellable source lots — same ordering the
     * sale paths use (dated first, earliest expiry, never-expiring last).
     * Returns pinned snapshots so the transfer record freezes provenance;
     * any uncovered remainder is left for the caller (unbatched stock).
     */
    private function fefoAllocate(int $productId, int $sourceLocationId, float $qty): array
    {
        $q = ProductBatch::where('product_id', $productId)
            ->where('current_quantity', '>', 0);
        $sourceLocationId === 0
            ? $q->whereNull('branch_id')
            : $q->where('branch_id', $sourceLocationId);
        BatchExpiryPolicy::scopeSellable($q);

        $batches = $q->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date', 'asc')
            ->orderBy('id')
            ->get();

        $splits = [];
        $remaining = $qty;
        foreach ($batches as $b) {
            if ($remaining <= 0.0001) {
                break;
            }
            $take = min((float) $b->current_quantity, $remaining);
            $splits[] = [
                'source_batch_id' => $b->id,
                'batch_number' => $b->batch_number,
                'mfg_date' => $b->mfg_date?->toDateString(),
                'expiry_date' => $b->expiry_date?->toDateString(),
                'unit_cost' => (float) $b->unit_cost,
                'quantity' => $take,
            ];
            $remaining -= $take;
        }

        return $splits;
    }

    /**
     * Resolve an item's stock plan — mutates $item in place:
     *  - explicit source_batch_id → batch validated (product, location,
     *    qty, expiry) and provenance pinned from the batch's own dates;
     *  - batchless on a tracked product WITH lot stock → Auto/FEFO split
     *    plan into $item['splits'] (full-demand expiry guard first — the
     *    same refusal sale paths make; an uncovered remainder travels
     *    unbatched off master stock);
     *  - batchless with no lot stock → master availability only.
     * Also normalizes unit_cost to the real basis (batch cost, or the
     * split-weighted blend) unless the actor holds stock_transfer.manage.
     * Returns a 422 JsonResponse on failure, null on success.
     */
    private function resolveItemStock(array &$item, Product $product, int $sourceLocationId, int $companyId): ?JsonResponse
    {
        $qty = (float) $item['quantity'];
        $batch = null;
        $item['splits'] = [];

        if ($product->track_stock) {
            if (!empty($item['source_batch_id'])) {
                $batchQuery = ProductBatch::where('id', $item['source_batch_id']);
                if ($sourceLocationId === 0) {
                    $batchQuery->whereNull('branch_id');
                } else {
                    $batchQuery->where('branch_id', $sourceLocationId);
                }
                $batch = $batchQuery->first();
                if (!$batch || (float) $batch->current_quantity < $qty) {
                    return response()->json([
                        'message' => __('Insufficient stock in batch for :p1. Available: ', ['p1' => $product->name]) . ($batch?->current_quantity ?? 0),
                    ], 422);
                }
                if ((int) $batch->product_id !== (int) $item['product_id']) {
                    return response()->json([
                        'message' => __('Batch :p1 does not belong to :p2.', ['p1' => $batch->batch_number, 'p2' => $product->name]),
                    ], 422);
                }
                if (BatchExpiryPolicy::isExpired($batch)) {
                    return response()->json([
                        'message' => __('Batch :p1 is expired and cannot be transferred.', ['p1' => $batch->batch_number]),
                    ], 422);
                }
                // Provenance comes from the source batch, never the request —
                // the batch's stored dates win; client values only fill gaps.
                $item['batch_number'] = $batch->batch_number;
                $item['mfg_date'] = $batch->mfg_date?->toDateString() ?? ($item['mfg_date'] ?? null);
                $item['expiry_date'] = $batch->expiry_date?->toDateString() ?? ($item['expiry_date'] ?? null);
            } else {
                if (($product->lot_batch_tracking || $product->expiry_tracking)
                    && $this->sourceHasBatchStock($item['product_id'], $sourceLocationId)) {
                    // Full demand must be coverable without expired lots
                    // before FEFO commits any portion (sale-path parity).
                    BatchExpiryPolicy::assertNotOnlyExpiredStock(
                        $product,
                        $sourceLocationId === 0 ? null : $sourceLocationId,
                        $qty
                    );
                    $item['splits'] = $this->fefoAllocate($item['product_id'], $sourceLocationId, $qty);
                    if ($item['splits']) {
                        // First portion's identity stays on the item for
                        // display/back-compat — splits are authoritative.
                        $first = $item['splits'][0];
                        $item['source_batch_id'] = $first['source_batch_id'];
                        $item['batch_number'] = $first['batch_number'];
                        $item['mfg_date'] = $first['mfg_date'];
                        $item['expiry_date'] = $first['expiry_date'];
                    }
                }
                $masterStock = MasterProductStock::getOrCreateForLocation($item['product_id'], $sourceLocationId, $companyId);
                if ((float) $masterStock->available_quantity < $qty) {
                    return response()->json([
                        'message' => __('Insufficient stock for :p1. Available: :p2', ['p1' => $product->name, 'p2' => $masterStock->available_quantity]),
                    ], 422);
                }
            }
        }

        // The cost carried into the destination's WAC is the batch's own
        // unit cost, the split-weighted blend (portion cost + product
        // basis for any unbatched remainder), or the product's WAC/cost
        // price. A deviating client cost is honored only with
        // stock_transfer.manage (a deliberate override); anyone else is
        // normalized to the real basis.
        if ($batch) {
            $costBasis = (float) $batch->unit_cost;
        } elseif ($item['splits']) {
            $assigned = 0.0;
            $weighted = 0.0;
            foreach ($item['splits'] as $sp) {
                $assigned += (float) $sp['quantity'];
                $weighted += (float) $sp['quantity'] * (float) $sp['unit_cost'];
            }
            $remainder = max(0.0, $qty - $assigned);
            $weighted += $remainder * $this->transferCostBasis($product);
            $costBasis = $qty > 0 ? $weighted / $qty : 0.0;
        } else {
            $costBasis = $this->transferCostBasis($product);
        }
        if (abs((float) $item['unit_cost'] - $costBasis) > 0.0001
            && ! Auth::user()->hasPermission('stock_transfer.manage')) {
            $item['unit_cost'] = $costBasis;
        }

        return null;
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(StockTransfer::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'source_branch_id' => ['required', 'integer', 'min:0'],
            'destination_branch_id' => ['required', 'integer', 'min:0'],
            'dispatch_date' => ['required', 'date'],
            'carrier_name' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'in:DRAFT,IN_TRANSIT'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.source_batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.batch_number' => ['nullable', 'string', 'max:255'],
            'items.*.mfg_date' => ['nullable', 'date'],
            'items.*.expiry_date' => ['nullable', 'date'],
        ]);

        if ((int) $validated['source_branch_id'] === (int) $validated['destination_branch_id']) {
            return response()->json([
                'message' => __('Source and destination locations cannot be the same.'),
            ], 422);
        }

        $companyId = session('current_company_id');
        $sourceLocationId = (int) $validated['source_branch_id'];
        $destLocationId = (int) $validated['destination_branch_id'];

        // 0 = company-level (null branch_id); >0 must belong to company.
        // Restricted users may only dispatch stock out of their own branches.
        if ($sourceLocationId === 0) {
            abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
        }
        if ($sourceLocationId > 0) {
            BranchScope::assertCanAccess($sourceLocationId);
            $sourceBranch = Branch::where('company_id', $companyId)->where('id', $sourceLocationId)->first();
            if (!$sourceBranch) {
                return response()->json(['message' => __('Invalid source branch for this company.')], 422);
            }
        }
        if ($destLocationId > 0) {
            $destBranch = Branch::where('company_id', $companyId)->where('id', $destLocationId)->first();
            if (!$destBranch) {
                return response()->json(['message' => __('Invalid destination branch for this company.')], 422);
            }
        }

        // Validate source stock availability, pin batch provenance (or
        // resolve a FEFO split plan for Auto lines), and fix the transfer
        // cost basis from source records — never the request.
        foreach ($validated['items'] as $idx => $item) {
            $product = Product::find($item['product_id']);
            if (!$product) {
                continue;
            }

            if ($err = $this->resolveItemStock($validated['items'][$idx], $product, $sourceLocationId, $companyId)) {
                return $err;
            }
        }

        $status = $validated['status'] ?? 'DRAFT';
        $transferNumber = StockTransfer::generateTransferNo();

        $transfer = Idempotent::run($request, StockTransfer::class, fn () => DB::transaction(function () use ($request, $validated, $status, $transferNumber, $sourceLocationId, $destLocationId, $companyId) {
            $totalItems = count($validated['items']);
            $totalQuantity = 0;
            $totalValue = 0;

            $transfer = StockTransfer::create([
                ...Idempotent::attribute($request),
                'transfer_number' => $transferNumber,
                'source_branch_id' => $sourceLocationId > 0 ? $sourceLocationId : null,
                'destination_branch_id' => $destLocationId > 0 ? $destLocationId : null,
                'dispatch_date' => $validated['dispatch_date'],
                'carrier_name' => $validated['carrier_name'] ?? null,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => $status,
                'created_by' => Auth::id(),
                'total_items' => $totalItems,
            ]);

            foreach ($validated['items'] as $item) {
                $qty = (float) $item['quantity'];
                $unitCost = (float) $item['unit_cost'];
                $lineValue = $qty * $unitCost;

                $transferItem = StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $item['product_id'],
                    'source_batch_id' => $item['source_batch_id'] ?? null,
                    'quantity_transferred' => $qty,
                    'unit_cost' => $unitCost,
                    'total_value' => $lineValue,
                    'batch_number' => $item['batch_number'] ?? null,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                ]);
                $this->persistSplits($transferItem, $item, $companyId);

                $totalQuantity += $qty;
                $totalValue += $lineValue;

                // Deduct source stock if dispatching
                if ($status === 'IN_TRANSIT') {
                    $this->deductSourceStock($transfer, $item, $sourceLocationId, $companyId);
                }
            }

            $transfer->update([
                'total_quantity' => $totalQuantity,
                'total_value' => $totalValue,
            ]);

            // Inside the transaction: no committed transfer without its
            // audit row, and replays skip the closure — no duplicate logs.
            $this->logAudit('created', $transfer, null, $this->transferAuditPayload($transfer));

            return $transfer;
        }));

        if (! $transfer->wasRecentlyCreated) {
            return $this->storeResponse($transfer, true);
        }

        return $this->storeResponse($transfer, false);
    }

    private function storeResponse(StockTransfer $transfer, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => $transfer->status === 'IN_TRANSIT'
                ? 'Stock transfer dispatched successfully. Stock moved to transit.'
                : 'Stock transfer saved as draft.',
            'replayed' => $replayed,
            'data' => $transfer->load(['items.product:id,name,sku', 'sourceBranch:id,name,code', 'destinationBranch:id,name,code']),
        ], 201);
    }

    /**
     * Persist an item's resolved FEFO portions. The parent row keeps the
     * first portion's batch fields for display/back-compat (same role
     * sale_items.batch_id plays); the split rows are authoritative.
     */
    private function persistSplits(StockTransferItem $item, array $itemData, int $companyId): void
    {
        foreach ($itemData['splits'] ?? [] as $sp) {
            \App\Models\POSbot\StockTransferItemBatch::create([
                'company_id' => $companyId,
                'stock_transfer_item_id' => $item->id,
                'source_batch_id' => $sp['source_batch_id'],
                'batch_number' => $sp['batch_number'],
                'mfg_date' => $sp['mfg_date'],
                'expiry_date' => $sp['expiry_date'],
                'quantity' => $sp['quantity'],
                'unit_cost' => $sp['unit_cost'],
            ]);
        }
    }

    /**
     * Land a received portion at its destination lot. Identity mirrors GRN
     * receipt — (product, batch_number, branch): matching number + matching
     * dates tops up (initial_quantity accumulates, unit_cost re-blends);
     * a number match with DIFFERENT dates is a different physical lot
     * reusing the number, so it lands on a derived "{number}-{transfer_no}"
     * identity and keeps its real provenance. A null batch_number is an
     * unbatched remainder — returns null (master stock only).
     */
    private function resolveDestinationBatch(
        int $productId,
        ?string $batchNumber,
        $mfgDate,
        $expiryDate,
        float $qty,
        float $unitCost,
        StockTransfer $stockTransfer,
        int $destinationLocationId,
        int $companyId
    ): ?ProductBatch {
        if (!$batchNumber) {
            return null;
        }

        $expStr = !empty($expiryDate) ? \Illuminate\Support\Carbon::parse($expiryDate)->toDateString() : null;
        $mfgStr = !empty($mfgDate) ? \Illuminate\Support\Carbon::parse($mfgDate)->toDateString() : null;

        $lookupDest = fn (string $no) => ProductBatch::where('product_id', $productId)
            ->where('batch_number', $no)
            ->when(
                $destinationLocationId === 0,
                fn ($q) => $q->whereNull('branch_id'),
                fn ($q) => $q->where('branch_id', $destinationLocationId)
            )
            ->first();
        $datesConflict = fn (ProductBatch $b) =>
            ($expStr !== null && $b->expiry_date && $expStr !== $b->expiry_date->toDateString())
            || ($mfgStr !== null && $b->mfg_date && $mfgStr !== $b->mfg_date->toDateString());

        $number = $batchNumber;
        $destBatch = $lookupDest($number);
        if ($destBatch && $datesConflict($destBatch)) {
            // Deterministic per transfer — repeat partial receipts of the
            // same portion land on the same derived row and top it up.
            $number = substr($batchNumber . '-' . $stockTransfer->transfer_number, 0, 255);
            $destBatch = $lookupDest($number);
            if ($destBatch && $datesConflict($destBatch)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Batch :p1 already exists at destination with different dates.', ['p1' => $number]),
                ], 422));
            }
        }

        if ($destBatch) {
            // Top-up — never re-dated; batch-level WAC blends and
            // initial_quantity accumulates lifetime received (GRN parity).
            $oldBatchQty = (float) $destBatch->current_quantity;
            if ($oldBatchQty + $qty > 0) {
                $destBatch->unit_cost = (($oldBatchQty * (float) $destBatch->unit_cost) + ($qty * $unitCost))
                    / ($oldBatchQty + $qty);
            }
            $destBatch->initial_quantity = (float) $destBatch->initial_quantity + $qty;
            $destBatch->current_quantity = $oldBatchQty + $qty;
            $destBatch->save();

            return $destBatch;
        }

        return ProductBatch::create([
            'product_id' => $productId,
            'batch_number' => $number,
            'branch_id' => $destinationLocationId > 0 ? $destinationLocationId : null,
            'company_id' => $companyId,
            'mfg_date' => $mfgStr,
            'expiry_date' => $expStr,
            'initial_quantity' => $qty,
            'current_quantity' => $qty,
            'unit_cost' => $unitCost,
        ]);
    }

    /**
     * Transfers touch two locations — route-model binding scopes on the owning
     * branch_id only, which would 404 the receiving side entirely. Resolve
     * without the branch scope and apply the same "touches an accessible
     * location" rule index() uses.
     */
    private function resolveTransferForActor($id): StockTransfer
    {
        $transfer = StockTransfer::withoutGlobalScope('branch')->findOrFail($id);

        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null) {
            $touches = in_array($transfer->branch_id, $accessible)
                || in_array($transfer->source_branch_id, $accessible)
                || in_array($transfer->destination_branch_id, $accessible);
            abort_if(!$touches, 403, __('You do not have access to this transfer.'));
        }

        return $transfer;
    }

    public function show($stockTransfer): JsonResponse
    {
        $stockTransfer = $this->resolveTransferForActor($stockTransfer);

        $stockTransfer->load([
            'items.product:id,name,sku,barcode,track_stock,lot_batch_tracking,expiry_tracking',
            'items.sourceBatch:id,batch_number,mfg_date,expiry_date,current_quantity,unit_cost',
            'items.batchSplits:id,stock_transfer_item_id,source_batch_id,batch_number,mfg_date,expiry_date,quantity,quantity_received,unit_cost',
            'sourceBranch:id,name,code',
            'destinationBranch:id,name,code',
            'creator:id,name',
            'receiver:id,name',
        ]);

        // Append company info for company-level (null branch) source/destination
        $company = Company::find($stockTransfer->company_id, ['id', 'name', 'phone', 'email', 'address', 'city', 'state']);
        $data = $stockTransfer->toArray();
        $data['source_company'] = $stockTransfer->source_branch_id === null ? $company : null;
        $data['destination_company'] = $stockTransfer->destination_branch_id === null ? $company : null;

        return response()->json(['data' => $data]);
    }

    public function update(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        if ($stockTransfer->status !== 'DRAFT') {
            return response()->json([
                'message' => __('Only draft transfers can be edited.'),
            ], 422);
        }

        $validated = $request->validate([
            'source_branch_id' => ['required', 'integer', 'min:0'],
            'destination_branch_id' => ['required', 'integer', 'min:0'],
            'dispatch_date' => ['required', 'date'],
            'carrier_name' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'in:DRAFT,IN_TRANSIT'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'items.*.source_batch_id' => ['nullable', \App\Support\TenantRule::exists('product_batches')],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.batch_number' => ['nullable', 'string', 'max:255'],
            'items.*.mfg_date' => ['nullable', 'date'],
            'items.*.expiry_date' => ['nullable', 'date'],
        ]);

        if ((int) $validated['source_branch_id'] === (int) $validated['destination_branch_id']) {
            return response()->json([
                'message' => __('Source and destination locations cannot be the same.'),
            ], 422);
        }

        $companyId = session('current_company_id');
        $sourceLocationId = (int) $validated['source_branch_id'];
        $destLocationId = (int) $validated['destination_branch_id'];
        $status = $validated['status'] ?? 'DRAFT';

        // Restricted users may only dispatch stock out of their own branches.
        if ($sourceLocationId === 0) {
            abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
        } else {
            BranchScope::assertCanAccess($sourceLocationId);
        }

        if ($destLocationId > 0
            && ! Branch::where('company_id', $companyId)->where('id', $destLocationId)->exists()) {
            return response()->json(['message' => __('Invalid destination branch for this company.')], 422);
        }

        // Validate source stock availability, pin batch provenance (or
        // resolve a FEFO split plan for Auto lines), and fix the transfer
        // cost basis from source records — never the request.
        foreach ($validated['items'] as $idx => $item) {
            $product = Product::find($item['product_id']);
            if (!$product) {
                continue;
            }

            if ($err = $this->resolveItemStock($validated['items'][$idx], $product, $sourceLocationId, $companyId)) {
                return $err;
            }
        }

        $oldValues = $stockTransfer->getAttributes();

        DB::transaction(function () use ($validated, $status, $sourceLocationId, $destLocationId, $companyId, $stockTransfer, $oldValues) {
            StateLock::assert($stockTransfer, 'DRAFT', 'Only draft transfers can be edited.');

            $stockTransfer->update([
                'source_branch_id' => $sourceLocationId > 0 ? $sourceLocationId : null,
                'destination_branch_id' => $destLocationId > 0 ? $destLocationId : null,
                'dispatch_date' => $validated['dispatch_date'],
                'carrier_name' => $validated['carrier_name'] ?? null,
                'reference_no' => $validated['reference_no'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => $status,
            ]);

            $stockTransfer->items()->delete();

            $totalQuantity = 0;
            $totalValue = 0;

            foreach ($validated['items'] as $item) {
                $qty = (float) $item['quantity'];
                $unitCost = (float) $item['unit_cost'];
                $lineValue = $qty * $unitCost;

                $transferItem = StockTransferItem::create([
                    'stock_transfer_id' => $stockTransfer->id,
                    'product_id' => $item['product_id'],
                    'source_batch_id' => $item['source_batch_id'] ?? null,
                    'quantity_transferred' => $qty,
                    'unit_cost' => $unitCost,
                    'total_value' => $lineValue,
                    'batch_number' => $item['batch_number'] ?? null,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                ]);
                $this->persistSplits($transferItem, $item, $companyId);

                $totalQuantity += $qty;
                $totalValue += $lineValue;

                if ($status === 'IN_TRANSIT') {
                    $this->deductSourceStock($stockTransfer, $item, $sourceLocationId, $companyId);
                }
            }

            $stockTransfer->update([
                'total_items' => count($validated['items']),
                'total_quantity' => $totalQuantity,
                'total_value' => $totalValue,
            ]);

            $this->logAudit('updated', $stockTransfer, $oldValues, $this->transferAuditPayload($stockTransfer));
        });

        return response()->json([
            'message' => $status === 'IN_TRANSIT'
                ? 'Stock transfer updated and dispatched. Stock moved to transit.'
                : 'Stock transfer updated successfully.',
            'data' => $stockTransfer->fresh()->load(['items.product:id,name,sku', 'sourceBranch:id,name,code', 'destinationBranch:id,name,code']),
        ]);
    }

    public function dispatch(StockTransfer $stockTransfer): JsonResponse
    {
        if ($stockTransfer->status !== 'DRAFT') {
            return response()->json([
                'message' => __('Only draft transfers can be dispatched.'),
            ], 422);
        }

        $sourceLocationId = $stockTransfer->source_branch_id ? (int) $stockTransfer->source_branch_id : 0;
        $companyId = $stockTransfer->company_id;
        $oldValues = $stockTransfer->getAttributes();

        DB::transaction(function () use ($stockTransfer, $sourceLocationId, $companyId, $oldValues) {
            StateLock::assert($stockTransfer, 'DRAFT', 'Only draft transfers can be dispatched.');
            $stockTransfer->load('items.batchSplits');

            foreach ($stockTransfer->items as $item) {
                $itemData = [
                    'product_id' => $item->product_id,
                    'source_batch_id' => $item->source_batch_id,
                    'quantity' => (float) $item->quantity_transferred,
                    'unit_cost' => (float) $item->unit_cost,
                    'batch_number' => $item->batch_number,
                    'mfg_date' => $item->mfg_date?->format('Y-m-d'),
                    'expiry_date' => $item->expiry_date?->format('Y-m-d'),
                    'splits' => $item->batchSplits->map(fn ($sp) => [
                        'source_batch_id' => $sp->source_batch_id,
                        'quantity' => (float) $sp->quantity,
                    ])->all(),
                ];
                $this->deductSourceStock($stockTransfer, $itemData, $sourceLocationId, $companyId);
            }

            $stockTransfer->update(['status' => 'IN_TRANSIT']);

            $this->logAudit('dispatched', $stockTransfer, $oldValues, $this->transferAuditPayload($stockTransfer));
        });

        return response()->json([
            'message' => __('Stock transfer dispatched. Stock moved to transit.'),
            'data' => $stockTransfer->fresh()->load(['items.product:id,name,sku']),
        ]);
    }

    public function receive(Request $request, $stockTransfer): JsonResponse
    {
        $stockTransfer = $this->resolveTransferForActor($stockTransfer);

        if (!in_array($stockTransfer->status, ['IN_TRANSIT', 'PARTIALLY_RECEIVED'], true)) {
            return response()->json([
                'message' => __('Only in-transit or partially received transfers can be received.'),
            ], 422);
        }

        // Receiving lands stock at the destination — the actor must be
        // authorized AT the destination, not merely able to see the transfer.
        $destinationLocationId = $stockTransfer->destination_branch_id ? (int) $stockTransfer->destination_branch_id : 0;
        if ($destinationLocationId === 0) {
            abort_if(BranchScope::accessibleIds() !== null, 403, 'Company-level receipt requires unrestricted access.');
        } else {
            BranchScope::assertCanAccess($destinationLocationId);
        }

        // Separation of duties: whoever sent the goods cannot confirm they
        // arrived — that pairing is the classic phantom-shipment pattern.
        if ((int) $stockTransfer->created_by === (int) Auth::id()
            && ! Auth::user()->hasPermission('stock_transfer.manage')) {
            return response()->json([
                'message' => __('The creator of a transfer cannot confirm its receipt.'),
            ], 422);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.quantity_received' => ['required', 'numeric', 'min:0'],
        ]);

        $companyId = $stockTransfer->company_id;
        $oldValues = $stockTransfer->getAttributes();

        DB::transaction(function () use ($validated, $stockTransfer, $destinationLocationId, $companyId, $oldValues) {
            StateLock::assert($stockTransfer, ['IN_TRANSIT', 'PARTIALLY_RECEIVED'], 'Only in-transit or partially received transfers can be received.');
            $stockTransfer->load(['items.product', 'items.batchSplits']);
            $itemsById = $stockTransfer->items->keyBy('id');
            $receivedNow = [];

            foreach ($validated['items'] as $receivedItem) {
                $item = $itemsById->get((int) $receivedItem['id']);
                if (!$item) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('Each received line must belong to this transfer.'),
                    ], 422));
                }

                $qtyReceived = (float) $receivedItem['quantity_received'];
                $alreadyReceived = (float) ($item->quantity_received ?? 0);
                $qtyTransferred = (float) $item->quantity_transferred;
                $qtyRemaining = $qtyTransferred - $alreadyReceived;

                if ($qtyReceived > $qtyRemaining + 0.0001) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('Received quantity cannot exceed remaining :p1 for :p2', ['p1' => $qtyRemaining, 'p2' => $item->product?->name]),
                    ], 422));
                }

                $item->update(['quantity_received' => $alreadyReceived + $qtyReceived]);
                $receivedNow[$item->id] = $qtyReceived;

                if ($qtyReceived > 0) {
                    // Distribute the receipt across the item's portions in
                    // FEFO order — each split lands under its own batch
                    // identity at the destination. A tail beyond the
                    // portions is the unbatched remainder (or a legacy
                    // single-batch line falling back to its item fields).
                    $toAllocate = $qtyReceived;
                    $portions = [];
                    foreach ($item->batchSplits->sortBy('id') as $sp) {
                        $spRemaining = (float) $sp->quantity - (float) $sp->quantity_received;
                        if ($toAllocate <= 0.0001 || $spRemaining <= 0.0001) {
                            continue;
                        }
                        $take = min($spRemaining, $toAllocate);
                        $portions[] = ['split' => $sp, 'qty' => $take];
                        $toAllocate -= $take;
                    }
                    if ($toAllocate > 0.0001) {
                        $portions[] = ['split' => null, 'qty' => $toAllocate];
                    }

                    // Log inward stock movement
                    $sourceName = $stockTransfer->source_branch_id
                        ? ($stockTransfer->sourceBranch?->name ?? 'Branch')
                        : ($stockTransfer->company?->name ?? 'Company') . ' (Head Office)';

                    foreach ($portions as $portion) {
                        $sp = $portion['split'];
                        $portionQty = $portion['qty'];
                        $portionCost = (float) ($sp?->unit_cost ?? $item->unit_cost);

                        $destBatch = $this->resolveDestinationBatch(
                            (int) $item->product_id,
                            $sp?->batch_number ?? $item->batch_number,
                            $sp?->mfg_date ?? $item->mfg_date,
                            $sp?->expiry_date ?? $item->expiry_date,
                            $portionQty,
                            $portionCost,
                            $stockTransfer,
                            $destinationLocationId,
                            $companyId
                        );

                        // Add to destination master stock
                        $masterStock = MasterProductStock::getOrCreateForLocation($item->product_id, $destinationLocationId, $companyId);
                        $originalQty = (float) $masterStock->quantity;

                        // Recalculate weighted average cost at destination.
                        // Must be called BEFORE addQuantity() so it reads the pre-receipt stock.
                        // WAC is company-level — the service weighs total company stock.
                        $newWac = $this->wacService->applyReceipt(
                            $item->product_id,
                            $portionQty,
                            $portionCost
                        );

                        $masterStock->addQuantity($portionQty);
                        $sp?->increment('quantity_received', $portionQty);

                        StockMovement::log([
                            'company_id' => $companyId,
                            'branch_id' => $destinationLocationId > 0 ? $destinationLocationId : null,
                            'product_id' => $item->product_id,
                            'batch_id' => $destBatch?->id,
                            'movement_type' => 'TRANSFER_IN',
                            'reference_no' => $stockTransfer->transfer_number,
                            'reference_type' => 'STOCK_TRANSFER',
                            'party_name' => $sourceName,
                            'original_qty' => $originalQty,
                            'quantity_delta' => $portionQty,
                            'new_qty' => (float) $masterStock->quantity,
                            'unit_cost' => $newWac,
                            'notes' => "Stock transfer received from {$sourceName}: {$stockTransfer->transfer_number}",
                        ]);
                    }
                }

            }

            // Completion is computed from the cumulative per-line state so a
            // PARTIALLY_RECEIVED transfer can be received in follow-up calls.
            $allFullyReceived = $stockTransfer->items()->get()->every(
                fn ($i) => (float) $i->quantity_received >= (float) $i->quantity_transferred - 0.0001
            );

            $stockTransfer->update([
                'status' => $allFullyReceived ? 'COMPLETED' : 'PARTIALLY_RECEIVED',
                'received_date' => now()->toDateString(),
                'received_by' => Auth::id(),
            ]);

            $this->logAudit('received', $stockTransfer, $oldValues, $this->transferAuditPayload($stockTransfer, $receivedNow));
        });

        return response()->json([
            'message' => $stockTransfer->fresh()->status === 'COMPLETED'
                ? 'Stock transfer fully received and completed.'
                : 'Stock transfer partially received.',
            'data' => $stockTransfer->fresh()->load(['items.product:id,name,sku', 'receiver:id,name']),
        ]);
    }

    public function cancel(StockTransfer $stockTransfer): JsonResponse
    {
        if (!in_array($stockTransfer->status, ['DRAFT', 'IN_TRANSIT', 'PARTIALLY_RECEIVED'], true)) {
            return response()->json([
                'message' => __('Only draft, in-transit, or partially received transfers can be cancelled.'),
            ], 422);
        }

        $oldValues = $stockTransfer->getAttributes();
        $sourceLocationId = $stockTransfer->source_branch_id ? (int) $stockTransfer->source_branch_id : 0;
        $companyId = $stockTransfer->company_id;

        DB::transaction(function () use ($stockTransfer, $sourceLocationId, $companyId, $oldValues) {
            StateLock::assert($stockTransfer, ['DRAFT', 'IN_TRANSIT', 'PARTIALLY_RECEIVED'], 'Only draft, in-transit, or partially received transfers can be cancelled.');
            $returnedNow = [];

            // If stock was dispatched, return the UNRECEIVED remainder to the
            // source — the already-received portion stays at the destination.
            if (in_array($stockTransfer->status, ['IN_TRANSIT', 'PARTIALLY_RECEIVED'], true)) {
                $stockTransfer->load('items');

                $stockTransfer->load('items.batchSplits');
                foreach ($stockTransfer->items as $item) {
                    $product = $item->product;
                    if (!$product || !$product->track_stock) {
                        continue;
                    }

                    $qty = (float) $item->quantity_transferred - (float) ($item->quantity_received ?? 0);
                    if ($qty <= 0) {
                        continue;
                    }
                    $returnedNow[$item->id] = $qty;

                    $destName = $stockTransfer->destination_branch_id
                        ? ($stockTransfer->destinationBranch?->name ?? 'Branch')
                        : ($stockTransfer->company?->name ?? 'Company') . ' (Head Office)';

                    // Return each portion's unreceived qty to the lot it
                    // shipped from; an unbatched remainder restores master
                    // only. Legacy single-batch lines use their item fields.
                    $returns = [];
                    if ($item->batchSplits->isNotEmpty()) {
                        $assigned = 0.0;
                        foreach ($item->batchSplits->sortBy('id') as $sp) {
                            $spReturn = (float) $sp->quantity - (float) $sp->quantity_received;
                            if ($spReturn > 0.0001) {
                                $assigned += $spReturn;
                                $returns[] = ['batch_id' => $sp->source_batch_id, 'qty' => $spReturn];
                            }
                        }
                        $remainder = $qty - $assigned;
                        if ($remainder > 0.0001) {
                            $returns[] = ['batch_id' => null, 'qty' => $remainder];
                        }
                    } else {
                        $returns[] = ['batch_id' => $item->source_batch_id, 'qty' => $qty];
                    }

                    foreach ($returns as $return) {
                        // Restore source batch — atomic increment, no
                        // read-modify-write lost-update window.
                        if ($return['batch_id']) {
                            $batch = ProductBatch::find($return['batch_id']);
                            if ($batch) {
                                $batch->addQuantity($return['qty']);
                            }
                        }

                        // Restore source master stock
                        $masterStock = MasterProductStock::getOrCreateForLocation($item->product_id, $sourceLocationId, $companyId);
                        $originalQty = (float) $masterStock->quantity;
                        $masterStock->addQuantity($return['qty']);

                        StockMovement::log([
                            'company_id' => $companyId,
                            'branch_id' => $sourceLocationId > 0 ? $sourceLocationId : null,
                            'product_id' => $item->product_id,
                            'batch_id' => $return['batch_id'],
                            'movement_type' => 'TRANSFER_OUT',
                            'reference_no' => $stockTransfer->transfer_number,
                            'reference_type' => 'STOCK_TRANSFER_CANCEL',
                            'party_name' => $destName,
                            'original_qty' => $originalQty,
                            'quantity_delta' => $return['qty'],
                            'new_qty' => (float) $masterStock->quantity,
                            'unit_cost' => (float) $item->unit_cost,
                            'notes' => "Stock transfer cancelled: {$stockTransfer->transfer_number}",
                        ]);
                    }
                }
            }

            $stockTransfer->update(['status' => 'CANCELLED']);

            $this->logAudit('cancelled', $stockTransfer, $oldValues, $this->transferAuditPayload($stockTransfer, $returnedNow, 'returned_to_source'));
        });

        return response()->json([
            'message' => __('Stock transfer cancelled.'),
            'data' => $stockTransfer->fresh(),
        ]);
    }

    public function destroy(StockTransfer $stockTransfer): JsonResponse
    {
        if ($stockTransfer->status !== 'DRAFT') {
            return response()->json([
                'message' => __('Only draft transfers can be deleted.'),
            ], 422);
        }

        $oldValues = $this->transferAuditPayload($stockTransfer);
        $transferNumber = $stockTransfer->transfer_number;

        DB::transaction(function () use ($stockTransfer, $oldValues, $transferNumber) {
            $stockTransfer->delete();
            $this->logAudit('deleted', null, $oldValues, null, $transferNumber);
        });

        return response()->json(['message' => __('Stock transfer deleted successfully.')]);
    }

    public function pdf($stockTransfer)
    {
        $stockTransfer = $this->resolveTransferForActor($stockTransfer);

        $stockTransfer->load([
            'items.product:id,name,sku,barcode',
            'items.sourceBatch:id,batch_number,mfg_date,expiry_date',
            'sourceBranch:id,name,code,phone,email,address,city,state',
            'destinationBranch:id,name,code,phone,email,address,city,state',
            'creator:id,name',
            'receiver:id,name',
        ]);

        $company = Company::find($stockTransfer->company_id);
        $branding = $this->resolveCompanyBranding($company);
        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);

        // For company-level (null branch) source/destination, use company info
        $sourceLocation = $stockTransfer->sourceBranch ?? ($company ? [
            'name' => $company->name . ' (Head Office)',
            'code' => 'HO',
            'phone' => $company->phone,
            'email' => $company->email,
            'address' => $company->address,
            'city' => $company->city,
            'state' => $company->state,
        ] : null);

        $destinationLocation = $stockTransfer->destinationBranch ?? ($company ? [
            'name' => $company->name . ' (Head Office)',
            'code' => 'HO',
            'phone' => $company->phone,
            'email' => $company->email,
            'address' => $company->address,
            'city' => $company->city,
            'state' => $company->state,
        ] : null);

        $pdf = Pdf::loadView('stock-transfers.pdf', [
            'transfer' => $stockTransfer,
            'company' => $company,
            'sourceLocation' => $sourceLocation,
            'destinationLocation' => $destinationLocation,
            'logoBase64' => $branding['logoBase64'],
            'logoMime' => $branding['logoMime'],
            'currencyCode' => $currencyCode,
            'precision' => $precision,
        ]);

        return $pdf->stream("transfer-{$stockTransfer->transfer_number}.pdf");
    }

    /**
     * Authoritative cost basis for a transferred unit: product WAC, falling
     * back to cost price when no receipt history exists.
     */
    private function transferCostBasis(Product $product): float
    {
        $wac = $this->wacService->getCurrentWac($product->id);
        return $wac > 0 ? $wac : (float) $product->cost_price;
    }

    private function deductSourceStock(StockTransfer $transfer, array $item, int $sourceLocationId, int $companyId): void
    {
        $product = Product::find($item['product_id']);
        if (!$product || !$product->track_stock) {
            return;
        }

        $qty = (float) $item['quantity'];

        // Portions: resolved FEFO splits carry their own lots; a legacy
        // explicit line is one portion; a batchless line with no split plan
        // on a product that DOES hold lot stock is a pre-split draft —
        // edit it to resolve a named-lot plan before it can ship.
        $portions = [];
        if (!empty($item['splits'])) {
            foreach ($item['splits'] as $sp) {
                $portions[] = ['batch_id' => $sp['source_batch_id'], 'qty' => (float) $sp['quantity']];
            }
        } elseif (!empty($item['source_batch_id'])) {
            $portions[] = ['batch_id' => $item['source_batch_id'], 'qty' => $qty];
        } elseif (($product->lot_batch_tracking || $product->expiry_tracking)
            && $this->sourceHasBatchStock($item['product_id'], $sourceLocationId)) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                $this->batchRequiredError($product)
            );
        }

        $assigned = array_sum(array_column($portions, 'qty'));
        if ($qty - $assigned > 0.0001) {
            // Uncovered remainder — genuinely unbatched units travel
            // batchless off master stock (no lot row to drain).
            $portions[] = ['batch_id' => null, 'qty' => $qty - $assigned];
        }

        $destName = $transfer->destination_branch_id
            ? ($transfer->destinationBranch?->name ?? 'Branch')
            : ($transfer->company?->name ?? 'Company') . ' (Head Office)';

        foreach ($portions as $portion) {
            $batch = null;
            if ($portion['batch_id']) {
                $batch = ProductBatch::find($portion['batch_id']);
                // It must belong to this product and live at the source
                // location, or the transfer drains a foreign batch while
                // the source's master stock still drops.
                if ($batch && ((int) $batch->product_id !== (int) $item['product_id']
                    || (int) ($batch->branch_id ?? 0) !== $sourceLocationId)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('Batch :p1 does not belong to this product at the source location.', ['p1' => $batch->batch_number]),
                    ], 422));
                }
                if ($batch && BatchExpiryPolicy::isExpired($batch)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('Batch :p1 is expired and cannot be transferred.', ['p1' => $batch->batch_number]),
                    ], 422));
                }
                if ($batch && ! $batch->subtractQuantityIfAvailable($portion['qty'])) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('Insufficient stock in batch :p1. Available: :p2', ['p1' => $batch->batch_number, 'p2' => $batch->current_quantity]),
                    ], 422));
                }
            }

            // Deduct from source master stock — guarded so a concurrent
            // sale or dispatch can't push the shelf negative or clamp.
            $masterStock = MasterProductStock::getOrCreateForLocation($item['product_id'], $sourceLocationId, $companyId);
            $originalQty = (float) $masterStock->quantity;
            if (! $masterStock->subtractQuantityIfAvailable($portion['qty'])) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Insufficient stock for :p1 at source. Available: :p2', ['p1' => $product->name, 'p2' => $masterStock->available_quantity]),
                ], 422));
            }

            StockMovement::log([
                'company_id' => $transfer->company_id,
                'branch_id' => $sourceLocationId > 0 ? $sourceLocationId : null,
                'product_id' => $item['product_id'],
                'batch_id' => $portion['batch_id'],
                'movement_type' => 'TRANSFER_OUT',
                'reference_no' => $transfer->transfer_number,
                'reference_type' => 'STOCK_TRANSFER',
                'party_name' => $destName,
                'original_qty' => $originalQty,
                'quantity_delta' => -$portion['qty'],
                'new_qty' => (float) $masterStock->quantity,
                'unit_cost' => (float) ($portion['batch_id'] ? ($batch?->unit_cost ?? $item['unit_cost']) : $item['unit_cost']),
                'notes' => "Stock transfer dispatched to {$destName}: {$transfer->transfer_number}",
            ]);
        }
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

    /**
     * Audit payload = header attributes + per-line detail, so a received or
     * cancelled event records WHAT moved (quantities, batches, costs), not
     * just the status flip. $receivedNow = [item_id => qty] for the lines
     * touched by this particular call.
     */
    private function transferAuditPayload(StockTransfer $transfer, array $lineDeltas = [], string $deltaKey = 'received_now'): array
    {
        $payload = $transfer->getAttributes();
        $payload['items'] = $transfer->items()->with('product:id,name')->get()
            ->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product' => $i->product?->name,
                'batch_number' => $i->batch_number,
                'quantity_transferred' => (float) $i->quantity_transferred,
                'quantity_received' => $i->quantity_received !== null ? (float) $i->quantity_received : null,
                $deltaKey => $lineDeltas[$i->id] ?? null,
                'unit_cost' => (float) $i->unit_cost,
            ])->all();

        return $payload;
    }

    private function logAudit(string $action, ?StockTransfer $transfer, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $transfer?->company_id ?? session('current_company_id'),
            'branch_id' => $transfer?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'stock_transfer',
            'action' => $action,
            'subject_type' => 'StockTransfer',
            'subject_id' => $transfer?->id,
            'subject_name' => $subjectName ?? ($transfer?->transfer_number ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $transfer?->transfer_number),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown transfer';

        return match ($action) {
            'created' => "Created stock transfer \"{$name}\"",
            'updated' => "Updated stock transfer \"{$name}\"",
            'dispatched' => "Dispatched stock transfer \"{$name}\"",
            'received' => "Received stock transfer \"{$name}\"",
            'cancelled' => "Cancelled stock transfer \"{$name}\"",
            'deleted' => "Deleted stock transfer \"{$name}\"",
            default => "{$action} stock transfer \"{$name}\"",
        };
    }
}
