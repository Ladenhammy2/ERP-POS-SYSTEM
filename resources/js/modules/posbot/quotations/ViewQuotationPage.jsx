import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, useCurrencyFormatter, useCompanySettings, useDateFormatter, Button, Modal, useLiveRefresh,
} from '../../../components/shared';
import {
    ArrowLeft, Printer, Pencil, User, Calendar, Hash, FileText, Package,
    Rocket, AlertCircle, CheckCircle, XCircle,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    SENT: { label: t('Sent'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    ACCEPTED: { label: t('Accepted'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    REJECTED: { label: t('Rejected'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    EXPIRED: { label: t('Expired'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    CONVERTED: { label: t('Converted'), cls: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
};

export default function ViewQuotationPage({ quotationId, onCancel, onEdit, onConvert, permissions = [] }) {
    const [quotation, setQuotation] = useState(null);
    const [loading, setLoading] = useState(true);
    const [convertModal, setConvertModal] = useState(false);
    const [converting, setConverting] = useState(false);
    const [shortageInfo, setShortageInfo] = useState(null);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const fetchQuotation = useCallback(async ({ silent = false } = {}) => {
        if (!quotationId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/quotations/${quotationId}`);
            setQuotation(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load quotation'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [quotationId, toast]);

    useEffect(() => {
        fetchQuotation();
    }, [fetchQuotation]);
    useLiveRefresh(() => fetchQuotation({ silent: true }));

    const printPdf = (url) => {
        return printUrl(url, t('Quotation'));
    };

    const handlePrint = () => {
        printPdf(`api/quotations/${quotationId}/pdf`);
    };

    const handleConvert = async () => {
        setConverting(true);
        try {
            const res = await axios.post(`api/quotations/${quotationId}/convert`, {});
            toast.success(res.data.message || t('Quotation converted to sale successfully'));
            setConvertModal(false);
            setShortageInfo(null);
            const saleId = res.data.data?.sale?.id;
            if (saleId && onConvert) {
                onConvert(saleId);
            } else {
                onCancel?.();
            }
        } catch (err) {
            if (err.response?.status === 422 && err.response?.data?.data?.shortages) {
                setShortageInfo(err.response.data.data.shortages);
            } else {
                toast.error(err.response?.data?.message || t('Failed to convert quotation'));
            }
        } finally {
            setConverting(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading quotation...')}</div>
            </div>
        );
    }

    if (!quotation) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Quotation not found.')}</div>
            </div>
        );
    }

    const statusMeta = STATUS_META[quotation.status] || STATUS_META.DRAFT;
    // Edit and convert are quotations.edit endpoints — a quotations.view
    // holder must not see buttons that can only 403.
    const hasEdit = permissions.includes('quotations.edit');
    const canConvert = hasEdit && ['DRAFT', 'SENT', 'ACCEPTED'].includes(quotation.status);
    const canEdit = hasEdit && (quotation.status === 'DRAFT' || quotation.status === 'SENT');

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
                            {quotation.quote_number}
                        </h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-0.5">{t('Quotation details')}</p>
                    </div>
                </div>
                <div className="flex items-center gap-3">
                    <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-medium ${statusMeta.cls}`}>
                        {t(statusMeta.label)}
                    </span>
                    {canEdit && onEdit && (
                        <Button onClick={() => onEdit?.(quotation)} variant="secondary">
                            <Pencil className="w-4 h-4 mr-1.5" />
                            {t('Edit Quotation')}
                        </Button>
                    )}
                    {canConvert && (
                        <Button onClick={() => { setConvertModal(true); setShortageInfo(null); }} variant="secondary">
                            <Rocket className="w-4 h-4 mr-1.5" />
                            {t('Convert to Sale')}
                        </Button>
                    )}
                    <Button onClick={handlePrint} variant="primary">
                        <Printer className="w-4 h-4 mr-1.5" />
                        {t('Print Quotation')}
                    </Button>
                </div>
            </div>

            {/* Quotation Info Cards */}
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <User className="w-3.5 h-3.5" /> {t('Customer')}
                    </div>
                    {quotation.customer ? (
                        <div>
                            <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{quotation.customer.name}</div>
                            {quotation.customer.phone && <div className="text-xs text-slate-400 mt-1">{quotation.customer.phone}</div>}
                            {quotation.customer.email && <div className="text-xs text-slate-400">{quotation.customer.email}</div>}
                            {quotation.customer.address && <div className="text-xs text-slate-400 mt-1">{quotation.customer.address}</div>}
                        </div>
                    ) : (
                        <div className="text-sm text-slate-400">{t('Walk-in Customer')}</div>
                    )}
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <Calendar className="w-3.5 h-3.5" /> {t('Quotation Details')}
                    </div>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Quote Date:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{formatDate(quotation.quote_date)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Valid Until:')}</span>
                            <span className={`text-slate-700 dark:text-slate-200 ${quotation.status !== 'CONVERTED' && quotation.valid_until && new Date(quotation.valid_until) < new Date() ? 'text-red-600 dark:text-red-400 font-medium' : ''}`}>
                                {formatDate(quotation.valid_until)}
                            </span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Prepared By:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{quotation.creator?.name || t('System')}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Sales Person:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{quotation.sales_person?.name || '—'}</span>
                        </div>
                        {quotation.branch && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-400">{t('Branch:')}</span>
                                <span className="text-slate-700 dark:text-slate-200">{quotation.branch.name}</span>
                            </div>
                        )}
                    </div>
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <div className="flex items-center gap-2 text-xs font-medium text-slate-400 mb-2">
                        <FileText className="w-3.5 h-3.5" /> {t('Quotation Total')}
                    </div>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Grand Total:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(quotation.grand_total, currencyCode)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Items:')}</span>
                            <span className="text-slate-700 dark:text-slate-200">{quotation.items?.length || 0}</span>
                        </div>
                        {quotation.converted_sale && (
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-400">{t('Linked Sale:')}</span>
                                <span className="text-indigo-600 dark:text-indigo-400 font-medium">{quotation.converted_sale.invoice_no}</span>
                            </div>
                        )}
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-400">{t('Status:')}</span>
                            <span className={`font-medium ${statusMeta.cls.split(' ').find(c => c.startsWith('text-') || c.startsWith('dark:text-'))}`}>
                                {t(statusMeta.label)}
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
                        {t('Items')} ({quotation.items?.length || 0})
                    </h3>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">#</th>
                                <th className="px-4 py-2.5 text-left font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                <th className="px-4 py-2.5 text-center font-medium text-slate-500 dark:text-slate-400">{t('Stock')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Qty')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Unit Price')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Discount')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Tax')}</th>
                                <th className="px-4 py-2.5 text-right font-medium text-slate-500 dark:text-slate-400">{t('Line Total')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {quotation.items?.map((item, idx) => (
                                <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                    <td className="px-4 py-3 text-slate-400 text-xs">{idx + 1}</td>
                                    <td className="px-4 py-3">
                                        <div className="flex flex-col">
                                            <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || t('N/A')}</span>
                                            {item.product?.sku && (
                                                <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: item.product.sku })}</span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 text-center">
                                        {item.out_of_stock ? (
                                            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">
                                                <AlertCircle className="w-3 h-3" />
                                                0
                                            </span>
                                        ) : item.product?.track_stock ? (
                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">
                                                {toFixed(item.available_qty)}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-slate-400">{t('N/A')}</span>
                                        )}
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

            {/* Totals + Conversion Info */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Totals */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4">{t('Financial Summary')}</h3>
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(quotation.gross_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(quotation.discount_total, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(quotation.net_subtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(quotation.tax_total, currencyCode)}</span>
                        </div>
                        {Number(quotation.invoice_discount_amount || 0) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Quote Discount')}</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(quotation.invoice_discount_amount, currencyCode)}</span>
                            </div>
                        )}
                        {Number(quotation.order_tax_amount || 0) > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Order Tax')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(quotation.order_tax_amount, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Grand Total')}</span>
                            <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(quotation.grand_total, currencyCode)}</span>
                        </div>
                    </div>
                </div>

                {/* Conversion Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4">{t('Conversion Status')}</h3>
                    {quotation.status === 'CONVERTED' && quotation.converted_sale ? (
                        <div className="space-y-3">
                            <div className="flex items-center gap-3 p-3 bg-indigo-50 dark:bg-indigo-900/20 rounded-lg">
                                <CheckCircle className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                                <div className="flex-1">
                                    <div className="text-sm font-medium text-indigo-700 dark:text-indigo-400">{t('Converted to Sale')}</div>
                                    <div className="text-xs text-indigo-600 dark:text-indigo-500 mt-0.5">
                                        {t('Invoice:')} {quotation.converted_sale.invoice_no}
                                    </div>
                                </div>
                                <button
                                    onClick={() => onConvert?.(quotation.converted_sale.id)}
                                    className="text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline"
                                >
                                    {t('View Sale →')}
                                </button>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Sale Status:')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{t(quotation.converted_sale.status)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Sale Grand Total:')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{formatCurrency(quotation.converted_sale.grand_total, currencyCode)}</span>
                            </div>
                        </div>
                    ) : canConvert ? (
                        <div className="space-y-3">
                            <div className="flex items-center gap-3 p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                <AlertCircle className="w-5 h-5 text-amber-600 dark:text-amber-400" />
                                <div className="flex-1">
                                    <div className="text-sm font-medium text-amber-700 dark:text-amber-400">{t('Ready for Conversion')}</div>
                                    <div className="text-xs text-amber-600 dark:text-amber-500 mt-0.5">
                                        {t('Stock will be checked and deducted when converted to a sale.')}
                                    </div>
                                </div>
                            </div>
                            <Button onClick={() => { setConvertModal(true); setShortageInfo(null); }} variant="primary" className="w-full">
                                <Rocket className="w-4 h-4 mr-1.5" />
                                {t('Convert to Sale Now')}
                            </Button>
                        </div>
                    ) : (
                        <div className="text-center py-8 text-sm text-slate-400">
                            {quotation.status === 'EXPIRED' ? (
                                <div className="space-y-2">
                                    <XCircle className="w-8 h-8 text-amber-400 mx-auto" />
                                    <div>{t('This quotation has expired.')}</div>
                                </div>
                            ) : quotation.status === 'REJECTED' ? (
                                <div className="space-y-2">
                                    <XCircle className="w-8 h-8 text-red-400 mx-auto" />
                                    <div>{t('This quotation was rejected by the customer.')}</div>
                                </div>
                            ) : (
                                <div>{t('No conversion actions available.')}</div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Notes */}
            {quotation.notes && (
                <div className="bg-amber-50 dark:bg-amber-900/20 border-l-4 border-amber-400 rounded-lg p-4">
                    <h4 className="text-xs font-semibold text-amber-700 dark:text-amber-400 uppercase mb-1">{t('Terms & Notes')}</h4>
                    <p className="text-sm text-amber-800 dark:text-amber-300 whitespace-pre-wrap">{quotation.notes}</p>
                </div>
            )}

            {/* Convert Modal */}
            <Modal
                isOpen={convertModal}
                onClose={() => { setConvertModal(false); setShortageInfo(null); }}
                title={t('Convert Quotation — {no}', { no: quotation.quote_number })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => { setConvertModal(false); setShortageInfo(null); }}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={() => handleConvert()} disabled={converting || !!shortageInfo}>
                            {converting ? t('Converting...') : t('Convert to Sale')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    {!shortageInfo && (
                        <div className="text-sm text-slate-600 dark:text-slate-300">
                            <p>{t('Converting this quotation to a sale will:')}</p>
                            <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                                <li>{t('Check current stock availability for all quoted items')}</li>
                                <li>{t('Create a completed sale with stock deductions')}</li>
                                <li>{t('Mark this quotation as {status}', { status: t('CONVERTED') })}</li>
                                <li>{t('Link the quotation to the new sale')}</li>
                            </ul>
                        </div>
                    )}
                    {shortageInfo && (
                        <div className="space-y-3">
                            <div className="p-3 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800">
                                <p className="text-sm font-medium text-red-800 dark:text-red-400">
                                    {t('Some quoted items are out of stock or insufficient.')}
                                </p>
                                <p className="text-xs text-red-700 dark:text-red-500 mt-1">
                                    {t('The sale cannot be completed because the items below do not have enough stock. Please restock them before converting this quotation to a sale.')}
                                </p>
                            </div>
                            <div className="space-y-2">
                                {shortageInfo.map((s, i) => (
                                    <div key={i} className="flex items-center justify-between p-2 rounded-lg bg-slate-50 dark:bg-slate-800">
                                        <div className="flex flex-col">
                                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{s.product_name}</span>
                                            {s.sku && <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: s.sku })}</span>}
                                        </div>
                                        <div className="text-right text-xs">
                                            <div className="text-slate-600 dark:text-slate-300">{t('Quoted:')} {toFixed(s.quoted_qty)}</div>
                                            <div className="text-red-600 dark:text-red-400">{t('Available:')} {toFixed(s.available_qty)}</div>
                                            <div className="text-red-700 dark:text-red-500 font-medium">{t('Short by:')} {toFixed(s.shortfall)}</div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </Modal>
        </div>
    );
}
