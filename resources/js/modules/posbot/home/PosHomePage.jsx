import React, { useState, useEffect, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    KpiCard, LineChart, PieChart, DataTable, useCurrencyFormatter, useCompanySettings, useDateFormatter, BRANCH_FILTER, ContextFilterStrip, useLiveRefresh,
} from '../../../components/shared';
import {
    ShoppingCart,
    CreditCard,
    Banknote,
    Undo2,
    Package,
    CreditCard as CreditPurchase,
    Undo2 as PurchaseReturn,
    CalendarDays,
    TrendingUp,
    AlertTriangle,
    Clock,
    Receipt,
    ClipboardList,
    Users,
    Truck,
} from 'lucide-react';

export default function PosHomePage() {
    const [stats, setStats] = useState(null);
    const [loading, setLoading] = useState(true);
    const [trend, setTrend] = useState(null);
    const [loadingTrend, setLoadingTrend] = useState(true);
    const [reorderAlerts, setReorderAlerts] = useState([]);
    const [loadingReorder, setLoadingReorder] = useState(true);
    const [expiryAlerts, setExpiryAlerts] = useState([]);
    const [loadingExpiry, setLoadingExpiry] = useState(true);
    const [recentSales, setRecentSales] = useState([]);
    const [loadingRecentSales, setLoadingRecentSales] = useState(true);
    const [recentPurchases, setRecentPurchases] = useState([]);
    const [loadingRecentPurchases, setLoadingRecentPurchases] = useState(true);
    const [topCustomers, setTopCustomers] = useState([]);
    const [loadingTopCustomers, setLoadingTopCustomers] = useState(true);
    const [topSuppliers, setTopSuppliers] = useState([]);
    const [loadingTopSuppliers, setLoadingTopSuppliers] = useState(true);
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    // Filter states start at the strip's deterministic default ('all' =
    // accessible union). Emitting it post-mount re-triggers every widget
    // fetch — the classic double-load — so the first request carries it.
    const [contextFilters, setContextFilters] = useState({ branch_id: 'all' });
    const [reorderFilters, setReorderFilters] = useState({ branch_id: 'all' });
    const [expiryFilters, setExpiryFilters] = useState({ branch_id: 'all' });
    const [salesFilters, setSalesFilters] = useState({ branch_id: 'all' });
    const [purchaseFilters, setPurchaseFilters] = useState({ branch_id: 'all' });
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    // Date + company/branch filtered sections: stats, recent sales, recent
    // purchases. Context params are validated server-side by BranchScope.
    // `silent` = live-refresh tick — keep showing current values instead of
    // flashing skeletons on every interval.
    const fetchFilteredData = useCallback(({ silent = false } = {}) => {
        const params = {};
        if (dateRange.start && dateRange.end) {
            params.date_from = dateRange.start;
            params.date_to = dateRange.end;
        }
        if (contextFilters.company_id) params.company_id = contextFilters.company_id;
        if (contextFilters.branch_id) params.branch_id = contextFilters.branch_id;

        if (!silent) setLoading(true);
        axios
            .get('api/pos/dashboard/stats', { params })
            .then((res) => setStats(res.data.data))
            .catch(() => setStats(null))
            .finally(() => { if (!silent) setLoading(false); });

        if (!silent) setLoadingRecentSales(true);
        axios
            .get('api/pos/dashboard/recent-sales', { params })
            .then((res) => setRecentSales(res.data.data || []))
            .catch(() => setRecentSales([]))
            .finally(() => { if (!silent) setLoadingRecentSales(false); });

        if (!silent) setLoadingRecentPurchases(true);
        axios
            .get('api/pos/dashboard/recent-purchases', { params })
            .then((res) => setRecentPurchases(res.data.data || []))
            .catch(() => setRecentPurchases([]))
            .finally(() => { if (!silent) setLoadingRecentPurchases(false); });
    }, [dateRange.start, dateRange.end, contextFilters.company_id, contextFilters.branch_id]);

    // Trend, alerts, top customers/suppliers — also follow the context filters
    const fetchContextData = useCallback(({ silent = false } = {}) => {
        const params = {};
        if (contextFilters.company_id) params.company_id = contextFilters.company_id;
        if (contextFilters.branch_id) params.branch_id = contextFilters.branch_id;

        if (!silent) setLoadingTrend(true);
        axios
            .get('api/pos/dashboard/monthly-sales-trend', { params })
            .then((res) => setTrend(res.data.data))
            .catch(() => setTrend(null))
            .finally(() => { if (!silent) setLoadingTrend(false); });

        if (!silent) setLoadingReorder(true);
        axios
            .get('api/pos/dashboard/stock-reorder-alerts', { params })
            .then((res) => setReorderAlerts(res.data.data || []))
            .catch(() => setReorderAlerts([]))
            .finally(() => { if (!silent) setLoadingReorder(false); });

        if (!silent) setLoadingExpiry(true);
        axios
            .get('api/pos/dashboard/expiry-alerts', { params })
            .then((res) => setExpiryAlerts(res.data.data || []))
            .catch(() => setExpiryAlerts([]))
            .finally(() => { if (!silent) setLoadingExpiry(false); });

        if (!silent) setLoadingTopCustomers(true);
        axios
            .get('api/pos/dashboard/top-customers', { params })
            .then((res) => setTopCustomers(res.data.data || []))
            .catch(() => setTopCustomers([]))
            .finally(() => { if (!silent) setLoadingTopCustomers(false); });

        if (!silent) setLoadingTopSuppliers(true);
        axios
            .get('api/pos/dashboard/top-suppliers', { params })
            .then((res) => setTopSuppliers(res.data.data || []))
            .catch(() => setTopSuppliers([]))
            .finally(() => { if (!silent) setLoadingTopSuppliers(false); });
    }, [contextFilters.company_id, contextFilters.branch_id]);

    useEffect(() => {
        fetchContextData();
    }, [fetchContextData]);

    // Re-fetch filtered data whenever the date range changes
    useEffect(() => {
        fetchFilteredData();
    }, [fetchFilteredData]);

    // Company live-refresh — silently reload every widget on the tick.
    useLiveRefresh(() => {
        fetchFilteredData({ silent: true });
        fetchContextData({ silent: true });
    });

    const renderMoney = (amount) => {
        if (amount == null) return '—';
        return formatCurrency(amount, currencyCode);
    };

    const renderCount = (count) => {
        if (count == null) return '—';
        return count.toLocaleString();
    };

    // Filter configs for each table
    const reorderFilterConfig = useMemo(() => [
        {
            // A reorder row lists every location holding stock — match when
            // the chosen branch is among them (NULL → '0' = Head Office).
            ...BRANCH_FILTER,
            accessor: (row) => (row.branch_ids ?? []).map((id) => String(id ?? '0')),
        },
        {
            key: 'status',
            label: 'Status',
            options: [
                { value: 'out_of_stock', label: 'Out of Stock' },
                { value: 'low_stock', label: 'Low Stock' },
            ],
        },
    ], []);

    const expiryFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'status',
            label: 'Urgency',
            options: [
                { value: 'critical', label: 'Critical (≤7d)' },
                { value: 'warning', label: 'Warning (≤14d)' },
                { value: 'notice', label: 'Notice (≤30d)' },
            ],
        },
    ], []);

    const salesFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'payment_status',
            label: 'Payment Status',
            options: [
                { value: 'paid', label: 'Paid' },
                { value: 'partial', label: 'Partial' },
                { value: 'unpaid', label: 'Unpaid' },
                { value: 'credit', label: 'Credit' },
            ],
        },
    ], []);

    const purchaseFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'payment_status',
            label: 'Payment Status',
            options: [
                { value: 'paid', label: 'Paid' },
                { value: 'partial', label: 'Partial' },
                { value: 'unpaid', label: 'Unpaid' },
                { value: 'credit', label: 'Credit' },
            ],
        },
    ], []);

    const hasRange = !!(dateRange.start && dateRange.end);
    const overviewLabel = hasRange
        ? `Overview: ${formatDate(dateRange.start)} — ${formatDate(dateRange.end)}`
        : "Today's Overview";

    return (
        <div className="space-y-6">
            <div className="flex items-start justify-between flex-wrap gap-4">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">POS Dashboard</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">
                        Sales, purchases, and expense overview
                        {stats?.today && !hasRange && (
                            <span className="ml-2 text-gray-400 dark:text-slate-500">· {formatDate(stats.today)}</span>
                        )}
                    </p>
                </div>
            </div>

            {/* Company + Branch + Date Range filters — passed as request
                params to every dashboard endpoint (validated server-side
                by BranchScope). Same collapsible card as the shared filter. */}
            <ContextFilterStrip
                values={contextFilters}
                onChange={setContextFilters}
                dateRange={dateRange}
                onDateRangeChange={(start, end) => setDateRange({ start, end })}
                storageKey="pos-dashboard"
            />

            {/* Today's overview (or range overview when filtered) */}
            <div>
                <h3 className="text-sm font-semibold text-gray-600 dark:text-slate-300 uppercase tracking-wide mb-3 flex items-center gap-2">
                    <CalendarDays className="w-4 h-4" />
                    {overviewLabel}
                </h3>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <KpiCard
                        title={hasRange ? "Sales" : "Today's Sales"}
                        value={renderMoney(stats?.net_today_sales)}
                        subtitle={`${renderCount(stats?.today_sales_count)} transactions`}
                        tooltip={`Net of returns — Gross ${renderMoney(stats?.today_sales)}, Returns ${renderMoney(stats?.today_sale_return)}`}
                        icon={TrendingUp}
                        color="indigo"
                        loading={loading}
                    />
                    <KpiCard
                        title={hasRange ? "Paid Sales" : "Today's Paid Sales"}
                        value={renderMoney(stats?.today_paid_sales)}
                        icon={Banknote}
                        color="green"
                        loading={loading}
                    />
                    <KpiCard
                        title={hasRange ? "Credit Sales" : "Today's Credit Sales"}
                        value={renderMoney(stats?.today_credit_sales)}
                        icon={CreditCard}
                        color="blue"
                        loading={loading}
                    />
                    <KpiCard
                        title={hasRange ? "Purchases" : "Today's Purchases"}
                        value={renderMoney(stats?.today_purchases)}
                        subtitle={`${renderCount(stats?.today_purchases_count)} orders`}
                        icon={Package}
                        color="purple"
                        loading={loading}
                    />
                </div>
            </div>

            {/* Sales overview */}
            <div>
                <h3 className="text-sm font-semibold text-gray-600 dark:text-slate-300 uppercase tracking-wide mb-3 flex items-center gap-2">
                    <ShoppingCart className="w-4 h-4" />
                    Sales
                </h3>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <KpiCard
                        title="Net Sales"
                        value={renderMoney(stats?.net_sales)}
                        subtitle={`${renderCount(stats?.total_sales_count)} transactions`}
                        tooltip={`Net of returns — Gross ${renderMoney(stats?.total_sales)}, Returns ${renderMoney(stats?.total_sale_return)}`}
                        icon={ShoppingCart}
                        color="indigo"
                        loading={loading}
                    />
                    <KpiCard
                        title="Credit Sales"
                        value={renderMoney(stats?.credit_sales)}
                        icon={CreditCard}
                        color="blue"
                        loading={loading}
                    />
                    <KpiCard
                        title="Paid Sales"
                        value={renderMoney(stats?.paid_sales)}
                        icon={Banknote}
                        color="green"
                        loading={loading}
                    />
                    <KpiCard
                        title="Total Sale Return"
                        value={renderMoney(stats?.total_sale_return)}
                        icon={Undo2}
                        color="red"
                        loading={loading}
                    />
                </div>
            </div>

            {/* Purchases overview */}
            <div>
                <h3 className="text-sm font-semibold text-gray-600 dark:text-slate-300 uppercase tracking-wide mb-3 flex items-center gap-2">
                    <Package className="w-4 h-4" />
                    Purchases
                </h3>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <KpiCard
                        title="Total Purchases"
                        value={renderMoney(stats?.total_purchases)}
                        subtitle={`${renderCount(stats?.total_purchases_count)} orders`}
                        icon={Package}
                        color="purple"
                        loading={loading}
                    />
                    <KpiCard
                        title="Credit Purchases"
                        value={renderMoney(stats?.credit_purchases)}
                        icon={CreditPurchase}
                        color="amber"
                        loading={loading}
                    />
                    <KpiCard
                        title="Paid Purchases"
                        value={renderMoney(stats?.paid_purchases)}
                        icon={Banknote}
                        color="green"
                        loading={loading}
                    />
                    <KpiCard
                        title="Total Purchase Return"
                        value={renderMoney(stats?.total_purchase_return)}
                        icon={PurchaseReturn}
                        color="red"
                        loading={loading}
                    />
                </div>
            </div>

            {/* Monthly Sales Trend Chart */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 sm:p-6">
                <div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-4 sm:-mt-6 -mx-4 sm:-mx-6 mb-4" />
                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-1">
                    This Month's Sales
                </h3>
                {trend?.month && (
                    <p className="text-xs text-gray-400 dark:text-slate-500 mb-4">{trend.month}</p>
                )}
                {loadingTrend ? (
                    <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                        Loading chart...
                    </div>
                ) : trend?.series?.length > 0 ? (
                    <LineChart data={trend.series} height={350} />
                ) : (
                    <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                        No sales data for this month.
                    </div>
                )}
            </div>

            {/* Top 5 Customers + Top 5 Suppliers — side by side pie charts */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Top 5 Customers */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                    <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                <Users className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Top 5 Customers</h3>
                        </div>
                        {topCustomers.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                                By Revenue
                            </span>
                        )}
                    </div>
                    <div className="p-4">
                        {loadingTopCustomers ? (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                Loading...
                            </div>
                        ) : topCustomers.length > 0 ? (
                            <PieChart data={topCustomers} height={350} />
                        ) : (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                No customer sales data yet.
                            </div>
                        )}
                    </div>
                </div>

                {/* Top 5 Suppliers */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                    <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                <Truck className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Top 5 Suppliers</h3>
                        </div>
                        {topSuppliers.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300">
                                By Spend
                            </span>
                        )}
                    </div>
                    <div className="p-4">
                        {loadingTopSuppliers ? (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                Loading...
                            </div>
                        ) : topSuppliers.length > 0 ? (
                            <PieChart data={topSuppliers} height={350} />
                        ) : (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                No supplier purchase data yet.
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* Recent Sales — full width */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Receipt className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Recent Sales</h3>
                    </div>
                    {recentSales.length > 0 && (
                        <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">
                            Last {recentSales.length} sales
                        </span>
                    )}
                </div>
                <DataTable
                    card={false}
                    data={recentSales}
                    loading={loadingRecentSales}
                    searchable
                    exportable
                    exportFilename="recent-sales"
                    showAddedOn={false}
                    filters={salesFilterConfig}
                    filterValues={salesFilters}
                    onFilterChange={setSalesFilters}
                    emptyMessage="No sales recorded yet."
                    columns={[
                        {
                            key: 'invoice_no',
                            label: 'Invoice',
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.invoice_no}</span>,
                        },
                        {
                            key: 'date',
                            label: 'Date',
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.date)}</span>,
                            exportValue: (row) => row.date,
                        },
                        {
                            key: 'customer',
                            label: 'Customer',
                            sortable: true,
                            render: (row) => <span className="text-gray-700 dark:text-slate-300">{row.customer}</span>,
                        },
                        {
                            key: 'branch',
                            label: 'Branch',
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                            exportValue: (row) => row.branch || '',
                        },
                        {
                            key: 'grand_total',
                            label: 'Total',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{renderMoney(row.grand_total)}</span>,
                            exportValue: (row) => row.grand_total,
                        },
                        {
                            key: 'amount_paid',
                            label: 'Paid',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-green-600 dark:text-green-400">{renderMoney(row.amount_paid)}</span>,
                            exportValue: (row) => row.amount_paid,
                        },
                        {
                            key: 'balance_due',
                            label: 'Balance',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => (
                                <span className={row.balance_due > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400 dark:text-slate-500'}>
                                    {renderMoney(row.balance_due)}
                                </span>
                            ),
                            exportValue: (row) => row.balance_due,
                        },
                        {
                            key: 'payment_status',
                            label: 'Status',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => {
                                const status = row.payment_status || '—';
                                const cls = status === 'paid'
                                    ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                                    : status === 'partial'
                                    ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                                    : status === 'unpaid' || status === 'credit'
                                    ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                                    : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400';
                                return <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded capitalize ${cls}`}>{status}</span>;
                            },
                            exportValue: (row) => row.payment_status,
                        },
                    ]}
                />
            </div>

            {/* Recent Purchases — full width */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <ClipboardList className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Recent Purchases</h3>
                    </div>
                    {recentPurchases.length > 0 && (
                        <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300">
                            Last {recentPurchases.length} purchases
                        </span>
                    )}
                </div>
                <DataTable
                    card={false}
                    data={recentPurchases}
                    loading={loadingRecentPurchases}
                    searchable
                    exportable
                    exportFilename="recent-purchases"
                    showAddedOn={false}
                    filters={purchaseFilterConfig}
                    filterValues={purchaseFilters}
                    onFilterChange={setPurchaseFilters}
                    emptyMessage="No purchases recorded yet."
                    columns={[
                        {
                            key: 'po_number',
                            label: 'PO Number',
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.po_number}</span>,
                        },
                        {
                            key: 'date',
                            label: 'Date',
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.date)}</span>,
                            exportValue: (row) => row.date,
                        },
                        {
                            key: 'supplier',
                            label: 'Supplier',
                            sortable: true,
                            render: (row) => <span className="text-gray-700 dark:text-slate-300">{row.supplier}</span>,
                        },
                        {
                            key: 'branch',
                            label: 'Branch',
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                            exportValue: (row) => row.branch || '',
                        },
                        {
                            key: 'grand_total',
                            label: 'Total',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{renderMoney(row.grand_total)}</span>,
                            exportValue: (row) => row.grand_total,
                        },
                        {
                            key: 'total_paid',
                            label: 'Paid',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-green-600 dark:text-green-400">{renderMoney(row.total_paid)}</span>,
                            exportValue: (row) => row.total_paid,
                        },
                        {
                            key: 'balance_due',
                            label: 'Balance',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => (
                                <span className={row.balance_due > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400 dark:text-slate-500'}>
                                    {renderMoney(row.balance_due)}
                                </span>
                            ),
                            exportValue: (row) => row.balance_due,
                        },
                        {
                            key: 'payment_status',
                            label: 'Status',
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => {
                                const status = row.payment_status || '—';
                                const cls = status === 'paid'
                                    ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                                    : status === 'partial'
                                    ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                                    : status === 'unpaid' || status === 'credit'
                                    ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                                    : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400';
                                return <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded capitalize ${cls}`}>{status}</span>;
                            },
                            exportValue: (row) => row.payment_status,
                        },
                    ]}
                />
            </div>

            {/* Stock Reorder Alerts + Expiry Alerts — side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Stock Reorder Alerts */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                    <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                <AlertTriangle className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Stock Reorder Alerts</h3>
                        </div>
                        {reorderAlerts.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                                {reorderAlerts.length} item{reorderAlerts.length !== 1 ? 's' : ''}
                            </span>
                        )}
                    </div>
                    <DataTable
                        card={false}
                        data={reorderAlerts}
                        loading={loadingReorder}
                        searchable
                        exportable
                        exportFilename="stock-reorder-alerts"
                        showAddedOn={false}
                        filters={reorderFilterConfig}
                        filterValues={reorderFilters}
                        onFilterChange={setReorderFilters}
                        emptyMessage="All stock levels are healthy."
                        columns={[
                            {
                                key: 'name',
                                label: 'Product',
                                sortable: true,
                                render: (row) => (
                                    <div>
                                        <div className="font-medium text-gray-800 dark:text-slate-200">{row.name}</div>
                                        <div className="text-xs text-slate-400 dark:text-slate-500">{row.sku} · {row.category || 'Uncategorized'}</div>
                                    </div>
                                ),
                            },
                            {
                                key: 'branch',
                                label: 'Branch',
                                sortable: true,
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                                exportValue: (row) => row.branch || '',
                            },
                            {
                                key: 'on_hand',
                                label: 'On Hand',
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => (
                                    <span className={`font-medium ${row.status === 'out_of_stock' ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-400'}`}>
                                        {formatAmount(row.on_hand)}
                                    </span>
                                ),
                                exportValue: (row) => row.on_hand,
                            },
                            {
                                key: 'reorder_level',
                                label: 'Reorder',
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatAmount(row.reorder_level)}</span>,
                                exportValue: (row) => row.reorder_level,
                            },
                            {
                                key: 'suggested_order',
                                label: 'Suggest',
                                sortable: false,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => (
                                    <span className="inline-block px-2 py-0.5 text-xs font-medium rounded bg-indigo-50 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400">
                                        {formatAmount(row.suggested_order)}
                                    </span>
                                ),
                                exportValue: (row) => row.suggested_order,
                            },
                        ]}
                    />
                </div>

                {/* Expiry Alerts */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                    <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                <Clock className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Expiry Alerts</h3>
                        </div>
                        {expiryAlerts.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">
                                {expiryAlerts.length} batch{expiryAlerts.length !== 1 ? 'es' : ''}
                            </span>
                        )}
                    </div>
                    <DataTable
                        card={false}
                        data={expiryAlerts}
                        loading={loadingExpiry}
                        searchable
                        exportable
                        exportFilename="expiry-alerts"
                        showAddedOn={false}
                        filters={expiryFilterConfig}
                        filterValues={expiryFilters}
                        onFilterChange={setExpiryFilters}
                        emptyMessage="No batches expiring soon."
                        columns={[
                            {
                                key: 'product_name',
                                label: 'Product',
                                sortable: true,
                                render: (row) => (
                                    <div>
                                        <div className="font-medium text-gray-800 dark:text-slate-200">{row.product_name}</div>
                                        <div className="text-xs text-slate-400 dark:text-slate-500">{row.sku}</div>
                                    </div>
                                ),
                            },
                            {
                                key: 'batch_number',
                                label: 'Batch',
                                sortable: true,
                                render: (row) => <span className="font-mono text-xs text-slate-500 dark:text-slate-400">{row.batch_number}</span>,
                            },
                            {
                                key: 'branch',
                                label: 'Branch',
                                sortable: true,
                                className: 'whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                                exportValue: (row) => row.branch || '',
                            },
                            {
                                key: 'current_quantity',
                                label: 'Qty',
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatAmount(row.current_quantity)}</span>,
                                exportValue: (row) => row.current_quantity,
                            },
                            {
                                key: 'expiry_date',
                                label: 'Expires',
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.expiry_date)}</span>,
                                exportValue: (row) => row.expiry_date,
                            },
                            {
                                key: 'days_left',
                                label: 'Days',
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => (
                                    <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded ${
                                        row.status === 'critical' ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                                        : row.status === 'warning' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                                        : 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300'
                                    }`}>
                                        {row.days_left}d
                                    </span>
                                ),
                                exportValue: (row) => `${row.days_left}d`,
                            },
                        ]}
                    />
                </div>
            </div>
        </div>
    );
}
