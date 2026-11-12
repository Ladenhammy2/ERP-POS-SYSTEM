<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\MasterProductStock;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\TableParams;

class StockMovementController extends Controller
{
    use \App\Http\Controllers\Concerns\SortsTable;
    /**
     * List all locations (company + branches) for filtering.
     * 0 = company-level (Head Office), >0 = branch ID.
     */
    public function getLocations(): JsonResponse
    {
        $companyId = session('current_company_id');
        $accessible = BranchScope::accessibleIds();
        $payload = Cache::remember('lookup:stock-locations:' . sha1(json_encode([
            'company_id' => $companyId,
            'accessible' => $accessible,
        ])), now()->addSeconds(60), function () use ($companyId, $accessible) {
            $company = Company::find($companyId, ['id', 'name']);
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

            if ($company && $accessible === null) {
                $branches->prepend([
                    'id' => 0,
                    'name' => $company->name . ' (Head Office)',
                    'code' => 'HO',
                    'type' => 'company',
                ]);
            }

            return ['data' => $branches];
        });

        return response()->json($payload);
    }

    public function index(Request $request): JsonResponse
    {
        $query = StockMovement::query()->with(['product', 'batch', 'branch']);

        if ($request->filled('product_id')) {
            $query->forProduct((int) $request->product_id);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if ($request->filled('movement_type')) {
            $query->byType($request->movement_type);
        }

        if ($request->filled('batch_id')) {
            $query->where('batch_id', $request->batch_id);
        }

        if ($request->filled('reference_no')) {
            $query->where('reference_no', 'like', "%{$request->reference_no}%");
        }

        // Location filter: 0 = company-level (null branch), >0 = branch ID
        if ($request->filled('branch_id')) {
            $branchId = $request->branch_id;
            if ($branchId === '0' || $branchId === 0) {
                abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
                $query->whereNull('branch_id');
            } else {
                BranchScope::assertCanAccess((int) $branchId);
                $query->where('branch_id', (int) $branchId);
            }
        }

        $query->dateRange($request->date_from, $request->date_to);

        $this->applySort($query, $request, [
            'created_at' => 'stock_movements.created_at',
            'branch_id' => 'stock_movements.branch_id',
            'movement_type' => 'stock_movements.movement_type',
            'reference_no' => 'stock_movements.reference_no',
            'party_name' => 'stock_movements.party_name',
            'original_qty' => 'stock_movements.original_qty',
            'quantity_delta' => 'stock_movements.quantity_delta',
            'new_qty' => 'stock_movements.new_qty',
            'unit_cost' => 'stock_movements.unit_cost',
            'user_name' => 'stock_movements.user_name',
        ]);

        $perPage = TableParams::perPage($request, 25);
        $movements = $query->paginate($perPage);
        $this->attachRelatedReferences($movements->getCollection());

        return response()->json($movements);
    }

    /**
     * Resolve the business document behind each movement reference so the
     * page can show both — e.g. a receipt's movement carries the GRN number,
     * but the purchase entry the user made is the PO.
     */
    private function attachRelatedReferences(\Illuminate\Support\Collection $movements): void
    {
        $grnRefs = $movements
            ->whereIn('reference_type', ['GRN', 'GRN_DELETE', 'PO_DELETE'])
            ->pluck('reference_no')
            ->unique()
            ->filter();

        $poByGrn = $grnRefs->isEmpty()
            ? collect()
            : \App\Models\POSbot\GoodsReceivedNote::withoutGlobalScopes()
                ->with('purchaseOrder:id,po_number')
                // GRN numbers restart per company — a foreign tenant's
                // colliding number must not shadow the local lookup.
                ->where('company_id', session('current_company_id'))
                ->whereIn('grn_number', $grnRefs)
                ->get()
                ->mapWithKeys(fn ($g) => [$g->grn_number => $g->purchaseOrder?->po_number]);

        $movements->each(function ($m) use ($poByGrn) {
            $m->related_no = $poByGrn[$m->reference_no] ?? null;
        });
    }

    public function summary(Request $request): JsonResponse
    {
        $query = StockMovement::query();

        if ($request->filled('product_id')) {
            $query->forProduct((int) $request->product_id);
        }

        if ($request->filled('movement_type')) {
            $query->byType($request->movement_type);
        }

        // Location filter: 0 = company-level (null branch), >0 = branch ID
        if ($request->filled('branch_id')) {
            $branchId = $request->branch_id;
            if ($branchId === '0' || $branchId === 0) {
                abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
                $query->whereNull('branch_id');
            } else {
                BranchScope::assertCanAccess((int) $branchId);
                $query->where('branch_id', (int) $branchId);
            }
        }

        $query->dateRange($request->date_from, $request->date_to);

        $movements = $query->get();

        $totalInflow = $movements->sum(function ($m) {
            return $m->quantity_delta > 0 ? (float) $m->quantity_delta : 0;
        });

        $totalOutflow = $movements->sum(function ($m) {
            return $m->quantity_delta < 0 ? abs((float) $m->quantity_delta) : 0;
        });

        $netChange = $totalInflow - $totalOutflow;

        $currentBalance = 0;
        if ($request->filled('product_id')) {
            $branchIdRaw = $request->branch_id;
            $locationId = $branchIdRaw !== null && $branchIdRaw !== '' ? (int) $branchIdRaw : null;
            $companyId = session('current_company_id');

            if ($locationId === 0) {
                abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
                $stock = MasterProductStock::withoutGlobalScope('branch')
                    ->where('company_id', $companyId)
                    ->where('product_id', (int) $request->product_id)
                    ->whereNull('branch_id')
                    ->first();
            } elseif ($locationId !== null && $locationId > 0) {
                BranchScope::assertCanAccess($locationId);
                $stock = MasterProductStock::withoutGlobalScope('branch')
                    ->where('company_id', $companyId)
                    ->where('product_id', (int) $request->product_id)
                    ->where('branch_id', $locationId)
                    ->first();
            } else {
                // No location selected: sum across the user's locations
                $accessible = BranchScope::accessibleIds();
                $stock = MasterProductStock::withoutGlobalScope('branch')
                    ->where('company_id', $companyId)
                    ->where('product_id', (int) $request->product_id)
                    ->when($accessible !== null, fn ($q) => $q->whereIn('branch_id', $accessible))
                    ->selectRaw('SUM(quantity) as quantity')
                    ->first();
            }
            $currentBalance = $stock ? (float) $stock->quantity : 0;
        }

        return response()->json([
            'data' => [
                'total_inflow' => $totalInflow,
                'total_outflow' => $totalOutflow,
                'net_change' => $netChange,
                'current_balance' => $currentBalance,
                'transaction_count' => $movements->count(),
            ],
        ]);
    }

    public function show(StockMovement $stockMovement): JsonResponse
    {
        return response()->json([
            'data' => $stockMovement->load(['product', 'batch', 'branch', 'user']),
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $query = StockMovement::query()->with(['product', 'batch']);

        if ($request->filled('product_id')) {
            $query->forProduct((int) $request->product_id);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if ($request->filled('movement_type')) {
            $query->byType($request->movement_type);
        }

        // Location filter: 0 = company-level (null branch), >0 = branch ID
        if ($request->filled('branch_id')) {
            $branchId = $request->branch_id;
            if ($branchId === '0' || $branchId === 0) {
                abort_if(BranchScope::accessibleIds() !== null, 403, 'You do not have access to company-level stock');
                $query->whereNull('branch_id');
            } else {
                BranchScope::assertCanAccess((int) $branchId);
                $query->where('branch_id', (int) $branchId);
            }
        }

        $query->dateRange($request->date_from, $request->date_to);

        $movements = $query->orderBy('created_at', 'desc')->get();
        $this->attachRelatedReferences($movements);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="stock-movements.csv"',
        ];

        return response()->stream(function () use ($movements) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Date & Time', 'Product', 'SKU', 'Type', 'Reference #', 'Related Doc', 'Party', 'Batch', 'Original Qty', 'Change', 'New Qty', 'Unit Cost', 'User', 'Notes']);

            foreach ($movements as $m) {
                fputcsv($handle, [
                    $m->created_at->format('Y-m-d H:i:s'),
                    $m->product?->name ?? '',
                    $m->product?->sku ?? '',
                    $m->movement_type,
                    $m->reference_no,
                    $m->related_no ?? '',
                    $m->party_name ?? '',
                    $m->batch?->batch_number ?? '',
                    $m->original_qty,
                    $m->quantity_delta,
                    $m->new_qty,
                    $m->unit_cost ?? '',
                    $m->user_name ?? '',
                    $m->notes ?? '',
                ]);
            }

            fclose($handle);
        }, 200, $headers);
    }
}
