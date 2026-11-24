import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard, LineChart, BarChart,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useT, useServerTable,
    BRANCH_FILTER,
} from '../../../../components/shared';
import {
    TrendingUp, TrendingDown, DollarSign, Percent, Scale, Receipt,
    Wallet, Building2, BarChart3, PieChart, Package, Boxes,
} from 'lucide-react';

export default function ProfitLossReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    // Filter state
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [branchId, setBranchId] = useState('');

    // Report data state
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [expenseBreakdown, setExpenseBreakdown] = useState([]);
    const [expenseTotal, setExpenseTotal] = useState(0);
    const [branchComparison, setBranchComparison] = useState([]);

    // Loading state
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [loadingCharts, setLoadingCharts] = useState(false);
    const [loadingBreakdown, setLoadingBreakdown] = useState(false);
    const [loadingBranch, setLoadingBranch] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId !== '' && branchId != null) params.branch_id = branchId;
        return params;
    }, [dateRange, branchId]);

    const stockTable = useServerTable('api/profit-loss-reports/stock-valuation', {
        baseParams: buildParams(),
    });
    const stockValuationTotals = stockTable.extra?.totals || null;

    const fetchAll = useCallback(() => {
        const params = buildParams();

        setLoadingSummary(true);
        axios.get('api/profit-loss-reports/summary', { params })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load P&L summary')))
            .finally(() => setLoadingSummary(false));

        setLoadingCharts(true);
        axios.get('api/profit-loss-reports/charts', { params })
            .then((res) => setCharts(res.data.data))
            .catch(() => toast.error(t('Failed to load chart data')))
            .finally(() => setLoadingCharts(false));

        setLoadingBreakdown(true);
        axios.get('api/profit-loss-reports/expense-breakdown', { params })
            .then((res) => {
                setExpenseBreakdown(res.data.data?.rows || []);
                setExpenseTotal(res.data.data?.total || 0);
            })
            .catch(() => toast.error(t('Failed to load expense breakdown')))
            .finally(() => setLoadingBreakdown(false));

        setLoadingBranch(true);
        axios.get('api/profit-loss-reports/branch-comparison', { params })
            .then((res) => setBranchComparison(res.data.data?.rows || []))
            .catch(() => toast.error(t('Failed to load branch comparison')))
            .finally(() => setLoadingBranch(false));
    }, [buildParams, toast]);

    useEffect(() => {
        fetchAll();
    }, [fetchAll]);

    const hasActiveFilters = dateRange.start || dateRange.end || (branchId && branchId !== 'all');
    const clearFilters = () => {
        setDateRange({ start: '', end: '' });
        setBranchId('all');
    };

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: (branchId !== '' && branchId != null) ? String(branchId) : '',
    }), [branchId]);

    const handleFilterChange = (vals) => {
        // 'all' (union) and '0' (Head Office) are sentinel strings — never ints.
        const v = vals.branch_id;
        setBranchId(v === 'all' || v === '0' ? v : (v ? parseInt(v) : ''));
    };

    const renderMoney = (amount) => {
        if (amount == null) return '—';
        return formatCurrency(amount, currencyCode);
    };

    // Transform chart data into the format expected by LineChart
    // Backend: { series: [{ name, color, data: [0, 100, ...] }], labels: ['Sep 2025', ...] }
    // LineChart expects: [{ name, color, data: [{ label: 'Sep 2025', value: 0 }, ...] }]
    const chartData = useMemo(() => {
        if (!charts?.series || !charts?.labels) return [];
        return charts.series.map((s) => ({
            name: s.name,
            color: s.color,
            data: (s.data || []).map((value, i) => ({
                label: charts.labels[i] || '',
                value: Number(value) || 0,
            })),
        }));
    }, [charts]);

    // P&L Statement line item renderer
    const renderLine = (item, isSubtotal = false) => (
        <div
            key={item.label}
            className={`flex items-center justify-between py-2 ${isSubtotal ? 'border-t-2 border-slate-300 dark:border-slate-600 mt-2 pt-3 font-bold' : 'border-b border-slate-100 dark:border-slate-800'}`}
        >
            <span className={`text-sm ${isSubtotal ? 'text-gray-900 dark:text-white font-bold' : 'text-slate-600 dark:text-slate-400'}`}>
                {t(item.label)}
            </span>
            <span className={`text-sm tabular-nums ${isSubtotal ? 'text-gray-900 dark:text-white font-bold' : (item.value < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-700 dark:text-slate-300')}`}>
                {renderMoney(Math.abs(item.value))}
                {item.value < 0 && !isSubtotal ? ' ()' : ''}
            </span>
        </div>
    );

    return (
        <div className="space-y-6">
            {/* Filter Bar */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-4 -mx-4 mb-4" />
                <div className="flex flex-col sm:flex-row items-start sm:items-center gap-3 flex-wrap">
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                    {hasActiveFilters && (
                        <button
                            onClick={clearFilters}
                            className="text-xs text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200 underline"
                        >
                            {t('Clear filters')}
                        </button>
                    )}
                </div>
            </div>

            <FilterDropdown
                variant="section"
                storageKey="report-filters:profit-loss"
                filters={filterConfig}
                values={filterValues}
                onChange={handleFilterChange}
                onClear={() => setBranchId('')}
            />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Net Revenue')}
                    value={renderMoney(summary?.revenue_subtotal)}
                    subtitle={t('{count} sales', { count: summary?.sales_count || 0 })}
                    icon={DollarSign}
                    color="indigo"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Gross Profit')}
                    value={renderMoney(summary?.gross_profit)}
                    subtitle={t('{pct}% margin', { pct: summary?.gross_profit_margin || 0 })}
                    icon={TrendingUp}
                    color="green"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Operating Expenses')}
                    value={renderMoney(summary?.total_operating_expenses)}
                    icon={Wallet}
                    color="amber"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Net Profit')}
                    value={renderMoney(summary?.net_profit)}
                    subtitle={t('{pct}% margin', { pct: summary?.net_profit_margin || 0 })}
                    icon={Scale}
                    color={summary?.net_profit >= 0 ? 'green' : 'red'}
                    loading={loadingSummary}
                />
            </div>

            {/* Stock Valuation KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Opening Stock (Purchase)')}
                    value={renderMoney(summary?.opening_stock_purchase)}
                    subtitle={t('At cost price')}
                    icon={Package}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Opening Stock (Sales)')}
                    value={renderMoney(summary?.opening_stock_sales)}
                    subtitle={t('At selling price')}
                    icon={Package}
                    color="cyan"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Closing Stock (Purchase)')}
                    value={renderMoney(summary?.closing_stock_purchase)}
                    subtitle={t('At cost price')}
                    icon={Boxes}
                    color="blue"
                    loading={loadingSummary}
                />
                <KpiCard
                    title={t('Closing Stock (Sales)')}
                    value={renderMoney(summary?.closing_stock_sales)}
                    subtitle={t('At selling price')}
                    icon={Boxes}
                    color="cyan"
                    loading={loadingSummary}
                />
            </div>

            {/* P&L Statement + Monthly Trend Chart */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* P&L Statement */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <div className="flex items-center gap-2 mb-4">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Scale className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Profit & Loss Statement')}</h3>
                    </div>

                    {loadingSummary ? (
                        <div className="flex items-center justify-center text-sm text-slate-400 py-12">{t('Loading...')}</div>
                    ) : summary ? (
                        <div className="space-y-1">
                            {/* Revenue Section */}
                            <div className="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wide mb-1">{t('Revenue')}</div>
                            {summary.revenue?.map((item) => renderLine(item))}
                            {renderLine({ label: t('Net Revenue'), value: summary.revenue_subtotal }, true)}

                            {/* COGS Section */}
                            <div className="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wide mt-4 mb-1">{t('Cost of Goods Sold')}</div>
                            {summary.cogs?.map((item) => renderLine(item))}
                            {renderLine({ label: t('Total COGS'), value: summary.total_cogs }, true)}

                            {/* Gross Profit */}
                            <div className="flex items-center justify-between py-3 mt-3 border-t-2 border-b-2 border-indigo-200 dark:border-indigo-800">
                                <span className="text-sm font-bold text-indigo-600 dark:text-indigo-400">{t('Gross Profit')}</span>
                                <span className="text-sm font-bold tabular-nums text-indigo-600 dark:text-indigo-400">
                                    {renderMoney(summary.gross_profit)}
                                </span>
                            </div>

                            {/* Operating Expenses Section */}
                            <div className="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wide mt-4 mb-1">{t('Operating Expenses')}</div>
                            {summary.operating_expenses?.length > 0 ? (
                                summary.operating_expenses.map((item) => renderLine(item))
                            ) : (
                                <div className="text-sm text-slate-400 py-2">{t('No operating expenses recorded.')}</div>
                            )}
                            {renderLine({ label: t('Total Operating Expenses'), value: summary.total_operating_expenses }, true)}

                            {/* Net Profit */}
                            <div className={`flex items-center justify-between py-3 mt-4 border-t-2 border-b-2 ${summary.net_profit >= 0 ? 'border-green-200 dark:border-green-800' : 'border-red-200 dark:border-red-800'}`}>
                                <span className={`text-sm font-bold ${summary.net_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                    {summary.net_profit >= 0 ? 'Net Profit' : 'Net Loss'}
                                </span>
                                <span className={`text-sm font-bold tabular-nums ${summary.net_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                    {renderMoney(summary.net_profit)}
                                </span>
                            </div>

                            {/* Inventory Valuation Section */}
                            <div className="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wide mt-4 mb-1">{t('Inventory Valuation')}</div>
                            {renderLine({ label: t('Opening Stock (Purchase Price)'), value: summary.opening_stock_purchase })}
                            {renderLine({ label: t('Opening Stock (Sales Price)'), value: summary.opening_stock_sales })}
                            {renderLine({ label: t('Closing Stock (Purchase Price)'), value: summary.closing_stock_purchase })}
                            {renderLine({ label: t('Closing Stock (Sales Price)'), value: summary.closing_stock_sales })}
                        </div>
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400 py-12">{t('No data available.')}</div>
                    )}
                </div>

                {/* Monthly P&L Trend Chart */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-6 -mx-6 mb-4" />
                    <div className="flex items-center gap-2 mb-4">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <BarChart3 className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('P&L Trend')}</h3>
                    </div>
                    {loadingCharts ? (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('Loading...')}</div>
                    ) : chartData.length > 0 ? (
                        <LineChart data={chartData} height={350} />
                    ) : (
                        <div className="flex items-center justify-center text-sm text-slate-400" style={{ height: '350px' }}>{t('No chart data available.')}</div>
                    )}
                </div>
            </div>

            {/* Expense Breakdown by Category */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Wallet className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Expense Breakdown by Category')}</h3>
                    </div>
                    {expenseTotal > 0 && (
                        <span className="text-xs font-medium px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                            Total: {renderMoney(expenseTotal)}
                        </span>
                    )}
                </div>
                <DataTable
                    card={false}
                    data={expenseBreakdown}
                    loading={loadingBreakdown}
                    searchable
                    exportable
                    permissions={permissions}
                    exportFilename="expense-breakdown"
                    showAddedOn={false}
                    emptyMessage={t('No expenses recorded for this period.')}
                    columns={[
                        {
                            key: 'category',
                            label: t('Category'),
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.category}</span>,
                        },
                        {
                            key: 'type',
                            label: t('Type'),
                            sortable: true,
                            render: (row) => (
                                <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded capitalize ${
                                    row.type === 'payroll' ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300'
                                    : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'
                                }`}>
                                    {t(row.type)}
                                </span>
                            ),
                            exportValue: (row) => row.type,
                        },
                        {
                            key: 'count',
                            label: t('Transactions'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-500 dark:text-slate-400">{row.count}</span>,
                            exportValue: (row) => row.count,
                        },
                        {
                            key: 'amount',
                            label: t('Amount'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{renderMoney(row.amount)}</span>,
                            exportValue: (row) => row.amount,
                        },
                        {
                            key: 'percentage',
                            label: '% of Total',
                            sortable: false,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => {
                                const pct = expenseTotal > 0 ? (row.amount / expenseTotal) * 100 : 0;
                                return (
                                    <div className="flex flex-wrap items-center justify-end gap-2">
                                        <div className="w-20 h-2 bg-slate-100 dark:bg-slate-800 rounded-full overflow-hidden">
                                            <div className="h-full bg-amber-500 rounded-full" style={{ width: `${Math.min(pct, 100)}%` }} />
                                        </div>
                                        <span className="text-xs text-slate-500 dark:text-slate-400 tabular-nums">{pct.toFixed(1)}%</span>
                                    </div>
                                );
                            },
                            exportValue: (row) => expenseTotal > 0 ? ((row.amount / expenseTotal) * 100).toFixed(1) + '%' : '0%',
                        },
                    ]}
                    totals={{
                        amount: (data) => renderMoney(data.reduce((sum, r) => sum + r.amount, 0)),
                        count: (data) => data.reduce((sum, r) => sum + r.count, 0),
                    }}
                />
            </div>

            {/* Branch Comparison */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Building2 className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Branch Comparison')}</h3>
                    </div>
                </div>
                <DataTable
                    card={false}
                    data={branchComparison}
                    loading={loadingBranch}
                    searchable
                    exportable
                    permissions={permissions}
                    exportFilename="branch-pl-comparison"
                    showAddedOn={false}
                    emptyMessage={t('No branch data available.')}
                    columns={[
                        {
                            key: 'branch',
                            label: t('Branch'),
                            sortable: true,
                            render: (row) => <span className="font-medium text-gray-800 dark:text-slate-200">{row.branch}</span>,
                        },
                        {
                            key: 'net_revenue',
                            label: t('Net Revenue'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-700 dark:text-slate-300">{renderMoney(row.net_revenue)}</span>,
                            exportValue: (row) => row.net_revenue,
                        },
                        {
                            key: 'cogs',
                            label: t('COGS'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-red-600 dark:text-red-400">{renderMoney(row.cogs)}</span>,
                            exportValue: (row) => row.cogs,
                        },
                        {
                            key: 'gross_profit',
                            label: t('Gross Profit'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className={`font-medium ${row.gross_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{renderMoney(row.gross_profit)}</span>,
                            exportValue: (row) => row.gross_profit,
                        },
                        {
                            key: 'operating_expenses',
                            label: t('Operating Expenses'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-amber-600 dark:text-amber-400">{renderMoney(row.operating_expenses)}</span>,
                            exportValue: (row) => row.operating_expenses,
                        },
                        {
                            key: 'net_profit',
                            label: t('Net Profit'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => (
                                <span className={`font-bold ${row.net_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                    {renderMoney(row.net_profit)}
                                </span>
                            ),
                            exportValue: (row) => row.net_profit,
                        },
                        {
                            key: 'margin',
                            label: t('Margin %'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => (
                                <span className={`inline-block px-2 py-0.5 text-xs font-medium rounded ${
                                    row.margin >= 0 ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                                    : 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                                }`}>
                                    {row.margin}%
                                </span>
                            ),
                            exportValue: (row) => `${row.margin}%`,
                        },
                    ]}
                />
            </div>

            {/* Stock Valuation Detail Table */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="flex items-center justify-between p-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Package className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                        </div>
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">{t('Stock Valuation Detail')}</h3>
                    </div>
                    {stockValuationTotals && (
                        <div className="flex items-center gap-3 text-xs">
                            <span className="px-2 py-0.5 rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300">
                                Opening (Purchase): {renderMoney(stockValuationTotals.opening_purchase)}
                            </span>
                            <span className="px-2 py-0.5 rounded-full bg-cyan-100 text-cyan-700 dark:bg-cyan-900/40 dark:text-cyan-300">
                                Opening (Sales): {renderMoney(stockValuationTotals.opening_sales)}
                            </span>
                            <span className="px-2 py-0.5 rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300">
                                Closing (Purchase): {renderMoney(stockValuationTotals.closing_purchase)}
                            </span>
                            <span className="px-2 py-0.5 rounded-full bg-cyan-100 text-cyan-700 dark:bg-cyan-900/40 dark:text-cyan-300">
                                Closing (Sales): {renderMoney(stockValuationTotals.closing_sales)}
                            </span>
                        </div>
                    )}
                </div>
                <DataTable
                    card={false}
                    {...stockTable.tableProps}
                    searchable
                    exportable
                    permissions={permissions}
                    exportFilename="stock-valuation"
                    showAddedOn={false}
                    emptyMessage={t('No stock data available for this period.')}
                    columns={[
                        {
                            key: 'product_name',
                            label: t('Product'),
                            sortable: true,
                            render: (row) => (
                                <div>
                                    <span className="font-medium text-gray-800 dark:text-slate-200">{row.product_name}</span>
                                    {row.sku && (
                                        <span className="ml-2 text-xs text-slate-400">{row.sku}</span>
                                    )}
                                </div>
                            ),
                            exportValue: (row) => `${row.product_name} (${row.sku || '-'})`,
                        },
                        {
                            key: 'opening_qty',
                            label: t('Opening Qty'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-600 dark:text-slate-400">{row.opening_qty}</span>,
                            exportValue: (row) => row.opening_qty,
                        },
                        {
                            key: 'closing_qty',
                            label: t('Closing Qty'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-600 dark:text-slate-400">{row.closing_qty}</span>,
                            exportValue: (row) => row.closing_qty,
                        },
                        {
                            key: 'cost_price',
                            label: t('Cost Price'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-600 dark:text-slate-400">{renderMoney(row.cost_price)}</span>,
                            exportValue: (row) => row.cost_price,
                        },
                        {
                            key: 'selling_price',
                            label: t('Selling Price'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="text-slate-600 dark:text-slate-400">{renderMoney(row.selling_price)}</span>,
                            exportValue: (row) => row.selling_price,
                        },
                        {
                            key: 'opening_value_purchase',
                            label: t('Opening (Purchase)'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-blue-600 dark:text-blue-400">{renderMoney(row.opening_value_purchase)}</span>,
                            exportValue: (row) => row.opening_value_purchase,
                        },
                        {
                            key: 'opening_value_sales',
                            label: t('Opening (Sales)'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-cyan-600 dark:text-cyan-400">{renderMoney(row.opening_value_sales)}</span>,
                            exportValue: (row) => row.opening_value_sales,
                        },
                        {
                            key: 'closing_value_purchase',
                            label: t('Closing (Purchase)'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-blue-600 dark:text-blue-400">{renderMoney(row.closing_value_purchase)}</span>,
                            exportValue: (row) => row.closing_value_purchase,
                        },
                        {
                            key: 'closing_value_sales',
                            label: t('Closing (Sales)'),
                            sortable: true,
                            className: 'text-right whitespace-nowrap',
                            render: (row) => <span className="font-medium text-cyan-600 dark:text-cyan-400">{renderMoney(row.closing_value_sales)}</span>,
                            exportValue: (row) => row.closing_value_sales,
                        },
                    ]}
                />
            </div>
        </div>
    );
}
