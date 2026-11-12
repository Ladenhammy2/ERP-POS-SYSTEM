import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { PauseCircle, PlayCircle, LogIn, RefreshCw, PackageCheck } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, useToast, useServerTable } from '@shared';

const STATUS_STYLES = {
    active: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    trial: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-400',
    pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    expired: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    cancelled: 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    none: 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400',
};

export default function BusinessesTab() {
    const toast = useToast();
    const [busy, setBusy] = useState(null);
    const [assigning, setAssigning] = useState(null);
    const [assignForm, setAssignForm] = useState({ package_id: '', ends_at: '' });
    const [packages, setPackages] = useState(null);
    const [saving, setSaving] = useState(false);

    const table = useServerTable('superadmin/api/businesses', { defaultSort: 'name', defaultDir: 'asc' });

    const openAssign = async (row) => {
        setAssigning(row);
        setAssignForm({ package_id: row.subscription?.package?.id || '', ends_at: '' });
        if (packages === null) {
            try {
                const res = await axios.get('superadmin/api/packages');
                setPackages(res.data.data || []);
            } catch (e) {
                toast.error('Failed to load packages');
                setPackages([]);
            }
        }
    };

    const saveAssign = async () => {
        if (!assignForm.package_id) return;
        setSaving(true);
        try {
            const res = await axios.post(`superadmin/api/businesses/${assigning.id}/assign-package`, {
                package_id: Number(assignForm.package_id),
                ends_at: assignForm.ends_at || null,
            });
            toast.success(res.data.message || 'Package assigned');
            setAssigning(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Assign failed');
        } finally {
            setSaving(false);
        }
    };

    const act = async (row, action, confirmText) => {
        if (confirmText && !window.confirm(confirmText)) return;
        setBusy(`${action}:${row.id}`);
        try {
            const res = await axios.post(`superadmin/api/businesses/${row.id}/${action}`);
            toast.success(res.data.message || 'Done');
            if (action === 'impersonate') {
                window.location.reload();
                return;
            }
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Action failed');
        } finally {
            setBusy(null);
        }
    };

    const columns = useMemo(() => [
        { key: 'name', label: 'Business', sortable: true, render: (row) => (
            <div>
                <p className="font-medium text-slate-800 dark:text-slate-100">{row.name}</p>
                <p className="text-xs text-slate-400">{row.email || '—'}</p>
            </div>
        ) },
        { key: 'owner', label: 'Owner', accessor: (row) => row.owner?.name || '—',
            render: (row) => row.owner ? (
                <div>
                    <p className="text-slate-700 dark:text-slate-200">{row.owner.name}</p>
                    <p className="text-xs text-slate-400">{row.owner.email}</p>
                </div>
            ) : <span className="text-slate-400">—</span> },
        { key: 'users_count', label: 'Users', sortable: true },
        { key: 'subscription', label: 'Package', render: (row) => (
            <div>
                <p className="text-slate-700 dark:text-slate-200">{row.subscription?.package?.name || '—'}</p>
                <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-medium ${STATUS_STYLES[row.subscription?.status || 'none']}`}>
                    {row.subscription?.status || 'none'}
                </span>
            </div>
        ) },
        { key: 'ends', label: 'Expires',
            accessor: (row) => row.subscription?.ends_at || row.subscription?.trial_ends_at || '',
            render: (row) => {
                const end = row.subscription?.ends_at || row.subscription?.trial_ends_at;
                return end
                    ? <span className="text-slate-600 dark:text-slate-300">{new Date(end).toLocaleDateString()}</span>
                    : <span className="text-slate-400">—</span>;
            } },
        { key: 'is_active', label: 'Status', render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${row.is_active ? STATUS_STYLES.active : STATUS_STYLES.expired}`}>
                {row.is_active ? 'Active' : 'Suspended'}
            </span>
        ) },
        { key: 'created_at', label: 'Registered', format: 'datetime', sortable: true },
    ], []);

    const rowActions = useMemo(() => [
        { key: 'assign', label: 'Assign package', icon: PackageCheck, onClick: openAssign },
        { key: 'impersonate', label: 'Login as', icon: LogIn,
            onClick: (row) => act(row, 'impersonate', `Log in as the owner of "${row.name}"?`),
            disabled: (row) => busy === `impersonate:${row.id}` },
        { key: 'toggle', label: 'Suspend / Activate', icon: PauseCircle,
            render: undefined,
            onClick: (row) => act(row, row.is_active ? 'suspend' : 'activate',
                row.is_active ? `Suspend "${row.name}"? Its users will lose access.` : `Activate "${row.name}"?`),
            disabled: (row) => busy?.endsWith(`:${row.id}`) },
    ], [busy, table]);

    const tableFilters = useMemo(() => [
        { key: 'is_active', label: 'Account', options: [
            { value: '1', label: 'Active' }, { value: '0', label: 'Suspended' },
        ], accessor: (row) => String(row.is_active ? 1 : 0) },
        { key: 'subscription_status', label: 'Subscription', options: [
            { value: 'trial', label: 'Trial' }, { value: 'active', label: 'Active' },
            { value: 'pending', label: 'Pending' }, { value: 'expired', label: 'Expired' },
            { value: 'cancelled', label: 'Cancelled' },
        ], accessor: (row) => row.subscription?.status },
    ], []);

    return (
        <>
            <DataTable
                title="Businesses"
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder="Search name or email…"
                filters={tableFilters}
                emptyMessage="No businesses registered yet."
                rowActions={rowActions}
                actions={<Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>Refresh</Button>}
            />

            <Modal isOpen={!!assigning} onClose={() => setAssigning(null)} title="Assign Package" size="md">
                {assigning && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            Assign a package to <strong>{assigning.name}</strong> directly — no payment
                            is recorded. The package's limits and module allowlist take effect
                            immediately.
                            {assigning.subscription && (
                                <> Current: <strong>{assigning.subscription.package?.name || '—'}</strong> ({assigning.subscription.status}).</>
                            )}
                        </p>
                        <div>
                            <FormLabel>Package</FormLabel>
                            <select
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100"
                                value={assignForm.package_id}
                                onChange={(e) => setAssignForm((f) => ({ ...f, package_id: e.target.value }))}
                            >
                                <option value="">{packages === null ? 'Loading…' : 'Select a package…'}</option>
                                {(packages || []).map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}{p.is_active ? '' : ' (internal)'} — {p.enabled_modules === null ? 'all modules' : `${(p.enabled_modules || []).length} modules`}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <FormLabel>Expiry date (blank = never expires)</FormLabel>
                            <input
                                type="date"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100"
                                value={assignForm.ends_at}
                                onChange={(e) => setAssignForm((f) => ({ ...f, ends_at: e.target.value }))}
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" onClick={() => setAssigning(null)}>Cancel</Button>
                            <Button variant="primary" disabled={saving || !assignForm.package_id} onClick={saveAssign}>
                                {saving ? 'Assigning…' : 'Assign'}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
        </>
    );
}
