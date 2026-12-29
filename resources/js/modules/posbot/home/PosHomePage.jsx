import React, { useState, useEffect, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    KpiCard, LineChart, PieChart, DataTable, useCurrencyFormatter, useCompanySettings, useDateFormatter, BRANCH_FILTER, ContextFilterStrip, useLiveRefresh, useT, useLocale, useFitFont, splitCurrencyValue,
} from '../../../components/shared';
import {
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

// Blue summary tile — same value treatment as KpiCard: the currency code
// drops to its own small line and the digits get the full tile width,
// fit-shrunk rather than clipped on narrow screens.
function SummaryTile({ label, value, loading }) {
    const valueRef = useFitFont(9, [value]);
    const { currency, amount } = splitCurrencyValue(value);
    return (
        <div className="rounded-xl bg-white/10 px-3.5 py-2.5 min-w-0">
            <p className="text-[11px] font-medium uppercase tracking-wider text-sky-100 break-words leading-snug">{label}</p>
            {loading ? (
                <div className="mt-1.5 h-5 w-20 animate-pulse rounded bg-white/30" />
            ) : (
                <div className="mt-0.5 flex flex-wrap items-baseline gap-x-2">
                    {currency && <span className="text-xs font-semibold uppercase text-sky-200 flex-shrink-0">{currency}</span>}
                    <p
                        ref={valueRef}
                        title={typeof value === 'string' ? value : undefined}
                        className="min-w-0 truncate whitespace-nowrap text-base font-bold leading-tight tabular-nums"
                    >{amount}</p>
                </div>
            )}
        </div>
    );
}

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
    const { formatDate, formatMonthYear } = useDateFormatter();
    const t = useT();
    const { locale } = useLocale();
    const currencyCode = settings?.default_currency_code || '';

    // One aggregate request paints every widget — the server resolves
    // auth/session/company context once instead of eight times, and each
    // live-refresh tick costs a single call rather than eight.
    // `silent` = live-refresh tick — keep showing current values instead of
    // flashing skeletons on every interval.
    const fetchDashboard = useCallback(({ silent = false } = {}) => {
        const params = {};
        if (dateRange.start && dateRange.end) {
            params.date_from = dateRange.start;
            params.date_to = dateRange.end;
        }
        if (contextFilters.company_id) params.company_id = contextFilters.company_id;
        if (contextFilters.branch_id) params.branch_id = contextFilters.branch_id;

        const startLoading = () => {
            setLoading(true); setLoadingRecentSales(true); setLoadingRecentPurchases(true);
            setLoadingTrend(true); setLoadingReorder(true); setLoadingExpiry(true);
            setLoadingTopCustomers(true); setLoadingTopSuppliers(true);
        };
        const stopLoading = () => {
            setLoading(false); setLoadingRecentSales(false); setLoadingRecentPurchases(false);
            setLoadingTrend(false); setLoadingReorder(false); setLoadingExpiry(false);
            setLoadingTopCustomers(false); setLoadingTopSuppliers(false);
        };

        if (!silent) startLoading();
        axios
            .get('api/pos/dashboard', { params })
            .then((res) => {
                const d = res.data.data || {};
                setStats(d.stats ?? null);
                setRecentSales(d.recent_sales || []);
                setRecentPurchases(d.recent_purchases || []);
                setTrend(d.monthly_sales_trend ?? null);
                setReorderAlerts(d.stock_reorder_alerts || []);
                setExpiryAlerts(d.expiry_alerts || []);
                setTopCustomers(d.top_customers || []);
                setTopSuppliers(d.top_suppliers || []);
            })
            .catch(() => {
                setStats(null); setRecentSales([]); setRecentPurchases([]);
                setTrend(null); setReorderAlerts([]); setExpiryAlerts([]);
                setTopCustomers([]); setTopSuppliers([]);
            })
            .finally(() => { if (!silent) stopLoading(); });
    }, [dateRange.start, dateRange.end, contextFilters.company_id, contextFilters.branch_id]);

    useEffect(() => {
        fetchDashboard();
    }, [fetchDashboard]);

    // Company live-refresh — silently reload every widget on the tick.
    useLiveRefresh(() => fetchDashboard({ silent: true }));

    const renderMoney = (amount) => {
        if (amount == null) return '—';
        return formatCurrency(amount, currencyCode);
    };

    const renderCount = (count) => {
        if (count == null) return '—';
        return count.toLocaleString(locale === 'ar' ? 'ar-EG' : undefined);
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
            label: t('Status'),
            options: [
                { value: 'out_of_stock', label: t('Out of Stock') },
                { value: 'low_stock', label: t('Low Stock') },
            ],
        },
    ], []);

    const expiryFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'status',
            label: t('Urgency'),
            options: [
                { value: 'critical', label: t('Critical (≤7d)') },
                { value: 'warning', label: t('Warning (≤14d)') },
                { value: 'notice', label: t('Notice (≤30d)') },
            ],
        },
    ], []);

    const salesFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'payment_status',
            label: t('Payment Status'),
            options: [
                { value: 'paid', label: t('Paid') },
                { value: 'partial', label: t('Partial') },
                { value: 'unpaid', label: t('Unpaid') },
                { value: 'credit', label: t('Credit') },
            ],
        },
    ], []);

    const purchaseFilterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'payment_status',
            label: t('Payment Status'),
            options: [
                { value: 'paid', label: t('Paid') },
                { value: 'partial', label: t('Partial') },
                { value: 'unpaid', label: t('Unpaid') },
                { value: 'credit', label: t('Credit') },
            ],
        },
    ], []);

    const hasRange = !!(dateRange.start && dateRange.end);
    const overviewLabel = hasRange
        ? t('Overview: {start} — {end}', { start: formatDate(dateRange.start), end: formatDate(dateRange.end) })
        : t("Today's Overview");
    // Server-measured deltas: today vs yesterday, or range vs the equal
    // window before it — the label states which baseline is in use.
    const deltaLabel = hasRange ? t('vs prior period') : t('vs yesterday');
    const deltas = stats?.deltas ?? {};

    return (
        <div className="space-y-6">
            {/* Mobile hero — on small screens the whole top block (heading,
                filters and summary figures) sits inside one light-blue
                banner that bleeds to the screen edges, app-style. At lg it
                collapses back to a transparent wrapper and the desktop
                layout is unchanged. */}
            <div className="-mx-4 -mt-4 space-y-4 rounded-b-3xl bg-gradient-to-br from-sky-400 via-sky-500 to-blue-600 px-4 pb-5 pt-5 shadow-lg shadow-sky-500/25 dark:from-sky-600 dark:via-blue-600 dark:to-blue-800 dark:shadow-sky-900/40 lg:mx-0 lg:mt-0 lg:space-y-6 lg:rounded-none lg:bg-none lg:p-0 lg:shadow-none">
                <div className="flex items-start justify-between flex-wrap gap-4">
                    <div>
                        <h2 className="text-xl font-bold text-white lg:text-gray-800 lg:dark:text-white">{t('POS Dashboard')}</h2>
                        <p className="text-sky-100 lg:text-gray-500 lg:dark:text-slate-400 text-sm mt-1">
                            {t('Sales, purchases, and expense overview')}
                            {stats?.today && !hasRange && (
                                <span className="ms-2 text-sky-200 lg:text-gray-400 lg:dark:text-slate-500">· {formatDate(stats.today)}</span>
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
                    hero
                />

                {/* Summary tiles — mobile only; the "Today's Overview" grid
                    below carries the same figures on desktop. */}
                <div className="lg:hidden text-white">
                    <div className="flex items-baseline justify-between gap-3">
                        <h3 className="text-sm font-bold uppercase tracking-wider">
                            {hasRange ? t('Summary') : t("Today's Summary")}
                        </h3>
                        <span className="text-[11px] font-medium text-sky-100">
                            {hasRange
                                ? `${formatDate(dateRange.start)} — ${formatDate(dateRange.end)}`
                                : (stats?.today ? formatDate(stats.today) : '')}
                        </span>
                    </div>
                    <div className="mt-4 kpi-grid">
                        {[
                            { label: t('Sales'), value: stats?.net_today_sales },
                            { label: t('Paid Sales'), value: stats?.today_paid_sales },
                            { label: t('Credit Sales'), value: stats?.today_credit_sales },
                            { label: t('Sale Return'), value: stats?.today_sale_return },
                        ].map((item) => (
                            <SummaryTile key={item.label} label={item.label} value={renderMoney(item.value)} loading={loading} />
                        ))}
                    </div>
                </div>
            </div>

            {/* Today's overview (or range overview when filtered) —
                desktop only; the summary banner above renders the same
                four figures on mobile. */}
            <div className="hidden lg:block">
                <h3 className="text-sm font-semibold text-gray-600 dark:text-slate-300 uppercase tracking-wide mb-3 flex items-center gap-2">
                    <CalendarDays className="w-4 h-4" />
                    {overviewLabel}
                </h3>
                <div className="kpi-grid">
                    <KpiCard
                        title={hasRange ? t('Sales') : t("Today's Sales")}
                        value={renderMoney(stats?.net_today_sales)}
                        subtitle={t('{count} transactions', { count: renderCount(stats?.today_sales_count) })}
                        tooltip={t('Net of returns — Gross {gross}, Returns {returns}', { gross: renderMoney(stats?.today_sales), returns: renderMoney(stats?.today_sale_return) })}
                        icon={TrendingUp}
                        color="indigo"
                        loading={loading}
                        trend={deltas.net_sales}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={hasRange ? t('Paid Sales') : t("Today's Paid Sales")}
                        value={renderMoney(stats?.today_paid_sales)}
                        icon={Banknote}
                        color="green"
                        loading={loading}
                        trend={deltas.paid_sales}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={hasRange ? t('Credit Sales') : t("Today's Credit Sales")}
                        value={renderMoney(stats?.today_credit_sales)}
                        icon={CreditCard}
                        color="blue"
                        loading={loading}
                        trend={deltas.credit_sales}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                    <KpiCard
                        title={hasRange ? t('Sale Return') : t("Today's Sale Return")}
                        value={renderMoney(stats?.today_sale_return)}
                        icon={Undo2}
                        color="red"
                        loading={loading}
                        trend={deltas.sale_return}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                </div>
            </div>

            {/* Today's purchases */}
            <div>
                <div className="kpi-grid">
                    <KpiCard
                        title={hasRange ? t('Purchases') : t("Today's Purchases")}
                        value={renderMoney(stats?.today_purchases)}
                        subtitle={t('{count} orders', { count: renderCount(stats?.today_purchases_count) })}
                        icon={Package}
                        color="purple"
                        loading={loading}
                        trend={deltas.purchases}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={hasRange ? t('Paid Purchases') : t("Today's Paid Purchases")}
                        value={renderMoney(stats?.today_paid_purchases)}
                        icon={Banknote}
                        color="green"
                        loading={loading}
                        trend={deltas.paid_purchases}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={hasRange ? t('Credit Purchases') : t("Today's Credit Purchases")}
                        value={renderMoney(stats?.today_credit_purchases)}
                        icon={CreditPurchase}
                        color="amber"
                        loading={loading}
                        trend={deltas.credit_purchases}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                    <KpiCard
                        title={hasRange ? t('Purchase Return') : t("Today's Purchase Return")}
                        value={renderMoney(stats?.today_purchase_return)}
                        icon={PurchaseReturn}
                        color="red"
                        loading={loading}
                        trend={deltas.purchase_return}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                </div>
            </div>

            {/* Monthly Sales Trend Chart */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 sm:p-6">
                <div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-4 sm:-mt-6 -mx-4 sm:-mx-6 mb-4" />
                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-1">
                    {t("This Month's Sales")}
                </h3>
                {trend?.month && (
                    <p className="text-xs text-gray-400 dark:text-slate-500 mb-4">{formatMonthYear(trend.month)}</p>
                )}
                {loadingTrend ? (
                    <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                        {t('Loading chart...')}
                    </div>
                ) : trend?.series?.length > 0 ? (
                    <LineChart data={trend.series} height={350} />
                ) : (
                    <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                        {t('No sales data for this month.')}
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
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Top 5 Customers')}</h3>
                        </div>
                        {topCustomers.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                                {t('By Revenue')}
                            </span>
                        )}
                    </div>
                    <div className="p-4">
                        {loadingTopCustomers ? (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                {t('Loading...')}
                            </div>
                        ) : topCustomers.length > 0 ? (
                            <PieChart data={topCustomers} height={350} />
                        ) : (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                {t('No customer sales data yet.')}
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
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Top 5 Suppliers')}</h3>
                        </div>
                        {topSuppliers.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300">
                                {t('By Spend')}
                            </span>
                        )}
                    </div>
                    <div className="p-4">
                        {loadingTopSuppliers ? (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                {t('Loading...')}
                            </div>
                        ) : topSuppliers.length > 0 ? (
                            <PieChart data={topSuppliers} height={350} />
                        ) : (
                            <div className="flex items-center justify-center text-sm text-slate-400 h-[220px] sm:h-[350px]">
                                {t('No supplier purchase data yet.')}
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
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Recent Sales')}</h3>
                    </div>
                    {recentSales.length > 0 && (
                        <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">
                            {t('Last {count} sales', { count: recentSales.length })}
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
                    emptyMessage={t('No sales recorded yet.')}
                    columns={[
                        {
                            key: 'invoice_no',
                            label: t('Invoice'),
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.invoice_no}</span>,
                        },
                        {
                            key: 'date',
                            label: t('Date'),
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.date)}</span>,
                            exportValue: (row) => row.date,
                        },
                        {
                            key: 'customer',
                            label: t('Customer'),
                            sortable: true,
                            render: (row) => <span className="text-gray-700 dark:text-slate-300">{row.customer}</span>,
                        },
                        {
                            key: 'branch',
                            label: t('Branch'),
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                            exportValue: (row) => row.branch || '',
                        },
                        {
                            key: 'grand_total',
                            label: t('Total'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{renderMoney(row.grand_total)}</span>,
                            exportValue: (row) => row.grand_total,
                        },
                        {
                            key: 'amount_paid',
                            label: t('Paid'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-green-600 dark:text-green-400">{renderMoney(row.amount_paid)}</span>,
                            exportValue: (row) => row.amount_paid,
                        },
                        {
                            key: 'balance_due',
                            label: t('Balance'),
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
                            label: t('Status'),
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
                                return <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded capitalize ${cls}`}>{t(status)}</span>;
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
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Recent Purchases')}</h3>
                    </div>
                    {recentPurchases.length > 0 && (
                        <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300">
                            {t('Last {count} purchases', { count: recentPurchases.length })}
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
                    emptyMessage={t('No purchases recorded yet.')}
                    columns={[
                        {
                            key: 'po_number',
                            label: t('PO Number'),
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.po_number}</span>,
                        },
                        {
                            key: 'date',
                            label: t('Date'),
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.date)}</span>,
                            exportValue: (row) => row.date,
                        },
                        {
                            key: 'supplier',
                            label: t('Supplier'),
                            sortable: true,
                            render: (row) => <span className="text-gray-700 dark:text-slate-300">{row.supplier}</span>,
                        },
                        {
                            key: 'branch',
                            label: t('Branch'),
                            sortable: true,
                            className: 'whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                            exportValue: (row) => row.branch || '',
                        },
                        {
                            key: 'grand_total',
                            label: t('Total'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{renderMoney(row.grand_total)}</span>,
                            exportValue: (row) => row.grand_total,
                        },
                        {
                            key: 'total_paid',
                            label: t('Paid'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-green-600 dark:text-green-400">{renderMoney(row.total_paid)}</span>,
                            exportValue: (row) => row.total_paid,
                        },
                        {
                            key: 'balance_due',
                            label: t('Balance'),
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
                            label: t('Status'),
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
                                return <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded capitalize ${cls}`}>{t(status)}</span>;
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
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Stock Reorder Alerts')}</h3>
                        </div>
                        {reorderAlerts.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                                {reorderAlerts.length === 1 ? t('1 item') : t('{count} items', { count: reorderAlerts.length })}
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
                        emptyMessage={t('All stock levels are healthy.')}
                        columns={[
                            {
                                key: 'name',
                                label: t('Product'),
                                sortable: true,
                                render: (row) => (
                                    <div>
                                        <div className="font-medium text-gray-800 dark:text-slate-200">{row.name}</div>
                                        <div className="text-xs text-slate-400 dark:text-slate-500">{row.sku} · {row.category || t('Uncategorized')}</div>
                                    </div>
                                ),
                            },
                            {
                                key: 'branch',
                                label: t('Branch'),
                                sortable: true,
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                                exportValue: (row) => row.branch || '',
                            },
                            {
                                key: 'on_hand',
                                label: t('On Hand'),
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
                                label: t('Reorder'),
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatAmount(row.reorder_level)}</span>,
                                exportValue: (row) => row.reorder_level,
                            },
                            {
                                key: 'suggested_order',
                                label: t('Suggest'),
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
                            <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Expiry Alerts')}</h3>
                        </div>
                        {expiryAlerts.length > 0 && (
                            <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">
                                {expiryAlerts.length === 1 ? t('1 batch') : t('{count} batches', { count: expiryAlerts.length })}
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
                        emptyMessage={t('No batches expiring soon.')}
                        columns={[
                            {
                                key: 'product_name',
                                label: t('Product'),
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
                                label: t('Batch'),
                                sortable: true,
                                render: (row) => <span className="font-mono text-xs text-slate-500 dark:text-slate-400">{row.batch_number}</span>,
                            },
                            {
                                key: 'branch',
                                label: t('Branch'),
                                sortable: true,
                                className: 'whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.branch || '—'}</span>,
                                exportValue: (row) => row.branch || '',
                            },
                            {
                                key: 'current_quantity',
                                label: t('Qty'),
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatAmount(row.current_quantity)}</span>,
                                exportValue: (row) => row.current_quantity,
                            },
                            {
                                key: 'expiry_date',
                                label: t('Expires'),
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => <span className="text-slate-500 dark:text-slate-400">{formatDate(row.expiry_date)}</span>,
                                exportValue: (row) => row.expiry_date,
                            },
                            {
                                key: 'days_left',
                                label: t('Days'),
                                sortable: true,
                                className: 'text-right whitespace-nowrap',
                                render: (row) => (
                                    <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded ${
                                        row.status === 'critical' ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                                        : row.status === 'warning' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                                        : 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300'
                                    }`}>
                                        {t('{days}d', { days: row.days_left })}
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
