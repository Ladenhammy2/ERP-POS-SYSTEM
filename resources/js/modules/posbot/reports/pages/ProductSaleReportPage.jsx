import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useServerTable, useLazyBreakdowns,
    PRODUCT_FILTER, CUSTOMER_FILTER, USER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Package, DollarSign, TrendingUp, Percent, Calculator, ShoppingCart,
    Tag, Layers, Building2, Receipt, PackageCheck,
} from 'lucide-react';

const PRICE_TYPE_OPTIONS = [
    { value: 'retail', label: 'Retail' },
    { value: 'wholesale', label: 'Wholesale' },
];

const BREAKDOWN_TABS = [
    { key: 'product', label: 'By Product', icon: Package },
    { key: 'category', label: 'By Category', icon: Tag },
    { key: 'brand', label: 'By Brand', icon: Layers },
    { key: 'branch', label: 'By Branch', icon: Building2 },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/product-sale-reports/by-product',
    category: 'api/product-sale-reports/by-category',
    brand: 'api/product-sale-reports/by-brand',
    branch: 'api/product-sale-reports/by-branch',
};

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: 'Daily' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'monthly', label: 'Monthly' },
    { value: 'yearly', label: 'Yearly' },
];

export default function ProductSaleReportPage({ permissions = [] }) {
    const toast = useToast();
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
    const [customerId, setCustomerId] = useState('');
    const [salesPersonId, setSalesPersonId] = useState('');
    const [priceType, setPriceType] = useState('');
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
        if (customerId) params.customer_id = customerId;
        if (salesPersonId) params.sales_person_id = salesPersonId;
        if (priceType) params.price_type = priceType;
        params.group_by = groupBy;
        return params;
    }, [dateRange, branchId, categoryId, brandId, productId, customerId, salesPersonId, priceType, groupBy]);

    const detailsTable = useServerTable('api/product-sale-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'sale_date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/product-sale-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error('Failed to load product sale summary'))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/product-sale-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error('Failed to load chart data'))
            .finally(() => setLoadingCharts(false));

    }, [buildParams, toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);

    // Breakdown tabs fetch lazily - only the active tab hits the server
    const { data: breakdowns, loading: loadingBreakdown } = useLazyBreakdowns(
        BREAKDOWN_ENDPOINTS, activeBreakdownTab, buildParams, toast
    );

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'category_id', label: 'Category', asyncOptions: { endpoint: 'api/product-categories/search', resolveEndpoint: (id) => `api/product-categories/${id}/lookup`, valueKey: 'id', labelKey: 'name', serverSearch: true } },
        { key: 'brand_id', label: 'Brand', asyncOptions: { endpoint: 'api/product-brands/search', resolveEndpoint: (id) => `api/product-brands/${id}/lookup`, valueKey: 'id', labelKey: 'name', serverSearch: true } },
        PRODUCT_FILTER,
        CUSTOMER_FILTER,
        { ...USER_FILTER, key: 'sales_person_id', label: 'Sales Person' },
        { key: 'price_type', label: 'Price Type', options: PRICE_TYPE_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        product_id: productId ? String(productId) : '',
        customer_id: customerId ? String(customerId) : '',
        sales_person_id: salesPersonId ? String(salesPersonId) : '',
        price_type: priceType,
    }), [branchId, categoryId, brandId, productId, customerId, salesPersonId, priceType]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setProductId(values.product_id || '');
        setCustomerId(values.customer_id || '');
        setSalesPersonId(values.sales_person_id || '');
        setPriceType(values.price_type || '');
    }, []);

    // --- Columns ---
    const productColumns = useMemo(() => [
        { key: 'product_name', label: 'Product', sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400">{row.category}</div></div>
        ) },
        { key: 'sku', label: 'SKU', sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'total_qty', label: 'Qty Sold', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'order_count', label: 'Orders', sortable: true, className: 'text-center' },
        { key: 'avg_sell_price', label: 'Avg Price', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_sell_price, currencyCode)}</span> },
        { key: 'net_revenue', label: 'Revenue', sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: 'COGS', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: 'Profit', sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'margin', label: 'Margin', sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.margin >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.margin.toFixed(1)}%</span> },
        { key: 'last_sold_at', label: 'Last Sold', sortable: true, render: (row) => row.last_sold_at ? <span className="whitespace-nowrap">{formatDate(row.last_sold_at)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const categoryColumns = useMemo(() => [
        { key: 'category_name', label: 'Category', sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.category_name}</span> },
        { key: 'product_name', label: 'Product', sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'total_qty', label: 'Qty Sold', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'order_count', label: 'Orders', sortable: true, className: 'text-center' },
        { key: 'avg_sell_price', label: 'Avg Price', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_sell_price, currencyCode)}</span> },
        { key: 'net_revenue', label: 'Revenue', sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: 'COGS', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: 'Profit', sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'margin', label: 'Margin', sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.margin >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.margin.toFixed(1)}%</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const brandColumns = useMemo(() => [
        { key: 'brand_name', label: 'Brand', sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.brand_name}</span> },
        { key: 'product_name', label: 'Product', sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'total_qty', label: 'Qty Sold', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'order_count', label: 'Orders', sortable: true, className: 'text-center' },
        { key: 'avg_sell_price', label: 'Avg Price', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.avg_sell_price, currencyCode)}</span> },
        { key: 'net_revenue', label: 'Revenue', sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: 'COGS', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: 'Profit', sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'margin', label: 'Margin', sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.margin >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.margin.toFixed(1)}%</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: 'Branch', sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: 'Code', sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'total_qty', label: 'Qty Sold', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_qty)}</span> },
        { key: 'net_revenue', label: 'Revenue', sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: 'COGS', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: 'Profit', sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'invoice_no', label: 'Invoice #', sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.invoice_no}</span> },
        { key: 'sale_date', label: 'Date', sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.sale_date)}</span>, exportValue: (row) => formatDate(row.sale_date) },
        { key: 'product_name', label: 'Product', sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: 'Category', sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category || '—'}</span> },
        { key: 'branch', label: 'Branch', sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'customer', label: 'Customer', sortable: true, render: (row) => <span className="whitespace-nowrap">{row.customer || '—'}</span> },
        { key: 'quantity', label: 'Qty', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.quantity)}</span> },
        { key: 'unit_price', label: 'Unit Price', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.unit_price, currencyCode)}</span> },
        { key: 'discount_amount', label: 'Discount', sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.discount_amount ? formatCurrency(row.discount_amount, currencyCode) : '—'}</span> },
        { key: 'invoice_discount_share', label: 'Invoice Discount', className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{row.invoice_discount_share > 0 ? `-${formatCurrency(row.invoice_discount_share, currencyCode)}` : '—'}</span> },
        { key: 'line_total', label: 'Line Total', sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.line_total, currencyCode)}</span> },
        { key: 'gross_profit', label: 'Profit', sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'margin', label: 'Margin', sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.margin >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.margin.toFixed(1)}%</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    // --- Totals ---
    const productTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        order_count: (rows) => rows.reduce((s, r) => s + r.order_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_qty: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_qty, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const detailTotals = useMemo(() => ({
        quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.quantity || 0), 0)),
        line_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.line_total || 0), 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.gross_profit || 0), 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return <DataTable card={false} title="Sales by Product" columns={productColumns} data={breakdowns.product || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-sales-by-product" emptyMessage="No product sales data." totals={productTotals} showAddedOn={false} />;
            case 'category':
                return <DataTable card={false} title="Sales by Category" columns={categoryColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-sales-by-category" emptyMessage="No category data." totals={productTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title="Sales by Brand" columns={brandColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-sales-by-brand" emptyMessage="No brand data." totals={productTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title="Sales by Branch" columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-sales-by-branch" emptyMessage="No branch data." totals={branchTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Product Sale Report</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">Analyze sales performance by product — units sold, revenue, discounts, cost, profit, and margins</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker startDate={dateRange.start} endDate={dateRange.end} onChange={(start, end) => setDateRange({ start, end })} />
                    <div className="flex items-center gap-2">
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Group By</label>
                        <select value={groupBy} onChange={(e) => setGroupBy(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                            {GROUP_BY_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:product-sale" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title="Qty Sold" value={summary ? formatAmount(summary.total_qty_sold) : '—'} icon={PackageCheck} color="indigo" loading={loadingSummary} />
                <KpiCard title="Products Sold" value={summary?.total_products_sold?.toLocaleString() ?? '—'} icon={Package} color="blue" loading={loadingSummary} />
                <KpiCard title="Net Revenue" value={summary ? formatCurrency(summary.net_revenue, currencyCode) : '—'} icon={DollarSign} color="green" loading={loadingSummary} />
                <KpiCard title="Gross Profit" value={summary ? formatCurrency(summary.gross_profit, currencyCode) : '—'} icon={TrendingUp} color={summary?.gross_profit >= 0 ? 'green' : 'red'} loading={loadingSummary} />
                <KpiCard title="Margin" value={summary ? `${summary.margin.toFixed(1)}%` : '—'} icon={Percent} color={summary?.margin >= 0 ? 'green' : 'red'} loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title="Total Discounts" value={summary ? formatCurrency(summary.total_discounts, currencyCode) : '—'} icon={Receipt} color="amber" loading={loadingSummary} />
                <KpiCard title="Total Orders" value={summary?.total_orders?.toLocaleString() ?? '—'} icon={ShoppingCart} color="purple" loading={loadingSummary} />
                <KpiCard title="Avg Selling Price" value={summary ? formatCurrency(summary.avg_selling_price, currencyCode) : '—'} icon={Calculator} color="blue" loading={loadingSummary} />
                <KpiCard title="Avg Order Value" value={summary ? formatCurrency(summary.avg_order_value, currencyCode) : '—'} icon={Calculator} color="indigo" loading={loadingSummary} />
            </div>

            {/* Charts Row 1: Trend + Category Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Revenue & Profit Trend {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>Loading chart...</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>No data available.</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Revenue by Category</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>Loading chart...</div>
                        : charts?.category_distribution?.length > 0 ? <PieChart data={charts.category_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>No data available.</div>}
                </div>
            </div>

            {/* Charts Row 2: Top by revenue/qty/profit */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Top 10 by Revenue</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>Loading chart...</div>
                        : charts?.top_by_revenue?.length > 0 ? <BarChart data={charts.top_by_revenue} color="#6366f1" height={300} currency={currencyCode} seriesName="Revenue" />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>No data available.</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Top 10 by Quantity</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>Loading chart...</div>
                        : charts?.top_by_quantity?.length > 0 ? <BarChart data={charts.top_by_quantity} color="#f59e0b" height={300} seriesName="Qty" />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>No data available.</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Top 10 by Profit</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>Loading chart...</div>
                        : charts?.top_by_profit?.length > 0 ? <BarChart data={charts.top_by_profit} color="#22c55e" height={300} currency={currencyCode} seriesName="Profit" />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>No data available.</div>}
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
                                    <Icon className="w-4 h-4" />{tab.label}
                                </button>
                            );
                        })}
                    </nav>
                </div>
                <div className="p-4">{renderBreakdownTable()}</div>
            </div>

            {/* Product Sale Details */}
            <DataTable
                title="Product Sale Details"
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="product-sale-details"
                emptyMessage="No product sales found."
                totals={detailTotals}
                showAddedOn={false}
            />
        </div>
    );
}
