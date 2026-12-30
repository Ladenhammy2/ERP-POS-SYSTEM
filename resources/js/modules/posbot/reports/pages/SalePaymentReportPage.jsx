import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useColumnPresets, useToast, useT, useServerTable, useLazyBreakdowns,
    CUSTOMER_FILTER, USER_FILTER, BRANCH_FILTER, PaymentViewModal,
} from '../../../../components/shared';
import { SaleViewModal } from '../../sales';
import {
    DollarSign, AlertCircle, Receipt, Calculator, Calendar,
    Wallet, CheckCircle, Clock, XCircle, Users, CreditCard, User, Building2,
} from 'lucide-react';

const PAYMENT_METHOD_OPTIONS = [
    { value: 'CASH', label: 'Cash' },
    { value: 'BANK_TRANSFER', label: 'Bank Transfer' },
    { value: 'CHEQUE', label: 'Cheque' },
    { value: 'MOBILE_MONEY', label: 'Mobile Money' },
    { value: 'CASH_UNLINKED', label: 'Cash (Unlinked)' },
];

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: 'Daily' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'monthly', label: 'Monthly' },
    { value: 'yearly', label: 'Yearly' },
];

const METHOD_BADGE = {
    CASH: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    BANK_TRANSFER: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    CHEQUE: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
    MOBILE_MONEY: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    CASH_UNLINKED: 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-400',
};

const AGING_BADGE = {
    '0-30': 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    '31-60': 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    '61-90': 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400',
    '90+': 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const BREAKDOWN_TABS = [
    { key: 'customer', label: 'By Customer', icon: Users },
    { key: 'payment_method', label: 'By Payment Method', icon: CreditCard },
    { key: 'sales_person', label: 'By Sales Person', icon: User },
    { key: 'branch', label: 'By Branch', icon: Building2 },
];

const BREAKDOWN_ENDPOINTS = {
    customer: 'api/sale-payment-reports/by-customer',
    payment_method: 'api/sale-payment-reports/by-payment-method',
    sales_person: 'api/sale-payment-reports/by-sales-person',
    branch: 'api/sale-payment-reports/by-branch',
};

export default function SalePaymentReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';

    // Filter state
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [paymentMethod, setPaymentMethod] = useState('');
    const [branchId, setBranchId] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [salesPersonId, setSalesPersonId] = useState('');
    const [collectedById, setCollectedById] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');

    // Active breakdown tab
    const [activeBreakdownTab, setActiveBreakdownTab] = useState('customer');

    // Report data state
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [outstanding, setOutstanding] = useState([]);

    // Loading state
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);
    const [loadingOutstanding, setLoadingOutstanding] = useState(false);

    // Drill-down modals — invoice numbers open the shared sale view,
    // payment numbers open the shared payment-records modal.
    const [viewSaleId, setViewSaleId] = useState(null);
    const [viewPaymentSale, setViewPaymentSale] = useState(null);
    const [viewPaymentRecords, setViewPaymentRecords] = useState([]);
    const [viewPaymentRefunds, setViewPaymentRefunds] = useState([]);
    const [viewPaymentSummary, setViewPaymentSummary] = useState(null);
    const [loadingViewPayments, setLoadingViewPayments] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (paymentMethod) params.payment_method = paymentMethod;
        if (branchId) params.branch_id = branchId;
        if (customerId) params.customer_id = customerId;
        if (salesPersonId) params.sales_person_id = salesPersonId;
        if (collectedById) params.collected_by = collectedById;
        params.group_by = groupBy;
        return params;
    }, [dateRange, paymentMethod, branchId, customerId, salesPersonId, collectedById, groupBy]);

    const detailsTable = useServerTable('api/sale-payment-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'payment_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/sale-payment-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load payment summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/sale-payment-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

        setLoadingOutstanding(true);
        axios.get('api/sale-payment-reports/outstanding', { params })
            .then((res) => setOutstanding(res.data.data || []))
            .catch(() => toast.error(t('Failed to load outstanding receivables')))
            .finally(() => setLoadingOutstanding(false));

    }, [buildParams, toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    // FilterDropdown config
    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        CUSTOMER_FILTER,
        { ...USER_FILTER, key: 'sales_person_id', label: t('Sales Person') },
        { ...USER_FILTER, key: 'collected_by', label: t('Collected By') },
        { key: 'payment_method', label: t('Payment Method'), options: PAYMENT_METHOD_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        customer_id: customerId ? String(customerId) : '',
        sales_person_id: salesPersonId ? String(salesPersonId) : '',
        collected_by: collectedById ? String(collectedById) : '',
        payment_method: paymentMethod,
    }), [branchId, customerId, salesPersonId, collectedById, paymentMethod]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCustomerId(values.customer_id || '');
        setSalesPersonId(values.sales_person_id || '');
        setCollectedById(values.collected_by || '');
        setPaymentMethod(values.payment_method || '');
    }, []);

    const handleOpenViewPayment = useCallback(async (row) => {
        if (!row.sale?.id) return;
        setViewPaymentSale({ ...row.sale, branch: row.sale.branch || row.branch });
        setLoadingViewPayments(true);
        setViewPaymentRecords([]);
        setViewPaymentRefunds([]);
        setViewPaymentSummary(null);
        try {
            const res = await axios.get(`api/sales/${row.sale.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentRefunds(res.data.refunds || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            toast.error(t('Failed to load payment records'));
        } finally {
            setLoadingViewPayments(false);
        }
    }, [toast]);

    const handleCloseViewPayment = useCallback(() => {
        setViewPaymentSale(null);
        setViewPaymentRecords([]);
        setViewPaymentRefunds([]);
        setViewPaymentSummary(null);
    }, []);

    // --- DataTable columns ---

    const customerColumns = useMemo(() => [
        { key: 'customer_name', label: t('Customer'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.customer_name}</span> },
        { key: 'customer_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.customer_code}</span> },
        { key: 'payment_count', label: t('Payments'), sortable: true, className: 'text-center' },
        {
            key: 'total_paid', label: t('Total Paid'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span>,
        },
        {
            key: 'last_payment_date', label: t('Last Payment'), sortable: true,
            render: (row) => row.last_payment_date ? <span className="whitespace-nowrap">{formatDate(row.last_payment_date)}</span> : <span className="text-slate-400">—</span>,
        },
    ], [formatCurrency, formatDate, currencyCode]);

    const methodColumns = useMemo(() => [
        {
            key: 'payment_method_label', label: t('Payment Method'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${METHOD_BADGE[row.payment_method] || ''}`}>{row.payment_method_label}</span>,
        },
        { key: 'payment_count', label: t('Transactions'), sortable: true, className: 'text-center' },
        {
            key: 'total_amount', label: t('Total Amount'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_amount, currencyCode)}</span>,
        },
        {
            key: 'percentage', label: '% of Total', sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{row.percentage.toFixed(1)}%</span>,
        },
    ], [formatCurrency, currencyCode]);

    const salesPersonColumns = useMemo(() => [
        { key: 'sales_person_name', label: t('Sales Person'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.sales_person_name}</span> },
        { key: 'payment_count', label: t('Payments'), sortable: true, className: 'text-center' },
        {
            key: 'total_collected', label: t('Total Collected'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_collected, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'payment_count', label: t('Payments'), sortable: true, className: 'text-center' },
        {
            key: 'total_collected', label: t('Total Collected'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_collected, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const outstandingColumns = useMemo(() => [
        {
            key: 'invoice_no', label: t('Invoice No'), sortable: true,
            render: (row) => (
                <button
                    type="button"
                    onClick={() => setViewSaleId(row.id)}
                    className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap"
                >
                    {row.invoice_no}
                </button>
            ),
        },
        { key: 'sale_date', label: t('Sale Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.sale_date)}</span> },
        { key: 'customer', label: t('Customer'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.customer?.name || t('Walk-in Customer')}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        grandTotalColumn(),
        cashPaidColumn({ label: t('Paid') }),
        balanceDueColumn({ label: t('Balance') }),
        {
            key: 'days_outstanding', label: t('Days Overdue'), sortable: true, className: 'text-right',
            render: (row) => {
                const d = row.days_outstanding;
                const cls = d > 90 ? 'text-red-600 dark:text-red-400 font-bold' : d > 60 ? 'text-orange-600 dark:text-orange-400 font-medium' : d > 30 ? 'text-amber-600 dark:text-amber-400' : 'text-green-600 dark:text-green-400';
                return <span className={`whitespace-nowrap ${cls}`}>{t('{n}d', { n: d })}</span>;
            },
        },
        {
            key: 'aging_bucket', label: t('Aging'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${AGING_BADGE[row.aging_bucket] || ''}`}>{t('{n} days', { n: row.aging_bucket })}</span>,
        },
    ], [formatCurrency, formatDate, currencyCode, grandTotalColumn, cashPaidColumn, balanceDueColumn]);

    const detailColumns = useMemo(() => [
        {
            key: 'payment_no', label: t('Payment No'), sortable: true,
            render: (row) => (
                <button
                    type="button"
                    onClick={() => handleOpenViewPayment(row)}
                    className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap"
                >
                    {row.payment_no}
                </button>
            ),
        },
        { key: 'payment_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.payment_date)}</span> },
        {
            key: 'sale', label: t('Invoice'), sortable: true,
            render: (row) => row.sale?.id ? (
                <button
                    type="button"
                    onClick={() => setViewSaleId(row.sale.id)}
                    className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap"
                >
                    {row.sale.invoice_no}
                </button>
            ) : <span className="font-mono text-xs whitespace-nowrap">—</span>,
        },
        { key: 'customer', label: t('Customer'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.sale?.customer?.name || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        {
            key: 'amount', label: t('Amount'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.amount, currencyCode)}</span>,
        },
        {
            key: 'payment_method', label: t('Method'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${METHOD_BADGE[row.payment_method] || ''}`}>{row.payment_method?.replace(/_/g, ' ')}</span>,
        },
        { key: 'reference_no', label: t('Reference'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.reference_no || '—'}</span> },
        { key: 'creator', label: t('Recorded By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.creator?.name || '—'}</span> },
        { key: 'collector', label: t('Collected By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.collector?.name || '—'}</span> },
    ], [formatCurrency, formatDate, currencyCode, handleOpenViewPayment]);

    // --- Totals ---
    const customerTotals = useMemo(() => ({
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
    }), [formatCurrency, currencyCode]);

    const methodTotals = useMemo(() => ({
        total_amount: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_amount, 0), currencyCode),
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
    }), [formatCurrency, currencyCode]);

    const salesPersonTotals = useMemo(() => ({
        total_collected: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_collected, 0), currencyCode),
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
    }), [formatCurrency, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_collected: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_collected, 0), currencyCode),
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
    }), [formatCurrency, currencyCode]);

    const outstandingTotals = useMemo(() => ({
        grand_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0), currencyCode),
        amount_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.amount_paid || 0), 0), currencyCode),
        balance_due: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.balance_due || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const detailTotals = useMemo(() => ({
        amount: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.amount || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'customer':
                return <DataTable card={false} title={t('Payments by Customer')} columns={customerColumns} data={breakdowns.customer || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="sale-payments-by-customer" emptyMessage={t('No customer payment data.')} totals={customerTotals} showAddedOn={false} />;
            case 'payment_method':
                return <DataTable card={false} title={t('Payments by Method')} columns={methodColumns} data={breakdowns.payment_method || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="sale-payments-by-method" emptyMessage={t('No payment method data.')} totals={methodTotals} showAddedOn={false} />;
            case 'sales_person':
                return <DataTable card={false} title={t('Payments by Sales Person')} columns={salesPersonColumns} data={breakdowns.sales_person || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="sale-payments-by-sales-person" emptyMessage={t('No sales person data.')} totals={salesPersonTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Payments by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="sale-payments-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            default: return null;
        }
    };

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Sale Payment Analytics')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track collected payments, outstanding receivables, aging analysis, and payment method breakdowns')}</p>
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

            <FilterDropdown variant="section" storageKey="report-filters:sale-payment" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* Primary KPIs */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Total Collected')} value={summary ? formatCurrency(summary.total_collected, currencyCode) : '—'} icon={DollarSign} color="green" loading={loadingSummary} />
                <KpiCard title={t('Total Outstanding')} value={summary ? formatCurrency(summary.total_outstanding, currencyCode) : '—'} icon={AlertCircle} color="red" loading={loadingSummary} />
                <KpiCard title={t('Total Invoiced')} value={summary ? formatCurrency(summary.total_invoiced, currencyCode) : '—'} icon={Receipt} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Avg Payment')} value={summary ? formatCurrency(summary.avg_payment_value, currencyCode) : '—'} icon={Calculator} color="purple" loading={loadingSummary} />
                <KpiCard title={t('This Month')} value={summary ? formatCurrency(summary.total_this_month, currencyCode) : '—'} icon={Calendar} color="blue" loading={loadingSummary} />
            </div>

            {/* Secondary KPIs */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Total Payments')} value={summary?.total_payments?.toLocaleString() ?? '—'} icon={Wallet} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Fully Paid')} value={summary?.fully_paid_count?.toLocaleString() ?? '—'} icon={CheckCircle} color="green" loading={loadingSummary} />
                <KpiCard title={t('Partially Paid')} value={summary?.partially_paid_count?.toLocaleString() ?? '—'} icon={Clock} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Unpaid')} value={summary?.unpaid_count?.toLocaleString() ?? '—'} icon={XCircle} color="red" loading={loadingSummary} />
            </div>

            {/* Charts Row 1 */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Payment Collection Trend')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Payment Methods')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.method_distribution?.length > 0 ? <PieChart data={charts.method_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2 */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Receivables Aging')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.aging?.length > 0 && charts.aging.some((d) => d.value > 0) ? <BarChart data={charts.aging} color="#ef4444" height={300} currency={currencyCode} seriesName={t('Outstanding')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Customers by Outstanding')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_customers?.length > 0 ? <BarChart data={charts.top_customers} color="#f59e0b" height={300} currency={currencyCode} seriesName={t('Outstanding')} />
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

            {/* Outstanding Receivables */}
            <DataTable title={t('Outstanding Receivables')} columns={outstandingColumns} data={outstanding} loading={loadingOutstanding} searchable exportable permissions={permissions} exportFilename="outstanding-receivables" emptyMessage={t('No outstanding receivables.')} totals={outstandingTotals} />

            {/* Payment Details */}
            <DataTable title={t('Payment Transactions')} columns={detailColumns} {...detailsTable.tableProps} searchable exportable permissions={permissions} exportFilename="sale-payment-transactions" emptyMessage={t('No payment transactions found.')} totals={detailTotals} />

            {/* Invoice drill-down — same read-only sale view used on the Sales list */}
            <SaleViewModal
                isOpen={!!viewSaleId}
                onClose={() => setViewSaleId(null)}
                saleId={viewSaleId}
                permissions={permissions}
            />

            {/* Payment drill-down — shared payment-records modal for the invoice */}
            <PaymentViewModal
                isOpen={!!viewPaymentSale}
                onClose={handleCloseViewPayment}
                title={t('Payment Records — {no}', { no: viewPaymentSale?.invoice_no || '' })}
                company={company}
                document={viewPaymentSale}
                payments={viewPaymentRecords}
                refunds={viewPaymentRefunds}
                summary={viewPaymentSummary ? {
                    grand_total: viewPaymentSummary.grand_total,
                    total_paid: viewPaymentSummary.amount_paid,
                    balance_due: viewPaymentSummary.balance_due,
                    payment_status: viewPaymentSummary.payment_status,
                } : null}
                loading={loadingViewPayments}
                currencyCode={currencyCode}
                canEdit={false}
                config={{
                    partyLabel: 'Customer',
                    partyField: 'customer',
                    documentLabel: 'Invoice',
                    documentNumberField: 'invoice_no',
                    dateField: 'sale_date',
                    dateLabel: 'Sale Date',
                    branchField: 'branch',
                    showCollectedBy: true,
                }}
                paymentReceiptUrl={(payment) => `api/sales/${viewPaymentSale.id}/payments/${payment.id}/pdf`}
            />
        </div>
    );
}
