<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\Product;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Sale;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProductTrendReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;

    protected function itemExportColumns(): array
    {
        return [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category', 'label' => __('Category')],
            ['key' => 'brand', 'label' => __('Brand')],
            ['key' => 'qty_current', 'label' => __('Qty (Current)')],
            ['key' => 'qty_prior', 'label' => __('Qty (Prior)')],
            ['key' => 'qty_change', 'label' => __('Change')],
            ['key' => 'trend_pct', 'label' => __('Change %')],
            ['key' => 'velocity', 'label' => __('Units/Day')],
            ['key' => 'revenue_current', 'label' => __('Revenue'), 'format' => 'money'],
            ['key' => 'on_hand', 'label' => __('On Hand')],
            ['key' => 'last_sale_date', 'label' => __('Last Sale'), 'format' => 'date'],
            ['key' => 'direction', 'label' => __('Trend')],
        ];
    }

    /**
     * % change threshold for the RISING / FALLING direction classes.
     */
    protected const DIRECTION_THRESHOLD = 25;

    /**
     * Resolve the comparison windows: the selected date range is the current
     * window; the equal-length window immediately before it is the prior one.
     */
    protected function windows(Request $request): array
    {
        BranchScope::assertCanAccess($request->branch_id);
        $to = Carbon::parse($request->get('date_to') ?: now()->toDateString())->startOfDay();
        $from = Carbon::parse($request->get('date_from') ?: $to->copy()->subDays(29)->toDateString())->startOfDay();
        $days = (int) $from->diffInDays($to) + 1; // inclusive

        $priorTo = $from->copy()->subDay();
        $priorFrom = $priorTo->copy()->subDays($days - 1);

        return [
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'prior_from' => $priorFrom,
            'prior_to' => $priorTo,
        ];
    }

    /**
     * Per-product sales aggregates across both windows, split by CASE on
     * sale_date. Only COMPLETED sales count.
     */
    protected function aggregates(Request $request, array $w)
    {
        return Sale::query()
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereDate('sales.sale_date', '>=', $w['prior_from']->toDateString())
            ->whereDate('sales.sale_date', '<=', $w['to']->toDateString())
            ->when($request->filled('branch_id'), fn ($q) => $q->where('sales.branch_id', $request->branch_id))
            ->when($request->filled('product_id'), fn ($q) => $q->where('sale_items.product_id', $request->product_id))
            ->when($request->filled('category_id'), fn ($q) => $q->whereIn('sale_items.product_id',
                Product::query()->where('category_id', $request->category_id)->select('id')))
            ->when($request->filled('brand_id'), fn ($q) => $q->whereIn('sale_items.product_id',
                Product::query()->where('brand_id', $request->brand_id)->select('id')))
            ->selectRaw('sale_items.product_id')
            ->selectRaw('SUM(CASE WHEN sales.sale_date >= ? THEN sale_items.quantity ELSE 0 END) as qty_current', [$w['from']->toDateString()])
            ->selectRaw('SUM(CASE WHEN sales.sale_date < ? THEN sale_items.quantity ELSE 0 END) as qty_prior', [$w['from']->toDateString()])
            ->selectRaw('SUM(CASE WHEN sales.sale_date >= ? THEN sale_items.net_base - ' . \App\Support\InvoiceDiscount::saleItemShareSql() . ' ELSE 0 END) as revenue_current', [$w['from']->toDateString()])
            ->selectRaw('SUM(CASE WHEN sales.sale_date < ? THEN sale_items.net_base - ' . \App\Support\InvoiceDiscount::saleItemShareSql() . ' ELSE 0 END) as revenue_prior', [$w['from']->toDateString()])
            ->selectRaw('MAX(sales.sale_date) as last_sale_date')
            ->groupBy('sale_items.product_id')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Classify a product's trend direction from its window quantities.
     */
    protected function directionFor(float $qtyCurrent, float $qtyPrior): string
    {
        if ($qtyCurrent > 0 && $qtyPrior <= 0) return 'NEW';
        if ($qtyCurrent <= 0 && $qtyPrior > 0) return 'LOST';
        if ($qtyPrior > 0) {
            $pct = (($qtyCurrent - $qtyPrior) / $qtyPrior) * 100;
            if ($pct >= self::DIRECTION_THRESHOLD) return 'RISING';
            if ($pct <= -self::DIRECTION_THRESHOLD) return 'FALLING';
        }
        return 'STABLE';
    }

    /**
     * Build the per-product trend rows shared by items/summary/charts/breakdowns.
     */
    protected function rows(Request $request): array
    {
        $w = $this->windows($request);
        $aggs = $this->aggregates($request, $w);
        $productIds = $aggs->keys()->all();

        $products = Product::query()
            ->with(['category:id,name', 'brand:id,name'])
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $stock = MasterProductStock::query()
            ->whereIn('product_id', $productIds)
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->branch_id))
            ->selectRaw('product_id, SUM(quantity) as on_hand')
            ->groupBy('product_id')
            ->pluck('on_hand', 'product_id');

        $rows = $aggs->map(function ($agg) use ($products, $stock, $w) {
            $product = $products->get($agg->product_id);
            $qtyCur = (float) $agg->qty_current;
            $qtyPrior = (float) $agg->qty_prior;
            $direction = $this->directionFor($qtyCur, $qtyPrior);

            $trendPct = $qtyPrior > 0
                ? (($qtyCur - $qtyPrior) / $qtyPrior) * 100
                : null; // null = no baseline (NEW)

            return [
                'id' => $agg->product_id,
                'product_name' => $product?->name ?: 'Unknown Product',
                'sku' => $product?->sku ?: '—',
                'category' => $product?->category?->name ?: 'Uncategorized',
                'brand' => $product?->brand?->name ?: 'No Brand',
                'qty_current' => $qtyCur,
                'qty_prior' => $qtyPrior,
                'qty_change' => $qtyCur - $qtyPrior,
                'trend_pct' => $trendPct,
                'velocity' => $w['days'] > 0 ? $qtyCur / $w['days'] : 0,
                'revenue_current' => (float) $agg->revenue_current,
                'revenue_prior' => (float) $agg->revenue_prior,
                'on_hand' => (float) ($stock[$agg->product_id] ?? 0),
                'last_sale_date' => $agg->last_sale_date,
                'direction' => $direction,
            ];
        });

        if ($request->filled('direction')) {
            $rows = $rows->where('direction', strtoupper($request->direction));
        }

        return $rows->sortByDesc('qty_change')->values()->all();
    }

    // -----------------------------------------------------------------------
    //  Summary
    // -----------------------------------------------------------------------
    public function summary(Request $request): JsonResponse
    {
        $w = $this->windows($request);
        $rows = collect($this->rows($request));

        $totalQtyCur = (float) $rows->sum('qty_current');
        $totalQtyPrior = (float) $rows->sum('qty_prior');
        $topGainer = $rows->where('qty_change', '>', 0)->sortByDesc('qty_change')->first();

        return response()->json([
            'data' => [
                'products_tracked' => $rows->count(),
                'rising_count' => $rows->where('direction', 'RISING')->count(),
                'falling_count' => $rows->where('direction', 'FALLING')->count(),
                'stable_count' => $rows->where('direction', 'STABLE')->count(),
                'new_count' => $rows->where('direction', 'NEW')->count(),
                'lost_count' => $rows->where('direction', 'LOST')->count(),
                'total_qty_current' => $totalQtyCur,
                'total_qty_prior' => $totalQtyPrior,
                'overall_change_pct' => $totalQtyPrior > 0 ? (($totalQtyCur - $totalQtyPrior) / $totalQtyPrior) * 100 : null,
                'top_gainer' => $topGainer ? $topGainer['product_name'] : null,
                'top_gainer_change' => $topGainer ? $topGainer['qty_change'] : null,
                'window_days' => $w['days'],
                'current_from' => $w['from']->toDateString(),
                'current_to' => $w['to']->toDateString(),
                'prior_from' => $w['prior_from']->toDateString(),
                'prior_to' => $w['prior_to']->toDateString(),
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    //  Charts
    // -----------------------------------------------------------------------
    public function charts(Request $request): JsonResponse
    {
        $w = $this->windows($request);
        $rows = collect($this->rows($request));

        $directionDist = collect([
            ['label' => __('Rising'), 'value' => $rows->where('direction', 'RISING')->count()],
            ['label' => __('Stable'), 'value' => $rows->where('direction', 'STABLE')->count()],
            ['label' => __('Falling'), 'value' => $rows->where('direction', 'FALLING')->count()],
            ['label' => 'New', 'value' => $rows->where('direction', 'NEW')->count()],
            ['label' => __('Lost'), 'value' => $rows->where('direction', 'LOST')->count()],
        ])->filter(fn ($r) => $r['value'] > 0)->values()->toArray();

        $topGainers = $rows->where('qty_change', '>', 0)
            ->sortByDesc('qty_change')->take(10)
            ->map(fn ($r) => ['label' => $r['product_name'], 'value' => (float) $r['qty_change']])
            ->values()->toArray();

        $topLosers = $rows->where('qty_change', '<', 0)
            ->sortBy('qty_change')->take(10)
            ->map(fn ($r) => ['label' => $r['product_name'], 'value' => (float) abs($r['qty_change'])])
            ->values()->toArray();

        return response()->json([
            'data' => [
                'direction_distribution' => $directionDist,
                'top_gainers' => $topGainers,
                'top_losers' => $topLosers,
                'velocity_trend' => $this->buildVelocityTrend($request, $rows, $w),
            ],
        ]);
    }

    /**
     * Qty-sold-over-time lines for the top 5 products by current-window qty.
     */
    protected function buildVelocityTrend(Request $request, $rows, array $w): array
    {
        $groupBy = $request->get('group_by', 'daily');
        // DATE_FORMAT is MySQL-only — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $dateFormat = match ($groupBy) {
            'daily' => '%Y-%m-%d',
            'weekly' => $sqlite ? '%Y-W%W' : '%x-W%v',
            'yearly' => '%Y',
            default => '%Y-%m',
        };
        $periodSql = $sqlite
            ? "strftime('{$dateFormat}', sales.sale_date)"
            : "DATE_FORMAT(sales.sale_date, '{$dateFormat}')";

        $topIds = $rows->sortByDesc('qty_current')->take(5)->pluck('id')->all();
        if (empty($topIds)) return [];

        $allPeriods = $this->generatePeriodRange($w['from'], $w['to'], $groupBy);

        $trendData = Sale::query()
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereIn('sale_items.product_id', $topIds)
            ->whereDate('sales.sale_date', '>=', $w['from']->toDateString())
            ->whereDate('sales.sale_date', '<=', $w['to']->toDateString())
            ->when($request->filled('branch_id'), fn ($q) => $q->where('sales.branch_id', $request->branch_id))
            ->selectRaw("{$periodSql} as period")
            ->selectRaw('sale_items.product_id')
            ->selectRaw('SUM(sale_items.quantity) as qty')
            ->groupBy('period', 'sale_items.product_id')
            ->get()
            ->groupBy('product_id');

        $names = Product::query()->whereIn('id', $topIds)->pluck('name', 'id');
        $colors = ['#6366f1', '#22c55e', '#f59e0b', '#ef4444', '#0891b2'];

        $series = [];
        foreach ($topIds as $idx => $pid) {
            $byPeriod = $trendData->get($pid, collect())->keyBy('period');
            $data = [];
            foreach ($allPeriods as $period) {
                $data[] = [
                    'label' => $this->formatPeriodLabel($period, $groupBy),
                    'value' => (float) ($byPeriod->get($period)?->qty ?? 0),
                ];
            }
            $series[] = [
                'name' => $names[$pid] ?? "Product #{$pid}",
                'color' => $colors[$idx % count($colors)],
                'data' => $data,
            ];
        }

        return $series;
    }

    protected function generatePeriodRange($start, $end, string $groupBy): array
    {
        $periods = [];
        switch ($groupBy) {
            case 'daily':
                for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) $periods[] = $d->format('Y-m-d');
                break;
            case 'weekly':
                $cursor = $start->copy()->startOfWeek();
                // SQLite strftime %W is calendar-year week — its period key is 'Y-\WW'.
                $weekFormat = DB::connection()->getDriverName() === 'sqlite' ? 'Y-\WW' : 'o-\WW';
                while ($cursor->lte($end)) { $periods[] = $cursor->format($weekFormat); $cursor->addWeek(); }
                break;
            case 'yearly':
                $cursor = $start->copy()->startOfYear();
                while ($cursor->lte($end)) { $periods[] = $cursor->format('Y'); $cursor->addYear(); }
                break;
            default:
                $cursor = $start->copy()->startOfMonth();
                while ($cursor->lte($end)) { $periods[] = $cursor->format('Y-m'); $cursor->addMonth(); }
                break;
        }
        return $periods;
    }

    protected function formatPeriodLabel(string $period, string $groupBy): string
    {
        try {
            switch ($groupBy) {
                case 'daily':
                    return Carbon::createFromFormat('Y-m-d', $period)->format('M d');
                case 'weekly': return $period;
                case 'yearly': return $period;
                default:
                    return Carbon::createFromFormat('Y-m-d', $period . '-01')->format('M Y');
            }
        } catch (\Throwable $e) {
            return $period;
        }
    }

    // -----------------------------------------------------------------------
    //  Items (main table)
    // -----------------------------------------------------------------------
    public function items(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $rows = collect($this->rows($request));

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(function ($row) use ($search) {
                return str_contains(strtolower(implode(' ', array_filter([
                    $row['product_name'] ?? '',
                    $row['sku'] ?? '',
                    $row['category'] ?? '',
                    $row['brand'] ?? '',
                ]))), $search);
            })->values();
        }

        $sortable = [
            'product_name' => fn ($row) => strtolower((string) ($row['product_name'] ?? '')),
            'category' => fn ($row) => strtolower((string) ($row['category'] ?? '')),
            'brand' => fn ($row) => strtolower((string) ($row['brand'] ?? '')),
            'qty_current' => fn ($row) => (float) ($row['qty_current'] ?? 0),
            'qty_prior' => fn ($row) => (float) ($row['qty_prior'] ?? 0),
            'qty_change' => fn ($row) => (float) ($row['qty_change'] ?? 0),
            'trend_pct' => fn ($row) => $row['trend_pct'] === null ? -INF : (float) $row['trend_pct'],
            'velocity' => fn ($row) => (float) ($row['velocity'] ?? 0),
            'revenue_current' => fn ($row) => (float) ($row['revenue_current'] ?? 0),
            'on_hand' => fn ($row) => (float) ($row['on_hand'] ?? 0),
            'last_sale_date' => fn ($row) => (string) ($row['last_sale_date'] ?? ''),
            'direction' => fn ($row) => (string) ($row['direction'] ?? ''),
        ];
        $sortKey = isset($sortable[$request->input('sort')]) ? $request->input('sort') : 'qty_change';
        $sortDir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $rows = $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $sortDir === 'desc')->values();

        if ($resp = $this->maybeExport($request, $rows, $this->itemExportColumns(), 'product-trend-items', 'Trending Products')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;

        return response()->json([
            'data' => $rows->slice($offset, $perPage)->values(),
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $total > 0 ? $offset + 1 : null,
            'to' => $total > 0 ? min($offset + $perPage, $total) : null,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    // -----------------------------------------------------------------------
    //  Breakdowns
    // -----------------------------------------------------------------------
    protected function rollup(Request $request, string $key): JsonResponse
    {
        $data = collect($this->rows($request))
            ->groupBy($key)
            ->map(function ($rows, $name) {
                $qtyCur = (float) $rows->sum('qty_current');
                $qtyPrior = (float) $rows->sum('qty_prior');
                return [
                    'id' => $name,
                    'name' => $name,
                    'products_tracked' => $rows->count(),
                    'rising_count' => $rows->where('direction', 'RISING')->count(),
                    'falling_count' => $rows->where('direction', 'FALLING')->count(),
                    'new_count' => $rows->where('direction', 'NEW')->count(),
                    'qty_current' => $qtyCur,
                    'qty_prior' => $qtyPrior,
                    'qty_change' => $qtyCur - $qtyPrior,
                    'change_pct' => $qtyPrior > 0 ? (($qtyCur - $qtyPrior) / $qtyPrior) * 100 : null,
                    'revenue_current' => (float) $rows->sum('revenue_current'),
                ];
            })
            ->sortByDesc('qty_change')
            ->values();

        return response()->json(['data' => $data]);
    }

    public function byCategory(Request $request): JsonResponse
    {
        return $this->rollup($request, 'category');
    }

    public function byBrand(Request $request): JsonResponse
    {
        return $this->rollup($request, 'brand');
    }
}
