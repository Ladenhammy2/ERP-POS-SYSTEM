import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, useCurrencyFormatter, useCompanySettings, useDateFormatter, Button, Modal, FormSection, sanitizeInteger, blockNonIntegerKeys, useLiveRefresh,
} from '../../../components/shared';
import {
    ArrowLeft, Printer, Pencil, MapPin, Calendar, Hash, Package, Truck, PackageCheck,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    IN_TRANSIT: { label: t('In Transit'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    COMPLETED: { label: t('Completed'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RECEIVED: { label: t('Partially Received'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

export default function ViewStockTransferPage({ transferId, onCancel, onEdit, permissions = [] }) {
    const [transfer, setTransfer] = useState(null);
    const [loading, setLoading] = useState(true);
    const [receiveModalOpen, setReceiveModalOpen] = useState(false);
    const [receiveData, setReceiveData] = useState({});
    const [receiving, setReceiving] = useState(false);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const canEdit = permissions.includes('stock_transfer.edit');
    const canReceive = permissions.includes('stock_transfer.receive');
    const canPrint = permissions.includes('stock_transfer.print');

    // Auto/FEFO lines carry per-lot splits — show "B1 × 150 + B2 × 10"
    // (plus any unbatched remainder) instead of just the first lot.
    const batchLabel = (item) => {
        const splits = item.batch_splits || [];
        if (splits.length === 0) return item.batch_number || t('N/A');
        const assigned = splits.reduce((a, s) => a + (parseFloat(s.quantity) || 0), 0);
        const remainder = (parseFloat(item.quantity_transferred) || 0) - assigned;
        const parts = splits.map((s) => `${s.batch_number} × ${toFixed(s.quantity)}`);
        if (remainder > 0.0001) parts.push(t('Unbatched × {qty}', { qty: toFixed(remainder) }));
        return parts.join(' + ');
    };

    const fetchTransfer = useCallback(async ({ silent = false } = {}) => {
        if (!transferId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/stock-transfers/${transferId}`);
            setTransfer(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load transfer'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [transferId, toast]);

    useEffect(() => {
        fetchTransfer();
    }, [fetchTransfer]);
    useLiveRefresh(() => fetchTransfer({ silent: true }));

    const printPdf = (url) => {
        return printUrl(url, 'Stock Transfer');
    };

    const handlePrint = () => printPdf(`api/stock-transfers/${transferId}/pdf`);

    const handleOpenReceive = () => {
        const initial = {};
        transfer?.items?.forEach((item) => {
            initial[item.id] = parseFloat(item.quantity_transferred).toString();
        });
        setReceiveData(initial);
        setReceiveModalOpen(true);
    };

    const handleReceive = async () => {
        setReceiving(true);
        try {
            const items = Object.entries(receiveData).map(([id, qty]) => ({
                id: parseInt(id, 10),
                quantity_received: parseFloat(qty) || 0,
            }));
            const res = await axios.post(`api/stock-transfers/${transferId}/receive`, { items });
            toast.success(res.data.message || t('Transfer received successfully'));
            setReceiveModalOpen(false);
            fetchTransfer();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to receive transfer'));
        } finally {
            setReceiving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading transfer...')}</div>
            </div>
        );
    }

    if (!transfer) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Transfer not found.')}</div>
            </div>
        );
    }

    const statusMeta = STATUS_META[transfer.status] || STATUS_META.DRAFT;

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
                            {transfer.transfer_number}
                        </h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-0.5">{t('Stock transfer waybill details')}</p>
                    </div>
                </div>
                <div className="flex items-center gap-3">
                    <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                        {t(statusMeta.label)}
                    </span>
                    {transfer.status === 'DRAFT' && onEdit && canEdit && (
                        <Button onClick={() => onEdit?.(transfer)} variant="secondary">
                            <Pencil className="w-4 h-4 mr-1.5" />
                            {t('Edit Transfer')}
                        </Button>
                    )}
                    {canPrint && (
                        <Button onClick={handlePrint} variant="secondary">
                            <Printer className="w-4 h-4 mr-1.5" />
                            {t('Print Waybill')}
                        </Button>
                    )}
                    {transfer.status === 'IN_TRANSIT' && canReceive && (
                        <Button onClick={handleOpenReceive} variant="primary">
                            <PackageCheck className="w-4 h-4 mr-1.5" />
                            {t('Receive Stock')}
                        </Button>
                    )}
                </div>
            </div>

            {/* Transfer Info — 3 FormSection cards */}
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <FormSection title={t('From (Source)')} columns={1}>
                    {transfer.source_branch ? (
                        <div className="space-y-1">
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{transfer.source_branch.name}</div>
                            {transfer.source_branch.code && <div className="text-xs text-slate-400">{t('Code:')} {transfer.source_branch.code}</div>}
                            {transfer.source_branch.phone && <div className="text-xs text-slate-400">{transfer.source_branch.phone}</div>}
                            {transfer.source_branch.address && <div className="text-xs text-slate-400">{transfer.source_branch.address}</div>}
                        </div>
                    ) : transfer.source_company ? (
                        <div className="space-y-1">
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{transfer.source_company.name} (Head Office)</div>
                            {transfer.source_company.phone && <div className="text-xs text-slate-400">{transfer.source_company.phone}</div>}
                            {transfer.source_company.address && <div className="text-xs text-slate-400">{transfer.source_company.address}</div>}
                        </div>
                    ) : (
                        <div className="text-sm text-slate-400">{t('N/A')}</div>
                    )}
                </FormSection>

                <FormSection title={t('Transfer Details')} columns={1}>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Dispatch Date:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{formatDate(transfer.dispatch_date)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Carrier:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{transfer.carrier_name || 'N/A'}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Reference #:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{transfer.reference_no || 'N/A'}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Dispatched By:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{transfer.creator?.name || 'System'}</span>
                        </div>
                    </div>
                </FormSection>

                <FormSection title={t('To (Destination)')} columns={1}>
                    {transfer.destination_branch ? (
                        <div className="space-y-1">
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{transfer.destination_branch.name}</div>
                            {transfer.destination_branch.code && <div className="text-xs text-slate-400">{t('Code:')} {transfer.destination_branch.code}</div>}
                            {transfer.destination_branch.phone && <div className="text-xs text-slate-400">{transfer.destination_branch.phone}</div>}
                            {transfer.destination_branch.address && <div className="text-xs text-slate-400">{transfer.destination_branch.address}</div>}
                        </div>
                    ) : transfer.destination_company ? (
                        <div className="space-y-1">
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{transfer.destination_company.name} (Head Office)</div>
                            {transfer.destination_company.phone && <div className="text-xs text-slate-400">{transfer.destination_company.phone}</div>}
                            {transfer.destination_company.address && <div className="text-xs text-slate-400">{transfer.destination_company.address}</div>}
                        </div>
                    ) : (
                        <div className="text-sm text-slate-400">{t('N/A')}</div>
                    )}
                </FormSection>
            </div>

            {/* Line Items */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-800">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 flex items-center gap-2">
                        <Package className="w-4 h-4 text-indigo-500" />
                        Items ({transfer.items?.length || 0})
                    </h3>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">#</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Batch #')}</th>
                                <th className="px-4 py-2.5 text-center font-medium text-slate-500 dark:text-slate-400">{t('Expiry')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Transferred')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Received')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Variance')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Cost')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Total Value')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {transfer.items?.map((item, idx) => {
                                const transferred = parseFloat(item.quantity_transferred);
                                const received = item.quantity_received !== null ? parseFloat(item.quantity_received) : null;
                                const variance = received !== null ? transferred - received : null;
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
                                        <td className="px-4 py-3 text-slate-600 dark:text-slate-300 text-xs">{batchLabel(item)}</td>
                                        <td className="px-4 py-3 text-center text-slate-600 dark:text-slate-300 text-xs">{item.expiry_date ? formatDate(item.expiry_date) : 'N/A'}</td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{toFixed(transferred)}</td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">
                                            {received !== null ? toFixed(received) : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {variance !== null ? (
                                                <span className={variance > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-green-600 dark:text-green-400'}>
                                                    {variance > 0 ? `-${toFixed(variance)}` : toFixed(variance)}
                                                </span>
                                            ) : (
                                                <span className="text-slate-400">—</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatCurrency(item.unit_cost, currencyCode)}</td>
                                        <td className="px-4 py-3 text-right font-medium text-slate-700 dark:text-slate-200">{formatCurrency(item.total_value, currencyCode)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Summary + Receipt Status via FormSection */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <FormSection title={t('Transfer Summary')} columns={1}>
                    <div className="space-y-2.5 mt-1">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Items')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{transfer.total_items}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Quantity')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{toFixed(transfer.total_quantity)} units</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Total Transfer Value')}</span>
                            <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(transfer.total_value, currencyCode)}</span>
                        </div>
                    </div>
                </FormSection>

                <FormSection title={t('Receipt Status')} columns={1}>
                    {transfer.status === 'COMPLETED' || transfer.status === 'PARTIALLY_RECEIVED' ? (
                        <div className="space-y-2.5 mt-1">
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Received Date')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{formatDate(transfer.received_date)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Received By')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{transfer.receiver?.name || t('N/A')}</span>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Receipt Status')}</span>
                                <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                                    {t(statusMeta.label)}
                                </span>
                            </div>
                        </div>
                    ) : transfer.status === 'IN_TRANSIT' ? (
                        <div className="p-4 rounded-lg bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 mt-1">
                            <div className="flex items-center gap-2 text-blue-700 dark:text-blue-400">
                                <Truck className="w-5 h-5" />
                                <span className="text-sm font-medium">{t('Stock In Transit')}</span>
                            </div>
                            <p className="text-xs text-blue-600 dark:text-blue-500 mt-2">
                                {t('This transfer has been dispatched and is awaiting receipt at the destination branch. Click "Receive Stock" to confirm arrival.')}
                            </p>
                        </div>
                    ) : transfer.status === 'DRAFT' ? (
                        <div className="p-4 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 mt-1">
                            <div className="flex items-center gap-2 text-amber-700 dark:text-amber-400">
                                <Calendar className="w-5 h-5" />
                                <span className="text-sm font-medium">{t('Draft Transfer')}</span>
                            </div>
                            <p className="text-xs text-amber-600 dark:text-amber-500 mt-2">
                                {t('This transfer has not been dispatched yet. No stock has been moved. Edit and dispatch to move stock to transit.')}
                            </p>
                        </div>
                    ) : (
                        <div className="p-4 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 mt-1">
                            <div className="flex items-center gap-2 text-red-700 dark:text-red-400">
                                <span className="text-sm font-medium">{t('Transfer Cancelled')}</span>
                            </div>
                            <p className="text-xs text-red-600 dark:text-red-500 mt-2">
                                {t('This transfer was cancelled. No stock movement is active.')}
                            </p>
                        </div>
                    )}
                </FormSection>
            </div>

            {/* Notes */}
            {transfer.notes && (
                <div className="bg-amber-50 dark:bg-amber-900/20 border-l-4 border-amber-400 p-4 rounded-r-lg">
                    <h4 className="text-xs font-semibold text-amber-700 dark:text-amber-500 mb-1">{t('Notes')}</h4>
                    <p className="text-sm text-amber-700 dark:text-amber-400">{transfer.notes}</p>
                </div>
            )}

            {/* Receive Modal */}
            <Modal
                isOpen={receiveModalOpen}
                onClose={() => setReceiveModalOpen(false)}
                title={t('Receive Stock — {no}', { no: transfer.transfer_number })}
                size="lg"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setReceiveModalOpen(false)}>{t('Cancel')}</Button>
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
                                {transfer.items?.map((item) => (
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
                                            {batchLabel(item)}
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
