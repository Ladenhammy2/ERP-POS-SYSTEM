import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useColumnPresets, useToast, useT, useServerTable, useLazyBreakdowns,
    SUPPLIER_FILTER, USER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    ShoppingCart, DollarSign, Wallet, AlertCircle, Percent, Calculator,
    TrendingUp, Users, Package, CreditCard, Building2, Layers, Receipt,
    Truck, User, PackageCheck,
} from 'lucide-react';
import { PurchaseOrderViewModal } from '../../purchases';

const STATUS_OPTIONS = [
    { value: 'PENDING', label: t('Pending') },
    { value: 'ORDERED', label: t('Ordered') },
    { value: 'PARTIALLY_RECEIVED', label: t('Partially Received') },
    { value: 'FULLY_RECEIVED', label: t('Fully Received') },
    { value: 'CANCELLED', label: t('Cancelled') },
];

const PAYMENT_STATUS_OPTIONS = [
    { value: 'UNPAID', label: t('Unpaid') },
    { value: 'PARTIALLY_PAID', label: t('Partially Paid') },
    { value: 'PAID', label: t('Paid') },
];

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
    { value: 'yearly', label: t('Yearly') },
];

const STATUS_BADGE = {
    PENDING: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    ORDERED: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    PARTIALLY_RECEIVED: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400',
    FULLY_RECEIVED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    CANCELLED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const PAYMENT_STATUS_BADGE = {
    UNPAID: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
    PARTIALLY_PAID: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    PAID: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
};

const BREAKDOWN_TABS = [
    { key: 'product', label: t('By Product'), icon: Package },
    { key: 'supplier', label: t('By Supplier'), icon: Truck },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'payment_method', label: t('By Payment Method'), icon: CreditCard },
    { key: 'buyer', label: t('By Buyer'), icon: User },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/purchase-reports/by-product',
    supplier: 'api/purchase-reports/by-supplier',
    branch: 'api/purchase-reports/by-branch',
    payment_method: 'api/purchase-reports/by-payment-method',
    buyer: 'api/purchase-reports/by-buyer',
};

export default function PurchasesReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';

    // Filter state
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [status, setStatus] = useState('');
    const [paymentStatus, setPaymentStatus] = useState('');
    const [supplierId, setSupplierId] = useState('');
    const [buyerId, setBuyerId] = useState('');
    const [branchId, setBranchId] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');

    // Active breakdown tab
    const [activeBreakdownTab, setActiveBreakdownTab] = useState('product');

    // Report data state
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    // Loading state
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    // Purchase order detail modal
    const [viewPoId, setViewPoId] = useState(null);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (status) params.status = status;
        if (paymentStatus) params.payment_status = paymentStatus;
        if (supplierId) params.supplier_id = supplierId;
        if (buyerId) params.buyer_id = buyerId;
        if (branchId) params.branch_id = branchId;
        params.group_by = groupBy;
        return params;
    }, [dateRange, status, paymentStatus, supplierId, buyerId, branchId, groupBy]);

    const detailsTable = useServerTable('api/purchase-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'order_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/purchase-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load purchase summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/purchase-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

    }, [buildParams, toast]);

    // Fetch on mount and when filters change
    useEffect(() => {
        fetchAll();
    }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    // Shared FilterDropdown config
    const filterConfig = useMemo(() => [
        SUPPLIER_FILTER,
        BRANCH_FILTER,
        { ...USER_FILTER, key: 'buyer_id', label: t('Buyer') },
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
        },
        {
            key: 'payment_status',
            label: t('Payment Status'),
            options: PAYMENT_STATUS_OPTIONS,
        },
    ], []);

    const filterValues = useMemo(() => ({
        supplier_id: supplierId ? String(supplierId) : '',
        branch_id: branchId ? String(branchId) : '',
        buyer_id: buyerId ? String(buyerId) : '',
        status,
        payment_status: paymentStatus,
    }), [supplierId, branchId, buyerId, status, paymentStatus]);

    const handleFilterChange = useCallback((values) => {
        setSupplierId(values.supplier_id || '');
        setBranchId(values.branch_id || '');
        setBuyerId(values.buyer_id || '');
        setStatus(values.status || '');
        setPaymentStatus(values.payment_status || '');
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
        {
            key: 'total_ordered_qty', label: t('Ordered Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_ordered_qty)}</span>,
        },
        {
            key: 'total_received_qty', label: t('Received Qty'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_received_qty)}</span>,
        },
        {
            key: 'received_rate', label: t('Received %'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap font-medium ${row.received_rate >= 100 ? 'text-green-600 dark:text-green-400' : row.received_rate > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-400'}`}>{row.received_rate.toFixed(1)}%</span>,
        },
        {
            key: 'avg_unit_cost', label: t('Avg Cost'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_unit_cost, currencyCode)}</span>,
        },
        {
            key: 'gross_cost', label: t('Gross Cost'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.gross_cost, currencyCode)}</span>,
        },
        {
            key: 'discounts', label: t('Discounts'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{row.discounts > 0 ? `-${formatCurrency(row.discounts, currencyCode)}` : '—'}</span>,
        },
        {
            key: 'net_cost', label: t('Net Cost'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_cost, currencyCode)}</span>,
        },
        {
            key: 'line_total', label: t('Line Total'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.line_total, currencyCode)}</span>,
        },
    ], [formatCurrency, formatAmount, currencyCode]);

    const supplierColumns = useMemo(() => [
        { key: 'supplier_name', label: t('Supplier'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.supplier_name}</span> },
        { key: 'supplier_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.supplier_code}</span> },
        { key: 'po_count', label: t('POs'), sortable: true, className: 'text-center' },
        {
            key: 'total_spent', label: t('Total Spent'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spent, currencyCode)}</span>,
        },
        {
            key: 'total_paid', label: t('Total Paid'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span>,
        },
        {
            key: 'outstanding', label: t('Outstanding'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.outstanding, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'po_count', label: t('POs'), sortable: true, className: 'text-center' },
        {
            key: 'total_spent', label: t('Total Spent'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spent, currencyCode)}</span>,
        },
        {
            key: 'total_paid', label: t('Total Paid'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span>,
        },
        {
            key: 'outstanding', label: t('Outstanding'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.outstanding, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const paymentMethodColumns = useMemo(() => [
        { key: 'payment_method_label', label: t('Payment Method'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.payment_method_label}</span> },
        { key: 'payment_count', label: t('Transactions'), sortable: true, className: 'text-center' },
        {
            key: 'total_amount', label: t('Total Paid'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_amount, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const buyerColumns = useMemo(() => [
        { key: 'buyer_name', label: t('Buyer'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.buyer_name}</span> },
        { key: 'po_count', label: t('POs'), sortable: true, className: 'text-center' },
        {
            key: 'total_spent', label: t('Total Spent'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_spent, currencyCode)}</span>,
        },
        {
            key: 'total_paid', label: t('Total Paid'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_paid, currencyCode)}</span>,
        },
        {
            key: 'outstanding', label: t('Outstanding'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.outstanding, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'po_number', label: t('PO Number'), sortable: true, render: (row) => (
            <button
                type="button"
                onClick={() => setViewPoId(row.id)}
                className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap"
            >
                {row.po_number}
            </button>
        ) },
        { key: 'order_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.order_date)}</span> },
        { key: 'supplier', label: t('Supplier'), sortable: true, searchValue: (row) => [row.supplier?.name, row.supplier?.code].filter(Boolean).join(' '), render: (row) => <span className="whitespace-nowrap">{row.supplier?.name || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, searchValue: (row) => row.branch?.name, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        { key: 'creator', label: t('Buyer'), sortable: true, searchValue: (row) => row.creator?.name, render: (row) => <span className="whitespace-nowrap">{row.creator?.name || '—'}</span> },
        {
            key: 'status', label: t('Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.PENDING}`}>{t((row.status || '').replace(/_/g, ' '))}</span>,
        },
        {
            key: 'payment_status', label: t('Payment'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${PAYMENT_STATUS_BADGE[row.payment_status] || PAYMENT_STATUS_BADGE.UNPAID}`}>{t((row.payment_status || '').replace(/_/g, ' '))}</span>,
        },
        grandTotalColumn(),
        cashPaidColumn({ key: 'total_paid', label: t('Paid') }),
        balanceDueColumn({ label: t('Balance') }),
    ], [formatCurrency, formatDate, currencyCode, grandTotalColumn, cashPaidColumn, balanceDueColumn]);

    // --- Totals for DataTable footer ---
    const productTotals = useMemo(() => ({
        total_ordered_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_ordered_qty, 0)),
        total_received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_received_qty, 0)),
        gross_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_cost, 0), currencyCode),
        discounts: (rows) => {
            const t = rows.reduce((s, r) => s + r.discounts, 0);
            return t > 0 ? `-${formatCurrency(t, currencyCode)}` : '—';
        },
        net_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_cost, 0), currencyCode),
        line_total: (rows) => formatCurrency(rows.reduce((s, r) => s + r.line_total, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const supplierTotals = useMemo(() => ({
        total_spent: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spent, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        po_count: (rows) => rows.reduce((s, r) => s + r.po_count, 0),
    }), [formatCurrency, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_spent: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spent, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        po_count: (rows) => rows.reduce((s, r) => s + r.po_count, 0),
    }), [formatCurrency, currencyCode]);

    const paymentMethodTotals = useMemo(() => ({
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
        total_amount: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_amount, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const buyerTotals = useMemo(() => ({
        total_spent: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_spent, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        po_count: (rows) => rows.reduce((s, r) => s + r.po_count, 0),
    }), [formatCurrency, currencyCode]);

    const detailTotals = useMemo(() => ({
        grand_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.total_paid || 0), 0), currencyCode),
        balance_due: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.balance_due || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    // Render the active breakdown table
    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return (
                    <DataTable
                        card={false}
                        title={t('Product Procurement')}
                        columns={productColumns}
                        data={breakdowns.product || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="purchases-by-product"
                        emptyMessage={t('No product procurement data available.')}
                        totals={productTotals}
                        showAddedOn={false}
                    />
                );
            case 'supplier':
                return (
                    <DataTable
                        card={false}
                        title={t('Purchases by Supplier')}
                        columns={supplierColumns}
                        data={breakdowns.supplier || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="purchases-by-supplier"
                        emptyMessage={t('No supplier data available.')}
                        totals={supplierTotals}
                        showAddedOn={false}
                    />
                );
            case 'branch':
                return (
                    <DataTable
                        card={false}
                        title={t('Purchases by Branch / Location')}
                        columns={branchColumns}
                        data={breakdowns.branch || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="purchases-by-branch"
                        emptyMessage={t('No branch data available.')}
                        totals={branchTotals}
                        showAddedOn={false}
                    />
                );
            case 'payment_method':
                return (
                    <DataTable
                        card={false}
                        title={t('Purchases by Payment Method')}
                        columns={paymentMethodColumns}
                        data={breakdowns.payment_method || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="purchases-by-payment-method"
                        emptyMessage={t('No payment method data available.')}
                        totals={paymentMethodTotals}
                        showAddedOn={false}
                    />
                );
            case 'buyer':
                return (
                    <DataTable
                        card={false}
                        title={t('Purchases by Buyer')}
                        columns={buyerColumns}
                        data={breakdowns.buyer || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="purchases-by-buyer"
                        emptyMessage={t('No buyer data available.')}
                        totals={buyerTotals}
                        showAddedOn={false}
                    />
                );
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            {/* Page header with filters on the right */}
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Purchases & Procurement Analytics')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track procurement spend, supplier performance, fulfilment rates, and outstanding payables across branches')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                    <div className="flex items-center gap-2">
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Group By')}</label>
                        <select
                            value={groupBy}
                            onChange={(e) => setGroupBy(e.target.value)}
                            className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        >
                            {GROUP_BY_OPTIONS.map((o) => <option key={o.value} value={o.value}>{t(o.label)}</option>)}
                        </select>
                    </div>
                </div>
            </div>

            <FilterDropdown
                variant="section"
                storageKey="report-filters:purchases"
                filters={filterConfig}
                values={filterValues}
                onChange={handleFilterChange}
                onClear={() => handleFilterChange({})}
            />

            {/* Primary KPI Cards — Procurement Spend Focus */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard
                    title={t('Total Spent')}
                    value={summary ? formatCurrency(summary.total_spent, currencyCode) : '—'}
                    icon={DollarSign}
                    color="indigo"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Total Discounts')}
                    value={summary ? `-${formatCurrency(summary.total_discount, currencyCode)}` : '—'}
                    icon={Percent}
                    color="amber"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Net Cost')}
                    value={summary ? formatCurrency(summary.net_cost, currencyCode) : '—'}
                    icon={TrendingUp}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Tax + Shipping')}
                    value={summary ? formatCurrency((summary.total_tax || 0) + (summary.total_shipping || 0), currencyCode) : '—'}
                    icon={Layers}
                    color="purple"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Outstanding Payables')}
                    value={summary ? formatCurrency(summary.total_outstanding, currencyCode) : '—'}
                    icon={AlertCircle}
                    color="red"
                    loading={loadingSummary}
                />
            </div>

            {/* Secondary KPIs */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Total POs')}
                    value={summary?.total_pos?.toLocaleString() ?? '—'}
                    icon={ShoppingCart}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Total Paid')}
                    value={summary ? formatCurrency(summary.total_paid, currencyCode) : '—'}
                    icon={Wallet}
                    color="green"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Avg PO Value')}
                    value={summary ? formatCurrency(summary.avg_po_value, currencyCode) : '—'}
                    icon={Receipt}
                    color="purple"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Fulfilment Rate')}
                    value={summary ? `${summary.fulfilment_rate.toFixed(1)}%` : '—'}
                    icon={PackageCheck}
                    color="green"
                    loading={loadingSummary}
                />
            </div>

            {/* Charts Row 1: Trend + Status Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                        {t('Procurement Spend Trend')} {currencyCode ? `(${currencyCode})` : ''}
                    </h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                    ) : charts?.trend ? (
                        <LineChart data={charts.trend} height={350} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('PO Status')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                    ) : charts?.status_distribution?.length > 0 ? (
                        <PieChart data={charts.status_distribution} height={350} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>
                    )}
                </div>
            </div>

            {/* Charts Row 2: Payment Status + Top Suppliers + Top Products */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Payment Status')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.payment_status_distribution?.length > 0 ? (
                        <PieChart data={charts.payment_status_distribution} height={300} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Suppliers (by Spend)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_suppliers?.length > 0 ? (
                        <BarChart data={charts.top_suppliers} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Spend')} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Products (by Qty)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_products?.length > 0 ? (
                        <BarChart data={charts.top_products} color="#22c55e" height={300} seriesName={t('Qty Ordered')} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
            </div>

            {/* Breakdown Tables — Tabbed */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                {/* Tab header */}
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
                {/* Tab content */}
                <div className="p-4">
                    {renderBreakdownTable()}
                </div>
            </div>

            {/* PO Details */}
            <DataTable
                title={t('Purchase Order Details')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable={true}
                exportable={true}
                permissions={permissions}
                exportFilename="purchase-order-details"
                onRowClick={(row) => setViewPoId(row.id)}
                emptyMessage={t('No purchase order records found.')}
                totals={detailTotals}
            />

            {/* Purchase order detail modal */}
            <PurchaseOrderViewModal
                isOpen={!!viewPoId}
                onClose={() => setViewPoId(null)}
                purchaseOrderId={viewPoId}
                permissions={permissions}
            />
        </div>
    );
}
