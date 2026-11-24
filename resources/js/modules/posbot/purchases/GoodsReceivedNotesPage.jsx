import React, { useState, useMemo } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, DateRangePicker, DeleteConfirmation, useServerTable, useT,
    ADDED_BY_FILTER, BRANCH_FILTER,
} from '../../../components/shared';
import { Eye, Trash2 } from 'lucide-react';

export default function GoodsReceivedNotesPage({ onView, permissions = [] }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const baseParams = useMemo(() => ({
        ...(dateRange.start ? { date_from: dateRange.start } : {}),
        ...(dateRange.end ? { date_to: dateRange.end } : {}),
    }), [dateRange]);

    const table = useServerTable('api/grns', {
        baseParams,
        defaultSort: 'created_at',
        defaultDir: 'desc',
        exportFilename: 'goods-received-notes',
    });


    const columns = useMemo(() => [
        {
            key: 'grn_number',
            label: t('GRN Number'),
            sortable: true,
            render: (row) => (
                <span className="font-medium text-indigo-600 dark:text-indigo-400">{row.grn_number}</span>
            ),
            exportValue: (row) => row.grn_number,
        },
        {
            key: 'po_number',
            label: t('PO Reference'),
            sortable: true,
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-400">{row.purchase_order?.po_number || '—'}</span>
            ),
            exportValue: (row) => row.purchase_order?.po_number || '',
        },
        {
            key: 'supplier',
            label: t('Supplier'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.supplier?.name || '—'}</span>
                    <span className="text-xs text-slate-400">{row.supplier?.code}</span>
                </div>
            ),
            exportValue: (row) => row.supplier?.name || '',
        },
        {
            key: 'supplier_invoice_no',
            label: t('Invoice #'),
            sortable: false,
            render: (row) => (
                <span className="text-xs text-slate-600 dark:text-slate-400">{row.supplier_invoice_no || '—'}</span>
            ),
            exportValue: (row) => row.supplier_invoice_no || '',
        },
        {
            key: 'received_date',
            label: t('Received Date'),
            sortable: true,
            render: (row) => (
                <span className="text-xs text-slate-600 dark:text-slate-400">{formatDate(row.received_date)}</span>
            ),
            exportValue: (row) => formatDate(row.received_date),
        },
        {
            key: 'total_net_amount',
            label: t('Net Amount'),
            sortable: true,
            className: 'text-right',
            render: (row) => (
                <span className="text-sm font-bold text-slate-700 dark:text-slate-200">
                    {formatCurrency(row.total_net_amount, currencyCode)}
                </span>
            ),
            exportValue: (row) => formatCurrency(row.total_net_amount, currencyCode),
        },
    ], [formatCurrency, currencyCode, formatDate]);

    const rowActions = useMemo(() => [
        { icon: Eye, label: t('View'), onClick: (row) => onView?.(row) },
        { icon: Trash2, label: t('Delete'), onClick: (row) => setItemToDelete(row) },
    ], [onView]);

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/grns/${itemToDelete.id}`);
            toast.success(t('Goods received note deleted. Stock reversed.'));
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete GRN'));
            setItemToDelete(null);
        }
    };

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Goods Received Notes')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View all goods received notes and stock receipt history.')}</p>
            </div>

            <DataTable
                {...table.tableProps}
                title={t('All GRNs')}
                columns={columns}
                searchPlaceholder={t('Search GRN number, invoice, or supplier...')}
                permissions={permissions}
                filters={[BRANCH_FILTER, ADDED_BY_FILTER]}
                rowActions={rowActions}
                actions={dataTableActions}
                showAddedOn={false}
                emptyMessage={t('No goods received notes found.')}
            />

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onCancel={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title={t('Delete GRN')}
                message={t('Are you sure you want to delete GRN "{no}"? This will reverse all stock movements and recalculate the purchase order status.', { no: itemToDelete?.grn_number })}
                confirmText={t('Delete')}
            />
        </div>
    );
}
