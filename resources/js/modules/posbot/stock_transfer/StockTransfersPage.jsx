import React, { useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, DeleteConfirmation, Modal, Button, DateRangePicker, sanitizeInteger, blockNonIntegerKeys,
    ADDED_BY_FILTER, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import {
    Plus, Eye, Pencil, Printer, Trash2, ArrowLeftRight, PackageCheck, XCircle,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: 'Draft', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    IN_TRANSIT: { label: 'In Transit', cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    COMPLETED: { label: 'Completed', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RECEIVED: { label: 'Partial', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    CANCELLED: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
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
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';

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


    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/stock-transfers/${itemToDelete.id}`);
            toast.success('Stock transfer deleted successfully.');
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete transfer');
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
            toast.success(res.data.message || 'Transfer received successfully');
            setReceiveTransfer(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to receive transfer');
        } finally {
            setReceiving(false);
        }
    };

    const handleCancel = async () => {
        if (!cancelTransfer) return;
        setCancelling(true);
        try {
            const res = await axios.post(`api/stock-transfers/${cancelTransfer.id}/cancel`);
            toast.success(res.data.message || 'Transfer cancelled');
            setCancelTransfer(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel transfer');
        } finally {
            setCancelling(false);
        }
    };

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: 'Status',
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
            label: 'Transfer #',
            sortable: true,
            render: (row) => <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.transfer_number}</span>,
        },
        {
            key: 'branch',
            label: 'Branch',
            sortable: false,
            hideOnMobile: true,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.branch?.name || companyName}</span>
            ),
        },
        {
            key: 'source_branch',
            label: 'From',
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
            label: 'Dispatch Date',
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.dispatch_date)}</span>,
            exportValue: (row) => formatDate(row.dispatch_date),
        },
        {
            key: 'total_quantity',
            label: 'Total Qty',
            sortable: true,
            className: 'text-right',
            exportValue: (row) => toFixed(row.total_quantity),
            render: (row) => <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{toFixed(row.total_quantity)}</span>,
        },
        {
            key: 'total_value',
            label: 'Total Value',
            sortable: true,
            className: 'text-right',
            exportValue: (row) => toFixed(row.total_value),
            render: (row) => <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(row.total_value, currencyCode)}</span>,
        },
        {
            key: 'status',
            label: 'Status',
            sortable: true,
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.DRAFT;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {meta.label}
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
            label: 'View',
            icon: Eye,
            show: () => canView,
            onClick: (row) => onView?.(row),
        },
        {
            label: 'Edit',
            icon: Pencil,
            variant: 'indigo',
            show: (row) => canEdit && row.status === 'DRAFT',
            onClick: (row) => onEdit?.(row),
        },
        {
            label: 'Print Waybill',
            icon: Printer,
            show: () => canPrint,
            onClick: (row) => printPdf(`api/stock-transfers/${row.id}/pdf`),
        },
        {
            label: 'Receive Stock',
            icon: PackageCheck,
            variant: 'indigo',
            show: (row) => canReceive && row.status === 'IN_TRANSIT',
            onClick: (row) => handleOpenReceive(row),
        },
        {
            label: 'Cancel',
            icon: XCircle,
            danger: true,
            show: (row) => canCancel && (row.status === 'DRAFT' || row.status === 'IN_TRANSIT'),
            onClick: (row) => setCancelTransfer(row),
        },
        {
            label: 'Delete',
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
                        Stock Transfers
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Transfer physical inventory between company branches and locations.</p>
                </div>
                {canCreate && (
                    <button
                        onClick={() => onAdd?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        New Transfer
                    </button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                title="All Stock Transfers"
                columns={columns}
                searchPlaceholder="Search transfer # or branch..."
                permissions={permissions}
                filters={tableFilters}
                rowActions={rowActions}
                totals={totals}
                emptyMessage="No stock transfers found. Click 'New Transfer' to create one."
                actions={dataTableActions}
            />

            {itemToDelete && (
                <DeleteConfirmation
                    title="Delete Stock Transfer"
                    message={`Are you sure you want to delete draft transfer "${itemToDelete.transfer_number}"? This action cannot be undone.`}
                    onConfirm={handleDelete}
                    onCancel={() => setItemToDelete(null)}
                />
            )}

            <Modal
                isOpen={!!cancelTransfer}
                onClose={() => setCancelTransfer(null)}
                title={`Cancel Transfer — ${cancelTransfer?.transfer_number || ''}`}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setCancelTransfer(null)}>Close</Button>
                        <Button variant="danger" onClick={handleCancel} disabled={cancelling}>
                            {cancelling ? 'Cancelling...' : 'Cancel Transfer'}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>Cancelling this transfer will:</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            {cancelTransfer?.status === 'IN_TRANSIT' && (
                                <li><strong>Reverse all source stock deductions</strong> and restore inventory at the source branch</li>
                            )}
                            <li>Mark this transfer as <strong>CANCELLED</strong></li>
                            <li>The transfer will remain in records for audit purposes</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            This action cannot be undone.
                        </p>
                    </div>
                </div>
            </Modal>

            <Modal
                isOpen={!!receiveTransfer}
                onClose={() => setReceiveTransfer(null)}
                title={`Receive Stock — ${receiveTransfer?.transfer_number || ''}`}
                size="lg"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setReceiveTransfer(null)}>Cancel</Button>
                        <Button variant="primary" onClick={handleReceive} disabled={receiving}>
                            {receiving ? 'Receiving...' : 'Confirm Receipt'}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300 mb-3">
                        Verify the received quantities for each item. You may adjust quantities if there was transit damage or shortfall.
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">Product</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">Batch</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Transferred</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Received</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {receiveTransfer?.items?.map((item) => (
                                    <tr key={item.id}>
                                        <td className="px-3 py-2.5">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || 'N/A'}</span>
                                                {item.product?.sku && (
                                                    <span className="text-xs text-slate-400">SKU: {item.product.sku}</span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300 text-xs">
                                            {item.batch_number || 'N/A'}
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
