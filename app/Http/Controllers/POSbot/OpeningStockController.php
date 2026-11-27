<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\OpeningStockHeader;
use App\Models\POSbot\OpeningStockItem;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Product;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\HRMbot\AuditLog;
use App\Support\BatchExpiryPolicy;
use App\Support\Idempotent;
use App\Support\NumberSequence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OpeningStockController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = OpeningStockHeader::query()
            ->with(['product:id,name,sku', 'items', 'creator:id,name']);

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $headers = $query->orderBy('created_at', 'desc')->get();

        return response()->json(['data' => $headers]);
    }

    public function show(OpeningStockHeader $openingStockHeader): JsonResponse
    {
        return response()->json([
            'data' => $openingStockHeader->load(['product', 'items', 'creator:id,name']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(OpeningStockHeader::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        \App\Support\BranchScope::normalizeBranchField($request);

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'branch_id' => ['nullable', \App\Support\TenantRule::exists('branches')],
            'product_id' => ['required', \App\Support\TenantRule::exists('products')],
            'entry_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,posted'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.batch_number' => ['nullable', 'string', 'max:255'],
            'items.*.mfg_date' => ['nullable', 'date'],
            'items.*.expiry_date' => ['nullable', 'date', 'after_or_equal:items.*.mfg_date'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.receive_expired' => ['nullable', 'boolean'],
        ]);

        $referenceNo = $this->generateReferenceNo();
        $branchId = $validated['branch_id'] ?? null;

        // Expiry-tracked products can't post undated batches — a NULL
        // expiry never alerts and never blocks on the sale paths.
        if ($validated['status'] === 'posted') {
            $product = Product::find($validated['product_id']);
            if ($product) {
                foreach ($validated['items'] as $item) {
                    BatchExpiryPolicy::assertExpiryRequired($product, $item['expiry_date'] ?? null);
                    $this->assertNotExpiredOnReceipt($product, $item);
                }
            }
        }

        // Stock lands at this location — restricted users must write to an
        // accessible branch; company-level posting is company users only.
        if ($branchId) {
            \App\Support\BranchScope::assertCanAccess($branchId);
        } elseif (\App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before posting opening stock.'),
                'branch_required' => true,
            ], 422);
        }

        $header = Idempotent::run($request, OpeningStockHeader::class, fn () => DB::transaction(function () use ($request, $validated, $referenceNo, $branchId) {
            $totalAmount = collect($validated['items'])->sum(function ($item) {
                return (float) $item['quantity'] * (float) $item['unit_cost'];
            });

            $header = OpeningStockHeader::create([
                ...Idempotent::attribute($request),
                'product_id' => $validated['product_id'],
                'reference_no' => $referenceNo,
                'entry_date' => $validated['entry_date'],
                'branch_id' => $branchId,
                'total_amount' => $totalAmount,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $item) {
                $subtotal = (float) $item['quantity'] * (float) $item['unit_cost'];

                OpeningStockItem::create([
                    'opening_stock_header_id' => $header->id,
                    'product_id' => $validated['product_id'],
                    'batch_number' => $item['batch_number'] ?? null,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'subtotal' => $subtotal,
                    'notes' => $item['notes'] ?? null,
                ]);

                if ($validated['status'] === 'posted') {
                    $batchNumber = $item['batch_number'] ?? $this->generateBatchNumber($referenceNo);

                    ProductBatch::create([
                        'product_id' => $validated['product_id'],
                        'batch_number' => $batchNumber,
                        'branch_id' => $branchId,
                        'mfg_date' => $item['mfg_date'] ?? null,
                        'expiry_date' => $item['expiry_date'] ?? null,
                        'initial_quantity' => $item['quantity'],
                        'current_quantity' => $item['quantity'],
                        'unit_cost' => $item['unit_cost'],
                    ]);

                    $product = Product::find($validated['product_id']);
                    $product->increment('opening_quantity', $item['quantity']);

                    $masterStock = MasterProductStock::getOrCreateForProduct($validated['product_id'], $branchId);
                    $masterStock->addQuantity((float) $item['quantity']);

                    StockMovement::log([
                        'product_id' => $validated['product_id'],
                        'branch_id' => $branchId,
                        'movement_type' => 'OPENING_STOCK',
                        'reference_no' => $referenceNo,
                        'reference_type' => 'OPENING_STOCK',
                        'original_qty' => (float) $masterStock->quantity - (float) $item['quantity'],
                        'quantity_delta' => (float) $item['quantity'],
                        'new_qty' => (float) $masterStock->quantity,
                        'unit_cost' => (float) $item['unit_cost'],
                        'notes' => $item['notes'] ?? null,
                    ]);
                }
            }

            $this->logAudit($validated['status'] === 'posted' ? 'posted' : 'created', $header);

            return $header;
        }));

        return $this->storeResponse($header, ! $header->wasRecentlyCreated);
    }

    private function storeResponse(OpeningStockHeader $header, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => $header->status === 'posted'
                ? 'Opening stock posted successfully'
                : 'Opening stock saved as draft',
            'replayed' => $replayed,
            'data' => $header->load(['product', 'items']),
        ], 201);
    }

    public function update(Request $request, OpeningStockHeader $openingStockHeader): JsonResponse
    {
        if ($openingStockHeader->status === 'posted') {
            return response()->json(['message' => __('Posted opening stock cannot be edited')], 422);
        }

        \App\Support\BranchScope::normalizeBranchField($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', \App\Support\TenantRule::exists('branches')],
            'entry_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:draft,posted'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.batch_number' => ['nullable', 'string', 'max:255'],
            'items.*.mfg_date' => ['nullable', 'date'],
            'items.*.expiry_date' => ['nullable', 'date', 'after_or_equal:items.*.mfg_date'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.receive_expired' => ['nullable', 'boolean'],
        ]);

        $branchId = $validated['branch_id'] ?? null;

        // Expiry-tracked products can't post undated batches — a NULL
        // expiry never alerts and never blocks on the sale paths.
        if ($validated['status'] === 'posted') {
            $product = Product::find($openingStockHeader->product_id);
            if ($product) {
                foreach ($validated['items'] as $item) {
                    BatchExpiryPolicy::assertExpiryRequired($product, $item['expiry_date'] ?? null);
                    $this->assertNotExpiredOnReceipt($product, $item);
                }
            }
        }

        // Stock lands at this location — restricted users must write to an
        // accessible branch; company-level posting is company users only.
        if ($branchId) {
            \App\Support\BranchScope::assertCanAccess($branchId);
        } elseif (\App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before posting opening stock.'),
                'branch_required' => true,
            ], 422);
        }

        DB::transaction(function () use ($validated, $openingStockHeader, $branchId) {
            // Re-check under FOR UPDATE — the pre-check above runs before
            // the lock, so two concurrent draft→posted updates would both
            // pass it and both mint batches + stock movements. The loser
            // now blocks, then sees 'posted' and is rejected.
            \App\Support\StateLock::assert(
                $openingStockHeader, 'draft', 'Posted opening stock cannot be edited'
            );

            $totalAmount = collect($validated['items'])->sum(function ($item) {
                return (float) $item['quantity'] * (float) $item['unit_cost'];
            });

            $openingStockHeader->update([
                'entry_date' => $validated['entry_date'],
                'branch_id' => $branchId,
                'total_amount' => $totalAmount,
                'notes' => $validated['notes'] ?? null,
                'status' => $validated['status'],
            ]);

            $openingStockHeader->items()->delete();

            foreach ($validated['items'] as $item) {
                $subtotal = (float) $item['quantity'] * (float) $item['unit_cost'];

                OpeningStockItem::create([
                    'opening_stock_header_id' => $openingStockHeader->id,
                    'product_id' => $openingStockHeader->product_id,
                    'batch_number' => $item['batch_number'] ?? null,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'subtotal' => $subtotal,
                    'notes' => $item['notes'] ?? null,
                ]);

                if ($validated['status'] === 'posted') {
                    $batchNumber = $item['batch_number'] ?? $this->generateBatchNumber($openingStockHeader->reference_no);

                    ProductBatch::create([
                        'product_id' => $openingStockHeader->product_id,
                        'batch_number' => $batchNumber,
                        'branch_id' => $branchId,
                        'mfg_date' => $item['mfg_date'] ?? null,
                        'expiry_date' => $item['expiry_date'] ?? null,
                        'initial_quantity' => $item['quantity'],
                        'current_quantity' => $item['quantity'],
                        'unit_cost' => $item['unit_cost'],
                    ]);

                    $product = Product::find($openingStockHeader->product_id);
                    $product->increment('opening_quantity', $item['quantity']);

                    $masterStock = MasterProductStock::getOrCreateForProduct($openingStockHeader->product_id, $branchId);
                    $masterStock->addQuantity((float) $item['quantity']);

                    StockMovement::log([
                        'product_id' => $openingStockHeader->product_id,
                        'branch_id' => $branchId,
                        'movement_type' => 'OPENING_STOCK',
                        'reference_no' => $openingStockHeader->reference_no,
                        'reference_type' => 'OPENING_STOCK',
                        'original_qty' => (float) $masterStock->quantity - (float) $item['quantity'],
                        'quantity_delta' => (float) $item['quantity'],
                        'new_qty' => (float) $masterStock->quantity,
                        'unit_cost' => (float) $item['unit_cost'],
                        'notes' => $item['notes'] ?? null,
                    ]);
                }
            }

            $this->logAudit($validated['status'] === 'posted' ? 'posted' : 'updated', $openingStockHeader);
        });

        return response()->json([
            'message' => $validated['status'] === 'posted'
                ? 'Opening stock posted successfully'
                : 'Opening stock draft updated',
            'data' => $openingStockHeader->fresh()->load(['product', 'items']),
        ]);
    }

    public function destroy(OpeningStockHeader $openingStockHeader): JsonResponse
    {
        if ($openingStockHeader->status === 'posted') {
            return response()->json(['message' => __('Posted opening stock cannot be deleted')], 422);
        }

        // Soft delete — drafts land in the Recycle Bin like every other
        // POS document. Items stay attached so a restore is intact.
        DB::transaction(function () use ($openingStockHeader) {
            $openingStockHeader->delete();

            $this->logAudit('deleted', $openingStockHeader);
        });

        return response()->json(['message' => __('Opening stock draft deleted successfully')]);
    }

    public function nextReference(): JsonResponse
    {
        return response()->json(['data' => ['reference_no' => $this->peekReferenceNo()]]);
    }

    /**
     * Receiving already-expired stock is deliberate-or-bug territory:
     * refuse unless the line carries `receive_expired` (the page confirms
     * and resubmits). The batch still lands EXPIRED — confirm stops an
     * unnoticed typo'd date, not the sell-block.
     */
    private function assertNotExpiredOnReceipt(Product $product, array $item): void
    {
        if (!empty($item['expiry_date'])
            && empty($item['receive_expired'])
            && \Carbon\Carbon::parse($item['expiry_date'])->lt(BatchExpiryPolicy::today())) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'receiving_expired' => true,
                'product_id' => $product->id,
                'message' => "Expiry date {$item['expiry_date']} for {$product->name} is already in the past. The batch will be posted as expired (unsellable) stock — confirm to proceed.",
            ], 422));
        }
    }

    private function generateReferenceNo(): string
    {
        $date = now()->format('Ymd');
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "posbot.opening_stock:{$companyId}:{$date}",
            (new OpeningStockHeader)->getTable(),
            'reference_no',
            "OS-{$date}-",
            ['company_id' => $companyId]
        );

        return 'OS-' . $date . '-' . str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    private function peekReferenceNo(): string
    {
        $date = now()->format('Ymd');
        $companyId = session('current_company_id');
        $next = NumberSequence::peekForColumn(
            "posbot.opening_stock:{$companyId}:{$date}",
            (new OpeningStockHeader)->getTable(),
            'reference_no',
            "OS-{$date}-",
            ['company_id' => $companyId]
        );

        return 'OS-' . $date . '-' . str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    private function generateBatchNumber(string $referenceNo): string
    {
        return 'BATCH-' . $referenceNo . '-' . strtoupper(uniqid());
    }

    private function logAudit(string $action, OpeningStockHeader $header): void
    {
        AuditLog::create([
            'company_id' => $header->company_id ?? session('current_company_id'),
            'branch_id' => $header->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'opening_stock',
            'action' => $action,
            'subject_type' => 'OpeningStockHeader',
            'subject_id' => $header->id,
            'subject_name' => $header->reference_no,
            'description' => "Opening stock {$header->reference_no} {$action}",
            'old_values' => null,
            'new_values' => $header->fresh()->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
