<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\Company;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchasePayment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class SupplierReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Supplier')],
            ['key' => 'code', 'label' => __('Code')],
            ['key' => 'type', 'label' => __('Type')],
            ['key' => 'contact_person', 'label' => __('Contact')],
            ['key' => 'phone', 'label' => __('Phone')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['label' => __('Status'), 'value' => fn ($row) => ! empty($row['is_active']) ? 'Active' : 'Inactive'],
            ['key' => 'lead_time_days', 'label' => __('Lead Time')],
            ['key' => 'total_pos', 'label' => 'POs'],
            ['key' => 'total_spend', 'label' => __('Spend'), 'format' => 'money'],
            ['key' => 'total_outstanding', 'label' => __('Outstanding'), 'format' => 'money'],
            ['key' => 'last_po_date', 'label' => __('Last PO'), 'format' => 'date'],
        ];
    }
    /**
     * Apply common filters to the suppliers query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('is_active')) {
            $query->where('suppliers.is_active', $request->boolean('is_active'));
        }
        if ($request->filled('type')) {
            $query->where('suppliers.type', $request->type);
        }
        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('suppliers.branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('suppliers.branch_id', $branchId);
            }
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('suppliers.name', 'like', "%{$search}%")
                  ->orWhere('suppliers.code', 'like', "%{$search}%");
            });
        }
        return $query;
    }

    /**
     * Build a purchase order query scoped to the given supplier IDs.
     */
    protected function purchaseOrdersForSuppliers(array $supplierIds, ?string $dateFrom = null, ?string $dateTo = null)
    {
        $query = PurchaseOrder::query()
            ->whereIn('supplier_id', $supplierIds)
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        if ($dateFrom) {
            $query->whereDate('order_date', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('order_date', '<=', $dateTo);
        }

        return $query;
    }

    protected function purchaseOrderAggregatesBySupplier(array $supplierIds, ?string $dateFrom = null, ?string $dateTo = null)
    {
        if (empty($supplierIds)) {
            return collect();
        }

        $poAggregates = $this->purchaseOrdersForSuppliers($supplierIds, $dateFrom, $dateTo)
            ->select('supplier_id')
            ->selectRaw('COUNT(*) as total_pos, MAX(order_date) as last_po_date')
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        // Subquery — PO ids never materialize into a PHP array / IN literal
        $poIds = $this->purchaseOrdersForSuppliers($supplierIds, $dateFrom, $dateTo)->select('purchase_orders.id');

        $receivedSpendBySupplier = DB::table('purchase_order_items')
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->select('purchase_orders.supplier_id')
            ->selectRaw('SUM(purchase_order_items.line_total * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_spend')
            ->groupBy('purchase_orders.supplier_id')
            ->get()
            ->keyBy('supplier_id');

        $paymentBySupplier = PurchaseOrder::receivedMetricsForIds($poIds)
            ->groupBy('supplier_id')
            ->map(fn ($rows) => (object) [
                'total_paid' => (float) $rows->sum('total_paid'),
                'total_outstanding' => (float) $rows->sum('received_balance_due'),
            ]);

        return $poAggregates->map(function ($row) use ($receivedSpendBySupplier, $paymentBySupplier) {
            $spend = (float) ($receivedSpendBySupplier->get($row->supplier_id)?->total_spend ?? 0);
            $payments = $paymentBySupplier->get($row->supplier_id);
            $row->total_spend = $spend;
            $row->total_paid = (float) ($payments->total_paid ?? 0);
            $row->total_outstanding = (float) ($payments->total_outstanding ?? 0);
            $row->avg_po_value = ((int) $row->total_pos) > 0 ? $spend / ((int) $row->total_pos) : 0;
            return $row;
        });
    }

    public function summary(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);

        $supTotals = (clone $query)->selectRaw("
            COUNT(*) as total_suppliers,
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_suppliers,
            SUM(CASE WHEN type = 'business' THEN 1 ELSE 0 END) as business_suppliers,
            SUM(CASE WHEN type = 'individual' THEN 1 ELSE 0 END) as individual_suppliers,
            COALESCE(AVG(lead_time_days), 0) as avg_lead_time_days,
            COALESCE(SUM(opening_balance), 0) as total_opening_balances
        ")->first();

        $newThisMonth = (clone $query)
            ->whereYear('suppliers.created_at', now()->year)
            ->whereMonth('suppliers.created_at', now()->month)
            ->count();

        // Procurement aggregates
        $supplierIds = (clone $query)->pluck('suppliers.id')->toArray();

        $poAggregates = $this->purchaseOrderAggregatesBySupplier($supplierIds, $request->get('date_from'), $request->get('date_to'));
        $totalPos = (int) $poAggregates->sum(fn ($row) => (int) ($row->total_pos ?? 0));
        $totalSpend = (float) $poAggregates->sum(fn ($row) => (float) ($row->total_spend ?? 0));
        $totalPaid = (float) $poAggregates->sum(fn ($row) => (float) ($row->total_paid ?? 0));
        $totalOutstanding = (float) $poAggregates->sum(fn ($row) => (float) ($row->total_outstanding ?? 0));

        return response()->json([
            'data' => [
                'total_suppliers' => (int) ($supTotals->total_suppliers ?? 0),
                'active_suppliers' => (int) ($supTotals->active_suppliers ?? 0),
                'business_suppliers' => (int) ($supTotals->business_suppliers ?? 0),
                'individual_suppliers' => (int) ($supTotals->individual_suppliers ?? 0),
                'new_suppliers_this_month' => $newThisMonth,
                'avg_lead_time_days' => round((float) ($supTotals->avg_lead_time_days ?? 0), 1),
                'total_opening_balances' => (float) ($supTotals->total_opening_balances ?? 0),
                'total_pos' => $totalPos,
                'total_spend' => $totalSpend,
                'total_paid' => $totalPaid,
                'total_outstanding' => $totalOutstanding,
                'avg_po_value' => $totalPos > 0 ? $totalSpend / $totalPos : 0,
            ],
        ]);
    }

    /**
     * Chart data: type distribution, top suppliers, spend trend, status.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);
        $supplierIds = (clone $query)->pluck('suppliers.id')->toArray();
        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier($supplierIds, $request->get('date_from'), $request->get('date_to'));

        $groupBy = $request->get('group_by', 'monthly');

        // Supplier type distribution (pie)
        $typeDist = (clone $query)
            ->select('type', DB::raw('COUNT(*) as count'))
            ->groupBy('type')
            ->get()
            ->map(fn ($row) => ['label' => ucfirst($row->type), 'value' => (int) $row->count]);

        // Active vs inactive (pie)
        $statusDist = collect([
            ['label' => __('Active'), 'value' => (clone $query)->where('is_active', true)->count()],
            ['label' => __('Inactive'), 'value' => (clone $query)->where('is_active', false)->count()],
        ])->filter(fn ($r) => $r['value'] > 0)->values();

        // Top 5 suppliers by spend (bar)
        $topBySpend = (clone $query)
            ->select('suppliers.id', 'suppliers.name')
            ->get()
            ->map(function ($supplier) use ($purchaseAggregates) {
                $totals = $purchaseAggregates->get($supplier->id);

                return [
                    'label' => $supplier->name ?: 'Unknown',
                    'value' => (float) ($totals->total_spend ?? 0),
                ];
            })
            ->filter(fn ($row) => $row['value'] > 0)
            ->sortByDesc('value')
            ->take(5)
            ->values();

        // Top 5 suppliers by outstanding (bar)
        $topByOutstanding = (clone $query)
            ->select('suppliers.id', 'suppliers.name')
            ->get()
            ->map(function ($supplier) use ($purchaseAggregates) {
                $totals = $purchaseAggregates->get($supplier->id);

                return [
                    'label' => $supplier->name ?: 'Unknown',
                    'value' => (float) ($totals->total_outstanding ?? 0),
                ];
            })
            ->filter(fn ($row) => $row['value'] > 0)
            ->sortByDesc('value')
            ->take(5)
            ->values();

        // Monthly spend trend (line)
        $trend = $this->buildTrend($request, $supplierIds, $groupBy);

        return response()->json([
            'data' => [
                'type_distribution' => $typeDist,
                'status_distribution' => $statusDist,
                'top_by_spend' => $topBySpend,
                'top_by_outstanding' => $topByOutstanding,
                'trend' => $trend,
            ],
        ]);
    }

    /**
     * Build spend trend series.
     */
    protected function buildTrend(Request $request, array $supplierIds, string $groupBy): array
    {
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$dateFrom) $dateFrom = now()->startOfYear()->toDateString();
        if (!$dateTo) $dateTo = now()->endOfYear()->toDateString();

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodSql = $sqlite ? "strftime('{$dateFormat}', purchase_orders.order_date)" : "DATE_FORMAT(purchase_orders.order_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $poIds = $supplierIds
            ? $this->purchaseOrdersForSuppliers($supplierIds, $dateFrom, $dateTo)->select('purchase_orders.id')
            : null;

        $trendData = collect();
        if ($poIds) {
            $trendData = DB::table('purchase_order_items')
                ->whereIn('purchase_order_items.purchase_order_id', $poIds)
                ->where('purchase_order_items.received_qty', '>', 0)
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->selectRaw("{$periodSql} as period")
                ->selectRaw('SUM(purchase_order_items.line_total * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total')
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period');
        }

        $data = [];
        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $data[] = ['label' => $label, 'value' => (float) ($trendData->get($period)?->total ?? 0)];
        }

        return [
            ['name' => 'Spend', 'color' => '#6366f1', 'data' => $data],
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
     * Top suppliers by spend.
     */
    public function topSuppliers(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);

        $suppliers = (clone $query)
            ->select('suppliers.id', 'suppliers.name', 'suppliers.code', 'suppliers.type', 'suppliers.lead_time_days')
            ->get();
        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier(
            $suppliers->pluck('id')->all(),
            $request->get('date_from'),
            $request->get('date_to')
        );

        $rows = $suppliers
            ->map(function ($supplier) use ($purchaseAggregates) {
                $totals = $purchaseAggregates->get($supplier->id);

                return [
                    'id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'supplier_code' => $supplier->code ?: '—',
                    'type' => $supplier->type,
                    'total_pos' => (int) ($totals->total_pos ?? 0),
                    'total_spend' => (float) ($totals->total_spend ?? 0),
                    'total_paid' => (float) ($totals->total_paid ?? 0),
                    'total_outstanding' => (float) ($totals->total_outstanding ?? 0),
                    'last_po_date' => $totals->last_po_date ?? null,
                    'lead_time_days' => (int) ($supplier->lead_time_days ?? 0),
                ];
            })
            ->sortByDesc('total_spend')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Suppliers by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);

        $suppliers = (clone $query)
            ->with('branch:id,name,code')
            ->get();
        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier(
            $suppliers->pluck('id')->all(),
            $request->get('date_from'),
            $request->get('date_to')
        );

        $rows = $suppliers
            ->groupBy(fn ($supplier) => $supplier->branch_id ?: 'null')
            ->map(function ($group, $branchKey) use ($purchaseAggregates) {
                $branch = $group->first()?->branch;

                return [
                    'id' => $branchKey === 'null' ? 'null' : $branchKey,
                    'branch_name' => $branch?->name ?: 'Unassigned',
                    'branch_code' => $branch?->code ?: '—',
                    'supplier_count' => $group->count(),
                    'total_spend' => (float) $group->sum(fn ($supplier) => (float) ($purchaseAggregates->get($supplier->id)?->total_spend ?? 0)),
                    'total_outstanding' => (float) $group->sum(fn ($supplier) => (float) ($purchaseAggregates->get($supplier->id)?->total_outstanding ?? 0)),
                ];
            })
            ->sortByDesc('total_spend')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Suppliers by type.
     */
    public function byType(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);

        $suppliers = (clone $query)->get();
        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier(
            $suppliers->pluck('id')->all(),
            $request->get('date_from'),
            $request->get('date_to')
        );

        $rows = $suppliers
            ->groupBy('type')
            ->values()
            ->map(function ($group, $idx) use ($purchaseAggregates) {
                $totalSpend = (float) $group->sum(fn ($supplier) => (float) ($purchaseAggregates->get($supplier->id)?->total_spend ?? 0));
                $totalOutstanding = (float) $group->sum(fn ($supplier) => (float) ($purchaseAggregates->get($supplier->id)?->total_outstanding ?? 0));
                $totalPos = (int) $group->sum(fn ($supplier) => (int) ($purchaseAggregates->get($supplier->id)?->total_pos ?? 0));

                return [
                    'id' => $idx,
                    'type' => $group->first()?->type,
                    'type_label' => ucfirst($group->first()?->type ?: 'unknown'),
                    'supplier_count' => $group->count(),
                    'total_spend' => $totalSpend,
                    'total_outstanding' => $totalOutstanding,
                    'avg_po_value' => $totalPos > 0 ? $totalSpend / $totalPos : 0,
                ];
            })
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Payment analysis — suppliers with outstanding payables.
     */
    public function paymentAnalysis(Request $request): JsonResponse
    {
        $query = Supplier::query();
        $query = $this->applyFilters($request, $query);

        $suppliers = (clone $query)
            ->select('suppliers.id', 'suppliers.name', 'suppliers.code', 'suppliers.opening_balance', 'suppliers.payment_terms')
            ->get();
        $supplierIdList = $suppliers->pluck('id')->all();
        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier(
            $supplierIdList,
            $request->get('date_from'),
            $request->get('date_to')
        );

        // One grouped query for last-payment + avg-payment-days stats —
        // replaces two queries per outstanding supplier
        $payStats = collect();
        if (!empty($supplierIdList)) {
            $statsQuery = PurchasePayment::query()
                ->join('purchase_orders', 'purchase_payments.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at')
                ->whereIn('purchase_orders.supplier_id', $supplierIdList);
            if ($request->filled('date_from')) {
                $statsQuery->whereDate('purchase_orders.order_date', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $statsQuery->whereDate('purchase_orders.order_date', '<=', $request->date_to);
            }
            $payStats = $statsQuery
                ->select('purchase_orders.supplier_id')
                ->selectRaw('MAX(purchase_payments.payment_date) as last_payment_date')
                ->selectRaw(DB::connection()->getDriverName() === 'sqlite'
                    ? 'AVG(julianday(purchase_payments.payment_date) - julianday(purchase_orders.order_date)) as avg_days'
                    : 'AVG(DATEDIFF(purchase_payments.payment_date, purchase_orders.order_date)) as avg_days')
                ->groupBy('purchase_orders.supplier_id')
                ->get()
                ->keyBy('supplier_id');
        }

        $rows = $suppliers
            ->map(function ($supplier, $idx) use ($request, $purchaseAggregates, $payStats) {
                $totals = $purchaseAggregates->get($supplier->id);
                $totalOutstanding = (float) ($totals->total_outstanding ?? 0);

                if ($totalOutstanding <= 0) {
                    return null;
                }

                $stats = $payStats->get($supplier->id);
                $lastPayment = $stats->last_payment_date ?? null;
                $avgPaymentDays = $stats ? round((float) ($stats->avg_days ?? 0), 1) : 0;

                return [
                    'id' => $supplier->id ?? ('null-' . $idx),
                    'supplier_name' => $supplier->name,
                    'supplier_code' => $supplier->code ?: '—',
                    'opening_balance' => (float) ($supplier->opening_balance ?? 0),
                    'total_outstanding' => $totalOutstanding,
                    'total_paid' => (float) ($totals->total_paid ?? 0),
                    'payment_terms' => $supplier->payment_terms ?: '—',
                    'last_payment_date' => $lastPayment,
                    'avg_payment_days' => $avgPaymentDays,
                ];
            })
            ->filter()
            ->sortByDesc('total_outstanding')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Full supplier list with aggregated PO data (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $filterRequest = $request->duplicate();
        $filterRequest->query->remove('search');

        $query = Supplier::query()->with('branch:id,name');
        $query = $this->applyFilters($filterRequest, $query);
        $suppliers = $query->orderBy('suppliers.name', 'asc')->get();

        $purchaseAggregates = $this->purchaseOrderAggregatesBySupplier(
            $suppliers->pluck('id')->all(),
            $request->get('date_from'),
            $request->get('date_to')
        );

        $rows = $suppliers->map(function ($supplier) use ($purchaseAggregates) {
            $totals = $purchaseAggregates->get($supplier->id);

            return [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
                'type' => $supplier->type,
                'contact_person' => $supplier->contact_person,
                'phone' => $supplier->phone,
                'branch' => $supplier->branch ? ['name' => $supplier->branch->name] : null,
                'is_active' => (bool) $supplier->is_active,
                'lead_time_days' => (int) ($supplier->lead_time_days ?? 0),
                'total_pos' => (int) ($totals->total_pos ?? 0),
                'total_spend' => (float) ($totals->total_spend ?? 0),
                'total_paid' => (float) ($totals->total_paid ?? 0),
                'total_outstanding' => (float) ($totals->total_outstanding ?? 0),
                'last_po_date' => $totals->last_po_date ?? null,
            ];
        });

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(function ($row) use ($search) {
                return str_contains(strtolower(implode(' ', array_filter([
                    $row['name'] ?? '',
                    $row['code'] ?? '',
                    $row['type'] ?? '',
                    $row['contact_person'] ?? '',
                    $row['phone'] ?? '',
                    data_get($row, 'branch.name', ''),
                    ! empty($row['is_active']) ? 'active' : 'inactive',
                ]))), $search);
            })->values();
        }

        $sortable = [
            'name' => fn ($row) => strtolower((string) ($row['name'] ?? '')),
            'type' => fn ($row) => strtolower((string) ($row['type'] ?? '')),
            'contact_person' => fn ($row) => strtolower((string) ($row['contact_person'] ?? '')),
            'phone' => fn ($row) => strtolower((string) ($row['phone'] ?? '')),
            'branch' => fn ($row) => strtolower((string) data_get($row, 'branch.name', '')),
            'is_active' => fn ($row) => ! empty($row['is_active']) ? 1 : 0,
            'lead_time_days' => fn ($row) => (int) ($row['lead_time_days'] ?? 0),
            'total_pos' => fn ($row) => (int) ($row['total_pos'] ?? 0),
            'total_spend' => fn ($row) => (float) ($row['total_spend'] ?? 0),
            'total_outstanding' => fn ($row) => (float) ($row['total_outstanding'] ?? 0),
            'last_po_date' => fn ($row) => (string) ($row['last_po_date'] ?? ''),
        ];
        $sortKey = isset($sortable[$request->input('sort')]) ? $request->input('sort') : 'name';
        $sortDir = strtolower((string) $request->input('dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $rows = $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $sortDir === 'desc')->values();

        if ($resp = $this->maybeExport($request, $rows, $this->detailExportColumns(), 'supplier-details', 'Supplier Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;
        $data = $rows->slice($offset, $perPage)->values();

        return response()->json([
            'data' => $data,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $total > 0 ? $offset + 1 : null,
            'to' => $total > 0 ? min($offset + $perPage, $total) : null,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    /**
     * Supplier detail: purchase orders, payments, and returns for a specific supplier.
     */
    public function transactions(Supplier $supplier): JsonResponse
    {
        $poList = PurchaseOrder::query()
            ->with(['branch:id,name', 'items.product:id,name,sku'])
            ->where('supplier_id', $supplier->id)
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0))
            ->select(['id', 'po_number', 'order_date', 'status', 'payment_status', 'grand_total', 'total_paid', 'balance_due', 'branch_id'])
            ->orderBy('order_date', 'desc')
            ->limit(200)
            ->get();

        // One grouped metrics query instead of two queries per PO
        $poMetrics = PurchaseOrder::receivedMetricsForIds($poList->pluck('id')->all());

        $purchaseOrders = $poList
            ->map(function ($po) use ($poMetrics) {
                $m = $poMetrics->get($po->id);
                $grandTotal = (float) ($m->received_grand_total ?? 0);
                $totalPaid = (float) $po->total_paid;

                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'order_date' => $po->order_date?->format('Y-m-d'),
                    'status' => $po->status,
                    'payment_status' => PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid),
                    'grand_total' => $grandTotal,
                    'total_paid' => $totalPaid,
                    'balance_due' => (float) ($m->received_balance_due ?? 0),
                    'branch' => $po->branch?->name,
                    'items_count' => $po->items?->count() ?? 0,
                ];
            });

        $payments = PurchasePayment::query()
            ->with(['purchaseOrder:id,po_number,supplier_id,branch_id', 'purchaseOrder.branch:id,name', 'creator:id,name'])
            ->whereHas('purchaseOrder', fn ($q) => $q->where('supplier_id', $supplier->id))
            ->select(['id', 'payment_no', 'purchase_order_id', 'payment_date', 'amount', 'payment_method', 'reference_no', 'created_by'])
            ->orderBy('payment_date', 'desc')
            ->limit(200)
            ->get()
            ->map(function ($payment) {
                return [
                    'id' => $payment->id,
                    'payment_no' => $payment->payment_no,
                    'po_number' => $payment->purchaseOrder?->po_number,
                    'payment_date' => $payment->payment_date?->format('Y-m-d'),
                    'amount' => (float) $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'reference_no' => $payment->reference_no,
                    'branch' => $payment->purchaseOrder?->branch?->name,
                    'created_by' => $payment->creator?->name,
                ];
            });

        $returns = collect();
        try {
            if (DB::getSchemaBuilder()->hasTable('purchase_returns')) {
                $returnsQuery = DB::table('purchase_returns')
                    ->where('company_id', $supplier->company_id)
                    ->where('supplier_id', $supplier->id);
                BranchScope::constrain($returnsQuery, 'branch_id');
                $returns = $returnsQuery
                    ->orderBy('return_date', 'desc')
                    ->limit(200)
                    ->get();
            }
        } catch (\Throwable $e) {
            // purchase_returns table not available — skip returns.
        }

        $summary = [
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'code' => $supplier->code,
                'phone' => $supplier->phone,
                'email' => $supplier->email,
                'type' => $supplier->type,
                'opening_balance' => (float) ($supplier->opening_balance ?? 0),
            ],
            'totals' => [
                'total_pos' => $purchaseOrders->count(),
                'total_spend' => $purchaseOrders->sum('grand_total'),
                'total_paid' => $purchaseOrders->sum('total_paid'),
                'total_outstanding' => $purchaseOrders->sum('balance_due'),
                'total_payments' => $payments->count(),
                'total_payment_amount' => $payments->sum('amount'),
                'total_returns' => $returns->count(),
                'total_return_amount' => $returns->sum('grand_total'),
            ],
        ];

        return response()->json([
            'data' => [
                'summary' => $summary,
                'purchase_orders' => $purchaseOrders,
                'payments' => $payments,
                'returns' => $returns,
            ],
        ]);
    }

    /**
     * Build chronological ledger entries (debit = purchases, credit = payments/returns)
     * with a running balance for a single supplier's control account.
     */
    protected function buildLedgerData(Supplier $supplier, ?string $dateFrom, ?string $dateTo, ?string $branchId = null): array
    {
        if ($branchId !== null && $branchId !== '' && (int) $branchId === 0) {
            BranchScope::assertCanViewCompanyLevel();
        } else {
            BranchScope::assertCanAccess($branchId);
        }

        // Purchases (debit entries)
        $poQuery = PurchaseOrder::query()
            ->with('branch:id,name')
            ->where('supplier_id', $supplier->id)
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));
        if ($dateFrom) $poQuery->whereDate('order_date', '>=', $dateFrom);
        if ($dateTo) $poQuery->whereDate('order_date', '<=', $dateTo);
        if ($branchId !== null && $branchId !== '') {
            (int) $branchId === 0
                ? $poQuery->whereNull('branch_id')
                : $poQuery->where('branch_id', $branchId);
        }

        $totalPoCount = (clone $poQuery)->count();
        $poMetrics = PurchaseOrder::receivedMetricsForIds((clone $poQuery)->select('purchase_orders.id'));
        $totalPoAmount = (float) $poMetrics->sum('received_grand_total');

        $poEntries = $poQuery->select(['id', 'po_number', 'order_date', 'branch_id'])
            ->get()
            ->map(function ($po) use ($supplier, $poMetrics) {
                $metrics = $poMetrics->get($po->id);
                $receivedValue = (float) ($metrics->received_grand_total ?? 0);
                $paymentStatus = $metrics->payment_status ?? 'UNPAID';
                return [
                    'date' => $po->order_date?->format('Y-m-d'),
                    'sort' => $po->order_date?->format('Y-m-d') . ' 1',
                    'reference' => $po->po_number,
                    'for_account' => $supplier->name,
                    'type' => 'Purchase',
                    'location' => $po->branch?->name,
                    'payment_status' => $paymentStatus === 'PAID' ? 'Paid' : ($paymentStatus === 'PARTIALLY_PAID' ? 'Partial' : 'Due'),
                    'description' => 'PURCHASES',
                    'debit' => $receivedValue,
                    'credit' => 0.0,
                    'payment_method' => null,
                    'others' => null,
                ];
            });

        // Payments (credit entries)
        $paymentsQuery = PurchasePayment::query()->with('purchaseOrder:id,branch_id')->with('purchaseOrder.branch:id,name')
            ->whereHas('purchaseOrder', function ($q) use ($supplier, $branchId) {
                $q->where('supplier_id', $supplier->id);
                if ($branchId !== null && $branchId !== '') {
                    (int) $branchId === 0
                        ? $q->whereNull('branch_id')
                        : $q->where('branch_id', $branchId);
                }
            });
        if ($dateFrom) $paymentsQuery->whereDate('payment_date', '>=', $dateFrom);
        if ($dateTo) $paymentsQuery->whereDate('payment_date', '<=', $dateTo);

        $totalPaymentsAmount = (float) (clone $paymentsQuery)->sum('amount');

        $paymentEntries = $paymentsQuery->select(['id', 'payment_no', 'payment_date', 'amount', 'payment_method', 'reference_no', 'purchase_order_id'])
            ->get()
            ->map(function ($payment) {
                return [
                    'date' => $payment->payment_date?->format('Y-m-d'),
                    'sort' => $payment->payment_date?->format('Y-m-d') . ' 2',
                    'reference' => $payment->payment_no,
                    'for_account' => str_replace('_', ' ', strtoupper($payment->payment_method ?? '')),
                    'type' => 'Payment',
                    'location' => $payment->purchaseOrder?->branch?->name,
                    'payment_status' => null,
                    'description' => 'PAYMENT FOR ACCOUNT',
                    'debit' => 0.0,
                    'credit' => (float) $payment->amount,
                    'payment_method' => str_replace('_', ' ', ucwords(strtolower($payment->payment_method ?? ''))),
                    'others' => $payment->reference_no,
                ];
            });

        // Returns (credit entries) — only if the table exists
        $returnEntries = collect();
        $totalReturnAmount = 0.0;
        try {
            if (DB::getSchemaBuilder()->hasTable('purchase_returns')) {
                $returnsQuery = DB::table('purchase_returns')
                    ->where('company_id', $supplier->company_id)
                    ->where('supplier_id', $supplier->id);
                if ($dateFrom) $returnsQuery->whereDate('return_date', '>=', $dateFrom);
                if ($dateTo) $returnsQuery->whereDate('return_date', '<=', $dateTo);
                BranchScope::constrain($returnsQuery, 'branch_id', $branchId);

                $totalReturnAmount = (float) (clone $returnsQuery)->sum('grand_total');

                $returnEntries = $returnsQuery->get()->map(function ($ret) use ($supplier) {
                    return [
                        'date' => $ret->return_date ?? null,
                        'sort' => ($ret->return_date ?? '') . ' 3',
                        'reference' => $ret->return_no ?? ('RET-' . $ret->id),
                        'for_account' => $supplier->name,
                        'type' => 'Purchase Return',
                        'location' => null,
                        'payment_status' => null,
                        'description' => 'PURCHASE RETURN',
                        'debit' => 0.0,
                        'credit' => (float) ($ret->grand_total ?? 0),
                        'payment_method' => null,
                        'others' => null,
                    ];
                });
            }
        } catch (\Throwable $e) {
            // purchase_returns table not available — skip returns.
        }

        $entries = collect()
            ->concat($poEntries)
            ->concat($paymentEntries)
            ->concat($returnEntries)
            ->sortBy('sort')
            ->values();

        $openingBalance = (float) ($supplier->opening_balance ?? 0);
        $runningBalance = $openingBalance;
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        $rows = $entries->map(function ($entry) use (&$runningBalance, &$totalDebit, &$totalCredit) {
            $runningBalance += $entry['debit'] - $entry['credit'];
            $totalDebit += $entry['debit'];
            $totalCredit += $entry['credit'];

            return [
                'date' => $entry['date'],
                'reference' => $entry['reference'],
                'for_account' => $entry['for_account'],
                'type' => $entry['type'],
                'location' => $entry['location'],
                'payment_status' => $entry['payment_status'],
                'description' => $entry['description'],
                'debit' => $entry['debit'],
                'credit' => $entry['credit'],
                'balance' => $runningBalance,
                'payment_method' => $entry['payment_method'],
                'others' => $entry['others'],
            ];
        })->values();

        // Balance due mirrors the closing running balance (a positive balance = amount owed to the supplier).
        $balanceDue = max(0, $runningBalance);
        $advanceBalance = $runningBalance < 0 ? abs($runningBalance) : 0;

        return [
            'supplier' => $supplier,
            'opening_balance' => $openingBalance,
            'closing_balance' => $runningBalance,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'total_po_count' => $totalPoCount,
            'total_po_amount' => $totalPoAmount,
            'total_paid_amount' => $totalPaymentsAmount,
            'advance_balance' => $advanceBalance,
            'balance_due' => $balanceDue,
            'entries' => $rows,
        ];
    }

    /**
     * JSON ledger data for on-screen preview.
     */
    public function ledger(Request $request, Supplier $supplier): JsonResponse
    {
        $data = $this->buildLedgerData($supplier, $request->get('date_from'), $request->get('date_to'), $request->get('branch_id'));
        $company = Company::find($supplier->company_id);

        return response()->json([
            'data' => [
                'company' => [
                    'name' => $company?->name,
                    'registration_number' => $company?->registration_number,
                    'email' => $company?->email,
                    'phone' => $company?->phone,
                    'logo_path' => $company?->logo_path,
                    'address' => $company?->address,
                    'city' => $company?->city,
                    'state' => $company?->state,
                    'country' => $company?->country,
                ],
                'supplier' => [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'code' => $supplier->code,
                    'email' => $supplier->email,
                    'phone' => $supplier->phone,
                    'address' => $supplier->address,
                    'city' => $supplier->city,
                    'state' => $supplier->state,
                    'country' => $supplier->country,
                ],
                'date_from' => $request->get('date_from'),
                'date_to' => $request->get('date_to'),
                'opening_balance' => $data['opening_balance'],
                'closing_balance' => $data['closing_balance'],
                'total_debit' => $data['total_debit'],
                'total_credit' => $data['total_credit'],
                'total_po_count' => $data['total_po_count'],
                'total_po_amount' => $data['total_po_amount'],
                'total_paid_amount' => $data['total_paid_amount'],
                'advance_balance' => $data['advance_balance'],
                'balance_due' => $data['balance_due'],
                'entries' => $data['entries'],
            ],
        ]);
    }

    /**
     * Printable PDF version of the supplier ledger.
     */
    public function ledgerPdf(Request $request, Supplier $supplier)
    {
        $data = $this->buildLedgerData($supplier, $request->get('date_from'), $request->get('date_to'), $request->get('branch_id'));
        $company = Company::find($supplier->company_id);

        $pdf = Pdf::loadView('reports.supplier-ledger', [
            'company' => $company,
            'supplier' => $supplier,
            'dateFrom' => $request->get('date_from'),
            'dateTo' => $request->get('date_to'),
            'openingBalance' => $data['opening_balance'],
            'closingBalance' => $data['closing_balance'],
            'totalDebit' => $data['total_debit'],
            'totalCredit' => $data['total_credit'],
            'totalPoAmount' => $data['total_po_amount'],
            'totalPaidAmount' => $data['total_paid_amount'],
            'advanceBalance' => $data['advance_balance'],
            'balanceDue' => $data['balance_due'],
            'entries' => $data['entries'],
            'currencyCode' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
        ])->setPaper('a4', 'portrait');

        return $pdf->stream("supplier-ledger-{$supplier->code}.pdf");
    }
}
