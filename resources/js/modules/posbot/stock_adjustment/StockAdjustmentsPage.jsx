import React, { useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, DataTable, useCompanySettings, useDateFormatter, useCurrencyFormatter,
    DeleteConfirmation, Modal, Button, DateRangePicker, ADDED_BY_FILTER, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import {
    Plus, Eye, Pencil, Trash2, SlidersHorizontal, ArrowUpCircle, ArrowDownCircle,
    Printer, Rocket, XCircle,
} from 'lucide-react';

const STATUS_META = {
    draft: { label: 'Draft', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    posted: { label: 'Posted', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    cancelled: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

const REASON_LABELS = {
    DAMAGED: 'Damaged',
    EXPIRED: 'Expired',
    FOUND: 'Found Stock',
    SHRINKAGE: 'Shrinkage/Theft',
    INTERNAL_USE: 'Internal Use',
    CORRECTION: 'Data Entry Correction',
};

export default function StockAdjustmentsPage({ onAdd, onEdit, onView, permissions = [] }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const [viewAdjustment, setViewAdjustment] = useState(null);
    const [postItem, setPostItem] = useState(null);
    const [posting, setPosting] = useState(false);
    const [cancelItem, setCancelItem] = useState(null);
    const [cancelling, setCancelling] = useState(false);
    const toast = useToast();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { formatAmount } = useCurrencyFormatter();
    const companyName = company?.name || 'Main Company';

    const canView = permissions.includes('stock_adjustment.view');
    const canCreate = permissions.includes('stock_adjustment.create');
    const canEdit = permissions.includes('stock_adjustment.edit');
    const canDelete = permissions.includes('stock_adjustment.delete');
    const canPost = permissions.includes('stock_adjustment.post');
    const canCancel = permissions.includes('stock_adjustment.cancel');
    const canPrint = permissions.includes('stock_adjustment.print');

    const baseParams = useMemo(() => ({
        ...(dateRange.start ? { date_from: dateRange.start } : {}),
        ...(dateRange.end ? { date_to: dateRange.end } : {}),
    }), [dateRange]);

    const table = useServerTable('api/stock-adjustments', {
        baseParams,
        defaultSort: 'created_at',
        defaultDir: 'desc',
        exportFilename: 'stock_adjustments',
    });


    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/stock-adjustments/${itemToDelete.id}`);
            toast.success('Stock adjustment draft deleted successfully');
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete stock adjustment');
            setItemToDelete(null);
        }
    };

    const handleOpenView = useCallback(async (adjustment) => {
        setViewAdjustment(adjustment);
        // Fetch full detail (with batch + product) for a richer view.
        try {
            const res = await axios.get(`api/stock-adjustments/${adjustment.id}`);
            setViewAdjustment(res.data.data);
        } catch {
            // Fall back to the list row (already has items.product).
        }
    }, []);

    const printPdf = useCallback((url) => {
        return printUrl(url, 'Stock Adjustment');
    }, []);

    const handlePost = async () => {
        if (!postItem) return;
        setPosting(true);
        try {
            await axios.post(`api/stock-adjustments/${postItem.id}/post`);
            toast.success('Stock adjustment posted successfully');
            setPostItem(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to post stock adjustment');
            setPostItem(null);
        } finally {
            setPosting(false);
        }
    };

    const handleCancel = async () => {
        if (!cancelItem) return;
        setCancelling(true);
        try {
            await axios.post(`api/stock-adjustments/${cancelItem.id}/cancel`);
            toast.success('Stock adjustment cancelled successfully');
            setCancelItem(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel stock adjustment');
            setCancelItem(null);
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
            key: 'reference_no',
            label: 'Reference #',
            sortable: true,
            render: (row) => <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.reference_no}</span>,
            exportValue: (row) => row.reference_no,
        },
        {
            key: 'adjustment_date',
            label: 'Adjustment Date',
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.adjustment_date)}</span>,
            exportValue: (row) => formatDate(row.adjustment_date),
        },
        {
            key: 'branch',
            label: 'Branch / Location',
            sortable: true,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.branch?.name || companyName}</span>
            ),
        },
        {
            key: 'total_items',
            label: 'Items',
            sortable: true,
            className: 'text-right',
            exportValue: (row) => row.total_items,
            render: (row) => <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{row.total_items}</span>,
        },
        {
            key: 'net_quantity',
            label: 'Net Qty',
            sortable: true,
            className: 'text-right',
            exportValue: (row) => parseFloat(row.net_quantity || 0),
            render: (row) => {
                const net = parseFloat(row.net_quantity || 0);
                return (
                    <span className={`text-sm font-medium whitespace-nowrap ${net < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                        {net >= 0 ? '+' : ''}{formatAmount(net)}
                    </span>
                );
            },
        },
        {
            key: 'total_value',
            label: 'Adj. Value',
            className: 'text-right',
            exportValue: (row) => parseFloat(row.total_value || 0),
            render: (row) => {
                const net = parseFloat(row.net_value || 0);
                return (
                    <span className={`text-sm font-medium whitespace-nowrap ${net < 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-700 dark:text-slate-200'}`}>
                        {formatAmount(row.total_value || 0)}
                    </span>
                );
            },
        },
        {
            key: 'created_by',
            label: 'Created By',
            sortable: true,
            exportValue: (row) => row.creator?.name || '—',
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{row.creator?.name || '—'}</span>,
        },
        {
            key: 'status',
            label: 'Status',
            sortable: true,
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.draft;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {meta.label}
                    </span>
                );
            },
        },
    ], [formatDate, companyName, formatAmount]);

    const totals = useMemo(() => ({
        total_items: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{rows.reduce((s, r) => s + (parseInt(r.total_items, 10) || 0), 0)}</span>,
        net_quantity: (rows) => {
            const net = rows.reduce((s, r) => s + parseFloat(r.net_quantity || 0), 0);
            return (
                <span className={`font-bold ${net < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                    {net >= 0 ? '+' : ''}{formatAmount(net)}
                </span>
            );
        },
        total_value: (rows) => {
            const total = rows.reduce((s, r) => s + parseFloat(r.total_value || 0), 0);
            return <span className="font-bold text-slate-700 dark:text-slate-200">{formatAmount(total)}</span>;
        },
    }), [formatAmount]);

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
            show: (row) => canEdit && row.status !== 'cancelled',
            onClick: (row) => onEdit?.(row),
        },
        {
            label: 'Post Adjustment',
            icon: Rocket,
            variant: 'indigo',
            show: (row) => canPost && row.status === 'draft',
            onClick: (row) => setPostItem(row),
        },
        {
            label: 'Print',
            icon: Printer,
            show: () => canPrint,
            onClick: (row) => printPdf(`api/stock-adjustments/${row.id}/pdf`),
        },
        {
            label: 'Cancel',
            icon: XCircle,
            danger: true,
            show: (row) => canCancel && row.status === 'draft',
            onClick: (row) => setCancelItem(row),
        },
        {
            label: 'Delete',
            icon: Trash2,
            danger: true,
            show: (row) => canDelete && row.status !== 'cancelled',
            onClick: (row) => setItemToDelete(row),
        },
    ];

    const viewItems = viewAdjustment?.items || [];
    const viewNet = parseFloat(viewAdjustment?.net_quantity || 0);
    const viewNetValue = parseFloat(viewAdjustment?.net_value || 0);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                        <SlidersHorizontal className="w-5 h-5 text-indigo-500" />
                        Stock Adjustments
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Record inventory quantity corrections and physical stock reconciliations.</p>
                </div>
                {canCreate && (
                    <button
                        onClick={() => onAdd?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        Add Adjustment
                    </button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                title="All Stock Adjustments"
                columns={columns}
                searchPlaceholder="Search reference # or branch..."
                permissions={permissions}
                filters={tableFilters}
                rowActions={rowActions}
                totals={totals}
                emptyMessage="No stock adjustments found. Click 'Add Adjustment' to create one."
                actions={dataTableActions}
            />

            {itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title="Delete Stock Adjustment"
                    message={itemToDelete.status === 'posted'
                        ? `Are you sure you want to delete posted adjustment "${itemToDelete.reference_no}"? All stock changes will be reversed and stock movements removed. This action cannot be undone.`
                        : `Are you sure you want to delete draft adjustment "${itemToDelete.reference_no}"? This action cannot be undone.`}
                    onConfirm={handleDelete}
                    onCancel={() => setItemToDelete(null)}
                />
            )}

            <Modal
                isOpen={!!viewAdjustment}
                onClose={() => setViewAdjustment(null)}
                title={`Stock Adjustment — ${viewAdjustment?.reference_no || ''}`}
                size="lg"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setViewAdjustment(null)}>Close</Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
                        <div>
                            <div className="text-xs text-slate-400">Date</div>
                            <div className="font-medium text-slate-700 dark:text-slate-200">{formatDate(viewAdjustment?.adjustment_date)}</div>
                        </div>
                        <div>
                            <div className="text-xs text-slate-400">Branch</div>
                            <div className="font-medium text-slate-700 dark:text-slate-200">{viewAdjustment?.branch?.name || companyName}</div>
                        </div>
                        <div>
                            <div className="text-xs text-slate-400">Status</div>
                            <div>
                                {(() => {
                                    const meta = STATUS_META[viewAdjustment?.status] || STATUS_META.draft;
                                    return (
                                        <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                                            {meta.label}
                                        </span>
                                    );
                                })()}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-slate-400">Created By</div>
                            <div className="font-medium text-slate-700 dark:text-slate-200">{viewAdjustment?.creator?.name || '—'}</div>
                        </div>
                    </div>

                    {viewAdjustment?.notes && (
                        <div className="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-100 dark:border-slate-800">
                            <div className="text-xs text-slate-400 mb-1">Notes</div>
                            <div className="text-sm text-slate-600 dark:text-slate-300 whitespace-pre-wrap">{viewAdjustment.notes}</div>
                        </div>
                    )}

                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">Product</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Current</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500 dark:text-slate-400">Direction</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Adj Qty</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">New Qty</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Unit Cost</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">Value</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">Reason</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {viewItems.map((item) => {
                                    const isAdd = item.direction === 'ADD';
                                    return (
                                        <tr key={item.id}>
                                            <td className="px-3 py-2.5">
                                                <div className="flex flex-col">
                                                    <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || 'N/A'}</span>
                                                    {item.product?.sku && (
                                                        <span className="text-xs text-slate-400">SKU: {item.product.sku}</span>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.current_quantity)}</td>
                                            <td className="px-3 py-2.5 text-center">
                                                <span className={`inline-flex items-center gap-1 text-xs font-medium ${isAdd ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                                    {isAdd ? <ArrowUpCircle className="w-3.5 h-3.5" /> : <ArrowDownCircle className="w-3.5 h-3.5" />}
                                                    {isAdd ? 'Add' : 'Sub'}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.adjusted_quantity)}</td>
                                            <td className="px-3 py-2.5 text-right font-medium text-slate-700 dark:text-slate-200">{formatAmount(item.new_quantity)}</td>
                                            <td className="px-3 py-2.5 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.unit_cost || 0)}</td>
                                            <td className="px-3 py-2.5 text-right font-medium text-slate-700 dark:text-slate-200">{formatAmount(item.line_value || 0)}</td>
                                            <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">{REASON_LABELS[item.reason] || item.reason}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                            <tfoot>
                                <tr className="border-t border-slate-200 dark:border-slate-700">
                                    <td colSpan={4} className="px-3 py-2.5 text-right text-xs font-medium text-slate-500 dark:text-slate-400">Net Stock Adjustment</td>
                                    <td colSpan={4} className="px-3 py-2.5 text-right">
                                        <span className={`text-sm font-bold ${viewNet < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                            {viewNet >= 0 ? '+' : ''}{formatAmount(viewNet)} units
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colSpan={4} className="px-3 py-2.5 text-right text-xs font-medium text-slate-500 dark:text-slate-400">Net Adjustment Value</td>
                                    <td colSpan={4} className="px-3 py-2.5 text-right">
                                        <span className={`text-sm font-bold ${viewNetValue < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                            {viewNetValue >= 0 ? '+' : ''}{formatAmount(viewNetValue)}
                                        </span>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </Modal>

            {postItem && (
                <Modal
                    isOpen={!!postItem}
                    onClose={() => setPostItem(null)}
                    title={`Post Adjustment — ${postItem.reference_no}`}
                    size="md"
                    footer={
                        <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                            <Button variant="danger_outline" onClick={() => setPostItem(null)}>Cancel</Button>
                            <Button variant="primary" onClick={handlePost} disabled={posting}>
                                {posting ? 'Posting...' : 'Post Adjustment'}
                            </Button>
                        </div>
                    }
                >
                    <div className="space-y-4">
                        <div className="text-sm text-slate-600 dark:text-slate-300">
                            <p>Posting this adjustment will:</p>
                            <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                                <li>Apply all stock quantity changes to inventory immediately</li>
                                <li>Create stock movement records for each item</li>
                                <li>Update batch quantities (create adjustment batches if needed)</li>
                                <li>Mark the adjustment as <strong>POSTED</strong> — it can no longer be edited or deleted</li>
                            </ul>
                        </div>
                        <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                            <p className="text-xs text-amber-700 dark:text-amber-500">
                                This action cannot be undone. Please verify all quantities before posting.
                            </p>
                        </div>
                    </div>
                </Modal>
            )}

            {cancelItem && (
                <Modal
                    isOpen={!!cancelItem}
                    onClose={() => setCancelItem(null)}
                    title={`Cancel Adjustment — ${cancelItem.reference_no}`}
                    size="md"
                    footer={
                        <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                            <Button variant="danger_outline" onClick={() => setCancelItem(null)}>Close</Button>
                            <Button variant="danger" onClick={handleCancel} disabled={cancelling}>
                                {cancelling ? 'Cancelling...' : 'Cancel Adjustment'}
                            </Button>
                        </div>
                    }
                >
                    <div className="space-y-4">
                        <div className="text-sm text-slate-600 dark:text-slate-300">
                            <p>Cancelling this draft adjustment will:</p>
                            <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                                <li>Mark this adjustment as <strong>CANCELLED</strong></li>
                                <li>No stock movements will be created (it was never posted)</li>
                                <li>The adjustment will remain in records for audit purposes</li>
                            </ul>
                        </div>
                        <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                            <p className="text-xs text-amber-700 dark:text-amber-500">
                                This action cannot be undone.
                            </p>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
