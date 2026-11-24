<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Services\POSbot\CustomerLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class CustomerReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Customer')],
            ['key' => 'code', 'label' => __('Code')],
            ['key' => 'type', 'label' => __('Type')],
            ['key' => 'phone', 'label' => __('Phone')],
            ['key' => 'city', 'label' => __('City')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['label' => __('Status'), 'value' => fn ($row) => ! empty($row['is_active']) ? 'Active' : 'Inactive'],
            ['key' => 'total_orders', 'label' => __('Orders')],
            ['key' => 'total_revenue', 'label' => __('Revenue'), 'format' => 'money'],
            ['key' => 'total_outstanding', 'label' => __('Outstanding'), 'format' => 'money'],
            ['key' => 'last_order_date', 'label' => __('Last Order'), 'format' => 'date'],
        ];
    }
    /**
     * Get the Walk-in Customer ID — sales with NULL customer_id belong to this customer.
     */
    protected function getWalkInCustomerId(): ?int
    {
        return once(function () {
            return Customer::withoutGlobalScopes()
                ->where('company_id', \App\Support\BranchScope::companyId())
                ->where('name', 'like', '%walk%')
                ->value('id');
        });
    }

    /**
     * SQL fragment resolving a sale's effective customer ID — NULL customer_id
     * falls back to the Walk-in Customer (0 when none exists, matching nothing).
     */
    protected function effectiveCustomerIdSql(string $column = 'sales.customer_id'): string
    {
        return "COALESCE({$column}, " . (int) $this->getWalkInCustomerId() . ")";
    }

    /**
     * Apply common filters to the customers query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('is_active')) {
            $query->where('customers.is_active', $request->boolean('is_active'));
        }
        if ($request->filled('type')) {
            $query->where('customers.type', $request->type);
        }
        if ($request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('customers.branch_id');
            } else {
                BranchScope::assertCanAccess($branchId);
                $query->where('customers.branch_id', $branchId);
            }
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('customers.name', 'like', "%{$search}%")
                  ->orWhere('customers.code', 'like', "%{$search}%");
            });
        }
        return $query;
    }

    /**
     * Build a Sale query scoped to the given customer IDs, treating NULL customer_id
     * as belonging to the Walk-in Customer.
     */
    protected function salesForCustomers(array $customerIds, ?string $dateFrom = null, ?string $dateTo = null)
    {
        $walkInId = $this->getWalkInCustomerId();
        $query = Sale::query()
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->where(function ($q) use ($customerIds, $walkInId) {
                $q->whereIn('customer_id', $customerIds);
                if ($walkInId && in_array($walkInId, $customerIds)) {
                    $q->orWhereNull('customer_id');
                }
            });

        if ($dateFrom) {
            $query->whereDate('sale_date', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('sale_date', '<=', $dateTo);
        }

        return $query;
    }

    /**
     * KPI summary — customer portfolio and sales aggregates.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);

        $custTotals = (clone $query)->selectRaw("
            COUNT(*) as total_customers,
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_customers,
            SUM(CASE WHEN type = 'business' THEN 1 ELSE 0 END) as business_customers,
            SUM(CASE WHEN type = 'individual' THEN 1 ELSE 0 END) as individual_customers,
            SUM(CASE WHEN credit_limit IS NOT NULL THEN credit_limit ELSE 0 END) as total_credit_limit
        ")->first();

        $newThisMonth = (clone $query)
            ->whereYear('customers.created_at', now()->year)
            ->whereMonth('customers.created_at', now()->month)
            ->count();

        // Sales aggregates
        $customerIds = (clone $query)->pluck('customers.id')->toArray();

        $saleAggregates = $customerIds
            ? $this->salesForCustomers($customerIds, $request->get('date_from'), $request->get('date_to'))
                ->selectRaw("
                    COUNT(*) as total_orders,
                    SUM(grand_total) as total_revenue,
                    SUM(amount_paid) as total_collected,
                    SUM(balance_due) as total_outstanding,
                    AVG(grand_total) as avg_order_value
                ")->first()
            : null;

        // Credit utilization
        $totalCreditUsed = (float) ($saleAggregates->total_outstanding ?? 0);
        $totalCreditLimit = (float) ($custTotals->total_credit_limit ?? 0);
        $creditUtilization = $totalCreditLimit > 0 ? ($totalCreditUsed / $totalCreditLimit) * 100 : 0;

        // Customers over credit limit
        $overCreditCount = 0;
        if ($customerIds) {
            $overCreditCount = $this->salesForCustomers($customerIds, $request->get('date_from'), $request->get('date_to'))
                ->selectRaw($this->effectiveCustomerIdSql('customer_id') . " as effective_customer_id, SUM(balance_due) as total_outstanding")
                ->groupBy('effective_customer_id')
                ->having('total_outstanding', '>', 0)
                ->get()
                ->filter(function ($row) {
                    $customer = Customer::find($row->effective_customer_id);
                    return $customer && $customer->credit_limit !== null && $row->total_outstanding > $customer->credit_limit;
                })
                ->count();
        }

        return response()->json([
            'data' => [
                'total_customers' => (int) ($custTotals->total_customers ?? 0),
                'active_customers' => (int) ($custTotals->active_customers ?? 0),
                'business_customers' => (int) ($custTotals->business_customers ?? 0),
                'individual_customers' => (int) ($custTotals->individual_customers ?? 0),
                'new_customers_this_month' => $newThisMonth,
                'total_credit_limit' => $totalCreditLimit,
                'total_orders' => (int) ($saleAggregates->total_orders ?? 0),
                'total_revenue' => (float) ($saleAggregates->total_revenue ?? 0),
                'total_collected' => (float) ($saleAggregates->total_collected ?? 0),
                'total_outstanding' => $totalCreditUsed,
                'avg_order_value' => (float) ($saleAggregates->avg_order_value ?? 0),
                'credit_utilization_pct' => round($creditUtilization, 2),
                'customers_over_credit_limit' => $overCreditCount,
            ],
        ]);
    }

    /**
     * Chart data: type distribution, top customers, revenue trend, status.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);
        $customerIds = (clone $query)->pluck('customers.id')->toArray();

        $groupBy = $request->get('group_by', 'monthly');

        // Customer type distribution (pie)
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

        // Top 5 customers by revenue (bar)
        $topByRevenue = $customerIds
            ? $this->salesForCustomers($customerIds, $request->get('date_from'), $request->get('date_to'))
                ->selectRaw($this->effectiveCustomerIdSql('customer_id') . " as effective_customer_id, SUM(grand_total) as total")
                ->groupBy('effective_customer_id')
                ->orderByDesc('total')
                ->limit(5)
                ->get()
                ->map(function ($row) {
                    $c = Customer::find($row->effective_customer_id);
                    return ['label' => $c?->name ?: 'Unknown', 'value' => (float) $row->total];
                })
            : collect();

        // Top 5 customers by outstanding (bar)
        $topByOutstanding = $customerIds
            ? $this->salesForCustomers($customerIds, $request->get('date_from'), $request->get('date_to'))
                ->where('balance_due', '>', 0)
                ->selectRaw($this->effectiveCustomerIdSql('customer_id') . " as effective_customer_id, SUM(balance_due) as total")
                ->groupBy('effective_customer_id')
                ->orderByDesc('total')
                ->limit(5)
                ->get()
                ->map(function ($row) {
                    $c = Customer::find($row->effective_customer_id);
                    return ['label' => $c?->name ?: 'Unknown', 'value' => (float) $row->total];
                })
            : collect();

        // Monthly revenue trend (line)
        $trend = $this->buildTrend($request, $customerIds, $groupBy);

        return response()->json([
            'data' => [
                'type_distribution' => $typeDist,
                'status_distribution' => $statusDist,
                'top_by_revenue' => $topByRevenue,
                'top_by_outstanding' => $topByOutstanding,
                'trend' => $trend,
            ],
        ]);
    }

    /**
     * Build revenue trend series.
     */
    protected function buildTrend(Request $request, array $customerIds, string $groupBy): array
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
        $periodSql = $sqlite ? "strftime('{$dateFormat}', sale_date)" : "DATE_FORMAT(sale_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $trendData = $customerIds
            ? $this->salesForCustomers($customerIds)
                ->whereBetween('sale_date', [$dateFrom, $dateTo])
                ->selectRaw("{$periodSql} as period")
                ->selectRaw('SUM(grand_total) as total')
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->keyBy('period')
            : collect();

        $data = [];
        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $data[] = ['label' => $label, 'value' => (float) ($trendData->get($period)?->total ?? 0)];
        }

        return [
            ['name' => 'Revenue', 'color' => '#6366f1', 'data' => $data],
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
     * Top customers by revenue.
     */
    public function topCustomers(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);
        $customerIds = (clone $query)->pluck('customers.id')->toArray();

        if (empty($customerIds)) {
            return response()->json(['data' => []]);
        }

        $rows = (clone $query)
            ->select('customers.id', 'customers.name', 'customers.code', 'customers.type', 'customers.credit_limit')
            ->leftJoin('sales', function ($join) use ($request) {
                $join->on('customers.id', '=', DB::raw($this->effectiveCustomerIdSql()))
                     ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($request->filled('date_from')) {
                    $join->where('sales.sale_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $join->where('sales.sale_date', '<=', $request->date_to);
                }
            })
            ->selectRaw('
                COUNT(sales.id) as total_orders,
                COALESCE(SUM(sales.grand_total), 0) as total_revenue,
                COALESCE(SUM(sales.amount_paid), 0) as total_paid,
                COALESCE(SUM(sales.balance_due), 0) as total_outstanding,
                MAX(sales.sale_date) as last_order_date
            ')
            ->groupBy('customers.id', 'customers.name', 'customers.code', 'customers.type', 'customers.credit_limit')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($row) {
                $creditLimit = (float) ($row->credit_limit ?? 0);
                $outstanding = (float) $row->total_outstanding;
                $utilization = $creditLimit > 0 ? round(($outstanding / $creditLimit) * 100, 2) : 0;

                return [
                    'id' => $row->id,
                    'customer_name' => $row->name,
                    'customer_code' => $row->code ?: '—',
                    'type' => $row->type,
                    'total_orders' => (int) $row->total_orders,
                    'total_revenue' => (float) $row->total_revenue,
                    'total_paid' => (float) $row->total_paid,
                    'total_outstanding' => $outstanding,
                    'last_order_date' => $row->last_order_date,
                    'credit_limit' => $creditLimit,
                    'credit_utilization_pct' => $utilization,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Customers by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);
        $rows = (clone $query)
            ->with('branch:id,name,code')
            ->leftJoin('sales', function ($join) use ($request) {
                $join->on('customers.id', '=', DB::raw($this->effectiveCustomerIdSql()))
                     ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($request->filled('date_from')) {
                    $join->where('sales.sale_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $join->where('sales.sale_date', '<=', $request->date_to);
                }
            })
            ->select('customers.branch_id',
                DB::raw('COUNT(DISTINCT customers.id) as customer_count'),
                DB::raw('COALESCE(SUM(sales.grand_total), 0) as total_revenue'),
                DB::raw('COALESCE(SUM(sales.balance_due), 0) as total_outstanding')
            )
            ->groupBy('customers.branch_id')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch?->name ?: 'Unassigned',
                    'branch_code' => $row->branch?->code ?: '—',
                    'customer_count' => (int) $row->customer_count,
                    'total_revenue' => (float) $row->total_revenue,
                    'total_outstanding' => (float) $row->total_outstanding,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Customers by type.
     */
    public function byType(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->leftJoin('sales', function ($join) use ($request) {
                $join->on('customers.id', '=', DB::raw($this->effectiveCustomerIdSql()))
                     ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($request->filled('date_from')) {
                    $join->where('sales.sale_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $join->where('sales.sale_date', '<=', $request->date_to);
                }
            })
            ->select('customers.type',
                DB::raw('COUNT(DISTINCT customers.id) as customer_count'),
                DB::raw('COALESCE(SUM(sales.grand_total), 0) as total_revenue'),
                DB::raw('COALESCE(SUM(sales.balance_due), 0) as total_outstanding'),
                DB::raw('COALESCE(AVG(sales.grand_total), 0) as avg_order_value')
            )
            ->groupBy('customers.type')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $idx,
                    'type' => $row->type,
                    'type_label' => ucfirst($row->type),
                    'customer_count' => (int) $row->customer_count,
                    'total_revenue' => (float) $row->total_revenue,
                    'total_outstanding' => (float) $row->total_outstanding,
                    'avg_order_value' => (float) $row->avg_order_value,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Credit analysis — customers with outstanding balances.
     */
    public function creditAnalysis(Request $request): JsonResponse
    {
        $query = Customer::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->leftJoin('sales', function ($join) use ($request) {
                $join->on('customers.id', '=', DB::raw($this->effectiveCustomerIdSql()))
                     ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($request->filled('date_from')) {
                    $join->where('sales.sale_date', '>=', $request->date_from);
                }
                if ($request->filled('date_to')) {
                    $join->where('sales.sale_date', '<=', $request->date_to);
                }
            })
            ->select('customers.id', 'customers.name', 'customers.code', 'customers.credit_limit', 'customers.opening_balance')
            ->selectRaw('COALESCE(SUM(sales.balance_due), 0) as total_outstanding')
            ->groupBy('customers.id', 'customers.name', 'customers.code', 'customers.credit_limit', 'customers.opening_balance')
            ->having('total_outstanding', '>', 0)
            ->orderByDesc('total_outstanding')
            ->get()
            ->map(function ($row, $idx) {
                $creditLimit = $row->credit_limit !== null ? (float) $row->credit_limit : null;
                $outstanding = (float) $row->total_outstanding;

                if ($creditLimit === null) {
                    $status = 'No Limit';
                    $utilization = 0;
                } else {
                    $utilization = $creditLimit > 0 ? round(($outstanding / $creditLimit) * 100, 2) : 0;
                    $status = $utilization > 100 ? 'Over Limit' : ($utilization >= 50 ? 'Near Limit' : 'OK');
                }

                return [
                    'id' => $row->id ?? ('null-' . $idx),
                    'customer_name' => $row->name,
                    'customer_code' => $row->code ?: '—',
                    'credit_limit' => $creditLimit,
                    'opening_balance' => (float) ($row->opening_balance ?? 0),
                    'total_outstanding' => $outstanding,
                    'credit_utilization_pct' => $utilization,
                    'status' => $status,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full customer list with aggregated sales data (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $filterRequest = $request->duplicate();
        $filterRequest->query->remove('search');

        $query = Customer::query()->with('branch:id,name');
        $query = $this->applyFilters($filterRequest, $query);
        $customers = $query->orderBy('customers.name', 'asc')->get();

        $aggregates = $this->salesForCustomers(
            $customers->pluck('id')->all(),
            $request->get('date_from'),
            $request->get('date_to')
        )
            ->selectRaw($this->effectiveCustomerIdSql() . ' as effective_customer_id')
            ->selectRaw('COUNT(*) as total_orders, SUM(grand_total) as total_revenue, SUM(amount_paid) as total_paid, SUM(balance_due) as total_outstanding, MAX(sale_date) as last_order_date')
            ->groupBy(DB::raw($this->effectiveCustomerIdSql()))
            ->get()
            ->keyBy('effective_customer_id');

        $rows = $customers->map(function ($customer) use ($aggregates) {
            $sales = $aggregates->get($customer->id);

            return [
                'id' => $customer->id,
                'name' => $customer->name,
                'code' => $customer->code,
                'type' => $customer->type,
                'phone' => $customer->phone,
                'city' => $customer->city,
                'branch' => $customer->branch ? ['name' => $customer->branch->name] : null,
                'is_active' => (bool) $customer->is_active,
                'total_orders' => (int) ($sales->total_orders ?? 0),
                'total_revenue' => (float) ($sales->total_revenue ?? 0),
                'total_paid' => (float) ($sales->total_paid ?? 0),
                'total_outstanding' => (float) ($sales->total_outstanding ?? 0),
                'last_order_date' => $sales?->last_order_date,
            ];
        });

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(function ($row) use ($search) {
                return str_contains(strtolower(implode(' ', array_filter([
                    $row['name'] ?? '',
                    $row['code'] ?? '',
                    $row['type'] ?? '',
                    $row['phone'] ?? '',
                    $row['city'] ?? '',
                    data_get($row, 'branch.name', ''),
                    ! empty($row['is_active']) ? 'active' : 'inactive',
                ]))), $search);
            })->values();
        }

        $sortable = [
            'name' => fn ($row) => strtolower((string) ($row['name'] ?? '')),
            'type' => fn ($row) => strtolower((string) ($row['type'] ?? '')),
            'phone' => fn ($row) => strtolower((string) ($row['phone'] ?? '')),
            'city' => fn ($row) => strtolower((string) ($row['city'] ?? '')),
            'branch' => fn ($row) => strtolower((string) data_get($row, 'branch.name', '')),
            'is_active' => fn ($row) => ! empty($row['is_active']) ? 1 : 0,
            'total_orders' => fn ($row) => (int) ($row['total_orders'] ?? 0),
            'total_revenue' => fn ($row) => (float) ($row['total_revenue'] ?? 0),
            'total_outstanding' => fn ($row) => (float) ($row['total_outstanding'] ?? 0),
            'last_order_date' => fn ($row) => (string) ($row['last_order_date'] ?? ''),
        ];
        $sortKey = isset($sortable[$request->input('sort')]) ? $request->input('sort') : 'name';
        $sortDir = strtolower((string) $request->input('dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $rows = $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $sortDir === 'desc')->values();

        if ($resp = $this->maybeExport($request, $rows, $this->detailExportColumns(), 'customer-details', 'Customer Details')) {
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
     * Customer detail: sales, payments, and returns for a specific customer.
     */
    public function transactions(Customer $customer): JsonResponse
    {
        $walkInId = $this->getWalkInCustomerId();
        $isWalkIn = $walkInId && $customer->id == $walkInId;

        // Sales for this customer
        $salesQuery = Sale::query()
            ->with(['branch:id,name', 'salesPerson:id,name', 'items.product:id,name,sku'])
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);

        if ($isWalkIn) {
            $salesQuery->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id)
                  ->orWhereNull('customer_id');
            });
        } else {
            $salesQuery->where('customer_id', $customer->id);
        }

        $sales = (clone $salesQuery)
            ->select(['id', 'invoice_no', 'sale_date', 'status', 'payment_status', 'grand_total', 'amount_paid', 'balance_due', 'branch_id', 'sales_person_id'])
            ->orderBy('sale_date', 'desc')
            ->limit(200)
            ->get()
            ->map(function ($sale) {
                return [
                    'id' => $sale->id,
                    'invoice_no' => $sale->invoice_no,
                    'sale_date' => $sale->sale_date?->format('Y-m-d'),
                    'status' => $sale->status,
                    'payment_status' => $sale->payment_status,
                    'grand_total' => (float) $sale->grand_total,
                    'amount_paid' => (float) $sale->amount_paid,
                    'balance_due' => (float) $sale->balance_due,
                    'branch' => $sale->branch?->name,
                    'sales_person' => $sale->salesPerson?->name,
                    'items_count' => $sale->items?->count() ?? 0,
                ];
            });

        // Payments for this customer (via sales)
        $paymentsQuery = SalePayment::query()
            ->with(['sale:id,invoice_no,customer_id', 'branch:id,name', 'creator:id,name', 'collector:id,name'])
            ->whereHas('sale', function ($q) use ($customer, $isWalkIn) {
                if ($isWalkIn) {
                    $q->where(function ($sq) use ($customer) {
                        $sq->where('customer_id', $customer->id)
                          ->orWhereNull('customer_id');
                    });
                } else {
                    $q->where('customer_id', $customer->id);
                }
            });

        $payments = (clone $paymentsQuery)
            ->select(['id', 'payment_no', 'sale_id', 'payment_date', 'amount', 'payment_method', 'reference_no', 'branch_id', 'created_by', 'collected_by'])
            ->orderBy('payment_date', 'desc')
            ->limit(200)
            ->get()
            ->map(function ($payment) {
                return [
                    'id' => $payment->id,
                    'payment_no' => $payment->payment_no,
                    'invoice_no' => $payment->sale?->invoice_no,
                    'payment_date' => $payment->payment_date?->format('Y-m-d'),
                    'amount' => (float) $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'reference_no' => $payment->reference_no,
                    'branch' => $payment->branch?->name,
                    'created_by' => $payment->creator?->name,
                    'collected_by' => $payment->collector?->name,
                ];
            });

        // Sale returns — completed rows only (drafts/cancelled aren't
        // transactions); field aliases match the report's table contract.
        if (DB::getSchemaBuilder()->hasTable('sales_returns')) {
            $returnsQuery = DB::table('sales_returns')
                ->leftJoin('branches', 'branches.id', '=', 'sales_returns.branch_id')
                ->where('sales_returns.company_id', $customer->company_id)
                ->where('sales_returns.status', 'COMPLETED')
                ->where(function ($q) use ($customer, $isWalkIn) {
                    if ($isWalkIn) {
                        $q->where('sales_returns.customer_id', $customer->id)
                          ->orWhereNull('sales_returns.customer_id');
                    } else {
                        $q->where('sales_returns.customer_id', $customer->id);
                    }
                });
            BranchScope::constrain($returnsQuery, 'sales_returns.branch_id');

            $returns = $returnsQuery
                ->orderBy('sales_returns.return_date', 'desc')
                ->limit(200)
                ->get([
                    'sales_returns.id',
                    'sales_returns.return_number as return_no',
                    'sales_returns.return_date',
                    'sales_returns.reason',
                    'sales_returns.return_total as grand_total',
                    'sales_returns.refund_amount',
                    'sales_returns.refund_method',
                    'sales_returns.status',
                    'branches.name as branch_name',
                ]);
        } else {
            $returns = collect();
        }

        // Summary
        $summary = [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'code' => $customer->code,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'type' => $customer->type,
                'credit_limit' => $customer->credit_limit !== null ? (float) $customer->credit_limit : null,
                'opening_balance' => (float) ($customer->opening_balance ?? 0),
                'credit_balance' => (float) ($customer->credit_balance ?? 0),
            ],
            'totals' => [
                'total_orders' => $sales->count(),
                'total_revenue' => $sales->sum('grand_total'),
                'total_paid' => $sales->sum('amount_paid'),
                'total_outstanding' => $sales->sum('balance_due'),
                'total_payments' => $payments->count(),
                'total_payment_amount' => $payments->sum('amount'),
                'total_returns' => $returns->count(),
                'total_return_amount' => $returns->sum('grand_total'),
            ],
        ];

        return response()->json([
            'data' => [
                'summary' => $summary,
                'sales' => $sales,
                'payments' => $payments,
                'returns' => $returns,
            ],
        ]);
    }

    /**
     * Build chronological ledger entries (debit = sales, credit = payments/returns)
     * with a running balance for a single customer's control account.
     */
    protected function buildLedgerData(Customer $customer, ?string $dateFrom, ?string $dateTo, ?string $branchId = null): array
    {
        if ($branchId !== null && $branchId !== '' && (int) $branchId === 0) {
            BranchScope::assertCanViewCompanyLevel();
        } else {
            BranchScope::assertCanAccess($branchId);
        }
        return app(CustomerLedgerService::class)->reportLedger($customer, $dateFrom, $dateTo, $branchId);
    }

    /**
     * JSON ledger data for on-screen preview.
     */
    public function ledger(Request $request, Customer $customer): JsonResponse
    {
        $data = $this->buildLedgerData($customer, $request->get('date_from'), $request->get('date_to'), $request->get('branch_id'));
        $company = Company::find($customer->company_id);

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
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'code' => $customer->code,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'address' => $customer->address,
                    'city' => $customer->city,
                    'state' => $customer->state,
                    'country' => $customer->country,
                ],
                'date_from' => $request->get('date_from'),
                'date_to' => $request->get('date_to'),
                'opening_balance' => $data['opening_balance'],
                'closing_balance' => $data['closing_balance'],
                'total_debit' => $data['total_debit'],
                'total_credit' => $data['total_credit'],
                'total_invoice_count' => $data['total_invoice_count'],
                'total_invoice_amount' => $data['total_invoice_amount'],
                'total_paid_amount' => $data['total_paid_amount'],
                'advance_balance' => $data['advance_balance'],
                'balance_due' => $data['balance_due'],
                'entries' => $data['entries'],
            ],
        ]);
    }

    /**
     * Printable PDF version of the customer ledger.
     */
    public function ledgerPdf(Request $request, Customer $customer)
    {
        $data = $this->buildLedgerData($customer, $request->get('date_from'), $request->get('date_to'), $request->get('branch_id'));
        $company = Company::find($customer->company_id);

        $pdf = Pdf::loadView('reports.customer-ledger', [
            'company' => $company,
            'customer' => $customer,
            'dateFrom' => $request->get('date_from'),
            'dateTo' => $request->get('date_to'),
            'openingBalance' => $data['opening_balance'],
            'closingBalance' => $data['closing_balance'],
            'totalDebit' => $data['total_debit'],
            'totalCredit' => $data['total_credit'],
            'totalInvoiceAmount' => $data['total_invoice_amount'],
            'totalPaidAmount' => $data['total_paid_amount'],
            'advanceBalance' => $data['advance_balance'],
            'balanceDue' => $data['balance_due'],
            'entries' => $data['entries'],
            'currencyCode' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
        ])->setPaper('a4', 'portrait');

        return $pdf->stream("customer-ledger-{$customer->code}.pdf");
    }
}
