import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Ban, List } from 'lucide-react';
import {
    DataTable, Button, Modal, FormLabel, useToast, useServerTable, useT,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function BrandsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const canManage = canImplied(permissions, 'repair.brands.manage');

    const brandsTable = useServerTable('repair/api/brands', { defaultSort: 'name', defaultDir: 'asc' });
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState({ name: '', category: '' });
    const [modelsBrand, setModelsBrand] = useState(null);
    const [models, setModels] = useState([]);
    const [newModel, setNewModel] = useState('');
    const [saving, setSaving] = useState(false);

    const openForm = (row = null) => {
        setEditing(row);
        setForm({ name: row?.name || '', category: row?.category || '' });
        setFormOpen(true);
    };

    const save = async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`repair/api/brands/${editing.id}`, form);
            } else {
                await axios.post('repair/api/brands', form);
            }
            toast.success(t('Brand saved'));
            setFormOpen(false);
            brandsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const deactivate = async (row) => {
        try {
            await axios.delete(`repair/api/brands/${row.id}`);
            toast.success(t('Brand deactivated'));
            brandsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed'));
        }
    };

    const openModels = async (brand) => {
        setModelsBrand(brand);
        try {
            const res = await axios.get(`repair/api/brands/${brand.id}/models`);
            setModels(res.data.data || []);
        } catch (e) {
            toast.error(t('Failed to load models'));
        }
    };

    const addModel = async () => {
        if (!newModel.trim()) return;
        try {
            await axios.post(`repair/api/brands/${modelsBrand.id}/models`, { name: newModel });
            setNewModel('');
            openModels(modelsBrand);
            brandsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed'));
        }
    };

    const removeModel = async (m) => {
        try {
            await axios.delete(`repair/api/models/${m.id}`);
            openModels(modelsBrand);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed'));
        }
    };

    const columns = useMemo(() => [
        { key: 'name', label: t('Brand'), render: (r) => <span className="font-medium">{r.name}</span> },
        { key: 'category', label: t('Category'), render: (r) => r.category || '—' },
        { key: 'models_count', label: t('Models'), className: 'text-right' },
        { key: 'is_active', label: t('Status'), render: (r) => r.is_active
            ? <span className="text-emerald-600 text-xs font-semibold">{t('Active')}</span>
            : <span className="text-gray-400 text-xs">{t('Inactive')}</span> },
    ], [t]);

    const rowActions = useMemo(() => [
        { label: t('Models'), icon: List, onClick: openModels },
        canManage && { label: t('Edit'), icon: Pencil, onClick: openForm },
        canManage && { label: t('Deactivate'), icon: Ban, danger: true, onClick: deactivate, show: (r) => r.is_active },
    ].filter(Boolean), [canManage, t]);

    return (
        <div className="space-y-6">
            <DataTable
                title={t('Repair Brands')}
                permissions={permissions}
                columns={columns}
                {...brandsTable.tableProps}
                searchable
                exportable
                searchPlaceholder={t('Search brands…')}
                exportFilename="repair-brands"
                emptyMessage={t('No brands yet — add manufacturers like Apple, Samsung, Dell.')}
                rowActions={rowActions}
                actions={canManage && <Button icon={Plus} size="sm" onClick={() => openForm()}>{t('Add Brand')}</Button>}
            />

            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Brand') : t('Add Brand')} size="sm">
                <div className="space-y-4">
                    <div><FormLabel required>{t('Name')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder={t('e.g. Apple, Samsung')} /></div>
                    <div><FormLabel>{t('Category')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })} placeholder={t('e.g. Phone, Laptop, Appliance')} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                    <Button onClick={save} disabled={saving || !form.name}>{saving ? t('Saving…') : t('Save')}</Button>
                </div>
            </Modal>

            <Modal isOpen={!!modelsBrand} onClose={() => setModelsBrand(null)} title={t('Models — {name}', { name: modelsBrand?.name })} size="md">
                <div className="space-y-4">
                    <div className="flex gap-2">
                        <input className={`${inputCls} flex-1`} value={newModel} onChange={(e) => setNewModel(e.target.value)} placeholder={t('e.g. iPhone 15 Pro')} onKeyDown={(e) => e.key === 'Enter' && addModel()} />
                        <Button size="sm" icon={Plus} onClick={addModel} disabled={!newModel.trim()}>{t('Add')}</Button>
                    </div>
                    <ul className="divide-y divide-gray-100 dark:divide-slate-700">
                        {models.map((m) => (
                            <li key={m.id} className="py-2 flex items-center justify-between text-sm">
                                <span className={m.is_active ? '' : 'line-through text-gray-400'}>{m.name}</span>
                                {m.is_active && canManage && (
                                    <button type="button" onClick={() => removeModel(m)} className="text-red-500 hover:text-red-700"><Ban className="w-4 h-4" /></button>
                                )}
                            </li>
                        ))}
                        {!models.length && <li className="py-4 text-sm text-gray-400">{t('No models yet.')}</li>}
                    </ul>
                </div>
            </Modal>
        </div>
    );
}
