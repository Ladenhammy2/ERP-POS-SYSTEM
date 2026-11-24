import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, useCompanySettings, useDateFormatter, useCurrencyFormatter, Button, FormSection, Modal, DeleteConfirmation, useLiveRefresh,
} from '../../../components/shared';
import {
    ArrowLeft, Printer, Pencil, Rocket, XCircle, Trash2, Hash, Calendar, GitBranch, Package,
    ArrowUpCircle, ArrowDownCircle, FileText,
} from 'lucide-react';

const STATUS_META = {
    draft: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    posted: { label: t('Posted'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    cancelled: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const REASON_LABELS = {
    DAMAGED: 'Damaged',
    EXPIRED: 'Expired',
    FOUND: 'Found Stock',
    SHRINKAGE: 'Shrinkage/Theft',
    INTERNAL_USE: 'Internal Use',
    CORRECTION: 'Data Entry Correction',
};

export default function ViewStockAdjustmentPage({ adjustmentId, onCancel, onEdit, permissions = [] }) {
    const [adjustment, setAdjustment] = useState(null);
    const [loading, setLoading] = useState(true);
    const [posting, setPosting] = useState(false);
    const [cancelModalOpen, setCancelModalOpen] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [deleteModalOpen, setDeleteModalOpen] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const toast = useToast();
    const t = useT();
    const { company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { formatAmount } = useCurrencyFormatter();
    const companyName = company?.name || t('Main Company');

    const canEdit = permissions.includes('stock_adjustment.edit');
    const canDelete = permissions.includes('stock_adjustment.delete');
    const canPost = permissions.includes('stock_adjustment.post');
    const canCancel = permissions.includes('stock_adjustment.cancel');
    const canPrint = permissions.includes('stock_adjustment.print');

    const fetchAdjustment = useCallback(async ({ silent = false } = {}) => {
        if (!adjustmentId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/stock-adjustments/${adjustmentId}`);
            setAdjustment(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load stock adjustment'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [adjustmentId, toast]);

    useEffect(() => {
        fetchAdjustment();
    }, [fetchAdjustment]);
    useLiveRefresh(() => fetchAdjustment({ silent: true }));

    const printPdf = (url) => {
        return printUrl(url, 'Stock Adjustment');
    };

    const handlePrint = () => printPdf(`api/stock-adjustments/${adjustmentId}/pdf`);

    const handlePost = async () => {
        setPosting(true);
        try {
            await axios.post(`api/stock-adjustments/${adjustmentId}/post`);
            toast.success(t('Stock adjustment posted successfully'));
            fetchAdjustment();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to post stock adjustment'));
        } finally {
            setPosting(false);
        }
    };

    const handleCancel = async () => {
        setCancelling(true);
        try {
            await axios.post(`api/stock-adjustments/${adjustmentId}/cancel`);
            toast.success(t('Stock adjustment cancelled'));
            setCancelModalOpen(false);
            fetchAdjustment();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel stock adjustment'));
        } finally {
            setCancelling(false);
        }
    };

    const handleDelete = async () => {
        setDeleting(true);
        try {
            await axios.delete(`api/stock-adjustments/${adjustmentId}`);
            toast.success(adjustment.status === 'posted'
                ? t('Stock adjustment deleted. Stock reversed.')
                : t('Stock adjustment deleted successfully'));
            setDeleteModalOpen(false);
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete stock adjustment'));
            setDeleteModalOpen(false);
        } finally {
            setDeleting(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading stock adjustment...')}</div>
            </div>
        );
    }

    if (!adjustment) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Stock adjustment not found.')}</div>
            </div>
        );
    }

    const statusMeta = STATUS_META[adjustment.status] || STATUS_META.draft;
    const items = adjustment.items || [];
    const netQty = parseFloat(adjustment.net_quantity || 0);
    const locationName = adjustment.branch?.name || companyName;

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-4">
                    <button
                        onClick={onCancel}
                        className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500"
                    >
                        <ArrowLeft className="w-5 h-5" />
                    </button>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                            <Hash className="w-5 h-5 text-indigo-500" />
                            {adjustment.reference_no}
                        </h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-0.5">{t('Stock adjustment details')}</p>
                    </div>
                </div>
                <div className="flex items-center gap-3 flex-wrap">
                    <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                        {t(statusMeta.label)}
                    </span>
                    {canPrint && (
                        <Button onClick={handlePrint} variant="secondary">
                            <Printer className="w-4 h-4 mr-1.5" />
                            {t('Print')}
                        </Button>
                    )}
                    {adjustment.status !== 'cancelled' && onEdit && canEdit && (
                        <Button onClick={() => onEdit?.(adjustment)} variant="secondary">
                            <Pencil className="w-4 h-4 mr-1.5" />
                            {t('Edit')}
                        </Button>
                    )}
                    {adjustment.status === 'draft' && canPost && (
                        <Button onClick={handlePost} variant="primary" disabled={posting}>
                            <Rocket className="w-4 h-4 mr-1.5" />
                            {posting ? t('Posting...') : t('Post Adjustment')}
                        </Button>
                    )}
                    {adjustment.status === 'draft' && canCancel && (
                        <Button onClick={() => setCancelModalOpen(true)} variant="danger">
                            <XCircle className="w-4 h-4 mr-1.5" />
                            {t('Cancel Adjustment')}
                        </Button>
                    )}
                    {adjustment.status !== 'cancelled' && canDelete && (
                        <Button onClick={() => setDeleteModalOpen(true)} variant="danger">
                            <Trash2 className="w-4 h-4 mr-1.5" />
                            {t('Delete')}
                        </Button>
                    )}
                </div>
            </div>

            {/* Adjustment Info — 2 FormSection cards */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <FormSection title={t('Adjustment Details')} columns={1}>
                    <div className="space-y-2.5 mt-1">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                                <Hash className="w-3.5 h-3.5" /> {t('Reference #')}
                            </span>
                            <span className="text-sm font-mono font-medium text-slate-700 dark:text-slate-200">{adjustment.reference_no}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                                <Calendar className="w-3.5 h-3.5" /> {t('Adjustment Date')}
                            </span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{formatDate(adjustment.adjustment_date)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                                <GitBranch className="w-3.5 h-3.5" /> {t('Branch / Location')}
                            </span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{locationName}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Created By')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{adjustment.creator?.name || t('System')}</span>
                        </div>
                    </div>
                </FormSection>

                <FormSection title={t('Summary')} columns={1}>
                    <div className="space-y-2.5 mt-1">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Line Items')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{adjustment.total_items}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Status')}</span>
                            <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                                {t(statusMeta.label)}
                            </span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Stock Adjustment')}</span>
                            <span className={`text-sm font-medium ${netQty < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                {netQty >= 0 ? '+' : ''}{formatAmount(netQty)} units
                            </span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Value Added')}</span>
                            <span className="text-sm font-medium text-green-600 dark:text-green-400">+{formatAmount(adjustment.value_added || 0)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Value Written Off')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatAmount(adjustment.value_written_off || 0)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Net Adjustment Value')}</span>
                            <span className={`text-lg font-bold ${(adjustment.net_value || 0) < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                {(adjustment.net_value || 0) >= 0 ? '+' : ''}{formatAmount(adjustment.net_value || 0)}
                            </span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Line Items */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-800">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 flex items-center gap-2">
                        <Package className="w-4 h-4 text-indigo-500" />
                        Adjustment Items ({items.length})
                    </h3>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">#</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Batch #')}</th>
                                <th className="px-4 py-2.5 text-center font-medium text-slate-500 dark:text-slate-400">{t('Direction')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Current')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Adj Qty')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('New Qty')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Cost')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Value')}</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Reason')}</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Notes')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {items.map((item, idx) => {
                                const isAdd = item.direction === 'ADD';
                                return (
                                    <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-4 py-3 text-slate-400 text-xs">{idx + 1}</td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || 'N/A'}</span>
                                                {item.product?.sku && (
                                                    <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: item.product.sku })}</span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-slate-600 dark:text-slate-300 text-xs">{item.batch?.batch_number || 'N/A'}</td>
                                        <td className="px-4 py-3 text-center">
                                            <span className={`inline-flex items-center gap-1 text-xs font-medium ${isAdd ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                                {isAdd ? <ArrowUpCircle className="w-3.5 h-3.5" /> : <ArrowDownCircle className="w-3.5 h-3.5" />}
                                                {isAdd ? t('Add') : t('Sub')}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.current_quantity)}</td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.adjusted_quantity)}</td>
                                        <td className="px-4 py-3 text-right font-medium text-slate-700 dark:text-slate-200">{formatAmount(item.new_quantity)}</td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatAmount(item.unit_cost || 0)}</td>
                                        <td className="px-4 py-3 text-right font-medium text-slate-700 dark:text-slate-200">{formatAmount(item.line_value || 0)}</td>
                                        <td className="px-4 py-3 text-slate-600 dark:text-slate-300">{t(REASON_LABELS[item.reason] || item.reason)}</td>
                                        <td className="px-4 py-3 text-slate-500 dark:text-slate-400 text-xs">{item.notes || '—'}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Audit Notes */}
            {adjustment.notes && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 flex items-center gap-2 mb-3">
                        <FileText className="w-4 h-4 text-indigo-500" />
                        Audit Notes
                    </h3>
                    <p className="text-sm text-slate-600 dark:text-slate-300 whitespace-pre-wrap">{adjustment.notes}</p>
                </div>
            )}

            <Modal
                isOpen={cancelModalOpen}
                onClose={() => setCancelModalOpen(false)}
                title={t('Cancel Adjustment — {no}', { no: adjustment.reference_no })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setCancelModalOpen(false)}>{t('Close')}</Button>
                        <Button variant="danger" onClick={handleCancel} disabled={cancelling}>
                            {cancelling ? t('Cancelling...') : t('Cancel Adjustment')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>{t('Cancelling this draft adjustment will:')}</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            <li>{t('Mark this adjustment as {status}', { status: t('CANCELLED') })}</li>
                            <li>{t('No stock movements will be created (it was never posted)')}</li>
                            <li>{t('The adjustment will remain in records for audit purposes')}</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            {t('This action cannot be undone.')}
                        </p>
                    </div>
                </div>
            </Modal>

            {deleteModalOpen && (
                <DeleteConfirmation
                    isOpen={deleteModalOpen}
                    title={t('Delete Stock Adjustment')}
                    message={adjustment.status === 'posted'
                        ? t('Are you sure you want to delete posted adjustment "{no}"? All stock changes will be reversed and stock movements removed. This action cannot be undone.', { no: adjustment.reference_no })
                        : t('Are you sure you want to delete draft adjustment "{no}"? This action cannot be undone.', { no: adjustment.reference_no })}
                    onConfirm={handleDelete}
                    onCancel={() => setDeleteModalOpen(false)}
                />
            )}
        </div>
    );
}
