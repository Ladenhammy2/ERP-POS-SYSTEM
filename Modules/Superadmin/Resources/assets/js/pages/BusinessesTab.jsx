import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { PauseCircle, PlayCircle, LogIn, RefreshCw, PackageCheck } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, useToast, useServerTable, useT, useDateFormatter } from '@shared';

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
    const t = useT();
    const { formatDate } = useDateFormatter();
    const SUB_STATUS_LABELS = {
        trial: t('trial'), active: t('active'), pending: t('pending'),
        expired: t('expired'), cancelled: t('cancelled'), none: t('none'),
    };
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
                toast.error(t('Failed to load packages'));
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
            toast.success(res.data.message || t('Package assigned'));
            setAssigning(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Assign failed'));
        } finally {
            setSaving(false);
        }
    };

    const act = async (row, action, confirmText) => {
        if (confirmText && !window.confirm(confirmText)) return;
        setBusy(`${action}:${row.id}`);
        try {
            const res = await axios.post(`superadmin/api/businesses/${row.id}/${action}`);
            toast.success(res.data.message || t('Done'));
            if (action === 'impersonate') {
                window.location.reload();
                return;
            }
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Action failed'));
        } finally {
            setBusy(null);
        }
    };

    const columns = useMemo(() => [
        { key: 'name', label: t('Business'), sortable: true, render: (row) => (
            <div>
                <p className="font-medium text-slate-800 dark:text-slate-100">{row.name}</p>
                <p className="text-xs text-slate-400">{row.email || '—'}</p>
            </div>
        ) },
        { key: 'owner', label: t('Owner'), accessor: (row) => row.owner?.name || '—',
            render: (row) => row.owner ? (
                <div>
                    <p className="text-slate-700 dark:text-slate-200">{row.owner.name}</p>
                    <p className="text-xs text-slate-400">{row.owner.email}</p>
                </div>
            ) : <span className="text-slate-400">—</span> },
        { key: 'users_count', label: t('Users'), sortable: true },
        { key: 'subscription', label: t('Package'), render: (row) => (
            <div>
                <p className="text-slate-700 dark:text-slate-200">{row.subscription?.package?.name || '—'}</p>
                <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-medium ${STATUS_STYLES[row.subscription?.status || 'none']}`}>
                    {SUB_STATUS_LABELS[row.subscription?.status || 'none'] || row.subscription?.status || '—'}
                </span>
            </div>
        ) },
        { key: 'ends', label: t('Expires'),
            accessor: (row) => row.subscription?.ends_at || row.subscription?.trial_ends_at || '',
            render: (row) => {
                const end = row.subscription?.ends_at || row.subscription?.trial_ends_at;
                return end
                    ? <span className="text-slate-600 dark:text-slate-300">{formatDate(end)}</span>
                    : <span className="text-slate-400">—</span>;
            } },
        { key: 'is_active', label: t('Status'), render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${row.is_active ? STATUS_STYLES.active : STATUS_STYLES.expired}`}>
                {row.is_active ? t('Active') : t('Suspended')}
            </span>
        ) },
        { key: 'created_at', label: t('Registered'), format: 'datetime', sortable: true },
    ], [t, formatDate]);

    const rowActions = useMemo(() => [
        { key: 'assign', label: t('Assign package'), icon: PackageCheck, onClick: openAssign },
        { key: 'impersonate', label: t('Login as'), icon: LogIn,
            onClick: (row) => act(row, 'impersonate', t('Log in as the owner of "{name}"?', { name: row.name })),
            disabled: (row) => busy === `impersonate:${row.id}` },
        { key: 'toggle', label: t('Suspend / Activate'), icon: PauseCircle,
            render: undefined,
            onClick: (row) => act(row, row.is_active ? 'suspend' : 'activate',
                row.is_active ? t('Suspend "{name}"? Its users will lose access.', { name: row.name }) : t('Activate "{name}"?', { name: row.name })),
            disabled: (row) => busy?.endsWith(`:${row.id}`) },
    ], [busy, table, t]);

    const tableFilters = useMemo(() => [
        { key: 'is_active', label: t('Account'), options: [
            { value: '1', label: t('Active') }, { value: '0', label: t('Suspended') },
        ], accessor: (row) => String(row.is_active ? 1 : 0) },
        { key: 'subscription_status', label: t('Subscription'), options: [
            { value: 'trial', label: t('Trial') }, { value: 'active', label: t('Active') },
            { value: 'pending', label: t('Pending') }, { value: 'expired', label: t('Expired') },
            { value: 'cancelled', label: t('Cancelled') },
        ], accessor: (row) => row.subscription?.status },
    ], [t]);

    return (
        <>
            <DataTable
                title={t('Businesses')}
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder={t('Search name or email…')}
                filters={tableFilters}
                emptyMessage={t('No businesses registered yet.')}
                rowActions={rowActions}
                actions={<Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>{t('Refresh')}</Button>}
            />

            <Modal isOpen={!!assigning} onClose={() => setAssigning(null)} title={t('Assign Package')} size="md">
                {assigning && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {t('Assign a package to {name} directly — no payment is recorded.', { name: assigning.name })}{' '}
                            {t("The package's limits and module allowlist take effect immediately.")}
                            {assigning.subscription && (
                                <> {t('Current: {pkg} ({status}).', { pkg: assigning.subscription.package?.name || '—', status: assigning.subscription.status })}</>
                            )}
                        </p>
                        <div>
                            <FormLabel>{t('Package')}</FormLabel>
                            <select
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100"
                                value={assignForm.package_id}
                                onChange={(e) => setAssignForm((f) => ({ ...f, package_id: e.target.value }))}
                            >
                                <option value="">{packages === null ? t('Loading…') : t('Select a package…')}</option>
                                {(packages || []).map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}{p.is_active ? '' : ` ${t('(internal)')}`} — {p.enabled_modules === null ? t('all modules') : t('{n} modules', { n: (p.enabled_modules || []).length })}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Expiry date (blank = never expires)')}</FormLabel>
                            <input
                                type="date"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100"
                                value={assignForm.ends_at}
                                onChange={(e) => setAssignForm((f) => ({ ...f, ends_at: e.target.value }))}
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" onClick={() => setAssigning(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" disabled={saving || !assignForm.package_id} onClick={saveAssign}>
                                {saving ? t('Assigning…') : t('Assign')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
        </>
    );
}
