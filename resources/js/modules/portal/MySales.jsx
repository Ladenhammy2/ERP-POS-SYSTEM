import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useCompanySettings, useDateFormatter,
    useColumnPresets, DateRangePicker, BRANCH_FILTER, useServerTable, useT,
} from '../../components/shared';
import { ShoppingCart, Eye } from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: t('Completed'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));
const PAYMENT_OPTIONS = Object.entries(PAYMENT_STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

export default function MySales({ onView }) {
    const t = useT();
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const toast = useToast();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';

    const salesTable = useServerTable('api/self/sales', {
        baseParams: {
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });
    const loading = salesTable.loading;
    const filterValues = salesTable.filterValues;
    const setFilterValues = salesTable.onFilterChange;

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
            accessor: (row) => row.status,
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            options: PAYMENT_OPTIONS,
            accessor: (row) => row.payment_status,
        },
        BRANCH_FILTER,
    ], []);

    const columns = useMemo(() => [
        {
            key: 'invoice_no',
            label: t('Invoice #'),
            sortable: true,
            isTitle: true,
            render: (row) => <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.invoice_no}</span>,
        },
        {
            key: 'customer',
            label: t('Customer'),
            sortable: true,
            exportValue: (row) => row.customer?.name || 'Walk-in Customer',
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-sm text-slate-700 dark:text-slate-200">{row.customer?.name || t('Walk-in Customer')}</span>
                    {row.customer?.phone && (
                        <span className="text-xs text-slate-400">{row.customer.phone}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'sale_date',
            label: t('Sale Date'),
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.sale_date)}</span>,
            exportValue: (row) => formatDate(row.sale_date),
        },
        grandTotalColumn(),
        cashPaidColumn(),
        balanceDueColumn(),
        {
            key: 'payment_status',
            label: t('Payment'),
            sortable: true,
            render: (row) => {
                const meta = PAYMENT_STATUS_META[row.payment_status] || PAYMENT_STATUS_META.UNPAID;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.DRAFT;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
    ], [formatCurrency, toFixed, currencyCode, formatDate, grandTotalColumn, cashPaidColumn, balanceDueColumn, t]);

    const totals = useMemo(() => ({
        grand_total: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0), currencyCode)}</span>,
        amount_paid: (rows) => <span className="font-bold text-green-600 dark:text-green-400">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.amount_paid || 0), 0), currencyCode)}</span>,
        balance_due: (rows) => <span className="font-bold text-amber-600 dark:text-amber-400">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.balance_due || 0), 0), currencyCode)}</span>,
    }), [formatCurrency, currencyCode]);

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
    ];

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <ShoppingCart className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Sales')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Sales assigned to you as the sales person.')}</p>
                </div>
            </div>

            <DataTable
                title={t('My Sales')}
                columns={columns}
                {...salesTable.tableProps}
                searchable
                searchPlaceholder="Search invoice # or customer..."
                exportable
                exportFilename="my-sales"
                filters={tableFilters}
                actions={dataTableActions}
                rowActions={rowActions}
                totals={totals}
                emptyMessage={t('No sales have been assigned to you yet.')}
            />
        </div>
    );
}
