import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    DataTable, useCurrencyFormatter, useCompanySettings, useDateFormatter,
    useColumnPresets, useToast, KpiCard, useLiveRefresh, useT,
} from '../../../../components/shared';
import {
    ArrowLeft, ShoppingCart, CreditCard, RotateCcw, Users, DollarSign,
    AlertCircle, Wallet, Receipt, BookOpen,
} from 'lucide-react';
import CustomerLedgerView from './CustomerLedgerView';

const STATUS_BADGE = {
    DRAFT: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    COMPLETED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    CANCELLED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const PAYMENT_STATUS_BADGE = {
    PAID: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    PARTIALLY_PAID: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    UNPAID: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

const TABS = [
    { key: 'sales', label: t('Sales Orders'), icon: ShoppingCart },
    { key: 'payments', label: t('Sales Payments'), icon: CreditCard },
    { key: 'returns', label: t('Sales Returns'), icon: RotateCcw },
    { key: 'ledger', label: t('Ledger'), icon: BookOpen },
];

export default function CustomerDetailPage({ customerId, onCancel, permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';

    const [loading, setLoading] = useState(true);
    const [data, setData] = useState(null);
    const [activeTab, setActiveTab] = useState('sales');

    const fetchData = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get(`api/customer-reports/${customerId}/transactions`)
            .then((res) => setData(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load customer transactions')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [customerId, toast]);

    useEffect(() => { fetchData(); }, [fetchData]);
    useLiveRefresh(() => fetchData({ silent: true }));

    const customer = data?.summary?.customer;
    const totals = data?.summary?.totals;
    const sales = data?.sales || [];
    const payments = data?.payments || [];
    const returns = data?.returns || [];

    // --- Columns ---
    const salesColumns = useMemo(() => [
        { key: 'invoice_no', label: t('Invoice #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.invoice_no}</span> },
        { key: 'sale_date', label: t('Sale Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.sale_date)}</span>, exportValue: (row) => formatDate(row.sale_date) },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'sales_person', label: t('Sales Person'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.sales_person || '—'}</span> },
        { key: 'items_count', label: t('Items'), sortable: true, className: 'text-center' },
        grandTotalColumn(),
        cashPaidColumn(),
        balanceDueColumn(),
        {
            key: 'payment_status', label: t('Payment'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${PAYMENT_STATUS_BADGE[row.payment_status] || PAYMENT_STATUS_BADGE.UNPAID}`}>{t((row.payment_status || '').replace(/_/g, ' '))}</span>,
        },
        {
            key: 'status', label: t('Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || STATUS_BADGE.DRAFT}`}>{t(row.status)}</span>,
        },
    ], [formatDate, grandTotalColumn, cashPaidColumn, balanceDueColumn]);

    const paymentColumns = useMemo(() => [
        { key: 'payment_no', label: t('Payment #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.payment_no}</span> },
        { key: 'invoice_no', label: t('Invoice #'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.invoice_no || '—'}</span> },
        { key: 'payment_date', label: t('Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.payment_date)}</span>, exportValue: (row) => formatDate(row.payment_date) },
        { key: 'payment_method', label: t('Method'), sortable: true, render: (row) => <span className="whitespace-nowrap">{t(PAYMENT_METHOD_LABELS[row.payment_method] || row.payment_method)}</span> },
        { key: 'reference_no', label: t('Reference'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.reference_no || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch || '—'}</span> },
        { key: 'created_by', label: t('Received By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.created_by || '—'}</span> },
        { key: 'collected_by', label: t('Collected By'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.collected_by || '—'}</span> },
        {
            key: 'amount', label: t('Amount'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(row.amount, currencyCode)}</span>,
            exportValue: (row) => row.amount,
        },
    ], [formatCurrency, formatDate, currencyCode]);

    const returnColumns = useMemo(() => [
        { key: 'return_no', label: t('Return #'), sortable: true, render: (row) => <span className="font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 whitespace-nowrap">{row.return_no || row.invoice_no || '—'}</span> },
        { key: 'return_date', label: t('Return Date'), sortable: true, render: (row) => <span className="whitespace-nowrap">{formatDate(row.return_date || row.sale_date)}</span> },
        { key: 'reason', label: t('Reason'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.reason || '—'}</span> },
        { key: 'branch', label: t('Branch'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.branch?.name || row.branch_name || '—'}</span> },
        {
            key: 'grand_total', label: t('Return Amount'), sortable: true, className: 'text-right',
            render: (row) => <span className="font-medium text-red-600 dark:text-red-400 whitespace-nowrap">{formatCurrency(row.grand_total || row.total || 0, currencyCode)}</span>,
            exportValue: (row) => row.grand_total || row.total || 0,
        },
        {
            key: 'status', label: t('Status'), sortable: true,
            render: (row) => <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[row.status] || 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'}`}>{t(row.status || 'COMPLETED')}</span>,
        },
    ], [formatCurrency, formatDate, currencyCode]);

    // --- Totals ---
    const salesTotals = useMemo(() => ({
        grand_total: (rows) => formatCurrency(rows.reduce((s, r) => s + r.grand_total, 0), currencyCode),
        amount_paid: (rows) => formatCurrency(rows.reduce((s, r) => s + r.amount_paid, 0), currencyCode),
        balance_due: (rows) => formatCurrency(rows.reduce((s, r) => s + r.balance_due, 0), currencyCode),
        items_count: (rows) => rows.reduce((s, r) => s + r.items_count, 0),
    }), [formatCurrency, currencyCode]);

    const paymentTotals = useMemo(() => ({
        amount: (rows) => formatCurrency(rows.reduce((s, r) => s + r.amount, 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const returnTotals = useMemo(() => ({
        grand_total: (rows) => formatCurrency(rows.reduce((s, r) => s + (r.grand_total || r.total || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading customer details...')}</div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Header with Back Button */}
            <div className="flex items-center gap-4">
                <button
                    onClick={onCancel}
                    className="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700 transition-colors"
                >
                    <ArrowLeft className="w-4 h-4" />
                    {t('Back to Reports')}
                </button>
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Users className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">
                            {customer?.name || t('Customer')}
                        </h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {customer?.code ? `${t('Code')}: ${customer.code}` : ''}
                            {customer?.phone ? ` • ${customer.phone}` : ''}
                            {customer?.type ? ` • ${customer.type}` : ''}
                        </p>
                    </div>
                </div>
            </div>

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Total Orders')} value={totals?.total_orders?.toLocaleString() ?? '0'} icon={ShoppingCart} color="blue" />
                <KpiCard title={t('Total Revenue')} value={totals ? formatCurrency(totals.total_revenue, currencyCode) : '—'} icon={DollarSign} color="indigo" />
                <KpiCard title={t('Total Paid')} value={totals ? formatCurrency(totals.total_paid, currencyCode) : '—'} icon={Wallet} color="green" />
                <KpiCard title={t('Outstanding')} value={totals ? formatCurrency(totals.total_outstanding, currencyCode) : '—'} icon={AlertCircle} color={totals?.total_outstanding > 0 ? 'red' : 'slate'} />
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard title={t('Payments Count')} value={totals?.total_payments?.toLocaleString() ?? '0'} icon={CreditCard} color="purple" />
                <KpiCard title={t('Payments Amount')} value={totals ? formatCurrency(totals.total_payment_amount, currencyCode) : '—'} icon={Receipt} color="green" />
                <KpiCard title={t('Returns Count')} value={totals?.total_returns?.toLocaleString() ?? '0'} icon={RotateCcw} color="amber" />
                <KpiCard title={t('Returns Amount')} value={totals ? formatCurrency(totals.total_return_amount, currencyCode) : '—'} icon={RotateCcw} color="red" />
            </div>

            {/* Tabbed Tables */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"><div aria-hidden="true" className="h-1 bg-blue-500" />
                <div className="border-b border-slate-200 dark:border-slate-700">
                    <nav className="flex gap-1 overflow-x-auto px-2">
                        {TABS.map((tab) => {
                            const Icon = tab.icon;
                            const isActiveTab = activeTab === tab.key;
                            const count = tab.key === 'sales' ? sales.length : tab.key === 'payments' ? payments.length : tab.key === 'returns' ? returns.length : null;
                            return (
                                <button
                                    key={tab.key}
                                    onClick={() => setActiveTab(tab.key)}
                                    className={`inline-flex items-center gap-2 px-4 py-3 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${isActiveTab ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'}`}
                                >
                                    <Icon className="w-4 h-4" />
                                    {t(tab.label)}
                                    {count !== null && (
                                        <span className={`ml-1 px-1.5 py-0.5 rounded-full text-xs ${isActiveTab ? 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'}`}>{count}</span>
                                    )}
                                </button>
                            );
                        })}
                    </nav>
                </div>
                <div className="p-4">
                    {activeTab === 'sales' && (
                        <DataTable
                            card={false}
                            title={t('Sales Orders')}
                            columns={salesColumns}
                            data={sales}
                            searchable
                            exportable
                            exportFilename={`customer-${customer?.code || customerId}-sales`}
                            emptyMessage={t('No sales orders found for this customer.')}
                            totals={salesTotals}
                            permissions={permissions}
                            showAddedOn={false}
                        />
                    )}
                    {activeTab === 'payments' && (
                        <DataTable
                            card={false}
                            title={t('Sales Payments')}
                            columns={paymentColumns}
                            data={payments}
                            searchable
                            exportable
                            exportFilename={`customer-${customer?.code || customerId}-payments`}
                            emptyMessage={t('No payments found for this customer.')}
                            totals={paymentTotals}
                            permissions={permissions}
                            showAddedOn={false}
                        />
                    )}
                    {activeTab === 'returns' && (
                        <DataTable
                            card={false}
                            title={t('Sales Returns')}
                            columns={returnColumns}
                            data={returns}
                            searchable
                            exportable
                            exportFilename={`customer-${customer?.code || customerId}-returns`}
                            emptyMessage={t('No sale returns found for this customer. Sale returns will appear here once the returns module is configured.')}
                            totals={returnTotals}
                            permissions={permissions}
                            showAddedOn={false}
                        />
                    )}
                    {activeTab === 'ledger' && (
                        <CustomerLedgerView customerId={customerId} permissions={permissions} />
                    )}
                </div>
            </div>
        </div>
    );
}
