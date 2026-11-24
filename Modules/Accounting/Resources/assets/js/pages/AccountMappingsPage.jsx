import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Settings2, Save } from 'lucide-react';
import { Button, AsyncSelect, useToast, useT } from '@shared';

export default function AccountMappingsPage() {
    const toast = useToast();
    const t = useT();
    const [keys, setKeys] = useState({});
    const [mappings, setMappings] = useState({}); // key|0 → {account_id, account}
    const [accounts, setAccounts] = useState([]);
    const [draft, setDraft] = useState({}); // key → account_id
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);

    const fetchAll = useCallback(() => {
        setLoading(true);
        Promise.all([
            axios.get('accounting/api/account-mappings'),
            axios.get('accounting/api/accounts'),
        ])
            .then(([mapRes, accRes]) => {
                setKeys(mapRes.data.keys || {});
                setMappings(mapRes.data.data || {});
                const accs = accRes.data.data || [];
                setAccounts(accs);
                const d = {};
                Object.keys(mapRes.data.keys || {}).forEach((k) => {
                    const m = (mapRes.data.data || {})[`${k}|0`];
                    if (m) d[k] = m.account_id;
                });
                setDraft(d);
            })
            .catch(() => toast.error(t('Failed to load account mappings')))
            .finally(() => setLoading(false));
    }, [toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);

    const groups = useMemo(() => {
        const g = {};
        Object.entries(keys).forEach(([key, label]) => {
            const group = key.split('.')[0];
            if (!g[group]) g[group] = [];
            g[group].push({ key, label });
        });
        return g;
    }, [keys]);

    const save = () => {
        setSaving(true);
        axios.put('accounting/api/account-mappings', {
            mappings: Object.entries(draft)
                .filter(([, accountId]) => accountId)
                .map(([key, accountId]) => ({ key, account_id: accountId })),
        })
            .then((res) => { toast.success(res.data.message); fetchAll(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to save mappings')))
            .finally(() => setSaving(false));
    };

    const groupTitle = (name) => ({
        tender: t('Payment Tenders'), sale: t('Sales'), purchase: t('Purchases'),
        expense: t('Expenses'), payroll: t('Payroll'), inventory: t('Inventory'),
        equity: t('Equity'), system: t('System'),
    }[name] || name);

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Account Mappings')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Which ledger account each automatic posting hits — unmapped events fall back to the Suspense account')}</p>
                </div>
                <Button icon={Save} onClick={save} loading={saving}>{t('Save Mappings')}</Button>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {Object.entries(groups).map(([group, items]) => (
                    <div key={group} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4 flex items-center gap-2">
                            <Settings2 className="w-4 h-4 text-indigo-500" />
                            {groupTitle(group)}
                        </h3>
                        <div className="space-y-3">
                            {items.map(({ key, label }) => {
                                const current = mappings[`${key}|0`]?.account;
                                return (
                                    <div key={key} className="flex items-center gap-3">
                                        <div className="w-1/2">
                                            <div className="text-sm text-slate-700 dark:text-slate-200">{label}</div>
                                            <div className="text-xs font-mono text-slate-400">{key}</div>
                                        </div>
                                        <div className="w-1/2">
                                            <AsyncSelect
                                                value={draft[key] || ''}
                                                onChange={(v) => setDraft({ ...draft, [key]: v })}
                                                options={accounts}
                                                valueKey="id"
                                                itemLabel={(a) => `${a.account_number} — ${a.name}`}
                                                placeholder={current ? `${current.account_number} — ${current.name}` : t('Select account')}
                                            />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                ))}
            </div>

            {loading && <div className="text-sm text-slate-400">{t('Loading mappings…')}</div>}
        </div>
    );
}
