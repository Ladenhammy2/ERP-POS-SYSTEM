import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, Layers } from 'lucide-react';
import { useToast, Button, Modal, FormLabel, DeleteConfirmation, useCurrencyFormatter, useT } from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';
const EMPTY = { name: '', threshold: 0, earn_multiplier: 1.0, color: '#6366f1', priority: 1 };

export default function TiersTab({ canManage }) {
    const toast = useToast();
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();
    const [tiers, setTiers] = useState([]);
    const [loading, setLoading] = useState(true);
    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);

    const load = () => {
        axios.get('loyalty/api/program')
            .then((res) => setTiers(res.data?.tiers || []))
            .catch((err) => toastLoadError(toast, err, t('Failed to load tiers')))
            .finally(() => setLoading(false));
    };
    useEffect(load, []);

    const set = (k, v) => setForm((prev) => ({ ...prev, [k]: v }));
    const openCreate = () => { setEditing(null); setForm(EMPTY); setShowModal(true); };
    const openEdit = (tier) => { setEditing(tier); setForm({ name: tier.name, threshold: tier.threshold, earn_multiplier: tier.earn_multiplier, color: tier.color || '#6366f1', priority: tier.priority }); setShowModal(true); };

    const handleSave = async () => {
        if (!form.name.trim()) { toast.error(t('Tier name required')); return; }
        setSaving(true);
        try {
            const payload = { ...form, name: form.name.trim(), threshold: Number(form.threshold), earn_multiplier: Number(form.earn_multiplier), priority: Number(form.priority) };
            if (editing) {
                await axios.put(`loyalty/api/tiers/${editing.id}`, payload);
                toast.success(t('Tier updated'));
            } else {
                await axios.post('loyalty/api/tiers', payload);
                toast.success(t('Tier created'));
            }
            setShowModal(false);
            load();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save tier'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`loyalty/api/tiers/${itemToDelete.id}`);
            toast.success(t('Tier deleted'));
            setItemToDelete(null);
            load();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete tier'));
            setItemToDelete(null);
        }
    };

    if (loading) return <div className="py-12 text-center text-slate-400">{t('Loading tiers…')}</div>;

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Customers earn at their tier\'s multiplier once lifetime spend crosses the threshold.')}</p>
                {canManage && <Button variant="primary" size="sm" onClick={openCreate} icon={Plus}>{t('New Tier')}</Button>}
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                {tiers.map((tier) => (
                    <div key={tier.id} className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 relative overflow-hidden">
                        <div className="absolute top-0 left-0 right-0 h-1.5" style={{ backgroundColor: tier.color || '#6366f1' }} />
                        <div className="flex items-start justify-between">
                            <div>
                                <div className="font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                    <Layers className="w-4 h-4" style={{ color: tier.color || '#6366f1' }} />
                                    {tier.name}
                                </div>
                                <div className="text-xs text-slate-400 mt-1">{t('Priority {n}', { n: tier.priority })}</div>
                            </div>
                            {canManage && (
                                <div className="flex gap-1">
                                    <button onClick={() => openEdit(tier)} className="p-1.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-400"><Pencil className="w-4 h-4" /></button>
                                    <button onClick={() => setItemToDelete(tier)} className="p-1.5 rounded-lg hover:bg-rose-50 dark:hover:bg-rose-900/20 text-rose-400"><Trash2 className="w-4 h-4" /></button>
                                </div>
                            )}
                        </div>
                        <div className="mt-4 space-y-1 text-sm">
                            <div className="flex justify-between"><span className="text-slate-500">{t('Spend threshold')}</span><span className="font-medium text-slate-700 dark:text-slate-200">{formatAmount(tier.threshold)}</span></div>
                            <div className="flex justify-between"><span className="text-slate-500">{t('Earn multiplier')}</span><span className="font-medium text-slate-700 dark:text-slate-200">×{tier.earn_multiplier}</span></div>
                        </div>
                    </div>
                ))}
                {tiers.length === 0 && (
                    <div className="sm:col-span-2 lg:col-span-4 py-12 text-center text-slate-400">{t('No tiers yet — customers earn at the base rate.')}</div>
                )}
            </div>

            <Modal isOpen={showModal} onClose={() => setShowModal(false)} title={editing ? t('Edit Tier') : t('New Tier')} size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" onClick={() => setShowModal(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={handleSave} loading={saving}>{editing ? t('Update') : t('Create')}</Button>
                    </div>
                }>
                <div className="p-6 space-y-4">
                    <div>
                        <FormLabel required>{t('Name')}</FormLabel>
                        <input className={inputCls} value={form.name} onChange={(e) => set('name', e.target.value)} placeholder={t('e.g. Gold')} />
                    </div>
                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <FormLabel required>{t('Lifetime spend threshold')}</FormLabel>
                            <input type="number" min="0" step="0.01" className={inputCls} value={form.threshold} onChange={(e) => set('threshold', e.target.value)} />
                        </div>
                        <div>
                            <FormLabel required>{t('Earn multiplier')}</FormLabel>
                            <input type="number" min="0.1" max="10" step="0.05" className={inputCls} value={form.earn_multiplier} onChange={(e) => set('earn_multiplier', e.target.value)} />
                        </div>
                        <div>
                            <FormLabel required>{t('Priority (order)')}</FormLabel>
                            <input type="number" min="0" className={inputCls} value={form.priority} onChange={(e) => set('priority', e.target.value)} />
                        </div>
                        <div>
                            <FormLabel>{t('Color')}</FormLabel>
                            <input type="color" className="w-full h-10 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 cursor-pointer" value={form.color} onChange={(e) => set('color', e.target.value)} />
                        </div>
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onClose={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title={t('Delete tier?')}
                message={t('Delete "{name}"? Customers in it fall back to a lower tier.', { name: itemToDelete?.name })}
            />
        </div>
    );
}
