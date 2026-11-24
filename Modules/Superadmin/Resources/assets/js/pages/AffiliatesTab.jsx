import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, CheckCircle, RefreshCw } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, useToast, useServerTable, useT } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

const EMPTY = { user_id: '', code: '', commission_rate: 10, is_active: true };

export default function AffiliatesTab() {
    const toast = useToast();
    const t = useT();
    const { bill } = useBillingFormatter();
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const [paying, setPaying] = useState(null);

    const table = useServerTable('superadmin/api/affiliates', { defaultSort: 'id', defaultDir: 'desc' });

    const open = (row) => {
        setEditing(row || { id: null });
        setForm(row ? { ...EMPTY, ...row } : EMPTY);
    };

    const save = async () => {
        setSaving(true);
        const payload = { ...form, commission_rate: Number(form.commission_rate) || 0 };
        if (!payload.code) delete payload.code;
        try {
            const res = editing.id
                ? await axios.put(`superadmin/api/affiliates/${editing.id}`, payload)
                : await axios.post('superadmin/api/affiliates', payload);
            toast.success(res.data.message);
            setEditing(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const markPaid = async (commission) => {
        setPaying(commission.id);
        try {
            const res = await axios.post(`superadmin/api/commissions/${commission.id}/pay`);
            toast.success(res.data.message);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed'));
        } finally {
            setPaying(null);
        }
    };

    const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));

    const columns = useMemo(() => [
        { key: 'user', label: t('Affiliate'), render: (row) => (
            <div>
                <p className="font-medium text-slate-800 dark:text-slate-100">{row.user?.name}</p>
                <p className="text-xs text-slate-400">{row.user?.email}</p>
            </div>
        ) },
        { key: 'code', label: t('Referral code'), sortable: true, render: (row) => <span className="font-mono font-semibold">{row.code}</span> },
        { key: 'commission_rate', label: t('Rate'), sortable: true, accessor: (row) => `${Number(row.commission_rate)}%`,
            render: (row) => `${Number(row.commission_rate)}%` },
        { key: 'referrals_count', label: t('Referrals'), sortable: true },
        { key: 'commissions_sum_amount', label: t('Earned'), sortable: true,
            render: (row) => bill(row.commissions_sum_amount || 0) },
        { key: 'pending', label: t('Pending commissions'), render: (row) => {
            const pending = (row.commission_list || []).filter((c) => c.status === 'pending');
            if (!pending.length) return <span className="text-slate-400">—</span>;
            return (
                <div className="space-y-1">
                    {pending.slice(0, 3).map((c) => (
                        <div key={c.id} className="flex items-center gap-2 text-xs">
                            <span className="text-slate-600 dark:text-slate-300">{c.payment?.company?.name}: {bill(c.amount)}</span>
                            <button onClick={() => markPaid(c)} disabled={paying === c.id}
                                className="text-indigo-600 hover:underline disabled:opacity-50 dark:text-indigo-400">
                                {t('mark paid')}
                            </button>
                        </div>
                    ))}
                    {pending.length > 3 && <span className="text-xs text-slate-400">{t('+{n} more', { n: pending.length - 3 })}</span>}
                </div>
            );
        } },
        { key: 'is_active', label: t('Status'), render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}`}>
                {row.is_active ? t('Active') : t('Inactive')}
            </span>
        ) },
    ], [bill, paying, t]);

    const rowActions = useMemo(() => [
        { key: 'edit', label: t('Edit'), icon: CheckCircle, onClick: open },
    ], [table, t]);

    const inputCls = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100';

    return (
        <>
            <DataTable
                title={t('Affiliates')}
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder={t('Search name, email or code…')}
                emptyMessage={t('No affiliates yet.')}
                rowActions={rowActions}
                actions={<>
                    <Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>{t('Refresh')}</Button>
                    <Button icon={Plus} size="sm" variant="primary" onClick={() => open(null)}>{t('New Affiliate')}</Button>
                </>}
            />

            <Modal isOpen={!!editing} onClose={() => setEditing(null)} title={editing?.id ? t('Edit Affiliate') : t('New Affiliate')} size="md">
                <div className="space-y-4">
                    {!editing?.id && (
                        <div>
                            <FormLabel>{t("User ID (the affiliate's user account)")}</FormLabel>
                            <input type="number" min="1" className={inputCls} value={form.user_id} onChange={set('user_id')} />
                        </div>
                    )}
                    <div>
                        <FormLabel>{t('Referral code (blank = auto-generate)')}</FormLabel>
                        <input className={`${inputCls} font-mono uppercase`} value={form.code || ''} onChange={set('code')} />
                    </div>
                    <div>
                        <FormLabel>{t('Commission rate (%)')}</FormLabel>
                        <input type="number" min="0" max="100" step="0.01" className={inputCls} value={form.commission_rate} onChange={set('commission_rate')} />
                    </div>
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" checked={!!form.is_active} onChange={set('is_active')} /> {t('Active')}
                    </label>
                    <div className="flex justify-end gap-2 pt-2">
                        <Button variant="secondary" onClick={() => setEditing(null)}>{t('Cancel')}</Button>
                        <Button variant="primary" disabled={saving || (!editing?.id && !form.user_id)} onClick={save}>{saving ? t('Saving…') : t('Save')}</Button>
                    </div>
                </div>
            </Modal>
        </>
    );
}
