import React, { useMemo } from 'react';
import { DataTable, ADDED_BY_FILTER, useToast, useDateFormatter, useServerTable, useT } from '@shared';

const RETURNED_BY_FILTER = {
    key: 'receiver_id',
    label: 'Returned By',
    asyncOptions: { endpoint: 'api/users/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.receiver_id || ''),
};

const REVOKED_BY_FILTER = {
    key: 'revoked_by',
    label: 'Revoked By',
    asyncOptions: { endpoint: 'api/users/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.revoked_by || ''),
};

const BRANCH_FILTER = {
    key: 'branch_id',
    label: 'Branch',
    asyncOptions: { endpoint: 'api/branches/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.branch_id || ''),
};

export default function RevokedPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatDate } = useDateFormatter();

    const table = useServerTable('asset/api/allocations/revoked');

    const tableFilters = useMemo(() => [
        { ...BRANCH_FILTER, label: t('Branch') },
        { ...RETURNED_BY_FILTER, label: t('Returned By') },
        { ...REVOKED_BY_FILTER, label: t('Revoked By') },
        ADDED_BY_FILTER,
    ], [t]);

    const columns = useMemo(() => [
        { key: 'revoke_code', label: t('Revocation Code'), render: (r) => <span className="font-mono text-xs">{r.revoke_code}</span> },
        { key: 'allocation_code', label: t('Allocation'), render: (r) => <span className="font-mono text-xs text-slate-400">{r.allocation_code}</span> },
        { key: 'asset', label: t('Asset'), render: (r) => (
            <div>
                <div className="font-medium">{r.asset?.name}</div>
                <div className="text-xs text-slate-400 font-mono">{r.asset?.asset_code}</div>
            </div>
        ) },
        { key: 'receiver', label: t('Returned By'), render: (r) => r.receiver?.name || '—' },
        { key: 'allocated_qty', label: t('Qty'), className: 'text-right' },
        { key: 'revoked_date', label: t('Returned On'), render: (r) => formatDate(r.revoked_date) },
        { key: 'revoked_by', label: t('Revoked By'), render: (r) => r.revoked_by?.name || '—' },
        { key: 'revoke_reason', label: t('Reason / Condition'), render: (r) => r.revoke_reason || '—' },
    ], [formatDate, t]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title={t('Revoked Assets')}
                columns={columns}
                permissions={permissions}
                searchable
                searchPlaceholder={t('Search revocation code, asset…')}
                filters={tableFilters}
                exportFilename="asset-revocations"
                emptyMessage={t('No revoked assets yet.')}
            />
        </div>
    );
}
