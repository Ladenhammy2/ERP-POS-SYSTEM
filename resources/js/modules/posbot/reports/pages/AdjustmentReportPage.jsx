import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    SlidersHorizontal, ArrowUpCircle, ArrowDownCircle, Package, TrendingUp,
    ClipboardList, FileCheck2, FileClock, Building2, ListTree,
} from 'lucide-react';

const REASON_OPTIONS = [
    { value: 'DAMAGED', label: t('Damaged') },
    { value: 'EXPIRED', label: t('Expired') },
    { value: 'FOUND', label: t('Found') },
    { value: 'SHRINKAGE', label: t('Shrinkage') },
    { value: 'INTERNAL_USE', label: t('Internal Use') },
    { value: 'CORRECTION', label: t('Correction') },
];

const DIRECTION_OPTIONS = [
    { value: 'ADD', label: t('Added') },
    { value: 'SUBTRACT', label: t('Removed') },
];

const STATUS_OPTIONS = [
    { value: 'draft', label: t('Draft') },
    { value: 'posted', label: t('Posted') },
    { value: 'cancelled', label: t('Cancelled') },
];

const REASON_BADGE = {
    DAMAGED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    EXPIRED: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    FOUND: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    SHRINKAGE: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400',
    INTERNAL_USE: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    CORRECTION: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

const STATUS_BADGE = {
    draft: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    posted: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    cancelled: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const BREAKDOWN_TABS = [
    { key: 'reason', label: t('By Reason'), icon: ListTree },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'product', label: t('By Product'), icon: Package },
];

const BREAKDOWN_ENDPOINTS = {
    reason: 'api/adjustment-reports/by-reason',
    branch: 'api/adjustment-reports/by-branch',
    product: 'api/adjustment-reports/by-product',
};

function reasonLabel(reason) {
    return (reason || '').replace(/_/g, ' ').replace(/\w\S*/g, (t) => t.charAt(0).toUpperCase() + t.substr(1).toLowerCase());
}

export default function AdjustmentReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();

    // Filters
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [branchId, setBranchId] = useState('');
    const [productId, setProductId] = useState('');
    const [reason, setReason] = useState('');
    const [direction, setDirection] = useState('');
    const [status, setStatus] = useState('');

    const [activeBreakdownTab, setActiveBreakdownTab] = useState('reason');

    // Data
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    // Loading
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId) params.branch_id = branchId;
        if (productId) params.product_id = productId;
        if (reason) params.reason = reason;
        if (direction) params.direction = direction;
        if (status) params.status = status;
        return params;
    }, [dateRange, branchId, productId, reason, direction, status]);

    const detailsTable = useServerTable('api/adjustment-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'adjustment_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/adjustment-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load adjustment summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/adjustment-reports/charts', { params })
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
        PRODUCT_FILTER,
        { key: 'reason', label: t('Reason'), options: REASON_OPTIONS },
        { key: 'direction', label: t('Direction'), options: DIRECTION_OPTIONS },
        { key: 'status', label: t('Status'), options: STATUS_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        product_id: productId ? String(productId) : '',
        reason,
        direction,
        status,
    }), [branchId, productId, reason, direction, status]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setProductId(values.product_id || '');
        setReason(values.reason || '');
        setDirection(values.direction || '');
        setStatus(values.status || '');
    }, []);

    // --- Columns ---
    const reasonColumns = useMemo(() => [
        { key: 'reason_label', label: t('Reason'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${REASON_BADGE[row.reason] || REASON_BADGE.CORRECTION}`}>{t(row.reason_label)}</span> },
        { key: 'line_count', label: t('Line Items'), sortable: true, className: 'text-center' },
        { key: 'total_added_qty', label: t('Added Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatAmount(row.total_added_qty)}</span> },
        { key: 'total_removed_qty', label: t('Removed Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{formatAmount(row.total_removed_qty)}</span> },
        { key: 'net_qty', label: t('Net Qty'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.net_qty > 0 ? 'text-green-600 dark:text-green-400' : row.net_qty < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatAmount(row.net_qty)}</span> },
    ], [formatAmount]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'adjustment_count', label: t('Adjustments'), sortable: true, className: 'text-center' },
        { key: 'total_added_qty', label: t('Added Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatAmount(row.total_added_qty)}</span> },
        { key: 'total_removed_qty', label: t('Removed Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{formatAmount(row.total_removed_qty)}</span> },
        { key: 'net_qty', label: t('Net Qty'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.net_qty > 0 ? 'text-green-600 dark:text-green-400' : row.net_qty < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatAmount(row.net_qty)}</span> },
    ], [formatAmount]);

    const productColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.product_name}</span> },
        { key: 'sku', label: t('SKU'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'adjustment_count', label: t('Adjustments'), sortable: true, className: 'text-center' },
        { key: 'total_added_qty', label: t('Added Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatAmount(row.total_added_qty)}</span> },
        { key: 'total_removed_qty', label: t('Removed Qty'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{formatAmount(row.total_removed_qty)}</span> },
        { key: 'net_qty', label: t('Net Qty'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.net_qty > 0 ? 'text-green-600 dark:text-green-400' : row.net_qty < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatAmount(row.net_qty)}</span> },
    ], [formatAmount]);

    const detailColumns = useMemo(() => [
        { key: 'reference_no', label: t('Reference #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.reference_no}</span> },
        { key: 'adjustment_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.adjustment_date)}</span>, exportValue: (row) => formatDate(row.adjustment_date) },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name || '—'}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku || ''}</div></div>
        ) },
        { key: 'batch_number', label: t('Batch'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.batch_number || '—'}</span> },
        {
            key: 'direction', label: t('Direction'), sortable: true,
            render: (row) => row.direction === 'ADD'
                ? <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400"><ArrowUpCircle className="w-3 h-3" />{t('Added')}</span>
                : <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400"><ArrowDownCircle className="w-3 h-3" />{t('Removed')}</span>,
        },
        { key: 'reason', label: t('Reason'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${REASON_BADGE[row.reason] || REASON_BADGE.CORRECTION}`}>{t(reasonLabel(row.reason))}</span> },
        { key: 'current_quantity', label: t('Current Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.current_quantity)}</span> },
        {
            key: 'adjusted_quantity', label: t('Adjusted Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className={`font-medium whitespace-nowrap ${row.direction === 'ADD' ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.direction === 'ADD' ? '+' : '-'}{formatAmount(row.adjusted_quantity)}</span>,
        },
        { key: 'new_quantity', label: t('New Qty'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatAmount(row.new_quantity)}</span> },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.draft}`}>{(row.status || '').replace(/^\w/, (c) => c.toUpperCase())}</span> },
        { key: 'created_by', label: t('Created By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.created_by || '—'}</span> },
        { key: 'notes', label: t('Notes'), sortable: false, render: (row) => <span className="whitespace-nowrap text-slate-500">{row.notes || '—'}</span> },
    ], [formatDate, formatAmount]);

    // --- Totals ---
    const reasonTotals = useMemo(() => ({
        line_count: (rows) => rows.reduce((s, r) => s + r.line_count, 0),
        total_added_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_added_qty, 0)),
        total_removed_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_removed_qty, 0)),
        net_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.net_qty, 0)),
    }), [formatAmount]);

    const branchTotals = useMemo(() => ({
        adjustment_count: (rows) => rows.reduce((s, r) => s + r.adjustment_count, 0),
        total_added_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_added_qty, 0)),
        total_removed_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_removed_qty, 0)),
        net_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.net_qty, 0)),
    }), [formatAmount]);

    const productTotals = useMemo(() => ({
        adjustment_count: (rows) => rows.reduce((s, r) => s + r.adjustment_count, 0),
        total_added_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_added_qty, 0)),
        total_removed_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_removed_qty, 0)),
        net_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.net_qty, 0)),
    }), [formatAmount]);

    const detailTotals = useMemo(() => ({
        current_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.current_quantity || 0), 0)),
        adjusted_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.adjusted_quantity || 0), 0)),
        new_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.new_quantity || 0), 0)),
    }), [formatAmount]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'reason':
                return <DataTable card={false} title={t('Adjustments by Reason')} columns={reasonColumns} data={breakdowns.reason || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="adjustments-by-reason" emptyMessage={t('No adjustment data.')} totals={reasonTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Adjustments by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="adjustments-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            case 'product':
                return <DataTable card={false} title={t('Adjustments by Product')} columns={productColumns} data={breakdowns.product || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="adjustments-by-product" emptyMessage={t('No product data.')} totals={productTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Stock Adjustment Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track manual stock adjustments — quantity increases and decreases, reasons, and affected products')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker startDate={dateRange.start} endDate={dateRange.end} onChange={(start, end) => setDateRange({ start, end })} />
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:adjustment" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Total Adjustments')} value={summary?.total_adjustments?.toLocaleString() ?? '—'} icon={SlidersHorizontal} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Line Items')} value={summary?.total_line_items?.toLocaleString() ?? '—'} icon={ClipboardList} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Products Affected')} value={summary?.total_products_affected?.toLocaleString() ?? '—'} icon={Package} color="purple" loading={loadingSummary} />
                <KpiCard title={t('Qty Added')} value={summary ? formatAmount(summary.total_added_qty) : '—'} icon={ArrowUpCircle} color="green" loading={loadingSummary} />
                <KpiCard title={t('Qty Removed')} value={summary ? formatAmount(summary.total_removed_qty) : '—'} icon={ArrowDownCircle} color="red" loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Net Quantity Change')} value={summary ? formatAmount(summary.net_quantity_change) : '—'} icon={TrendingUp} color={summary?.net_quantity_change >= 0 ? 'green' : 'red'} loading={loadingSummary} />
                <KpiCard title={t('Draft')} value={summary?.draft_count?.toLocaleString() ?? '—'} icon={FileClock} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Posted')} value={summary?.posted_count?.toLocaleString() ?? '—'} icon={FileCheck2} color="green" loading={loadingSummary} />
                <KpiCard title={t('This Month')} value={summary?.adjustments_this_month?.toLocaleString() ?? '—'} icon={SlidersHorizontal} color="blue" loading={loadingSummary} />
            </div>

            {/* Charts */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Adjustments by Reason')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.reason_distribution?.length > 0 ? <PieChart data={charts.reason_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Added vs Removed Quantity')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.direction_distribution?.length > 0 ? <PieChart data={charts.direction_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Adjustments Trend')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Adjusted Products')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_products?.length > 0 ? <BarChart data={charts.top_products} color="#6366f1" height={300} seriesName={t('Qty')} />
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

            {/* Adjustment Details */}
            <DataTable
                title={t('Adjustment Details')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="adjustment-details"
                emptyMessage={t('No stock adjustments found.')}
                totals={detailTotals}
                showAddedOn={false}
            />
        </div>
    );
}
