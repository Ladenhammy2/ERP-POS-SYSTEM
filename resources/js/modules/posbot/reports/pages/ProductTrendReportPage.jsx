import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, BarChart, LineChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useT, useToast, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    TrendingUp, TrendingDown, Package, Sparkles, PackageX, Minus,
    Tag, Layers, Boxes, ArrowUpRight,
} from 'lucide-react';

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
];

const DIRECTION_OPTIONS = [
    { value: 'RISING', label: t('Rising') },
    { value: 'STABLE', label: t('Stable') },
    { value: 'FALLING', label: t('Falling') },
    { value: 'NEW', label: t('New') },
    { value: 'LOST', label: t('Lost') },
];

const BREAKDOWN_TABS = [
    { key: 'all', label: t('All Products'), icon: Boxes },
    { key: 'rising', label: t('Rising'), icon: TrendingUp },
    { key: 'falling', label: t('Falling'), icon: TrendingDown },
    { key: 'new', label: t('New'), icon: Sparkles },
    { key: 'lost', label: t('Lost'), icon: PackageX },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
];

const BREAKDOWN_ENDPOINTS = {
    category: 'api/product-trend-reports/by-category',
    brand: 'api/product-trend-reports/by-brand',
};

const DIRECTION_BADGE = {
    RISING: { label: t('Rising'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    FALLING: { label: t('Falling'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    STABLE: { label: t('Stable'), className: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300' },
    NEW: { label: t('New'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    LOST: { label: t('Lost'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
};

const TAB_DIRECTION = { rising: 'RISING', falling: 'FALLING', new: 'NEW', lost: 'LOST' };

function DirectionBadge({ value }) {
    const t = useT();
    const cfg = DIRECTION_BADGE[value] || DIRECTION_BADGE.STABLE;
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cfg.className}`}>{t(cfg.label)}</span>;
}

export default function ProductTrendReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [branchId, setBranchId] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [brandId, setBrandId] = useState('');
    const [productId, setProductId] = useState('');
    const [direction, setDirection] = useState('');
    const [groupBy, setGroupBy] = useState('daily');


    const [activeBreakdownTab, setActiveBreakdownTab] = useState('all');

    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    const buildParams = useCallback(() => {
        const params = { group_by: groupBy };
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId) params.branch_id = branchId;
        if (categoryId) params.category_id = categoryId;
        if (brandId) params.brand_id = brandId;
        if (productId) params.product_id = productId;
        return params;
    }, [dateRange, branchId, categoryId, brandId, productId, groupBy]);

    const itemsTable = useServerTable('api/product-trend-reports/items', {
        baseParams: {
            ...buildParams(),
            direction: TAB_DIRECTION[activeBreakdownTab] || direction || undefined,
        },
        defaultSort: 'qty_change',
        defaultDir: 'desc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/product-trend-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load trend summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/product-trend-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));
    }, [buildParams, toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'category_id', label: t('Category'), asyncOptions: { endpoint: 'api/product-categories/search', resolveEndpoint: (id) => `api/product-categories/${id}/lookup`, valueKey: 'id', labelKey: 'name', serverSearch: true } },
        { key: 'brand_id', label: t('Brand'), asyncOptions: { endpoint: 'api/product-brands/search', resolveEndpoint: (id) => `api/product-brands/${id}/lookup`, valueKey: 'id', labelKey: 'name', serverSearch: true } },
        PRODUCT_FILTER,
        { key: 'direction', label: t('Direction'), options: DIRECTION_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        product_id: productId ? String(productId) : '',
        direction,
    }), [branchId, categoryId, brandId, productId, direction]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setProductId(values.product_id || '');
        setDirection(values.direction || '');
    }, []);

    // Direction filtering and tab slicing are applied server-side via the
    // itemsTable baseParams (tab direction overrides the direction filter).

    // --- Columns ---
    const itemColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category}</span> },
        { key: 'brand', label: t('Brand'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.brand}</span> },
        { key: 'qty_current', label: t('Qty (Current)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatAmount(row.qty_current)}</span> },
        { key: 'qty_prior', label: t('Qty (Prior)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_prior)}</span> },
        { key: 'qty_change', label: t('Change'), sortable: true, className: 'text-right', render: (row) => {
            const v = row.qty_change;
            const cls = v > 0 ? 'text-green-600 dark:text-green-400' : v < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400';
            return <span className={`font-medium whitespace-nowrap ${cls}`}>{v > 0 ? '+' : ''}{formatAmount(v)}</span>;
        } },
        { key: 'trend_pct', label: t('Change %'), sortable: true, className: 'text-right', render: (row) => {
            if (row.trend_pct === null || row.trend_pct === undefined) return <span className="text-slate-400">—</span>;
            const v = row.trend_pct;
            const cls = v > 0 ? 'text-green-600 dark:text-green-400' : v < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400';
            return <span className={`font-medium whitespace-nowrap ${cls}`}>{v > 0 ? '+' : ''}{v.toFixed(1)}%</span>;
        } },
        { key: 'velocity', label: t('Units/Day'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.velocity)}</span> },
        { key: 'revenue_current', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.revenue_current, currencyCode)}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => {
            const low = row.direction === 'RISING' && row.on_hand <= 0;
            return <span className={`whitespace-nowrap ${low ? 'font-medium text-red-600 dark:text-red-400' : ''}`}>{formatAmount(row.on_hand)}</span>;
        } },
        { key: 'last_sale_date', label: t('Last Sale'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.last_sale_date ? formatDate(row.last_sale_date) : '—'}</span> },
        { key: 'direction', label: t('Trend'), sortable: true, className: 'text-center', render: (row) => <DirectionBadge value={row.direction} /> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const breakdownColumns = useMemo(() => [
        { key: 'name', label: t('Name'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.name}</span> },
        { key: 'products_tracked', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'rising_count', label: t('Rising'), sortable: true, className: 'text-center', render: (row) => <span className={row.rising_count > 0 ? 'font-medium text-green-600 dark:text-green-400' : ''}>{row.rising_count}</span> },
        { key: 'falling_count', label: t('Falling'), sortable: true, className: 'text-center', render: (row) => <span className={row.falling_count > 0 ? 'font-medium text-red-600 dark:text-red-400' : ''}>{row.falling_count}</span> },
        { key: 'new_count', label: t('New'), sortable: true, className: 'text-center', render: (row) => <span className={row.new_count > 0 ? 'font-medium text-blue-600 dark:text-blue-400' : ''}>{row.new_count}</span> },
        { key: 'qty_current', label: t('Qty (Current)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_current)}</span> },
        { key: 'qty_prior', label: t('Qty (Prior)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_prior)}</span> },
        { key: 'qty_change', label: t('Change'), sortable: true, className: 'text-right', render: (row) => {
            const v = row.qty_change;
            const cls = v > 0 ? 'text-green-600 dark:text-green-400' : v < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400';
            return <span className={`font-medium whitespace-nowrap ${cls}`}>{v > 0 ? '+' : ''}{formatAmount(v)}</span>;
        } },
        { key: 'change_pct', label: t('Change %'), sortable: true, className: 'text-right', render: (row) => {
            if (row.change_pct === null || row.change_pct === undefined) return <span className="text-slate-400">—</span>;
            const v = row.change_pct;
            const cls = v > 0 ? 'text-green-600 dark:text-green-400' : v < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400';
            return <span className={`font-medium whitespace-nowrap ${cls}`}>{v > 0 ? '+' : ''}{v.toFixed(1)}%</span>;
        } },
        { key: 'revenue_current', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.revenue_current, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    // --- Totals ---
    const itemTotals = useMemo(() => ({
        qty_current: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_current, 0)),
        qty_prior: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_prior, 0)),
        qty_change: (rows) => {
            const v = rows.reduce((s, r) => s + r.qty_change, 0);
            return `${v > 0 ? '+' : ''}${formatAmount(v)}`;
        },
        revenue_current: (rows) => formatCurrency(rows.reduce((s, r) => s + r.revenue_current, 0), currencyCode),
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
    }), [formatCurrency, formatAmount, currencyCode]);

    const breakdownTotals = useMemo(() => ({
        products_tracked: (rows) => rows.reduce((s, r) => s + r.products_tracked, 0),
        rising_count: (rows) => rows.reduce((s, r) => s + r.rising_count, 0),
        falling_count: (rows) => rows.reduce((s, r) => s + r.falling_count, 0),
        new_count: (rows) => rows.reduce((s, r) => s + r.new_count, 0),
        qty_current: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_current, 0)),
        qty_prior: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_prior, 0)),
        qty_change: (rows) => {
            const v = rows.reduce((s, r) => s + r.qty_change, 0);
            return `${v > 0 ? '+' : ''}${formatAmount(v)}`;
        },
        revenue_current: (rows) => formatCurrency(rows.reduce((s, r) => s + r.revenue_current, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'category':
                return <DataTable card={false} title={t('Trend by Category')} columns={breakdownColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-trend-by-category" emptyMessage={t('No category data.')} totals={breakdownTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title={t('Trend by Brand')} columns={breakdownColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-trend-by-brand" emptyMessage={t('No brand data.')} totals={breakdownTotals} showAddedOn={false} />;
            default: {
                const label = BREAKDOWN_TABS.find((t) => t.key === activeBreakdownTab)?.label || 'Products';
                return <DataTable card={false} {...itemsTable.tableProps} title={t('Trending Products — {label}', { label })} columns={itemColumns} permissions={permissions} exportFilename={`product-trend-${activeBreakdownTab}`} emptyMessage={t('No products matched in this period.')} totals={itemTotals} showAddedOn={false} />;
            }
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Trending Products Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Products gaining or losing sales momentum — the selected period is compared against the equal period immediately before it')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker startDate={dateRange.start} endDate={dateRange.end} onChange={(start, end) => setDateRange({ start, end })} />
                    <div className="flex items-center gap-2">
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Group By')}</label>
                        <select value={groupBy} onChange={(e) => setGroupBy(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                            {GROUP_BY_OPTIONS.map((o) => <option key={o.value} value={o.value}>{t(o.label)}</option>)}
                        </select>
                    </div>
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:product-trend" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Products Tracked')} value={summary?.products_tracked ?? '—'} icon={Package} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Rising')} value={summary?.rising_count ?? '—'} icon={TrendingUp} color="green" loading={loadingSummary} />
                <KpiCard title={t('Falling')} value={summary?.falling_count ?? '—'} icon={TrendingDown} color="red" loading={loadingSummary} />
                <KpiCard title={t('New')} value={summary?.new_count ?? '—'} icon={Sparkles} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Lost')} value={summary?.lost_count ?? '—'} icon={PackageX} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Stable')} value={summary?.stable_count ?? '—'} icon={Minus} color="slate" loading={loadingSummary} />
            </div>

            {/* Top gainer banner */}
            {summary?.top_gainer && (
                <div className="flex items-center gap-3 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-xl px-4 py-3">
                    <ArrowUpRight className="w-5 h-5 text-green-600 dark:text-green-400" />
                    <p className="text-sm text-green-800 dark:text-green-300">
                        <span className="font-semibold">{t('Top gainer:')}</span> {summary.top_gainer}
                        <span className="font-medium"> (+{formatAmount(summary.top_gainer_change)} {t('units')}</span>
                        {summary.overall_change_pct !== null && summary.overall_change_pct !== undefined && (
                            <span className="text-green-600 dark:text-green-400"> · {t('overall volume')} {summary.overall_change_pct >= 0 ? '+' : ''}{summary.overall_change_pct.toFixed(1)}%</span>
                        )}
                        <span>)</span>
                    </p>
                </div>
            )}

            {/* Charts Row 1: Direction Distribution + Velocity Trend */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Trend Direction')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.direction_distribution?.length > 0 ? <PieChart data={charts.direction_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Sales Velocity — Top 5 Products (Qty over Time)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.velocity_trend?.length > 0 ? <LineChart data={charts.velocity_trend} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2: Top Gainers + Top Losers */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 Gainers (Units Gained)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_gainers?.length > 0 ? <BarChart data={charts.top_gainers} color="#22c55e" height={300} seriesName={t('Units Gained')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 Losers (Units Lost)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_losers?.length > 0 ? <BarChart data={charts.top_losers} color="#ef4444" height={300} seriesName={t('Units Lost')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Breakdown Tables — Tabbed */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="border-b border-slate-200 dark:border-slate-700">
                    <nav className="flex gap-1 overflow-x-auto px-2">
                        {BREAKDOWN_TABS.map((tab) => {
                            const Icon = tab.icon;
                            const isActive = activeBreakdownTab === tab.key;
                            return (
                                <button key={tab.key} onClick={() => setActiveBreakdownTab(tab.key)}
                                    className={`inline-flex items-center gap-2 px-4 py-3 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${isActive ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'}`}>
                                    <Icon className="w-4 h-4" />{t(tab.label)}
                                </button>
                            );
                        })}
                    </nav>
                </div>
                <div className="p-4">{renderBreakdownTable()}</div>
            </div>
        </div>
    );
}
