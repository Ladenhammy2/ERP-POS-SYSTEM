<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\ProductBatch;
use App\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class BatchExpiryReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'batch_number', 'label' => __('Batch No')],
            ['key' => 'product.name', 'label' => __('Product')],
            ['key' => 'product.sku', 'label' => 'SKU'],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'mfg_date', 'label' => __('Mfg Date'), 'format' => 'date'],
            ['key' => 'expiry_date', 'label' => __('Expiry Date'), 'format' => 'date'],
            ['label' => __('Days Left'), 'value' => fn ($row) => $row->expiry_date ? \App\Support\BatchExpiryPolicy::today()->diffInDays($row->expiry_date, false) : null],
            ['label' => __('Expiry Status'), 'value' => function ($row) {
                if (! $row->expiry_date) return 'No Expiry';
                $diff = \App\Support\BatchExpiryPolicy::today()->diffInDays($row->expiry_date, false);
                return $diff < 0 ? 'Expired' : ($diff <= 30 ? 'Expiring Soon' : ($diff <= 90 ? 'Expiring Mid' : 'Safe'));
            }],
            ['key' => 'initial_quantity', 'label' => __('Initial Qty')],
            ['key' => 'current_quantity', 'label' => __('Current Qty')],
            ['label' => __('Consumed %'), 'value' => fn ($row) => (float) $row->initial_quantity > 0 ? round((((float) $row->initial_quantity - (float) $row->current_quantity) / (float) $row->initial_quantity) * 100, 2) : 0],
            ['key' => 'unit_cost', 'label' => __('Unit Cost'), 'format' => 'money'],
            ['label' => __('Stock Value'), 'value' => fn ($row) => (float) $row->current_quantity * (float) $row->unit_cost, 'format' => 'money'],
            ['key' => 'status', 'label' => __('Status')],
        ];
    }
    /**
     * Apply common filters to the product batches query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('date_from')) {
            $query->where('expiry_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('expiry_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            // Status is derived (no stored column): DEPLETED = empty,
            // EXPIRED = dated & past, ACTIVE = the rest.
            $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
            match ($request->status) {
                'EXPIRED' => $query->where('current_quantity', '>', 0)
                    ->whereNotNull('expiry_date')->where('expiry_date', '<', $today),
                'DEPLETED' => $query->where('current_quantity', '<=', 0),
                'ACTIVE' => $query->where('current_quantity', '>', 0)
                    ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today)),
                default => null,
            };
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('branch_id')) {
                BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->filled('expiry_status')) {
            $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
            $threshold30 = \App\Support\BatchExpiryPolicy::today()->addDays(30)->toDateString();
            $threshold90 = \App\Support\BatchExpiryPolicy::today()->addDays(90)->toDateString();
            switch ($request->expiry_status) {
                case 'expired':
                    $query->where('expiry_date', '<', $today);
                    break;
                case 'expiring_soon':
                    $query->whereBetween('expiry_date', [$today, $threshold30]);
                    break;
                case 'expiring_mid':
                    $query->whereBetween('expiry_date', [$threshold30, $threshold90]);
                    break;
                case 'safe':
                    $query->where('expiry_date', '>', $threshold90);
                    break;
                case 'no_expiry':
                    $query->whereNull('expiry_date');
                    break;
            }
        }
        return $query;
    }

    /**
     * KPI summary — batch counts and stock value by expiry status.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = ProductBatch::query();
        $query = $this->applyFilters($request, $query);

        $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
        $threshold30 = \App\Support\BatchExpiryPolicy::today()->addDays(30)->toDateString();

        $totals = (clone $query)->selectRaw("
            COUNT(*) as total_batches,
            SUM(current_quantity) as total_current_quantity,
            SUM(current_quantity * unit_cost) as total_stock_value,
            SUM(CASE WHEN expiry_date IS NULL OR expiry_date >= '{$today}' THEN 1 ELSE 0 END) as active_batches,
            SUM(CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END) as no_expiry_batches
        ")->first();

        $expiredStats = (clone $query)->selectRaw("
            COUNT(*) as expired_batches,
            SUM(current_quantity) as expired_quantity,
            SUM(current_quantity * unit_cost) as expired_stock_value
        ")->where('expiry_date', '<', $today)->first();

        $expiringSoonStats = (clone $query)->selectRaw("
            COUNT(*) as expiring_soon_batches,
            SUM(current_quantity) as expiring_soon_quantity,
            SUM(current_quantity * unit_cost) as expiring_soon_stock_value
        ")->whereBetween('expiry_date', [$today, $threshold30])->first();

        return response()->json([
            'data' => [
                'total_batches' => (int) ($totals->total_batches ?? 0),
                'total_current_quantity' => (float) ($totals->total_current_quantity ?? 0),
                'total_stock_value' => (float) ($totals->total_stock_value ?? 0),
                'active_batches' => (int) ($totals->active_batches ?? 0),
                'no_expiry_batches' => (int) ($totals->no_expiry_batches ?? 0),
                'expired_batches' => (int) ($expiredStats->expired_batches ?? 0),
                'expired_quantity' => (float) ($expiredStats->expired_quantity ?? 0),
                'expired_stock_value' => (float) ($expiredStats->expired_stock_value ?? 0),
                'expiring_soon_batches' => (int) ($expiringSoonStats->expiring_soon_batches ?? 0),
                'expiring_soon_quantity' => (float) ($expiringSoonStats->expiring_soon_quantity ?? 0),
                'expiring_soon_stock_value' => (float) ($expiringSoonStats->expiring_soon_stock_value ?? 0),
            ],
        ]);
    }

    /**
     * Chart data: expiry status distribution, stock value, top products, monthly forecast.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = ProductBatch::query();
        $query = $this->applyFilters($request, $query);

        $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
        $threshold30 = \App\Support\BatchExpiryPolicy::today()->addDays(30)->toDateString();
        $threshold90 = \App\Support\BatchExpiryPolicy::today()->addDays(90)->toDateString();

        // --- Expiry status distribution (pie) ---
        $statusDistribution = collect([
            ['label' => __('Expired'), 'value' => (clone $query)->where('expiry_date', '<', $today)->count()],
            ['label' => __('Expiring Soon (≤30d)'), 'value' => (clone $query)->whereBetween('expiry_date', [$today, $threshold30])->count()],
            ['label' => __('Expiring Mid (31-90d)'), 'value' => (clone $query)->whereBetween('expiry_date', [$threshold30, $threshold90])->count()],
            ['label' => __('Safe (>90d)'), 'value' => (clone $query)->where('expiry_date', '>', $threshold90)->count()],
            ['label' => __('No Expiry'), 'value' => (clone $query)->whereNull('expiry_date')->count()],
        ])->filter(fn ($r) => $r['value'] > 0)->values();

        // --- Stock value by expiry status (pie) ---
        $valueDistribution = collect([
            ['label' => __('Expired'), 'value' => (float) ((clone $query)->where('expiry_date', '<', $today)->sum(DB::raw('current_quantity * unit_cost')))],
            ['label' => __('Expiring Soon (≤30d)'), 'value' => (float) ((clone $query)->whereBetween('expiry_date', [$today, $threshold30])->sum(DB::raw('current_quantity * unit_cost')))],
            ['label' => __('Expiring Mid (31-90d)'), 'value' => (float) ((clone $query)->whereBetween('expiry_date', [$threshold30, $threshold90])->sum(DB::raw('current_quantity * unit_cost')))],
            ['label' => __('Safe (>90d)'), 'value' => (float) ((clone $query)->where('expiry_date', '>', $threshold90)->sum(DB::raw('current_quantity * unit_cost')))],
            ['label' => __('No Expiry'), 'value' => (float) ((clone $query)->whereNull('expiry_date')->sum(DB::raw('current_quantity * unit_cost')))],
        ])->filter(fn ($r) => $r['value'] > 0)->values();

        // --- Top 5 products by expiring soon quantity (bar) ---
        $topExpiringSoon = (clone $query)
            ->with('product:id,name')
            ->whereBetween('expiry_date', [$today, $threshold30])
            ->select('product_id', DB::raw('SUM(current_quantity) as total_qty'))
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'label' => $row->product?->name ?: 'Unknown Product',
                'value' => (float) $row->total_qty,
            ]);

        // --- Top 5 products by expired quantity (bar) ---
        $topExpired = (clone $query)
            ->with('product:id,name')
            ->where('expiry_date', '<', $today)
            ->select('product_id', DB::raw('SUM(current_quantity) as total_qty'))
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'label' => $row->product?->name ?: 'Unknown Product',
                'value' => (float) $row->total_qty,
            ]);

        // --- Monthly expiry forecast (bar) — next 12 months ---
        $forecastStart = \App\Support\BatchExpiryPolicy::today()->startOfMonth();
        $forecastEnd = \App\Support\BatchExpiryPolicy::today()->addMonths(11)->endOfMonth();
        $monthExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', expiry_date)"
            : "DATE_FORMAT(expiry_date, '%Y-%m')";
        $monthlyForecast = (clone $query)
            ->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$forecastStart->toDateString(), $forecastEnd->toDateString()])
            ->selectRaw("{$monthExpr} as period")
            ->selectRaw('COUNT(*) as batch_count')
            ->selectRaw('SUM(current_quantity) as total_qty')
            ->selectRaw('SUM(current_quantity * unit_cost) as stock_value')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $forecastData = [];
        $cursor = $forecastStart->copy();
        for ($i = 0; $i < 12; $i++) {
            $periodKey = $cursor->format('Y-m');
            $label = $cursor->format('M Y');
            $row = $monthlyForecast->get($periodKey);
            $forecastData[] = [
                'label' => $label,
                'value' => (float) ($row->total_qty ?? 0),
                'batch_count' => (int) ($row->batch_count ?? 0),
                'stock_value' => (float) ($row->stock_value ?? 0),
            ];
            $cursor->addMonth();
        }

        return response()->json([
            'data' => [
                'status_distribution' => $statusDistribution,
                'value_distribution' => $valueDistribution,
                'top_expiring_soon' => $topExpiringSoon,
                'top_expired' => $topExpired,
                'monthly_forecast' => $forecastData,
            ],
        ]);
    }

    /**
     * Batch breakdown by product.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $query = ProductBatch::query();
        $query = $this->applyFilters($request, $query);

        $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
        $threshold30 = \App\Support\BatchExpiryPolicy::today()->addDays(30)->toDateString();

        $rows = (clone $query)
            ->with(['product:id,name,sku,category_id', 'product.category:id,name'])
            ->select(
                'product_id',
                DB::raw('COUNT(*) as batch_count'),
                DB::raw('SUM(current_quantity) as total_current_quantity'),
                DB::raw('SUM(current_quantity * unit_cost) as total_stock_value'),
                DB::raw('MIN(CASE WHEN current_quantity > 0 AND expiry_date IS NOT NULL THEN expiry_date END) as nearest_expiry_date'),
                DB::raw("SUM(CASE WHEN expiry_date < '{$today}' THEN current_quantity ELSE 0 END) as expired_quantity"),
                DB::raw("SUM(CASE WHEN expiry_date BETWEEN '{$today}' AND '{$threshold30}' THEN current_quantity ELSE 0 END) as expiring_soon_quantity")
            )
            ->groupBy('product_id')
            ->orderByDesc('total_stock_value')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->product_id ?? ('null-' . $idx),
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'category' => $row->product?->category?->name ?: '—',
                    'batch_count' => (int) $row->batch_count,
                    'total_current_quantity' => (float) $row->total_current_quantity,
                    'total_stock_value' => (float) $row->total_stock_value,
                    'nearest_expiry_date' => $row->nearest_expiry_date,
                    'expired_quantity' => (float) $row->expired_quantity,
                    'expiring_soon_quantity' => (float) $row->expiring_soon_quantity,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Batch breakdown by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = ProductBatch::query();
        $query = $this->applyFilters($request, $query);

        $today = \App\Support\BatchExpiryPolicy::today()->toDateString();
        $threshold30 = \App\Support\BatchExpiryPolicy::today()->addDays(30)->toDateString();

        $rows = (clone $query)
            ->with('branch:id,name,code')
            ->select(
                'branch_id',
                DB::raw('COUNT(*) as batch_count'),
                DB::raw('SUM(current_quantity) as total_current_quantity'),
                DB::raw('SUM(current_quantity * unit_cost) as total_stock_value'),
                DB::raw("SUM(CASE WHEN expiry_date < '{$today}' THEN current_quantity ELSE 0 END) as expired_quantity"),
                DB::raw("SUM(CASE WHEN expiry_date BETWEEN '{$today}' AND '{$threshold30}' THEN current_quantity ELSE 0 END) as expiring_soon_quantity")
            )
            ->groupBy('branch_id')
            ->orderByDesc('total_stock_value')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch?->name ?: 'Unassigned',
                    'branch_code' => $row->branch?->code ?: '—',
                    'batch_count' => (int) $row->batch_count,
                    'total_current_quantity' => (float) $row->total_current_quantity,
                    'total_stock_value' => (float) $row->total_stock_value,
                    'expired_quantity' => (float) $row->expired_quantity,
                    'expiring_soon_quantity' => (float) $row->expiring_soon_quantity,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full batch-level detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = ProductBatch::query()
            ->with(['product:id,name,sku,category_id', 'product.category:id,name', 'branch:id,name,code'])
            ->leftJoin('products as products', 'product_batches.product_id', '=', 'products.id')
            ->leftJoin('product_categories as categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('branches as branches', 'product_batches.branch_id', '=', 'branches.id')
            ->select('product_batches.*');
        $query = $this->applyFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('product_batches.batch_number', 'like', "%{$search}%")
                    ->orWhere('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'batch_number' => 'product_batches.batch_number',
            'product' => 'products.name',
            'branch' => 'branches.name',
            'mfg_date' => 'product_batches.mfg_date',
            'expiry_date' => 'product_batches.expiry_date',
            'days_until_expiry' => 'product_batches.expiry_date',
            'expiry_status_label' => 'product_batches.expiry_date',
            'initial_quantity' => 'product_batches.initial_quantity',
            'current_quantity' => 'product_batches.current_quantity',
            'consumed_percentage' => 'product_batches.current_quantity',
            'unit_cost' => 'product_batches.unit_cost',
            'stock_value' => 'product_batches.current_quantity',
            'status' => 'product_batches.expiry_date',
        ], 'product_batches.expiry_date', 'asc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'batch-details', 'Batch Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $today = \App\Support\BatchExpiryPolicy::today();

        $batches = $query->paginate($perPage);

        $batches->getCollection()->transform(function ($batch) use ($today) {
            $expiryDate = $batch->expiry_date;
            $daysUntilExpiry = null;
            $expiryStatusLabel = 'No Expiry';

            if ($expiryDate) {
                $diff = $today->diffInDays($expiryDate, false);
                $daysUntilExpiry = (int) $diff;
                if ($diff < 0) {
                    $expiryStatusLabel = 'Expired';
                } elseif ($diff <= 30) {
                    $expiryStatusLabel = 'Expiring Soon';
                } elseif ($diff <= 90) {
                    $expiryStatusLabel = 'Expiring Mid';
                } else {
                    $expiryStatusLabel = 'Safe';
                }
            }

            $initialQty = (float) $batch->initial_quantity;
            $currentQty = (float) $batch->current_quantity;
            $consumedPct = $initialQty > 0 ? round((($initialQty - $currentQty) / $initialQty) * 100, 2) : 0;
            $stockValue = $currentQty * (float) $batch->unit_cost;

            $batch->days_until_expiry = $daysUntilExpiry;
            $batch->expiry_status_label = $expiryStatusLabel;
            $batch->consumed_percentage = $consumedPct;
            $batch->stock_value = round($stockValue, 4);

            return $batch;
        });

        return response()->json($batches);
    }
}
