import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Pencil, CheckCircle2, Paperclip } from 'lucide-react';
import {
    DataTable, Button, Modal, FormLabel, AsyncSelect, DateChooser,
    ExpandableTextarea, ADDED_BY_FILTER, useToast, useCurrencyFormatter, useDateFormatter, useServerTable,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_STYLES = {
    pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    in_progress: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
};

const TABLE_FILTERS = [
    {
        key: 'status',
        label: 'Status',
        options: [
            { value: 'pending', label: 'Pending' },
            { value: 'in_progress', label: 'In Progress' },
            { value: 'completed', label: 'Completed' },
        ],
        accessor: (row) => row.status,
    },
    {
        key: 'branch_id',
        label: 'Branch',
        asyncOptions: { endpoint: 'api/branches/search', valueKey: 'id', labelKey: 'name' },
        accessor: (row) => String(row.branch_id || ''),
    },
    {
        key: 'assigned_to',
        label: 'Assigned To',
        asyncOptions: { endpoint: 'api/users/search', valueKey: 'id', labelKey: 'name' },
        accessor: (row) => String(row.assigned_to || ''),
    },
    ADDED_BY_FILTER,
];

export default function MaintenancePage({ permissions = [] }) {
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const can = (p) => !permissions?.length || permissions.includes(p);

    const table = useServerTable('asset/api/maintenances');
    const [saving, setSaving] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState({});
    const [attachment, setAttachment] = useState(null);



    const openEdit = (row) => {
        setEditing(row);
        setForm({
            assigned_to: row.assigned_to || '', details: row.details || '',
            maintenance_note: row.maintenance_note || '', status: row.status,
            cost: row.cost ?? '', start_date: row.start_date || '', completion_date: row.completion_date || '',
        });
        setAttachment(null);
    };

    const save = async () => {
        setSaving(true);
        try {
            const fd = new FormData();
            Object.entries(form).forEach(([k, v]) => fd.append(k, v ?? ''));
            if (attachment) fd.append('attachment', attachment);
            await axios.post(`asset/api/maintenances/${editing.id}`, fd);
            toast.success('Maintenance updated');
            setEditing(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Update failed');
        } finally {
            setSaving(false);
        }
    };

    const complete = async (row) => {
        try {
            await axios.post(`asset/api/maintenances/${row.id}/complete`);
            toast.success('Maintenance completed — asset unallocated');
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed');
        }
    };

    const columns = useMemo(() => [
        { key: 'maintenance_code', label: 'Code', render: (r) => <span className="font-mono text-xs">{r.maintenance_code}</span> },
        { key: 'asset', label: 'Asset', render: (r) => (
            <div>
                <div className="font-medium">{r.asset?.name}</div>
                <div className="text-xs text-slate-400 font-mono">{r.asset?.asset_code}</div>
            </div>
        ) },
        { key: 'assignee', label: 'Assigned To', render: (r) => r.assignee?.name || '—' },
        { key: 'status', label: 'Status', render: (r) => (
            <span className={`text-xs px-2 py-0.5 rounded-full font-medium ${STATUS_STYLES[r.status]}`}>
                {r.status.replace('_', ' ')}
            </span>
        ) },
        { key: 'cost', label: 'Cost', className: 'text-right', render: (r) => formatCurrency(r.cost) },
        { key: 'start_date', label: 'Started', render: (r) => r.start_date ? formatDate(r.start_date) : '—' },
        { key: 'completion_date', label: 'Completed', render: (r) => r.completion_date ? formatDate(r.completion_date) : '—' },
        { key: 'attachment', label: '', className: 'text-center', render: (r) => r.attachment
            ? <a href={`asset/api/maintenances/${r.id}/attachment`} className="text-indigo-500 hover:text-indigo-700"><Paperclip className="w-4 h-4 inline" /></a>
            : '—' },
    ], [formatCurrency, formatDate]);

    const rowActions = useMemo(() => can('asset.maintenance') ? [
        { label: 'Edit / Update', icon: Pencil, onClick: openEdit },
        { label: 'Mark Complete', icon: CheckCircle2, variant: 'success', onClick: complete, show: (r) => r.status !== 'completed' },
    ] : [], [permissions]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title="Asset Maintenance"
                columns={columns}
                permissions={permissions}
                searchable
                searchPlaceholder="Search code, asset, assignee…"
                filters={TABLE_FILTERS}
                exportFilename="asset-maintenance"
                emptyMessage="No assets under maintenance."
                rowActions={rowActions}
            />

            <Modal isOpen={!!editing} onClose={() => setEditing(null)} title={`Maintenance ${editing?.maintenance_code}`} size="lg">
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div><FormLabel>Assign To</FormLabel>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={form.assigned_to}
                                onChange={(val) => setForm({ ...form, assigned_to: val })}
                                endpoint="api/users/search"
                                resolveEndpoint={(id) => `api/users/${id}`}
                                valueKey="id"
                                itemLabel={(u) => u.name || `#${u.id}`}
                                itemSublabel={(u) => u.email || null}
                                placeholder="Unassigned"
                            />
                        </div>
                    </div>
                    <div><FormLabel>Status</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
                            <option value="pending">Pending</option>
                            <option value="in_progress">In Progress</option>
                            <option value="completed">Completed</option>
                        </select>
                        <p className="text-xs text-slate-500 mt-1">Setting to Completed returns the asset to unallocated.</p>
                    </div>
                    <div><FormLabel>Start Date</FormLabel><div className="mt-1.5"><DateChooser value={form.start_date} onChange={(v) => setForm({ ...form, start_date: v })} /></div></div>
                    <div><FormLabel>Completion Date</FormLabel><div className="mt-1.5"><DateChooser value={form.completion_date} onChange={(v) => setForm({ ...form, completion_date: v })} /></div></div>
                    <div><FormLabel>Cost</FormLabel><input type="number" step="0.0001" min="0" className={`${inputCls} mt-1.5`} value={form.cost} onChange={(e) => setForm({ ...form, cost: e.target.value })} /></div>
                    <div><FormLabel>Attachment (invoice/receipt)</FormLabel><input type="file" className={`${inputCls} mt-1.5`} onChange={(e) => setAttachment(e.target.files[0] || null)} /></div>
                    <div className="md:col-span-2"><FormLabel>Send Details</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={form.details} onChange={(v) => setForm({ ...form, details: v })} /></div>
                    <div className="md:col-span-2"><FormLabel>Maintenance Notes</FormLabel><ExpandableTextarea className={`${inputCls} mt-1.5`} value={form.maintenance_note} onChange={(v) => setForm({ ...form, maintenance_note: v })} placeholder="Work performed, parts replaced…" /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setEditing(null)}>Cancel</Button>
                    <Button onClick={save} disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
                </div>
            </Modal>
        </div>
    );
}
