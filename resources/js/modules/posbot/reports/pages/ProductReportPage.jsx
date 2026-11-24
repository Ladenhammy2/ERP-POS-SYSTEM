import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, SUPPLIER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Package, DollarSign, TrendingUp, Percent, ShoppingCart, Receipt, Boxes, Wallet,
    PackageCheck, Tag, Layers, Building2, ArrowLeftRight,
} from 'lucide-react';

const STATUS_OPTIONS = [
    { value: 'COMPLETED', label: t('Completed') },
    { value: 'PENDING', label: t('Pending') },
    { value: 'CANCELLED', label: t('Cancelled') },
];

const BREAKDOWN_TABS = [
    { key: 'product', label: t('By Product'), icon: Package },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'movements', label: t('Stock Movements'), icon: ArrowLeftRight },
];

const BREAKDOWN_ENDPOINTS = {
    product: 'api/product-reports/by-product',
    category: 'api/product-reports/by-category',
    brand: 'api/product-reports/by-brand',
    branch: 'api/product-reports/by-branch',
};

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
    { value: 'yearly', label: t('Yearly') },
];

const STOCK_STATUS_BADGE = {
    IN_STOCK: { label: t('In Stock'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    LOW_STOCK: { label: t('Low Stock'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    OUT_OF_STOCK: { label: t('Out of Stock'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    OVERSTOCK: { label: t('Overstock'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
};

const MOVEMENT_TYPE_BADGE = {
    POS_SALE: { label: t('POS Sale'), className: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    SALE_REVERSAL: { label: t('Sale Reversal'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    PURCHASE_RECEIPT: { label: t('Purchase Receipt'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    GRN_REVERSAL: { label: t('GRN Reversal'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    ADJUSTMENT_ADD: { label: t('Adjustment (+)'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    ADJUSTMENT_SUBTRACT: { label: t('Adjustment (-)'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    TRANSFER_IN: { label: t('Transfer In'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    TRANSFER_OUT: { label: t('Transfer Out'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    OPENING_STOCK: { label: t('Opening Stock'), className: 'bg-slate-100 text-slate-700 dark:bg-slate-900/30 dark:text-slate-400' },
};

function StockStatusBadge({ status }) {
    const t = useT();
    const cfg = STOCK_STATUS_BADGE[status] || STOCK_STATUS_BADGE.IN_STOCK;
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cfg.className}`}>{t(cfg.label)}</span>;
}

function MovementTypeBadge({ type }) {
    const t = useT();
    const cfg = MOVEMENT_TYPE_BADGE[type] || { label: type, className: 'bg-slate-100 text-slate-700 dark:bg-slate-900/30 dark:text-slate-400' };
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cfg.className}`}>{t(cfg.label)}</span>;
}

export default function ProductReportPage({ permissions = [] }) {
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

    const detailsTable = useServerTable('api/product-reports/details', {
        baseParams: buildParams(),
        defaultSort: 'date',
    });

    const movementsTable = useServerTable('api/product-reports/movements', {
        baseParams: buildParams(),
        defaultSort: 'date',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/product-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load product summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/product-reports/charts', { params })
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
        { key: 'status', label: t('Sale Status'), options: STATUS_OPTIONS },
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
            <div className="text-xs text-slate-400">{row.category} · {row.brand}</div></div>
        ) },
        { key: 'sku', label: t('SKU'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.on_hand)}</span> },
        { key: 'stock_status', label: t('Stock Status'), sortable: true, className: 'text-center', render: (row) => <StockStatusBadge status={row.stock_status} /> },
        { key: 'qty_sold', label: t('Qty Sold'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_sold)}</span> },
        { key: 'qty_ordered', label: t('Qty Ordered'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_ordered)}</span> },
        { key: 'net_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: t('Profit'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'margin', label: t('Margin'), sortable: true, className: 'text-right', render: (row) => <span className={`whitespace-nowrap ${row.margin >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{row.margin.toFixed(1)}%</span> },
        { key: 'purchase_cost', label: t('Purchase Cost'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.purchase_cost, currencyCode)}</span> },
        { key: 'last_sold_at', label: t('Last Sold'), sortable: true, render: (row) => row.last_sold_at ? <span className="whitespace-nowrap">{formatDate(row.last_sold_at)}</span> : <span className="text-slate-400">—</span> },
        { key: 'last_purchased_at', label: t('Last Purchased'), sortable: true, render: (row) => row.last_purchased_at ? <span className="whitespace-nowrap">{formatDate(row.last_purchased_at)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const categoryColumns = useMemo(() => [
        { key: 'category_name', label: t('Category'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.category_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'qty_sold', label: t('Qty Sold'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_sold)}</span> },
        { key: 'net_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: t('Profit'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'qty_purchased', label: t('Qty Purchased'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_purchased)}</span> },
        { key: 'stock_on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.stock_on_hand)}</span> },
        { key: 'stock_value_cost', label: t('Stock Value'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const brandColumns = useMemo(() => [
        { key: 'brand_name', label: t('Brand'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.brand_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'qty_sold', label: t('Qty Sold'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_sold)}</span> },
        { key: 'net_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'cogs', label: t('COGS'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cogs, currencyCode)}</span> },
        { key: 'gross_profit', label: t('Profit'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'qty_purchased', label: t('Qty Purchased'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_purchased)}</span> },
        { key: 'stock_on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.stock_on_hand)}</span> },
        { key: 'stock_value_cost', label: t('Stock Value'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'qty_sold', label: t('Qty Sold'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_sold)}</span> },
        { key: 'net_revenue', label: t('Revenue'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.net_revenue, currencyCode)}</span> },
        { key: 'gross_profit', label: t('Profit'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.gross_profit, currencyCode)}</span> },
        { key: 'qty_purchased', label: t('Qty Purchased'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.qty_purchased)}</span> },
        { key: 'stock_on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.stock_on_hand)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const movementColumns = useMemo(() => [
        { key: 'date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.date)}</span> },
        { key: 'movement_type', label: t('Type'), sortable: true, render: (row) => <MovementTypeBadge type={row.movement_type} /> },
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'reference_no', label: t('Reference'), sortable: true, render: (row) => (
            <div className="flex flex-col">
                <span className="font-mono text-xs whitespace-nowrap">{row.reference_no || '—'}</span>
                {row.related_no && <span className="font-mono text-[10px] text-slate-400">{row.related_no}</span>}
            </div>
        ) },
        { key: 'party_name', label: t('Party'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.party_name || '—'}</span> },
        { key: 'quantity_delta', label: t('Qty Delta'), sortable: true, className: 'text-right', render: (row) => {
            const delta = parseFloat(row.quantity_delta || 0);
            const isPositive = delta >= 0;
            return <span className={`font-medium whitespace-nowrap ${isPositive ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{isPositive ? '+' : ''}{formatAmount(delta)}</span>;
        } },
        { key: 'new_qty', label: t('New Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.new_qty)}</span> },
        { key: 'unit_cost', label: t('Unit Cost'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.unit_cost ? formatCurrency(row.unit_cost, currencyCode) : '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'user_name', label: t('User'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.user_name || '—'}</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const detailColumns = useMemo(() => [
        { key: 'type', label: t('Type'), sortable: true, render: (row) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${row.type === 'SALE' ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400'}`}>{t(row.type)}</span>
        ) },
        { key: 'reference', label: t('Reference'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.reference || '—'}</span> },
        { key: 'date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.date)}</span>, exportValue: (row) => formatDate(row.date) },
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'party', label: t('Party'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.party || '—'}</span> },
        { key: 'quantity', label: t('Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.quantity)}</span> },
        { key: 'unit_price', label: t('Unit Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.unit_price, currencyCode)}</span> },
        { key: 'discount', label: t('Discount'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.discount ? formatCurrency(row.discount, currencyCode) : '—'}</span> },
        { key: 'tax', label: t('Tax'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.tax ? formatCurrency(row.tax, currencyCode) : '—'}</span> },
        { key: 'line_total', label: t('Line Total'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.line_total, currencyCode)}</span> },
        { key: 'profit', label: t('Profit'), sortable: true, className: 'text-right', render: (row) => row.profit !== null ? <span className={`font-medium whitespace-nowrap ${row.profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{formatCurrency(row.profit, currencyCode)}</span> : <span className="text-slate-400">—</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    // --- Totals ---
    const productTotals = useMemo(() => ({
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
        qty_sold: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_sold, 0)),
        qty_ordered: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_ordered, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        purchase_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.purchase_cost, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const categoryTotals = useMemo(() => ({
        qty_sold: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_sold, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        qty_purchased: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_purchased, 0)),
        stock_on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.stock_on_hand, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const brandTotals = useMemo(() => ({
        qty_sold: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_sold, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        cogs: (rows) => formatCurrency(rows.reduce((s, r) => s + r.cogs, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        qty_purchased: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_purchased, 0)),
        stock_on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.stock_on_hand, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const branchTotals = useMemo(() => ({
        qty_sold: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_sold, 0)),
        net_revenue: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net_revenue, 0), currencyCode),
        gross_profit: (rows) => formatCurrency(rows.reduce((s, r) => s + r.gross_profit, 0), currencyCode),
        qty_purchased: (rows) => formatAmount(rows.reduce((s, r) => s + r.qty_purchased, 0)),
        stock_on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.stock_on_hand, 0)),
    }), [formatCurrency, formatAmount, currencyCode]);

    const movementTotals = useMemo(() => ({
        quantity_delta: (rows) => {
            const total = rows.reduce((s, r) => s + parseFloat(r.quantity_delta || 0), 0);
            return formatAmount(total);
        },
        new_qty: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.new_qty || 0), 0)),
    }), [formatAmount]);

    const detailTotals = useMemo(() => ({
        quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.quantity || 0), 0)),
        discount: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.discount || 0), 0), currencyCode),
        tax: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.tax || 0), 0), currencyCode),
        line_total: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.line_total || 0), 0), currencyCode),
        profit: (rows) => {
            const total = rows.filter((r) => r.profit !== null).reduce((s, r) => s + parseFloat(r.profit || 0), 0);
            return formatCurrency(total, currencyCode);
        },
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'product':
                return <DataTable card={false} title={t('Product Performance')} columns={productColumns} data={breakdowns.product || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-report-by-product" emptyMessage={t('No product data.')} totals={productTotals} showAddedOn={false} />;
            case 'category':
                return <DataTable card={false} title={t('By Category')} columns={categoryColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-report-by-category" emptyMessage={t('No category data.')} totals={categoryTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title={t('By Brand')} columns={brandColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-report-by-brand" emptyMessage={t('No brand data.')} totals={brandTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('By Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="product-report-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            case 'movements':
                return <DataTable card={false} title={t('Stock Movements')} columns={movementColumns} {...movementsTable.tableProps} searchable exportable permissions={permissions} exportFilename="product-report-movements" emptyMessage={t('No stock movements found.')} totals={movementTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Product Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Combined product performance — sales, purchases, stock levels, movements, and profitability per product in one view')}</p>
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

            <FilterDropdown variant="section" storageKey="report-filters:product" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards — Row 1 */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4">
                <KpiCard title={t('Total Products')} value={summary?.total_products?.toLocaleString() ?? '—'} icon={Package} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Qty Sold')} value={summary ? formatAmount(summary.total_qty_sold) : '—'} icon={PackageCheck} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Net Revenue')} value={summary ? formatCurrency(summary.net_revenue, currencyCode) : '—'} icon={DollarSign} color="green" loading={loadingSummary} />
                <KpiCard title={t('Gross Profit')} value={summary ? formatCurrency(summary.gross_profit, currencyCode) : '—'} icon={TrendingUp} color={summary?.gross_profit >= 0 ? 'green' : 'red'} loading={loadingSummary} />
                <KpiCard title={t('Margin')} value={summary ? `${summary.margin.toFixed(1)}%` : '—'} icon={Percent} color={summary?.margin >= 0 ? 'green' : 'red'} loading={loadingSummary} />
            </div>

            {/* KPI Cards — Row 2 */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Qty Purchased')} value={summary ? formatAmount(summary.total_qty_purchased) : '—'} icon={ShoppingCart} color="purple" loading={loadingSummary} />
                <KpiCard title={t('Purchase Cost')} value={summary ? formatCurrency(summary.total_purchase_cost, currencyCode) : '—'} icon={Receipt} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Stock on Hand')} value={summary ? formatAmount(summary.stock_on_hand) : '—'} icon={Boxes} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Stock Value (Cost)')} value={summary ? formatCurrency(summary.stock_value_cost, currencyCode) : '—'} icon={Wallet} color="blue" loading={loadingSummary} />
            </div>

            {/* Charts Row 1: Trend + Category Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Revenue & Profit Trend')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.trend ? <LineChart data={charts.trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Revenue by Category')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.category_distribution?.length > 0 ? <PieChart data={charts.category_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2: Top by revenue/qty/profit */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Revenue')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_revenue?.length > 0 ? <BarChart data={charts.top_by_revenue} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Revenue')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Quantity')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_quantity?.length > 0 ? <BarChart data={charts.top_by_quantity} color="#f59e0b" height={300} seriesName={t('Qty')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Profit')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_profit?.length > 0 ? <BarChart data={charts.top_by_profit} color="#22c55e" height={300} currency={currencyCode} seriesName={t('Profit')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 3: Stock Status + Brand Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Status Distribution')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_status_distribution?.length > 0 ? <PieChart data={charts.stock_status_distribution} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Revenue by Brand')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.brand_distribution?.length > 0 ? <PieChart data={charts.brand_distribution} height={300} />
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

            {/* Product Details — unified sale + purchase line items */}
            <DataTable
                title={t('Product Details (Sales & Purchases)')}
                columns={detailColumns}
                {...detailsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="product-report-details"
                emptyMessage={t('No product activity found.')}
                totals={detailTotals}
                showAddedOn={false}
            />
        </div>
    );
}
