import React, { useMemo, useState, useEffect } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, RefreshCw } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, DeleteConfirmation, useToast, useServerTable } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

const LIMIT_FIELDS = [
    { key: 'branch_limit', label: 'Branch limit' },
    { key: 'user_limit', label: 'User limit' },
    { key: 'product_limit', label: 'Product limit' },
    { key: 'invoice_limit', label: 'Invoice limit / cycle' },
];

const EMPTY = {
    name: '', description: '', price: '', interval: 'month',
    trial_days: 14, grace_days: 3, sort_order: 0,
    branch_limit: '', user_limit: '', product_limit: '', invoice_limit: '',
    enabled_modules: null,
    is_active: true,
};

export default function PackagesTab() {
    const toast = useToast();
    const { bill } = useBillingFormatter();
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const [modules, setModules] = useState([]);

    const table = useServerTable('superadmin/api/packages', { defaultSort: 'sort_order', defaultDir: 'asc' });

    // The global module manifests — the checkbox catalog. enabled_modules
    // is an allowlist against these names; Superadmin is always granted by
    // the gate so it renders locked-on.
    useEffect(() => {
        axios.get('api/modules')
            .then((res) => setModules(Array.isArray(res.data) ? res.data : []))
            .catch(() => {});
    }, []);

    const open = (row) => {
        setEditing(row || { id: null });
        setForm(row ? { ...EMPTY, ...row } : EMPTY);
    };

    const toggleModule = (name) => {
        const all = modules.map((m) => m.name);
        const current = form.enabled_modules == null ? all : form.enabled_modules;
        const next = current.includes(name) ? current.filter((n) => n !== name) : [...current, name];
        // Checking every module collapses back to null ("all"), which also
        // auto-grants modules installed later.
        setForm((f) => ({ ...f, enabled_modules: next.length >= all.length ? null : next }));
    };

    const save = async () => {
        setSaving(true);
        const payload = { ...form };
        LIMIT_FIELDS.forEach(({ key }) => { payload[key] = payload[key] === '' || payload[key] === null ? null : Number(payload[key]); });
        ['trial_days', 'grace_days', 'sort_order'].forEach((k) => { payload[k] = Number(payload[k]) || 0; });
        payload.price = Number(payload.price) || 0;
        try {
            const res = editing.id
                ? await axios.put(`superadmin/api/packages/${editing.id}`, payload)
                : await axios.post('superadmin/api/packages', payload);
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
            const res = await axios.delete(`superadmin/api/packages/${deleting.id}`);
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
        { key: 'name', label: 'Package', sortable: true, render: (row) => (
            <div>
                <p className="font-medium text-slate-800 dark:text-slate-100">{row.name}</p>
                <p className="text-xs text-slate-400">{row.description || ''}</p>
            </div>
        ) },
        { key: 'price', label: 'Price', sortable: true,
            render: (row) => `${bill(row.price)} / ${row.interval}` },
        { key: 'limits', label: 'Limits', render: (row) => (
            <span className="text-xs text-slate-500 dark:text-slate-400">
                {LIMIT_FIELDS.map(({ key, label }) => `${label.split(' ')[0]}: ${row[key] ?? '∞'}`).join(' · ')}
            </span>
        ) },
        { key: 'trial_days', label: 'Trial', sortable: true, accessor: (row) => `${row.trial_days}d`,
            render: (row) => `${row.trial_days}d` },
        { key: 'enabled_modules', label: 'Modules', render: (row) => (
            <span className="text-xs text-slate-500 dark:text-slate-400">
                {row.enabled_modules === null
                    ? 'All'
                    : `${(row.enabled_modules || []).length} of ${modules.length}`}
            </span>
        ) },
        { key: 'subscriptions_count', label: 'Subs', sortable: true },
        { key: 'is_active', label: 'Status', render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}`}>
                {row.is_active ? 'Active' : 'Inactive'}
            </span>
        ) },
    ], [bill, modules]);

    const rowActions = useMemo(() => [
        { key: 'edit', label: 'Edit', icon: Pencil, onClick: open },
        { key: 'delete', label: 'Delete', icon: Trash2, onClick: (row) => setDeleting(row) },
    ], [table]);

    const inputCls = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100';

    return (
        <>
            <DataTable
                title="Subscription Packages"
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder="Search packages…"
                emptyMessage="No packages defined yet."
                rowActions={rowActions}
                actions={<>
                    <Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>Refresh</Button>
                    <Button icon={Plus} size="sm" variant="primary" onClick={() => open(null)}>New Package</Button>
                </>}
            />

            <Modal isOpen={!!editing} onClose={() => setEditing(null)} title={editing?.id ? 'Edit Package' : 'New Package'} size="lg">
                <div className="grid grid-cols-2 gap-4">
                    <div className="col-span-2">
                        <FormLabel>Name</FormLabel>
                        <input className={inputCls} value={form.name} onChange={set('name')} />
                    </div>
                    <div className="col-span-2">
                        <FormLabel>Description</FormLabel>
                        <textarea className={inputCls} rows={2} value={form.description || ''} onChange={set('description')} />
                    </div>
                    <div>
                        <FormLabel>Price</FormLabel>
                        <input type="number" min="0" step="0.01" className={inputCls} value={form.price} onChange={set('price')} />
                    </div>
                    <div>
                        <FormLabel>Billing interval</FormLabel>
                        <select className={inputCls} value={form.interval} onChange={set('interval')}>
                            <option value="month">Monthly</option>
                            <option value="year">Yearly</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>Trial days</FormLabel>
                        <input type="number" min="0" className={inputCls} value={form.trial_days} onChange={set('trial_days')} />
                    </div>
                    <div>
                        <FormLabel>Grace days after expiry</FormLabel>
                        <input type="number" min="0" className={inputCls} value={form.grace_days} onChange={set('grace_days')} />
                    </div>
                    {LIMIT_FIELDS.map(({ key, label }) => (
                        <div key={key}>
                            <FormLabel>{label} (blank = unlimited)</FormLabel>
                            <input type="number" min="1" className={inputCls} value={form[key] ?? ''} onChange={set(key)} />
                        </div>
                    ))}
                    <div>
                        <FormLabel>Sort order</FormLabel>
                        <input type="number" min="0" className={inputCls} value={form.sort_order} onChange={set('sort_order')} />
                    </div>
                    <div className="col-span-2">
                        <FormLabel>Module access</FormLabel>
                        <p className="mb-2 text-xs text-slate-400">
                            Companies on this package can only use the checked modules — unchecked
                            modules disappear from their navigation and their APIs return 403.
                            Check every module to grant all (including modules installed later).
                        </p>
                        <div className="grid grid-cols-3 gap-2">
                            {modules.map((m) => {
                                const always = m.name === 'Superadmin';
                                const checked = always
                                    || form.enabled_modules == null
                                    || (form.enabled_modules || []).includes(m.name);
                                return (
                                    <label key={m.name}
                                        className={`flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200 ${always ? 'opacity-60' : 'cursor-pointer'}`}>
                                        <input type="checkbox" disabled={always} checked={!!checked}
                                            onChange={() => toggleModule(m.name)} />
                                        {m.title || m.name}{always ? ' (always)' : ''}
                                    </label>
                                );
                            })}
                        </div>
                    </div>
                    <label className="col-span-2 flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" checked={!!form.is_active} onChange={set('is_active')} />
                        Active — visible on the registration &amp; checkout pages
                    </label>
                    <div className="col-span-2 flex justify-end gap-2 pt-2">
                        <Button variant="secondary" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button variant="primary" disabled={saving || !form.name} onClick={save}>{saving ? 'Saving…' : 'Save'}</Button>
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={remove}
                title="Delete Package"
                message={deleting ? `Delete "${deleting.name}"? Packages with subscriptions cannot be deleted.` : ''}
            />
        </>
    );
}
