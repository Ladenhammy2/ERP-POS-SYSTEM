<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\StockAdjustmentItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AdjustmentReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'header.reference_no', 'label' => __('Reference #')],
            ['key' => 'header.adjustment_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'header.branch.name', 'label' => __('Branch')],
            ['key' => 'product.name', 'label' => __('Product')],
            ['key' => 'product.sku', 'label' => 'SKU'],
            ['key' => 'batch.batch_number', 'label' => __('Batch')],
            ['key' => 'direction', 'label' => __('Direction')],
            ['key' => 'reason', 'label' => __('Reason')],
            ['key' => 'current_quantity', 'label' => __('Current Qty')],
            ['key' => 'adjusted_quantity', 'label' => __('Adjusted Qty')],
            ['key' => 'new_quantity', 'label' => __('New Qty')],
            ['key' => 'header.status', 'label' => __('Status')],
            ['key' => 'header.creator.name', 'label' => __('Created By')],
            ['key' => 'notes', 'label' => __('Notes')],
        ];
    }
    /**
     * Apply common filters to the stock_adjustment_items query
     * (joined with headers for date/branch/status filtering).
     */
    protected function applyFilters(Request $request, $query)
    {
        // Items carry no company_id — tenancy flows through the scoped
        // header. Without this, a filterless request aggregates every
        // tenant's adjustment lines.
        $query->whereHas('header');

        if ($request->filled('date_from')) {
            $query->whereHas('header', fn ($q) => $q->where('adjustment_date', '>=', $request->date_from));
        }
        if ($request->filled('date_to')) {
            $query->whereHas('header', fn ($q) => $q->where('adjustment_date', '<=', $request->date_to));
        }
        if ($request->filled('branch_id')) {
                BranchScope::assertCanAccess((int) $request->branch_id);
            $query->whereHas('header', fn ($q) => $q->where('branch_id', $request->branch_id));
        }
        if ($request->filled('status')) {
            $query->whereHas('header', fn ($q) => $q->where('status', $request->status));
        }
        // Qualified — details() joins product_batches which also carries
        // product_id; an unqualified column is ambiguous there.
        if ($request->filled('product_id')) {
            $query->where('stock_adjustment_items.product_id', $request->product_id);
        }
        if ($request->filled('reason')) {
            $query->where('stock_adjustment_items.reason', $request->reason);
        }
        if ($request->filled('direction')) {
            $query->where('stock_adjustment_items.direction', $request->direction);
        }
        return $query;
    }

    /**
     * KPI summary — adjustment counts and quantity movement.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = StockAdjustmentItem::query();
        $query = $this->applyFilters($request, $query);

        $totals = (clone $query)->selectRaw("
            COUNT(*) as total_line_items,
            COUNT(DISTINCT stock_adjustment_header_id) as total_adjustments,
            COUNT(DISTINCT product_id) as total_products_affected,
            SUM(CASE WHEN direction = 'ADD' THEN adjusted_quantity ELSE 0 END) as total_added_qty,
            SUM(CASE WHEN direction = 'SUBTRACT' THEN adjusted_quantity ELSE 0 END) as total_removed_qty
        ")->first();

        $headerQuery = StockAdjustmentHeader::query();
        if ($request->filled('date_from')) $headerQuery->where('adjustment_date', '>=', $request->date_from);
        if ($request->filled('date_to')) $headerQuery->where('adjustment_date', '<=', $request->date_to);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $headerQuery->where('branch_id', $request->branch_id); }
        if ($request->filled('status')) $headerQuery->where('status', $request->status);

        $statusCounts = (clone $headerQuery)->selectRaw("
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_count,
            SUM(CASE WHEN status = 'posted' THEN 1 ELSE 0 END) as posted_count,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count
        ")->first();

        $thisMonthCount = (clone $headerQuery)
            ->whereYear('adjustment_date', now()->year)
            ->whereMonth('adjustment_date', now()->month)
            ->count();

        $addedQty = (float) ($totals->total_added_qty ?? 0);
        $removedQty = (float) ($totals->total_removed_qty ?? 0);

        return response()->json([
            'data' => [
                'total_adjustments' => (int) ($totals->total_adjustments ?? 0),
                'total_line_items' => (int) ($totals->total_line_items ?? 0),
                'total_products_affected' => (int) ($totals->total_products_affected ?? 0),
                'total_added_qty' => $addedQty,
                'total_removed_qty' => $removedQty,
                'net_quantity_change' => round($addedQty - $removedQty, 4),
                'draft_count' => (int) ($statusCounts->draft_count ?? 0),
                'posted_count' => (int) ($statusCounts->posted_count ?? 0),
                'cancelled_count' => (int) ($statusCounts->cancelled_count ?? 0),
                'adjustments_this_month' => $thisMonthCount,
            ],
        ]);
    }

    /**
     * Chart data: reason distribution, direction split, trend, top products.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = StockAdjustmentItem::query();
        $query = $this->applyFilters($request, $query);

        $groupBy = $request->get('group_by', 'monthly');

        // Reason distribution (pie)
        $reasonDist = (clone $query)
            ->select('reason', DB::raw('COUNT(*) as count'))
            ->groupBy('reason')
            ->get()
            ->map(fn ($row) => ['label' => ucwords(strtolower(str_replace('_', ' ', $row->reason))), 'value' => (int) $row->count])
            ->filter(fn ($r) => $r['value'] > 0)
            ->values();

        // ADD vs SUBTRACT distribution (pie)
        $directionDist = collect([
            ['label' => __('Added'), 'value' => (float) (clone $query)->where('direction', 'ADD')->sum('adjusted_quantity')],
            ['label' => __('Removed'), 'value' => (float) (clone $query)->where('direction', 'SUBTRACT')->sum('adjusted_quantity')],
        ])->filter(fn ($r) => $r['value'] > 0)->values();

        // Top 5 products by total adjusted quantity (bar)
        $topProducts = (clone $query)
            ->with('product:id,name')
            ->select('product_id', DB::raw('SUM(adjusted_quantity) as total_qty'))
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['label' => $row->product?->name ?: 'Unknown Product', 'value' => (float) $row->total_qty]);

        // Adjustments trend (line)
        $trend = $this->buildTrend($request, $groupBy);

        return response()->json([
            'data' => [
                'reason_distribution' => $reasonDist,
                'direction_distribution' => $directionDist,
                'top_products' => $topProducts,
                'trend' => $trend,
            ],
        ]);
    }

    /**
     * Build adjustment count trend series.
     */
    protected function buildTrend(Request $request, string $groupBy): array
    {
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$dateFrom) $dateFrom = now()->startOfYear()->toDateString();
        if (!$dateTo) $dateTo = now()->endOfYear()->toDateString();

        // MySQL-only — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodSql = $sqlite
            ? "strftime('{$dateFormat}', adjustment_date)"
            : "DATE_FORMAT(adjustment_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $headerQuery = StockAdjustmentHeader::query()->whereBetween('adjustment_date', [$dateFrom, $dateTo]);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $headerQuery->where('branch_id', $request->branch_id); }
        if ($request->filled('status')) $headerQuery->where('status', $request->status);

        $trendData = $headerQuery
            ->selectRaw("{$periodSql} as period")
            ->selectRaw('COUNT(*) as total')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $data = [];
        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $data[] = ['label' => $label, 'value' => (int) ($trendData->get($period)?->total ?? 0)];
        }

        return [
            ['name' => 'Adjustments', 'color' => '#6366f1', 'data' => $data],
        ];
    }

    protected function generatePeriodRange(string $dateFrom, string $dateTo, string $groupBy): array
    {
        try {
            $start = \Carbon\Carbon::parse($dateFrom);
            $end = \Carbon\Carbon::parse($dateTo);
        } catch (\Throwable $e) {
            $start = now()->startOfYear();
            $end = now()->endOfYear();
        }

        $periods = [];
        switch ($groupBy) {
            case 'daily':
                for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) $periods[] = $d->format('Y-m-d');
                break;
            case 'weekly':
                $cursor = $start->copy()->startOfWeek();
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
                    return \Carbon\Carbon::createFromFormat('Y-m-d', $period)->format('M d');
                case 'weekly': return $period;
                case 'yearly': return $period;
                default:
                    return \Carbon\Carbon::createFromFormat('Y-m-d', $period . '-01')->format('M Y');
            }
        } catch (\Throwable $e) {
            return $period;
        }
    }

    /**
     * Adjustment breakdown by reason.
     */
    public function byReason(Request $request): JsonResponse
    {
        $query = StockAdjustmentItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->select('reason',
                DB::raw('COUNT(*) as line_count'),
                DB::raw("SUM(CASE WHEN direction = 'ADD' THEN adjusted_quantity ELSE 0 END) as total_added_qty"),
                DB::raw("SUM(CASE WHEN direction = 'SUBTRACT' THEN adjusted_quantity ELSE 0 END) as total_removed_qty")
            )
            ->groupBy('reason')
            ->orderByDesc('line_count')
            ->get()
            ->map(function ($row, $idx) {
                $added = (float) $row->total_added_qty;
                $removed = (float) $row->total_removed_qty;
                return [
                    'id' => $idx,
                    'reason' => $row->reason,
                    'reason_label' => ucwords(strtolower(str_replace('_', ' ', $row->reason))),
                    'line_count' => (int) $row->line_count,
                    'total_added_qty' => $added,
                    'total_removed_qty' => $removed,
                    'net_qty' => round($added - $removed, 4),
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Adjustment breakdown by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = StockAdjustmentItem::query()->whereHas('header');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('stock_adjustment_headers', 'stock_adjustment_items.stock_adjustment_header_id', '=', 'stock_adjustment_headers.id')->whereNull('stock_adjustment_headers.deleted_at')
            ->leftJoin('branches', 'stock_adjustment_headers.branch_id', '=', 'branches.id')
            ->select('stock_adjustment_headers.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('COUNT(DISTINCT stock_adjustment_headers.id) as adjustment_count'),
                DB::raw("SUM(CASE WHEN stock_adjustment_items.direction = 'ADD' THEN stock_adjustment_items.adjusted_quantity ELSE 0 END) as total_added_qty"),
                DB::raw("SUM(CASE WHEN stock_adjustment_items.direction = 'SUBTRACT' THEN stock_adjustment_items.adjusted_quantity ELSE 0 END) as total_removed_qty")
            )
            ->groupBy('stock_adjustment_headers.branch_id', 'branches.name', 'branches.code')
            ->orderByDesc('adjustment_count')
            ->get()
            ->map(function ($row, $idx) {
                $added = (float) $row->total_added_qty;
                $removed = (float) $row->total_removed_qty;
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch_name ?: 'Unassigned',
                    'branch_code' => $row->branch_code ?: '—',
                    'adjustment_count' => (int) $row->adjustment_count,
                    'total_added_qty' => $added,
                    'total_removed_qty' => $removed,
                    'net_qty' => round($added - $removed, 4),
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Adjustment breakdown by product.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $query = StockAdjustmentItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('product:id,name,sku')
            ->select('product_id',
                DB::raw('COUNT(*) as adjustment_count'),
                DB::raw("SUM(CASE WHEN direction = 'ADD' THEN adjusted_quantity ELSE 0 END) as total_added_qty"),
                DB::raw("SUM(CASE WHEN direction = 'SUBTRACT' THEN adjusted_quantity ELSE 0 END) as total_removed_qty")
            )
            ->groupBy('product_id')
            ->orderByDesc('adjustment_count')
            ->get()
            ->map(function ($row) {
                $added = (float) $row->total_added_qty;
                $removed = (float) $row->total_removed_qty;
                return [
                    'id' => $row->product_id,
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'adjustment_count' => (int) $row->adjustment_count,
                    'total_added_qty' => $added,
                    'total_removed_qty' => $removed,
                    'net_qty' => round($added - $removed, 4),
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full adjustment line-item detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockAdjustmentItem::query()
            ->with([
                'product:id,name,sku',
                'batch:id,batch_number',
                'header:id,reference_no,adjustment_date,branch_id,status,created_by',
                'header.branch:id,name,code',
                'header.creator:id,name',
            ])
            ->whereHas('header')
            ->leftJoin('stock_adjustment_headers as headers', 'stock_adjustment_items.stock_adjustment_header_id', '=', 'headers.id')
            ->leftJoin('products as products', 'stock_adjustment_items.product_id', '=', 'products.id')
            ->leftJoin('product_batches as batches', 'stock_adjustment_items.batch_id', '=', 'batches.id')
            ->leftJoin('branches as branches', 'headers.branch_id', '=', 'branches.id')
            ->leftJoin('users as creators', 'headers.created_by', '=', 'creators.id')
            ->select('stock_adjustment_items.*');
        $query = $this->applyFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('headers.reference_no', 'like', "%{$search}%")
                    ->orWhere('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('batches.batch_number', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%")
                    ->orWhere('creators.name', 'like', "%{$search}%")
                    ->orWhere('stock_adjustment_items.reason', 'like', "%{$search}%")
                    ->orWhere('stock_adjustment_items.notes', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'reference_no' => 'headers.reference_no',
            'adjustment_date' => 'headers.adjustment_date',
            'branch' => 'branches.name',
            'product_name' => 'products.name',
            'batch_number' => 'batches.batch_number',
            'direction' => 'stock_adjustment_items.direction',
            'reason' => 'stock_adjustment_items.reason',
            'current_quantity' => 'stock_adjustment_items.current_quantity',
            'adjusted_quantity' => 'stock_adjustment_items.adjusted_quantity',
            'new_quantity' => 'stock_adjustment_items.new_quantity',
            'status' => 'headers.status',
            'created_by' => 'creators.name',
        ], 'headers.adjustment_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'adjustment-details', 'Adjustment Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($item) {
            return [
                'id' => $item->id,
                'reference_no' => $item->header?->reference_no,
                'adjustment_date' => $item->header?->adjustment_date,
                'status' => $item->header?->status,
                'branch' => $item->header?->branch?->name,
                'created_by' => $item->header?->creator?->name,
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'batch_number' => $item->batch?->batch_number,
                'direction' => $item->direction,
                'current_quantity' => (float) $item->current_quantity,
                'adjusted_quantity' => (float) $item->adjusted_quantity,
                'new_quantity' => (float) $item->new_quantity,
                'reason' => $item->reason,
                'notes' => $item->notes,
            ];
        });

        return response()->json($items);
    }
}
