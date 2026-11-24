import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Layers, PackageCheck, AlertTriangle, Clock, HelpCircle,
    DollarSign, TrendingDown, AlertCircle, Package,
    Building2, Calendar,
} from 'lucide-react';

const STATUS_OPTIONS = [
    { value: 'ACTIVE', label: t('Active') },
    { value: 'EXPIRED', label: t('Expired') },
    { value: 'DEPLETED', label: t('Depleted') },
];

const EXPIRY_STATUS_OPTIONS = [
    { value: 'expired', label: t('Expired') },
    { value: 'expiring_soon', label: t('Expiring Soon (≤30d)') },
    { value: 'expiring_mid', label: t('Expiring Mid (31-90d)') },
    { value: 'safe', label: t('Safe (>90d)') },
    { value: 'no_expiry', label: t('No Expiry') },
];

const STATUS_BADGE = {
    ACTIVE: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    EXPIRED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    DEPLETED: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

const EXPIRY_BADGE = {
    'Expired': 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    'Expiring Soon': 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    'Expiring Mid': 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    'Safe': 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    'No Expiry': 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

const BREAKDOWN_TABS = [
    { key: 'product', label: t('By Product'), icon: Package },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/batch-expiry-reports/by-product',
    branch: 'api/batch-expiry-reports/by-branch',
};

export default function BatchExpiryReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    // Filter state
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [status, setStatus] = useState('');
    const [expiryStatus, setExpiryStatus] = useState('');
    const [productId, setProductId] = useState('');
    const [branchId, setBranchId] = useState('');

    // Active breakdown tab
    const [activeBreakdownTab, setActiveBreakdownTab] = useState('product');

    // Report data state
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    // Loading state
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (status) params.status = status;
        if (expiryStatus) params.expiry_status = expiryStatus;
        if (productId) params.product_id = productId;
        if (branchId) params.branch_id = branchId;
        return params;
    }, [dateRange, status, expiryStatus, productId, branchId]);

    const detailsTable = useServerTable('api/batch-expiry-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'expiry_date',
        defaultDir: 'asc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/batch-expiry-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load batch summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/batch-expiry-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

    }, [buildParams, toast]);

    useEffect(() => {
        fetchAll();
    }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    // Shared FilterDropdown config
    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        PRODUCT_FILTER,
        {
            key: 'status',
            label: t('Batch Status'),
            options: STATUS_OPTIONS,
        },
        {
            key: 'expiry_status',
            label: t('Expiry Status'),
            options: EXPIRY_STATUS_OPTIONS,
        },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        product_id: productId ? String(productId) : '',
        status,
        expiry_status: expiryStatus,
    }), [branchId, productId, status, expiryStatus]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setProductId(values.product_id || '');
        setStatus(values.status || '');
        setExpiryStatus(values.expiry_status || '');
    }, []);

    // --- DataTable columns ---

    const productColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div>
                <span className="font-medium whitespace-nowrap">{row.product_name}</span>
                <div className="text-xs text-slate-400">{row.category}</div>
            </div>
        ) },
        { key: 'sku', label: t('SKU'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'batch_count', label: t('Batches'), sortable: true, className: 'text-center' },
        {
            key: 'total_current_quantity', label: t('Current Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_current_quantity)}</span>,
        },
        {
            key: 'total_stock_value', label: t('Stock Value'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_stock_value, currencyCode)}</span>,
        },
        {
            key: 'nearest_expiry_date', label: t('Nearest Expiry'), sortable: true,
            render: (row) => row.nearest_expiry_date ? <span className="whitespace-nowrap">{formatDate(row.nearest_expiry_date)}</span> : <span className="text-slate-400">—</span>,
        },
        {
            key: 'expired_quantity', label: t('Expired Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.expired_quantity > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatAmount(row.expired_quantity)}</span>,
        },
        {
            key: 'expiring_soon_quantity', label: t('Expiring Soon'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.expiring_soon_quantity > 0 ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-slate-400'}`}>{formatAmount(row.expiring_soon_quantity)}</span>,
        },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'batch_count', label: t('Batches'), sortable: true, className: 'text-center' },
        {
            key: 'total_current_quantity', label: t('Current Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_current_quantity)}</span>,
        },
        {
            key: 'total_stock_value', label: t('Stock Value'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_stock_value, currencyCode)}</span>,
        },
        {
            key: 'expired_quantity', label: t('Expired Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.expired_quantity > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatAmount(row.expired_quantity)}</span>,
        },
        {
            key: 'expiring_soon_quantity', label: t('Expiring Soon'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.expiring_soon_quantity > 0 ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-slate-400'}`}>{formatAmount(row.expiring_soon_quantity)}</span>,
        },
    ], [formatCurrency, formatAmount, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'batch_number', label: t('Batch No'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.batch_number}</span> },
        { key: 'product', label: t('Product'), sortable: true, render: (row) => (
            <div>
                <span className="font-medium whitespace-nowrap">{row.product?.name || '—'}</span>
                <div className="text-xs text-slate-400 font-mono">{row.product?.sku || ''}</div>
            </div>
        ) },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        {
            key: 'mfg_date', label: t('Mfg Date'), sortable: true,
            render: (row) => row.mfg_date ? <span className="whitespace-nowrap">{formatDate(row.mfg_date)}</span> : <span className="text-slate-400">—</span>,
        },
        {
            key: 'expiry_date', label: t('Expiry Date'), sortable: true,
            render: (row) => row.expiry_date ? <span className="whitespace-nowrap">{formatDate(row.expiry_date)}</span> : <span className="text-slate-400">—</span>,
        },
        {
            key: 'days_until_expiry', label: t('Days Left'), sortable: true, className: 'text-right',
            render: (row) => {
                if (row.days_until_expiry === null) return <span className="text-slate-400">—</span>;
                const d = row.days_until_expiry;
                const cls = d < 0 ? 'text-red-600 dark:text-red-400 font-bold' : d <= 30 ? 'text-amber-600 dark:text-amber-400 font-medium' : d <= 90 ? 'text-blue-600 dark:text-blue-400' : 'text-green-600 dark:text-green-400';
                return <span className={`whitespace-nowrap ${cls}`}>{d < 0 ? t('{n}d ago', { n: Math.abs(d) }) : t('{n}d', { n: d })}</span>;
            },
        },
        {
            key: 'expiry_status_label', label: t('Expiry Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${EXPIRY_BADGE[row.expiry_status_label] || EXPIRY_BADGE['No Expiry']}`}>{t(row.expiry_status_label)}</span>,
        },
        {
            key: 'initial_quantity', label: t('Initial Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.initial_quantity)}</span>,
        },
        {
            key: 'current_quantity', label: t('Current Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap font-medium">{formatAmount(row.current_quantity)}</span>,
        },
        {
            key: 'consumed_percentage', label: t('Consumed %'), sortable: true, className: 'text-right',
            render: (row) => (
                <div className="flex items-center justify-end gap-1.5 whitespace-nowrap">
                    <div className="w-16 h-1.5 bg-slate-200 dark:bg-slate-700 rounded-full overflow-hidden">
                        <div className={`h-full rounded-full ${row.consumed_percentage >= 100 ? 'bg-slate-400' : row.consumed_percentage >= 75 ? 'bg-amber-500' : 'bg-indigo-500'}`} style={{ width: `${Math.min(100, row.consumed_percentage)}%` }} />
                    </div>
                    <span className="text-xs text-slate-500">{row.consumed_percentage.toFixed(0)}%</span>
                </div>
            ),
        },
        {
            key: 'unit_cost', label: t('Unit Cost'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.unit_cost, currencyCode)}</span>,
        },
        {
            key: 'stock_value', label: t('Stock Value'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value, currencyCode)}</span>,
        },
        {
            key: 'status', label: t('Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.ACTIVE}`}>{t(row.status)}</span>,
        },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    // --- Totals ---
    const productTotals = useMemo(() => ({
        total_current_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_current_quantity, 0)),
        total_stock_value: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_stock_value, 0), currencyCode),
        batch_count: (rows) => rows.reduce((s, r) => s + r.batch_count, 0),
        expired_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.expired_quantity, 0)),
        expiring_soon_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.expiring_soon_quantity, 0)),
    }), [formatCurrency, formatAmount, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_current_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_current_quantity, 0)),
        total_stock_value: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_stock_value, 0), currencyCode),
        batch_count: (rows) => rows.reduce((s, r) => s + r.batch_count, 0),
        expired_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.expired_quantity, 0)),
        expiring_soon_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.expiring_soon_quantity, 0)),
    }), [formatCurrency, formatAmount, currencyCode]);

    const detailTotals = useMemo(() => ({
        initial_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.initial_quantity || 0), 0)),
        current_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.current_quantity || 0), 0)),
        stock_value: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.stock_value || 0), 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    // Row class helper for expired/expiring soon
    const detailRowClassName = useCallback((row) => {
        if (row.expiry_status_label === 'Expired' && parseFloat(row.current_quantity) > 0) {
            return 'bg-red-50 dark:bg-red-900/10';
        }
        if (row.expiry_status_label === 'Expiring Soon' && parseFloat(row.current_quantity) > 0) {
            return 'bg-amber-50 dark:bg-amber-900/10';
        }
        return '';
    }, []);

    // Render the active breakdown table
    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return (
                    <DataTable
                        card={false}
                        title={t('Batches by Product')}
                        columns={productColumns}
                        data={breakdowns.product || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="batches-by-product"
                        emptyMessage={t('No batch data available.')}
                        totals={productTotals}
                        showAddedOn={false}
                    />
                );
            case 'branch':
                return (
                    <DataTable
                        card={false}
                        title={t('Batches by Branch')}
                        columns={branchColumns}
                        data={breakdowns.branch || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="batches-by-branch"
                        emptyMessage={t('No branch data available.')}
                        totals={branchTotals}
                        showAddedOn={false}
                    />
                );
            default:
                return null;
        }
    };

    // Prepare monthly forecast bar chart data (value = total_qty expiring that month)
    const forecastChartData = useMemo(() => {
        if (!charts?.monthly_forecast) return [];
        return charts.monthly_forecast.map((m) => ({
            label: m.label,
            value: m.value,
        }));
    }, [charts]);

    return (
        <div className="space-y-6">
            {/* Page header with filters on the right */}
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Batch & Expiry Management')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track batch inventory, monitor expiry timelines, and identify at-risk stock before it expires')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                </div>
            </div>

            <FilterDropdown
                variant="section"
                storageKey="report-filters:batch-expiry"
                filters={filterConfig}
                values={filterValues}
                onChange={handleFilterChange}
                onClear={() => handleFilterChange({})}
            />

            {/* Primary KPI Cards — Batch Counts */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard
                    title={t('Total Batches')}
                    value={summary?.total_batches?.toLocaleString() ?? '—'}
                    icon={Layers}
                    color="indigo"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Active Batches')}
                    value={summary?.active_batches?.toLocaleString() ?? '—'}
                    icon={PackageCheck}
                    color="green"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Expired Batches')}
                    value={summary?.expired_batches?.toLocaleString() ?? '—'}
                    icon={AlertTriangle}
                    color="red"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Expiring Soon (≤30d)')}
                    value={summary?.expiring_soon_batches?.toLocaleString() ?? '—'}
                    icon={Clock}
                    color="amber"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('No Expiry Date')}
                    value={summary?.no_expiry_batches?.toLocaleString() ?? '—'}
                    icon={HelpCircle}
                    color="slate"
                    loading={loadingSummary}
                />
            </div>

            {/* Secondary KPIs — Stock Value */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Total Stock Value')}
                    value={summary ? formatCurrency(summary.total_stock_value, currencyCode) : '—'}
                    icon={DollarSign}
                    color="indigo"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Expired Stock Value')}
                    value={summary ? formatCurrency(summary.expired_stock_value, currencyCode) : '—'}
                    icon={TrendingDown}
                    color="red"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Expiring Soon Value')}
                    value={summary ? formatCurrency(summary.expiring_soon_stock_value, currencyCode) : '—'}
                    icon={AlertCircle}
                    color="amber"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Total Current Qty')}
                    value={summary ? formatAmount(summary.total_current_quantity) : '—'}
                    icon={Package}
                    color="blue"
                    loading={loadingSummary}
                />
            </div>

            {/* Charts Row 1: Expiry Status + Stock Value by Expiry Status */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Expiry Status Distribution')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.status_distribution?.length > 0 ? (
                        <PieChart data={charts.status_distribution} height={300} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Value by Expiry Status')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.value_distribution?.length > 0 ? (
                        <PieChart data={charts.value_distribution} height={300} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
            </div>

            {/* Charts Row 2: Monthly Forecast + Top Expiring Soon + Top Expired */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Monthly Expiry Forecast (Qty)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : forecastChartData.length > 0 && forecastChartData.some((d) => d.value > 0) ? (
                        <BarChart data={forecastChartData} color="#ef4444" height={300} seriesName="Qty" />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Expiring Soon (Qty)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_expiring_soon?.length > 0 ? (
                        <BarChart data={charts.top_expiring_soon} color="#f59e0b" height={300} seriesName="Qty" />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Expired (Qty)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_expired?.length > 0 ? (
                        <BarChart data={charts.top_expired} color="#dc2626" height={300} seriesName="Qty" />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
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
                                <button
                                    key={tab.key}
                                    onClick={() => setActiveBreakdownTab(tab.key)}
                                    className={`inline-flex items-center gap-2 px-4 py-3 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                        isActive
                                            ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                            : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                    }`}
                                >
                                    <Icon className="w-4 h-4" />
                                    {t(tab.label)}
                                </button>
                            );
                        })}
                    </nav>
                </div>
                <div className="p-4">
                    {renderBreakdownTable()}
                </div>
            </div>

            {/* Batch Details */}
            <DataTable
                title={t('Batch Details')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable={true}
                exportable={true}
                permissions={permissions}
                exportFilename="batch-details"
                emptyMessage={t('No batch records found.')}
                totals={detailTotals}
                rowClassName={detailRowClassName}
                showAddedOn={false}
            />
        </div>
    );
}
