import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, Button, FormContainer, FormSection, ReceiptPrintModal,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useLiveRefresh,
} from '../../../components/shared';
import {
    Hash, Calendar, Users, FileText, Package, Calculator, CreditCard, Truck,
    Printer, Pencil, ArrowLeft, Percent, AlertCircle, User, MapPin, PackageCheck,
    Undo2, Star,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: t('Completed'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RETURNED: { label: t('Part Returned'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    FULLY_RETURNED: { label: t('Fully Returned'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    CONVERTED: { label: t('Converted'), cls: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
    STORE_CREDIT: 'Store Credit',
};

const SHIPPING_STATUS_LABELS = {
    PENDING: 'Pending',
    IN_TRANSIT: 'In Transit',
    DELIVERED: 'Delivered',
    CANCELLED: 'Cancelled',
};

const DISCOUNT_TYPE_LABELS = {
    NONE: 'None',
    FIXED: 'Fixed',
    PERCENTAGE: 'Percentage',
};

function InfoRow({ icon: Icon, label, value }) {
    const t = useT();
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-slate-400 mt-0.5 flex-shrink-0" />
            <div className="flex-1 min-w-0">
                <div className="text-xs text-slate-400 dark:text-slate-500">{t(label)}</div>
                <div className="text-sm text-slate-700 dark:text-slate-300 break-words">{value || <span className="text-slate-400">—</span>}</div>
            </div>
        </div>
    );
}

export default function ViewSalePage({ saleId, onCancel, onEdit, permissions = [], backLabel = 'Back to Sales' }) {
    const [sale, setSale] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const thermalReceipt = settings?.receipt_settings?.mode === 'thermal';
    const receiptPaperWidth = settings?.receipt_settings?.paper_width || 80;
    const [receiptOpen, setReceiptOpen] = useState(false);
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const canEditSales = permissions.includes('sales.edit');
    const canEditCompletedSales = permissions.includes('sales.edit_completed');
    const canPrintSales = permissions.includes('sales.print');

    const fetchSale = useCallback(async ({ silent = false } = {}) => {
        if (!saleId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/sales/${saleId}`);
            setSale(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load sale'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [saleId, toast]);

    useEffect(() => { fetchSale(); }, [fetchSale]);
    useLiveRefresh(() => fetchSale({ silent: true }));

    const printPdf = (url) => {
        return printUrl(url);
    };

    if (loading) {
        return (
            <FormContainer
                title={t('Sale Invoice')}
                description={t('Loading sale details...')}
                onBack={onCancel}
                backLabel={t(backLabel)}
                loading={true}
            />
        );
    }

    if (!sale) {
        return (
            <FormContainer
                title={t('Sale Invoice')}
                description={t('Sale not found.')}
                onBack={onCancel}
                backLabel={t(backLabel)}
            />
        );
    }

    const statusMeta = STATUS_META[sale.status] || STATUS_META.DRAFT;
    const paymentMeta = PAYMENT_STATUS_META[sale.payment_status] || PAYMENT_STATUS_META.UNPAID;
    const customer = sale.customer;
    const branch = sale.branch;

    // Loyalty points ride inside net_subtotal/grand_total but NOT inside
    // discount_total (which is manual + line promos only) — surface them so
    // the totals chain explains where the reduction came from.
    const loyaltyPointsRedeemed = Math.max(0, parseInt(sale.loyalty_points_redeemed, 10) || 0);
    const loyaltyPointsEarned = Math.max(0, parseInt(sale.loyalty_points_earned, 10) || 0);
    const loyaltyDiscount = Math.max(0, parseFloat(sale.loyalty_discount_amount) || 0);
    const hasLoyaltyActivity = loyaltyPointsRedeemed > 0 || loyaltyPointsEarned > 0 || loyaltyDiscount > 0;
    // sale.promotions_discount_amount covers line promos AND order-level
    // allocations; the line-promo slice is already inside discount_total,
    // so the order-level remainder is promotions_total - Σ line promos.
    const orderLevelPromoDiscount = Math.max(0,
        (parseFloat(sale.promotions_discount_amount) || 0)
        - (sale.items || []).reduce((s, it) => s + (parseFloat(it.promotion_discount_amount) || 0), 0));

    return (
        <FormContainer
            title={sale.invoice_no}
            description={
                <span className="flex items-center gap-2 flex-wrap">
                    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${statusMeta.cls}`}>{t(statusMeta.label)}</span>
                    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${paymentMeta.cls}`}>{t(paymentMeta.label)}</span>
                    <span className="text-slate-400">•</span>
                    <span>{t('{n} item(s)', { n: sale.items?.length || 0 })}</span>
                </span>
            }
            onBack={onCancel}
            backLabel={t(backLabel)}
            actions={
                <div className="flex items-center gap-2 flex-wrap">
                    {(sale.status === 'DRAFT' || (sale.status === 'COMPLETED' && canEditCompletedSales)) && canEditSales && onEdit && (
                        <Button onClick={() => onEdit?.(sale)} variant="secondary" icon={Pencil}>{t('Edit Sale')}</Button>
                    )}
                    {canPrintSales && (
                        <>
                            <Button onClick={() => printPdf(`api/sales/${saleId}/delivery-note`)} variant="secondary" icon={Printer}>{t('Delivery Note')}</Button>
                            <Button onClick={() => printPdf(`api/sales/${saleId}/packing-slip`)} variant="secondary" icon={Printer}>{t('Packing Slip')}</Button>
                            {thermalReceipt ? (
                                <>
                                    <Button onClick={() => setReceiptOpen(true)} variant="primary" icon={Printer}>{t('Print Receipt')}</Button>
                                    <Button onClick={() => printPdf(`api/sales/${saleId}/pdf`)} variant="secondary" icon={Printer}>{t('Print Invoice')}</Button>
                                </>
                            ) : (
                                <Button onClick={() => printPdf(`api/sales/${saleId}/pdf`)} variant="primary" icon={Printer}>{t('Print Invoice')}</Button>
                            )}
                        </>
                    )}
                </div>
            }
        >
            <div className="space-y-6">
                {/* Header Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                        <div>
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                <Hash className="w-3 h-3" /> {t('Invoice Number')}
                            </label>
                            <div className="mt-1.5 text-sm font-mono font-medium text-indigo-600 dark:text-indigo-400">{sale.invoice_no}</div>
                        </div>
                        <div>
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                <Users className="w-3 h-3" /> {t('Customer')}
                            </label>
                            <div className="mt-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{customer?.name || t('Walk-in Customer')}</div>
                            {customer?.phone && <div className="text-xs text-slate-400">{customer.phone}</div>}
                        </div>
                        <div>
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                <Calendar className="w-3 h-3" /> {t('Sale Date')}
                            </label>
                            <div className="mt-1.5 text-sm text-slate-700 dark:text-slate-200">{formatDate(sale.sale_date)}</div>
                        </div>
                        <div>
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                <Percent className="w-3 h-3" /> {t('Price Type')}
                            </label>
                            <div className="mt-1.5">
                                <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${(sale.price_type || 'retail') === 'wholesale' ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' : 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400'}`}>
                                    {t((sale.price_type || 'retail') === 'wholesale' ? 'Wholesale' : 'Retail')}
                                </span>
                            </div>
                        </div>
                        <div>
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                <Package className="w-3 h-3" /> {t('Items')}
                            </label>
                            <div className="mt-1.5 text-sm text-slate-700 dark:text-slate-200">{t('{n} item(s)', { n: sale.items?.length || 0 })}</div>
                        </div>
                    </div>
                </div>

                {/* Line Items */}
                <FormSection title={t('Line Items')} icon={Package} columns={1}>
                    <div className="overflow-x-auto mt-2">
                        <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-8">#</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 dark:text-slate-400">{t('Batch')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Qty')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Price')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500 dark:text-slate-400">{t('Disc Type')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Disc Val')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Disc ($)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Tax (%)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Tax ($)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500 dark:text-slate-400">{t('Line Total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {sale.items?.map((item, idx) => (
                                    <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-3 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                        <td className="px-3 py-2">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || '—'}</span>
                                                {item.product?.sku && <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: item.product.sku })}</span>}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-xs text-slate-500 dark:text-slate-400">
                                            {Array.isArray(item.batch_splits) && item.batch_splits.length > 1 ? (
                                                // Multi-batch line — the lots that actually supplied it.
                                                <div className="flex flex-col gap-0.5" title={t('Split across batches (FEFO)')}>
                                                    {item.batch_splits.map((s) => (
                                                        <span key={s.batch_id}>
                                                            {s.batch_number || t('Batch {id}', { id: s.batch_id })}
                                                            <span className="text-slate-400"> ×{formatAmount(s.quantity)}</span>
                                                        </span>
                                                    ))}
                                                </div>
                                            ) : (
                                                item.batch ? item.batch.batch_number : '—'
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">
                                            <div className="flex items-center justify-end gap-1">
                                                {formatAmount(item.quantity)}
                                                {Number(item.returned_qty) > 0 && (
                                                    <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300" title={t('{qty} returned', { qty: formatAmount(item.returned_qty) })}>
                                                        <Undo2 className="w-3 h-3" />{formatAmount(item.returned_qty)}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatCurrency(item.unit_price, currencyCode)}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-500 dark:text-slate-400">{t(DISCOUNT_TYPE_LABELS[item.discount_type] || item.discount_type)}</td>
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

                {/* Invoice Discount, Order Tax & Shipping Details */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    {/* Left: Invoice Discount + Order Tax */}
                    <div className="space-y-6">
                        <FormSection title={t('Invoice Discount')} icon={Percent} columns={1}>
                            <div className="grid grid-cols-2 gap-3 mt-2">
                                <div>
                                    <label className="text-xs text-slate-500">{t('Discount Type')}</label>
                                    <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">
                                        {t(DISCOUNT_TYPE_LABELS[sale.invoice_discount_type] || sale.invoice_discount_type || '—')}
                                    </div>
                                </div>
                                <div>
                                    <label className="text-xs text-slate-500">{t('Discount Value')}</label>
                                    <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">
                                        {formatAmount(sale.invoice_discount_value || 0)}
                                    </div>
                                </div>
                            </div>
                            {Number(sale.invoice_discount_amount || 0) > 0 && (
                                <div className="mt-3 flex items-center justify-between p-3 bg-red-50 dark:bg-red-900/20 rounded-lg">
                                    <span className="text-sm text-red-700 dark:text-red-400">{t('Invoice Discount Amount')}</span>
                                    <span className="text-sm font-bold text-red-700 dark:text-red-400">-{formatCurrency(sale.invoice_discount_amount, currencyCode)}</span>
                                </div>
                            )}
                        </FormSection>

                        {hasLoyaltyActivity && (
                            <FormSection title={t('Loyalty Points')} icon={Star} columns={2}>
                                <div>
                                    <label className="text-xs text-slate-500">{t('Points Redeemed')}</label>
                                    <div className="mt-1 text-sm font-medium text-slate-700 dark:text-slate-200">
                                        {loyaltyPointsRedeemed > 0 ? `${loyaltyPointsRedeemed.toLocaleString()} pts` : '—'}
                                    </div>
                                </div>
                                <div>
                                    <label className="text-xs text-slate-500">{t('Points Earned')}</label>
                                    <div className="mt-1 text-sm font-medium text-slate-700 dark:text-slate-200">
                                        {loyaltyPointsEarned > 0 ? `+${loyaltyPointsEarned.toLocaleString()} pts` : '—'}
                                    </div>
                                </div>
                                {loyaltyDiscount > 0 && (
                                    <div className="col-span-2 flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                        <span className="text-sm text-amber-700 dark:text-amber-400">
                                            Redeemed Points Value{customer?.name ? ` — ${customer.name}` : ''}
                                        </span>
                                        <span className="text-sm font-bold text-amber-700 dark:text-amber-400">-{formatCurrency(loyaltyDiscount, currencyCode)}</span>
                                    </div>
                                )}
                            </FormSection>
                        )}

                        <FormSection title={t('Order Tax')} icon={Calculator}>
                            <div className="space-y-3 mt-2">
                                <div>
                                    <label className="text-xs text-slate-500">{t('Order Tax Rate (%)')}</label>
                                    <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">
                                        {toFixed(sale.order_tax_rate || 0)}%
                                    </div>
                                </div>
                                {Number(sale.order_tax_amount || 0) > 0 && (
                                    <div className="flex items-center justify-between p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
                                        <span className="text-sm text-blue-700 dark:text-blue-400">{t('Order Tax Amount')}</span>
                                        <span className="text-sm font-bold text-blue-700 dark:text-blue-400">+{formatCurrency(sale.order_tax_amount, currencyCode)}</span>
                                    </div>
                                )}
                            </div>
                        </FormSection>
                    </div>

                    {/* Right: Shipping Details */}
                    <FormSection title={t('Shipping Details')} icon={Truck} columns={2}>
                        <div className="sm:col-span-2">
                            <InfoRow icon={User} label="Sales Person" value={sale.sales_person?.name} />
                        </div>
                        <div className="sm:col-span-2">
                            <InfoRow icon={MapPin} label="Shipping Address" value={sale.shipping_address} />
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">{t('Shipping Charges')}</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">
                                {Number(sale.shipping_charges || 0) > 0 ? formatCurrency(sale.shipping_charges, currencyCode) : '—'}
                            </div>
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">{t('Shipping Status')}</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">
                                {t(SHIPPING_STATUS_LABELS[sale.shipping_status] || sale.shipping_status || '—')}
                            </div>
                        </div>
                        <div>
                            <InfoRow icon={User} label="Delivered To" value={sale.delivered_to} />
                        </div>
                        <div>
                            <InfoRow icon={User} label="Delivery Person" value={sale.delivery_person} />
                        </div>
                        <div className="sm:col-span-2">
                            <InfoRow icon={FileText} label="Shipping Document" value={sale.shipping_document} />
                        </div>
                    </FormSection>
                </div>

                {/* Summary Footer */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    {/* Left: Notes + Payments */}
                    <div className="flex flex-col gap-6">
                        <FormSection title={t('Notes')} icon={FileText} columns={1}>
                            <div className="mt-2 text-sm text-slate-600 dark:text-slate-400 bg-slate-50 dark:bg-slate-800 rounded-lg p-3 min-h-[80px]">
                                {sale.notes || 'No notes provided.'}
                            </div>
                        </FormSection>

                        <FormSection title={t('Payment Records')} icon={CreditCard}>
                            <div className="mt-2 space-y-3">
                                {(sale.payments && sale.payments.length > 0) || (sale.refunds && sale.refunds.length > 0) ? (
                                    <>
                                        {(sale.payments || []).map((payment) => (
                                            <div key={payment.id} className="flex items-center justify-between p-3 bg-slate-50 dark:bg-slate-800/50 rounded-lg">
                                                <div className="flex flex-col">
                                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                                        {t(PAYMENT_METHOD_LABELS[payment.payment_method] || payment.payment_method)}
                                                    </span>
                                                    <span className="text-xs text-slate-400">
                                                        {formatDate(payment.payment_date)}
                                                        {payment.reference_no ? ` • ${t('Ref: {v}', { v: payment.reference_no })}` : ''}
                                                        {payment.creator?.name ? ` • ${t('By: {v}', { v: payment.creator.name })}` : ''}
                                                    </span>
                                                    {payment.notes && <span className="text-xs text-slate-400 mt-0.5">{payment.notes}</span>}
                                                </div>
                                                <span className="text-sm font-medium text-green-600 dark:text-green-400">
                                                    {formatCurrency(payment.amount, currencyCode)}
                                                    {parseFloat(payment.change_given) > 0 && (
                                                        <span className="block text-[11px] font-normal text-slate-400">
                                                            {t('Tendered {a} · Change {b}', { a: formatCurrency(payment.tendered_amount, currencyCode), b: formatCurrency(payment.change_given, currencyCode) })}
                                                        </span>
                                                    )}
                                                </span>
                                            </div>
                                        ))}
                                        {/* Refunds paid back against this invoice — negative rows so the
                                            ledger reconciles to the net amount_paid. */}
                                        {(sale.refunds || []).map((refund) => (
                                            <div key={`rf-${refund.id}`} className="flex items-center justify-between p-3 bg-red-50/60 dark:bg-red-900/10 rounded-lg">
                                                <div className="flex flex-col">
                                                    <span className="text-sm font-medium text-red-700 dark:text-red-300">
                                                        {t('Refund · {method}', { method: t(PAYMENT_METHOD_LABELS[refund.payment_method] || refund.payment_method) })}
                                                        {refund.status && refund.status !== 'PAID' && (
                                                            <span className="ml-2 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                                                                {t(refund.status)}
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span className="text-xs text-slate-400">
                                                        {formatDate(refund.refund_date)}
                                                        {refund.refund_no ? ` • ${refund.refund_no}` : ''}
                                                        {refund.sales_return?.return_number ? ` • ${t('Return: {v}', { v: refund.sales_return.return_number })}` : ''}
                                                        {refund.reference_no ? ` • ${t('Ref: {v}', { v: refund.reference_no })}` : ''}
                                                        {refund.creator?.name ? ` • ${t('By: {v}', { v: refund.creator.name })}` : ''}
                                                    </span>
                                                    {refund.notes && <span className="text-xs text-slate-400 mt-0.5">{refund.notes}</span>}
                                                </div>
                                                <span className="text-sm font-medium text-red-600 dark:text-red-400">
                                                    −{formatCurrency(refund.amount, currencyCode)}
                                                </span>
                                            </div>
                                        ))}
                                        <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800">
                                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                                {(sale.refunds || []).length > 0 ? t('Net Collected') : t('Total Paid')}
                                            </span>
                                            <span className="text-sm font-bold text-green-600 dark:text-green-400">{formatCurrency(sale.amount_paid, currencyCode)}</span>
                                        </div>
                                        {(sale.refunds || []).length > 0 && (
                                            <div className="flex items-center justify-between">
                                                <span className="text-xs text-slate-400 dark:text-slate-500">
                                                    {t('Collected {a} · Refunded {b}', { a: formatCurrency((sale.payments || []).reduce((s, p) => s + parseFloat(p.amount || 0), 0), currencyCode), b: formatCurrency((sale.refunds || []).reduce((s, r) => s + parseFloat(r.amount || 0), 0), currencyCode) })}
                                                </span>
                                            </div>
                                        )}
                                        {sale.payments.some((p) => parseFloat(p.change_given) > 0) && (
                                            <div className="flex items-center justify-between">
                                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Change Given')}</span>
                                                <span className="text-sm font-bold text-slate-600 dark:text-slate-300">
                                                    {formatCurrency(sale.payments.reduce((s, p) => s + (parseFloat(p.change_given) || 0), 0), currencyCode)}
                                                </span>
                                            </div>
                                        )}
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Balance Due')}</span>
                                            <span className={`text-sm font-bold ${parseFloat(sale.balance_due) > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                                {formatCurrency(sale.balance_due, currencyCode)}
                                            </span>
                                        </div>
                                    </>
                                ) : (
                                    <div className="text-center py-8 text-sm text-slate-400">{t('No payments recorded for this sale.')}</div>
                                )}
                            </div>
                        </FormSection>
                    </div>

                    {/* Right: Financial Summary */}
                    <FormSection title={t('Financial Summary')} icon={Calculator}>
                        <div className="space-y-3 mt-2">
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(sale.gross_subtotal, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Discount')}</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(sale.discount_total, currencyCode)}</span>
                            </div>
                            {orderLevelPromoDiscount > 0.004 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">{t('Promotion Discount')}</span>
                                    <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(orderLevelPromoDiscount, currencyCode)}</span>
                                </div>
                            )}
                            {(loyaltyPointsRedeemed > 0 || loyaltyDiscount > 0) && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-amber-600 dark:text-amber-400 flex items-center gap-1.5">
                                        <Star className="w-3.5 h-3.5" />
                                        {t('Loyalty Points Redeemed')}
                                        {loyaltyPointsRedeemed > 0 && (
                                            <span className="text-xs">{t('({n} pts)', { n: loyaltyPointsRedeemed.toLocaleString() })}</span>
                                        )}
                                    </span>
                                    <span className="text-sm font-medium text-amber-600 dark:text-amber-400">-{formatCurrency(loyaltyDiscount, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(sale.net_subtotal, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Tax')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(sale.tax_total, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Subtotal')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(Number(sale.net_subtotal || 0) + Number(sale.tax_total || 0), currencyCode)}</span>
                            </div>
                            {Number(sale.invoice_discount_amount || 0) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">{t('Invoice Discount')}</span>
                                    <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(sale.invoice_discount_amount, currencyCode)}</span>
                                </div>
                            )}
                            {Number(sale.order_tax_amount || 0) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">{t('Order Tax')}</span>
                                    <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(sale.order_tax_amount, currencyCode)}</span>
                                </div>
                            )}
                            {Number(sale.shipping_charges || 0) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">{t('Shipping Charges')}</span>
                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(sale.shipping_charges, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex items-center justify-between py-2">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Grand Total')}</span>
                                <span className="text-xl font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(sale.grand_total, currencyCode)}</span>
                            </div>
                            {parseFloat(sale.total_returned_amount) > 0 && (
                                <>
                                    <div className="flex items-center justify-between py-2">
                                        <span className="text-sm text-red-500 dark:text-red-400">{t('Total Returned')}</span>
                                        <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(sale.total_returned_amount, currencyCode)}</span>
                                    </div>
                                    <div className="flex items-center justify-between py-2 border-t-2 border-indigo-100 dark:border-indigo-900/40">
                                        <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Net Total After Returns')}</span>
                                        <span className="text-xl font-bold text-green-600 dark:text-green-400">{formatCurrency(parseFloat(sale.grand_total) - parseFloat(sale.total_returned_amount), currencyCode)}</span>
                                    </div>
                                </>
                            )}
                            <div className="flex items-center justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Amount Paid')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(sale.amount_paid, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Balance Due')}</span>
                                <span className={`text-lg font-bold ${parseFloat(sale.balance_due) > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                    {formatCurrency(sale.balance_due, currencyCode)}
                                </span>
                            </div>
                            {loyaltyPointsEarned > 0 && (
                                <div className="flex items-center justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                                    <span className="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                                        <Star className="w-3.5 h-3.5 text-amber-500" /> {t('Loyalty points earned on this sale')}
                                    </span>
                                    <span className="text-xs font-semibold text-amber-600 dark:text-amber-400">{t('+{n} pts', { n: loyaltyPointsEarned.toLocaleString() })}</span>
                                </div>
                            )}
                            <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                                <AlertCircle className="w-3.5 h-3.5" />
                                <span>{t('{n} line item(s) • Created by {name}', { n: sale.items?.length || 0, name: sale.creator?.name || t('System') })}{branch ? ` • ${t('Branch: {name}', { name: branch.name })}` : ''}</span>
                            </div>
                        </div>
                    </FormSection>
                </div>
            </div>

            <ReceiptPrintModal
                isOpen={receiptOpen}
                onClose={() => setReceiptOpen(false)}
                url={`api/sales/${saleId}/receipt`}
                paperWidth={receiptPaperWidth}
            />
        </FormContainer>
    );
}
