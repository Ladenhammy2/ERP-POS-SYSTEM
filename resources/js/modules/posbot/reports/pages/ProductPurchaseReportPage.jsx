import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns,
    PRODUCT_FILTER, SUPPLIER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Package, DollarSign, TrendingUp, Percent, Calculator, ShoppingCart,
    Tag, Layers, Building2, Receipt, PackageCheck, Truck, Clock,
} from 'lucide-react';

const STATUS_OPTIONS = [
    { value: 'PENDING', label: t('Pending') },
    { value: 'PARTIALLY_RECEIVED', label: t('Partially Received') },
    { value: 'FULLY_RECEIVED', label: t('Fully Received') },
];

const BREAKDOWN_TABS = [
    { key: 'product', label: t('By Product'), icon: Package },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
    { key: 'supplier', label: t('By Supplier'), icon: Truck },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/product-purchase-reports/by-product',
    category: 'api/product-purchase-reports/by-category',
    brand: 'api/product-purchase-reports/by-brand',
    supplier: 'api/product-purchase-reports/by-supplier',
    branch: 'api/product-purchase-reports/by-branch',
};

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
    { value: 'yearly', label: t('Yearly') },
];

export default function ProductPurchaseReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    // Filters
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [branchId, setBranchId] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [brandId, setBrandId] = useState('');
    const [productId, setProductId] = useState('');
    const [supplierId, setSupplierId] = useState('');
    const [status, setStatus] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');


    const [activeBreakdownTab, setActiveBreakdownTab] = useState('product');

    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);

    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId) params.branch_id = branchId;
        if (categoryId) params.category_id = categoryId;
        if (brandId) params.brand_id = brandId;
        if (productId) params.product_id = productId;
        if (supplierId) params.supplier_id = supplierId;
        if (status) params.status = status;
        params.group_by = groupBy;
        return params;
    }, [dateRange, branchId, categoryId, brandId, productId, supplierId, status, groupBy]);

    const detailsTable = useServerTable('api/product-purchase-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'order_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/product-purchase-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load product purchase summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/product-purchase-reports/charts', { params })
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
        SUPPLIER_FILTER,
        { key: 'status', label: t('PO Status'), options: STATUS_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        product_id: productId ? String(productId) : '',
        supplier_id: supplierId ? String(supplierId) : '',
        status,
    }), [branchId, categoryId, brandId, productId, supplierId, status]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setProductId(values.product_id || '');
        setSupplierId(values.supplier_id || '');
        setStatus(values.status || '');
    }, []);

    // --- Columns ---
    const productColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400">{row.category}</div></div>
        ) },
        { key: 'sku', label: t('SKU'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'total_ordered_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_ordered_qty)}</span> },
        { key: 'total_received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_received_qty)}</span> },
        { key: 'received_rate', label: t('Recv. %'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.received_rate >= 100 ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>{row.received_rate.toFixed(1)}%</span> },
        { key: 'po_count', label: t('POs'), sortable: true, className: 'text-center' },
        { key: 'avg_unit_cost', label: t('Avg Cost'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_unit_cost, currencyCode)}</span> },
        { key: 'discounts', label: t('Discounts'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.discounts ? formatCurrency(row.discounts, currencyCode) : '—'}</span> },
        { key: 'total_cost', label: t('Total Cost'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_cost, currencyCode)}</span> },
        { key: 'last_purchased_at', label: t('Last Purchased'), sortable: true, render: (row) => row.last_purchased_at ? <span className="whitespace-nowrap">{formatDate(row.last_purchased_at)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const categoryColumns = useMemo(() => [
        { key: 'category_name', label: t('Category'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.category_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'total_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.received_qty)}</span> },
        { key: 'total_cost', label: t('Total Cost'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const brandColumns = useMemo(() => [
        { key: 'brand_name', label: t('Brand'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.brand_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'total_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.received_qty)}</span> },
        { key: 'total_cost', label: t('Total Cost'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const supplierColumns = useMemo(() => [
        { key: 'supplier_name', label: t('Supplier'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.supplier_name}</span> },
        { key: 'supplier_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.supplier_code}</span> },
        { key: 'total_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.received_qty)}</span> },
        { key: 'total_cost', label: t('Total Cost'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'total_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.received_qty)}</span> },
        { key: 'total_cost', label: t('Total Cost'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'po_number', label: t('PO #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.po_number}</span> },
        { key: 'order_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.order_date)}</span>, exportValue: (row) => formatDate(row.order_date) },
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category || '—'}</span> },
        { key: 'supplier', label: t('Supplier'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.supplier || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.status ? t(row.status) : '—'}</span> },
        { key: 'ordered_qty', label: t('Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.ordered_qty)}</span> },
        { key: 'received_qty', label: t('Received'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.received_qty)}</span> },
        { key: 'received_rate', label: t('Recv. %'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.received_rate >= 100 ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>{row.received_rate.toFixed(1)}%</span> },
        { key: 'unit_cost', label: t('Unit Cost'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.unit_cost, currencyCode)}</span> },
        { key: 'discount_amount', label: t('Discount'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.discount_amount ? formatCurrency(row.discount_amount, currencyCode) : '—'}</span> },
        { key: 'tax_amount', label: t('Tax'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.tax_amount ? formatCurrency(row.tax_amount, currencyCode) : '—'}</span> },
        { key: 'line_total', label: t('Line Total'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.line_total, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    // --- Totals ---
    const productTotals = useMemo(() => ({
        total_ordered_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_ordered_qty, 0)),
        total_received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_received_qty, 0)),
        po_count: (rows) => rows.reduce((s, r) => s + r.po_count, 0),
        discounts: (rows) => formatCurrency(rows.reduce((s, r) => s + r.discounts, 0), currencyCode),
        total_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_cost, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const categoryTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.received_qty, 0)),
        total_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_cost, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const brandTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.received_qty, 0)),
        total_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_cost, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const supplierTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.received_qty, 0)),
        total_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_cost, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.received_qty, 0)),
        total_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.total_cost, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const detailTotals = useMemo(() => ({
        ordered_qty: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.ordered_qty || 0), 0)),
        received_qty: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.received_qty || 0), 0)),
        discount_amount: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.discount_amount || 0), 0), currencyCode),
        tax_amount: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.tax_amount || 0), 0), currencyCode),
        line_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.line_total || 0), 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return <DataTable card={false} title={t('Purchases by Product')} columns={productColumns} data={breakdowns.product || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-purchases-by-product" emptyMessage={t('No product purchase data.')} totals={productTotals} showAddedOn={false} />;
            case 'category':
                return <DataTable card={false} title={t('Purchases by Category')} columns={categoryColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-purchases-by-category" emptyMessage={t('No category data.')} totals={categoryTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title={t('Purchases by Brand')} columns={brandColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-purchases-by-brand" emptyMessage={t('No brand data.')} totals={brandTotals} showAddedOn={false} />;
            case 'supplier':
                return <DataTable card={false} title={t('Purchases by Supplier')} columns={supplierColumns} data={breakdowns.supplier || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-purchases-by-supplier" emptyMessage={t('No supplier data.')} totals={supplierTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Purchases by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-purchases-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Product Purchase Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Analyze purchasing activity by product — quantities ordered and received, cost trends, supplier breakdowns, and PO status')}</p>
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

            <FilterDropdown variant="section" storageKey="report-filters:product-purchase" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Qty Ordered')} value={summary ? formatAmount(summary.total_ordered_qty) : '—'} icon={PackageCheck} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Qty Received')} value={summary ? formatAmount(summary.total_received_qty) : '—'} icon={Package} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Pending Qty')} value={summary ? formatAmount(summary.pending_qty) : '—'} icon={Clock} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Total Cost')} value={summary ? formatCurrency(summary.total_cost, currencyCode) : '—'} icon={DollarSign} color="green" loading={loadingSummary} />
                <KpiCard title={t('Received Rate')} value={summary ? `${summary.received_rate.toFixed(1)}%` : '—'} icon={Percent} color={summary?.received_rate >= 100 ? 'green' : 'amber'} loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Total Discounts')} value={summary ? formatCurrency(summary.total_discounts, currencyCode) : '—'} icon={Receipt} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Total Tax')} value={summary ? formatCurrency(summary.total_tax, currencyCode) : '—'} icon={Receipt} color="purple" loading={loadingSummary} />
                <KpiCard title={t('Avg Unit Cost')} value={summary ? formatCurrency(summary.avg_unit_cost, currencyCode) : '—'} icon={Calculator} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Avg PO Value')} value={summary ? formatCurrency(summary.avg_po_value, currencyCode) : '—'} icon={ShoppingCart} color="indigo" loading={loadingSummary} />
            </div>

            {/* Charts Row 1: Trend + Category Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Cost & Quantity Trend')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Cost by Category')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.category_distribution?.length > 0 ? <PieChart data={charts.category_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2: Top by cost/qty/pending */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Cost')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_cost?.length > 0 ? <BarChart data={charts.top_by_cost} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Cost')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Quantity')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_quantity?.length > 0 ? <BarChart data={charts.top_by_quantity} color="#f59e0b" height={300} seriesName={t('Qty')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Pending Qty')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_pending?.length > 0 ? <BarChart data={charts.top_by_pending} color="#ef4444" height={300} seriesName={t('Pending')} />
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

            {/* Product Purchase Details */}
            <DataTable
                title={t('Product Purchase Details')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="product-purchase-details"
                emptyMessage={t('No product purchases found.')}
                totals={detailTotals}
                showAddedOn={false}
            />
        </div>
    );
}
