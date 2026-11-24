import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns,
    DateRangePicker, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Truck, UserCheck, DollarSign, AlertCircle, Calculator,
    ShoppingCart, UserPlus, Clock, Wallet, TrendingUp, Building2, User, Eye,
} from 'lucide-react';

const TYPE_OPTIONS = [
    { value: 'individual', label: t('Individual') },
    { value: 'business', label: t('Business') },
];

const ACTIVE_OPTIONS = [
    { value: 'true', label: t('Active') },
    { value: 'false', label: t('Inactive') },
];

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
    { value: 'yearly', label: t('Yearly') },
];

const TYPE_BADGE = {
    individual: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    business: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
};

const BREAKDOWN_TABS = [
    { key: 'top', label: t('Top Suppliers'), icon: TrendingUp },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'type', label: t('By Type'), icon: User },
];

const BREAKDOWN_ENDPOINTS = {
    top: 'api/supplier-reports/top-suppliers',
    branch: 'api/supplier-reports/by-branch',
    type: 'api/supplier-reports/by-type',
};

export default function SupplierReportPage({ onViewSupplier, permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [type, setType] = useState('');
    const [isActive, setIsActive] = useState('');
    const [branchId, setBranchId] = useState('');
    const [search, setSearch] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');
    const [dateRange, setDateRange] = useState({ start: '', end: '' });

    const [activeBreakdownTab, setActiveBreakdownTab] = useState('top');

    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [paymentAnalysis, setPaymentAnalysis] = useState([]);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);
    const [loadingPayment, setLoadingPayment] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (type) params.type = type;
        if (isActive) params.is_active = isActive;
        if (branchId) params.branch_id = branchId;
        if (search) params.search = search;
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        params.group_by = groupBy;
        return params;
    }, [type, isActive, branchId, search, dateRange, groupBy]);

    const detailsTable = useServerTable('api/supplier-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/supplier-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load supplier summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/supplier-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

        setLoadingPayment(true);
        axios.get('api/supplier-reports/payment-analysis', { params })
            .then((res) => setPaymentAnalysis(res.data.data || []))
            .catch(() => toast.error(t('Failed to load payment analysis')))
            .finally(() => setLoadingPayment(false));

    }, [buildParams, toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'type', label: t('Type'), options: TYPE_OPTIONS },
        { key: 'is_active', label: t('Status'), options: ACTIVE_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        type,
        is_active: isActive,
    }), [branchId, type, isActive]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setType(values.type || '');
        setIsActive(values.is_active || '');
    }, []);

    // --- Columns ---
    const topColumns = useMemo(() => [
        { key: 'supplier_name', label: t('Supplier'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.supplier_name}</span>
            <div className="text-xs text-slate-400">{row.supplier_code}</div></div>
        ) },
        { key: 'type', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type}</span> },
        { key: 'total_pos', label: t('POs'), sortable: true, className: 'text-center' },
        { key: 'total_spend', label: t('Spend'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spend, currencyCode)}</span> },
        { key: 'total_paid', label: t('Paid'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'lead_time_days', label: t('Lead Time'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.lead_time_days > 0 ? `${row.lead_time_days}d` : '—'}</span> },
        { key: 'last_po_date', label: t('Last PO'), sortable: true, render: (row) => row.last_po_date ? <span className="whitespace-nowrap">{formatDate(row.last_po_date)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatDate, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'supplier_count', label: t('Suppliers'), sortable: true, className: 'text-center' },
        { key: 'total_spend', label: t('Spend'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spend, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const typeColumns = useMemo(() => [
        { key: 'type_label', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type_label}</span> },
        { key: 'supplier_count', label: t('Suppliers'), sortable: true, className: 'text-center' },
        { key: 'total_spend', label: t('Spend'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spend, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'avg_po_value', label: t('Avg PO'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_po_value, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const paymentColumns = useMemo(() => [
        { key: 'supplier_name', label: t('Supplier'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.supplier_name}</span>
            <div className="text-xs text-slate-400">{row.supplier_code}</div></div>
        ) },
        { key: 'opening_balance', label: t('Opening Bal'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.opening_balance, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 font-medium whitespace-nowrap">{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'total_paid', label: t('Total Paid'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span> },
        { key: 'payment_terms', label: t('Payment Terms'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.payment_terms}</span> },
        { key: 'last_payment_date', label: t('Last Payment'), sortable: true, render: (row) => row.last_payment_date ? <span className="whitespace-nowrap">{formatDate(row.last_payment_date)}</span> : <span className="text-slate-400">—</span> },
        { key: 'avg_payment_days', label: t('Avg Pay Days'), sortable: true, className: 'text-right', render: (row) => (
            <span className={`whitespace-nowrap font-medium ${row.avg_payment_days > 0 ? (row.avg_payment_days > 45 ? 'text-red-600 dark:text-red-400' : row.avg_payment_days > 30 ? 'text-amber-600 dark:text-amber-400' : 'text-green-600 dark:text-green-400') : 'text-slate-400'}`}>
                {row.avg_payment_days > 0 ? `${row.avg_payment_days}d` : '—'}
            </span>
        ) },
    ], [formatCurrency, formatDate, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'name', label: t('Supplier'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.code || ''}</div></div>
        ) },
        { key: 'type', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type}</span> },
        { key: 'contact_person', label: t('Contact'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.contact_person || '—'}</span> },
        { key: 'phone', label: t('Phone'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.phone || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        { key: 'is_active', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'}`}>{row.is_active ? 'Active' : 'Inactive'}</span> },
        { key: 'lead_time_days', label: t('Lead Time'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.lead_time_days > 0 ? `${row.lead_time_days}d` : '—'}</span> },
        { key: 'total_pos', label: t('POs'), sortable: true, className: 'text-center' },
        { key: 'total_spend', label: t('Spend'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spend, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'last_po_date', label: t('Last PO'), sortable: true, render: (row) => row.last_po_date ? <span className="whitespace-nowrap">{formatDate(row.last_po_date)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatDate, currencyCode]);

    // --- Totals ---
    const topTotals = useMemo(() => ({
        total_spend: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spend, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        total_pos: (rows) => rows.reduce((s, r) => s + r.total_pos, 0),
    }), [formatCurrency, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_spend: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spend, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        supplier_count: (rows) => rows.reduce((s, r) => s + r.supplier_count, 0),
    }), [formatCurrency, currencyCode]);

    const typeTotals = useMemo(() => ({
        total_spend: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spend, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        supplier_count: (rows) => rows.reduce((s, r) => s + r.supplier_count, 0),
    }), [formatCurrency, currencyCode]);

    const paymentTotals = useMemo(() => ({
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        opening_balance: (rows) => formatCurrency(rows.reduce((s, r) => s + r.opening_balance, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const detailTotals = useMemo(() => ({
        total_spend: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spend, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        total_pos: (rows) => rows.reduce((s, r) => s + r.total_pos, 0),
    }), [formatCurrency, currencyCode]);

    const detailRowActions = useMemo(() => [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onViewSupplier?.(row.id),
        },
    ], [onViewSupplier]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'top':
                return <DataTable card={false} title={t('Top Suppliers by Spend')} columns={topColumns} data={breakdowns.top || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="top-suppliers" emptyMessage={t('No supplier data.')} totals={topTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Suppliers by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="suppliers-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            case 'type':
                return <DataTable card={false} title={t('Suppliers by Type')} columns={typeColumns} data={breakdowns.type || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="suppliers-by-type" emptyMessage={t('No type data.')} totals={typeTotals} showAddedOn={false} />;
            default: return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Supplier Analytics')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Supplier purchase history, outstanding balances, top suppliers, and procurement analysis')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <input type="text" placeholder={t('Search suppliers...')} value={search} onChange={(e) => setSearch(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    <div className="flex items-center gap-2">
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Group By')}</label>
                        <select value={groupBy} onChange={(e) => setGroupBy(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                            {GROUP_BY_OPTIONS.map((o) => <option key={o.value} value={o.value}>{t(o.label)}</option>)}
                        </select>
                    </div>
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:supplier" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Total Suppliers')} value={summary?.total_suppliers?.toLocaleString() ?? '—'} icon={Truck} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Active Suppliers')} value={summary?.active_suppliers?.toLocaleString() ?? '—'} icon={UserCheck} color="green" loading={loadingSummary} />
                <KpiCard title={t('Total Spend')} value={summary ? formatCurrency(summary.total_spend, currencyCode) : '—'} icon={DollarSign} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Total Outstanding')} value={summary ? formatCurrency(summary.total_outstanding, currencyCode) : '—'} icon={AlertCircle} color="red" loading={loadingSummary} />
                <KpiCard title={t('Avg PO Value')} value={summary ? formatCurrency(summary.avg_po_value, currencyCode) : '—'} icon={Calculator} color="purple" loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Total POs')} value={summary?.total_pos?.toLocaleString() ?? '—'} icon={ShoppingCart} color="blue" loading={loadingSummary} />
                <KpiCard title={t('New This Month')} value={summary?.new_suppliers_this_month?.toLocaleString() ?? '—'} icon={UserPlus} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Avg Lead Time')} value={summary ? `${summary.avg_lead_time_days}d` : '—'} icon={Clock} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Opening Balances')} value={summary ? formatCurrency(summary.total_opening_balances, currencyCode) : '—'} icon={Wallet} color="green" loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Spend Trend')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Supplier Types')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.type_distribution?.length > 0 ? <PieChart data={charts.type_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 by Spend')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_spend?.length > 0 ? <BarChart data={charts.top_by_spend} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Spend')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 by Outstanding')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_outstanding?.length > 0 ? <BarChart data={charts.top_by_outstanding} color="#ef4444" height={300} currency={currencyCode} seriesName={t('Outstanding')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Active vs Inactive')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.status_distribution?.length > 0 ? <PieChart data={charts.status_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="border-b border-slate-200 dark:border-slate-700">
                    <nav className="flex gap-1 overflow-x-auto px-2">
                        {BREAKDOWN_TABS.map((tab) => {
                            const Icon = tab.icon;
                            const isActiveTab = activeBreakdownTab === tab.key;
                            return (
                                <button key={tab.key} onClick={() => setActiveBreakdownTab(tab.key)}
                                    className={`inline-flex items-center gap-2 px-4 py-3 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${isActiveTab ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'}`}>
                                    <Icon className="w-4 h-4" />{t(tab.label)}
                                </button>
                            );
                        })}
                    </nav>
                </div>
                <div className="p-4">{renderBreakdownTable()}</div>
            </div>

            <DataTable title={t('Payment Analysis')} columns={paymentColumns} data={paymentAnalysis} loading={loadingPayment} searchable exportable permissions={permissions} exportFilename="supplier-payment-analysis" emptyMessage={t('No outstanding supplier balances.')} totals={paymentTotals} showAddedOn={false} />

            <DataTable title={t('Supplier Details')} columns={detailColumns} {...detailsTable.tableProps} searchable exportable permissions={permissions} exportFilename="supplier-details" emptyMessage={t('No suppliers found.')} totals={detailTotals} rowActions={detailRowActions} showAddedOn={false} />
        </div>
    );
}
