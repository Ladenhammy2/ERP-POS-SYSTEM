import React, { useEffect, useState, useMemo, useCallback, useRef } from 'react';
import axios from 'axios';
import {
    DataTable, DateRangePicker, FilterDropdown, BRANCH_FILTER,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useLiveRefresh, useT,
} from '../../../../components/shared';
import { Building2, Search, Download, FileSpreadsheet, FileText, FileDown } from 'lucide-react';

export default function SupplierLedgerView({ supplierId, permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [loading, setLoading] = useState(true);
    const [data, setData] = useState(null);
    // 'all' = the filter's deterministic union default — starting here keeps
    // the mount-time emit from changing state and re-firing the first fetch.
    const [branchId, setBranchId] = useState('all');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [search, setSearch] = useState('');
    const [showExportMenu, setShowExportMenu] = useState(false);
    const tableRef = useRef(null);

    const pdfUrl = useMemo(() => {
        const params = new URLSearchParams();
        if (dateFrom) params.set('date_from', dateFrom);
        if (dateTo) params.set('date_to', dateTo);
        if (branchId) params.set('branch_id', branchId);
        const qs = params.toString();
        return `api/supplier-reports/${supplierId}/ledger/pdf${qs ? `?${qs}` : ''}`;
    }, [supplierId, dateFrom, dateTo, branchId]);

    const handleDownloadPdf = useCallback(() => window.open(pdfUrl, '_blank'), [pdfUrl]);

    const fetchLedger = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        const params = {};
        if (dateFrom) params.date_from = dateFrom;
        if (dateTo) params.date_to = dateTo;
        if (branchId) params.branch_id = branchId;
        axios.get(`api/supplier-reports/${supplierId}/ledger`, { params })
            .then((res) => setData(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load supplier ledger')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [supplierId, dateFrom, dateTo, branchId, toast]);

    useEffect(() => { fetchLedger(); }, [fetchLedger]);
    useLiveRefresh(() => fetchLedger({ silent: true }));

    const supplier = data?.supplier;
    const company = data?.company;
    const entries = data?.entries || [];

    const companyAddressLine = [company?.address, company?.city, company?.state, company?.country]
        .filter(Boolean).join(', ');

    const supplierAddressLine = [supplier?.address, supplier?.city, supplier?.state, supplier?.country]
        .filter(Boolean).join(', ');

    const filterConfig = useMemo(() => [
        { ...BRANCH_FILTER, label: t('Business Location') },
    ], []);

    const filterValues = useMemo(() => ({ branch_id: branchId ? String(branchId) : '' }), [branchId]);

    const handleFilterChange = useCallback((values) => {
        setBranchId(values.branch_id || '');
    }, []);

    const columns = useMemo(() => [
        { key: 'date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.date)}</span>, exportValue: (row) => formatDate(row.date) },
        { key: 'reference', label: t('Reference'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.reference}</span> },
        { key: 'for_account', label: t('For A/C (Split)'), sortable: true, render: (row) => row.for_account || '—' },
        { key: 'description', label: t('Description'), sortable: true },
        {
            key: 'debit', label: t('Debit'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{row.debit ? formatAmount(row.debit) : ''}</span>,
            exportValue: (row) => row.debit || '',
        },
        {
            key: 'credit', label: t('Credit'), sortable: true, className: 'text-right',
            render: (row) => <span className="whitespace-nowrap">{row.credit ? formatAmount(row.credit) : ''}</span>,
            exportValue: (row) => row.credit || '',
        },
        {
            key: 'balance', label: t('Balance'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{formatAmount(row.balance)}</span>,
            exportValue: (row) => row.balance,
        },
    ], [formatDate, formatAmount]);

    const totals = useMemo(() => ({
        debit: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.debit) || 0), 0)),
        credit: (rows) => formatAmount(rows.reduce((s, r) => s + (parseFloat(r.credit) || 0), 0)),
        balance: () => formatAmount(data?.closing_balance),
    }), [formatAmount, data]);

    return (
        <div className="space-y-6">
            {/* Filters — search left, date range + branch center, export right */}
            <div className="flex flex-wrap items-center gap-3">
                <div className="relative flex-1 max-w-xs">
                    <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-slate-500" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search ledger...')}
                        className="w-full pl-9 pr-3 py-2 text-sm border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    />
                </div>
                <div className="flex-1" />
                <DateRangePicker startDate={dateFrom} endDate={dateTo} onChange={(s, e) => { setDateFrom(s); setDateTo(e); }} />
                <div className="relative">
                    <button
                        onClick={() => setShowExportMenu(!showExportMenu)}
                        className="inline-flex items-center gap-2 px-3 py-2 text-sm text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-900 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                    >
                        <Download className="w-4 h-4" />
                        {t('Export')}
                    </button>
                    {showExportMenu && (
                        <>
                            <div className="fixed inset-0 z-10" onClick={() => setShowExportMenu(false)} />
                            <div className="absolute right-0 mt-2 w-44 bg-white dark:bg-slate-900 rounded-lg shadow-xl border border-gray-200 dark:border-slate-800 z-20 py-1">
                                <button
                                    onClick={() => { handleDownloadPdf(); setShowExportMenu(false); }}
                                    className="w-full flex items-center gap-2 px-4 py-2 text-sm text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <FileDown className="w-4 h-4 text-red-600" />
                                    {t('Export PDF')}
                                </button>
                                <button
                                    onClick={() => { tableRef.current?.exportCSV(); setShowExportMenu(false); }}
                                    className="w-full flex items-center gap-2 px-4 py-2 text-sm text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <FileSpreadsheet className="w-4 h-4 text-green-600" />
                                    {t('Export CSV')}
                                </button>
                                <button
                                    onClick={() => { tableRef.current?.exportJSON(); setShowExportMenu(false); }}
                                    className="w-full flex items-center gap-2 px-4 py-2 text-sm text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <FileText className="w-4 h-4 text-blue-600" />
                                    {t('Export JSON')}
                                </button>
                                <button
                                    onClick={() => { tableRef.current?.exportPrint(); setShowExportMenu(false); }}
                                    className="w-full flex items-center gap-2 px-4 py-2 text-sm text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <FileText className="w-4 h-4 text-gray-600" />
                                    {t('Print')}
                                </button>
                            </div>
                        </>
                    )}
                </div>
            </div>

            <FilterDropdown variant="section" storageKey="report-filters:supplier-ledger" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            {/* Statement + Ledger table — single unified section */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="p-6 sm:p-8">
                    {/* Company profile (left) + Supplier Statement (right) */}
                    <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 pb-6 border-b border-slate-100 dark:border-slate-800">
                        <div className="flex items-start gap-2">
                            {company?.logo_path ? (
                                <img src={company.logo_path} alt={company.name} className="w-9 h-9 rounded-lg object-cover flex-shrink-0" />
                            ) : (
                                <div className="w-9 h-9 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                                    <Building2 className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                                </div>
                            )}
                            <div>
                                <span className="text-3xl font-bold text-slate-700 dark:text-slate-200 block">{company?.name || t('Company')}</span>
                                {company?.email && <span className="text-sm text-slate-500 dark:text-slate-400 block">{company.email}</span>}
                                {company?.phone && <span className="text-sm text-slate-500 dark:text-slate-400 block">{company.phone}</span>}
                                {companyAddressLine && <span className="text-sm text-slate-500 dark:text-slate-400 block">{companyAddressLine}</span>}
                            </div>
                        </div>
                        <h2 className="text-2xl sm:text-3xl font-extrabold uppercase tracking-tight text-slate-700 dark:text-slate-200 leading-tight sm:text-right">
                            {t('Supplier')}<br />{t('Statement')}
                        </h2>
                    </div>

                    {/* Supplier Details + Account Summary */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 pt-6">
                        <div>
                            <div className="bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 text-sm font-semibold px-3 py-1.5 rounded-t">{t('Supplier Details')}</div>
                            <div className="border border-t-0 border-slate-200 dark:border-slate-700 rounded-b px-3 py-3 text-sm text-slate-500 dark:text-slate-400 space-y-2">
                                <div className="text-slate-700 dark:text-slate-200">
                                    <div className="font-medium">{supplier?.name || '—'}</div>
                                </div>
                                {supplier?.phone && <div>{supplier.phone}</div>}
                                {supplier?.email && <div>{supplier.email}</div>}
                                {supplierAddressLine && <div>{supplierAddressLine}</div>}
                            </div>
                        </div>
                        <div>
                            <div className="bg-indigo-600 text-white text-sm font-semibold px-3 py-1.5 rounded-t">{t('Account Summary')}</div>
                            <div className="border border-t-0 border-slate-200 dark:border-slate-700 rounded-b px-3 py-3 space-y-2">
                                <div className="flex items-center justify-between">
                                    <span className="text-sm font-bold text-slate-700 dark:text-slate-200">{t('Balance Due')}</span>
                                    <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(data?.balance_due, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400 pt-1 border-t border-slate-100 dark:border-slate-700">
                                    <span>{t('Opening Balance')}</span>
                                    <span>{formatCurrency(data?.opening_balance, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                                    <span>{t('Total Purchases')}</span>
                                    <span>{formatCurrency(data?.total_po_amount, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                                    <span>{t('Total Paid')}</span>
                                    <span>{formatCurrency(data?.total_paid_amount, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                                    <span>{t('Advance Balance')}</span>
                                    <span>{formatCurrency(data?.advance_balance, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-700">
                                    <span className="text-xs font-medium text-slate-600 dark:text-slate-300">{t('Amount Enclosed')} $</span>
                                    <span className="inline-block w-28 px-2 py-1 border border-slate-200 dark:border-slate-700 rounded bg-slate-50 dark:bg-slate-800">&nbsp;</span>
                                </div>
                                <p className="text-xs text-slate-400 dark:text-slate-500 text-right">{t('Make all checks payable to {name}', { name: supplier?.name || t('the supplier') })}</p>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Ledger table */}
                <DataTable
                    ref={tableRef}
                    columns={columns}
                    data={entries}
                    loading={loading}
                    searchable={false}
                    exportable={false}
                    searchValue={search}
                    exportFilename={`supplier-${supplier?.code || supplierId}-ledger`}
                    emptyMessage={t('No transactions found for this period.')}
                    totals={totals}
                    showAddedOn={false}
                    card={false}
                />
            </div>
        </div>
    );
}
