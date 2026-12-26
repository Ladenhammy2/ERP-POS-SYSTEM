import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, UserCheck, Wrench, ImageIcon } from 'lucide-react';
import {
    DataTable, Button, Modal, DeleteConfirmation, FormLabel,
    AsyncSelect, DateChooser, ExpandableTextarea, ADDED_BY_FILTER,
    useToast, useCurrencyFormatter, useDateFormatter, useServerTable, useT,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_STYLES = {
    allocated: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    unallocated: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    maintenance: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

const EMPTY_FORM = {
    name: '', asset_code: '', category_id: '', branch_id: '', quantity: 1,
    purchase_date: '', purchase_price: '', model: '', serial_number: '',
    warranty_expiry_date: '', description: '', is_allocatable: true,
};

const today = () => new Date().toISOString().slice(0, 10);

export default function AssetsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const STATUS_LABELS = { allocated: t('allocated'), unallocated: t('unallocated'), maintenance: t('maintenance') };
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const can = (p) => !permissions?.length || permissions.includes(p);

    const table = useServerTable('asset/api/assets');
    const [meta, setMeta] = useState({ categories: [], branches: [], next_code: '' });
    const [saving, setSaving] = useState(false);

    const [editing, setEditing] = useState(null);      // asset row or null
    const [formOpen, setFormOpen] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [imageFile, setImageFile] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [allocating, setAllocating] = useState(null);
    const [allocForm, setAllocForm] = useState({ receiver_id: '', allocated_qty: 1, allocated_date: today(), reason: '' });
    const [maintaining, setMaintaining] = useState(null);
    const [maintForm, setMaintForm] = useState({ assigned_to: '', details: '', start_date: today() });

    const loadMeta = useCallback(async () => {
        try {
            const res = await axios.get('asset/api/meta');
            setMeta(res.data.data || {});
        } catch (e) { /* leave empty */ }
    }, []);

    useEffect(() => { loadMeta(); }, [loadMeta]);

    const openCreate = () => {
        setEditing(null);
        setForm({ ...EMPTY_FORM, asset_code: meta.next_code || '' });
        setImageFile(null);
        setFormOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name, asset_code: row.asset_code, category_id: row.category_id,
            branch_id: row.branch_id, quantity: row.quantity,
            purchase_date: row.purchase_date || '', purchase_price: row.purchase_price ?? '',
            model: row.model || '', serial_number: row.serial_number || '',
            warranty_expiry_date: row.warranty_expiry_date || '', description: row.description || '',
            is_allocatable: !!row.is_allocatable,
        });
        setImageFile(null);
        setFormOpen(true);
    };

    const save = async () => {
        setSaving(true);
        try {
            const fd = new FormData();
            Object.entries(form).forEach(([k, v]) => {
                if (k === 'asset_code' && editing) return; // code immutable
                fd.append(k, k === 'is_allocatable' ? (v ? 1 : 0) : (v ?? ''));
            });
            if (imageFile) fd.append('image', imageFile);

            if (editing) {
                await axios.post(`asset/api/assets/${editing.id}`, fd); // POST → multipart update route
                toast.success(t('Asset updated'));
            } else {
                await axios.post('asset/api/assets', fd);
                toast.success(t('Asset created'));
            }
            setFormOpen(false);
            table.refresh();
            loadMeta();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`asset/api/assets/${deleting.id}`);
            toast.success(t('Asset deleted'));
            setDeleting(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const doAllocate = async () => {
        setSaving(true);
        try {
            await axios.post(`asset/api/assets/${allocating.id}/allocate`, allocForm);
            toast.success(t('Asset allocated'));
            setAllocating(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Allocation failed'));
        } finally {
            setSaving(false);
        }
    };

    const doMaintenance = async () => {
        setSaving(true);
        try {
            await axios.post(`asset/api/assets/${maintaining.id}/maintenance`, maintForm);
            toast.success(t('Asset sent to maintenance'));
            setMaintaining(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed'));
        } finally {
            setSaving(false);
        }
    };

    const statusBadge = (s) => (
        <span className={`text-xs px-2 py-0.5 rounded-full font-medium ${STATUS_STYLES[s] || ''}`}>
            {STATUS_LABELS[s] || s}
        </span>
    );

    const tableFilters = useMemo(() => [
        {
            key: 'branch_id',
            label: t('Branch'),
            options: [
                { value: 'none', label: t('Company-wide') },
                ...(meta.branches || []).map((b) => ({ value: String(b.id), label: b.name })),
            ],
            accessor: (row) => (row.branch_id ? String(row.branch_id) : 'none'),
        },
        ...(meta.categories?.length ? [{
            key: 'category_id',
            label: t('Category'),
            options: meta.categories.map((c) => ({ value: String(c.id), label: c.name })),
            accessor: (row) => String(row.category_id),
        }] : []),
        {
            key: 'status',
            label: t('Status'),
            options: [
                { value: 'unallocated', label: t('Unallocated') },
                { value: 'allocated', label: t('Allocated') },
                { value: 'maintenance', label: t('Maintenance') },
            ],
            accessor: (row) => row.status,
        },
        ADDED_BY_FILTER,
    ], [meta.branches, meta.categories, t]);

    const columns = useMemo(() => [
        { key: 'asset_code', label: t('Code'), render: (r) => <span className="font-mono text-xs">{r.asset_code}</span> },
        { key: 'name', label: t('Asset'), render: (r) => (
            <div className="flex items-center gap-2">
                {r.image
                    ? <img src={`asset/api/assets/${r.id}/image`} alt="" className="w-8 h-8 rounded object-cover" />
                    : <ImageIcon className="w-4 h-4 text-slate-300" />}
                <div>
                    <div className="font-medium">{r.name}</div>
                    {r.model && <div className="text-xs text-slate-400">{r.model}</div>}
                </div>
            </div>
        ) },
        { key: 'category', label: t('Category'), render: (r) => r.category?.name || '—' },
        { key: 'branch', label: t('Branch'), render: (r) => r.branch?.name || t('Company-wide') },
        { key: 'qty', label: t('Qty'), className: 'text-right', render: (r) => (
            <span>{r.allocated_qty_sum > 0 ? t('{avail}/{total} avail.', { avail: r.quantity - r.allocated_qty_sum, total: r.quantity }) : r.quantity}</span>
        ) },
        { key: 'purchase_price', label: t('Price'), className: 'text-right', render: (r) => formatCurrency(r.purchase_price) },
        { key: 'warranty_expiry_date', label: t('Warranty'), render: (r) => r.warranty_expiry_date ? formatDate(r.warranty_expiry_date) : '—' },
        { key: 'status', label: t('Status'), render: (r) => statusBadge(r.status) },
    ], [formatCurrency, formatDate, t]);

    const rowActions = useMemo(() => [
        ...(can('asset.allocate') ? [{
            label: t('Allocate'), icon: UserCheck, onClick: (r) => {
                setAllocating(r);
                setAllocForm({ receiver_id: '', allocated_qty: 1, allocated_date: today(), reason: '' });
            },
            show: (r) => r.status !== 'maintenance' && r.is_allocatable && (r.quantity - (r.allocated_qty_sum || 0)) > 0,
        }] : []),
        ...(can('asset.maintenance') ? [{
            label: t('Send to Maintenance'), icon: Wrench, onClick: (r) => {
                setMaintaining(r);
                setMaintForm({ assigned_to: '', details: '', start_date: today() });
            },
            show: (r) => r.status === 'unallocated',
        }] : []),
        ...(can('asset.edit') ? [{ label: t('Edit'), icon: Pencil, onClick: openEdit }] : []),
        ...(can('asset.delete') ? [{
            label: t('Delete'), icon: Trash2, danger: true, onClick: (r) => setDeleting(r),
            show: (r) => r.status === 'unallocated',
        }] : []),
    ], [permissions, t]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title={t('Assets')}
                columns={columns}
                permissions={permissions}
                searchable
                searchPlaceholder={t('Search code, name, serial…')}
                filters={tableFilters}
                exportFilename="assets"
                emptyMessage={t('No assets yet — click Add Asset.')}
                rowActions={rowActions}
                actions={can('asset.create') && <Button icon={Plus} size="sm" onClick={openCreate}>{t('Add Asset')}</Button>}
            />

            {/* Create / Edit */}
            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit {code}', { code: editing.asset_code }) : t('Add Asset')} size="xl">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div><FormLabel required>{t('Name')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
                    <div><FormLabel>{t('Asset Code')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.asset_code} onChange={(e) => setForm({ ...form, asset_code: e.target.value })} disabled={!!editing} placeholder={meta.next_code} /></div>
                    <div><FormLabel required>{t('Category')}</FormLabel>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={form.category_id}
                                onChange={(val) => setForm({ ...form, category_id: val })}
                                options={meta.categories || []}
                                itemLabel={(c) => c.name}
                                placeholder={t('Select category')}
                                showSearchIcon={false}
                            />
                        </div>
                    </div>
                    <div><FormLabel>{t('Branch')}</FormLabel>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={form.branch_id}
                                onChange={(val) => setForm({ ...form, branch_id: val })}
                                options={meta.branches || []}
                                itemLabel={(b) => b.name}
                                placeholder={t('Company-wide (all branches)')}
                                showSearchIcon={false}
                            />
                        </div>
                    </div>
                    <div><FormLabel required>{t('Quantity')}</FormLabel><input type="number" min="1" className={`${inputCls} mt-1.5`} value={form.quantity} onChange={(e) => setForm({ ...form, quantity: e.target.value })} /></div>
                    <div><FormLabel>{t('Purchase Price')}</FormLabel><input type="number" step="0.0001" min="0" className={`${inputCls} mt-1.5`} value={form.purchase_price} onChange={(e) => setForm({ ...form, purchase_price: e.target.value })} /></div>
                    <div><FormLabel>{t('Purchase Date')}</FormLabel><div className="mt-1.5"><DateChooser value={form.purchase_date} onChange={(v) => setForm({ ...form, purchase_date: v })} /></div></div>
                    <div><FormLabel>{t('Warranty Expiry')}</FormLabel><div className="mt-1.5"><DateChooser value={form.warranty_expiry_date} onChange={(v) => setForm({ ...form, warranty_expiry_date: v })} /></div></div>
                    <div><FormLabel>{t('Model')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.model} onChange={(e) => setForm({ ...form, model: e.target.value })} /></div>
                    <div><FormLabel>{t('Serial Number')}</FormLabel><input className={`${inputCls} mt-1.5`} value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} /></div>
                    <div className="md:col-span-2"><FormLabel>{t('Description')}</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={form.description} onChange={(v) => setForm({ ...form, description: v })} /></div>
                    <div><FormLabel>{t('Image')}</FormLabel><input type="file" accept="image/jpeg,image/png,image/webp,image/gif" className={`${inputCls} mt-1.5`} onChange={(e) => setImageFile(e.target.files[0] || null)} /></div>
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 mt-6">
                        <input type="checkbox" checked={form.is_allocatable} onChange={(e) => setForm({ ...form, is_allocatable: e.target.checked })} />
                        {t('Allocatable to users')}
                    </label>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                    <Button onClick={save} disabled={saving}>{saving ? t('Saving…') : t('Save')}</Button>
                </div>
            </Modal>

            {/* Allocate */}
            <Modal isOpen={!!allocating} onClose={() => setAllocating(null)} title={t('Allocate {code}', { code: allocating?.asset_code })} size="md">
                <div className="space-y-4">
                    <div><FormLabel required>{t('Assign To')}</FormLabel>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={allocForm.receiver_id}
                                onChange={(val) => setAllocForm({ ...allocForm, receiver_id: val })}
                                endpoint="api/users/search"
                                resolveEndpoint={(id) => `api/users/${id}`}
                                valueKey="id"
                                itemLabel={(u) => u.name || `#${u.id}`}
                                itemSublabel={(u) => u.email || null}
                                placeholder={t('Select a user')}
                            />
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-4">
                        <div><FormLabel required>{t('Quantity')}</FormLabel><input type="number" min="1" max={allocating ? allocating.quantity - (allocating.allocated_qty_sum || 0) : 1} className={`${inputCls} mt-1.5`} value={allocForm.allocated_qty} onChange={(e) => setAllocForm({ ...allocForm, allocated_qty: e.target.value })} /></div>
                        <div><FormLabel required>{t('Date')}</FormLabel><div className="mt-1.5"><DateChooser value={allocForm.allocated_date} onChange={(v) => setAllocForm({ ...allocForm, allocated_date: v })} /></div></div>
                    </div>
                    <div><FormLabel>{t('Reason')}</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={allocForm.reason} onChange={(v) => setAllocForm({ ...allocForm, reason: v })} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setAllocating(null)}>{t('Cancel')}</Button>
                    <Button onClick={doAllocate} disabled={saving || !allocForm.receiver_id}>{saving ? t('Allocating…') : t('Allocate')}</Button>
                </div>
            </Modal>

            {/* Send to maintenance */}
            <Modal isOpen={!!maintaining} onClose={() => setMaintaining(null)} title={t('Send {code} to Maintenance', { code: maintaining?.asset_code })} size="md">
                <div className="space-y-4">
                    <div><FormLabel>{t('Assign To (technician)')}</FormLabel>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={maintForm.assigned_to}
                                onChange={(val) => setMaintForm({ ...maintForm, assigned_to: val })}
                                endpoint="api/users/search"
                                resolveEndpoint={(id) => `api/users/${id}`}
                                valueKey="id"
                                itemLabel={(u) => u.name || `#${u.id}`}
                                itemSublabel={(u) => u.email || null}
                                placeholder={t('Unassigned')}
                            />
                        </div>
                    </div>
                    <div><FormLabel>{t('Start Date')}</FormLabel><div className="mt-1.5"><DateChooser value={maintForm.start_date} onChange={(v) => setMaintForm({ ...maintForm, start_date: v })} /></div></div>
                    <div><FormLabel>{t('Send Details')}</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={maintForm.details} onChange={(v) => setMaintForm({ ...maintForm, details: v })} placeholder={t('Fault description, vendor, courier info…')} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setMaintaining(null)}>{t('Cancel')}</Button>
                    <Button onClick={doMaintenance} disabled={saving}>{saving ? t('Sending…') : t('Send to Maintenance')}</Button>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                title={t('Delete Asset')}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: `${deleting?.asset_code} — ${deleting?.name}` })}
                onConfirm={destroy}
                onCancel={() => setDeleting(null)}
            />
        </div>
    );
}
