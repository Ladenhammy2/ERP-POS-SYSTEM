import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart, PieChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable, useLazyBreakdowns, PRODUCT_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Boxes, DollarSign, TrendingUp, Percent, Package, AlertTriangle, AlertCircle,
    ArrowLeftRight, Truck, Building2, Tag, Layers, ShoppingBag,
} from 'lucide-react';

const STOCK_STATUS_OPTIONS = [
    { value: 'in_stock', label: t('In Stock') },
    { value: 'low_stock', label: t('Low Stock') },
    { value: 'out_of_stock', label: t('Out of Stock') },
    { value: 'overstock', label: t('Overstock') },
];

const MOVEMENT_TYPE_OPTIONS = [
    { value: 'OPENING_STOCK', label: t('Opening Stock') },
    { value: 'PURCHASE_RECEIPT', label: t('Purchase Receipt') },
    { value: 'POS_SALE', label: t('POS Sale') },
    { value: 'CUSTOMER_RETURN', label: t('Customer Return') },
    { value: 'SUPPLIER_RETURN', label: t('Supplier Return') },
    { value: 'ADJUSTMENT_ADD', label: t('Adjustment (+)') },
    { value: 'ADJUSTMENT_SUBTRACT', label: t('Adjustment (-)') },
    { value: 'TRANSFER_IN', label: t('Transfer In') },
    { value: 'TRANSFER_OUT', label: t('Transfer Out') },
];

const TRANSFER_STATUS_OPTIONS = [
    { value: 'DRAFT', label: t('Draft') },
    { value: 'IN_TRANSIT', label: t('In Transit') },
    { value: 'COMPLETED', label: t('Completed') },
    { value: 'PARTIALLY_RECEIVED', label: t('Partially Received') },
];

const GROUP_BY_OPTIONS = [
    { value: 'daily', label: t('Daily') },
    { value: 'weekly', label: t('Weekly') },
    { value: 'monthly', label: t('Monthly') },
    { value: 'yearly', label: t('Yearly') },
];

const BREAKDOWN_TABS = [
    { key: 'levels', label: t('Stock Levels'), icon: Boxes },
    { key: 'branch', label: t('By Branch'), icon: Building2 },
    { key: 'category', label: t('By Category'), icon: Tag },
    { key: 'brand', label: t('By Brand'), icon: Layers },
    { key: 'movements', label: t('Movements'), icon: ArrowLeftRight },
    { key: 'transfers', label: t('Transfers'), icon: Truck },
];

const BREAKDOWN_ENDPOINTS = {
    branch: 'api/stock-reports/by-branch',
    category: 'api/stock-reports/by-category',
    brand: 'api/stock-reports/by-brand',
};

const STOCK_STATUS_BADGE = {
    IN_STOCK: { label: t('In Stock'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    LOW_STOCK: { label: t('Low Stock'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    OUT_OF_STOCK: { label: t('Out of Stock'), className: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    OVERSTOCK: { label: t('Overstock'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
};

const MOVEMENT_TYPE_BADGE = {
    POS_SALE: { label: t('POS Sale'), className: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    PURCHASE_RECEIPT: { label: t('Purchase Receipt'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CUSTOMER_RETURN: { label: t('Customer Return'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    SUPPLIER_RETURN: { label: t('Supplier Return'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    ADJUSTMENT_ADD: { label: t('Adjustment (+)'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    ADJUSTMENT_SUBTRACT: { label: t('Adjustment (-)'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    TRANSFER_IN: { label: t('Transfer In'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    TRANSFER_OUT: { label: t('Transfer Out'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    OPENING_STOCK: { label: t('Opening Stock'), className: 'bg-slate-100 text-slate-700 dark:bg-slate-900/30 dark:text-slate-400' },
};

const TRANSFER_STATUS_BADGE = {
    DRAFT: { label: t('Draft'), className: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-400' },
    IN_TRANSIT: { label: t('In Transit'), className: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: t('Completed'), className: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RECEIVED: { label: t('Partially Received'), className: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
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

function TransferStatusBadge({ status }) {
    const t = useT();
    const cfg = TRANSFER_STATUS_BADGE[status] || { label: status, className: 'bg-slate-100 text-slate-700 dark:bg-slate-900/30 dark:text-slate-400' };
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cfg.className}`}>{t(cfg.label)}</span>;
}

export default function StockReportPage({ permissions = [] }) {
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
    const [stockStatus, setStockStatus] = useState('');
    const [movementType, setMovementType] = useState('');
    const [transferStatus, setTransferStatus] = useState('');
    const [groupBy, setGroupBy] = useState('monthly');


    const [activeBreakdownTab, setActiveBreakdownTab] = useState('levels');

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
        if (stockStatus) params.stock_status = stockStatus;
        if (movementType) params.movement_type = movementType;
        if (transferStatus) params.transfer_status = transferStatus;
        params.group_by = groupBy;
        return params;
    }, [dateRange, branchId, categoryId, brandId, productId, stockStatus, movementType, transferStatus, groupBy]);

    const stockLevelsTable = useServerTable('api/stock-reports/stock-levels', {
        baseParams: buildParams(),
        defaultSort: 'product_name',
        defaultDir: 'asc',
    });
    const movementsTable = useServerTable('api/stock-reports/movements', {
        baseParams: buildParams(),
        defaultSort: 'date',
    });
    const transfersTable = useServerTable('api/stock-reports/transfers', {
        baseParams: buildParams(),
        defaultSort: 'dispatch_date',
    });
    const lowStockTable = useServerTable('api/stock-reports/low-stock', {
        baseParams: buildParams(),
        defaultSort: 'product_name',
        defaultDir: 'asc',
    });
    const valuationTable = useServerTable('api/stock-reports/valuation-detail', {
        baseParams: buildParams(),
        defaultSort: 'product_name',
        defaultDir: 'asc',
    });

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/stock-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load stock summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/stock-reports/charts', { params })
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
        { key: 'stock_status', label: t('Stock Status'), options: STOCK_STATUS_OPTIONS },
        { key: 'movement_type', label: t('Movement Type'), options: MOVEMENT_TYPE_OPTIONS },
        { key: 'transfer_status', label: t('Transfer Status'), options: TRANSFER_STATUS_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        category_id: categoryId ? String(categoryId) : '',
        brand_id: brandId ? String(brandId) : '',
        product_id: productId ? String(productId) : '',
        stock_status: stockStatus,
        movement_type: movementType,
        transfer_status: transferStatus,
    }), [branchId, categoryId, brandId, productId, stockStatus, movementType, transferStatus]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setCategoryId(values.category_id || '');
        setBrandId(values.brand_id || '');
        setProductId(values.product_id || '');
        setStockStatus(values.stock_status || '');
        setMovementType(values.movement_type || '');
        setTransferStatus(values.transfer_status || '');
    }, []);

    // --- Columns ---
    const stockLevelColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400">{row.category} · {row.brand}</div></div>
        ) },
        { key: 'sku', label: t('SKU'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.sku}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.on_hand)}</span> },
        { key: 'reserved', label: t('Reserved'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.reserved)}</span> },
        { key: 'available', label: t('Available'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.available)}</span> },
        { key: 'reorder_level', label: t('Reorder Level'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.reorder_level)}</span> },
        { key: 'stock_status', label: t('Status'), sortable: true, className: 'text-center', render: (row) => <StockStatusBadge status={row.stock_status} /> },
        { key: 'cost_price', label: t('Cost Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cost_price, currencyCode)}</span> },
        { key: 'selling_price', label: t('Retail Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.selling_price, currencyCode)}</span> },
        { key: 'wholesale_price', label: t('Wholesale Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.wholesale_price, currencyCode)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
        { key: 'potential_profit_retail', label: t('Profit (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-green-600 dark:text-green-400">{formatCurrency(row.potential_profit_retail, currencyCode)}</span> },
        { key: 'potential_profit_wholesale', label: t('Profit (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-teal-600 dark:text-teal-400">{formatCurrency(row.potential_profit_wholesale, currencyCode)}</span> },
        { key: 'batch_count', label: t('Batches'), sortable: true, className: 'text-center' },
    ], [formatCurrency, formatAmount, currencyCode]);

    const branchColumns = useMemo(() => [
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.branch_name}</span> },
        { key: 'branch_code', label: t('Code'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.branch_code}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'total_quantity', label: t('Total Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_quantity)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
        { key: 'low_stock_count', label: t('Low Stock'), sortable: true, className: 'text-center', render: (row) => <span className={row.low_stock_count > 0 ? 'font-medium text-amber-600 dark:text-amber-400' : ''}>{row.low_stock_count}</span> },
        { key: 'out_of_stock_count', label: t('Out of Stock'), sortable: true, className: 'text-center', render: (row) => <span className={row.out_of_stock_count > 0 ? 'font-medium text-red-600 dark:text-red-400' : ''}>{row.out_of_stock_count}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const categoryColumns = useMemo(() => [
        { key: 'category_name', label: t('Category'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.category_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'total_quantity', label: t('Total Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_quantity)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
        { key: 'potential_profit_retail', label: t('Profit (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-green-600 dark:text-green-400">{formatCurrency(row.potential_profit_retail, currencyCode)}</span> },
        { key: 'potential_profit_wholesale', label: t('Profit (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-teal-600 dark:text-teal-400">{formatCurrency(row.potential_profit_wholesale, currencyCode)}</span> },
        { key: 'low_stock_count', label: t('Low Stock'), sortable: true, className: 'text-center', render: (row) => <span className={row.low_stock_count > 0 ? 'font-medium text-amber-600 dark:text-amber-400' : ''}>{row.low_stock_count}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const brandColumns = useMemo(() => [
        { key: 'brand_name', label: t('Brand'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.brand_name}</span> },
        { key: 'product_count', label: t('Products'), sortable: true, className: 'text-center' },
        { key: 'total_quantity', label: t('Total Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_quantity)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
        { key: 'potential_profit_retail', label: t('Profit (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-green-600 dark:text-green-400">{formatCurrency(row.potential_profit_retail, currencyCode)}</span> },
        { key: 'potential_profit_wholesale', label: t('Profit (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-teal-600 dark:text-teal-400">{formatCurrency(row.potential_profit_wholesale, currencyCode)}</span> },
        { key: 'low_stock_count', label: t('Low Stock'), sortable: true, className: 'text-center', render: (row) => <span className={row.low_stock_count > 0 ? 'font-medium text-amber-600 dark:text-amber-400' : ''}>{row.low_stock_count}</span> },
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
        { key: 'batch_number', label: t('Batch'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.batch_number || '—'}</span> },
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

    const transferColumns = useMemo(() => [
        { key: 'transfer_number', label: t('Transfer #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.transfer_number}</span> },
        { key: 'dispatch_date', label: t('Dispatch Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.dispatch_date ? formatDate(row.dispatch_date) : '—'}</span> },
        { key: 'received_date', label: t('Received Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.received_date ? formatDate(row.received_date) : '—'}</span> },
        { key: 'status', label: t('Status'), sortable: true, className: 'text-center', render: (row) => <TransferStatusBadge status={row.status} /> },
        { key: 'source_branch', label: t('From'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.source_branch}</span> },
        { key: 'destination_branch', label: 'To', sortable: true, render: (row) => <span className="whitespace-nowrap">{row.destination_branch}</span> },
        { key: 'total_items', label: t('Items'), sortable: true, className: 'text-center' },
        { key: 'total_quantity', label: t('Total Qty'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.total_quantity)}</span> },
        { key: 'total_value', label: t('Total Value'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.total_value, currencyCode)}</span> },
        { key: 'carrier_name', label: t('Carrier'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.carrier_name || '—'}</span> },
        { key: 'created_by', label: t('Created By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.created_by || '—'}</span> },
    ], [formatCurrency, formatAmount, formatDate, currencyCode]);

    const lowStockColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className={`font-medium whitespace-nowrap ${row.on_hand <= 0 ? 'text-red-600 dark:text-red-400' : ''}`}>{formatAmount(row.on_hand)}</span> },
        { key: 'reorder_level', label: t('Reorder Level'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.reorder_level)}</span> },
        { key: 'stock_status', label: t('Status'), sortable: true, className: 'text-center', render: (row) => <StockStatusBadge status={row.stock_status} /> },
        { key: 'shortfall', label: t('Shortfall'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-red-600 dark:text-red-400">{formatAmount(row.shortfall)}</span> },
        { key: 'suggested_order', label: t('Suggested Order'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-indigo-600 dark:text-indigo-400">{formatAmount(row.suggested_order)}</span> },
        { key: 'last_purchase_cost', label: t('Last Purchase Cost'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.last_purchase_cost ? formatCurrency(row.last_purchase_cost, currencyCode) : '—'}</span> },
        { key: 'supplier', label: t('Supplier'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.supplier || '—'}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    const valuationColumns = useMemo(() => [
        { key: 'product_name', label: t('Product'), sortable: true, render: (row) => (
            <div><span className="font-medium whitespace-nowrap">{row.product_name}</span>
            <div className="text-xs text-slate-400 font-mono">{row.sku}</div></div>
        ) },
        { key: 'category', label: t('Category'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.category}</span> },
        { key: 'brand', label: t('Brand'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.brand}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch}</span> },
        { key: 'on_hand', label: t('On Hand'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.on_hand)}</span> },
        { key: 'cost_price', label: t('Cost Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.cost_price, currencyCode)}</span> },
        { key: 'selling_price', label: t('Retail Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.selling_price, currencyCode)}</span> },
        { key: 'wholesale_price', label: t('Wholesale Price'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.wholesale_price, currencyCode)}</span> },
        { key: 'stock_value_cost', label: t('Value (Cost)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap">{formatCurrency(row.stock_value_cost, currencyCode)}</span> },
        { key: 'stock_value_retail', label: t('Value (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_retail, currencyCode)}</span> },
        { key: 'stock_value_wholesale', label: t('Value (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatCurrency(row.stock_value_wholesale, currencyCode)}</span> },
        { key: 'potential_profit_retail', label: t('Profit (Retail)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-green-600 dark:text-green-400">{formatCurrency(row.potential_profit_retail, currencyCode)}</span> },
        { key: 'potential_profit_wholesale', label: t('Profit (Wholesale)'), sortable: true, className: 'text-right', render: (row) => <span className="font-medium whitespace-nowrap text-teal-600 dark:text-teal-400">{formatCurrency(row.potential_profit_wholesale, currencyCode)}</span> },
    ], [formatCurrency, formatAmount, currencyCode]);

    // --- Totals ---
    const stockLevelTotals = useMemo(() => ({
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
        reserved: (rows) => formatAmount(rows.reduce((s, r) => s + r.reserved, 0)),
        available: (rows) => formatAmount(rows.reduce((s, r) => s + r.available, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
        potential_profit_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_retail, 0), currencyCode),
        potential_profit_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_wholesale, 0), currencyCode),
        batch_count: (rows) => rows.reduce((s, r) => s + r.batch_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const branchTotals = useMemo(() => ({
        total_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_quantity, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
        low_stock_count: (rows) => rows.reduce((s, r) => s + r.low_stock_count, 0),
        out_of_stock_count: (rows) => rows.reduce((s, r) => s + r.out_of_stock_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const categoryTotals = useMemo(() => ({
        total_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_quantity, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
        potential_profit_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_retail, 0), currencyCode),
        potential_profit_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_wholesale, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
        low_stock_count: (rows) => rows.reduce((s, r) => s + r.low_stock_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const brandTotals = useMemo(() => ({
        total_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + r.total_quantity, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
        potential_profit_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_retail, 0), currencyCode),
        potential_profit_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_wholesale, 0), currencyCode),
        product_count: (rows) => rows.reduce((s, r) => s + r.product_count, 0),
        low_stock_count: (rows) => rows.reduce((s, r) => s + r.low_stock_count, 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const movementTotals = useMemo(() => ({
        quantity_delta: (rows) => {
            const total = rows.reduce((s, r) => s + parseFloat(r.quantity_delta || 0), 0);
            return formatAmount(total);
        },
        new_qty: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.new_qty || 0), 0)),
    }), [formatAmount]);

    const transferTotals = useMemo(() => ({
        total_quantity: (rows) => formatAmount(rows.reduce((s, r) => s + parseFloat(r.total_quantity || 0), 0)),
        total_value: (rows) => formatCurrency(rows.reduce((s, r) => s + parseFloat(r.total_value || 0), 0), currencyCode),
        total_items: (rows) => rows.reduce((s, r) => s + (r.total_items || 0), 0),
    }), [formatCurrency, formatAmount, currencyCode]);

    const lowStockTotals = useMemo(() => ({
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
        shortfall: (rows) => formatAmount(rows.reduce((s, r) => s + r.shortfall, 0)),
        suggested_order: (rows) => formatAmount(rows.reduce((s, r) => s + r.suggested_order, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const valuationTotals = useMemo(() => ({
        on_hand: (rows) => formatAmount(rows.reduce((s, r) => s + r.on_hand, 0)),
        stock_value_cost: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_cost, 0), currencyCode),
        stock_value_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_retail, 0), currencyCode),
        stock_value_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.stock_value_wholesale, 0), currencyCode),
        potential_profit_retail: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_retail, 0), currencyCode),
        potential_profit_wholesale: (rows) => formatCurrency(rows.reduce((s, r) => s + r.potential_profit_wholesale, 0), currencyCode),
    }), [formatCurrency, formatAmount, currencyCode]);

    const renderBreakdownTable = () => {
        switch (activeBreakdownTab) {
            case 'levels':
                return <DataTable card={false} title={t('Stock Levels')} columns={stockLevelColumns} {...stockLevelsTable.tableProps} searchable exportable permissions={permissions} exportFilename="stock-report-levels" emptyMessage={t('No stock level data.')} totals={stockLevelTotals} showAddedOn={false} />;
            case 'branch':
                return <DataTable card={false} title={t('Stock by Branch')} columns={branchColumns} data={breakdowns.branch || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="stock-report-by-branch" emptyMessage={t('No branch data.')} totals={branchTotals} showAddedOn={false} />;
            case 'category':
                return <DataTable card={false} title={t('Stock by Category')} columns={categoryColumns} data={breakdowns.category || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="stock-report-by-category" emptyMessage={t('No category data.')} totals={categoryTotals} showAddedOn={false} />;
            case 'brand':
                return <DataTable card={false} title={t('Stock by Brand')} columns={brandColumns} data={breakdowns.brand || []} loading={loadingBreakdown} searchable exportable permissions={permissions} exportFilename="stock-report-by-brand" emptyMessage={t('No brand data.')} totals={brandTotals} showAddedOn={false} />;
            case 'movements':
                return <DataTable card={false} title={t('Stock Movements')} columns={movementColumns} {...movementsTable.tableProps} searchable exportable permissions={permissions} exportFilename="stock-report-movements" emptyMessage={t('No stock movements found.')} totals={movementTotals} showAddedOn={false} />;
            case 'transfers':
                return <DataTable card={false} title={t('Stock Transfers')} columns={transferColumns} {...transfersTable.tableProps} searchable exportable permissions={permissions} exportFilename="stock-report-transfers" emptyMessage={t('No stock transfers found.')} totals={transferTotals} showAddedOn={false} />;
            default:
                return null;
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Stock Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Comprehensive inventory report — stock levels, valuation, movements, transfers, and low-stock alerts across all branches')}</p>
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

            <FilterDropdown variant="section" storageKey="report-filters:stock" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards — Row 1 */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Total Stock Qty')} value={summary ? formatAmount(summary.total_stock_quantity) : '—'} icon={Boxes} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Stock Value (Cost)')} value={summary ? formatCurrency(summary.stock_value_cost, currencyCode) : '—'} icon={DollarSign} color="green" loading={loadingSummary} />
                <KpiCard title={t('Stock Value (Retail)')} value={summary ? formatCurrency(summary.stock_value_retail, currencyCode) : '—'} icon={TrendingUp} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Stock Value (Wholesale)')} value={summary ? formatCurrency(summary.stock_value_wholesale, currencyCode) : '—'} icon={ShoppingBag} color="cyan" loading={loadingSummary} />
                <KpiCard title={t('Profit (Retail)')} value={summary ? formatCurrency(summary.potential_profit_retail, currencyCode) : '—'} icon={Percent} color="green" loading={loadingSummary} />
                <KpiCard title={t('Profit (Wholesale)')} value={summary ? formatCurrency(summary.potential_profit_wholesale, currencyCode) : '—'} icon={Percent} color="teal" loading={loadingSummary} />
            </div>

            {/* KPI Cards — Row 2 */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Low Stock Items')} value={summary?.low_stock_count ?? '—'} icon={AlertTriangle} color="amber" loading={loadingSummary} />
                <KpiCard title={t('Out of Stock')} value={summary?.out_of_stock_count ?? '—'} icon={AlertCircle} color="red" loading={loadingSummary} />
                <KpiCard title={t('Total Movements')} value={summary?.total_movements?.toLocaleString() ?? '—'} icon={ArrowLeftRight} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Transfers In Transit')} value={summary?.transfers_in_transit ?? '—'} icon={Truck} color="blue" loading={loadingSummary} />
            </div>

            {/* Charts Row 1: Movement Trend + Stock Status Distribution */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Movement Trend (Inflow vs Outflow)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.movement_trend ? <LineChart data={charts.movement_trend} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Status Distribution')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_status_distribution?.length > 0 ? <PieChart data={charts.stock_status_distribution} height={350} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2: Stock Value by Category (Retail + Wholesale) */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Value by Category — Retail')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_value_by_category_retail?.length > 0 ? <PieChart data={charts.stock_value_by_category_retail} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Value by Category — Wholesale')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_value_by_category_wholesale?.length > 0 ? <PieChart data={charts.stock_value_by_category_wholesale} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 2b: Stock Value by Brand (Retail + Wholesale) */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Value by Brand — Retail')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_value_by_brand_retail?.length > 0 ? <PieChart data={charts.stock_value_by_brand_retail} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Stock Value by Brand — Wholesale')} {currencyCode ? `(${currencyCode})` : ''}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.stock_value_by_brand_wholesale?.length > 0 ? <PieChart data={charts.stock_value_by_brand_wholesale} height={300} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 3: Top by Value (Cost/Retail/Wholesale) + Top by Qty + Movement Type */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Stock Value (Retail)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_stock_value_retail?.length > 0 ? <BarChart data={charts.top_by_stock_value_retail} color="#6366f1" height={300} currency={currencyCode} seriesName={t('Retail Value')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Stock Value (Wholesale)')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_stock_value_wholesale?.length > 0 ? <BarChart data={charts.top_by_stock_value_wholesale} color="#0891b2" height={300} currency={currencyCode} seriesName={t('Wholesale Value')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
            </div>

            {/* Charts Row 3b: Top by Qty + Movement Type */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Top 10 by Quantity')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.top_by_quantity?.length > 0 ? <BarChart data={charts.top_by_quantity} color="#f59e0b" height={300} seriesName={t('Quantity')} />
                        : <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('No data available.')}</div>}
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Movement Type Distribution')}</h3>
                    {loadingCharts ? <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '300px' }}>{t('Loading chart...')}</div>
                        : charts?.movement_type_distribution?.length > 0 ? <PieChart data={charts.movement_type_distribution} height={300} />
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

            {/* Low Stock Alerts */}
            <DataTable
                title={t('Low Stock Alerts')}
                columns={lowStockColumns}
                {...lowStockTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="stock-report-low-stock-alerts"
                emptyMessage={t('No low stock items — all products are above reorder level.')}
                totals={lowStockTotals}
                showAddedOn={false}
            />

            {/* Valuation Detail */}
            <DataTable
                title={t('Stock Valuation Detail (Per Product Per Branch)')}
                columns={valuationColumns}
                {...valuationTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="stock-report-valuation-detail"
                emptyMessage={t('No stock valuation data.')}
                totals={valuationTotals}
                showAddedOn={false}
            />
        </div>
    );
}
