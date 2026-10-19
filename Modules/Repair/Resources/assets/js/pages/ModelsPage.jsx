import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Ban } from 'lucide-react';
import {
    DataTable, Button, Modal, FormLabel, useToast, useServerTable, fetchAllPages,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function ModelsPage({ permissions = [] }) {
    const toast = useToast();
    const canManage = canImplied(permissions, 'repair.brands.manage');

    const modelsTable = useServerTable('repair/api/models', { defaultSort: 'name', defaultDir: 'asc' });
    const [brands, setBrands] = useState([]);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState({ brand_id: '', name: '' });
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        fetchAllPages('repair/api/brands').then(setBrands).catch(() => {});
    }, []);

    const openForm = (row = null) => {
        setEditing(row);
        setForm({ brand_id: row?.brand_id || '', name: row?.name || '' });
        setFormOpen(true);
    };

    const save = async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`repair/api/models/${editing.id}`, { name: form.name });
            } else {
                await axios.post(`repair/api/brands/${form.brand_id}/models`, { name: form.name });
            }
            toast.success('Model saved');
            setFormOpen(false);
            modelsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        } finally {
            setSaving(false);
        }
    };

    const deactivate = async (row) => {
        try {
            await axios.delete(`repair/api/models/${row.id}`);
            toast.success('Model deactivated');
            modelsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed');
        }
    };

    const filters = useMemo(() => [
        { key: 'brand_id', label: 'Brand', options: brands.map((b) => ({ value: b.id, label: b.name })) },
    ], [brands]);

    const columns = useMemo(() => [
        { key: 'name', label: 'Model', render: (r) => <span className="font-medium">{r.name}</span> },
        { key: 'brand', label: 'Brand', render: (r) => r.brand?.name || '—' },
        { key: 'job_sheets_count', label: 'Job Sheets', className: 'text-right' },
        { key: 'is_active', label: 'Status', render: (r) => r.is_active
            ? <span className="text-emerald-600 text-xs font-semibold">Active</span>
            : <span className="text-gray-400 text-xs">Inactive</span> },
    ], []);

    const rowActions = useMemo(() => [
        canManage && { label: 'Edit', icon: Pencil, onClick: openForm },
        canManage && { label: 'Deactivate', icon: Ban, danger: true, onClick: deactivate, show: (r) => r.is_active },
    ].filter(Boolean), [canManage]);

    return (
        <div className="space-y-6">
            <DataTable
                title="Device Models"
                permissions={permissions}
                columns={columns}
                {...modelsTable.tableProps}
                searchable
                exportable
                searchPlaceholder="Search models or brands…"
                filters={filters}
                exportFilename="repair-models"
                emptyMessage="No device models yet — add variants like iPhone 15 Pro, Galaxy S24."
                rowActions={rowActions}
                actions={canManage && <Button icon={Plus} size="sm" onClick={() => openForm()}>Add Model</Button>}
            />

            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? 'Edit Model' : 'Add Model'} size="sm">
                <div className="space-y-4">
                    <div>
                        <FormLabel required>Brand</FormLabel>
                        <select
                            className={`${inputCls} mt-1.5`}
                            value={form.brand_id}
                            onChange={(e) => setForm({ ...form, brand_id: e.target.value })}
                            disabled={!!editing}
                        >
                            <option value="">Select brand…</option>
                            {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel required>Model Name</FormLabel>
                        <input className={`${inputCls} mt-1.5`} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="e.g. iPhone 15 Pro" />
                    </div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setFormOpen(false)}>Cancel</Button>
                    <Button onClick={save} disabled={saving || !form.name.trim() || (!editing && !form.brand_id)}>{saving ? 'Saving…' : 'Save'}</Button>
                </div>
            </Modal>
        </div>
    );
}
