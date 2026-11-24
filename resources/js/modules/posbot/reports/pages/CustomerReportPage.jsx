import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns,
    DateRangePicker, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Users, UserCheck, DollarSign, AlertCircle, Calculator,
    ShoppingCart, UserPlus, CreditCard, TrendingUp, Building2, User, Eye,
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

const CREDIT_STATUS_BADGE = {
    'OK': 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    'Near Limit': 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    'Over Limit': 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    'No Limit': 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

const BREAKDOWN_TABS = [
    { key: 'top', label: t('Top Customers'), icon: TrendingUp },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'type', label: t('By Type'), icon: User },
];

const BREAKDOWN_ENDPOINTS = {
    top: 'api/customer-reports/top-customers',
    branch: 'api/customer-reports/by-branch',
    type: 'api/customer-reports/by-type',
};

export default function CustomerReportPage({ onViewCustomer, permissions = [] }) {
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
    const [creditAnalysis, setCreditAnalysis] = useState([]);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);
    const [loadingCredit, setLoadingCredit] = useState(false);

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

    const detailsTable = useServerTable('api/customer-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/customer-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load customer summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/customer-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

        setLoadingCredit(true);
        axios.get('api/customer-reports/credit-analysis', { params })
            .then((res) => setCreditAnalysis(res.data.data || []))
            .catch(() => toast.error(t('Failed to load credit analysis')))
            .finally(() => setLoadingCredit(false));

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
        { key: 'customer_name', label: t('Customer'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.customer_name}</span>
            <div className="text-xs text-slate-400">{row.customer_code}</div></div>
        ) },
        { key: 'type', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type}</span> },
        { key: 'total_orders', label: t('Orders'), sortable: true, className: 'text-center' },
        { key: 'total_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span> },
        { key: 'total_paid', label: t('Paid'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'credit_limit', label: t('Credit Limit'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.credit_limit > 0 ? formatCurrency(row.credit_limit, currencyCode) : '—'}</span> },
        { key: 'credit_utilization_pct', label: t('Credit Used'), sortable: true, className: 'text-right', render: (row) => (
            <div className="flex items-center justify-end gap-1.5 whitespace-nowrap">
                <div className="w-16 h-1.5 bg-slate-200 dark:bg-slate-700 rounded-full overflow-hidden">
                    <div className={`h-full rounded-full ${row.credit_utilization_pct > 100 ? 'bg-red-500' : row.credit_utilization_pct >= 50 ? 'bg-amber-500' : 'bg-green-500'}`} style={{ width: `${Math.min(100, row.credit_utilization_pct)}%` }} />
                </div>
                <span className="text-xs text-slate-500">{row.credit_utilization_pct.toFixed(0)}%</span>
            </div>
        ) },
        { key: 'last_order_date', label: t('Last Order'), sortable: true, render: (row) => row.last_order_date ? <span className="whitespace-nowrap">{formatDate(row.last_order_date)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatDate, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'customer_count', label: t('Customers'), sortable: true, className: 'text-center' },
        { key: 'total_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const typeColumns = useMemo(() => [
        { key: 'type_label', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type_label}</span> },
        { key: 'customer_count', label: t('Customers'), sortable: true, className: 'text-center' },
        { key: 'total_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'avg_order_value', label: t('Avg Order'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_order_value, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const creditColumns = useMemo(() => [
        { key: 'customer_name', label: t('Customer'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.customer_name}</span> },
        { key: 'customer_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.customer_code}</span> },
        { key: 'credit_limit', label: t('Credit Limit'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.credit_limit !== null ? formatCurrency(row.credit_limit, currencyCode) : '—'}</span> },
        { key: 'opening_balance', label: t('Opening Bal'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.opening_balance, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 font-medium whitespace-nowrap">{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'credit_utilization_pct', label: t('Utilization'), sortable: true, className: 'text-right', render: (row) => (
            <div className="flex items-center justify-end gap-1.5 whitespace-nowrap">
                <div className="w-16 h-1.5 bg-slate-200 dark:bg-slate-700 rounded-full overflow-hidden">
                    <div className={`h-full rounded-full ${row.credit_utilization_pct > 100 ? 'bg-red-500' : row.credit_utilization_pct >= 50 ? 'bg-amber-500' : 'bg-green-500'}`} style={{ width: `${Math.min(100, row.credit_utilization_pct)}%` }} />
                </div>
                <span className="text-xs text-slate-500">{row.credit_utilization_pct.toFixed(0)}%</span>
            </div>
        ) },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${CREDIT_STATUS_BADGE[row.status] || ''}`}>{row.status}</span> },
    ], [formatCurrency, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'name', label: t('Customer'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.code || ''}</div></div>
        ) },
        { key: 'type', label: t('Type'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${TYPE_BADGE[row.type] || ''}`}>{row.type}</span> },
        { key: 'phone', label: t('Phone'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.phone || '—'}</span> },
        { key: 'city', label: t('City'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.city || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        { key: 'is_active', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'}`}>{row.is_active ? 'Active' : 'Inactive'}</span> },
        { key: 'total_orders', label: t('Orders'), sortable: true, className: 'text-center' },
        { key: 'total_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span> },
        { key: 'total_outstanding', label: t('Outstanding'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.total_outstanding > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>{formatCurrency(row.total_outstanding, currencyCode)}</span> },
        { key: 'last_order_date', label: t('Last Order'), sortable: true, render: (row) => row.last_order_date ? <span className="whitespace-nowrap">{formatDate(row.last_order_date)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatDate, currencyCode]);

    // --- Totals ---
    const topTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        total_orders: (rows) => rows.reduce((s, r) => s + r.total_orders, 0),
    }), [formatCurrency, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        customer_count: (rows) => rows.reduce((s, r) => s + r.customer_count, 0),
    }), [formatCurrency, currencyCode]);

    const typeTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        customer_count: (rows) => rows.reduce((s, r) => s + r.customer_count, 0),
    }), [formatCurrency, currencyCode]);

    const creditTotals = useMemo(() => ({
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        opening_balance: (rows) => formatCurrency(rows.reduce((s, r) => s + r.opening_balance, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const detailTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_outstanding, 0), currencyCode),
        total_orders: (rows) => rows.reduce((s, r) => s + r.total_orders, 0),
    }), [formatCurrency, currencyCode]);

    const detailRowActions = useMemo(() => [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onViewCustomer?.(row.id),
        },
    ], [onViewCustomer]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'top':
                return <DataTable card={false} title={t('Top Customers by Revenue')} columns={topColumns} data={breakdowns.top || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="top-customers" emptyMessage={t('No customer data.')} totals={topTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Customers by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="customers-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            case 'type':
                return <DataTable card={false} title={t('Customers by Type')} columns={typeColumns} data={breakdowns.type || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="customers-by-type" emptyMessage={t('No type data.')} totals={typeTotals} showAddedOn={false} />;
            default: return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Customer Analytics')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Customer purchase history, outstanding balances, top customers, and credit analysis')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <input type="text" placeholder={t('Search customers...')} value={search} onChange={(e) => setSearch(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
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

            <FilterDropdown variant="section" storageKey="report-filters:customer" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Total Customers')} value={summary?.total_customers?.toLocaleString() ?? '—'} icon={Users} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Active Customers')} value={summary?.active_customers?.toLocaleString() ?? '—'} icon={UserCheck} color="green" loading={loadingSummary} />
                <KpiCard title={t('Total Revenue')} value={summary ? formatCurrency(summary.total_revenue, currencyCode) : '—'} icon={DollarSign} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Total Outstanding')} value={summary ? formatCurrency(summary.total_outstanding, currencyCode) : '—'} icon={AlertCircle} color="red" loading={loadingSummary} />
                <KpiCard title={t('Avg Order Value')} value={summary ? formatCurrency(summary.avg_order_value, currencyCode) : '—'} icon={Calculator} color="purple" loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Total Orders')} value={summary?.total_orders?.toLocaleString() ?? '—'} icon={ShoppingCart} color="blue" loading={loadingSummary} />
                <KpiCard title={t('New This Month')} value={summary?.new_customers_this_month?.toLocaleString() ?? '—'} icon={UserPlus} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Total Credit Limit')} value={summary ? formatCurrency(summary.total_credit_limit, currencyCode) : '—'} icon={CreditCard} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Credit Utilization')} value={summary ? `${summary.credit_utilization_pct.toFixed(1)}%` : '—'} icon={TrendingUp} color={summary?.credit_utilization_pct > 80 ? 'red' : 'green'} loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Revenue Trend')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Customer Types')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.type_distribution?.length > 0 ? <PieChart data={charts.type_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 by Revenue')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_revenue?.length > 0 ? <BarChart data={charts.top_by_revenue} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Revenue')} />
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

            <DataTable title={t('Credit Analysis')} columns={creditColumns} data={creditAnalysis} loading={loadingCredit} searchable exportable permissions={permissions} exportFilename="customer-credit-analysis" emptyMessage={t('No outstanding customer balances.')} totals={creditTotals} showAddedOn={false} />

            <DataTable title={t('Customer Details')} columns={detailColumns} {...detailsTable.tableProps} searchable exportable permissions={permissions} exportFilename="customer-details" emptyMessage={t('No customers found.')} totals={detailTotals} rowActions={detailRowActions} showAddedOn={false} />
        </div>
    );
}
