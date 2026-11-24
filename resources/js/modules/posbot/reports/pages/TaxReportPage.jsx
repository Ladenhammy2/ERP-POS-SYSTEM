import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard,
    useCurrencyFormatter, useCompanySettings, useToast, useT, BRANCH_FILTER, useLiveRefresh,
} from '../../../../components/shared';
import { Percent, ArrowDownCircle, ArrowUpCircle, Scale, RotateCcw } from 'lucide-react';

export default function TaxReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    // 'all' = the filter's deterministic union default — starting here keeps
    // the mount-time emit from changing state and re-firing the first fetch.
    const [branchId, setBranchId] = useState('all');
    const [report, setReport] = useState(null);
    const [loading, setLoading] = useState(false);

    const fetchReport = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId !== '') params.branch_id = branchId;

        axios.get('api/tax-reports', { params })
            .then((res) => setReport(res.data.data || null))
            .catch(() => { if (!silent) toast.error(t('Failed to load tax report')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [dateRange, branchId, toast]);

    useEffect(() => { fetchReport(); }, [fetchReport]);
    useLiveRefresh(() => fetchReport({ silent: true }));

    const filterConfig = useMemo(() => [BRANCH_FILTER], []);
    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
    }), [branchId]);
    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
    }, []);

    const summary = report?.summary || null;

    const byRateColumns = useMemo(() => [
        { key: 'name', label: t('Tax Rate'), sortable: true, render: (row) => (
            <div>
                <span className="font-medium whitespace-nowrap">{row.name}</span>
                {row.rate != null && <span className="block text-xs text-slate-400">{row.rate}%</span>}
            </div>
        ) },
        { key: 'output_tax', label: t('Output Tax (Sales)'), sortable: true, className: 'text-right', render: (row) => (
            <span className={`font-medium whitespace-nowrap ${row.output_tax < 0 ? 'text-red-600 dark:text-red-400' : ''}`}>
                {formatCurrency(row.output_tax, currencyCode)}
            </span>
        ) },
        { key: 'input_tax', label: t('Input Tax (Purchases)'), sortable: true, className: 'text-right', render: (row) => (
            <span className="font-medium whitespace-nowrap">{formatCurrency(row.input_tax, currencyCode)}</span>
        ) },
        { key: 'net', label: t('Net Payable'), sortable: true, className: 'text-right', render: (row) => (
            <span className={`font-semibold whitespace-nowrap ${row.net >= 0 ? 'text-indigo-600 dark:text-indigo-400' : 'text-green-600 dark:text-green-400'}`}>
                {formatCurrency(row.net, currencyCode)}
            </span>
        ) },
    ], [formatCurrency, currencyCode]);

    const byRateTotals = useMemo(() => ({
        output_tax: (rows) => formatCurrency(rows.reduce((s, r) => s + r.output_tax, 0), currencyCode),
        input_tax: (rows) => formatCurrency(rows.reduce((s, r) => s + r.input_tax, 0), currencyCode),
        net: (rows) => formatCurrency(rows.reduce((s, r) => s + r.net, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Tax Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        {t('Output tax collected on sales (net of returns) vs input tax paid on received purchases — your net liability to the tax authority.')}
                    </p>
                </div>
                <DateRangePicker
                    startDate={dateRange.start}
                    endDate={dateRange.end}
                    onChange={(start, end) => setDateRange({ start, end })}
                />
            </div>

            <FilterDropdown
                variant="section"
                storageKey="report-filters:tax"
                filters={filterConfig}
                values={filterValues}
                onChange={handleFilterChange}
                onClear={() => handleFilterChange({})}
            />

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Output Tax (Sales)')}
                    value={summary ? formatCurrency(summary.output_item_tax + summary.output_order_tax, currencyCode) : '—'}
                    subtitle={summary ? t('{count} completed sales', { count: summary.sales_count }) : ''}
                    icon={ArrowUpCircle}
                    color="indigo"
                    loading={loading}
                />
                <KpiCard
                    title={t('Returned Tax')}
                    value={summary ? formatCurrency(summary.returned_tax, currencyCode) : '—'}
                    subtitle={t('Refunded on completed returns')}
                    icon={RotateCcw}
                    color="amber"
                    loading={loading}
                />
                <KpiCard
                    title={t('Input Tax (Purchases)')}
                    value={summary ? formatCurrency(summary.input_tax, currencyCode) : '—'}
                    subtitle={summary ? t('{count} received orders', { count: summary.purchase_count }) : ''}
                    icon={ArrowDownCircle}
                    color="blue"
                    loading={loading}
                />
                <KpiCard
                    title={t('Net Payable')}
                    value={summary ? formatCurrency(summary.net_payable, currencyCode) : '—'}
                    subtitle={t('Output − input')}
                    icon={Scale}
                    color={summary && summary.net_payable < 0 ? 'green' : 'red'}
                    loading={loading}
                />
            </div>

            <DataTable
                title={t('Tax by Rate')}
                columns={byRateColumns}
                data={report?.by_rate || []}
                loading={loading}
                searchable
                exportable
                permissions={permissions}
                exportFilename="tax-by-rate"
                emptyMessage={t('No tax activity in the selected period.')}
                totals={byRateTotals}
                showAddedOn={false}
            />
        </div>
    );
}
