import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, Plus, Trash2, Scale } from 'lucide-react';
import { Button, FormLabel, AsyncSelect, DateChooser, useCurrencyFormatter, useCompanySettings, useToast, useIdempotentSubmit, useT } from '@shared';

const newLine = () => ({ account_id: '', debit: '', credit: '', memo: '' });

export default function JournalFormPage({ accounts = [], onBack, onPosted }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const [entryDate, setEntryDate] = useState(new Date().toISOString().slice(0, 10));
    const [reference, setReference] = useState('');
    const [memo, setMemo] = useState('');
    const [lines, setLines] = useState([newLine(), newLine()]);
    const [saving, setSaving] = useState(false);
    const [fxCurrency, setFxCurrency] = useState('');
    const [fxRate, setFxRate] = useState('');
    const [fxAmount, setFxAmount] = useState('');
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const totals = useMemo(() => ({
        debit: lines.reduce((s, l) => s + (parseFloat(l.debit) || 0), 0),
        credit: lines.reduce((s, l) => s + (parseFloat(l.credit) || 0), 0),
    }), [lines]);

    const accountById = useMemo(() => {
        const map = new Map();
        accounts.forEach((a) => map.set(String(a.id), a));
        return map;
    }, [accounts]);

    // Aggregate net movement per account — a journal may not drive any
    // account below zero on its normal side (matches the backend guard).
    const overdrawn = useMemo(() => {
        const net = new Map();
        lines.forEach((l) => {
            const id = String(l.account_id || '');
            if (!id) return;
            net.set(id, (net.get(id) || 0) + (parseFloat(l.debit) || 0) - (parseFloat(l.credit) || 0));
        });
        const bad = new Set();
        net.forEach((drNet, id) => {
            const a = accountById.get(id);
            if (!a) return;
            const bal = parseFloat(a.current_balance || 0);
            const newBal = ['asset', 'expense'].includes(a.account_type) ? bal + drNet : bal - drNet;
            if (newBal < -0.0001) bad.add(id);
        });
        return bad;
    }, [lines, accountById]);

    const difference = Math.abs(totals.debit - totals.credit);
    const balanced = difference < 0.0001 && totals.debit > 0;
    // FX fields are all-or-nothing: a currency without rate/amount is an
    // untraceable conversion — exactly what this capture prevents.
    const fxValid = !fxCurrency || (parseFloat(fxRate) > 0 && parseFloat(fxAmount) > 0);
    const valid = balanced && overdrawn.size === 0 && fxValid && lines.filter((l) => l.account_id && (parseFloat(l.debit) > 0 || parseFloat(l.credit) > 0)).length >= 2;

    const updateLine = (index, patch) => {
        setLines((prev) => prev.map((l, i) => (i === index ? { ...l, ...patch } : l)));
    };

    const submit = () => guard(async () => {
        setSaving(true);
        try {
            const res = await axios.post('accounting/api/journals', {
                entry_date: entryDate,
                reference_number: reference || null,
                memo: memo || null,
                client_request_id: requestId(),
                currency_code: fxCurrency ? fxCurrency.toUpperCase() : null,
                fx_rate: fxCurrency ? parseFloat(fxRate) : null,
                foreign_amount: fxCurrency ? parseFloat(fxAmount) : null,
                lines: lines
                    .filter((l) => l.account_id)
                    .map((l) => ({
                        account_id: l.account_id,
                        debit: parseFloat(l.debit) || 0,
                        credit: parseFloat(l.credit) || 0,
                        memo: l.memo || null,
                    })),
            });
            toast.success(res.data.message || t('Journal saved as draft'));
            rotateRequestId();
            onPosted?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save journal'));
        } finally {
            setSaving(false);
        }
    });

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('New Journal Entry')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Manual adjustment — saved as a draft and posted to the ledger once a second user approves it')}</p>
                </div>
                <Button variant="secondary" icon={ArrowLeft} onClick={onBack}>{t('Back')}</Button>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 space-y-5">
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <FormLabel required>{t('Entry Date')}</FormLabel>
                        <DateChooser value={entryDate} onChange={setEntryDate} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div>
                        <FormLabel>{t('Reference')}</FormLabel>
                        <input value={reference} onChange={(e) => setReference(e.target.value)} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder={t('e.g. JV-001')} />
                    </div>
                    <div>
                        <FormLabel>{t('Memo')}</FormLabel>
                        <input value={memo} onChange={(e) => setMemo(e.target.value)} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder={t('Optional description')} />
                    </div>
                </div>

                <div>
                    <FormLabel>{t('Foreign currency details — fill only if the source document was not in {cur}', { cur: currencyCode || t('the company currency') })}</FormLabel>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-1">
                        <input
                            value={fxCurrency}
                            onChange={(e) => setFxCurrency(e.target.value.toUpperCase().slice(0, 3))}
                            maxLength={3}
                            className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('Currency code (e.g. EUR)')}
                        />
                        <input
                            type="number" min="0" step="any"
                            value={fxRate}
                            onChange={(e) => setFxRate(e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('Rate: 1 unit = x {cur}', { cur: currencyCode || t('base') })}
                            disabled={!fxCurrency}
                        />
                        <input
                            type="number" min="0" step="0.01"
                            value={fxAmount}
                            onChange={(e) => setFxAmount(e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('Document total in that currency')}
                            disabled={!fxCurrency}
                        />
                    </div>
                    {fxCurrency && !fxValid && (
                        <p className="mt-1 text-xs text-amber-600 dark:text-amber-400">{t('Rate and document total are required once a currency is set.')}</p>
                    )}
                </div>

                <div>
                    <div className="flex items-center justify-between mb-2">
                        <FormLabel required>{t('Lines')}</FormLabel>
                        <Button size="sm" variant="outline" icon={Plus} onClick={() => setLines([...lines, newLine()])}>{t('Add Line')}</Button>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs uppercase text-slate-400 border-b border-slate-200 dark:border-slate-700">
                                    <th className="py-2 pr-3 w-[40%]">{t('Account')}</th>
                                    <th className="py-2 pr-3">{t('Memo')}</th>
                                    <th className="py-2 pr-3 w-36 text-right">{t('Debit')}</th>
                                    <th className="py-2 pr-3 w-36 text-right">{t('Credit')}</th>
                                    <th className="py-2 w-10"></th>
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((line, i) => (
                                    <tr key={i} className="border-b border-slate-100 dark:border-slate-800">
                                        <td className="py-2 pr-3">
                                            <AsyncSelect
                                                value={line.account_id}
                                                onChange={(v) => updateLine(i, { account_id: v })}
                                                options={accounts}
                                                valueKey="id"
                                                itemLabel={(a) => `${a.account_number} — ${a.name}`}
                                                placeholder={t('Select account')}
                                            />
                                            {line.account_id && (
                                                <div className={`mt-1 text-xs ${overdrawn.has(String(line.account_id)) ? 'text-red-500 font-medium' : 'text-slate-400'}`}>
                                                    {t('Available:')} {formatCurrency(accountById.get(String(line.account_id))?.current_balance ?? 0, currencyCode)}
                                                    {overdrawn.has(String(line.account_id)) && ` — ${t('this entry exceeds the balance')}`}
                                                </div>
                                            )}
                                        </td>
                                        <td className="py-2 pr-3">
                                            <input value={line.memo} onChange={(e) => updateLine(i, { memo: e.target.value })} className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder={t('Optional')} />
                                        </td>
                                        <td className="py-2 pr-3">
                                            <input
                                                type="number" min="0" step="0.01"
                                                value={line.debit}
                                                onChange={(e) => updateLine(i, { debit: e.target.value, credit: e.target.value ? '' : line.credit })}
                                                className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-right"
                                            />
                                        </td>
                                        <td className="py-2 pr-3">
                                            <input
                                                type="number" min="0" step="0.01"
                                                value={line.credit}
                                                onChange={(e) => updateLine(i, { credit: e.target.value, debit: e.target.value ? '' : line.debit })}
                                                className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-right"
                                            />
                                        </td>
                                        <td className="py-2 text-center">
                                            <button onClick={() => setLines(lines.filter((_, idx) => idx !== i))} disabled={lines.length <= 2} className="p-1.5 text-slate-400 hover:text-red-500 disabled:opacity-30">
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="font-semibold">
                                    <td className="py-3" colSpan={2}>
                                        <span className={`inline-flex items-center gap-2 text-sm ${balanced ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>
                                            <Scale className="w-4 h-4" />
                                            {balanced ? t('Balanced') : t('Out of balance by {amount}', { amount: formatCurrency(difference, currencyCode) })}
                                        </span>
                                    </td>
                                    <td className="py-3 text-right">{formatCurrency(totals.debit, currencyCode)}</td>
                                    <td className="py-3 text-right">{formatCurrency(totals.credit, currencyCode)}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <div className="flex justify-end gap-2 pt-2">
                    <Button variant="secondary" onClick={onBack}>{t('Cancel')}</Button>
                    <Button onClick={submit} loading={saving} disabled={!valid}>{t('Save as Draft')}</Button>
                </div>
            </div>
        </div>
    );
}
