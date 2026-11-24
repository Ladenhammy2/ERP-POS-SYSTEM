import React, { useMemo } from 'react';
import { RefreshCw } from 'lucide-react';
import { DataTable, Button, useServerTable, useT, useDateFormatter } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

const STATUS_STYLES = {
    active: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    trial: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-400',
    pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    expired: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    cancelled: 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
};

export default function SubscriptionsTab() {
    const t = useT();
    const SUB_STATUS_LABELS = { active: t('active'), trial: t('trial'), pending: t('pending'), expired: t('expired'), cancelled: t('cancelled') };
    const { bill } = useBillingFormatter();
    const { formatDate } = useDateFormatter();

    const table = useServerTable('superadmin/api/subscriptions', { defaultSort: 'id', defaultDir: 'desc' });

    const columns = useMemo(() => [
        { key: 'company', label: t('Business'), sortable: true,
            accessor: (row) => row.company?.name || '',
            render: (row) => row.company?.name || '—' },
        { key: 'package', label: t('Package'),
            accessor: (row) => row.package?.name || '',
            render: (row) => row.package?.name || '—' },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STATUS_STYLES[row.status] || ''}`}>{SUB_STATUS_LABELS[row.status] || row.status}</span>
        ) },
        { key: 'price_paid', label: t('Paid'), sortable: true,
            render: (row) => bill(row.price_paid) },
        { key: 'starts_at', label: t('Started'), format: 'datetime', sortable: true },
        { key: 'ends_at', label: t('Ends'), format: 'datetime', sortable: true,
            render: (row) => {
                const end = row.status === 'trial' ? row.trial_ends_at : row.ends_at;
                return end ? <span className="text-slate-600 dark:text-slate-300">{formatDate(end)}</span> : <span className="text-slate-400">—</span>;
            } },
    ], [bill, t, formatDate]);

    const tableFilters = useMemo(() => [
        { key: 'status', label: t('Status'), options: [
            { value: 'trial', label: t('Trial') }, { value: 'active', label: t('Active') },
            { value: 'pending', label: t('Pending') }, { value: 'expired', label: t('Expired') },
            { value: 'cancelled', label: t('Cancelled') },
        ], accessor: (row) => row.status },
    ], [t]);

    return (
        <DataTable
            title={t('Subscriptions')}
            columns={columns}
            {...table.tableProps}
            searchable
            searchPlaceholder={t('Search business…')}
            filters={tableFilters}
            emptyMessage={t('No subscriptions yet.')}
            actions={<Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>{t('Refresh')}</Button>}
        />
    );
}
