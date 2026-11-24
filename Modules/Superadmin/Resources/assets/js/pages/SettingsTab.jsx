import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Save } from 'lucide-react';
import { Button, FormLabel, RichTextEditor, useToast, useT } from '@shared';

/**
 * Platform billing settings — offline-payment toggle and the payment
 * instructions tenants see at checkout.
 */
export default function SettingsTab() {
    const toast = useToast();
    const t = useT();
    const [enabled, setEnabled] = useState(true);
    const [details, setDetails] = useState('');
    const [supportEmail, setSupportEmail] = useState('');
    const [supportPhone, setSupportPhone] = useState('');
    const [billingCurrency, setBillingCurrency] = useState('USD');
    const [currencies, setCurrencies] = useState([]);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        Promise.all([
            axios.get('superadmin/api/settings'),
            axios.get('superadmin/api/register/options'),
        ])
            .then(([res, opts]) => {
                setEnabled(!!res.data.data?.enable_offline_payment);
                setDetails(res.data.data?.offline_payment_details || '');
                setSupportEmail(res.data.data?.support_email || '');
                setSupportPhone(res.data.data?.support_phone || '');
                setBillingCurrency(res.data.data?.billing_currency || 'USD');
                setCurrencies(opts.data.currencies || []);
            })
            .catch(() => toast.error(t('Failed to load settings')))
            .finally(() => setLoading(false));
    }, []);

    const save = async () => {
        setBusy(true);
        try {
            const res = await axios.put('superadmin/api/settings', {
                enable_offline_payment: enabled,
                offline_payment_details: details || null,
                support_email: supportEmail || null,
                support_phone: supportPhone || null,
                billing_currency: billingCurrency || null,
            });
            toast.success(res.data.message);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setBusy(false);
        }
    };

    if (loading) return <div className="py-16 text-center text-sm text-slate-400">{t('Loading…')}</div>;

    return (
        <div className="max-w-2xl space-y-6">
            <div className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Offline Payments')}</h3>
                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    {t('Let businesses pay by bank transfer, mobile money, or cash by uploading proof for manual review.')}
                </p>

                <label className="mt-4 flex cursor-pointer items-center gap-3">
                    <input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)}
                        className="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                    <span className="text-sm text-slate-700 dark:text-slate-200">{t('Enable Offline Payment')}</span>
                </label>

                <div className="mt-4">
                    <FormLabel>{t('Payment instructions (shown to tenants at checkout)')}</FormLabel>
                    <RichTextEditor
                        value={details}
                        onChange={setDetails}
                        placeholder={t('e.g. Transfer funds to Bank Account #123456789. Use your Business Name as the transfer reference.')}
                        minHeight="160px"
                        className="mt-1"
                    />
                </div>
            </div>

            <div className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Billing Currency')}</h3>
                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    {t('Package prices are denominated in this currency — tenants see this code regardless of their company currency.')}
                </p>

                <div className="mt-4">
                    <FormLabel>{t('Billing currency')}</FormLabel>
                    <select value={billingCurrency} onChange={(e) => setBillingCurrency(e.target.value)}
                        className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100">
                        {currencies.length === 0 && <option value={billingCurrency}>{billingCurrency}</option>}
                        {currencies.map((c) => (
                            <option key={c.code} value={c.code}>{c.code} — {c.name}</option>
                        ))}
                    </select>
                </div>
            </div>

            <div className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Support Contacts')}</h3>
                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    {t('Shown to business users on the account-suspended page so they can reach you.')}
                </p>

                <div className="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <FormLabel>{t('Support email')}</FormLabel>
                        <input type="email" value={supportEmail} onChange={(e) => setSupportEmail(e.target.value)}
                            placeholder="support@example.com"
                            className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
                    </div>
                    <div>
                        <FormLabel>{t('Support phone')}</FormLabel>
                        <input type="text" value={supportPhone} onChange={(e) => setSupportPhone(e.target.value)}
                            placeholder="+1 555 000 0000"
                            className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
                    </div>
                </div>
            </div>

            <div className="flex justify-end">
                <Button variant="primary" icon={Save} disabled={busy} onClick={save}>
                    {busy ? t('Saving…') : t('Save Settings')}
                </Button>
            </div>
        </div>
    );
}
