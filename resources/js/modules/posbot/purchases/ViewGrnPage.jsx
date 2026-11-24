import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import {
    useToast, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useLiveRefresh, useT,
} from '../../../components/shared';
import {
    Hash, Calendar, Truck, FileText, Package, Calculator, Printer, CreditCard, Barcode,
} from 'lucide-react';
import { useEnabledModules } from '../../../navigation/enabledModules';
import { navigateTo } from '../../../navigation/navigate';

export default function ViewGrnPage({ grnId, onCancel, permissions = [] }) {
    const [grn, setGrn] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const canPrintCompleted = permissions.includes('purchases.completed.print');

    // Labels module integration — hidden when the module is absent/disabled.
    const enabledModules = useEnabledModules();
    const canPrintLabels = (enabledModules?.includes('Labels') ?? false)
        && (permissions.includes('label.view'));

    const fetchGrn = useCallback(({ silent = false } = {}) => {
        if (!grnId) return;
        if (!silent) setLoading(true);
        axios.get(`api/grns/${grnId}`)
            .then((res) => setGrn(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load GRN')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [grnId, toast]);

    useEffect(() => { fetchGrn(); }, [fetchGrn]);
    useLiveRefresh(() => fetchGrn({ silent: true }));

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading goods received note...')}</div>
            </div>
        );
    }

    if (!grn) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Goods received note not found.')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={t('GRN — {no}', { no: grn.grn_number })}
            description={t('View goods received note details and line items')}
            onBack={onCancel}
            backLabel={t('Back to List')}
        >
            {/* Header Info */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('GRN Number')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-indigo-600 dark:text-indigo-400">{grn.grn_number}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Truck className="w-3 h-3" /> {t('Supplier')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{grn.supplier?.name || '—'}</div>
                        <div className="text-xs text-slate-400">{grn.supplier?.code}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('PO Reference')}
                        </label>
                        <div className="mt-1.5 text-sm font-medium text-slate-700 dark:text-slate-200">{grn.purchase_order?.po_number || '—'}</div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Received Date')}
                        </label>
                        <div className="mt-1.5 text-sm text-slate-700 dark:text-slate-200">{formatDate(grn.received_date)}</div>
                    </div>
                </div>
                <div className="mt-3 flex items-center gap-3 text-xs text-slate-400">
                    <span>{t('Invoice #')}: {grn.supplier_invoice_no || '—'}</span>
                    <span>•</span>
                    <span>{t('Received by')}: {grn.receiver?.name || '—'}</span>
                </div>
            </div>

            {/* Line Items Table */}
            <div className="mb-6">
                <FormSection title={t('Received Items')} icon={Package}>
                    <div className="overflow-x-auto mt-2">
                        <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500 w-8">#</th>
                                    <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Product')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Qty Recd')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Gross Unit')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500">{t('Disc Type')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Disc Val')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Disc ($)')}</th>
                                    <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Net Unit')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500">{t('Batch #')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500">{t('MFG')}</th>
                                    <th className="px-3 py-2 text-center font-medium text-slate-500">{t('Expiry')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {grn.items?.map((item, idx) => (
                                    <tr key={item.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-3 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                        <td className="px-3 py-2">
                                            <div className="flex flex-col">
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{item.product?.name || '—'}</span>
                                                <span className="text-xs text-slate-400">{item.product?.sku}</span>
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatAmount(item.quantity_received)}</td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatCurrency(item.gross_unit_cost, currencyCode)}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-500 dark:text-slate-400">{t(item.discount_type)}</td>
                                        <td className="px-3 py-2 text-right text-slate-600 dark:text-slate-400">{formatAmount(item.discount_value)}</td>
                                        <td className="px-3 py-2 text-right text-red-600 dark:text-red-400 text-xs">
                                            {Number(item.discount_amount) > 0 ? `-${formatCurrency(item.discount_amount, currencyCode)}` : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-right font-medium text-slate-700 dark:text-slate-200">{formatCurrency(item.net_unit_cost, currencyCode)}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-600 dark:text-slate-400">{item.batch_no || '—'}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-600 dark:text-slate-400">{formatDate(item.mfg_date) || '—'}</td>
                                        <td className="px-3 py-2 text-center text-xs text-slate-600 dark:text-slate-400">{formatDate(item.expiry_date) || '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            </div>

            {/* Summary & Notes */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <FormSection title={t('Notes')} icon={FileText}>
                    <div className="mt-2 text-sm text-slate-600 dark:text-slate-400 bg-slate-50 dark:bg-slate-800 rounded-lg p-3 min-h-[80px]">
                        {grn.notes || t('No notes provided.')}
                    </div>
                </FormSection>

                <FormSection title={t('Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Gross Amount')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(grn.total_gross_amount, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(grn.total_discount_amount, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Net Value Added to Stock')}</span>
                            <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(grn.total_net_amount, currencyCode)}</span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Linked Payments */}
            {grn.payments && grn.payments.length > 0 && (
                <div className="mt-6">
                    <FormSection title={t('Linked Payments')} icon={CreditCard}>
                        <div className="overflow-x-auto mt-2">
                            <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                                <thead className="bg-slate-50 dark:bg-slate-800/50">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Payment No')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Date')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Method')}</th>
                                        <th className="px-3 py-2 text-left font-medium text-slate-500">{t('Reference')}</th>
                                        <th className="px-3 py-2 text-right font-medium text-slate-500">{t('Amount')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {grn.payments.map((pay) => (
                                        <tr key={pay.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                            <td className="px-3 py-2 font-medium text-indigo-600 dark:text-indigo-400">{pay.payment_no}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{formatDate(pay.payment_date)}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{t(pay.payment_method.replace(/_/g, ' '))}</td>
                                            <td className="px-3 py-2 text-slate-600 dark:text-slate-400">{pay.reference_no || '—'}</td>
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
                {canPrintLabels && (
                    <button
                        onClick={() => {
                            sessionStorage.setItem('labels:queue', JSON.stringify({ grn_id: grn.id }));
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
            </div>
        </FormContainer>
    );
}
