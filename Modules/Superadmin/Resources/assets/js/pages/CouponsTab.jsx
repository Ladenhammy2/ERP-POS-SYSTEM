import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, RefreshCw } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, DeleteConfirmation, useToast, useServerTable, useDateFormatter } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

const EMPTY = { code: '', discount_type: 'percent', amount: '', max_uses: '', expires_at: '', is_active: true };

export default function CouponsTab() {
    const toast = useToast();
    const { formatDate } = useDateFormatter();
    const { bill } = useBillingFormatter();
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);

    const table = useServerTable('superadmin/api/coupons', { defaultSort: 'id', defaultDir: 'desc' });

    const open = (row) => {
        setEditing(row || { id: null });
        setForm(row ? { ...EMPTY, ...row, expires_at: row.expires_at ? row.expires_at.slice(0, 10) : '' } : EMPTY);
    };

    const save = async () => {
        setSaving(true);
        const payload = { ...form, amount: Number(form.amount) || 0, max_uses: form.max_uses === '' ? null : Number(form.max_uses), expires_at: form.expires_at || null };
        try {
            const res = editing.id
                ? await axios.put(`superadmin/api/coupons/${editing.id}`, payload)
                : await axios.post('superadmin/api/coupons', payload);
            toast.success(res.data.message);
            setEditing(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        } finally {
            setSaving(false);
        }
    };

    const remove = async () => {
        try {
            const res = await axios.delete(`superadmin/api/coupons/${deleting.id}`);
            toast.success(res.data.message);
            setDeleting(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Delete failed');
            setDeleting(null);
        }
    };

    const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));

    const columns = useMemo(() => [
        { key: 'code', label: 'Code', sortable: true, render: (row) => <span className="font-mono font-semibold text-slate-800 dark:text-slate-100">{row.code}</span> },
        { key: 'discount', label: 'Discount', render: (row) => row.discount_type === 'percent' ? `${Number(row.amount)}%` : `Fixed ${bill(row.amount)}` },
        { key: 'usage', label: 'Usage', render: (row) => `${row.used_count}${row.max_uses ? ` / ${row.max_uses}` : ' / ∞'}` },
        { key: 'expires_at', label: 'Expires', sortable: true, render: (row) => row.expires_at ? formatDate(row.expires_at) : <span className="text-slate-400">Never</span> },
        { key: 'is_active', label: 'Status', render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}`}>
                {row.is_active ? 'Active' : 'Inactive'}
            </span>
        ) },
    ], [formatDate, bill]);

    const rowActions = useMemo(() => [
        { key: 'edit', label: 'Edit', icon: Pencil, onClick: open },
        { key: 'delete', label: 'Delete', icon: Trash2, onClick: (row) => setDeleting(row) },
    ], [table]);

    const inputCls = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100';

    return (
        <>
            <DataTable
                title="Coupons"
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder="Search code…"
                emptyMessage="No coupons yet."
                rowActions={rowActions}
                actions={<>
                    <Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>Refresh</Button>
                    <Button icon={Plus} size="sm" variant="primary" onClick={() => open(null)}>New Coupon</Button>
                </>}
            />

            <Modal isOpen={!!editing} onClose={() => setEditing(null)} title={editing?.id ? 'Edit Coupon' : 'New Coupon'} size="md">
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>Code</FormLabel>
                        <input className={`${inputCls} font-mono uppercase`} value={form.code} onChange={set('code')} />
                    </div>
                    <div>
                        <FormLabel>Type</FormLabel>
                        <select className={inputCls} value={form.discount_type} onChange={set('discount_type')}>
                            <option value="percent">Percent</option>
                            <option value="fixed">Fixed amount</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>{form.discount_type === 'percent' ? 'Percent (0–100)' : 'Amount'}</FormLabel>
                        <input type="number" min="0" step="0.01" className={inputCls} value={form.amount} onChange={set('amount')} />
                    </div>
                    <div>
                        <FormLabel>Max uses (blank = unlimited)</FormLabel>
                        <input type="number" min="1" className={inputCls} value={form.max_uses ?? ''} onChange={set('max_uses')} />
                    </div>
                    <div className="col-span-2">
                        <FormLabel>Expires (blank = never)</FormLabel>
                        <input type="date" className={inputCls} value={form.expires_at || ''} onChange={set('expires_at')} />
                    </div>
                    <label className="col-span-2 flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" checked={!!form.is_active} onChange={set('is_active')} /> Active
                    </label>
                    <div className="col-span-2 flex justify-end gap-2 pt-2">
                        <Button variant="secondary" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button variant="primary" disabled={saving || !form.code} onClick={save}>{saving ? 'Saving…' : 'Save'}</Button>
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={remove}
                title="Delete Coupon"
                message={deleting ? `Delete coupon "${deleting.code}"?` : ''}
            />
        </>
    );
}
