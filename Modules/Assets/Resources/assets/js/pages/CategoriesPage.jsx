import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2 } from 'lucide-react';
import {
    DataTable, Button, Modal, DeleteConfirmation, FormLabel,
    ExpandableTextarea, ADDED_BY_FILTER, BRANCH_FILTER, useToast, useLiveRefresh, useT,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function CategoriesPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const can = (p) => !permissions?.length || permissions.includes(p);

    const [rows, setRows] = useState([]);
    const [filterValues, setFilterValues] = useState({});
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [editing, setEditing] = useState(null);
    const [formOpen, setFormOpen] = useState(false);
    const [form, setForm] = useState({ name: '', description: '' });
    const [deleting, setDeleting] = useState(null);

    const load = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('asset/api/categories');
            setRows(res.data.data || []);
        } catch (e) {
            if (!silent) toast.error(e.response?.data?.message || t('Failed to load categories'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const openForm = (row = null) => {
        setEditing(row);
        setForm({ name: row?.name || '', description: row?.description || '' });
        setFormOpen(true);
    };

    const save = async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`asset/api/categories/${editing.id}`, form);
                toast.success(t('Category updated'));
            } else {
                await axios.post('asset/api/categories', form);
                toast.success(t('Category created'));
            }
            setFormOpen(false);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`asset/api/categories/${deleting.id}`);
            toast.success(t('Category deleted'));
            setDeleting(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const columns = useMemo(() => [
        { key: 'name', label: t('Name'), render: (r) => <span className="font-medium">{r.name}</span> },
        { key: 'description', label: t('Description'), render: (r) => r.description || '—' },
        { key: 'assets_count', label: t('Assets'), className: 'text-right' },
    ], [t]);

    const rowActions = useMemo(() => can('asset.manage') ? [
        { label: t('Edit'), icon: Pencil, onClick: openForm },
        { label: t('Delete'), icon: Trash2, danger: true, onClick: (r) => setDeleting(r), show: (r) => !r.assets_count },
    ] : [], [permissions, t]);

    return (
        <div className="space-y-6">
            <DataTable
                title={t('Asset Categories')}
                columns={columns}
                data={rows}
                loading={loading}
                searchable
                searchPlaceholder={t('Search categories…')}
                filters={[BRANCH_FILTER, ADDED_BY_FILTER]}
                filterValues={filterValues}
                onFilterChange={setFilterValues}
                exportFilename="asset-categories"
                emptyMessage={t('No categories yet — create one to group assets.')}
                rowActions={rowActions}
                actions={can('asset.manage') && <Button icon={Plus} size="sm" onClick={() => openForm()}>{t('Add Category')}</Button>}
            />

            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Category') : t('Add Category')} size="md">
                <div className="space-y-4">
                    <div><FormLabel required>{t('Name')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder={t('e.g. IT Equipment, Furniture, POS Hardware')} /></div>
                    <div><FormLabel>{t('Description')}</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={form.description} onChange={(v) => setForm({ ...form, description: v })} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                    <Button onClick={save} disabled={saving || !form.name}>{saving ? t('Saving…') : t('Save')}</Button>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                title={t('Delete Category')}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: deleting?.name })}
                onConfirm={destroy}
                onCancel={() => setDeleting(null)}
            />
        </div>
    );
}
