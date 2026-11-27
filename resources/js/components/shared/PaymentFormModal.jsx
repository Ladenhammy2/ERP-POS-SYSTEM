import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { X, Building2, User, FileText, Calendar, Hash, CreditCard, Receipt, Save, Wallet } from 'lucide-react';
import { useCurrencyFormatter, useDateFormatter, DateChooser, useCompanySettings } from './index';
import { useEnabledModules } from '../../navigation/enabledModules';
import { useT } from './LocaleProvider';

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: 'Unpaid', cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: 'Partially Paid', cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: 'Paid', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

/**
 * Shared payment form modal — mirrors PaymentViewModal styling (company header,
 * party card, document details card, summary cards) but renders a payment entry
 * form instead of a records table.
 *
 * Props:
 *   isOpen       : boolean
 *   onClose      : () => void
 *   title        : string (modal title)
 *   company      : company object from useCompanySettings()
 *   document     : the sale or purchase order object
 *   summary      : { grand_total, total_paid, balance_due, payment_status }
 *   currencyCode : string
 *   config       : {
 *     partyLabel         : 'Customer' | 'Supplier',
 *     partyField         : 'customer' | 'supplier',
 *     documentLabel      : 'Invoice' | 'Purchase Order',
 *     documentNumberField: 'invoice_no' | 'po_number',
 *     dateField          : 'sale_date' | 'order_date',
 *     dateLabel          : 'Sale Date' | 'Order Date',
 *     branchField        : 'branch' | null,
 *   }
 *   onSave       : (paymentData) => Promise  // called to record the payment
 *   saving       : boolean
 *   defaultDate  : string (YYYY-MM-DD) — initial payment date
 *   allowChange  : boolean — when true, cash payments above the balance due
 *                  show a "Change Due" preview (the backend caps the applied
 *                  amount and records the excess as change given)
 */
export default function PaymentFormModal({
    isOpen,
    onClose,
    title = 'Add Payment',
    company,
    document: doc,
    summary = null,
    currencyCode = '',
    config = {},
    onSave,
    saving = false,
    defaultDate = '',
    allowChange = false,
}) {
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const { exchangeRates, convertToBase, convertFromBase } = useCompanySettings();
    const t = useT();
    const [tenderCurrency, setTenderCurrency] = useState('');
    const [tenderAmount, setTenderAmount] = useState('');
    const [form, setForm] = useState({
        payment_date: '',
        amount: '',
        payment_method: 'CASH',
        payment_account_id: '',
        reference_no: '',
        collected_by: '',
        notes: '',
    });
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const [paymentMethodDefaults, setPaymentMethodDefaults] = useState({});
    const [collectorUsers, setCollectorUsers] = useState([]);
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;
    const showCollectedBy = config.showCollectedBy ?? false;

    const secondaryCurrencies = Object.keys(exchangeRates || {}).filter((code) => code !== currencyCode);

    useEffect(() => {
        if (isOpen) {
            setTenderCurrency(currencyCode);
            setTenderAmount('');
            setForm({
                payment_date: defaultDate,
                amount: '',
                payment_method: 'CASH',
                payment_account_id: '',
                reference_no: '',
                collected_by: '',
                notes: '',
            });
            if (accountingEnabled) {
                axios.get('accounting/api/payment-accounts')
                    .then((res) => setPaymentAccounts(res.data.data || []))
                    .catch(() => setPaymentAccounts([]));
                axios.get('accounting/api/payment-accounts/method-defaults')
                    .then((res) => setPaymentMethodDefaults(res.data.data || {}))
                    .catch(() => setPaymentMethodDefaults({}));
            }
            if (showCollectedBy) {
                axios.get('api/users/search')
                    .then((res) => setCollectorUsers(res.data.data || []))
                    .catch(() => setCollectorUsers([]));
            }
        }
    }, [isOpen, defaultDate, accountingEnabled, showCollectedBy]);

    // "Payment Account" defaults to the method's tender.* mapped account
    // (cash → cash on hand) once the mappings arrive — never overwrites an
    // explicit user pick.
    useEffect(() => {
        if (isOpen && form.payment_method && !form.payment_account_id) {
            const def = paymentMethodDefaults[form.payment_method];
            if (def) setForm((d) => ({ ...d, payment_account_id: def }));
        }
    }, [isOpen, form.payment_method, form.payment_account_id, paymentMethodDefaults]);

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

    const totalPaidDisplay = summary?.total_paid ?? summary?.amount_paid ?? 0;
    const balanceDue = summary?.balance_due != null ? parseFloat(summary.balance_due) : null;
    const enteredAmount = parseFloat(form.amount) || 0;
    const changeDue = allowChange && (form.payment_method === 'CASH' || form.payment_method === 'CASH_UNLINKED') && balanceDue !== null
        ? Math.max(0, enteredAmount - balanceDue)
        : 0;

    const companyLogo = company?.logo_path;
    const companyLocation = [
        company?.city,
        company?.state,
        company?.country,
    ].filter(Boolean).join(', ');

    const handleSave = () => {
        const amount = parseFloat(form.amount);
        if (!amount || amount <= 0) return;
        const payload = {
            ...form,
            amount,
            tendered_amount: amount,
            currency_code: (tenderCurrency && tenderCurrency !== currencyCode) ? tenderCurrency : null,
            foreign_amount: (tenderCurrency && tenderCurrency !== currencyCode) ? (parseFloat(tenderAmount) || null) : null,
        };
        onSave?.(payload);
    };

    const set = (key) => (e) => setForm((d) => ({ ...d, [key]: e.target.value }));

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60 transition"
            onClick={(e) => { if (e.target === e.currentTarget) onClose?.(); }}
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
                                <p className="text-xs text-green-500 dark:text-green-400 mb-1">{t('Total Paid')}</p>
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

                    {/* Payment form */}
                    <div>
                        <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-400 uppercase mb-2.5">
                            <CreditCard className="w-3.5 h-3.5" />
                            {t('Payment Details')}
                        </div>

                        <div className="rounded-xl border border-slate-200 dark:border-slate-700 p-4 space-y-3">
                            {secondaryCurrencies.length > 0 && (
                                <div>
                                    <label className="block text-xs font-semibold text-slate-500 dark:text-slate-400 mb-1.5 uppercase tracking-wider">
                                        {t('Payment Currency')}
                                    </label>
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setTenderCurrency(currencyCode);
                                                setTenderAmount('');
                                                setForm((d) => ({ ...d, amount: '' }));
                                            }}
                                            className={`px-3 py-1.5 text-xs font-semibold rounded-lg border transition ${
                                                tenderCurrency === currencyCode
                                                    ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 shadow-sm'
                                                    : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400'
                                            }`}
                                        >
                                            {currencyCode} ({t('Base')})
                                        </button>
                                        {secondaryCurrencies.map((code) => (
                                            <button
                                                key={code}
                                                type="button"
                                                onClick={() => {
                                                    setTenderCurrency(code);
                                                    setTenderAmount('');
                                                    setForm((d) => ({ ...d, amount: '' }));
                                                }}
                                                className={`px-3 py-1.5 text-xs font-semibold rounded-lg border transition ${
                                                    tenderCurrency === code
                                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 shadow-sm'
                                                        : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400'
                                                }`}
                                            >
                                                {code}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Payment Date')}</label>
                                    <DateChooser
                                        value={form.payment_date}
                                        onChange={(val) => setForm((d) => ({ ...d, payment_date: val }))}
                                        placeholder={t('Select payment date')}
                                        buttonClassName={inputCls}
                                    />
                                </div>
                                <div>
                                    <div className="flex justify-between items-center mb-1">
                                        <label className="block text-xs font-medium text-slate-500 dark:text-slate-400">
                                            {t('Amount')} ({tenderCurrency || currencyCode})
                                        </label>
                                        {tenderCurrency && tenderCurrency !== currencyCode && (
                                            <span className="text-xs text-indigo-600 dark:text-indigo-400 font-medium">
                                                ≈ {formatCurrency(form.amount || 0, currencyCode)}
                                            </span>
                                        )}
                                    </div>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={tenderCurrency && tenderCurrency !== currencyCode ? tenderAmount : form.amount}
                                        onChange={(e) => {
                                            const val = e.target.value;
                                            if (tenderCurrency && tenderCurrency !== currencyCode) {
                                                setTenderAmount(val);
                                                const base = convertToBase(val, tenderCurrency);
                                                setForm((d) => ({ ...d, amount: val ? String(base.toFixed(2)) : '' }));
                                            } else {
                                                setForm((d) => ({ ...d, amount: val }));
                                                setTenderAmount(val);
                                            }
                                        }}
                                        className={inputCls}
                                        placeholder="0.00"
                                    />
                                    {tenderCurrency && tenderCurrency !== currencyCode && (
                                        <p className="text-[11px] text-gray-500 dark:text-slate-400 mt-1">
                                            1 {currencyCode} = {exchangeRates[tenderCurrency]?.base_to_rate || '?'} {tenderCurrency}
                                        </p>
                                    )}
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Payment Method')}</label>
                                    <select
                                        value={form.payment_method}
                                        onChange={(e) => setForm((d) => ({ ...d, payment_method: e.target.value, payment_account_id: paymentMethodDefaults[e.target.value] ?? '' }))}
                                        className={inputCls}
                                    >
                                        <option value="CASH">{t('Cash')}</option>
                                        <option value="BANK_TRANSFER">{t('Bank Transfer')}</option>
                                        <option value="CHEQUE">{t('Cheque')}</option>
                                        <option value="MOBILE_MONEY">{t('Mobile Money')}</option>
                                        <option value="CASH_UNLINKED">{t('Cash (Unlinked)')}</option>
                                        {partyField === 'customer' && party?.id && (
                                            <option value="STORE_CREDIT">{t('Store Credit')}</option>
                                        )}
                                    </select>
                                </div>
                                {form.payment_method === 'STORE_CREDIT' && (
                                <div className="col-span-2 rounded-lg border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/20 px-3 py-2 text-xs text-indigo-700 dark:text-indigo-300">
                                    {t('Redeems held store credit — balance: {amount}. No cash enters a drawer.', { amount: formatCurrency(party?.credit_balance ?? 0, currencyCode) })}
                                </div>
                                )}
                                {accountingEnabled && form.payment_method !== 'STORE_CREDIT' && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">
                                        <Wallet className="w-3 h-3 inline me-1 -mt-0.5" />
                                        {t('Payment Account')}
                                    </label>
                                    <select
                                        value={form.payment_account_id}
                                        onChange={set('payment_account_id')}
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
                                        value={form.reference_no}
                                        onChange={set('reference_no')}
                                        className={inputCls}
                                        placeholder={t('Optional')}
                                    />
                                </div>
                                {showCollectedBy && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Collected By')}</label>
                                    <select
                                        value={form.collected_by}
                                        onChange={set('collected_by')}
                                        className={inputCls}
                                    >
                                        <option value="">{t('Me (current user)')}</option>
                                        {collectorUsers.map((u) => (
                                            <option key={u.id} value={u.id}>{u.name}</option>
                                        ))}
                                    </select>
                                </div>
                                )}
                            </div>
                            {changeDue > 0 && (
                                <div className="flex items-center justify-between p-2.5 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg">
                                    <span className="text-xs text-emerald-700 dark:text-emerald-400 font-medium">{t('Change Due')}</span>
                                    <span className="text-sm font-bold text-emerald-700 dark:text-emerald-400">
                                        {formatCurrency(changeDue, currencyCode)}
                                    </span>
                                </div>
                            )}
                            <div>
                                <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">{t('Notes')}</label>
                                <textarea
                                    value={form.notes}
                                    onChange={set('notes')}
                                    className={inputCls}
                                    rows={2}
                                    placeholder={t('Optional')}
                                />
                            </div>
                        </div>
                    </div>
                </div>

                {/* Footer */}
                <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 flex flex-wrap items-center justify-end gap-2">
                    <button
                        onClick={onClose}
                        className="px-4 py-2 rounded-lg text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                    >
                        {t('Cancel')}
                    </button>
                    <button
                        onClick={handleSave}
                        disabled={saving}
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 transition"
                    >
                        <Save className="w-4 h-4" />
                        {saving ? t('Saving...') : t('Record Payment')}
                    </button>
                </div>
            </div>
        </div>
    );
}
