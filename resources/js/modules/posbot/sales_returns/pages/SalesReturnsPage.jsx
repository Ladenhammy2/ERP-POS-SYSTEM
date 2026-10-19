import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, DateRangePicker, DeleteConfirmation, Modal, ADDED_BY_FILTER, BRANCH_FILTER, useServerTable,
} from '../../../../components/shared';
import { Eye, Printer, Undo2, Ban, ArrowLeft } from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: 'Draft', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: 'Completed', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

export default function SalesReturnsPage({ permissions = [], onView, onCreate, embedded = false }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [cancelItem, setCancelItem] = useState(null);
    const [cancelling, setCancelling] = useState(false);
    const toast = useToast();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, timezone, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';

    // sales.return is the clerk grant; sales_returns.manage is a true
    // superset on the API (view/create/print accept either) — matching
    // that here so a manage-only manager doesn't get hidden buttons.
    const canView = permissions.includes('sales.return') || permissions.includes('sales_returns.manage');
    const canCreate = canView;
    // The PDF endpoint maps sales.return / sales_returns.manage — never
    // sales.print (a sale-only printer can't load this page anyway).
    const canPrint = canView;
    // Cancel reverses stock/refund/WAC — the endpoint sits behind
    // sales_returns.manage, not the view-level sales.return.
    const canCancel = permissions.includes('sales_returns.manage');

    const returnsTable = useServerTable('api/sales-returns', {
        baseParams: {
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });
    const fetchReturns = returnsTable.refresh;
    const loading = returnsTable.loading;
    const filterValues = returnsTable.filterValues;
    const setFilterValues = returnsTable.onFilterChange;

    const printPdf = useCallback((url) => {
        const existing = document.getElementById('print-pdf-iframe');
        if (existing) existing.remove();
        const iframe = document.createElement('iframe');
        iframe.id = 'print-pdf-iframe';
        iframe.style.position = 'fixed';
        iframe.style.left = '-9999px';
        iframe.style.top = '-9999px';
        iframe.style.width = '1px';
        iframe.style.height = '1px';
        iframe.style.border = 'none';
        iframe.src = url;
        iframe.onload = () => {
            try {
                iframe.contentWindow?.focus();
                iframe.contentWindow?.print();
            } catch {
                window.open(url, '_blank');
                iframe.remove();
            }
        };
        document.body.appendChild(iframe);
    }, []);

    const handleCancel = async () => {
        if (!cancelItem) return;
        setCancelling(true);
        try {
            await axios.post(`api/sales-returns/${cancelItem.id}/cancel`);
            toast.success('Sales return cancelled successfully. Stock and refund reversed.');
            setCancelItem(null);
            fetchReturns();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel return');
            setCancelItem(null);
        } finally {
            setCancelling(false);
        }
    };

    const tableFilters = useMemo(() => [
        { key: 'status', label: 'Status', options: STATUS_OPTIONS, accessor: (row) => row.status },
        BRANCH_FILTER,
        ADDED_BY_FILTER,
    ], []);

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    const columns = useMemo(() => [
        {
            key: 'return_number',
            label: 'Return No.',
            sortable: true,
            render: (row) => (
                <span className="font-medium text-gray-800 dark:text-slate-200">{row.return_number}</span>
            ),
        },
        {
            key: 'original_sale',
            label: 'Original Invoice',
            render: (row) => (
                <span className="text-gray-600 dark:text-slate-400">
                    {row.original_sale?.invoice_no || '—'}
                </span>
            ),
        },
        {
            key: 'customer',
            label: 'Customer',
            render: (row) => (
                <span className="text-gray-600 dark:text-slate-400">
                    {row.customer?.name || 'Walk-in Customer'}
                </span>
            ),
        },
        {
            key: 'branch',
            label: 'Branch',
            sortable: false,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-gray-600 dark:text-slate-400">
                    {row.branch?.name || companyName}
                </span>
            ),
        },
        {
            key: 'return_date',
            label: 'Return Date',
            sortable: true,
            render: (row) => (
                <span className="text-gray-600 dark:text-slate-400">{formatDate(row.return_date)}</span>
            ),
        },
        {
            key: 'return_total',
            label: 'Return Total',
            sortable: true,
            align: 'right',
            render: (row) => (
                <span className="font-medium text-gray-800 dark:text-slate-200">
                    {formatCurrency(row.return_total, currencyCode)}
                </span>
            ),
        },
        {
            key: 'refund_amount',
            label: 'Refund',
            sortable: true,
            align: 'right',
            render: (row) => (
                <span className={row.refund_amount > 0 ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-gray-400'}>
                    {row.refund_amount > 0 ? formatCurrency(row.refund_amount, currencyCode) : '—'}
                </span>
            ),
        },
        {
            key: 'refund_method',
            label: 'Refund Method',
            render: (row) => {
                if (!row.refund_method) {
                    return <span className="text-xs text-slate-400">—</span>;
                }
                return (
                    <span className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700/40 dark:text-slate-300">
                        {row.refund_method.replace('_', ' ')}
                    </span>
                );
            },
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.COMPLETED;
                return (
                    <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${meta.cls}`}>
                        {meta.label}
                    </span>
                );
            },
        },
        {
            key: 'actions',
            label: 'Actions',
            align: 'right',
            render: (row) => (
                <div className="flex items-center justify-end gap-1">
                    {canView && (
                        <button
                            onClick={() => onView(row)}
                            className="p-1.5 text-gray-500 hover:text-indigo-600 dark:hover:text-indigo-400 rounded-lg hover:bg-indigo-50 dark:hover:bg-indigo-900/20 transition"
                            title="View"
                        >
                            <Eye className="w-4 h-4" />
                        </button>
                    )}
                    {canPrint && (
                        <button
                            onClick={() => printPdf(`api/sales-returns/${row.id}/pdf`)}
                            className="p-1.5 text-gray-500 hover:text-violet-600 dark:hover:text-violet-400 rounded-lg hover:bg-violet-50 dark:hover:bg-violet-900/20 transition"
                            title="Print PDF"
                        >
                            <Printer className="w-4 h-4" />
                        </button>
                    )}
                    {row.status === 'COMPLETED' && canCancel && (
                        <button
                            onClick={() => setCancelItem(row)}
                            className="p-1.5 text-gray-500 hover:text-red-600 dark:hover:text-red-400 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                            title="Cancel Return"
                        >
                            <Ban className="w-4 h-4" />
                        </button>
                    )}
                </div>
            ),
        },
    ], [formatCurrency, formatDate, currencyCode, companyName, printPdf, onView, canView, canPrint, canCancel]);

    return (
        <div className="space-y-6">
            {!embedded && (
                <div className="flex items-center justify-between">
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Undo2 className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                        </div>
                        <div>
                            <h2 className="text-xl font-bold text-gray-800 dark:text-white">Sales Returns</h2>
                            <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Process and manage customer returns.</p>
                        </div>
                    </div>
                    {canCreate && (
                        <button
                            onClick={onCreate}
                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-red-700 dark:text-red-300 bg-red-100 dark:bg-red-900/30 rounded-lg hover:bg-red-200 dark:hover:bg-red-900/50 transition"
                        >
                            <Undo2 className="w-4 h-4" />
                            New Return
                        </button>
                    )}
                </div>
            )}

            {embedded && canCreate && (
                <div className="flex justify-end">
                    <button
                        onClick={onCreate}
                        className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-red-700 dark:text-red-300 bg-red-100 dark:bg-red-900/30 rounded-lg hover:bg-red-200 dark:hover:bg-red-900/50 transition"
                    >
                        <Undo2 className="w-4 h-4" />
                        New Return
                    </button>
                </div>
            )}

            <DataTable
                {...returnsTable.tableProps}
                columns={columns}
                filters={tableFilters}
                actions={dataTableActions}
                permissions={permissions}
                emptyMessage="No sales returns found"
            />

            <DeleteConfirmation
                isOpen={!!cancelItem}
                onClose={() => setCancelItem(null)}
                onConfirm={handleCancel}
                title="Cancel Sales Return"
                message={`Are you sure you want to cancel return ${cancelItem?.return_number}? This will reverse the stock, refund, and WAC. The original sale's balance will be restored.`}
                confirmLabel={cancelling ? 'Cancelling...' : 'Cancel Return'}
                confirmButtonClass="bg-red-600 hover:bg-red-700"
            />
        </div>
    );
}
