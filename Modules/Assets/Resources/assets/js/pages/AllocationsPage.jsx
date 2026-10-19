import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Undo2 } from 'lucide-react';
import {
    DataTable, Button, Modal, FormLabel, DateChooser, ExpandableTextarea,
    ADDED_BY_FILTER, useToast, useDateFormatter, useServerTable,
} from '@shared';

const today = () => new Date().toISOString().slice(0, 10);

const USER_FILTER = {
    key: 'receiver_id',
    label: 'Assigned To',
    asyncOptions: { endpoint: 'api/users/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.receiver_id || ''),
};

const BRANCH_FILTER = {
    key: 'branch_id',
    label: 'Branch',
    asyncOptions: { endpoint: 'api/branches/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.branch_id || ''),
};

export default function AllocationsPage({ permissions = [] }) {
    const toast = useToast();
    const { formatDate } = useDateFormatter();
    const can = (p) => !permissions?.length || permissions.includes(p);

    const table = useServerTable('asset/api/allocations');
    const [saving, setSaving] = useState(false);
    const [revoking, setRevoking] = useState(null);
    const [revokeForm, setRevokeForm] = useState({ revoked_date: today(), revoke_reason: '' });

    const doRevoke = async () => {
        setSaving(true);
        try {
            await axios.post(`asset/api/allocations/${revoking.id}/revoke`, revokeForm);
            toast.success('Allocation revoked — asset is unallocated again');
            setRevoking(null);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Revoke failed');
        } finally {
            setSaving(false);
        }
    };

    const tableFilters = useMemo(() => [BRANCH_FILTER, USER_FILTER, ADDED_BY_FILTER], []);

    const columns = useMemo(() => [
        { key: 'allocation_code', label: 'Code', render: (r) => <span className="font-mono text-xs">{r.allocation_code}</span> },
        { key: 'asset', label: 'Asset', render: (r) => (
            <div>
                <div className="font-medium">{r.asset?.name}</div>
                <div className="text-xs text-slate-400 font-mono">{r.asset?.asset_code}</div>
            </div>
        ) },
        { key: 'receiver', label: 'Assigned To', render: (r) => r.receiver?.name || '—' },
        { key: 'allocated_qty', label: 'Qty', className: 'text-right' },
        { key: 'allocated_date', label: 'Allocated On', render: (r) => formatDate(r.allocated_date) },
        { key: 'branch', label: 'Branch', render: (r) => r.branch?.name || '—' },
        { key: 'reason', label: 'Reason', render: (r) => r.reason || '—' },
    ], [formatDate]);

    const rowActions = useMemo(() => can('asset.allocate') ? [{
        label: 'Revoke', icon: Undo2, variant: 'warning',
        onClick: (r) => {
            setRevoking(r);
            setRevokeForm({ revoked_date: today(), revoke_reason: '' });
        },
    }] : [], [permissions]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title="Allocated Assets"
                columns={columns}
                permissions={permissions}
                searchable
                searchPlaceholder="Search code, asset, assignee…"
                filters={tableFilters}
                exportFilename="asset-allocations"
                emptyMessage="No active allocations."
                rowActions={rowActions}
            />

            <Modal isOpen={!!revoking} onClose={() => setRevoking(null)} title={`Revoke ${revoking?.allocation_code}`} size="md">
                <div className="space-y-4">
                    <p className="text-sm text-slate-600 dark:text-slate-300">
                        Returns <strong>{revoking?.asset?.name}</strong> from {revoking?.receiver?.name} — the asset becomes unallocated again.
                    </p>
                    <div><FormLabel required>Revocation Date</FormLabel>
                        <div className="mt-1.5"><DateChooser value={revokeForm.revoked_date} onChange={(v) => setRevokeForm({ ...revokeForm, revoked_date: v })} /></div>
                    </div>
                    <div><FormLabel>Reason / Condition Notes</FormLabel>
                        <ExpandableTextarea value={revokeForm.revoke_reason} onChange={(v) => setRevokeForm({ ...revokeForm, revoke_reason: v })} />
                    </div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setRevoking(null)}>Cancel</Button>
                    <Button onClick={doRevoke} disabled={saving}>{saving ? 'Revoking…' : 'Revoke'}</Button>
                </div>
            </Modal>
        </div>
    );
}
