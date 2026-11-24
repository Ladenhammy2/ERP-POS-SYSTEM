import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import {
    useToast, useT, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useLiveRefresh,
} from '../../../components/shared';
import {
    Hash, Calendar, Truck, FileText, Package, Calculator, Printer,
    Pencil, PackageCheck, GitBranch, CheckCircle2, Clock, Barcode,
} from 'lucide-react';
import { useEnabledModules } from '../../../navigation/enabledModules';
import { navigateTo } from '../../../navigation/navigate';

const STATUS_META = {
    PENDING: { label: t('Pending'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    ORDERED: { label: t('Ordered'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    PARTIALLY_RECEIVED: { label: t('Partially Received'), cls: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400' },
    FULLY_RECEIVED: { label: t('Fully Received'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

export default function ViewCompletedPurchasePage({ purchaseOrderId, onCancel, onReceive, onEdit, permissions = [], backLabel = 'Back to List' }) {
    const [po, setPo] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || t('Main Company');


    const canEditCompleted = permissions.includes('purchases.completed.edit');
    const canPrintCompleted = permissions.includes('purchases.completed.print');

    // Labels module integration — hidden when the module is absent/disabled.
    const enabledModules = useEnabledModules();
    const canPrintLabels = (enabledModules?.includes('Labels') ?? false)
        && (permissions.includes('label.view'));

    const canReceiveStock = permissions.includes('purchases.receive.create');

    const fetchOrder = useCallback(({ silent = false } = {}) => {
        if (!purchaseOrderId) return;
        if (!silent) setLoading(true);
        axios.get(`api/purchase-orders/${purchaseOrderId}`)
            .then((res) => setPo(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load purchase order')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [purchaseOrderId, toast]);

    useEffect(() => { fetchOrder(); }, [fetchOrder]);
    useLiveRefresh(() => fetchOrder({ silent: true }));

    const canReceiveMore = po && canReceiveStock && po.status === 'PARTIALLY_RECEIVED';
    const canEdit = po && canEditCompleted && (po.status === 'PENDING' || po.status === 'ORDERED');

    const receivedTotals = useMemo(() => {
        if (!po?.items) return { gross: 0, discount: 0, net: 0, tax: 0, grand: 0, totalRecvQty: 0 };
        let gross = 0, discount = 0, net = 0, tax = 0, grand = 0, totalRecvQty = 0;
        po.items.forEach((item) => {
            const ordered = parseFloat(item.ordered_qty) || 0;
            const received = parseFloat(item.received_qty) || 0;
            if (ordered <= 0) return;
            const ratio = Math.min(1, received / ordered);
            gross += (parseFloat(item.unit_cost) || 0) * received;
            discount += (parseFloat(item.discount_amount) || 0) * ratio;
            net += (parseFloat(item.net_cost) || 0) * ratio;
            tax += (parseFloat(item.tax_amount) || 0) * ratio;
            grand += (parseFloat(item.line_total) || 0) * ratio;
            totalRecvQty += received;
        });
        return { gross, discount, net, tax, grand, totalRecvQty };
    }, [po]);

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading completed purchase...')}</div>
            </div>
        );
    }

    if (!po) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Purchase order not found.')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={t('Completed Purchase — {no}', { no: po.po_number })}
            description={t('View received purchase order details and GRN history')}
            onBack={onCancel}
            backLabel={t(backLabel)}
        >
            {/* Header Info */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('PO Number')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-indigo-600 dark:text-indigo-400">{po.po_number}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <GitBranch className="w-3 h-3" /> {t('Branch / Location')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{po.branch?.name || `${companyName} (Main)`}</div>
                        {po.branch?.code && <div className="text-xs text-slate-400">{po.branch.code}</div>}
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Truck className="w-3 h-3" /> {t('Supplier')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{po.supplier?.name || '—'}</div>
                        <div className="text-xs text-slate-400">{po.supplier?.code}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Order Date')}
                        </label>
                        <div className="mt-1.5 text-sm text-slate-700 dark:text-slate-200">{formatDate(po.order_date)}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Expected Delivery')}
                        </label>
                        <div className="mt-1.5 text-sm text-slate-700 dark:text-slate-200">{formatDate(po.expected_date) || '—'}</div>
                    </div>
                </div>
                <div className="mt-3 flex items-center gap-3">
                    <span className="text-xs text-slate-400">{t('Status:')}</span>
                    {(() => {
                        const meta = STATUS_META[po.status] || { label: po.status, cls: 'bg-slate-100 text-slate-600' };
                        return (
                            <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                                {t(meta.label)}
                            </span>
                        );
                    })()}
                    <span className="text-xs text-slate-400">•</span>
                    <span className="text-xs text-slate-400">Created by: {po.creator?.name || '—'}</span>
                </div>
            </div>

            {/* Received Items Summary */}
            <div className="mb-6">
                <FormSection title={t('Received Items')} icon={PackageCheck}>
                    <div className="overflow-x-auto mt-2">
                        <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-8">#</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Ordered')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Received')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Remaining')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Cost')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Recv Line Total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {po.items?.map((item, idx) => {
                                    const ordered = parseFloat(item.ordered_qty) || 0;
                                    const received = parseFloat(item.received_qty) || 0;
                                    const remaining = Math.max(0, ordered - received);
                                    const ratio = ordered > 0 ? Math.min(1, received / ordered) : 0;
                                    const recvLineTotal = (parseFloat(item.line_total) || 0) * ratio;
                                    return (
                                        <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                            <td className="px-3 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                            <td className="px-3 py-2">
                                                <div className="flex flex-col">
                                                    <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || '—'}</span>
                                                    <span className="text-xs text-slate-400">{item.product?.sku}</span>
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatAmount(ordered)}</td>
                                            <td className="px-3 py-2 text-right font-medium text-green-600 dark:text-green-400">{formatAmount(received)}</td>
                                            <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">
                                                {remaining > 0 ? (
                                                    <span className="text-amber-600 dark:text-amber-400">{formatAmount(remaining)}</span>
                                                ) : (
                                                    <CheckCircle2 className="w-4 h-4 text-green-500 inline" />
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatCurrency(item.unit_cost, currencyCode)}</td>
                                            <td className="px-3 py-2 text-right font-bold text-green-600 dark:text-green-400">
                                                {received > 0 ? formatCurrency(recvLineTotal, currencyCode) : '—'}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            </div>

            {/* GRN History */}
            {po.grns && po.grns.length > 0 && (
                <div className="mb-6">
                    <FormSection title={t('GRN History')} icon={Clock}>
                        <div className="overflow-x-auto mt-2">
                            <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                                <thead className="bg-slate-50 dark:bg-slate-800/50">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('GRN Number')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Received Date')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Received By')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Invoice #')}</th>
                                        <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Items')}</th>
                                        <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Net Amount')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {po.grns.map((grn) => (
                                        <tr key={grn.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                            <td className="px-3 py-2 font-medium text-indigo-600 dark:text-indigo-400">{grn.grn_number}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{formatDate(grn.received_date)}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{grn.receiver?.name || '—'}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{grn.supplier_invoice_no || '—'}</td>
                                            <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{grn.items?.length || 0}</td>
                                            <td className="px-3 py-2 text-right font-medium text-slate-700 dark:text-slate-200">{formatCurrency(grn.total_net_amount, currencyCode)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </FormSection>
                </div>
            )}

            {/* Summary & Notes */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <FormSection title={t('Notes')} icon={FileText}>
                    <div className="mt-2 text-sm text-slate-600 dark:text-slate-400 bg-slate-50 dark:bg-slate-800 rounded-lg p-3 min-h-[80px]">
                        {po.notes || t('No notes provided.')}
                    </div>
                </FormSection>

                <FormSection title={t('Received Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Received Quantity')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatAmount(receivedTotals.totalRecvQty)} {t('units')}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Received Gross Value')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(receivedTotals.gross, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Received Discounts')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(receivedTotals.discount, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Received Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(receivedTotals.tax, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Received Grand Total')}</span>
                            <span className="text-xl font-bold text-green-600 dark:text-green-400">{formatCurrency(receivedTotals.grand, currencyCode)}</span>
                        </div>
                        {po.status === 'PARTIALLY_RECEIVED' && (
                            <div className="flex items-center justify-between py-2 border-t border-slate-200 dark:border-slate-700">
                                <span className="text-xs text-slate-400">{t('PO Grand Total (Full Order)')}</span>
                                <span className="text-xs text-slate-400 line-through">{formatCurrency(po.grand_total, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(po.invoice_discount_amount) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-xs text-slate-400">{t('Invoice Discount (Full Order)')}</span>
                                <span className="text-xs font-medium text-red-600 dark:text-red-400">-{formatCurrency(po.invoice_discount_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(po.order_tax_amount) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-xs text-slate-400">{t('Order Tax (Full Order)')}</span>
                                <span className="text-xs font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(po.order_tax_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(po.shipping_charges) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-xs text-slate-400">{po.status === 'PARTIALLY_RECEIVED' ? t('Shipping Charges (Full Order)') : t('Shipping Charges')}</span>
                                <span className="text-xs font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(po.shipping_charges, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-xs text-slate-400">{t('Total Paid')}</span>
                            <span className="text-xs font-medium text-green-600 dark:text-green-400">{formatCurrency(po.total_paid, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-xs font-medium text-slate-500 dark:text-slate-400">{po.status === 'PARTIALLY_RECEIVED' ? t('Received Balance Due') : t('Balance Due')}</span>
                            {po.status === 'PARTIALLY_RECEIVED' ? (
                                <div className="flex flex-col items-end">
                                    <span className="text-xs text-slate-400 line-through">{formatCurrency(po.balance_due, currencyCode)}</span>
                                    <span className="text-sm font-bold text-amber-600 dark:text-amber-400">{formatCurrency(po.received_balance_due, currencyCode)}</span>
                                </div>
                            ) : (
                                <span className="text-sm font-bold text-amber-600 dark:text-amber-400">{formatCurrency(po.balance_due, currencyCode)}</span>
                            )}
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Action Buttons */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 mt-6 pt-4 border-t border-slate-200 dark:border-slate-800">
                {canPrintLabels && (
                    <button
                        onClick={() => {
                            sessionStorage.setItem('labels:queue', JSON.stringify({ purchase_id: po.id }));
                            navigateTo('pos.labels');
                        }}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-700"
                    >
                        <Barcode className="w-4 h-4" />
                        {t('Print Labels')}
                    </button>
                )}
                {canPrintCompleted && (
                    <button
                        onClick={() => window.print()}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-700"
                    >
                        <Printer className="w-4 h-4" />
                        {t('Print')}
                    </button>
                )}
                {canEdit && onEdit && (
                    <button
                        onClick={() => onEdit?.(po)}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        <Pencil className="w-4 h-4" />
                        {t('Edit Order')}
                    </button>
                )}
                {canReceiveMore && onReceive && (
                    <button
                        onClick={onReceive}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-green-600 rounded-lg hover:bg-green-700"
                    >
                        <PackageCheck className="w-4 h-4" />
                        {t('Receive More')}
                    </button>
                )}
            </div>
        </FormContainer>
    );
}
