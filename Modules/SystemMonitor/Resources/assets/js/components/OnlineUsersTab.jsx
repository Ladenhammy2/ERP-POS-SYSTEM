import React, { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { LogOut } from 'lucide-react';
import { DataTable, DeleteConfirmation, useDateFormatter, useToast } from '@shared';
import { timeAgo } from './format';

const statusBadge = {
    active: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    idle: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
};

/**
 * Live sessions — polled rather than paged (the set is small and churns).
 * Search/sort run client-side inside DataTable.
 */
export default function OnlineUsersTab({ canManage, params, pollSeconds }) {
    const { formatDateTime } = useDateFormatter();
    const toast = useToast();
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(true);
    const [revoking, setRevoking] = useState(null);
    const paramsRef = useRef(params);
    paramsRef.current = params;

    const load = async () => {
        try {
            const res = await axios.get('system-monitor/api/presence', { params: paramsRef.current });
            setRows(res.data?.rows || []);
        } catch (e) { /* keep last rows on transient failure */ }
        setLoading(false);
    };

    useEffect(() => { setLoading(true); load(); }, [JSON.stringify(params)]);
    useEffect(() => {
        if (!pollSeconds) return undefined;
        const id = setInterval(() => { if (!document.hidden) load(); }, pollSeconds * 1000);
        return () => clearInterval(id);
    }, [pollSeconds]);

    const revoke = async (row) => {
        try {
            await axios.delete(`system-monitor/api/presence/${row.presence_id ?? row.session_id}`);
            toast.success('Session revoked');
            setRevoking(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to revoke session');
        }
    };

    const columns = useMemo(() => [
        {
            key: 'user', label: 'User',
            render: (r) => (
                <div>
                    <div className="font-medium">{r.user?.name}</div>
                    <div className="text-xs text-slate-400">{r.user?.email}</div>
                </div>
            ),
        },
        { key: 'role', label: 'Role', render: (r) => <span className="capitalize">{r.role || '—'}</span> },
        {
            key: 'location', label: 'Company / Branch',
            render: (r) => (
                <div>
                    <div>{r.company || '—'}</div>
                    <div className="text-xs text-slate-400">{r.branch || ''}</div>
                </div>
            ),
        },
        { key: 'login_at', label: 'Login', render: (r) => r.login_at ? formatDateTime(r.login_at) : '—' },
        {
            key: 'last_seen_seconds', label: 'Last activity',
            render: (r) => <span title={formatDateTime(r.last_activity * 1000)}>{timeAgo(r.last_seen_seconds)}</span>,
        },
        { key: 'page', label: 'Current page', render: (r) => r.page || '—' },
        {
            key: 'ip', label: 'IP / Device',
            render: (r) => (
                <div>
                    <div>{r.ip || '—'}</div>
                    <div className="text-xs text-slate-400">{r.browser} · {r.os}</div>
                </div>
            ),
        },
        {
            key: 'status', label: 'Status',
            render: (r) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${statusBadge[r.status] || statusBadge.idle}`}>
                    {r.status}
                </span>
            ),
        },
        ...(canManage ? [{
            key: 'actions', label: 'Actions', className: 'text-right', exportable: false,
            render: (r) => (
                <button
                    onClick={() => setRevoking(r)}
                    title="Force logout this session"
                    className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-lg border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-900/50 dark:hover:bg-red-900/20"
                >
                    <LogOut className="w-3.5 h-3.5" /> Log out
                </button>
            ),
        }] : []),
    ], [canManage, formatDateTime]);

    return (
        <>
            <DataTable
                title="Online Users"
                columns={columns}
                data={rows}
                loading={loading}
                searchable={true}
                emptyMessage="No active sessions."
            />
            <DeleteConfirmation
                isOpen={!!revoking}
                title="Force logout?"
                message={`Revoke ${revoking?.user?.name ?? 'this user'}'s session immediately? They will be logged out on their next request.`}
                onConfirm={() => revoke(revoking)}
                onCancel={() => setRevoking(null)}
            />
        </>
    );
}
