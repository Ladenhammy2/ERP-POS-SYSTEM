<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PurchasePaymentReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'payment_no', 'label' => __('Payment No')],
            ['key' => 'payment_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'purchase_order.po_number', 'label' => __('PO Number')],
            ['key' => 'purchase_order.supplier.name', 'label' => __('Supplier')],
            ['key' => 'amount', 'label' => __('Amount'), 'format' => 'money'],
            ['key' => 'payment_method', 'label' => __('Method')],
            ['key' => 'reference_no', 'label' => __('Reference')],
            ['key' => 'creator.name', 'label' => __('Recorded By')],
        ];
    }
    /**
     * Apply common filters to the purchase_payments query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('date_from')) {
            $query->where('purchase_payments.payment_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('purchase_payments.payment_date', '<=', $request->date_to);
        }
        if ($request->filled('payment_method')) {
            $query->where('purchase_payments.payment_method', $request->payment_method);
        }
        if ($request->filled('branch_id') || $request->filled('supplier_id') || $request->filled('buyer_id')) {
            $query->join('purchase_orders', 'purchase_payments.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at');
            if ($request->filled('branch_id')) {
                    BranchScope::assertCanAccess((int) $request->branch_id);
                $query->where('purchase_orders.branch_id', $request->branch_id);
            }
            if ($request->filled('supplier_id')) {
                $query->where('purchase_orders.supplier_id', $request->supplier_id);
            }
            if ($request->filled('buyer_id')) {
                $query->where('purchase_orders.created_by', $request->buyer_id);
            }
        }
        return $query;
    }

    protected function purchaseOrdersQuery(Request $request)
    {
        $query = PurchaseOrder::query()
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('branch_id', $request->branch_id); }
        if ($request->filled('supplier_id')) $query->where('supplier_id', $request->supplier_id);
        if ($request->filled('buyer_id')) $query->where('created_by', $request->buyer_id);

        return $query;
    }

    /**
     * KPI summary — paid amounts and outstanding payables.
     */
    public function summary(Request $request): JsonResponse
    {
        $payQuery = PurchasePayment::query();
        $payQuery = $this->applyFilters($request, $payQuery);

        $payTotals = (clone $payQuery)->selectRaw("
            COUNT(*) as total_payments,
            SUM(amount) as total_paid,
            AVG(amount) as avg_payment_value
        ")->first();

        $thisMonth = (clone $payQuery)
            ->whereYear('purchase_payments.payment_date', now()->year)
            ->whereMonth('purchase_payments.payment_date', now()->month)
            ->sum('amount');

        $poQuery = $this->purchaseOrdersQuery($request);
        $poMetrics = PurchaseOrder::receivedMetricsForQuery($poQuery);

        $totalOrdered = (float) $poMetrics->sum('received_grand_total');
        $totalOutstanding = (float) $poMetrics->sum('received_balance_due');
        $fullyPaidCount = $poMetrics->where('payment_status', 'PAID')->count();
        $partiallyPaidCount = $poMetrics->where('payment_status', 'PARTIALLY_PAID')->count();
        $unpaidCount = $poMetrics->where('payment_status', 'UNPAID')->count();

        return response()->json([
            'data' => [
                'total_payments' => (int) ($payTotals->total_payments ?? 0),
                'total_paid' => (float) ($payTotals->total_paid ?? 0),
                'avg_payment_value' => (float) ($payTotals->avg_payment_value ?? 0),
                'total_this_month' => (float) $thisMonth,
                'total_pos' => $poMetrics->count(),
                'total_ordered' => $totalOrdered,
                'total_paid_po' => (float) $poMetrics->sum('total_paid'),
                'total_outstanding' => $totalOutstanding,
                'fully_paid_count' => $fullyPaidCount,
                'partially_paid_count' => $partiallyPaidCount,
                'unpaid_count' => $unpaidCount,
            ],
        ]);
    }

    /**
     * Chart data: payment trend, method distribution, aging, top suppliers.
     */
    public function charts(Request $request): JsonResponse
    {
        $groupBy = $request->get('group_by', 'monthly');
        $trend = $this->buildTrend($request, $groupBy);

        $payQuery = PurchasePayment::query();
        $payQuery = $this->applyFilters($request, $payQuery);

        // Payment method distribution (pie)
        $methodDist = (clone $payQuery)
            ->select('payment_method', DB::raw('COUNT(*) as count'), DB::raw('SUM(amount) as total'))
            ->groupBy('payment_method')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => ucwords(str_replace('_', ' ', $row->payment_method)),
                'value' => (float) $row->total,
            ]);

        $today = now()->startOfDay();
        $poRows = $this->purchaseOrdersQuery($request)
            ->with('supplier:id,name')
            ->get(['id', 'supplier_id', 'order_date']);
        $poMetrics = PurchaseOrder::receivedMetricsForIds($poRows->pluck('id')->all());

        $agingBuckets = ['0-30' => 0, '31-60' => 0, '61-90' => 0, '90+' => 0];
        $poRows->each(function ($po) use (&$agingBuckets, $poMetrics, $today) {
            $amount = (float) ($poMetrics->get($po->id)?->received_balance_due ?? 0);
            if ($amount <= 0) {
                return;
            }

            $days = $po->order_date ? $po->order_date->startOfDay()->diffInDays($today) : 0;
            if ($days <= 30) $agingBuckets['0-30'] += $amount;
            elseif ($days <= 60) $agingBuckets['31-60'] += $amount;
            elseif ($days <= 90) $agingBuckets['61-90'] += $amount;
            else $agingBuckets['90+'] += $amount;
        });

        $agingChart = collect($agingBuckets)->map(fn ($value, $label) => ['label' => $label . ' days', 'value' => $value])->values();

        $topSuppliers = $poRows
            ->groupBy('supplier_id')
            ->map(function ($rows) use ($poMetrics) {
                return [
                    'label' => $rows->first()?->supplier?->name ?: 'Unknown Supplier',
                    'value' => (float) $rows->sum(fn ($row) => (float) ($poMetrics->get($row->id)?->received_balance_due ?? 0)),
                ];
            })
            ->filter(fn ($row) => $row['value'] > 0)
            ->sortByDesc('value')
            ->take(5)
            ->values();

        return response()->json([
            'data' => [
                'trend' => $trend,
                'method_distribution' => $methodDist,
                'aging' => $agingChart,
                'top_suppliers' => $topSuppliers,
            ],
        ]);
    }

    /**
     * Build payment trend series.
     */
    protected function buildTrend(Request $request, string $groupBy): array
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
        $periodSql = fn (string $column) => $sqlite
            ? "strftime('{$dateFormat}', {$column})"
            : "DATE_FORMAT({$column}, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $query = PurchasePayment::query();
        $query = $this->applyFilters($request, $query);

        $trendData = (clone $query)
            ->selectRaw("{$periodSql('purchase_payments.payment_date')} as period")
            ->selectRaw('SUM(amount) as total')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $data = [];
        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $data[] = ['label' => $label, 'value' => (float) ($trendData->get($period)?->total ?? 0)];
        }

        return [
            ['name' => 'Paid', 'color' => '#22c55e', 'data' => $data],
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
     * Payments by supplier.
     */
    public function bySupplier(Request $request): JsonResponse
    {
        $query = PurchasePayment::query()->join('purchase_orders', 'purchase_payments.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->select('purchase_orders.supplier_id',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(purchase_payments.amount) as total_paid'),
                DB::raw('MAX(purchase_payments.payment_date) as last_payment_date')
            )
            ->groupBy('purchase_orders.supplier_id')
            ->orderByDesc('total_paid')
            ->get()
            ->map(function ($row, $idx) {
                $supplier = Supplier::find($row->supplier_id);
                return [
                    'id' => $row->supplier_id ?? ('null-' . $idx),
                    'supplier_name' => $supplier?->name ?: 'Unknown Supplier',
                    'supplier_code' => $supplier?->code ?: '—',
                    'payment_count' => (int) $row->payment_count,
                    'total_paid' => (float) $row->total_paid,
                    'last_payment_date' => $row->last_payment_date,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Payments by payment method.
     */
    public function byPaymentMethod(Request $request): JsonResponse
    {
        $query = PurchasePayment::query();
        $query = $this->applyFilters($request, $query);

        $totalAll = (clone $query)->sum('amount');

        $rows = (clone $query)
            ->select('payment_method',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(amount) as total_amount')
            )
            ->groupBy('payment_method')
            ->orderByDesc('total_amount')
            ->get()
            ->map(function ($row, $idx) use ($totalAll) {
                $pct = $totalAll > 0 ? ((float) $row->total_amount / $totalAll) * 100 : 0;
                return [
                    'id' => $idx,
                    'payment_method' => $row->payment_method,
                    'payment_method_label' => ucwords(str_replace('_', ' ', $row->payment_method)),
                    'payment_count' => (int) $row->payment_count,
                    'total_amount' => (float) $row->total_amount,
                    'percentage' => round($pct, 2),
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Payments by buyer (created_by on PO).
     */
    public function byBuyer(Request $request): JsonResponse
    {
        $query = PurchasePayment::query()->join('purchase_orders', 'purchase_payments.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->select('purchase_orders.created_by',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(purchase_payments.amount) as total_paid')
            )
            ->groupBy('purchase_orders.created_by')
            ->orderByDesc('total_paid')
            ->get()
            ->map(function ($row, $idx) {
                $user = User::find($row->created_by);
                return [
                    'id' => $row->created_by ?? ('null-' . $idx),
                    'buyer_name' => $user?->name ?: 'Unassigned',
                    'payment_count' => (int) $row->payment_count,
                    'total_paid' => (float) $row->total_paid,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Payments by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = PurchasePayment::query()->join('purchase_orders', 'purchase_payments.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('branches', 'purchase_orders.branch_id', '=', 'branches.id', 'left')
            ->select('purchase_orders.branch_id',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(purchase_payments.amount) as total_paid')
            )
            ->groupBy('purchase_orders.branch_id')
            ->orderByDesc('total_paid')
            ->get()
            ->map(function ($row, $idx) {
                $branch = \App\Models\Branch::find($row->branch_id);
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $branch?->name ?: 'Unassigned',
                    'branch_code' => $branch?->code ?: '—',
                    'payment_count' => (int) $row->payment_count,
                    'total_paid' => (float) $row->total_paid,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Outstanding payables with aging.
     */
    public function outstanding(Request $request): JsonResponse
    {
        $today = now()->startOfDay();
        $rows = $this->purchaseOrdersQuery($request)
            ->with(['supplier:id,name,code', 'branch:id,name', 'creator:id,name'])
            ->orderBy('order_date', 'asc')
            ->get()
            ->map(function ($po) use ($today) {
                $grandTotal = PurchaseOrder::receivedValueFor($po->id);
                $balanceDue = PurchaseOrder::receivedBalanceDueFor($po->id);
                if ($balanceDue <= 0) {
                    return null;
                }

                $days = $po->order_date ? $po->order_date->startOfDay()->diffInDays($today) : 0;
                $bucket = $days <= 30 ? '0-30' : ($days <= 60 ? '31-60' : ($days <= 90 ? '61-90' : '90+'));

                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'order_date' => $po->order_date?->toDateString(),
                    'supplier' => $po->supplier?->only(['id', 'name', 'code']),
                    'branch' => $po->branch?->only(['id', 'name']),
                    'creator' => $po->creator?->only(['id', 'name']),
                    'created_at' => $po->created_at?->toDateTimeString(),
                    'grand_total' => $grandTotal,
                    'total_paid' => (float) $po->total_paid,
                    'balance_due' => $balanceDue,
                    'payment_status' => PurchaseOrder::paymentStatusFor($grandTotal, (float) $po->total_paid),
                    'days_outstanding' => $days,
                    'aging_bucket' => $bucket,
                ];
            })
            ->filter()
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Full payment transaction detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = PurchasePayment::query()
            ->with([
                'purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name',
                'goodsReceivedNote:id,grn_number',
                'creator:id,name',
            ]);
        $query = $this->applyFilters($request, $query);

        $this->applySort($query, $request, [
            'payment_no' => 'purchase_payments.payment_no',
            'payment_date' => 'purchase_payments.payment_date',
            'amount' => 'purchase_payments.amount',
            'payment_method' => 'purchase_payments.payment_method',
            'reference_no' => 'purchase_payments.reference_no',
            'created_at' => 'purchase_payments.created_at',
        ], 'purchase_payments.payment_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'purchase-payment-transactions', 'Purchase Payment Transactions')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $payments = $query->paginate($perPage);

        return response()->json($payments);
    }
}
