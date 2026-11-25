import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../lib/printDoc';
import {
    useToast, useCurrencyFormatter, useCompanySettings, useDateFormatter, Button, useLiveRefresh, useT,
} from '../../components/shared';
import {
    ArrowLeft, Printer, User, Calendar, Hash, CreditCard, Package, Truck, FileText, Star,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: 'Draft', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: 'Completed', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: 'Unpaid', cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: 'Partially Paid', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: 'Paid', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

const SHIPPING_STATUS_LABELS = {
    PENDING: 'Pending',
    IN_TRANSIT: 'In Transit',
    DELIVERED: 'Delivered',
    CANCELLED: 'Cancelled',
};

export default function MySaleViewPage({ saleId, onBack }) {
    const [sale, setSale] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const fetchSale = useCallback(async ({ silent = false } = {}) => {
        if (!saleId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/self/sales/${saleId}`);
            setSale(res.data.data);
        } catch {
            if (!silent) toast.error('Failed to load sale');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [saleId, toast]);

    useEffect(() => { fetchSale(); }, [fetchSale]);
    useLiveRefresh(() => fetchSale({ silent: true }));

    const handlePrint = useCallback(() => {
        return printUrl(`api/self/sales/${saleId}/pdf`, 'Invoice');
    }, [saleId]);

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">Loading sale...</div>
            </div>
        );
    }

    if (!sale) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">Sale not found.</div>
            </div>
        );
    }

    const statusMeta = STATUS_META[sale.status] || STATUS_META.DRAFT;
    const paymentMeta = PAYMENT_STATUS_META[sale.payment_status] || PAYMENT_STATUS_META.UNPAID;
    const hasShipping = sale.shipping_address || sale.shipping_status || sale.delivered_to || sale.delivery_person || sale.shipping_document || parseFloat(sale.shipping_charges || 0) > 0;

    // Loyalty redemption is inside net_subtotal/grand_total but NOT inside
    // discount_total — surface it so the reduction is explained.
    const loyaltyPointsRedeemed = Math.max(0, parseInt(sale.loyalty_points_redeemed, 10) || 0);
    const loyaltyPointsEarned = Math.max(0, parseInt(sale.loyalty_points_earned, 10) || 0);
    const loyaltyDiscount = Math.max(0, parseFloat(sale.loyalty_discount_amount) || 0);
    const orderLevelPromoDiscount = Math.max(0,
        (parseFloat(sale.promotions_discount_amount) || 0)
        - (sale.items || []).reduce((s, it) => s + (parseFloat(it.promotion_discount_amount) || 0), 0));

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-4">
                    <button
                        onClick={onBack}
                        className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-500"
                    >
                        <ArrowLeft className="w-5 h-5" />
                    </button>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                            <Hash className="w-5 h-5 text-indigo-500" />
                            {sale.invoice_no}
                        </h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-0.5">Sale invoice details</p>
                    </div>
                </div>
                <div className="flex items-center gap-3">
                    <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                        {t(statusMeta.label)}
                    </span>
                    <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${paymentMeta.cls}`}>
                        {t(paymentMeta.label)}
                    </span>
                    <Button onClick={handlePrint} variant="primary">
                        <Printer className="w-4 h-4 mr-1.5" />
                        Print Invoice
                    </Button>
                </div>
            </div>

            {/* Sale Info Cards */}
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <User className="w-3.5 h-3.5" /> Customer
                    </div>
                    {sale.customer ? (
                        <div>
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{sale.customer.name}</div>
                            {sale.customer.phone && <div className="text-xs text-slate-400 mt-1">{sale.customer.phone}</div>}
                            {sale.customer.email && <div className="text-xs text-slate-400">{sale.customer.email}</div>}
                            {sale.customer.address && <div className="text-xs text-slate-400 mt-1">{sale.customer.address}</div>}
                        </div>
                    ) : (
                        <div className="text-sm text-slate-400">Walk-in Customer</div>
                    )}
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <Calendar className="w-3.5 h-3.5" /> Sale Details
                    </div>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Date:</span>
                            <span className="text-slate-700 dark:text-slate-200">{formatDate(sale.sale_date)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Sales Person:</span>
                            <span className="text-slate-700 dark:text-slate-200">{sale.sales_person?.name || '—'}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Served By:</span>
                            <span className="text-slate-700 dark:text-slate-200">{sale.creator?.name || 'System'}</span>
                        </div>
                        {sale.branch && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-400">Branch:</span>
                                <span className="text-slate-700 dark:text-slate-200">{sale.branch.name}</span>
                            </div>
                        )}
                    </div>
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <CreditCard className="w-3.5 h-3.5" /> Payment
                    </div>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Grand Total:</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(sale.grand_total, currencyCode)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Amount Paid:</span>
                            <span className="text-slate-700 dark:text-slate-200">{formatCurrency(sale.amount_paid, currencyCode)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">Balance:</span>
                            <span className={`font-medium ${parseFloat(sale.balance_due) > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                {formatCurrency(sale.balance_due, currencyCode)}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            {/* Line Items */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <div className="px-5 py-3 border-b border-slate-200 dark:border-slate-800">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 flex items-center gap-2">
                        <Package className="w-4 h-4 text-indigo-500" />
                        Items ({sale.items?.length || 0})
                    </h3>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">#</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">Product</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">Qty</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">Unit Price</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">Discount</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">Tax</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">Line Total</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {sale.items?.map((item, idx) => (
                                <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                    <td className="px-4 py-3 text-slate-400 text-xs">{idx + 1}</td>
                                    <td className="px-4 py-3">
                                        <div className="flex flex-col">
                                            <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || 'N/A'}</span>
                                            {item.product?.sku && (
                                                <span className="text-xs text-slate-400">SKU: {item.product.sku}</span>
                                            )}
                                            {item.batch && (
                                                <span className="text-xs text-slate-400">Batch: {item.batch.batch_number}</span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{toFixed(item.quantity)}</td>
                                    <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatCurrency(item.unit_price, currencyCode)}</td>
                                    <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">
                                        {item.discount_type === 'NONE' ? '—' : formatCurrency(item.discount_amount, currencyCode)}
                                    </td>
                                    <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{formatCurrency(item.tax_amount, currencyCode)}</td>
                                    <td className="px-4 py-3 text-right font-medium text-slate-700 dark:text-slate-200">{formatCurrency(item.line_total, currencyCode)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* Totals + Payments */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Totals */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4">Financial Summary</h3>
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Gross Subtotal</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(sale.gross_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Total Discount</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(sale.discount_total, currencyCode)}</span>
                        </div>
                        {orderLevelPromoDiscount > 0.004 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Promotion Discount</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(orderLevelPromoDiscount, currencyCode)}</span>
                            </div>
                        )}
                        {(loyaltyPointsRedeemed > 0 || loyaltyDiscount > 0) && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-amber-600 dark:text-amber-400 flex items-center gap-1.5">
                                    <Star className="w-3.5 h-3.5" />
                                    Loyalty Points Redeemed
                                    {loyaltyPointsRedeemed > 0 && (
                                        <span className="text-xs">({loyaltyPointsRedeemed.toLocaleString()} pts)</span>
                                    )}
                                </span>
                                <span className="text-sm font-medium text-amber-600 dark:text-amber-400">-{formatCurrency(loyaltyDiscount, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Net Subtotal</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(sale.net_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Total Tax</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(sale.tax_total, currencyCode)}</span>
                        </div>
                        {parseFloat(sale.invoice_discount_amount || 0) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Invoice Discount</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(sale.invoice_discount_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(sale.order_tax_amount || 0) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Order Tax</span>
                                <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(sale.order_tax_amount, currencyCode)}</span>
                            </div>
                        )}
                        {parseFloat(sale.shipping_charges || 0) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Shipping Charges</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(sale.shipping_charges, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Grand Total</span>
                            <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(sale.grand_total, currencyCode)}</span>
                        </div>
                        {loyaltyPointsEarned > 0 && (
                            <div className="flex items-center justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                                    <Star className="w-3.5 h-3.5 text-amber-500" /> Loyalty points earned on this sale
                                </span>
                                <span className="text-xs font-semibold text-amber-600 dark:text-amber-400">+{loyaltyPointsEarned.toLocaleString()} pts</span>
                            </div>
                        )}
                    </div>
                </div>

                {/* Payments */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4">Payment Records</h3>
                    {sale.payments && sale.payments.length > 0 ? (
                        <div className="space-y-3">
                            {sale.payments.map((payment) => (
                                <div key={payment.id} className="flex items-center justify-between p-3 bg-slate-50 dark:bg-slate-800/50 rounded-lg">
                                    <div className="flex flex-col">
                                        <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                            {PAYMENT_METHOD_LABELS[payment.payment_method] || payment.payment_method}
                                        </span>
                                        <span className="text-xs text-slate-400">
                                            {formatDate(payment.payment_date)}
                                            {payment.reference_no ? ` • Ref: ${payment.reference_no}` : ''}
                                        </span>
                                    </div>
                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                                        {formatCurrency(payment.amount, currencyCode)}
                                        {parseFloat(payment.change_given) > 0 && (
                                            <span className="block text-[11px] font-normal text-slate-400 text-right">
                                                Tendered {formatCurrency(payment.tendered_amount, currencyCode)} · Change {formatCurrency(payment.change_given, currencyCode)}
                                            </span>
                                        )}
                                    </span>
                                </div>
                            ))}
                            <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Total Paid</span>
                                <span className="text-sm font-bold text-green-600 dark:text-green-400">{formatCurrency(sale.amount_paid, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Balance Due</span>
                                <span className={`text-sm font-bold ${parseFloat(sale.balance_due) > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                    {formatCurrency(sale.balance_due, currencyCode)}
                                </span>
                            </div>
                        </div>
                    ) : (
                        <div className="text-center py-8 text-sm text-slate-400">No payments recorded for this sale.</div>
                    )}
                </div>
            </div>

            {/* Shipping Details */}
            {hasShipping && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4 flex items-center gap-2">
                        <Truck className="w-4 h-4 text-indigo-500" />
                        Shipping Details
                    </h3>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {sale.shipping_address && (
                            <div className="md:col-span-2">
                                <span className="text-xs text-slate-400">Shipping Address</span>
                                <p className="text-sm text-slate-700 dark:text-slate-200 mt-0.5 whitespace-pre-line">{sale.shipping_address}</p>
                            </div>
                        )}
                        {sale.shipping_status && (
                            <div>
                                <span className="text-xs text-slate-400">Shipping Status</span>
                                <p className="text-sm text-slate-700 dark:text-slate-200 mt-0.5">{SHIPPING_STATUS_LABELS[sale.shipping_status] || sale.shipping_status}</p>
                            </div>
                        )}
                        {sale.delivered_to && (
                            <div>
                                <span className="text-xs text-slate-400">Delivered To</span>
                                <p className="text-sm text-slate-700 dark:text-slate-200 mt-0.5">{sale.delivered_to}</p>
                            </div>
                        )}
                        {sale.delivery_person && (
                            <div>
                                <span className="text-xs text-slate-400">Delivery Person</span>
                                <p className="text-sm text-slate-700 dark:text-slate-200 mt-0.5">{sale.delivery_person}</p>
                            </div>
                        )}
                        {sale.shipping_document && (
                            <div>
                                <span className="text-xs text-slate-400">Shipping Document</span>
                                <p className="text-sm text-slate-700 dark:text-slate-200 mt-0.5">{sale.shipping_document}</p>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Notes */}
            {sale.notes && (
                <div className="bg-amber-50 dark:bg-amber-900/20 border-l-4 border-amber-400 rounded-lg p-4">
                    <h4 className="text-xs font-semibold text-amber-700 dark:text-amber-400 uppercase mb-1 flex items-center gap-1.5">
                        <FileText className="w-3.5 h-3.5" /> Notes
                    </h4>
                    <p className="text-sm text-amber-800 dark:text-amber-300 whitespace-pre-line">{sale.notes}</p>
                </div>
            )}
        </div>
    );
}
