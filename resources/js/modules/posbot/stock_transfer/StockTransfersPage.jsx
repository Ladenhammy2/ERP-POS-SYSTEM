import React, { useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, DeleteConfirmation, Modal, Button, DateRangePicker, sanitizeInteger, blockNonIntegerKeys,
    ADDED_BY_FILTER, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import {
    Plus, Eye, Pencil, Printer, Trash2, ArrowLeftRight, PackageCheck, XCircle,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    IN_TRANSIT: { label: t('In Transit'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    COMPLETED: { label: t('Completed'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RECEIVED: { label: t('Partial'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

export default function StockTransfersPage({ onAdd, onView, onEdit, permissions = [] }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const [receiveTransfer, setReceiveTransfer] = useState(null);
    const [receiveData, setReceiveData] = useState({});
    const [receiving, setReceiving] = useState(false);
    const [cancelTransfer, setCancelTransfer] = useState(null);
    const [cancelling, setCancelling] = useState(false);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || t('Main Company');

    const canView = permissions.includes('stock_transfer.view');
    const canCreate = permissions.includes('stock_transfer.create');
    const canEdit = permissions.includes('stock_transfer.edit');
    const canDelete = permissions.includes('stock_transfer.delete');
    const canReceive = permissions.includes('stock_transfer.receive');
    const canCancel = permissions.includes('stock_transfer.cancel');
    const canPrint = permissions.includes('stock_transfer.print');

    const baseParams = useMemo(() => ({
        ...(dateRange.start ? { date_from: dateRange.start } : {}),
        ...(dateRange.end ? { date_to: dateRange.end } : {}),
    }), [dateRange]);

    const table = useServerTable('api/stock-transfers', {
        baseParams,
        defaultSort: 'created_at',
        defaultDir: 'desc',
        exportFilename: 'stock_transfers',
    });

    const printPdf = useCallback((url) => {
        return printUrl(url, 'Stock Transfer');
    }, []);


    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/stock-transfers/${itemToDelete.id}`);
            toast.success(t('Stock transfer deleted successfully.'));
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete transfer'));
            setItemToDelete(null);
        }
    };

    const handleOpenReceive = useCallback((transfer) => {
        setReceiveTransfer(transfer);
        const initial = {};
        transfer.items?.forEach((item) => {
            initial[item.id] = parseFloat(item.quantity_transferred).toString();
        });
        setReceiveData(initial);
    }, []);

    const handleReceive = async () => {
        if (!receiveTransfer) return;
        setReceiving(true);
        try {
            const items = Object.entries(receiveData).map(([id, qty]) => ({
                id: parseInt(id, 10),
                quantity_received: parseFloat(qty) || 0,
            }));
            const res = await axios.post(`api/stock-transfers/${receiveTransfer.id}/receive`, { items });
            toast.success(res.data.message || t('Transfer received successfully'));
            setReceiveTransfer(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to receive transfer'));
        } finally {
            setReceiving(false);
        }
    };

    const handleCancel = async () => {
        if (!cancelTransfer) return;
        setCancelling(true);
        try {
            const res = await axios.post(`api/stock-transfers/${cancelTransfer.id}/cancel`);
            toast.success(res.data.message || t('Transfer cancelled'));
            setCancelTransfer(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel transfer'));
        } finally {
            setCancelling(false);
        }
    };

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
            accessor: (row) => row.status,
        },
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
            key: 'transfer_number',
            label: t('Transfer #'),
            sortable: true,
            render: (row) => <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.transfer_number}</span>,
        },
        {
            key: 'branch',
            label: t('Branch'),
            sortable: false,
            hideOnMobile: true,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.branch?.name || companyName}</span>
            ),
        },
        {
            key: 'source_branch',
            label: t('From'),
            sortable: true,
            exportValue: (row) => row.source_branch?.name || 'N/A',
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.source_branch?.name || 'N/A'}</span>
            ),
        },
        {
            key: 'destination_branch',
            label: 'To',
            sortable: true,
            exportValue: (row) => row.destination_branch?.name || 'N/A',
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.destination_branch?.name || 'N/A'}</span>
            ),
        },
        {
            key: 'dispatch_date',
            label: t('Dispatch Date'),
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.dispatch_date)}</span>,
            exportValue: (row) => formatDate(row.dispatch_date),
        },
        {
            key: 'total_quantity',
            label: t('Total Qty'),
            sortable: true,
            className: 'text-right',
            exportValue: (row) => toFixed(row.total_quantity),
            render: (row) => <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{toFixed(row.total_quantity)}</span>,
        },
        {
            key: 'total_value',
            label: t('Total Value'),
            sortable: true,
            className: 'text-right',
            exportValue: (row) => toFixed(row.total_value),
            render: (row) => <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(row.total_value, currencyCode)}</span>,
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
    ], [formatCurrency, toFixed, currencyCode, companyName, formatDate]);

    const totals = useMemo(() => ({
        total_quantity: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{toFixed(rows.reduce((s, r) => s + parseFloat(r.total_quantity || 0), 0))}</span>,
        total_value: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.total_value || 0), 0), currencyCode)}</span>,
    }), [formatCurrency, toFixed, currencyCode]);

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            show: () => canView,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: (row) => canEdit && row.status === 'DRAFT',
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Print Waybill'),
            icon: Printer,
            show: () => canPrint,
            onClick: (row) => printPdf(`api/stock-transfers/${row.id}/pdf`),
        },
        {
            label: t('Receive Stock'),
            icon: PackageCheck,
            variant: 'indigo',
            show: (row) => canReceive && row.status === 'IN_TRANSIT',
            onClick: (row) => handleOpenReceive(row),
        },
        {
            label: t('Cancel'),
            icon: XCircle,
            danger: true,
            show: (row) => canCancel && (row.status === 'DRAFT' || row.status === 'IN_TRANSIT'),
            onClick: (row) => setCancelTransfer(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => canDelete && row.status === 'DRAFT',
            onClick: (row) => setItemToDelete(row),
        },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                        <ArrowLeftRight className="w-5 h-5 text-indigo-500" />
                        {t('Stock Transfers')}
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Transfer physical inventory between company branches and locations.')}</p>
                </div>
                {canCreate && (
                    <button
                        onClick={() => onAdd?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        {t('New Transfer')}
                    </button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                title={t('All Stock Transfers')}
                columns={columns}
                searchPlaceholder={t('Search transfer # or branch...')}
                permissions={permissions}
                filters={tableFilters}
                rowActions={rowActions}
                totals={totals}
                emptyMessage={t('No stock transfers found. Click \'New Transfer\' to create one.')}
                actions={dataTableActions}
            />

            {itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete Stock Transfer')}
                    message={t('Are you sure you want to delete draft transfer "{no}"? This action cannot be undone.', { no: itemToDelete.transfer_number })}
                    onConfirm={handleDelete}
                    onCancel={() => setItemToDelete(null)}
                />
            )}

            <Modal
                isOpen={!!cancelTransfer}
                onClose={() => setCancelTransfer(null)}
                title={t('Cancel Transfer — {no}', { no: cancelTransfer?.transfer_number || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setCancelTransfer(null)}>{t('Close')}</Button>
                        <Button variant="danger" onClick={handleCancel} disabled={cancelling}>
                            {cancelling ? t('Cancelling...') : t('Cancel Transfer')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>{t('Cancelling this transfer will:')}</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            {cancelTransfer?.status === 'IN_TRANSIT' && (
                                <li><strong>{t('Reverse all source stock deductions')}</strong> {t('and restore inventory at the source branch')}</li>
                            )}
                            <li>{t('Mark this transfer as {status}', { status: t('CANCELLED') })}</li>
                            <li>{t('The transfer will remain in records for audit purposes')}</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            {t('This action cannot be undone.')}
                        </p>
                    </div>
                </div>
            </Modal>

            <Modal
                isOpen={!!receiveTransfer}
                onClose={() => setReceiveTransfer(null)}
                title={t('Receive Stock — {no}', { no: receiveTransfer?.transfer_number || '' })}
                size="lg"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setReceiveTransfer(null)}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={handleReceive} disabled={receiving}>
                            {receiving ? t('Receiving...') : t('Confirm Receipt')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300 mb-3">
                        {t('Verify the received quantities for each item. You may adjust quantities if there was transit damage or shortfall.')}
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Batch')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Transferred')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Received')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {receiveTransfer?.items?.map((item) => (
                                    <tr key={item.id}>
                                        <td className="px-3 py-2.5">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || 'N/A'}</span>
                                                {item.product?.sku && (
                                                    <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: item.product.sku })}</span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300 text-xs">
                                            {item.batch_number || t('N/A')}
                                        </td>
                                        <td className="px-3 py-2.5 text-right text-slate-600 dark:text-slate-300">
                                            {toFixed(item.quantity_transferred)}
                                        </td>
                                        <td className="px-3 py-2.5 text-right">
                                            <input
                                                type="number"
                                                min="0"
                                                max={parseFloat(item.quantity_transferred)}
                                                step="1"
                                                value={receiveData[item.id] ?? ''}
                                                onKeyDown={blockNonIntegerKeys}
                                                onChange={(e) => setReceiveData((prev) => ({ ...prev, [item.id]: sanitizeInteger(e.target.value) }))}
                                                className="w-24 px-2 py-1 text-right rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
