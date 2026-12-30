<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\Sale;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class SalePaymentReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'payment_no', 'label' => __('Payment No')],
            ['key' => 'payment_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'sale.invoice_no', 'label' => __('Invoice')],
            ['key' => 'sale.customer.name', 'label' => __('Customer')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'amount', 'label' => __('Amount'), 'format' => 'money'],
            ['key' => 'payment_method', 'label' => __('Method')],
            ['key' => 'reference_no', 'label' => __('Reference')],
            ['key' => 'creator.name', 'label' => __('Recorded By')],
            ['key' => 'collector.name', 'label' => __('Collected By')],
        ];
    }
    /**
     * Apply common filters to the sale_payments query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('date_from')) {
            $query->where('sale_payments.payment_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('sale_payments.payment_date', '<=', $request->date_to);
        }
        if ($request->filled('payment_method')) {
            $query->where('sale_payments.payment_method', $request->payment_method);
        }
        if ($request->filled('collected_by')) {
            $query->where('sale_payments.collected_by', $request->collected_by);
        }
        if ($request->filled('branch_id')) {
                BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('sale_payments.branch_id', $request->branch_id);
        }
        if ($request->filled('customer_id') || $request->filled('sales_person_id')) {
            $query->join('sales', 'sale_payments.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
            if ($request->filled('customer_id')) {
                $query->where('sales.customer_id', $request->customer_id);
            }
            if ($request->filled('sales_person_id')) {
                $query->where('sales.sales_person_id', $request->sales_person_id);
            }
        }
        return $query;
    }

    /**
     * KPI summary — collected amounts and outstanding receivables.
     */
    public function summary(Request $request): JsonResponse
    {
        // Payment-level totals
        $payQuery = SalePayment::query();
        $payQuery = $this->applyFilters($request, $payQuery);

        $payTotals = (clone $payQuery)->selectRaw("
            COUNT(*) as total_payments,
            SUM(amount) as total_collected,
            AVG(amount) as avg_payment_value
        ")->first();

        $thisMonth = (clone $payQuery)
            ->whereYear('sale_payments.payment_date', now()->year)
            ->whereMonth('sale_payments.payment_date', now()->month)
            ->sum('amount');

        // Invoice-level receivables from sales
        $saleQuery = Sale::query()->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $saleQuery->where('branch_id', $request->branch_id); }
        if ($request->filled('customer_id')) $saleQuery->where('customer_id', $request->customer_id);
        if ($request->filled('sales_person_id')) $saleQuery->where('sales_person_id', $request->sales_person_id);

        $saleTotals = (clone $saleQuery)->selectRaw("
            COUNT(*) as total_invoices,
            SUM(grand_total) as total_invoiced,
            SUM(amount_paid) as total_received,
            SUM(balance_due) as total_outstanding,
            SUM(CASE WHEN payment_status = 'PAID' THEN 1 ELSE 0 END) as fully_paid_count,
            SUM(CASE WHEN payment_status = 'PARTIALLY_PAID' THEN 1 ELSE 0 END) as partially_paid_count,
            SUM(CASE WHEN payment_status = 'UNPAID' THEN 1 ELSE 0 END) as unpaid_count
        ")->first();

        return response()->json([
            'data' => [
                'total_payments' => (int) ($payTotals->total_payments ?? 0),
                'total_collected' => (float) ($payTotals->total_collected ?? 0),
                'avg_payment_value' => (float) ($payTotals->avg_payment_value ?? 0),
                'total_this_month' => (float) $thisMonth,
                'total_invoices' => (int) ($saleTotals->total_invoices ?? 0),
                'total_invoiced' => (float) ($saleTotals->total_invoiced ?? 0),
                'total_received' => (float) ($saleTotals->total_received ?? 0),
                'total_outstanding' => (float) ($saleTotals->total_outstanding ?? 0),
                'fully_paid_count' => (int) ($saleTotals->fully_paid_count ?? 0),
                'partially_paid_count' => (int) ($saleTotals->partially_paid_count ?? 0),
                'unpaid_count' => (int) ($saleTotals->unpaid_count ?? 0),
            ],
        ]);
    }

    /**
     * Chart data: payment trend, method distribution, aging, top customers.
     */
    public function charts(Request $request): JsonResponse
    {
        $groupBy = $request->get('group_by', 'monthly');
        $trend = $this->buildTrend($request, $groupBy);

        // Payment method distribution (pie)
        $payQuery = SalePayment::query();
        $payQuery = $this->applyFilters($request, $payQuery);

        $methodDist = (clone $payQuery)
            ->select('payment_method', DB::raw('COUNT(*) as count'), DB::raw('SUM(amount) as total'))
            ->groupBy('payment_method')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => ucwords(str_replace('_', ' ', $row->payment_method)),
                'value' => (float) $row->total,
            ]);

        // Receivables aging (bar)
        $today = now()->toDateString();
        $saleQuery = Sale::query()->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)->where('balance_due', '>', 0);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $saleQuery->where('branch_id', $request->branch_id); }
        if ($request->filled('customer_id')) $saleQuery->where('customer_id', $request->customer_id);
        if ($request->filled('sales_person_id')) $saleQuery->where('sales_person_id', $request->sales_person_id);

        $agingBuckets = ['0-30' => 0, '31-60' => 0, '61-90' => 0, '90+' => 0];
        $daysSql = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(julianday('{$today}') - julianday(sale_date) AS INTEGER)"
            : "DATEDIFF('{$today}', sale_date)";
        $agingData = (clone $saleQuery)
            ->selectRaw("{$daysSql} as days_outstanding, balance_due")
            ->get()
            ->each(function ($row) use (&$agingBuckets) {
                $days = (int) $row->days_outstanding;
                $amount = (float) $row->balance_due;
                if ($days <= 30) $agingBuckets['0-30'] += $amount;
                elseif ($days <= 60) $agingBuckets['31-60'] += $amount;
                elseif ($days <= 90) $agingBuckets['61-90'] += $amount;
                else $agingBuckets['90+'] += $amount;
            });

        $agingChart = collect($agingBuckets)->map(fn ($value, $label) => ['label' => $label . ' days', 'value' => $value])->values();

        // Top 5 customers by outstanding (bar)
        $topCustomers = (clone $saleQuery)
            ->with('customer:id,name')
            ->select('customer_id', DB::raw('SUM(balance_due) as total'))
            ->groupBy('customer_id')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'label' => $row->customer?->name ?: 'Walk-in Customer',
                'value' => (float) $row->total,
            ]);

        return response()->json([
            'data' => [
                'trend' => $trend,
                'method_distribution' => $methodDist,
                'aging' => $agingChart,
                'top_customers' => $topCustomers,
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

        $query = SalePayment::query();
        $query = $this->applyFilters($request, $query);

        $trendData = (clone $query)
            ->selectRaw("{$periodSql('sale_payments.payment_date')} as period")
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
            ['name' => 'Collected', 'color' => '#22c55e', 'data' => $data],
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
     * Payments by customer.
     */
    public function byCustomer(Request $request): JsonResponse
    {
        $query = SalePayment::query()->join('sales', 'sale_payments.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('customers', 'sales.customer_id', '=', 'customers.id', 'left')
            ->select('sales.customer_id',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(sale_payments.amount) as total_paid'),
                DB::raw('MAX(sale_payments.payment_date) as last_payment_date')
            )
            ->groupBy('sales.customer_id')
            ->orderByDesc('total_paid')
            ->get()
            ->map(function ($row, $idx) {
                $customer = \App\Models\POSbot\Customer::find($row->customer_id);
                return [
                    'id' => $row->customer_id ?? ('null-' . $idx),
                    'customer_name' => $customer?->name ?: 'Walk-in Customer',
                    'customer_code' => $customer?->code ?: '—',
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
        $query = SalePayment::query();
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
     * Payments by sales person.
     */
    public function bySalesPerson(Request $request): JsonResponse
    {
        $query = SalePayment::query()->join('sales', 'sale_payments.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('users', 'sales.sales_person_id', '=', 'users.id', 'left')
            ->select('sales.sales_person_id',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(sale_payments.amount) as total_collected')
            )
            ->groupBy('sales.sales_person_id')
            ->orderByDesc('total_collected')
            ->get()
            ->map(function ($row, $idx) {
                $user = User::find($row->sales_person_id);
                return [
                    'id' => $row->sales_person_id ?? ('null-' . $idx),
                    'sales_person_name' => $user?->name ?: 'Unassigned',
                    'payment_count' => (int) $row->payment_count,
                    'total_collected' => (float) $row->total_collected,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Payments by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = SalePayment::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('branch:id,name,code')
            ->select('branch_id',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(amount) as total_collected')
            )
            ->groupBy('branch_id')
            ->orderByDesc('total_collected')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch?->name ?: 'Unassigned',
                    'branch_code' => $row->branch?->code ?: '—',
                    'payment_count' => (int) $row->payment_count,
                    'total_collected' => (float) $row->total_collected,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Outstanding receivables with aging.
     */
    public function outstanding(Request $request): JsonResponse
    {
        $query = Sale::query()->with(['customer:id,name,code', 'branch:id,name', 'creator:id,name'])
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)->where('balance_due', '>', 0);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('branch_id', $request->branch_id); }
        if ($request->filled('customer_id')) $query->where('customer_id', $request->customer_id);
        if ($request->filled('sales_person_id')) $query->where('sales_person_id', $request->sales_person_id);

        $today = now()->startOfDay();
        $rows = $query->orderBy('sale_date', 'asc')->get()->map(function ($sale) use ($today) {
            $days = $sale->sale_date ? (int) \Carbon\Carbon::parse($sale->sale_date)->startOfDay()->diffInDays($today) : 0;
            $bucket = $days <= 30 ? '0-30' : ($days <= 60 ? '31-60' : ($days <= 90 ? '61-90' : '90+'));
            $sale->days_outstanding = $days;
            $sale->aging_bucket = $bucket;
            return $sale;
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full payment transaction detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = SalePayment::query()
            ->with(['sale:id,invoice_no,customer_id,branch_id,sale_date,created_by', 'sale.customer:id,name', 'sale.branch:id,name', 'sale.creator:id,name', 'creator:id,name', 'collector:id,name', 'branch:id,name']);
        $query = $this->applyFilters($request, $query);

        $this->applySort($query, $request, [
            'payment_no' => 'sale_payments.payment_no',
            'payment_date' => 'sale_payments.payment_date',
            'amount' => 'sale_payments.amount',
            'payment_method' => 'sale_payments.payment_method',
            'reference_no' => 'sale_payments.reference_no',
            'created_at' => 'sale_payments.created_at',
        ], 'sale_payments.payment_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'sale-payment-transactions', 'Sale Payment Transactions')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $payments = $query->paginate($perPage);

        return response()->json($payments);
    }
}
