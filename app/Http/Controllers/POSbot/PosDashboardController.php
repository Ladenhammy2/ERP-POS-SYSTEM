<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Supplier;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosDashboardController extends Controller
{
    /** Per-request caches — schema state and the company row are request-static. */
    private array $tableCache = [];

    private array $columnCache = [];

    private ?Company $companyCache = null;

    private bool $companyLoaded = false;

    /**
     * Single aggregate response for the dashboard page — one request pays
     * auth/session/context/schema checks ONCE instead of eight times.
     * Every builder is the same code the standalone endpoints serve.
     */
    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'stats' => $this->buildStats($request),
            'recent_sales' => $this->buildRecentSales($request),
            'recent_purchases' => $this->buildRecentPurchases($request),
            'monthly_sales_trend' => $this->buildMonthlySalesTrend($request),
            'stock_reorder_alerts' => $this->buildStockReorderAlerts($request),
            'expiry_alerts' => $this->buildExpiryAlerts($request),
            'top_customers' => $this->buildTopCustomers($request),
            'top_suppliers' => $this->buildTopSuppliers($request),
        ]]);
    }

    public function stats(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildStats($request)]);
    }

    private function companyFor(?int $companyId): ?Company
    {
        if (! $this->companyLoaded) {
            $this->companyCache = $companyId ? Company::find($companyId) : null;
            $this->companyLoaded = true;
        }

        return $this->companyCache;
    }

    private function buildStats(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);
        $company = $this->companyFor($companyId);

        $currencyCode = $company?->default_currency_code ?: '';
        $precision = (int) ($company?->default_currency_precision ?? 2);
        $dateFormat = $company?->date_format ?: 'd/m/Y';
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');

        $today = now($timezone)->toDateString();

        // Optional date range filter
        $dateFrom = $request->filled('date_from') ? $request->get('date_from') : null;
        $dateTo = $request->filled('date_to') ? $request->get('date_to') : null;
        $hasRange = $dateFrom && $dateTo;

        $data = [
            'total_sales' => 0,
            'total_sales_count' => 0,
            'today_sales' => 0,
            'today_sales_count' => 0,
            'credit_sales' => 0,
            'paid_sales' => 0,
            'total_received' => 0,
            'total_sale_balance' => 0,
            'total_sale_return' => 0,
            'total_purchases' => 0,
            'total_purchases_count' => 0,
            'today_purchases' => 0,
            'today_purchases_count' => 0,
            'today_credit_purchases' => 0,
            'today_paid_purchases' => 0,
            'today_purchase_return' => 0,
            'credit_purchases' => 0,
            'paid_purchases' => 0,
            'total_paid_to_suppliers' => 0,
            'total_purchase_balance' => 0,
            'total_purchase_return' => 0,
            'total_expenses' => 0,
        ];

        // Sales — one conditional-aggregation pass over the filtered set
        // replaces the per-figure cloned sum/count queries.
        if ($this->tableExists('sales')) {
            $query = DB::table('sales')->whereNull('sales.deleted_at')->where('company_id', $companyId)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            BranchScope::constrain($query, 'branch_id', $request);
            if ($hasRange) {
                $query->whereBetween('sale_date', [$dateFrom, $dateTo]);
            }

            $selects = [
                'COALESCE(SUM(grand_total), 0) AS agg_total_sales',
                'COUNT(*) AS agg_total_sales_count',
                'COALESCE(SUM(CASE WHEN balance_due > 0 THEN balance_due END), 0) AS agg_credit_sales',
                'COALESCE(SUM(amount_paid), 0) AS agg_paid_sales',
                'COALESCE(SUM(balance_due), 0) AS agg_sale_balance',
            ];
            $bindings = [];
            if (! $hasRange) {
                // "Today" cards: literal today when no explicit range.
                $selects[] = 'COALESCE(SUM(CASE WHEN DATE(sale_date) = ? THEN grand_total END), 0) AS agg_today_sales';
                $selects[] = 'SUM(CASE WHEN DATE(sale_date) = ? THEN 1 ELSE 0 END) AS agg_today_sales_count';
                $selects[] = 'COALESCE(SUM(CASE WHEN DATE(sale_date) = ? THEN amount_paid END), 0) AS agg_today_paid';
                $selects[] = 'COALESCE(SUM(CASE WHEN DATE(sale_date) = ? THEN balance_due END), 0) AS agg_today_balance';
                $bindings = [$today, $today, $today, $today];
            }
            $row = $query->selectRaw(implode(', ', $selects), $bindings)->first();

            $data['total_sales'] = (float) ($row->agg_total_sales ?? 0);
            $data['total_sales_count'] = (int) ($row->agg_total_sales_count ?? 0);
            $data['credit_sales'] = (float) ($row->agg_credit_sales ?? 0);
            $data['paid_sales'] = (float) ($row->agg_paid_sales ?? 0);
            $data['total_received'] = $data['paid_sales'];
            $data['total_sale_balance'] = (float) ($row->agg_sale_balance ?? 0);

            // With a range the today-cards mirror the range totals (same as
            // the old duplicated whereBetween query).
            $data['today_sales'] = $hasRange ? $data['total_sales'] : (float) ($row->agg_today_sales ?? 0);
            $data['today_sales_count'] = $hasRange ? $data['total_sales_count'] : (int) ($row->agg_today_sales_count ?? 0);
            $data['today_paid_sales'] = $hasRange ? $data['paid_sales'] : (float) ($row->agg_today_paid ?? 0);
            $data['today_credit_sales'] = $hasRange ? $data['total_sale_balance'] : (float) ($row->agg_today_balance ?? 0);
        }

        // Sale returns — same collapse: total + same-day counterpart in one
        // pass. Without a return_date column or with a range, the today-card
        // just mirrors the total (identical to the old unfiltered clone).
        if ($this->tableExists('sales_returns')) {
            $hasReturnDate = $this->columnExists('sales_returns', 'return_date');
            $query = DB::table('sales_returns')
                ->where('company_id', $companyId)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            BranchScope::constrain($query, 'branch_id', $request);
            if ($hasRange && $hasReturnDate) {
                $query->whereBetween('return_date', [$dateFrom, $dateTo]);
            }

            $selects = ['COALESCE(SUM(return_total), 0) AS agg_total'];
            $bindings = [];
            if ($hasReturnDate && ! $hasRange) {
                $selects[] = 'COALESCE(SUM(CASE WHEN DATE(return_date) = ? THEN return_total END), 0) AS agg_today';
                $bindings = [$today];
            }
            $row = $query->selectRaw(implode(', ', $selects), $bindings)->first();

            $data['total_sale_return'] = (float) ($row->agg_total ?? 0);
            $data['today_sale_return'] = ($hasReturnDate && ! $hasRange)
                ? (float) ($row->agg_today ?? 0)
                : $data['total_sale_return'];
        }

        // Return-adjusted net — invoices stay gross by design (the ledger
        // nets via the return journal), so the KPIs net client-side of
        // the two existing figures.
        $data['net_sales'] = max(0, ($data['total_sales'] ?? 0) - ($data['total_sale_return'] ?? 0));
        $data['net_today_sales'] = max(0, ($data['today_sales'] ?? 0) - ($data['today_sale_return'] ?? 0));

        // Purchases — two queries total: the filtered id-list metrics
        // (join+group) plus the header columns, then the per-figure variants
        // are PHP-side slices of those same collections.
        if ($this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')) {
            $query = PurchaseOrder::query()
                ->where('company_id', $companyId)
                ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

            BranchScope::constrain($query, 'branch_id', $request);
            if ($hasRange) {
                $query->whereBetween('order_date', [$dateFrom, $dateTo]);
            }

            $metrics = PurchaseOrder::receivedMetricsForQuery($query);
            $orders = (clone $query)->get(['id', 'order_date', 'total_paid', 'balance_due']);
            $receivedOf = fn ($order) => (float) ($metrics->get($order->id)?->received_grand_total ?? 0);

            $data['total_purchases'] = (float) $metrics->sum('received_grand_total');
            $data['total_purchases_count'] = $orders->count();
            $data['credit_purchases'] = (float) $orders->where('balance_due', '>', 0)->sum($receivedOf);
            $data['paid_purchases'] = (float) $orders->sum('total_paid');
            $data['total_paid_to_suppliers'] = $data['paid_purchases'];
            $data['total_purchase_balance'] = (float) $orders->sum('balance_due');

            // "Today" cards: literal today unless a range is set (then the
            // range itself is the answer, same as the old duplicated query).
            $todayOrders = $hasRange
                ? $orders
                : $orders->filter(fn ($o) => $o->order_date && \Carbon\Carbon::parse($o->order_date)->toDateString() === $today)->values();
            $data['today_purchases'] = (float) $todayOrders->sum($receivedOf);
            $data['today_purchases_count'] = $todayOrders->count();
            $data['today_credit_purchases'] = (float) $todayOrders->where('balance_due', '>', 0)->sum($receivedOf);
            $data['today_paid_purchases'] = (float) $todayOrders->sum('total_paid');
        }

        // Purchase returns — mirrors the sales_returns block: total +
        // same-day counterpart in one conditional-aggregation pass.
        if ($this->tableExists('purchase_returns')) {
            $hasReturnDate = $this->columnExists('purchase_returns', 'return_date');
            $query = DB::table('purchase_returns')->where('company_id', $companyId);
            BranchScope::constrain($query, 'branch_id', $request);
            if ($hasRange && $hasReturnDate) {
                $query->whereBetween('return_date', [$dateFrom, $dateTo]);
            }

            $selects = ['COALESCE(SUM(grand_total), 0) AS agg_total'];
            $bindings = [];
            if ($hasReturnDate && ! $hasRange) {
                $selects[] = 'COALESCE(SUM(CASE WHEN DATE(return_date) = ? THEN grand_total END), 0) AS agg_today';
                $bindings = [$today];
            }
            $row = $query->selectRaw(implode(', ', $selects), $bindings)->first();

            $data['total_purchase_return'] = (float) ($row->agg_total ?? 0);
            $data['today_purchase_return'] = ($hasReturnDate && ! $hasRange)
                ? (float) ($row->agg_today ?? 0)
                : $data['total_purchase_return'];
        }

        // Expenses — paid portion only, consistent with the P&L's cash
        // basis: unpaid expenses are liabilities, not spend yet.
        if ($this->tableExists('expenses')) {
            $query = DB::table('expenses')->whereNull('expenses.deleted_at')->where('company_id', $companyId)
                ->whereIn('payment_status', ['PARTIALLY_PAID', 'PAID']);
            BranchScope::constrain($query, 'branch_id', $request);
            if ($hasRange && $this->columnExists('expenses', 'expense_date')) {
                $query->whereBetween('expense_date', [$dateFrom, $dateTo]);
            }
            $data['total_expenses'] = (float) $query->sum('amount_paid');
        }

        // Comparison window for the KPI deltas — "today" cards compare to
        // yesterday (company timezone); an explicit range compares to the
        // immediately-preceding window of equal length.
        $prevFrom = $prevTo = \Carbon\Carbon::parse($today)->subDay()->toDateString();
        if ($hasRange) {
            $rangeStart = \Carbon\Carbon::parse($dateFrom);
            $windowDays = $rangeStart->diffInDays(\Carbon\Carbon::parse($dateTo)) + 1;
            $prevTo = $rangeStart->copy()->subDay()->toDateString();
            $prevFrom = $rangeStart->copy()->subDays($windowDays)->toDateString();
        }
        $data['prev'] = $this->buildPreviousWindowStats($request, $companyId, $prevFrom, $prevTo);

        $prevNet = max(0, $data['prev']['sales'] - $data['prev']['sale_return']);
        $data['deltas'] = [
            'net_sales' => self::pctChange((float) ($data['net_today_sales'] ?? 0), $prevNet),
            'paid_sales' => self::pctChange((float) ($data['today_paid_sales'] ?? 0), $data['prev']['paid_sales']),
            'credit_sales' => self::pctChange((float) ($data['today_credit_sales'] ?? 0), $data['prev']['credit_sales']),
            'sale_return' => self::pctChange((float) ($data['today_sale_return'] ?? 0), $data['prev']['sale_return']),
            'purchases' => self::pctChange((float) ($data['today_purchases'] ?? 0), $data['prev']['purchases']),
            'paid_purchases' => self::pctChange((float) ($data['today_paid_purchases'] ?? 0), $data['prev']['paid_purchases']),
            'credit_purchases' => self::pctChange((float) ($data['today_credit_purchases'] ?? 0), $data['prev']['credit_purchases']),
            'purchase_return' => self::pctChange((float) ($data['today_purchase_return'] ?? 0), $data['prev']['purchase_return']),
        ];
        $data['prev_from'] = $prevFrom;
        $data['prev_to'] = $prevTo;

        $data['currency_code'] = $currencyCode;
        $data['currency_precision'] = $precision;
        $data['date_format'] = $dateFormat;
        $data['timezone'] = $timezone;
        $data['today'] = $today;
        $data['date_from'] = $dateFrom;
        $data['date_to'] = $dateTo;
        $data['has_range'] = $hasRange;

        return $data;
    }

    /**
     * The same card figures measured over the previous window [$from, $to] —
     * one narrow date-bounded pass per table, mirroring the filters the
     * main stats queries apply (live statuses, received-only purchases,
     * branch scope). A missing date column simply leaves the metric at 0,
     * which pctChange turns into a null delta rather than a fake number.
     */
    private function buildPreviousWindowStats(Request $request, int $companyId, string $from, string $to): array
    {
        $prev = [
            'sales' => 0.0, 'sales_count' => 0, 'paid_sales' => 0.0, 'credit_sales' => 0.0,
            'sale_return' => 0.0, 'purchases' => 0.0, 'purchases_count' => 0,
            'paid_purchases' => 0.0, 'credit_purchases' => 0.0, 'purchase_return' => 0.0,
        ];

        if ($this->tableExists('sales')) {
            $query = DB::table('sales')->whereNull('sales.deleted_at')
                ->where('company_id', $companyId)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->whereBetween('sale_date', [$from, $to]);
            BranchScope::constrain($query, 'branch_id', $request);
            $row = $query->selectRaw('
                COALESCE(SUM(grand_total), 0) AS g,
                COUNT(*) AS c,
                COALESCE(SUM(amount_paid), 0) AS p,
                COALESCE(SUM(balance_due), 0) AS b
            ')->first();
            $prev['sales'] = (float) ($row->g ?? 0);
            $prev['sales_count'] = (int) ($row->c ?? 0);
            $prev['paid_sales'] = (float) ($row->p ?? 0);
            $prev['credit_sales'] = (float) ($row->b ?? 0);
        }

        if ($this->tableExists('sales_returns') && $this->columnExists('sales_returns', 'return_date')) {
            $query = DB::table('sales_returns')
                ->where('company_id', $companyId)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->whereBetween('return_date', [$from, $to]);
            BranchScope::constrain($query, 'branch_id', $request);
            $prev['sale_return'] = (float) $query->sum('return_total');
        }

        if ($this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')) {
            $query = PurchaseOrder::query()
                ->where('company_id', $companyId)
                ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0))
                ->whereBetween('order_date', [$from, $to]);
            BranchScope::constrain($query, 'branch_id', $request);
            $metrics = PurchaseOrder::receivedMetricsForQuery($query);
            $orders = (clone $query)->get(['id', 'order_date', 'total_paid', 'balance_due']);
            $receivedOf = fn ($order) => (float) ($metrics->get($order->id)?->received_grand_total ?? 0);
            $prev['purchases'] = (float) $metrics->sum('received_grand_total');
            $prev['purchases_count'] = $orders->count();
            $prev['credit_purchases'] = (float) $orders->where('balance_due', '>', 0)->sum($receivedOf);
            $prev['paid_purchases'] = (float) $orders->sum('total_paid');
        }

        if ($this->tableExists('purchase_returns') && $this->columnExists('purchase_returns', 'return_date')) {
            $query = DB::table('purchase_returns')
                ->where('company_id', $companyId)
                ->whereBetween('return_date', [$from, $to]);
            BranchScope::constrain($query, 'branch_id', $request);
            $prev['purchase_return'] = (float) $query->sum('grand_total');
        }

        return $prev;
    }

    /**
     * Percent change vs the previous window. A zero baseline returns null —
     * "was 0, now 500" has no honest percentage, so the card hides the
     * delta instead of showing an invented one.
     */
    private static function pctChange(float $current, float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    private function tableExists(string $table): bool
    {
        return $this->tableCache[$table]
            ??= DB::connection()->getSchemaBuilder()->hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        return $this->tableExists($table)
            && ($this->columnCache[$table][$column]
                ??= DB::connection()->getSchemaBuilder()->hasColumn($table, $column));
    }

    /**
     * Monthly sales trend for the current month, grouped by branch.
     * Returns one series per branch (or a single "All Branches" series
     * when no branch breakdown is available).
     */
    public function monthlySalesTrend(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildMonthlySalesTrend($request)]);
    }

    private function buildMonthlySalesTrend(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);
        $branchId = BranchScope::resolvedBranchId($request);
        $company = $this->companyFor($companyId);
        $currencyCode = $company?->default_currency_code ?: '';
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');

        $now = now($timezone);
        $monthStart = $now->copy()->startOfMonth()->toDateString();
        $monthEnd = $now->copy()->endOfMonth()->toDateString();
        $daysInMonth = $now->daysInMonth;

        // Build day labels (1..N)
        $dayLabels = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dayLabels[] = (string) $d;
        }

        $series = [];

        if (!$this->tableExists('sales')) {
            return [
                'series' => [],
                'labels' => $dayLabels,
                'currency_code' => $currencyCode,
            ];
        }

        // Restricted users only see their assigned branches' series.
        $accessibleIds = BranchScope::accessibleIds();

        // Get all branches for this company
        $branches = Branch::where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($branchId !== null) {
            $branches = $branches->where('id', $branchId)->values();
        } elseif ($accessibleIds !== null) {
            $branches = $branches->whereIn('id', $accessibleIds)->values();
        }

        // Query sales grouped by branch + day
        $rowsQuery = DB::table('sales')->whereNull('sales.deleted_at')
            ->where('company_id', $companyId)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereBetween('sale_date', [$monthStart, $monthEnd])
            ->selectRaw('branch_id, DATE(sale_date) as sale_day, SUM(grand_total) as total')
            ->groupBy('branch_id', 'sale_day');

        if ($branchId !== null) {
            $branchId === 0
                ? $rowsQuery->whereNull('branch_id')
                : $rowsQuery->where('branch_id', $branchId);
        } elseif ($accessibleIds !== null) {
            $rowsQuery->whereIn('branch_id', $accessibleIds);
        }

        $rows = $rowsQuery->get();

        // Return-adjusted net per day — the chart plots actual takings,
        // not gross invoiced value.
        $returnsQuery = DB::table('sales_returns')
            ->where('company_id', $companyId)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereBetween('return_date', [$monthStart, $monthEnd])
            ->selectRaw('branch_id, DATE(return_date) as return_day, SUM(return_total) as total')
            ->groupBy('branch_id', 'return_day');
        if ($branchId !== null) {
            $branchId === 0
                ? $returnsQuery->whereNull('branch_id')
                : $returnsQuery->where('branch_id', $branchId);
        } elseif ($accessibleIds !== null) {
            $returnsQuery->whereIn('branch_id', $accessibleIds);
        }
        $returnsByBranch = [];
        foreach ($returnsQuery->get() as $row) {
            $returnsByBranch[$row->branch_id ?: 0][(int) date('j', strtotime($row->return_day))] = (float) $row->total;
        }

        // Group rows by branch_id
        $byBranch = [];
        foreach ($rows as $row) {
            $bid = $row->branch_id ?: 0;
            if (!isset($byBranch[$bid])) {
                $byBranch[$bid] = [];
            }
            $day = (int) date('j', strtotime($row->sale_day));
            $byBranch[$bid][$day] = (float) $row->total - ($returnsByBranch[$bid][$day] ?? 0);
        }

        // Color palette for branches
        $colors = ['#4f46e5', '#22c55e', '#f59e0b', '#ef4444', '#3b82f6', '#a855f7', '#14b8a6', '#ec4899', '#f97316', '#64748b'];

        if ($branches->isEmpty()) {
            // No branches (or the Head Office pseudo location, id 0) — a
            // single series carrying the company-level/unbranched totals.
            $dayData = [];
            $unbranched = $byBranch[0] ?? [];
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dayData[] = ['label' => (string) $d, 'value' => $unbranched[$d] ?? 0];
            }
            $series[] = [
                'name' => $branchId === 0 ? ($company?->name ?: 'Company') . ' (Head Office)' : 'All Branches',
                'color' => $colors[0],
                'currency' => $currencyCode,
                'data' => $dayData,
            ];
        } else {
            $colorIdx = 0;
            foreach ($branches as $branch) {
                $dayData = [];
                $branchData = $byBranch[$branch->id] ?? [];
                for ($d = 1; $d <= $daysInMonth; $d++) {
                    $dayData[] = ['label' => (string) $d, 'value' => $branchData[$d] ?? 0];
                }
                $series[] = [
                    'name' => $branch->name,
                    'color' => $colors[$colorIdx % count($colors)],
                    'currency' => $currencyCode,
                    'data' => $dayData,
                ];
                $colorIdx++;
            }

            // Also include unbranched sales (branch_id = null) if any exist
            if (isset($byBranch[0])) {
                $dayData = [];
                $unbranched = $byBranch[0];
                for ($d = 1; $d <= $daysInMonth; $d++) {
                    $dayData[] = ['label' => (string) $d, 'value' => $unbranched[$d] ?? 0];
                }
                $series[] = [
                    'name' => 'Unassigned',
                    'color' => $colors[$colorIdx % count($colors)],
                    'currency' => $currencyCode,
                    'data' => $dayData,
                ];
            }
        }

        return [
            'series' => $series,
            'labels' => $dayLabels,
            'currency_code' => $currencyCode,
            'month' => $now->format('F Y'),
        ];
    }

    /**
     * Stock reorder alerts — products whose on-hand quantity is at or below
     * their reorder level.
     */
    public function stockReorderAlerts(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildStockReorderAlerts($request)]);
    }

    private function buildStockReorderAlerts(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);
        $branchId = BranchScope::resolvedBranchId($request);

        if (!$this->tableExists('products') || !$this->tableExists('master_product_stocks')) {
            return [];
        }

        $accessibleIds = BranchScope::accessibleIds();
        $query = DB::table('products')->whereNull('products.deleted_at')
            ->leftJoin('master_product_stocks', function ($join) use ($branchId, $accessibleIds) {
                $join->on('products.id', '=', 'master_product_stocks.product_id');
                if ($branchId !== null) {
                    $branchId === 0
                        ? $join->whereNull('master_product_stocks.branch_id')
                        : $join->where('master_product_stocks.branch_id', $branchId);
                } elseif ($accessibleIds !== null) {
                    $join->whereIn('master_product_stocks.branch_id', $accessibleIds);
                } else {
                    $join->whereNull('master_product_stocks.branch_id');
                }
            })
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->where('products.company_id', $companyId)
            ->where('products.track_stock', true)
            ->where('products.is_active', true)
            ->whereNotNull('products.reorder_level')
            ->where('products.reorder_level', '>', 0)
            ->select(
                'products.id',
                'products.name',
                'products.sku',
                'products.reorder_level',
                'products.reorder_quantity',
                'products.unit_id',
                'product_categories.name as category_name',
                'product_brands.name as brand_name',
                DB::raw('COALESCE(SUM(master_product_stocks.quantity), 0) as on_hand')
            )
            ->groupBy('products.id', 'products.name', 'products.sku', 'products.reorder_level', 'products.reorder_quantity', 'products.unit_id', 'product_categories.name', 'product_brands.name')
            ->havingRaw('COALESCE(SUM(master_product_stocks.quantity), 0) <= MAX(products.reorder_level)')
            ->orderByRaw('CASE WHEN COALESCE(SUM(master_product_stocks.quantity), 0) <= 0 THEN 0 ELSE 1 END, (MAX(products.reorder_level) - COALESCE(SUM(master_product_stocks.quantity), 0)) DESC')
            ->limit(20)
            ->get();

        // Locations holding stock for each product — comma-joined "Branch"
        // column (same convention as the products listing).
        $stockLocationRows = DB::table('master_product_stocks')
            ->leftJoin('branches', 'branches.id', '=', 'master_product_stocks.branch_id')
            ->where('master_product_stocks.company_id', $companyId)
            ->whereIn('master_product_stocks.product_id', $query->pluck('id'))
            ->where('master_product_stocks.quantity', '>', 0)
            ->when($accessibleIds !== null, fn ($q) => $q->whereIn('master_product_stocks.branch_id', $accessibleIds))
            ->orderBy('branches.name')
            ->get(['master_product_stocks.product_id', 'master_product_stocks.branch_id', 'branches.name'])
            ->groupBy('product_id');

        $companyLabel = null;
        if ($stockLocationRows->flatten(1)->contains(fn ($r) => $r->branch_id === null)) {
            $companyLabel = ($this->companyFor($companyId)?->name ?: 'Company') . ' (Head Office)';
        }

        $data = $query->map(function ($row) use ($stockLocationRows, $companyLabel) {
            $locations = $stockLocationRows->get($row->id) ?? collect();
            $branchNames = $locations
                ->map(fn ($r) => $r->branch_id === null ? $companyLabel : $r->name)
                ->filter()
                ->unique()
                ->values()
                ->implode(', ');

            $onHand = (float) $row->on_hand;
            $reorder = (float) $row->reorder_level;
            $reorderQty = (float) ($row->reorder_quantity ?: 0);
            $shortfall = $onHand <= 0 ? $reorderQty : max(0, $reorder - $onHand);
            $suggestedOrder = max($reorderQty, $shortfall);
            $status = $onHand <= 0 ? 'out_of_stock' : 'low_stock';

            return [
                'id' => $row->id,
                'name' => $row->name,
                'sku' => $row->sku,
                'category' => $row->category_name,
                'brand' => $row->brand_name,
                'branch' => $branchNames,
                'branch_ids' => $locations->map(fn ($r) => $r->branch_id)->unique()->values(),
                'on_hand' => $onHand,
                'reorder_level' => $reorder,
                'reorder_quantity' => $reorderQty,
                'shortfall' => round($shortfall, 4),
                'suggested_order' => round($suggestedOrder, 4),
                'status' => $status,
            ];
        });

        return $data->all();
    }

    /**
     * Expiry alerts — product batches expiring within 30 days.
     */
    public function expiryAlerts(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildExpiryAlerts($request)]);
    }

    private function buildExpiryAlerts(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);
        $company = $this->companyFor($companyId);
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');

        $today = now($timezone)->toDateString();
        $threshold = now($timezone)->addDays(30)->toDateString();

        if (!$this->tableExists('product_batches')) {
            return [];
        }

        $query = ProductBatch::query()
            ->with(['product:id,name,sku,unit_id', 'branch:id,name'])
            ->where('company_id', $companyId)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '>=', $today)
            ->where('expiry_date', '<=', $threshold)
            ->where('current_quantity', '>', 0);

        BranchScope::constrain($query, 'branch_id', $request);

        $batches = $query->orderBy('expiry_date', 'asc')->limit(20)->get();

        $data = $batches->map(function ($batch) use ($today, $company) {
            $expiryDate = \Carbon\Carbon::parse($batch->expiry_date);
            $daysLeft = (int) now()->startOfDay()->diffInDays($expiryDate, false);

            return [
                'id' => $batch->id,
                'product_name' => $batch->product?->name ?? '—',
                'sku' => $batch->product?->sku ?? '—',
                'batch_number' => $batch->batch_number,
                'branch' => $batch->branch?->name ?? (($company?->name ?: 'Company') . ' (Head Office)'),
                'branch_id' => $batch->branch_id,
                'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                'current_quantity' => (float) $batch->current_quantity,
                'unit_cost' => (float) $batch->unit_cost,
                'days_left' => $daysLeft,
                'status' => $daysLeft <= 7 ? 'critical' : ($daysLeft <= 14 ? 'warning' : 'notice'),
            ];
        });

        return $data->all();
    }

    /**
     * Recent sales — latest 10 sales.
     */
    public function recentSales(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildRecentSales($request)]);
    }

    private function buildRecentSales(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);

        if (!$this->tableExists('sales')) {
            return [];
        }

        $headOfficeLabel = ($this->companyFor($companyId)?->name ?: 'Company') . ' (Head Office)';

        $query = DB::table('sales')->whereNull('sales.deleted_at')
            ->leftJoin('customers', 'sales.customer_id', '=', 'customers.id')
            ->leftJoin('branches', 'sales.branch_id', '=', 'branches.id')
            ->where('sales.company_id', $companyId)
            ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES);

        BranchScope::constrain($query, 'sales.branch_id', $request);

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->whereBetween('sales.sale_date', [$request->get('date_from'), $request->get('date_to')]);
        }

        $rows = $query->select(
                'sales.id',
                'sales.invoice_no',
                'sales.sale_date',
                'sales.branch_id',
                'sales.grand_total',
                'sales.amount_paid',
                'sales.balance_due',
                'sales.payment_status',
                'sales.status',
                'customers.name as customer_name',
                'branches.name as branch_name'
            )
            ->orderByDesc('sales.sale_date')
            ->orderByDesc('sales.id')
            ->limit(10)
            ->get();

        $data = $rows->map(function ($row) use ($headOfficeLabel) {
            return [
                'id' => $row->id,
                'invoice_no' => $row->invoice_no,
                'date' => $row->sale_date,
                'customer' => $row->customer_name ?? 'Walk-in Customer',
                'branch' => $row->branch_name ?? $headOfficeLabel,
                'branch_id' => $row->branch_id,
                'grand_total' => (float) $row->grand_total,
                'amount_paid' => (float) $row->amount_paid,
                'balance_due' => (float) $row->balance_due,
                'payment_status' => $row->payment_status,
                'status' => $row->status,
            ];
        });

        return $data->all();
    }

    /**
     * Recent purchases — latest 10 purchase orders.
     */
    public function recentPurchases(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildRecentPurchases($request)]);
    }

    private function buildRecentPurchases(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);

        if (!$this->tableExists('purchase_orders') || !$this->tableExists('purchase_order_items')) {
            return [];
        }

        $headOfficeLabel = ($this->companyFor($companyId)?->name ?: 'Company') . ' (Head Office)';

        $query = PurchaseOrder::query()
            ->with(['supplier:id,name', 'branch:id,name'])
            ->where('company_id', $companyId)
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        BranchScope::constrain($query, 'branch_id', $request);

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->whereBetween('order_date', [$request->get('date_from'), $request->get('date_to')]);
        }

        $rows = $query->orderByDesc('order_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        // One batched metrics query instead of receivedValueFor() per row.
        $metrics = PurchaseOrder::receivedMetricsForIds($rows->pluck('id')->all());

        $data = $rows->map(function ($row) use ($headOfficeLabel, $metrics) {
            return [
                'id' => $row->id,
                'po_number' => $row->po_number,
                'date' => $row->order_date,
                'supplier' => $row->supplier?->name ?? '—',
                'branch' => $row->branch?->name ?? $headOfficeLabel,
                'branch_id' => $row->branch_id,
                'grand_total' => (float) ($metrics->get($row->id)?->received_grand_total ?? 0),
                'total_paid' => (float) $row->total_paid,
                'balance_due' => (float) $row->balance_due,
                'payment_status' => $row->payment_status,
                'status' => $row->status,
            ];
        });

        return $data->all();
    }

    /**
     * Top 5 customers by sales revenue.
     */
    public function topCustomers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildTopCustomers($request)]);
    }

    private function buildTopCustomers(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);

        if (!$this->tableExists('sales')) {
            return [];
        }

        $query = DB::table('sales')->whereNull('sales.deleted_at')
            ->where('company_id', $companyId)
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);

        BranchScope::constrain($query, 'branch_id', $request);

        $rows = $query->select('customer_id', DB::raw('SUM(grand_total) as total'))
            ->groupBy('customer_id')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        // One lookup for all five names instead of a find() per row.
        $customers = Customer::whereIn('id', $rows->pluck('customer_id')->filter()->all())
            ->get(['id', 'name'])
            ->keyBy('id');

        $data = $rows->map(function ($row) use ($customers) {
            $name = 'Walk-in Customer';
            if ($row->customer_id) {
                $name = $customers->get($row->customer_id)?->name ?: 'Unknown Customer';
            }
            return [
                'label' => $name,
                'value' => (float) $row->total,
            ];
        });

        return $data->all();
    }

    /**
     * Top 5 suppliers by purchase spend.
     */
    public function topSuppliers(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->buildTopSuppliers($request)]);
    }

    private function buildTopSuppliers(Request $request): array
    {
        $companyId = BranchScope::applyContext($request);

        if (!$this->tableExists('purchase_orders') || !$this->tableExists('purchase_order_items')) {
            return [];
        }

        $query = PurchaseOrder::query()
            ->with('supplier:id,name')
            ->where('company_id', $companyId)
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        BranchScope::constrain($query, 'branch_id', $request);

        // Subquery keeps the PO filter in SQL — no id materialization in PHP.
        $rows = DB::table('purchase_order_items')
            ->whereIn('purchase_order_items.purchase_order_id', (clone $query)->select('purchase_orders.id'))
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->select(
                'purchase_orders.supplier_id',
                'suppliers.name as supplier_name',
                DB::raw('SUM(purchase_order_items.line_total * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total')
            )
            ->groupBy('purchase_orders.supplier_id', 'suppliers.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        $data = $rows->map(function ($row) {
            return [
                'label' => $row->supplier_name ?: 'Unknown Supplier',
                'value' => (float) $row->total,
            ];
        });

        return $data->all();
    }
}
