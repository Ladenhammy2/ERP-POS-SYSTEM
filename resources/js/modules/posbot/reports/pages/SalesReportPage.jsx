import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useColumnPresets, useToast, useT, useServerTable,
    useLazyBreakdowns,
    CUSTOMER_FILTER, USER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    ShoppingCart, DollarSign, Wallet, AlertCircle, Percent, Calculator,
    TrendingUp, Users, Package, PackageCheck, CreditCard, Building2,
    Layers, Receipt, User, Tag,
} from 'lucide-react';
import { SaleViewModal } from '../../sales';

const STATUS_OPTIONS = [
    { value: 'DRAFT', label: t('Draft') },
    { value: 'COMPLETED', label: t('Completed') },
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
    DRAFT: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    COMPLETED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    CANCELLED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const PAYMENT_STATUS_BADGE = {
    UNPAID: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
    PARTIALLY_PAID: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    PAID: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
};

const BREAKDOWN_TABS = [
    { key: 'product', label: t('By Product'), icon: Package },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
    { key: 'customer', label: t('By Customer'), icon: Users },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'payment_method', label: t('By Payment Method'), icon: CreditCard },
    { key: 'sales_person', label: t('By Sales Person'), icon: User },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/sales-reports/by-product',
    category: 'api/sales-reports/by-category',
    brand: 'api/sales-reports/by-brand',
    customer: 'api/sales-reports/by-customer',
    branch: 'api/sales-reports/by-branch',
    payment_method: 'api/sales-reports/by-payment-method',
    sales_person: 'api/sales-reports/by-sales-person',
};

export default function SalesReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';

    // Filter state
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [status, setStatus] = useState('');
    const [paymentStatus, setPaymentStatus] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [salesPersonId, setSalesPersonId] = useState('');
    const [branchId, setBranchId] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [brandId, setBrandId] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');

    // Active breakdown tab
    const [activeBreakdownTab, setActiveBreakdownTab] = useState('product');

    // Report data state
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    // Loading state
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    // Sale detail modal
    const [viewSaleId, setViewSaleId] = useState(null);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (status) params.status = status;
        if (paymentStatus) params.payment_status = paymentStatus;
        if (customerId) params.customer_id = customerId;
        if (salesPersonId) params.sales_person_id = salesPersonId;
        if (branchId) params.branch_id = branchId;
        if (categoryId) params.category_id = categoryId;
        if (brandId) params.brand_id = brandId;
        params.group_by = groupBy;
        return params;
    }, [dateRange, status, paymentStatus, customerId, salesPersonId, branchId, categoryId, brandId, groupBy]);

    const detailsTable = useServerTable('api/sales-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'sale_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/sales-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load sales summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/sales-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

    }, [buildParams, toast]);

    // Breakdown tabs fetch lazily — only the active tab hits the server,
    // cached per tab until the filter params change
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    // Fetch on mount and when filters change
    useEffect(() => {
        fetchAll();
    }, [fetchAll]);

    const hasActiveFilters = dateRange.start || dateRange.end || status || paymentStatus || customerId || salesPersonId || branchId || categoryId || brandId;

    const clearFilters = () => {
        setDateRange({ start: '', end: '' });
        setStatus('');
        setPaymentStatus('');
        setCustomerId('');
        setSalesPersonId('');
        setBranchId('');
        setCategoryId('');
        setBrandId('');
    };

    // Shared FilterDropdown config
    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        {
            key: 'category_id',
            label: t('Category'),
            asyncOptions: { endpoint: 'api/product-categories/search', resolveEndpoint: (id) => `api/product-categories/${id}/lookup`, valueKey: 'id', labelKey: 'name', serverSearch: true },
        },
        {
            key: 'brand_id',
            label: t('Brand'),
            asyncOptions: { endpoint: 'api/product-brands/search', resolveEndpoint: (id) => `api/product-brands/${id}`, valueKey: 'id', labelKey: 'name', serverSearch: true },
        },
        CUSTOMER_FILTER,
        { ...USER_FILTER, key: 'sales_person_id', label: t('Sales Person') },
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
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        customer_id: customerId ? String(customerId) : '',
        sales_person_id: salesPersonId ? String(salesPersonId) : '',
        status,
        payment_status: paymentStatus,
    }), [branchId, categoryId, brandId, customerId, salesPersonId, status, paymentStatus]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setCustomerId(values.customer_id || '');
        setSalesPersonId(values.sales_person_id || '');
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
            key: 'total_qty', label: t('Qty Sold'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span>,
        },
        {
            key: 'avg_sell_price', label: t('Avg Price'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_sell_price, currencyCode)}</span>,
        },
        {
            key: 'gross_sales', label: t('Gross Sales'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.gross_sales, currencyCode)}</span>,
        },
        {
            key: 'discounts', label: t('Discounts'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{row.discounts > 0 ? `-${formatCurrency(row.discounts, currencyCode)}` : '—'}</span>,
        },
        {
            key: 'net_revenue', label: t('Net Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span>,
        },
        {
            key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-slate-500 whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span>,
        },
        {
            key: 'gross_profit', label: t('Gross Profit'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap font-medium ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span>,
        },
        {
            key: 'margin', label: t('Margin %'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{toFixed(row.margin)}%</span>,
        },
    ], [formatCurrency, formatAmount, toFixed, currencyCode]);

    const categoryColumns = useMemo(() => [
        { key: 'category_name', label: t('Category'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.category_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        {
            key: 'total_qty', label: t('Qty Sold'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span>,
        },
        {
            key: 'gross_sales', label: t('Gross Sales'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.gross_sales, currencyCode)}</span>,
        },
        {
            key: 'discounts', label: t('Discounts'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{row.discounts > 0 ? `-${formatCurrency(row.discounts, currencyCode)}` : '—'}</span>,
        },
        {
            key: 'net_revenue', label: t('Net Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span>,
        },
        {
            key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-slate-500 whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span>,
        },
        {
            key: 'gross_profit', label: t('Gross Profit'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap font-medium ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span>,
        },
        {
            key: 'margin', label: t('Margin %'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{toFixed(row.margin)}%</span>,
        },
    ], [formatCurrency, formatAmount, toFixed, currencyCode]);

    const brandColumns = useMemo(() => [
        { key: 'brand_name', label: t('Brand'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.brand_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        {
            key: 'total_qty', label: t('Qty Sold'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span>,
        },
        {
            key: 'gross_sales', label: t('Gross Sales'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.gross_sales, currencyCode)}</span>,
        },
        {
            key: 'discounts', label: t('Discounts'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{row.discounts > 0 ? `-${formatCurrency(row.discounts, currencyCode)}` : '—'}</span>,
        },
        {
            key: 'net_revenue', label: t('Net Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span>,
        },
        {
            key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-slate-500 whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span>,
        },
        {
            key: 'gross_profit', label: t('Gross Profit'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap font-medium ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span>,
        },
        {
            key: 'margin', label: t('Margin %'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{toFixed(row.margin)}%</span>,
        },
    ], [formatCurrency, formatAmount, toFixed, currencyCode]);

    const customerColumns = useMemo(() => [
        { key: 'customer_name', label: t('Customer'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.customer_name}</span> },
        { key: 'customer_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.customer_code}</span> },
        { key: 'sale_count', label: t('Sales'), sortable: true, className: 'text-center' },
        {
            key: 'total_revenue', label: t('Total Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span>,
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
        { key: 'sale_count', label: t('Sales'), sortable: true, className: 'text-center' },
        {
            key: 'total_revenue', label: t('Total Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span>,
        },
        {
            key: 'net_revenue', label: t('Net Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span>,
        },
        {
            key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right',
            render: (row) => <span className="text-slate-500 whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span>,
        },
        {
            key: 'gross_profit', label: t('Gross Profit'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap font-medium ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span>,
        },
        {
            key: 'margin', label: t('Margin %'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{toFixed(row.margin)}%</span>,
        },
        {
            key: 'outstanding', label: t('Outstanding'), sortable: true, className: 'text-right',
            render: (row) => <span className={`whitespace-nowrap ${row.outstanding > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-400'}`}>{formatCurrency(row.outstanding, currencyCode)}</span>,
        },
    ], [formatCurrency, toFixed, currencyCode]);

    const paymentMethodColumns = useMemo(() => [
        { key: 'payment_method_label', label: t('Payment Method'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.payment_method_label}</span> },
        { key: 'payment_count', label: t('Transactions'), sortable: true, className: 'text-center' },
        {
            key: 'total_amount', label: t('Total Collected'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.total_amount, currencyCode)}</span>,
        },
    ], [formatCurrency, currencyCode]);

    const salesPersonColumns = useMemo(() => [
        { key: 'sales_person_name', label: t('Sales Person'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.sales_person_name}</span> },
        { key: 'sale_count', label: t('Sales'), sortable: true, className: 'text-center' },
        {
            key: 'total_revenue', label: t('Total Revenue'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_revenue, currencyCode)}</span>,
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
        { key: 'invoice_no', label: t('Invoice No'), sortable: true, render: (row) => (
            <button
                type="button"
                onClick={() => setViewSaleId(row.id)}
                className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline whitespace-nowrap"
            >
                {row.invoice_no}
            </button>
        ) },
        { key: 'sale_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.sale_date)}</span> },
        { key: 'customer', label: t('Customer'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.customer?.name || t('Walk-in Customer')}</span> },
        { key: 'sales_person', label: t('Sales Person'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.sales_person?.name || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        {
            key: 'status', label: t('Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.DRAFT}`}>{t(row.status)}</span>,
        },
        {
            key: 'payment_status', label: t('Payment'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${PAYMENT_STATUS_BADGE[row.payment_status] || PAYMENT_STATUS_BADGE.UNPAID}`}>{t((row.payment_status || '').replace(/_/g, ' '))}</span>,
        },
        {
            key: 'total_discount', label: t('Discount'), className: 'text-right',
            render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{parseFloat(row.total_discount || 0) > 0 ? `-${formatCurrency(row.total_discount, currencyCode)}` : '—'}</span>,
        },
        grandTotalColumn(),
        cashPaidColumn({ label: t('Paid') }),
        balanceDueColumn({ label: t('Balance') }),
    ], [formatCurrency, formatDate, currencyCode, grandTotalColumn, cashPaidColumn, balanceDueColumn]);

    // --- Totals for DataTable footer ---
    const productTotals = useMemo(() => ({
        product_count: (rows) => rows.reduce((s, r) => s + (r.product_count || 0), 0),
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        gross_sales: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_sales, 0), currencyCode),
        discounts: (rows) => {
            const t = rows.reduce((s, r) => s + r.discounts, 0);
            return t > 0 ? `-${formatCurrency(t, currencyCode)}` : '—';
        },
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const customerTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        sale_count: (rows) => rows.reduce((s, r) => s + r.sale_count, 0),
    }), [formatCurrency, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        sale_count: (rows) => rows.reduce((s, r) => s + r.sale_count, 0),
    }), [formatCurrency, currencyCode]);

    const paymentMethodTotals = useMemo(() => ({
        payment_count: (rows) => rows.reduce((s, r) => s + r.payment_count, 0),
        total_amount: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_amount, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const salesPersonTotals = useMemo(() => ({
        total_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_revenue, 0), currencyCode),
        total_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_paid, 0), currencyCode),
        outstanding: (rows) => formatCurrency(rows.reduce((s, r) => s + r.outstanding, 0), currencyCode),
        sale_count: (rows) => rows.reduce((s, r) => s + r.sale_count, 0),
    }), [formatCurrency, currencyCode]);

    const detailTotals = useMemo(() => ({
        total_discount: (rows) => {
            const t = rows.reduce((s, r) => s + parseFloat(r.total_discount || 0), 0);
            return t > 0 ? `-${formatCurrency(t, currencyCode)}` : '—';
        },
        grand_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0), currencyCode),
        amount_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.amount_paid || 0), 0), currencyCode),
        balance_due: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.balance_due || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    // Render the active breakdown table
    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return (
                    <DataTable
                        card={false}
                        title={t('Product Performance')}
                        columns={productColumns}
                        data={breakdowns.product || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-product"
                        emptyMessage={t('No product sales data available.')}
                        totals={productTotals}
                        showAddedOn={false}
                    />
                );
            case 'category':
                return (
                    <DataTable
                        card={false}
                        title={t('Product Performance by Category')}
                        columns={categoryColumns}
                        data={breakdowns.category || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-category"
                        emptyMessage={t('No category sales data available.')}
                        totals={productTotals}
                        showAddedOn={false}
                    />
                );
            case 'brand':
                return (
                    <DataTable
                        card={false}
                        title={t('Product Performance by Brand')}
                        columns={brandColumns}
                        data={breakdowns.brand || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-brand"
                        emptyMessage={t('No brand sales data available.')}
                        totals={productTotals}
                        showAddedOn={false}
                    />
                );
            case 'customer':
                return (
                    <DataTable
                        card={false}
                        title={t('Sales by Customer')}
                        columns={customerColumns}
                        data={breakdowns.customer || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-customer"
                        emptyMessage={t('No customer sales data available.')}
                        totals={customerTotals}
                        showAddedOn={false}
                    />
                );
            case 'branch':
                return (
                    <DataTable
                        card={false}
                        title={t('Sales by Branch / Location')}
                        columns={branchColumns}
                        data={breakdowns.branch || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-branch"
                        emptyMessage={t('No branch sales data available.')}
                        totals={branchTotals}
                        showAddedOn={false}
                    />
                );
            case 'payment_method':
                return (
                    <DataTable
                        card={false}
                        title={t('Sales by Payment Method')}
                        columns={paymentMethodColumns}
                        data={breakdowns.payment_method || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-payment-method"
                        emptyMessage={t('No payment method data available.')}
                        totals={paymentMethodTotals}
                        showAddedOn={false}
                    />
                );
            case 'sales_person':
                return (
                    <DataTable
                        card={false}
                        title={t('Sales by Sales Person')}
                        columns={salesPersonColumns}
                        data={breakdowns.sales_person || []}
                        loading={loadingBreakdown}
                        searchable={true}
                        exportable={true}
                        permissions={permissions}
                        exportFilename="sales-by-sales-person"
                        emptyMessage={t('No sales person data available.')}
                        totals={salesPersonTotals}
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
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Sales & Profitability Analytics')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Real-time visibility into net revenue, gross profit margins, COGS, top products, customer trends, and payment collections')}</p>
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
                storageKey="report-filters:sales"
                filters={filterConfig}
                values={filterValues}
                onChange={handleFilterChange}
                onClear={() => handleFilterChange({})}
            />

            {/* Primary KPI Cards — Profitability Focus */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard
                    title={t('Gross Revenue')}
                    value={summary ? formatCurrency(summary.gross_revenue, currencyCode) : '—'}
                    icon={DollarSign}
                    color="indigo"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Total Discounts')}
                    value={summary ? `-${formatCurrency((summary.line_discounts || 0) + (summary.invoice_discounts || 0), currencyCode)}` : '—'}
                    icon={Percent}
                    color="amber"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Net Revenue')}
                    value={summary ? formatCurrency(summary.net_revenue, currencyCode) : '—'}
                    icon={TrendingUp}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Estimated COGS')}
                    value={summary ? formatCurrency(summary.cogs, currencyCode) : '—'}
                    icon={Layers}
                    color="red"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Gross Profit')}
                    value={summary ? `${formatCurrency(summary.gross_profit, currencyCode)} (${summary.gross_profit_margin.toFixed(1)}%)` : '—'}
                    icon={Calculator}
                    color="green"
                    loading={loadingSummary}
                />
            </div>

            {/* Secondary KPIs */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Total Sales Count')}
                    value={summary?.total_sales?.toLocaleString() ?? '—'}
                    icon={ShoppingCart}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Total Collected')}
                    value={summary ? formatCurrency(summary.total_collected, currencyCode) : '—'}
                    icon={Wallet}
                    color="green"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Outstanding Balance')}
                    value={summary ? formatCurrency(summary.total_outstanding, currencyCode) : '—'}
                    icon={AlertCircle}
                    color="red"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Avg Order Value')}
                    value={summary ? formatCurrency(summary.avg_sale_value, currencyCode) : '—'}
                    icon={Receipt}
                    color="purple"
                    loading={loadingSummary}
                />
            </div>

            {/* Charts Row 1: Trend + Status Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                        {t('Sales & Profitability Trend')} {currencyCode ? `(${currencyCode})` : ''}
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
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Sales by Status')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                    ) : charts?.status_distribution?.length > 0 ? (
                        <PieChart data={charts.status_distribution} height={350} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>
                    )}
                </div>
            </div>

            {/* Charts Row 2: Payment Status + Top Customers + Top Products */}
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
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Customers')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_customers?.length > 0 ? (
                        <BarChart data={charts.top_customers} color="#6366f1" height={300} currency={currencyCode} seriesName="Revenue" />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 5 Products (by Qty)')}</h3>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                    ) : charts?.top_products?.length > 0 ? (
                        <BarChart data={charts.top_products} color="#22c55e" height={300} seriesName="Qty Sold" />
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

            {/* Sale Details */}
            <DataTable
                title={t('Sale Details')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable={true}
                exportable={true}
                permissions={permissions}
                exportFilename="sale-details"
                onRowClick={(row) => setViewSaleId(row.id)}
                emptyMessage={t('No sale records found.')}
                totals={detailTotals}
            />

            {/* Sale detail modal */}
            <SaleViewModal
                isOpen={!!viewSaleId}
                onClose={() => setViewSaleId(null)}
                saleId={viewSaleId}
                permissions={permissions}
            />
        </div>
    );
}
