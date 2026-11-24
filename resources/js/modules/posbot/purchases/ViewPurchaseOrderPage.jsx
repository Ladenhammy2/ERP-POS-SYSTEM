import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import {
    useToast, useT, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useLiveRefresh,
} from '../../../components/shared';
import {
    Hash, Calendar, Truck, FileText, Package, Calculator, Printer, PackageCheck, GitBranch, CreditCard,
} from 'lucide-react';

const STATUS_META = {
    PENDING: { label: t('Pending'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    ORDERED: { label: t('Ordered'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    PARTIALLY_RECEIVED: { label: t('Partially Received'), cls: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400' },
    FULLY_RECEIVED: { label: t('Fully Received'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

export default function ViewPurchaseOrderPage({ purchaseOrderId, onCancel, onEdit, onReceive, permissions = [], backLabel = 'Back to List' }) {
    const [po, setPo] = useState(null);
    const [payments, setPayments] = useState([]);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';


    const canEditOrders = permissions.includes('purchases.order.edit');
    const canPrintOrders = permissions.includes('purchases.order.print');

    const canReceiveStock = permissions.includes('purchases.receive.create');

    const canEdit = po && canEditOrders && (po.status === 'PENDING' || po.status === 'ORDERED');
    const canReceive = po && canReceiveStock && (po.status === 'ORDERED' || po.status === 'PARTIALLY_RECEIVED');

    const fetchOrder = useCallback(({ silent = false } = {}) => {
        if (!purchaseOrderId) return;
        if (!silent) setLoading(true);
        Promise.all([
            axios.get(`api/purchase-orders/${purchaseOrderId}`),
            axios.get(`api/purchase-orders/${purchaseOrderId}/payments`),
        ])
            .then(([poRes, payRes]) => {
                setPo(poRes.data.data);
                setPayments(payRes.data.data || []);
            })
            .catch(() => { if (!silent) toast.error(t('Failed to load purchase order')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [purchaseOrderId, toast]);

    useEffect(() => { fetchOrder(); }, [fetchOrder]);
    useLiveRefresh(() => fetchOrder({ silent: true }));

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading purchase order...')}</div>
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
            title={t('Purchase Order — {no}', { no: po.po_number })}
            description={t('View purchase order details and line items')}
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
                    <span className="text-xs text-slate-400">{t('Payment:')}</span>
                    {(() => {
                        const pmeta = PAYMENT_STATUS_META[po.payment_status] || { label: po.payment_status, cls: 'bg-slate-100 text-slate-600' };
                        return (
                            <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${pmeta.cls}`}>
                                {t(pmeta.label)}
                            </span>
                        );
                    })()}
                    <span className="text-xs text-slate-400">•</span>
                    <span className="text-xs text-slate-400">{t('Created by:')} {po.creator?.name || '—'}</span>
                </div>
            </div>

            {/* Line Items Table */}
            <div className="mb-6">
                <FormSection title={t('Line Items')} icon={Package} columns={1}>
                    <div className="overflow-x-auto mt-2">
                        <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-8">#</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Qty')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Cost')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500 dark:text-slate-400">{t('Disc Type')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Disc Val')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Disc ($)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Tax (%)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Tax ($)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Line Total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {po.items?.map((item, idx) => (
                                    <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-3 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                        <td className="px-3 py-2">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || '—'}</span>
                                                <span className="text-xs text-slate-400">{item.product?.sku}</span>
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatAmount(item.ordered_qty)}</td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatCurrency(item.unit_cost, currencyCode)}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-500 dark:text-slate-400">{item.discount_type}</td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatAmount(item.discount_value)}</td>
                                        <td className="px-3 py-2 text-right text-red-600 dark:text-red-400 text-xs">
                                            {Number(item.discount_amount) > 0 ? `-${formatCurrency(item.discount_amount, currencyCode)}` : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{toFixed(item.tax_rate)}%</td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400 text-xs">
                                            {Number(item.tax_amount) > 0 ? formatCurrency(item.tax_amount, currencyCode) : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-right font-bold text-slate-700 dark:text-slate-200">{formatCurrency(item.line_total, currencyCode)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            </div>

            {/* Summary & Notes */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <div className="space-y-6">
                    <FormSection title={t('Notes')} icon={FileText}>
                        <div className="mt-2 text-sm text-slate-600 dark:text-slate-400 bg-slate-50 dark:bg-slate-800 rounded-lg p-3 min-h-[80px]">
                            {po.notes || t('No notes provided.')}
                        </div>
                    </FormSection>

                    {(po.shipping_address || po.shipping_charges > 0 || po.shipping_status) && (
                        <FormSection title={t('Shipping Details')} icon={Truck} columns={2}>
                            <div className="sm:col-span-2">
                                <label className="text-xs text-slate-500">{t('Shipping Address')}</label>
                                <div className="mt-1 text-sm text-slate-700 dark:text-slate-200 bg-slate-50 dark:bg-slate-800 rounded-lg p-2 min-h-[40px]">
                                    {po.shipping_address || '—'}
                                </div>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">{t('Shipping Charges')}</label>
                                <div className="mt-1 text-sm font-medium text-slate-700 dark:text-slate-200">{formatCurrency(po.shipping_charges, currencyCode)}</div>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">{t('Shipping Status')}</label>
                                <div className="mt-1">
                                    {(() => {
                                        const ssMeta = {
                                            PENDING: { label: t('Pending'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
                                            IN_TRANSIT: { label: t('In Transit'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
                                            DELIVERED: { label: t('Delivered'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
                                            CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
                                        };
                                        const m = ssMeta[po.shipping_status] || { label: po.shipping_status, cls: 'bg-slate-100 text-slate-600' };
                                        return <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${m.cls}`}>{t(m.label)}</span>;
                                    })()}
                                </div>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">{t('Delivered To')}</label>
                                <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.delivered_to || '—'}</div>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">{t('Delivery Person')}</label>
                                <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.delivery_person || '—'}</div>
                            </div>
                            <div className="sm:col-span-2">
                                <label className="text-xs text-slate-500">{t('Shipping Document')}</label>
                                <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.shipping_document || '—'}</div>
                            </div>
                        </FormSection>
                    )}
                </div>

                <FormSection title={t('Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(po.gross_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(po.discount_total, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(po.net_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(po.tax_total, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency((parseFloat(po.gross_subtotal) || 0) - (parseFloat(po.discount_total) || 0) + (parseFloat(po.tax_total) || 0), currencyCode)}</span>
                        </div>
                        {parseFloat(po.invoice_discount_amount) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{po.status === 'PARTIALLY_RECEIVED' ? t('Invoice Discount (Full Order)') : t('Invoice Discount')}</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(po.invoice_discount_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(po.order_tax_amount) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{po.status === 'PARTIALLY_RECEIVED' ? t('Order Tax (Full Order)') : t('Order Tax')}</span>
                                <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(po.order_tax_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(po.shipping_charges) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{po.status === 'PARTIALLY_RECEIVED' ? t('Shipping Charges (Full Order)') : t('Shipping Charges')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(po.shipping_charges, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{po.status === 'PARTIALLY_RECEIVED' ? t('Received Grand Total') : t('Grand Total')}</span>
                            {po.status === 'PARTIALLY_RECEIVED' ? (
                                <div className="flex flex-col items-end">
                                    <span className="text-xs text-slate-400 line-through">{formatCurrency(po.grand_total, currencyCode)}</span>
                                    <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(po.received_grand_total, currencyCode)}</span>
                                </div>
                            ) : (
                                <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(po.grand_total, currencyCode)}</span>
                            )}
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Paid')}</span>
                            <span className="text-sm font-medium text-green-600 dark:text-green-400">{formatCurrency(po.total_paid, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{po.status === 'PARTIALLY_RECEIVED' ? t('Received Balance Due') : t('Balance Due')}</span>
                            {po.status === 'PARTIALLY_RECEIVED' ? (
                                <div className="flex flex-col items-end">
                                    <span className="text-xs text-slate-400 line-through">{formatCurrency(po.balance_due, currencyCode)}</span>
                                    <span className="text-lg font-bold text-amber-600 dark:text-amber-400">{formatCurrency(po.received_balance_due, currencyCode)}</span>
                                </div>
                            ) : (
                                <span className="text-lg font-bold text-amber-600 dark:text-amber-400">{formatCurrency(po.balance_due, currencyCode)}</span>
                            )}
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Payment History */}
            {payments.length > 0 && (
                <div className="mt-6">
                    <FormSection title={t('Payment History')} icon={CreditCard}>
                        <div className="overflow-x-auto mt-2">
                            <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                                <thead className="bg-slate-50 dark:bg-slate-800/50">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Payment No')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Date')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Method')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Reference')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('GRN')}</th>
                                        <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Amount')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {payments.map((pay) => (
                                        <tr key={pay.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                            <td className="px-3 py-2 font-medium text-indigo-600 dark:text-indigo-400">{pay.payment_no}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{formatDate(pay.payment_date)}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{t(pay.payment_method.replace('_', ' '))}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{pay.reference_no || '—'}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{pay.goods_received_note?.grn_number || '—'}</td>
                                            <td className="px-3 py-2 text-right font-medium text-green-600 dark:text-green-400">{formatCurrency(pay.amount, currencyCode)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </FormSection>
                </div>
            )}

            {/* Action Buttons */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 mt-6 pt-4 border-t border-slate-200 dark:border-slate-800">
                {canPrintOrders && (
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
                        onClick={onEdit}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        {t('Edit Order')}
                    </button>
                )}
                {canReceive && onReceive && (
                    <button
                        onClick={onReceive}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-green-600 rounded-lg hover:bg-green-700"
                    >
                        <PackageCheck className="w-4 h-4" />
                        {t('Receive Stock')}
                    </button>
                )}
            </div>
        </FormContainer>
    );
}
