import React, { useMemo } from 'react';
import { DataTable, ADDED_BY_FILTER, useToast, useDateFormatter, useServerTable } from '@shared';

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
    const { formatDate } = useDateFormatter();

    const table = useServerTable('asset/api/allocations/revoked');

    const tableFilters = useMemo(() => [BRANCH_FILTER, RETURNED_BY_FILTER, REVOKED_BY_FILTER, ADDED_BY_FILTER], []);

    const columns = useMemo(() => [
        { key: 'revoke_code', label: 'Revocation Code', render: (r) => <span className="font-mono text-xs">{r.revoke_code}</span> },
        { key: 'allocation_code', label: 'Allocation', render: (r) => <span className="font-mono text-xs text-slate-400">{r.allocation_code}</span> },
        { key: 'asset', label: 'Asset', render: (r) => (
            <div>
                <div className="font-medium">{r.asset?.name}</div>
                <div className="text-xs text-slate-400 font-mono">{r.asset?.asset_code}</div>
            </div>
        ) },
        { key: 'receiver', label: 'Returned By', render: (r) => r.receiver?.name || '—' },
        { key: 'allocated_qty', label: 'Qty', className: 'text-right' },
        { key: 'revoked_date', label: 'Returned On', render: (r) => formatDate(r.revoked_date) },
        { key: 'revoked_by', label: 'Revoked By', render: (r) => r.revoked_by?.name || '—' },
        { key: 'revoke_reason', label: 'Reason / Condition', render: (r) => r.revoke_reason || '—' },
    ], [formatDate]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title="Revoked Assets"
                columns={columns}
                permissions={permissions}
                searchable
                searchPlaceholder="Search revocation code, asset…"
                filters={tableFilters}
                exportFilename="asset-revocations"
                emptyMessage="No revoked assets yet."
            />
        </div>
    );
}
