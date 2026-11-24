import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, Plus, Trash2, Banknote } from 'lucide-react';
import {
    Button, FormLabel, FormSection, AsyncSelect, useToast, useCurrencyFormatter, useIdempotentSubmit, useT,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const emptyPayment = () => ({ method: 'CASH', amount: '', reference_no: '', date: new Date().toISOString().slice(0, 10) });

export default function RepairBillingPage({ permissions = [], job, onBack }) {
    const toast = useToast();
    const t = useT();
    const PAYMENT_METHODS = [
        { value: 'CASH', label: t('Cash') },
        { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
        { value: 'CHEQUE', label: t('Cheque') },
        { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    ];
    const { formatCurrency } = useCurrencyFormatter();
    // One key per billing attempt — a double-click or retry replays the
    // same invoice instead of billing the job twice.
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const [detail, setDetail] = useState(null);
    const [saving, setSaving] = useState(false);
    const [extraItems, setExtraItems] = useState([]);
    const [excluded, setExcluded] = useState([]);
    const [charges, setCharges] = useState({ labor: '', diagnostic: '' });
    const [payments, setPayments] = useState([emptyPayment()]);
    const [meta, setMeta] = useState({
        due_date: '', notes: '',
        invoice_discount_type: 'NONE', invoice_discount_value: 0, order_tax_rate: 0,
    });

    useEffect(() => {
        axios.get(`repair/api/job-sheets/${job.id}`).then((r) => {
            setDetail(r.data.data);
            setCharges((c) => ({ ...c, labor: r.data.data.estimated_charge || '' }));
        }).catch(() => toast.error(t('Failed to load job sheet')));
    }, [job.id]);

    const jobParts = useMemo(
        () => (detail?.parts || []).filter((p) => ['estimated', 'allocated'].includes(p.status) && !excluded.includes(p.id)),
        [detail, excluded]
    );

    const partsTotal = jobParts.reduce((t, p) => t + (parseFloat(p.quantity) || 0) * (parseFloat(p.unit_price) || 0), 0);
    const extraTotal = extraItems.reduce((t, i) => t + (parseFloat(i.quantity) || 0) * (parseFloat(i.unit_price) || 0), 0);
    const chargesTotal = (parseFloat(charges.labor) || 0) + (parseFloat(charges.diagnostic) || 0);
    const subtotal = partsTotal + extraTotal + chargesTotal;
    const discount = meta.invoice_discount_type === 'PERCENTAGE'
        ? subtotal * ((parseFloat(meta.invoice_discount_value) || 0) / 100)
        : meta.invoice_discount_type === 'FIXED' ? Math.min(subtotal, parseFloat(meta.invoice_discount_value) || 0) : 0;
    const tax = (subtotal - discount) * ((parseFloat(meta.order_tax_rate) || 0) / 100);
    const grandTotal = subtotal - discount + tax;
    // Deposits held on the job settle the invoice first — only the
    // remainder needs fresh payments.
    const depositsHeld = (detail?.deposits || []).reduce((t, d) => t + (parseFloat(d.balance) || 0), 0);
    const depositApplied = Math.min(depositsHeld, Math.max(0, grandTotal));
    const paid = payments.reduce((t, p) => t + (parseFloat(p.amount) || 0), 0);

    const submit = () => guard(async () => {
        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                items: extraItems.map((i) => ({
                    product_id: i.product_id, quantity: i.quantity, unit_price: i.unit_price,
                    discount_type: 'NONE', discount_value: 0, tax_rate: i.tax_rate || 0,
                })),
                charges: [
                    charges.labor ? { kind: 'labor', amount: charges.labor } : null,
                    charges.diagnostic ? { kind: 'diagnostic', amount: charges.diagnostic } : null,
                ].filter(Boolean),
                payments: payments.filter((p) => parseFloat(p.amount) > 0),
                exclude_part_ids: excluded,
                ...meta,
            };
            const res = await axios.post(`repair/api/job-sheets/${job.id}/invoice`, payload);
            rotateRequestId();
            toast.success(res.data.message || t('Invoice created'));
            onBack();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Invoice creation failed'));
        } finally {
            setSaving(false);
        }
    });

    if (!detail) return <div className="text-gray-500 dark:text-slate-400">{t('Loading job sheet…')}</div>;

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <Button variant="secondary" size="sm" icon={ArrowLeft} onClick={onBack}>{t('Back')}</Button>
                <div>
                    <h3 className="text-lg font-semibold text-gray-800 dark:text-white">{t('Invoice')} — {detail.job_sheet_no}</h3>
                    <p className="text-sm text-gray-500 dark:text-slate-400">
                        {detail.customer?.name} · {[detail.brand?.name, detail.deviceModel?.name].filter(Boolean).join(' ')} {detail.serial_imei ? `· ${detail.serial_imei}` : ''}
                    </p>
                </div>
            </div>

            <FormSection title={t('Service Charges')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Labor Charge')}</FormLabel>
                        <input type="number" min="0" step="0.01" className={`${inputCls} mt-1.5`} value={charges.labor} onChange={(e) => setCharges({ ...charges, labor: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Diagnostic Fee')}</FormLabel>
                        <input type="number" min="0" step="0.01" className={`${inputCls} mt-1.5`} value={charges.diagnostic} onChange={(e) => setCharges({ ...charges, diagnostic: e.target.value })} />
                    </div>
                </div>
            </FormSection>

            <FormSection title={t('Allocated Parts (deducted from stock on invoice)')}>
                {!jobParts.length && <p className="text-sm text-gray-500">{t('No allocated parts on this job.')}</p>}
                {!!jobParts.length && (
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-left text-gray-500 dark:text-slate-400"><th className="py-1">{t('Part')}</th><th className="py-1 text-right">{t('Qty')}</th><th className="py-1 text-right">{t('Price')}</th><th className="py-1 text-right">{t('Line')}</th><th className="w-10"></th></tr>
                        </thead>
                        <tbody>
                            {jobParts.map((p) => (
                                <tr key={p.id} className="border-t border-gray-100 dark:border-slate-700">
                                    <td className="py-1.5">{p.product?.name}</td>
                                    <td className="py-1.5 text-right">{p.quantity}</td>
                                    <td className="py-1.5 text-right">{formatCurrency(p.unit_price)}</td>
                                    <td className="py-1.5 text-right">{formatCurrency(p.quantity * p.unit_price)}</td>
                                    <td className="py-1.5 text-right">
                                        <button type="button" title={t('Not used — exclude from invoice')} onClick={() => setExcluded([...excluded, p.id])} className="text-red-500 hover:text-red-700"><Trash2 className="w-4 h-4" /></button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
                {!!excluded.length && (
                    <p className="text-xs text-amber-600 mt-2">{t('{n} allocated part(s) excluded — they stay allocated on the job.', { n: excluded.length })}</p>
                )}
            </FormSection>

            <FormSection title={t('Additional Items')}>
                <div className="max-w-md">
                    <AsyncSelect
                        value=""
                        onChange={(v, item) => item && setExtraItems([...extraItems, { product_id: item.id, quantity: 1, unit_price: item.selling_price || 0, tax_rate: 0, product: item }])}
                        endpoint="repair/api/lookup/products"
                        itemLabel={(p) => `${p.name} (${p.sku})`}
                        itemSublabel={(p) => p.track_stock ? `${t('In stock:')} ${p.available_qty}` : t('Service')}
                        placeholder={t('Add retail item or extra part…')}
                    />
                </div>
                {!!extraItems.length && (
                    <table className="w-full mt-3 text-sm">
                        <tbody>
                            {extraItems.map((i, x) => (
                                <tr key={x} className="border-t border-gray-100 dark:border-slate-700">
                                    <td className="py-1.5">{i.product?.name}</td>
                                    <td className="py-1.5 w-24"><input type="number" min="0.01" step="0.01" className={`${inputCls} text-right`} value={i.quantity} onChange={(e) => { const n = [...extraItems]; n[x] = { ...n[x], quantity: e.target.value }; setExtraItems(n); }} /></td>
                                    <td className="py-1.5 w-32"><input type="number" min="0" step="0.01" className={`${inputCls} text-right`} value={i.unit_price} onChange={(e) => { const n = [...extraItems]; n[x] = { ...n[x], unit_price: e.target.value }; setExtraItems(n); }} /></td>
                                    <td className="py-1.5 w-10 text-right"><button type="button" onClick={() => setExtraItems(extraItems.filter((_, y) => y !== x))} className="text-red-500"><Trash2 className="w-4 h-4" /></button></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </FormSection>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <FormSection title={t('Discounts, Tax & Payment')}>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <FormLabel>{t('Invoice Discount')}</FormLabel>
                            <select className={`${inputCls} mt-1.5`} value={meta.invoice_discount_type} onChange={(e) => setMeta({ ...meta, invoice_discount_type: e.target.value })}>
                                <option value="NONE">{t('None')}</option><option value="FIXED">{t('Fixed')}</option><option value="PERCENTAGE">{t('Percentage')}</option>
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Discount Value')}</FormLabel>
                            <input type="number" min="0" step="0.01" className={`${inputCls} mt-1.5`} value={meta.invoice_discount_value} onChange={(e) => setMeta({ ...meta, invoice_discount_value: e.target.value })} disabled={meta.invoice_discount_type === 'NONE'} />
                        </div>
                        <div>
                            <FormLabel>{t('Order Tax %')}</FormLabel>
                            <input type="number" min="0" max="100" step="0.01" className={`${inputCls} mt-1.5`} value={meta.order_tax_rate} onChange={(e) => setMeta({ ...meta, order_tax_rate: e.target.value })} />
                        </div>
                        <div>
                            <FormLabel>{t('Payment Due Date')}</FormLabel>
                            <input type="date" className={`${inputCls} mt-1.5`} value={meta.due_date} onChange={(e) => setMeta({ ...meta, due_date: e.target.value })} />
                        </div>
                    </div>

                    <div className="mt-4 space-y-2">
                        <div className="flex items-center justify-between">
                            <FormLabel>{t('Payments')}</FormLabel>
                            <Button variant="secondary" size="sm" icon={Plus} onClick={() => setPayments([...payments, emptyPayment()])}>{t('Add')}</Button>
                        </div>
                        {payments.map((p, i) => (
                            <div key={i} className="grid grid-cols-12 gap-2 items-center">
                                <select className={`${inputCls} col-span-4`} value={p.method} onChange={(e) => { const n = [...payments]; n[i] = { ...n[i], method: e.target.value }; setPayments(n); }}>
                                    {PAYMENT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                                </select>
                                <input type="number" min="0" step="0.01" placeholder={t('Amount')} className={`${inputCls} col-span-4`} value={p.amount} onChange={(e) => { const n = [...payments]; n[i] = { ...n[i], amount: e.target.value }; setPayments(n); }} />
                                <input placeholder={t('Ref')} className={`${inputCls} col-span-3`} value={p.reference_no} onChange={(e) => { const n = [...payments]; n[i] = { ...n[i], reference_no: e.target.value }; setPayments(n); }} />
                                <button type="button" className="col-span-1 text-red-500" onClick={() => setPayments(payments.filter((_, y) => y !== i))}><Trash2 className="w-4 h-4" /></button>
                            </div>
                        ))}
                    </div>
                </FormSection>

                <FormSection title={t('Summary')}>
                    <div className="space-y-2 text-sm">
                        <div className="flex justify-between"><span className="text-gray-500">{t('Subtotal')}</span><span className="font-medium">{formatCurrency(subtotal)}</span></div>
                        <div className="flex justify-between"><span className="text-gray-500">{t('Discount')}</span><span className="font-medium">-{formatCurrency(discount)}</span></div>
                        <div className="flex justify-between"><span className="text-gray-500">{t('Tax')}</span><span className="font-medium">{formatCurrency(tax)}</span></div>
                        <div className="flex justify-between border-t border-gray-200 dark:border-slate-700 pt-2 text-base"><span className="font-semibold">{t('Grand Total')}</span><span className="font-bold">{formatCurrency(grandTotal)}</span></div>
                        {depositApplied > 0 && (
                            <div className="flex justify-between"><span className="text-gray-500">{t('Deposits applied')}</span><span className="font-medium text-indigo-600">-{formatCurrency(depositApplied)}</span></div>
                        )}
                        <div className="flex justify-between"><span className="text-gray-500">{t('Paid now')}</span><span className="font-medium text-emerald-600">{formatCurrency(paid)}</span></div>
                        <div className="flex justify-between"><span className="text-gray-500">{t('Balance')}</span><span className="font-medium text-red-500">{formatCurrency(Math.max(0, grandTotal - depositApplied - paid))}</span></div>
                    </div>
                </FormSection>
            </div>

            <div className="flex justify-end gap-2">
                <Button variant="secondary" onClick={onBack}>{t('Cancel')}</Button>
                <Button icon={Banknote} onClick={submit} disabled={saving || grandTotal <= 0}>
                    {saving ? t('Creating…') : t('Create Invoice ({total})', { total: formatCurrency(grandTotal) })}
                </Button>
            </div>
        </div>
    );
}
