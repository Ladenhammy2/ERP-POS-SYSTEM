import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { X, Building2, User, FileText, Calendar, Hash, CreditCard, Receipt, Pencil, Trash2, Save, AlertTriangle, Printer } from 'lucide-react';
import { useCurrencyFormatter, useDateFormatter, DateChooser } from './index';
import { useEnabledModules } from '../../navigation/enabledModules';
import { printUrl } from '../../lib/printDoc';
import { useT } from './LocaleProvider';

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

/**
 * Shared payment view modal — displays company, party (customer/supplier),
 * document details, and a table of payment records with edit/delete actions.
 *
 * Props:
 *   isOpen        : boolean
 *   onClose       : () => void
 *   title         : string (modal title)
 *   company       : company object from useCompanySettings()
 *   document      : the sale or purchase order object
 *   payments      : array of payment records
 *   summary       : { grand_total, total_paid, balance_due, payment_status }
 *   loading       : boolean
 *   currencyCode  : string
 *   config        : {
 *     partyLabel         : 'Customer' | 'Supplier',
 *     partyField         : 'customer' | 'supplier',
 *     documentLabel      : 'Invoice' | 'Purchase Order',
 *     documentNumberField: 'invoice_no' | 'po_number',
 *     dateField          : 'sale_date' | 'order_date',
 *     dateLabel          : 'Sale Date' | 'Order Date',
 *     branchField        : 'branch' | null,
 *   }
 *   onEditPayment  : (paymentId, paymentData) => Promise  // called to update a payment
 *   onDeletePayment: (paymentId) => Promise               // called to delete a payment
 *   canEdit        : boolean (default true)               // whether edit/delete actions are shown
 *   paymentReceiptUrl : (payment) => string | null        // when provided, a print/download button per row
 */
export default function PaymentViewModal({
    isOpen,
    onClose,
    title = 'Payment Records',
    company,
    document: doc,
    payments = [],
    refunds = [],
    summary = null,
    loading = false,
    currencyCode = '',
    config = {},
    onEditPayment,
    onDeletePayment,
    canEdit = true,
    paymentReceiptUrl = null,
}) {
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate, toDateInputValue } = useDateFormatter();
    const t = useT();
    const [editingPayment, setEditingPayment] = useState(null);
    const [editForm, setEditForm] = useState({ payment_date: '', amount: '', payment_method: 'CASH_UNLINKED', payment_account_id: '', reference_no: '', collected_by: '', notes: '' });
    const [savingEdit, setSavingEdit] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const [collectorUsers, setCollectorUsers] = useState([]);
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;
    const showCollectedBy = config.showCollectedBy ?? false;

    useEffect(() => {
        if (!isOpen) {
            setEditingPayment(null);
            setDeleteTarget(null);
            setSavingEdit(false);
            setDeleting(false);
        } else {
            if (accountingEnabled) {
                axios.get('accounting/api/payment-accounts')
                    .then((res) => setPaymentAccounts(res.data.data || []))
                    .catch(() => setPaymentAccounts([]));
            }
            if (showCollectedBy) {
                axios.get('api/users/search')
                    .then((res) => setCollectorUsers(res.data.data || []))
                    .catch(() => setCollectorUsers([]));
            }
        }
    }, [isOpen, accountingEnabled, showCollectedBy]);

    if (!isOpen) return null;

    const {
        partyLabel = 'Customer',
        partyField = 'customer',
        documentLabel = 'Invoice',
        documentNumberField = 'invoice_no',
        dateField = 'sale_date',
        dateLabel = 'Date',
        branchField = 'branch',
    } = config;

    const party = doc?.[partyField];
    const partyName = party?.name || t('Walk-in {party}', { party: t(partyLabel) });
    const docNumber = doc?.[documentNumberField] || '—';
    const docDate = doc?.[dateField];
    const branch = branchField ? doc?.[branchField] : null;

    const paymentStatusMeta = summary?.payment_status
        ? (PAYMENT_STATUS_META[summary.payment_status] || PAYMENT_STATUS_META.UNPAID)
        : null;

    const totalPaidFromRecords = payments.reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
    const totalRefunded = refunds.reduce((sum, r) => sum + parseFloat(r.amount || 0), 0);
    const totalPaidDisplay = summary?.total_paid ?? totalPaidFromRecords;

    const companyLogo = company?.logo_path;
    const companyLocation = [
        company?.city,
        company?.state,
        company?.country,
    ].filter(Boolean).join(', ');

    const handleStartEdit = (payment) => {
        const normalizedDate = payment.payment_date ? toDateInputValue(payment.payment_date) : '';
        setEditingPayment(payment);
        setEditForm({
            payment_date: normalizedDate,
            amount: String(payment.amount || ''),
            payment_method: payment.payment_method || 'CASH_UNLINKED',
            payment_account_id: payment.payment_account_id || '',
            reference_no: payment.reference_no || '',
            collected_by: payment.collected_by || '',
            notes: payment.notes || '',
        });
    };

    const handleCancelEdit = () => {
        setEditingPayment(null);
        setEditForm({ payment_date: '', amount: '', payment_method: 'CASH_UNLINKED', payment_account_id: '', reference_no: '', collected_by: '', notes: '' });
    };

    const handleSaveEdit = async () => {
        if (!editingPayment || !onEditPayment) return;
        const amount = parseFloat(editForm.amount);
        if (!amount || amount <= 0) return;
        setSavingEdit(true);
        try {
            await onEditPayment(editingPayment.id, editForm);
            setEditingPayment(null);
            setEditForm({ payment_date: '', amount: '', payment_method: 'CASH_UNLINKED', payment_account_id: '', reference_no: '', collected_by: '', notes: '' });
        } catch {
            // parent handles toast
        } finally {
            setSavingEdit(false);
        }
    };

    const printReceipt = (payment) => {
        if (!paymentReceiptUrl) return;
        return printUrl(paymentReceiptUrl(payment), 'Payment Receipt');
    };

    const showActions = canEdit || !!paymentReceiptUrl;

    const handleConfirmDelete = async () => {
        if (!deleteTarget || !onDeletePayment) return;
        setDeleting(true);
        try {
            await onDeletePayment(deleteTarget.id);
            setDeleteTarget(null);
        } catch {
            // parent handles toast
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60 transition"
            onClick={(e) => { if (e.target === e.currentTarget && !editingPayment && !deleteTarget) onClose?.(); }}
        >
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-3xl border border-slate-200 dark:border-slate-800 overflow-hidden transform transition">
                {/* Header bar */}
                <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="flex items-center gap-2">
                        <Receipt className="w-5 h-5 text-indigo-500" />
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-white">{t(title)}</h3>
                    </div>
                    <button
                        onClick={onClose}
                        className="p-1.5 rounded-lg text-slate-400 dark:text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
                        aria-label={t('Close')}
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                <div className="px-6 py-5 max-h-[80vh] overflow-y-auto space-y-5">
                    {/* Company + Document header */}
                    <div className="flex items-start justify-between gap-4 pb-4 border-b border-slate-100 dark:border-slate-800">
                        {/* Company info */}
                        <div className="flex items-start gap-3">
                            {companyLogo ? (
                                <img
                                    src={companyLogo}
                                    alt={company?.name || 'Company'}
                                    className="w-12 h-12 rounded-lg object-cover border border-slate-200 dark:border-slate-700"
                                />
                            ) : (
                                <div className="w-12 h-12 rounded-lg bg-indigo-500 text-white flex items-center justify-center">
                                    <Building2 className="w-6 h-6" />
                                </div>
                            )}
                            <div>
                                <p className="text-sm font-bold text-slate-800 dark:text-white">{company?.name || 'Company'}</p>
                                {companyLocation && (
                                    <p className="text-xs text-slate-400 mt-0.5">{companyLocation}</p>
                                )}
                                <div className="flex flex-col mt-1">
                                    {company?.phone && (
                                        <span className="text-xs text-slate-400">{t('Phone: {v}', { v: company.phone })}</span>
                                    )}
                                    {company?.email && (
                                        <span className="text-xs text-slate-400">{t('Email: {v}', { v: company.email })}</span>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* Document badge */}
                        <div className="text-right">
                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400">
                                <FileText className="w-3.5 h-3.5" />
                                {t(documentLabel)}
                            </span>
                            <p className="text-base font-bold text-slate-800 dark:text-white mt-1.5 font-mono">{docNumber}</p>
                            {paymentStatusMeta && (
                                <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium mt-1 ${paymentStatusMeta.cls}`}>
                                    {t(paymentStatusMeta.label)}
                                </span>
                            )}
                        </div>
                    </div>

                    {/* Party + Document details grid */}
                    <div className="grid grid-cols-2 gap-4">
                        {/* Party card */}
                        <div className="rounded-xl border border-slate-200 dark:border-slate-700 p-4">
                            <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-400 uppercase mb-2.5">
                                <User className="w-3.5 h-3.5" />
                                {t(partyLabel)}
                            </div>
                            <p className="text-sm font-bold text-slate-700 dark:text-slate-200">{partyName}</p>
                            <div className="mt-1.5 space-y-0.5">
                                {party?.code && (
                                    <p className="text-xs text-slate-400">{t('Code: {v}', { v: party.code })}</p>
                                )}
                                {party?.phone && (
                                    <p className="text-xs text-slate-400">{t('Phone: {v}', { v: party.phone })}</p>
                                )}
                                {party?.email && (
                                    <p className="text-xs text-slate-400">{t('Email: {v}', { v: party.email })}</p>
                                )}
                                {party?.address && (
                                    <p className="text-xs text-slate-400">{party.address}</p>
                                )}
                            </div>
                        </div>

                        {/* Document details card */}
                        <div className="rounded-xl border border-slate-200 dark:border-slate-700 p-4">
                            <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-400 uppercase mb-2.5">
                                <FileText className="w-3.5 h-3.5" />
                                {t('{document} Details', { document: t(documentLabel) })}
                            </div>
                            <div className="space-y-1.5">
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-slate-400 flex items-center gap-1.5">
                                        <Hash className="w-3.5 h-3.5" />
                                        {t('{document} #', { document: t(documentLabel) })}
                                    </span>
                                    <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{docNumber}</span>
                                </div>
                                <div className="flex items-center justify-between text-sm">
                                    <span className="text-slate-400 flex items-center gap-1.5">
                                        <Calendar className="w-3.5 h-3.5" />
                                        {t(dateLabel)}
                                    </span>
                                    <span className="text-slate-700 dark:text-slate-200">{docDate ? formatDate(docDate) : '—'}</span>
                                </div>
                                {branch && (
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="text-slate-400">{t('Branch')}</span>
                                        <span className="text-slate-700 dark:text-slate-200">{branch.name || branch.code || '—'}</span>
                                    </div>
                                )}
                                {doc?.creator?.name && (
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="text-slate-400">{t('Created By')}</span>
                                        <span className="text-slate-700 dark:text-slate-200">{doc.creator.name}</span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Summary cards */}
                    {summary && (
                        <div className="grid grid-cols-3 gap-3">
                            <div className="rounded-lg bg-slate-50 dark:bg-slate-800 p-3 text-center">
                                <p className="text-xs text-slate-400 mb-1">{t('Grand Total')}</p>
                                <p className="text-sm font-bold text-slate-700 dark:text-slate-200">
                                    {formatCurrency(summary.grand_total, currencyCode)}
                                </p>
                            </div>
                            <div className="rounded-lg bg-green-50 dark:bg-green-900/20 p-3 text-center">
                                <p className="text-xs text-green-500 dark:text-green-400 mb-1">{refunds.length > 0 ? t('Net Paid') : t('Total Paid')}</p>
                                <p className="text-sm font-bold text-green-600 dark:text-green-400">
                                    {formatCurrency(totalPaidDisplay, currencyCode)}
                                </p>
                            </div>
                            <div className="rounded-lg bg-amber-50 dark:bg-amber-900/20 p-3 text-center">
                                <p className="text-xs text-amber-500 dark:text-amber-400 mb-1">{t('Balance Due')}</p>
                                <p className="text-sm font-bold text-amber-600 dark:text-amber-400">
                                    {formatCurrency(summary.balance_due, currencyCode)}
                                </p>
                            </div>
                        </div>
                    )}

                    {/* Payment records table */}
                    <div>
                        <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-400 uppercase mb-2.5">
                            <CreditCard className="w-3.5 h-3.5" />
                            {t('Payment Records')}
                        </div>

                        {loading ? (
                            <div className="text-center py-10 text-sm text-slate-400">{t('Loading payment records...')}</div>
                        ) : payments.length > 0 || refunds.length > 0 ? (
                            <div className="overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-700">
                                <table className="w-full text-sm">
                                    <thead className="bg-slate-50 dark:bg-slate-800">
                                        <tr>
                                            <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Payment No')}</th>
                                            <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Date')}</th>
                                            <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Method')}</th>
                                            <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Reference')}</th>
                                            <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Recorded By')}</th>
                                            {showCollectedBy && (
                                                <th className="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Collected By')}</th>
                                            )}
                                            <th className="px-3 py-2.5 text-right text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Amount')}</th>
                                            {showActions && (
                                                <th className="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Actions')}</th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {payments.map((payment) => (
                                            <React.Fragment key={payment.id}>
                                                <tr className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                                    <td className="px-3 py-2.5 font-mono text-xs text-slate-700 dark:text-slate-200">
                                                        {payment.payment_no || `#${payment.id}`}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                        {formatDate(payment.payment_date)}
                                                    </td>
                                                    <td className="px-3 py-2.5">
                                                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400">
                                                            {t(PAYMENT_METHOD_LABELS[payment.payment_method] || payment.payment_method)}
                                                        </span>
                                                        {payment.payment_account && (
                                                            <div className="text-[11px] text-slate-400 mt-0.5">→ {payment.payment_account.name}</div>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                        {payment.reference_no || '—'}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                        {payment.creator?.name || t('System')}
                                                    </td>
                                                    {showCollectedBy && (
                                                        <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                            {payment.collector?.name || '—'}
                                                        </td>
                                                    )}
                                                    <td className="px-3 py-2.5 text-right font-medium text-green-600 dark:text-green-400">
                                                        {formatCurrency(payment.amount, currencyCode)}
                                                        {parseFloat(payment.change_given) > 0 && (
                                                            <div className="text-[11px] font-normal text-slate-400">
                                                                {t('Tendered {a} · Change {b}', { a: formatCurrency(payment.tendered_amount, currencyCode), b: formatCurrency(payment.change_given, currencyCode) })}
                                                            </div>
                                                        )}
                                                    </td>
                                                    {showActions && (
                                                        <td className="px-3 py-2.5">
                                                            <div className="flex items-center justify-center gap-1">
                                                                {paymentReceiptUrl && (
                                                                    <button
                                                                        onClick={() => printReceipt(payment)}
                                                                        className="p-1.5 rounded-lg text-emerald-500 hover:bg-emerald-50 dark:hover:bg-emerald-900/30 transition"
                                                                        title={t('Print / download receipt')}
                                                                    >
                                                                        <Printer className="w-3.5 h-3.5" />
                                                                    </button>
                                                                )}
                                                                {canEdit && (
                                                                    <>
                                                                        <button
                                                                            onClick={() => handleStartEdit(payment)}
                                                                            className="p-1.5 rounded-lg text-indigo-500 hover:bg-indigo-50 dark:hover:bg-indigo-900/30 transition"
                                                                            title={t('Edit payment')}
                                                                        >
                                                                            <Pencil className="w-3.5 h-3.5" />
                                                                        </button>
                                                                        <button
                                                                            onClick={() => setDeleteTarget(payment)}
                                                                            className="p-1.5 rounded-lg text-red-500 hover:bg-red-50 dark:hover:bg-red-900/30 transition"
                                                                            title={t('Delete payment')}
                                                                        >
                                                                            <Trash2 className="w-3.5 h-3.5" />
                                                                        </button>
                                                                    </>
                                                                )}
                                                            </div>
                                                        </td>
                                                    )}
                                                </tr>
                                                {/* Inline edit row */}
                                                {editingPayment?.id === payment.id && (
                                                    <tr className="bg-indigo-50/50 dark:bg-indigo-900/10">
                                                        <td colSpan={6 + (showCollectedBy ? 1 : 0) + (showActions ? 1 : 0)} className="px-3 py-4">
                                                            <div className="space-y-3">
                                                                <div className="flex items-center gap-1.5 text-xs font-semibold text-indigo-600 dark:text-indigo-400 uppercase">
                                                                    <Pencil className="w-3.5 h-3.5" />
                                                                    {t('Edit Payment — {no}', { no: payment.payment_no || `#${payment.id}` })}
                                                                </div>
                                                                <div className="grid grid-cols-2 gap-3">
                                                                    <div>
                                                                        <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Payment Date')}</label>
                                                                        <DateChooser
                                                                            value={editForm.payment_date}
                                                                            onChange={(val) => setEditForm((d) => ({ ...d, payment_date: val }))}
                                                                            placeholder={t('Select payment date')}
                                                                            buttonClassName={inputCls}
                                                                        />
                                                                    </div>
                                                                    <div>
                                                                        <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Amount')}</label>
                                                                        <input
                                                                            type="number"
                                                                            step="0.01"
                                                                            min="0"
                                                                            value={editForm.amount}
                                                                            onChange={(e) => setEditForm((d) => ({ ...d, amount: e.target.value }))}
                                                                            className={inputCls}
                                                                            placeholder="0.00"
                                                                        />
                                                                    </div>
                                                                </div>
                                                                <div className="grid grid-cols-2 gap-3">
                                                                    <div>
                                                                        <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Payment Method')}</label>
                                                                        <select
                                                                            value={editForm.payment_method}
                                                                            onChange={(e) => setEditForm((d) => ({ ...d, payment_method: e.target.value }))}
                                                                            className={inputCls}
                                                                        >
                                                                            <option value="CASH">{t('Cash')}</option>
                                                                            <option value="BANK_TRANSFER">{t('Bank Transfer')}</option>
                                                                            <option value="CHEQUE">{t('Cheque')}</option>
                                                                            <option value="MOBILE_MONEY">{t('Mobile Money')}</option>
                                                                            <option value="CASH_UNLINKED">{t('Cash (Unlinked)')}</option>
                                                                        </select>
                                                                    </div>
                                                                    {paymentAccounts.length > 0 && (
                                                                        <div>
                                                                            <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Payment Account')}</label>
                                                                            <select
                                                                                value={editForm.payment_account_id}
                                                                                onChange={(e) => setEditForm((d) => ({ ...d, payment_account_id: e.target.value }))}
                                                                                className={inputCls}
                                                                            >
                                                                                <option value="">{t('None — link later')}</option>
                                                                                {paymentAccounts.map((a) => (
                                                                                    <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                                                                ))}
                                                                            </select>
                                                                        </div>
                                                                    )}
                                                                    <div>
                                                                        <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Reference No')}</label>
                                                                        <input
                                                                            type="text"
                                                                            value={editForm.reference_no}
                                                                            onChange={(e) => setEditForm((d) => ({ ...d, reference_no: e.target.value }))}
                                                                            className={inputCls}
                                                                            placeholder={t('Optional')}
                                                                        />
                                                                    </div>
                                                                    {showCollectedBy && (
                                                                        <div>
                                                                            <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Collected By')}</label>
                                                                            <select
                                                                                value={editForm.collected_by}
                                                                                onChange={(e) => setEditForm((d) => ({ ...d, collected_by: e.target.value }))}
                                                                                className={inputCls}
                                                                            >
                                                                                <option value="">{t('Not recorded')}</option>
                                                                                {collectorUsers.map((u) => (
                                                                                    <option key={u.id} value={u.id}>{u.name}</option>
                                                                                ))}
                                                                            </select>
                                                                        </div>
                                                                    )}
                                                                </div>
                                                                <div>
                                                                    <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Notes')}</label>
                                                                    <textarea
                                                                        value={editForm.notes}
                                                                        onChange={(e) => setEditForm((d) => ({ ...d, notes: e.target.value }))}
                                                                        className={inputCls}
                                                                        rows={2}
                                                                        placeholder={t('Optional')}
                                                                    />
                                                                </div>
                                                                <div className="flex flex-wrap items-center justify-end gap-2 pt-1">
                                                                    <button
                                                                        onClick={handleCancelEdit}
                                                                        className="px-3 py-1.5 rounded-lg text-xs font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                                                                    >
                                                                        {t('Cancel')}
                                                                    </button>
                                                                    <button
                                                                        onClick={handleSaveEdit}
                                                                        disabled={savingEdit}
                                                                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 transition"
                                                                    >
                                                                        <Save className="w-3.5 h-3.5" />
                                                                        {savingEdit ? t('Saving...') : t('Save Changes')}
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                )}
                                            </React.Fragment>
                                        ))}
                                        {/* Refunds paid back against this document — negative rows so the
                                            list reconciles to the net amount_paid. */}
                                        {refunds.map((refund) => (
                                            <tr key={`refund-${refund.id}`} className="bg-red-50/50 dark:bg-red-900/10">
                                                <td className="px-3 py-2.5 font-mono text-xs text-red-700 dark:text-red-300">
                                                    {refund.refund_no || `RF-${refund.id}`}
                                                </td>
                                                <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                    {formatDate(refund.refund_date)}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300">
                                                        {t('Refund · {method}', { method: t(PAYMENT_METHOD_LABELS[refund.payment_method] || refund.payment_method) })}
                                                    </span>
                                                    {refund.status && refund.status !== 'PAID' && (
                                                        <span className="ml-1 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                                                            {t(refund.status)}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                    {refund.sales_return?.return_number || refund.reference_no || '—'}
                                                </td>
                                                <td className="px-3 py-2.5 text-slate-600 dark:text-slate-300">
                                                    {refund.creator?.name || t('System')}
                                                </td>
                                                {showCollectedBy && <td className="px-3 py-2.5 text-slate-400">—</td>}
                                                <td className="px-3 py-2.5 text-right font-medium text-red-600 dark:text-red-400">
                                                    −{formatCurrency(refund.amount, currencyCode)}
                                                </td>
                                                {showActions && <td />}
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot className="bg-slate-50 dark:bg-slate-800">
                                        <tr>
                                            <td colSpan={5 + (showCollectedBy ? 1 : 0) + (canEdit ? 1 : 0)} className="px-3 py-2.5 text-right text-sm font-semibold text-slate-600 dark:text-slate-300">
                                                {refunds.length > 0 ? t('Collected') : t('Total Paid')}
                                            </td>
                                            <td className="px-3 py-2.5 text-right text-sm font-bold text-green-600 dark:text-green-400">
                                                {formatCurrency(totalPaidFromRecords, currencyCode)}
                                            </td>
                                            {canEdit && <td />}
                                        </tr>
                                        {refunds.length > 0 && (
                                            <>
                                                <tr>
                                                    <td colSpan={5 + (showCollectedBy ? 1 : 0) + (canEdit ? 1 : 0)} className="px-3 py-2.5 text-right text-sm font-semibold text-slate-600 dark:text-slate-300">
                                                        {t('Refunded')}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right text-sm font-bold text-red-600 dark:text-red-400">
                                                        −{formatCurrency(totalRefunded, currencyCode)}
                                                    </td>
                                                    {canEdit && <td />}
                                                </tr>
                                                <tr>
                                                    <td colSpan={5 + (showCollectedBy ? 1 : 0) + (canEdit ? 1 : 0)} className="px-3 py-2.5 text-right text-sm font-semibold text-slate-700 dark:text-slate-200">
                                                        {t('Net Collected')}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right text-sm font-bold text-green-600 dark:text-green-400">
                                                        {formatCurrency(totalPaidDisplay, currencyCode)}
                                                    </td>
                                                    {canEdit && <td />}
                                                </tr>
                                            </>
                                        )}
                                    </tfoot>
                                </table>
                            </div>
                        ) : (
                            <div className="text-center py-10 text-sm text-slate-400">
                                {t('No payment records found.')}
                            </div>
                        )}
                    </div>
                </div>

                {/* Footer */}
                <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 flex items-center justify-end">
                    <button
                        onClick={onClose}
                        className="px-4 py-2 rounded-lg text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                    >
                        {t('Close')}
                    </button>
                </div>

                {/* Delete confirmation overlay */}
                {deleteTarget && (
                    <div className="absolute inset-0 z-10 flex items-center justify-center bg-slate-950/40 rounded-2xl">
                        <div className="bg-white dark:bg-slate-900 rounded-xl shadow-2xl border border-slate-200 dark:border-slate-800 w-full max-w-sm mx-4 p-5">
                            <div className="flex items-start gap-3">
                                <div className="flex-shrink-0 w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center">
                                    <AlertTriangle className="w-5 h-5 text-red-600 dark:text-red-400" />
                                </div>
                                <div className="flex-1">
                                    <h4 className="text-sm font-bold text-slate-800 dark:text-white">{t('Delete Payment')}</h4>
                                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                        {t('Are you sure you want to delete payment {no} ({amount})? This will recalculate the document totals and cannot be undone.', { no: deleteTarget.payment_no || `#${deleteTarget.id}`, amount: formatCurrency(deleteTarget.amount, currencyCode) })}
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-end gap-2 mt-4">
                                <button
                                    onClick={() => setDeleteTarget(null)}
                                    disabled={deleting}
                                    className="px-3 py-1.5 rounded-lg text-xs font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                                >
                                    {t('Cancel')}
                                </button>
                                <button
                                    onClick={handleConfirmDelete}
                                    disabled={deleting}
                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium text-white bg-red-600 hover:bg-red-700 disabled:opacity-50 transition"
                                >
                                    <Trash2 className="w-3.5 h-3.5" />
                                    {deleting ? t('Deleting...') : t('Delete Payment')}
                                </button>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
