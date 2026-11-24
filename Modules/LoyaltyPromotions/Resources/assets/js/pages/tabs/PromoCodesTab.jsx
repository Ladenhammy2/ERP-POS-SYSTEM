import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Plus, Trash2, Download, Copy } from 'lucide-react';
import {
    useToast, DataTable, Button, Modal, FormLabel, DeleteConfirmation,
    useServerTable, useDateFormatter, AsyncSelect, useT,
} from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';

const EMPTY = {
    promotion_id: '', is_bulk: false, code: '', single_use: false,
    customer_id: '', max_redemptions: '', expires_at: '',
    count: 50, prefix: '', length: 8,
};

export default function PromoCodesTab({ canManage }) {
    const toast = useToast();
    const t = useT();
    const { formatDateTime } = useDateFormatter();
    const [showModal, setShowModal] = useState(false);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [promotionOptions, setPromotionOptions] = useState([]);

    const table = useServerTable('loyalty/api/promo-codes', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    const set = (k, v) => setForm((prev) => ({ ...prev, [k]: v }));

    useEffect(() => {
        axios.get('loyalty/api/promotions', { params: { per_page: 100, status: 'ACTIVE' } })
            .then((res) => {
                const rows = res.data?.data || [];
                setPromotionOptions(rows.map((p) => ({ value: p.id, label: p.name })));
            })
            .catch(() => {});
    }, []);

    const openCreate = () => { setForm(EMPTY); setShowModal(true); };

    const handleSave = async () => {
        if (!form.promotion_id) { toast.error(t('Select a promotion')); return; }
        if (!form.is_bulk && !form.code.trim()) { toast.error(t('Code is required')); return; }
        setSaving(true);
        try {
            const payload = {
                promotion_id: Number(form.promotion_id),
                is_bulk: form.is_bulk,
                code: form.is_bulk ? undefined : form.code.trim().toUpperCase(),
                single_use: form.single_use,
                customer_id: form.customer_id ? Number(form.customer_id) : null,
                max_redemptions: form.max_redemptions ? Number(form.max_redemptions) : null,
                expires_at: form.expires_at || null,
                count: form.is_bulk ? Number(form.count) : undefined,
                prefix: form.is_bulk ? (form.prefix || undefined) : undefined,
                length: form.is_bulk ? Number(form.length) : undefined,
            };
            const res = await axios.post('loyalty/api/promo-codes', payload);
            toast.success(res.data?.message || t('Promo code created'));
            setShowModal(false);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to create promo code'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`loyalty/api/promo-codes/${itemToDelete.id}`);
            toast.success(t('Promo code deleted'));
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete promo code'));
            setItemToDelete(null);
        }
    };

    const toggleActive = async (row) => {
        try {
            await axios.put(`loyalty/api/promo-codes/${row.id}`, { is_active: !row.is_active });
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update code'));
        }
    };

    const exportCsv = () => {
        window.open('loyalty/api/promo-codes/export', '_blank');
    };

    const copyCode = (code) => {
        navigator.clipboard?.writeText(code).then(() => toast.success(t('Copied'))).catch(() => {});
    };

    const columns = [
        { key: 'code', label: t('Code'), sortable: true, render: (r) => (
            <div className="flex items-center gap-2">
                <span className="font-mono font-semibold text-slate-700 dark:text-slate-200">{r.code}</span>
                <button onClick={() => copyCode(r.code)} className="text-slate-400 hover:text-slate-600"><Copy className="w-3.5 h-3.5" /></button>
            </div>
        ) },
        { key: 'promotion_id', label: t('Promotion'), render: (r) => {
            const p = promotionOptions.find((o) => o.value === r.promotion_id);
            return <span className="text-slate-500">{p?.label || `#${r.promotion_id}`}</span>;
        } },
        { key: 'single_use', label: t('Usage'), render: (r) => (
            <span className="text-xs text-slate-500">
                {r.single_use ? t('Single use') : t('Multi use')} · {r.redemptions_count ?? 0}{r.max_redemptions ? `/${r.max_redemptions}` : ''} {t('redeemed')}
            </span>
        ) },
        { key: 'customer', label: t('Restricted to'), render: (r) => (
            <span className="text-xs text-slate-500">{r.customer ? `${r.customer.name} (${r.customer.phone || '—'})` : t('Anyone')}</span>
        ) },
        { key: 'expires_at', label: t('Expires'), sortable: true, render: (r) => (
            <span className="text-xs text-slate-500">{r.expires_at ? formatDateTime(r.expires_at) : t('Never')}</span>
        ) },
        { key: 'is_active', label: t('Status'), render: (r) => (
            <button onClick={() => canManage && toggleActive(r)} disabled={!canManage}
                className={`px-2 py-0.5 rounded-full text-xs font-medium ${r.is_active ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-800'}`}>
                {r.is_active ? t('Active') : t('Inactive')}
            </button>
        ) },
    ];

    const rowActions = [
        { label: t('Delete'), icon: Trash2, show: () => canManage, onClick: (r) => setItemToDelete(r) },
    ];

    return (
        <div className="space-y-4">
            <div className="flex justify-end gap-2">
                <Button variant="secondary" size="sm" onClick={exportCsv} icon={Download}>{t('Export CSV')}</Button>
                {canManage && (
                    <Button variant="primary" size="sm" onClick={openCreate} icon={Plus}>{t('New Code')}</Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder={t('Search codes...')}
                exportFilename="promo-codes"
                filters={[
                    { key: 'promotion_id', label: t('Promotion'), options: promotionOptions },
                ]}
            />

            <Modal isOpen={showModal} onClose={() => setShowModal(false)} title={t('New Promo Code')} size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" onClick={() => setShowModal(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={handleSave} loading={saving}>{t('Create')}</Button>
                    </div>
                }>
                <div className="p-6 space-y-4">
                    <div>
                        <FormLabel required>{t('Promotion')}</FormLabel>
                        <select className={inputCls} value={form.promotion_id} onChange={(e) => set('promotion_id', e.target.value)}>
                            <option value="">{t('Select promotion…')}</option>
                            {promotionOptions.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>

                    <label className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input type="checkbox" checked={form.is_bulk} onChange={(e) => set('is_bulk', e.target.checked)} className="rounded" />
                        {t('Bulk generate codes')}
                    </label>

                    {form.is_bulk ? (
                        <div className="grid grid-cols-3 gap-4">
                            <div>
                                <FormLabel required>{t('Count')}</FormLabel>
                                <input type="number" min="1" max="1000" className={inputCls} value={form.count} onChange={(e) => set('count', e.target.value)} />
                            </div>
                            <div>
                                <FormLabel>{t('Prefix')}</FormLabel>
                                <input className={inputCls} maxLength={8} value={form.prefix} onChange={(e) => set('prefix', e.target.value.toUpperCase())} placeholder={t('e.g. VIP')} />
                            </div>
                            <div>
                                <FormLabel>{t('Code length')}</FormLabel>
                                <input type="number" min="4" max="16" className={inputCls} value={form.length} onChange={(e) => set('length', e.target.value)} />
                            </div>
                        </div>
                    ) : (
                        <div>
                            <FormLabel required>{t('Code')}</FormLabel>
                            <input className={`${inputCls} font-mono uppercase`} maxLength={64} value={form.code} onChange={(e) => set('code', e.target.value.toUpperCase())} placeholder={t('e.g. SAVE20')} />
                        </div>
                    )}

                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <FormLabel>{t('Max redemptions')}</FormLabel>
                            <input type="number" min="1" className={inputCls} value={form.max_redemptions} onChange={(e) => set('max_redemptions', e.target.value)} placeholder={t('Unlimited')} />
                        </div>
                        <div>
                            <FormLabel>{t('Expires at')}</FormLabel>
                            <input type="datetime-local" className={inputCls} value={form.expires_at} onChange={(e) => set('expires_at', e.target.value)} />
                        </div>
                    </div>

                    <label className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input type="checkbox" checked={form.single_use} onChange={(e) => set('single_use', e.target.checked)} className="rounded" />
                        {t('Single use (one redemption total)')}
                    </label>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onClose={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title={t('Delete promo code?')}
                message={t('Delete code "{code}"?', { code: itemToDelete?.code })}
            />
        </div>
    );
}
