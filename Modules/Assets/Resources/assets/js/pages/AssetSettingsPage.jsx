import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Settings, Bell, Hash } from 'lucide-react';
import { Button, FormSection, FormLabel, useToast, useT } from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function AssetSettingsPage() {
    const toast = useToast();
    const t = useT();
    const PREFIX_FIELDS = [
        { key: 'asset_prefix', label: t('Asset Prefix'), placeholder: 'AST' },
        { key: 'allocation_prefix', label: t('Allocation Prefix'), placeholder: 'ALLC' },
        { key: 'revocation_prefix', label: t('Revocation Prefix'), placeholder: 'RVK' },
        { key: 'maintenance_prefix', label: t('Maintenance Prefix'), placeholder: 'MNT' },
    ];
    const [settings, setSettings] = useState(null);
    const [users, setUsers] = useState([]);
    const [saving, setSaving] = useState(false);

    const load = useCallback(async () => {
        try {
            const [sRes, mRes] = await Promise.all([
                axios.get('asset/api/settings'),
                axios.get('asset/api/meta'),
            ]);
            setSettings(sRes.data.data || {});
            setUsers(mRes.data.data?.users || []);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to load settings'));
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);

    const save = async () => {
        setSaving(true);
        try {
            await axios.put('asset/api/settings', settings);
            toast.success(t('Settings saved'));
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const toggleRecipient = (id) => {
        const list = settings.notify_recipients || [];
        setSettings({
            ...settings,
            notify_recipients: list.includes(id) ? list.filter((x) => x !== id) : [...list, id],
        });
    };

    if (!settings) return <p className="text-sm text-slate-500">{t('Loading…')}</p>;

    return (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <FormSection title={t('Code Prefixes')} icon={Hash} columns={1}>
                <p className="text-xs text-slate-500 -mt-2">{t('Auto-generated document codes, e.g. {examples}.', { examples: 'AST-0001, ALLC-0001' })}</p>
                <div className="grid grid-cols-2 gap-4">
                    {PREFIX_FIELDS.map((f) => (
                        <div key={f.key}>
                            <FormLabel>{f.label}</FormLabel>
                            <input
                                className={`${inputCls} mt-1.5`}
                                value={settings[f.key] ?? ''}
                                placeholder={f.placeholder}
                                onChange={(e) => setSettings({ ...settings, [f.key]: e.target.value.toUpperCase() })}
                            />
                        </div>
                    ))}
                </div>
            </FormSection>

            <FormSection title={t('Notifications & Expenses')} icon={Bell} columns={1}>
                <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                    <input type="checkbox" checked={!!settings.notify_sent_maintenance} onChange={(e) => setSettings({ ...settings, notify_sent_maintenance: e.target.checked })} />
                    {t('Notify recipients when an asset is sent for maintenance')}
                </label>
                <div className="pl-6">
                    <FormLabel>{t('Notify these users')}</FormLabel>
                    <div className="mt-1.5 max-h-40 overflow-y-auto border border-gray-300 dark:border-slate-700 rounded-lg divide-y divide-slate-100 dark:divide-slate-800">
                        {users.map((u) => (
                            <label key={u.id} className="flex items-center gap-2 px-3 py-2 text-sm text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800">
                                <input type="checkbox" checked={(settings.notify_recipients || []).includes(u.id)} onChange={() => toggleRecipient(u.id)} />
                                {u.name}
                            </label>
                        ))}
                        {users.length === 0 && <p className="px-3 py-2 text-xs text-slate-400">{t('No users found.')}</p>}
                    </div>
                </div>
                <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                    <input type="checkbox" checked={!!settings.notify_assigned_maintenance} onChange={(e) => setSettings({ ...settings, notify_assigned_maintenance: e.target.checked })} />
                    {t('Notify the assigned technician when maintenance is assigned')}
                </label>
                <div className="border-t border-slate-200 dark:border-slate-700 pt-4">
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input type="checkbox" checked={!!settings.create_expense_on_completion} onChange={(e) => setSettings({ ...settings, create_expense_on_completion: e.target.checked })} />
                        {t('Create an expense entry when maintenance completes with a cost')}
                    </label>
                    <div className="pl-6 mt-2">
                        <FormLabel>{t('Expense category')}</FormLabel>
                        <select
                            className={`${inputCls} mt-1.5`}
                            value={settings.expense_category_id ?? ''}
                            onChange={(e) => setSettings({ ...settings, expense_category_id: e.target.value ? Number(e.target.value) : null })}
                        >
                            <option value="">{t('Repair & Maintenance (default)')}</option>
                            {(settings.expense_categories || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </div>
                </div>
            </FormSection>

            <div className="lg:col-span-2 flex justify-end">
                <Button icon={Settings} onClick={save} disabled={saving}>{saving ? t('Saving…') : t('Save Settings')}</Button>
            </div>
        </div>
    );
}
