import React, { useEffect, useState } from 'react';
import axios from 'axios';
import {
    useToast, Button, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter,
} from '../../../../components/shared';
import {
    ArrowLeft, Printer, Hash, Calendar, Users, Package, Calculator, CreditCard,
    Undo2, FileText, User, CheckCircle, Ban,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: 'Draft', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: 'Completed', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const CONDITION_LABELS = {
    RESALABLE: 'Resalable',
    DAMAGED: 'Damaged',
    DEFECTIVE: 'Defective',
    EXPIRED: 'Expired',
    OTHER: 'Other',
};

const REASON_LABELS = {
    CUSTOMER_RETURN: 'Customer Return',
    DAMAGED: 'Damaged',
    WRONG_PRODUCT: 'Wrong Product',
    DEFECTIVE: 'Defective',
    WRONG_SIZE: 'Wrong Size',
    OTHER: 'Other',
};

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
    STORE_CREDIT: 'Store Credit',
};

function InfoRow({ icon: Icon, label, value }) {
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-slate-400 mt-0.5 flex-shrink-0" />
            <div className="flex-1 min-w-0">
                <div className="text-xs text-slate-400 dark:text-slate-500">{label}</div>
                <div className="text-sm text-slate-700 dark:text-slate-300 break-words">{value || <span className="text-slate-400">—</span>}</div>
            </div>
        </div>
    );
}

export default function ViewSalesReturnPage({ returnId, onCancel, permissions = [] }) {
    const canManage = permissions.includes('sales_returns.manage');
    const [salesReturn, setSalesReturn] = useState(null);
    const [loading, setLoading] = useState(true);
    const [markingPaid, setMarkingPaid] = useState(false);
    const toast = useToast();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const fetchReturn = async () => {
        setLoading(true);
        try {
            const res = await axios.get(`api/sales-returns/${returnId}`);
            setSalesReturn(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load sales return');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        if (!returnId) return;
        fetchReturn();
    }, [returnId, toast]);

    const markRefundPaid = async () => {
        setMarkingPaid(true);
        try {
            await axios.post(`api/sale-refunds/${salesReturn.refund.id}/mark-paid`, {});
            toast.success('Refund marked as paid');
            await fetchReturn();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to mark refund paid');
        } finally {
            setMarkingPaid(false);
        }
    };

    const printPdf = () => {
        const url = `api/sales-returns/${returnId}/pdf`;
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
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center h-64">
                <div className="text-gray-400">Loading...</div>
            </div>
        );
    }

    if (!salesReturn) {
        return (
            <div className="flex items-center justify-center h-64">
                <div className="text-gray-400">Sales return not found</div>
            </div>
        );
    }

    const originalSale = salesReturn.original_sale;
    const netSale = originalSale ? (parseFloat(originalSale.grand_total) - parseFloat(salesReturn.return_total)) : 0;
    const statusMeta = STATUS_META[salesReturn.status] || STATUS_META.COMPLETED;

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <button
                        onClick={onCancel}
                        className="p-2 text-gray-500 hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200 rounded-lg hover:bg-gray-100 dark:hover:bg-slate-800 transition"
                    >
                        <ArrowLeft className="w-5 h-5" />
                    </button>
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Undo2 className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                        </div>
                        <div>
                            <h2 className="text-xl font-bold text-gray-800 dark:text-white">{salesReturn.return_number}</h2>
                            <span className={`inline-flex mt-1 px-2 py-0.5 text-xs font-medium rounded-full ${statusMeta.cls}`}>
                                {statusMeta.label}
                            </span>
                        </div>
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    <Button variant="secondary" onClick={printPdf}>
                        <Printer className="w-4 h-4 mr-1" />
                        Print PDF
                    </Button>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Return info */}
                <FormContainer>
                    <FormSection title="Return Information" icon={FileText}>
                        <InfoRow icon={Hash} label="Return Number" value={salesReturn.return_number} />
                        <InfoRow icon={Calendar} label="Return Date" value={formatDate(salesReturn.return_date)} />
                        <InfoRow icon={FileText} label="Reason" value={REASON_LABELS[salesReturn.reason] || salesReturn.reason} />
                        <InfoRow icon={User} label="Processed By" value={salesReturn.creator?.name} />
                        {salesReturn.notes && <InfoRow icon={FileText} label="Notes" value={salesReturn.notes} />}
                    </FormSection>
                </FormContainer>

                {/* Original sale info */}
                <FormContainer>
                    <FormSection title="Original Sale" icon={Package}>
                        <InfoRow icon={Hash} label="Invoice No." value={originalSale?.invoice_no} />
                        <InfoRow icon={Calendar} label="Sale Date" value={originalSale ? formatDate(originalSale.sale_date) : null} />
                        <InfoRow icon={Users} label="Customer" value={salesReturn.customer?.name || 'Walk-in Customer'} />
                        <InfoRow icon={Calculator} label="Original Total" value={originalSale ? formatCurrency(originalSale.grand_total, currencyCode) : null} />
                        <InfoRow icon={CreditCard} label="Paid" value={originalSale ? formatCurrency(originalSale.amount_paid, currencyCode) : null} />
                    </FormSection>
                </FormContainer>
            </div>

            {/* Return items */}
            <FormContainer>
                <FormSection title="Returned Items" icon={Package}>
                    <div className="overflow-x-auto">
                        <table className="w-full">
                            <thead>
                                <tr className="border-b border-gray-200 dark:border-slate-700">
                                    <th className="text-left py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Product</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Qty</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Unit Price</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Discount</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Tax</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Total</th>
                                    <th className="text-left py-2 px-3 text-xs font-medium text-gray-500 dark:text-slate-400">Condition</th>
                                </tr>
                            </thead>
                            <tbody>
                                {salesReturn.items?.map((item) => (
                                    <tr key={item.id} className="border-b border-gray-100 dark:border-slate-800">
                                        <td className="py-3 px-3">
                                            <div className="text-sm font-medium text-gray-800 dark:text-slate-200">{item.product?.name || `Product #${item.product_id}`}</div>
                                            {item.product?.sku && <div className="text-xs text-gray-400">{item.product.sku}</div>}
                                        </td>
                                        <td className="text-right py-3 px-3 text-sm text-gray-600 dark:text-slate-400">{toFixed(item.quantity)}</td>
                                        <td className="text-right py-3 px-3 text-sm text-gray-600 dark:text-slate-400">{formatCurrency(item.unit_price, currencyCode)}</td>
                                        <td className="text-right py-3 px-3 text-sm text-gray-600 dark:text-slate-400">{formatCurrency(item.discount_amount, currencyCode)}</td>
                                        <td className="text-right py-3 px-3 text-sm text-gray-600 dark:text-slate-400">{formatCurrency(item.tax_amount, currencyCode)}</td>
                                        <td className="text-right py-3 px-3 text-sm font-medium text-gray-800 dark:text-slate-200">{formatCurrency(item.line_total, currencyCode)}</td>
                                        <td className="py-3 px-3">
                                            <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-slate-400">
                                                {CONDITION_LABELS[item.return_condition] || item.return_condition}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            </FormContainer>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Financial summary */}
                <FormContainer>
                    <FormSection title="Financial Summary" icon={Calculator}>
                        <div className="space-y-2">
                            <div className="flex justify-between text-sm">
                                <span className="text-gray-500 dark:text-slate-400">Gross Subtotal</span>
                                <span className="font-medium text-gray-800 dark:text-slate-200">{formatCurrency(salesReturn.gross_subtotal, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-gray-500 dark:text-slate-400">Discount</span>
                                <span className="font-medium text-gray-800 dark:text-slate-200">- {formatCurrency(salesReturn.discount_total, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-gray-500 dark:text-slate-400">Tax</span>
                                <span className="font-medium text-gray-800 dark:text-slate-200">{formatCurrency(salesReturn.tax_total, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between text-sm pt-2 border-t border-gray-200 dark:border-slate-700">
                                <span className="font-bold text-gray-800 dark:text-slate-200">Return Total</span>
                                <span className="font-bold text-red-600 dark:text-red-400">{formatCurrency(salesReturn.return_total, currencyCode)}</span>
                            </div>
                            <div className="pt-3 mt-3 border-t border-gray-200 dark:border-slate-700 space-y-2">
                                <div className="flex justify-between text-sm">
                                    <span className="text-gray-500 dark:text-slate-400">Original Sale</span>
                                    <span className="text-gray-800 dark:text-slate-200">{originalSale ? formatCurrency(originalSale.grand_total, currencyCode) : '—'}</span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-gray-500 dark:text-slate-400">Net Sale After Return</span>
                                    <span className="text-gray-800 dark:text-slate-200">{formatCurrency(netSale, currencyCode)}</span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-gray-500 dark:text-slate-400">Previously Paid</span>
                                    <span className="text-gray-800 dark:text-slate-200">{originalSale ? formatCurrency(originalSale.amount_paid, currencyCode) : '—'}</span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-gray-500 dark:text-slate-400">New Customer Due</span>
                                    <span className="font-medium text-gray-800 dark:text-slate-200">{formatCurrency(salesReturn.new_due, currencyCode)}</span>
                                </div>
                            </div>
                        </div>
                    </FormSection>
                </FormContainer>

                {/* Refund info */}
                <FormContainer>
                    <FormSection title="Refund Information" icon={CreditCard}>
                        {salesReturn.refund ? (
                            <div className="space-y-2">
                                <div className="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg p-4">
                                    <div className="text-xs text-amber-600 dark:text-amber-400 font-medium uppercase">Refund Amount</div>
                                    <div className="text-2xl font-bold text-amber-700 dark:text-amber-300 mt-1">
                                        {formatCurrency(salesReturn.refund.amount, currencyCode)}
                                    </div>
                                </div>
                                <InfoRow icon={Hash} label="Refund No." value={salesReturn.refund.refund_no} />
                                <InfoRow icon={CreditCard} label="Method" value={PAYMENT_METHOD_LABELS[salesReturn.refund.payment_method] || salesReturn.refund.payment_method} />
                                <div className="flex items-start gap-2 py-1.5">
                                    <CheckCircle className="w-4 h-4 text-slate-400 mt-0.5 flex-shrink-0" />
                                    <div className="flex-1 min-w-0">
                                        <div className="text-xs text-slate-400 dark:text-slate-500">Status</div>
                                        <div className="mt-0.5">
                                            {salesReturn.refund.status === 'PENDING' ? (
                                                <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400">
                                                    Pending payout
                                                </span>
                                            ) : (
                                                <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">
                                                    Paid{salesReturn.refund.paid_at ? ` ${formatDate(salesReturn.refund.paid_at)}` : ''}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                                {salesReturn.refund.reference_no && <InfoRow icon={FileText} label="Reference No." value={salesReturn.refund.reference_no} />}
                                <InfoRow icon={Calendar} label="Refund Date" value={formatDate(salesReturn.refund.refund_date)} />
                                {canManage && salesReturn.refund.status === 'PENDING' && salesReturn.status === 'COMPLETED' && (
                                    <div className="pt-2">
                                        <Button onClick={markRefundPaid} disabled={markingPaid} variant="primary">
                                            <CheckCircle className="w-4 h-4 mr-1" />
                                            {markingPaid ? 'Marking…' : 'Mark Refund Paid'}
                                        </Button>
                                        <p className="mt-1.5 text-xs text-slate-400">
                                            Records the payout journal (Refunds Payable → tender) and settles the refund.
                                        </p>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div className="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-lg p-4">
                                <div className="flex items-center gap-2">
                                    <CheckCircle className="w-5 h-5 text-green-600 dark:text-green-400" />
                                    <div>
                                        <div className="text-sm font-medium text-green-700 dark:text-green-300">No Refund Required</div>
                                        <div className="text-xs text-green-600 dark:text-green-400 mt-1">
                                            The return reduces the customer's outstanding balance. No cash refund was issued.
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}
                    </FormSection>
                </FormContainer>
            </div>
        </div>
    );
}
