import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Send, Megaphone } from 'lucide-react';
import { Button, FormLabel, useToast, useT } from '@shared';

/**
 * Bulk mail to business owners, scoped by package / subscription status.
 */
export default function CommunicatorTab() {
    const toast = useToast();
    const t = useT();
    const [packages, setPackages] = useState([]);
    const [form, setForm] = useState({ subject: '', body: '', package_id: '', subscription_status: '', active_only: true });
    const [sending, setSending] = useState(false);

    useEffect(() => {
        axios.get('superadmin/api/packages', { params: { per_page: 'all' } })
            .then((res) => setPackages(res.data.data || []))
            .catch(() => {});
    }, []);

    const send = async () => {
        setSending(true);
        try {
            const res = await axios.post('superadmin/api/communicator/send', {
                subject: form.subject,
                body: form.body,
                package_id: form.package_id || null,
                subscription_status: form.subscription_status || null,
                active_only: form.active_only,
            });
            toast.success(res.data.message);
            setForm((f) => ({ ...f, subject: '', body: '' }));
        } catch (e) {
            toast.error(e.response?.data?.message || t('Send failed'));
        } finally {
            setSending(false);
        }
    };

    const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));
    const inputCls = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100';

    return (
        <div className="max-w-2xl rounded-xl border border-slate-200 bg-white p-6 dark:border-slate-700 dark:bg-slate-900">
            <div className="mb-4 flex items-center gap-3">
                <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400">
                    <Megaphone className="h-4 w-4" />
                </div>
                <div>
                    <h3 className="text-sm font-semibold text-slate-800 dark:text-white">{t('Broadcast to business owners')}</h3>
                    <p className="text-xs text-slate-500 dark:text-slate-400">{t('Queued email — recipients filtered by package and subscription status.')}</p>
                </div>
            </div>

            <div className="space-y-4">
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Package (all = every plan)')}</FormLabel>
                        <select className={inputCls} value={form.package_id} onChange={set('package_id')}>
                            <option value="">{t('All packages')}</option>
                            {packages.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Subscription status (all = every status)')}</FormLabel>
                        <select className={inputCls} value={form.subscription_status} onChange={set('subscription_status')}>
                            <option value="">{t('All statuses')}</option>
                            <option value="trial">{t('Trial')}</option>
                            <option value="active">{t('Active')}</option>
                            <option value="pending">{t('Pending')}</option>
                            <option value="expired">{t('Expired')}</option>
                            <option value="cancelled">{t('Cancelled')}</option>
                        </select>
                    </div>
                </div>
                <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                    <input type="checkbox" checked={form.active_only} onChange={set('active_only')} />
                    {t('Active businesses only (skip suspended)')}
                </label>
                <div>
                    <FormLabel>{t('Subject')}</FormLabel>
                    <input className={inputCls} value={form.subject} onChange={set('subject')} />
                </div>
                <div>
                    <FormLabel>{t('Message')}</FormLabel>
                    <textarea rows={6} className={inputCls} value={form.body} onChange={set('body')}
                        placeholder={t('Write your announcement…')} />
                </div>
                <div className="flex justify-end">
                    <Button variant="primary" icon={Send} disabled={sending || !form.subject || !form.body} onClick={send}>
                        {sending ? t('Queueing…') : t('Send Broadcast')}
                    </Button>
                </div>
            </div>
        </div>
    );
}
