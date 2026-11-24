import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, KpiCard,
    useCurrencyFormatter, useDateFormatter, useToast, useT, useServerTable, USER_FILTER, BRANCH_FILTER,
} from '../../../../components/shared';
import {
    Lock, Unlock, Wallet, TrendingUp, TrendingDown, Scale,
    ArrowDownCircle, ArrowUpCircle, ClipboardList,
} from 'lucide-react';

const STATUS_OPTIONS = [
    { value: 'OPEN', label: t('Open') },
    { value: 'CLOSED', label: t('Closed') },
];

const STATUS_BADGE = {
    OPEN: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    CLOSED: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
};

export default function RegistryReportPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();
    const { formatDate, formatDateTime } = useDateFormatter();

    // Filters
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [branchId, setBranchId] = useState('');
    const [userId, setUserId] = useState('');
    const [status, setStatus] = useState('');

    // Data
    const [summary, setSummary] = useState(null);

    // Loading
    const [loadingSummary, setLoadingSummary] = useState(false);

    const buildParams = useCallback(() => {
        const params = {};
        if (dateRange.start) params.date_from = dateRange.start;
        if (dateRange.end) params.date_to = dateRange.end;
        if (branchId) params.branch_id = branchId;
        if (userId) params.user_id = userId;
        if (status) params.status = status;
        return params;
    }, [dateRange, branchId, userId, status]);

    const detailsTable = useServerTable('api/pos-registers', {
        baseParams: buildParams(),
        defaultSort: 'opened_at',
        defaultDir: 'desc',
        exportFilename: 'registry-report',
    });

    const fetchSummary = useCallback(() => {
        setLoadingSummary(true);
        axios.get('api/pos-registers/summary', { params: buildParams() })
            .then((res) => setSummary(res.data.data))
            .catch(() => toast.error(t('Failed to load registry summary')))
            .finally(() => setLoadingSummary(false));
    }, [buildParams, toast]);

    useEffect(() => { fetchSummary(); }, [fetchSummary]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { ...USER_FILTER, label: t('Cashier') },
        { key: 'status', label: t('Status'), options: STATUS_OPTIONS },
    ], []);

    const filterValues = useMemo(() => ({
        branch_id: branchId ? String(branchId) : '',
        user_id: userId ? String(userId) : '',
        status,
    }), [branchId, userId, status]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
        setUserId(values.user_id || '');
        setStatus(values.status || '');
    }, []);

    // --- Columns ---
    const detailColumns = useMemo(() => [
        { key: 'register_no', label: t('Register #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.register_no}</span> },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => (
            <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.CLOSED}`}>
                {row.status === 'OPEN' ? <Unlock className="w-3 h-3" /> : <Lock className="w-3 h-3" />}
                {row.status === 'OPEN' ? t('Open') : t('Closed')}
            </span>
        ) },
        { key: 'user_name', label: t('Cashier'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.user?.name || '—'}</span> },
        { key: 'branch_name', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || '—'}</span> },
        { key: 'opened_at', label: t('Opened'), sortable: true, render: (row) => <span className="whitespace-nowrap text-xs">{formatDateTime(row.opened_at)}</span>, exportValue: (row) => formatDateTime(row.opened_at) },
        { key: 'closed_at', label: t('Closed'), sortable: true, render: (row) => <span className="whitespace-nowrap text-xs">{row.closed_at ? formatDateTime(row.closed_at) : '—'}</span>, exportValue: (row) => row.closed_at ? formatDateTime(row.closed_at) : '—' },
        { key: 'opening_float', label: t('Opening Float'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(parseFloat(row.opening_float) || 0)}</span> },
        { key: 'total_cash_sales', label: t('Cash Sales'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap text-green-600 dark:text-green-400">{formatAmount(parseFloat(row.total_cash_sales) || 0)}</span> },
        { key: 'total_payins', label: t('Pay-ins'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap text-green-600 dark:text-green-400">+{formatAmount(parseFloat(row.total_payins) || 0)}</span> },
        { key: 'total_payouts', label: t('Payouts'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap text-red-600 dark:text-red-400">-{formatAmount(parseFloat(row.total_payouts) || 0)}</span> },
        { key: 'expected_cash', label: t('Expected Cash'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{row.expected_cash !== null ? formatAmount(parseFloat(row.expected_cash)) : '—'}</span> },
        { key: 'closing_cash_count', label: t('Counted Cash'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.closing_cash_count !== null ? formatAmount(parseFloat(row.closing_cash_count)) : '—'}</span> },
        { key: 'variance', label: t('Variance'), sortable: true, className: 'text-right', render: (row) => {
            if (row.variance === null) return <span className="text-slate-400">—</span>;
            const v = parseFloat(row.variance);
            return <span className={`font-bold whitespace-nowrap ${v === 0 ? 'text-slate-600 dark:text-slate-300' : v > 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>{v > 0 ? '+' : ''}{formatAmount(v)}</span>;
        } },
    ], [formatAmount, formatDateTime]);

    // --- Totals ---
    const detailTotals = useMemo(() => ({
        opening_float: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.opening_float) || 0), 0)),
        total_cash_sales: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.total_cash_sales) || 0), 0)),
        total_payins: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.total_payins) || 0), 0)),
        total_payouts: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.total_payouts) || 0), 0)),
        expected_cash: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.expected_cash) || 0), 0)),
        closing_cash_count: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.closing_cash_count) || 0), 0)),
        variance: (rows) => {
            const total = rows.reduce((s, r) => s + (parseFloat(r.variance) || 0), 0);
            return formatAmount(total);
        },
    }), [formatAmount]);

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Registry Report')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track all POS cash registers — opening floats, cash sales, pay-ins, payouts, expected cash, and variances')}</p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <DateRangePicker startDate={dateRange.start} endDate={dateRange.end} onChange={(start, end) => setDateRange({ start, end })} />
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:registry" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Total Registers')} value={summary?.total_registers?.toLocaleString() ?? '—'} icon={ClipboardList} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Open')} value={summary?.open_count?.toLocaleString() ?? '—'} icon={Unlock} color="green" loading={loadingSummary} />
                <KpiCard title={t('Closed')} value={summary?.closed_count?.toLocaleString() ?? '—'} icon={Lock} color="slate" loading={loadingSummary} />
                <KpiCard title={t('Opening Float')} value={summary ? formatAmount(summary.total_opening_float) : '—'} icon={Wallet} color="blue" loading={loadingSummary} />
                <KpiCard title={t('Cash Sales')} value={summary ? formatAmount(summary.total_cash_sales) : '—'} icon={TrendingUp} color="green" loading={loadingSummary} />
                <KpiCard title={t('Variance')} value={summary ? formatAmount(summary.total_variance) : '—'} icon={Scale} color={summary?.total_variance >= 0 ? 'green' : 'red'} loading={loadingSummary} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Pay-ins')} value={summary ? formatAmount(summary.total_payins) : '—'} icon={ArrowDownCircle} color="green" loading={loadingSummary} />
                <KpiCard title={t('Payouts')} value={summary ? formatAmount(summary.total_payouts) : '—'} icon={ArrowUpCircle} color="red" loading={loadingSummary} />
                <KpiCard title={t('Expected Cash')} value={summary ? formatAmount(summary.total_expected_cash) : '—'} icon={Wallet} color="indigo" loading={loadingSummary} />
                <KpiCard title={t('Counted Cash')} value={summary ? formatAmount(summary.total_closing_cash) : '—'} icon={Wallet} color="purple" loading={loadingSummary} />
            </div>

            {/* Details Table */}
            <DataTable
                {...detailsTable.tableProps}
                title={t('All Registers')}
                columns={detailColumns}
                permissions={permissions}
                emptyMessage={t('No registers found for the selected filters.')}
                totals={detailTotals}
                showAddedOn={false}
            />
        </div>
    );
}
