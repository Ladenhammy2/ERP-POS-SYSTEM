import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, FilterDropdown, KpiCard, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    PackageX, Boxes, DollarSign, TrendingUp, Percent, AlertCircle,
    Tag, Layers, Building2,
} from 'lucide-react';

const DEAD_AFTER_OPTIONS = [
    { value: '30', label: '30 Days' },
    { value: '60', label: '60 Days' },
    { value: '90', label: '90 Days' },
    { value: '180', label: '180 Days' },
    { value: '365', label: '365 Days' },
];

const NEVER_SOLD_OPTIONS = [
    { value: '1', label: t('Yes') },
    { value: '0', label: 'No' },
];

const BREAKDOWN_TABS = [
    { key: 'items', label: t('Dead Stock Items'), icon: PackageX },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
];

const BREAKDOWN_ENDPOINTS = {
    category: 'api/dead-stock-reports/by-category',
    brand: 'api/dead-stock-reports/by-brand',
    branch: 'api/dead-stock-reports/by-branch',
};

const AGING_BADGE = {
    NEVER_SOLD: { label: t('Never Sold'), className: 'bg-slate-200 text-slate-700 dark:bg-slate-700 dark:text-slate-300' },
    CRITICAL: { label: t('Critical (180d+)'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    DEAD: { label: t('Dead'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
};

function AgingBadge({ value }) {
    const t = useT();
    const cfg = AGING_BADGE[value] || AGING_BADGE.DEAD;
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cfg.className}`}>{t(cfg.label)}</span>;
}

export default function DeadStockReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [asOf, setAsOf] = useState(() => new Date().toISOString().slice(0, 10));
    const [branchId, setBranchId] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [brandId, setBrandId] = useState('');
    const [productId, setProductId] = useState('');
    const [deadAfter, setDeadAfter] = useState('90');
    const [includeNeverSold, setIncludeNeverSold] = useState('1');


    const [activeBreakdownTab, setActiveBreakdownTab] = useState('items');

    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    const buildParams = useCallback(() => {
        const params = { as_of: asOf, dead_after: deadAfter, include_never_sold: includeNeverSold };
        if (branchId) params.branch_id = branchId;
        if (categoryId) params.category_id = categoryId;
        if (brandId) params.brand_id = brandId;
        if (productId) params.product_id = productId;
        return params;
    }, [asOf, deadAfter, includeNeverSold, branchId, categoryId, brandId, productId]);

    const itemsTable = useServerTable('api/dead-stock-reports/items', {
        baseParams: buildParams(),
        defaultSort: 'stock_value_cost',
        defaultDir: 'desc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/dead-stock-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load dead stock summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/dead-stock-reports/charts', { params })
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
        { key: 'dead_after', label: t('Dead After'), options: DEAD_AFTER_OPTIONS },
        { key: 'include_never_sold', label: t('Include Never Sold'), options: NEVER_SOLD_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        product_id: productId ? String(productId) : '',
        dead_after: deadAfter,
        include_never_sold: includeNeverSold,
    }), [branchId, categoryId, brandId, productId, deadAfter, includeNeverSold]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setProductId(values.product_id || '');
        setDeadAfter(values.dead_after || '90');
        setIncludeNeverSold(values.include_never_sold ?? '1');
    }, []);

    // --- Columns ---
    const itemColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category}</span> },
        { key: 'brand', label: t('Brand'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.brand}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatAmount(row.on_hand)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'last_sale_date', label: t('Last Sale'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.last_sale_date ? formatDate(row.last_sale_date) : <span className="text-slate-400">{t('Never')}</span>}</span> },
        { key: 'days_idle', label: t('Days Idle'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.days_idle >= 180 ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-400'}`}>{t('{n}d', { n: row.days_idle })}</span> },
        { key: 'qty_sold_year', label: t('Sold (12 mo)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_sold_year)}</span> },
        { key: 'last_purchase_date', label: t('Last Purchase'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.last_purchase_date ? formatDate(row.last_purchase_date) : '—'}</span> },
        { key: 'aging_class', label: t('Status'), sortable: true, className: 'text-center', render: (row) => <AgingBadge value={row.aging_class} /> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const breakdownColumns = useMemo(() => [
        { key: 'name', label: t('Name'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.name}</span> },
        { key: 'item_count', label: t('Dead Items'), sortable: true, className: 'text-center' },
        { key: 'total_quantity', label: t('Qty Stuck'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_quantity)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'never_sold_count', label: t('Never Sold'), sortable: true, className: 'text-center', render: (row) => <span className={row.never_sold_count > 0 ? 'font-medium text-amber-600 dark:text-amber-400' : ''}>{row.never_sold_count}</span> },
        { key: 'oldest_days_idle', label: t('Oldest Idle'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-red-600 dark:text-red-400">{t('{n}d', { n: row.oldest_days_idle })}</span> },
    ], [formatCurrency, formatAmount]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        ...breakdownColumns.slice(1),
    ], [breakdownColumns]);

    // --- Totals ---
    const itemTotals = useMemo(() => ({
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        qty_sold_year: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_sold_year, 0)),
    }), [formatCurrency, formatAmount, currencyCode]);

    const breakdownTotals = useMemo(() => ({
        item_count: (rows) => rows.reduce((s, r) => s + r.item_count, 0),
        total_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_quantity, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        never_sold_count: (rows) => rows.reduce((s, r) => s + r.never_sold_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'items':
                return <DataTable card={false} {...itemsTable.tableProps} title={t('Dead Stock Items')} columns={itemColumns} permissions={permissions} exportFilename="dead-stock-items" emptyMessage={t('No dead stock — nothing has been idle {days}+ days.', { days: deadAfter })} totals={itemTotals} showAddedOn={false} />;
            case 'category':
                return <DataTable card={false} title={t('Dead Stock by Category')} columns={breakdownColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="dead-stock-by-category" emptyMessage={t('No dead stock by category.')} totals={breakdownTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title={t('Dead Stock by Brand')} columns={breakdownColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="dead-stock-by-brand" emptyMessage={t('No dead stock by brand.')} totals={breakdownTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Dead Stock by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="dead-stock-by-branch" emptyMessage={t('No dead stock by branch.')} totals={breakdownTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Dead Stock Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Products sitting in stock with no sales for the selected period — capital tied up in items that are not moving')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex items-center gap-2">
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('As of')}</label>
                        <input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:dead-stock" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Dead Items')} value={summary?.dead_items ?? '—'} icon={PackageX} color="red" loading={loadingSummary} />
                <KpiCard title={t('Qty Stuck')} value={summary ? formatAmount(summary.dead_quantity) : '—'} icon={Boxes} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Capital Tied Up')} value={summary ? formatCurrency(summary.dead_value_cost, currencyCode) : '—'} icon={DollarSign} color="red" loading={loadingSummary} />
                <KpiCard title={t('Retail Value')} value={summary ? formatCurrency(summary.dead_value_retail, currencyCode) : '—'} icon={TrendingUp} color="blue" loading={loadingSummary} />
                <KpiCard title={t('% of Inventory')} value={summary ? `${formatAmount(summary.dead_pct_of_inventory)}%` : '—'} icon={Percent} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Never Sold')} value={summary?.never_sold_count ?? '—'} icon={AlertCircle} color="amber" loading={loadingSummary} />
            </div>

            {/* Charts Row 1: Aging Distribution + Dead Value by Category */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Inventory Aging Distribution (Value at Cost)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.aging_distribution?.length > 0 ? <PieChart data={charts.aging_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Dead Stock Value by Category')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.dead_value_by_category?.length > 0 ? <PieChart data={charts.dead_value_by_category} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2: Top 10 Dead by Value + Dead Value by Brand */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 Dead Stock by Value (Cost)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_dead_by_value?.length > 0 ? <BarChart data={charts.top_dead_by_value} color="#ef4444" height={300} currency={currencyCode} seriesName={t('Cost Value')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Dead Stock Value by Brand')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.dead_value_by_brand?.length > 0 ? <PieChart data={charts.dead_value_by_brand} height={300} />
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
