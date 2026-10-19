import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Lock, Globe, ShieldAlert, Ban } from 'lucide-react';
import { DataTable, useDateFormatter, useServerTable, useToast } from '@shared';

const actionBadge = {
    login: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    login_failed: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    login_denied: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    login_new_device: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    login_new_ip: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
    account_locked: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    logout: 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    session_revoked: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    impersonate: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
    password_changed: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
    password_reset: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
    ip_blocked: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    ip_unbanned: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
};

/**
 * Security panel — auth audit events (server-paged) plus three small
 * side panels that ride on the same response: locked accounts,
 * failed-logins-per-IP, and the active IP blocklist. Ban/unban are
 * manage-only; the backend enforces it regardless.
 */
export default function SecurityTab({ canManage, params, pollSeconds }) {
    const { formatDateTime } = useDateFormatter();
    const toast = useToast();

    const table = useServerTable('system-monitor/api/security', { baseParams: params });
    const [banIp, setBanIp] = useState('');
    const [banMinutes, setBanMinutes] = useState(60);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!pollSeconds) return undefined;
        const id = setInterval(() => { if (!document.hidden) table.refresh(); }, pollSeconds * 1000);
        return () => clearInterval(id);
    }, [pollSeconds]);

    const locked = table.extra?.locked_accounts || [];
    const failedByIp = table.extra?.failed_by_ip || [];
    const blocked = table.extra?.blocked_ips || [];
    const blockedSet = useMemo(() => new Set(blocked.map((b) => b.ip_address)), [blocked]);

    const ban = async (ip, minutes = 60, reason = '') => {
        setBusy(true);
        try {
            await axios.post('system-monitor/api/blocked-ips', {
                ip_address: ip,
                minutes,
                reason: reason || undefined,
            });
            toast.success(`Blocked ${ip}`);
            setBanIp('');
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Block failed');
        } finally {
            setBusy(false);
        }
    };

    const unban = async (row) => {
        setBusy(true);
        try {
            await axios.delete(`system-monitor/api/blocked-ips/${row.id}`);
            toast.success(`Unblocked ${row.ip_address}`);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Unblock failed');
        } finally {
            setBusy(false);
        }
    };

    const columns = useMemo(() => [
        { key: 'created_at', label: 'Time', render: (r) => formatDateTime(r.created_at) },
        { key: 'user_name', label: 'User', render: (r) => r.user_name || '—' },
        {
            key: 'action', label: 'Event',
            render: (r) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${actionBadge[r.action] || 'bg-slate-100 text-slate-600'}`}>
                    {r.action}
                </span>
            ),
        },
        { key: 'description', label: 'Detail', render: (r) => <span className="text-sm text-slate-600 dark:text-slate-300">{r.description}</span> },
        { key: 'company_name', label: 'Company', render: (r) => r.company_name || '—' },
        { key: 'ip_address', label: 'IP', render: (r) => <span className="text-xs">{r.ip_address || '—'}</span> },
    ], [formatDateTime]);

    return (
        <div className="grid grid-cols-1 xl:grid-cols-3 gap-4">
            <div className="xl:col-span-2">
                <DataTable
                    title="Authentication Events"
                    columns={columns}
                    {...table.tableProps}
                    searchable={true}
                    emptyMessage="No auth events."
                    showAddedOn={false}
                />
            </div>
            <div className="space-y-4">
                <div className="bg-white dark:bg-slate-800 rounded-xl border border-slate-200 dark:border-slate-700 p-4">
                    <div className="flex items-center gap-2 mb-3">
                        <ShieldAlert className="w-4 h-4 text-red-500" />
                        <h4 className="text-sm font-semibold">Blocked IPs</h4>
                    </div>
                    {blocked.length === 0 ? (
                        <p className="text-xs text-slate-400">No active blocks. The collector auto-bans an IP after {10}+ failed logins in 10 minutes.</p>
                    ) : (
                        <ul className="space-y-2">
                            {blocked.map((b) => (
                                <li key={b.id} className="text-sm">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-mono text-xs">{b.ip_address}</span>
                                        <div className="flex items-center gap-2">
                                            <span
                                                title={b.source === 'auto'
                                                    ? 'Auto ban — blocks sign-in attempts only; users already signed in on this address keep working'
                                                    : 'Manual ban — blocks every request from this address'}
                                                className={`text-[10px] px-1.5 py-0.5 rounded-full ${b.source === 'auto' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}
                                            >
                                                {b.source === 'auto' ? 'auto · sign-ins' : 'manual · full'}
                                            </span>
                                            {canManage && (
                                                <button
                                                    onClick={() => unban(b)}
                                                    disabled={busy}
                                                    className="text-xs px-2 py-0.5 rounded-lg border border-slate-300 text-slate-600 hover:bg-slate-50 dark:border-slate-600 dark:text-slate-300 dark:hover:bg-slate-700 disabled:opacity-50"
                                                >
                                                    Unban
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                    <div className="text-xs text-slate-500 mt-0.5">
                                        {b.reason || 'Blocked'}
                                        {b.expires_at ? ` · until ${formatDateTime(b.expires_at)}` : ' · permanent'}
                                        {b.company_name ? ` · ${b.company_name}` : ''}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {canManage && (
                        <div className="mt-3 pt-3 border-t border-slate-200 dark:border-slate-700 flex gap-2">
                            <input
                                value={banIp}
                                onChange={(e) => setBanIp(e.target.value)}
                                placeholder="IP to block"
                                className="flex-1 min-w-0 text-xs px-2 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-transparent"
                            />
                            <select
                                value={banMinutes}
                                onChange={(e) => setBanMinutes(Number(e.target.value))}
                                className="text-xs px-1.5 py-1.5 rounded-lg border border-slate-300 dark:border-slate-600 bg-transparent"
                            >
                                <option value={60}>1h</option>
                                <option value={360}>6h</option>
                                <option value={1440}>24h</option>
                                <option value={0}>perm</option>
                            </select>
                            <button
                                onClick={() => banIp.trim() && ban(banIp.trim(), banMinutes)}
                                disabled={busy || !banIp.trim()}
                                className="inline-flex items-center gap-1 text-xs px-2 py-1.5 rounded-lg border border-red-300 text-red-700 hover:bg-red-50 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-900/20 disabled:opacity-50"
                            >
                                <Ban className="w-3.5 h-3.5" /> Ban
                            </button>
                        </div>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-800 rounded-xl border border-slate-200 dark:border-slate-700 p-4">
                    <div className="flex items-center gap-2 mb-3">
                        <Lock className="w-4 h-4 text-red-500" />
                        <h4 className="text-sm font-semibold">Locked / failing accounts</h4>
                    </div>
                    {locked.length === 0 ? (
                        <p className="text-xs text-slate-400">No locked accounts or recent failures.</p>
                    ) : (
                        <ul className="space-y-2">
                            {locked.map((u) => (
                                <li key={u.id} className="text-sm">
                                    <div className="font-medium">{u.name}</div>
                                    <div className="text-xs text-slate-500">
                                        {u.failed_login_count > 0 && `${u.failed_login_count} failed attempts`}
                                        {u.locked_until && ` · locked until ${formatDateTime(u.locked_until)}`}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                <div className="bg-white dark:bg-slate-800 rounded-xl border border-slate-200 dark:border-slate-700 p-4">
                    <div className="flex items-center gap-2 mb-3">
                        <Globe className="w-4 h-4 text-amber-500" />
                        <h4 className="text-sm font-semibold">Failed logins by IP (last hour)</h4>
                    </div>
                    {failedByIp.length === 0 ? (
                        <p className="text-xs text-slate-400">No failed logins in the last hour.</p>
                    ) : (
                        <ul className="space-y-2">
                            {failedByIp.map((row) => (
                                <li key={row.ip_address} className="flex items-center justify-between gap-2 text-sm">
                                    <span className="font-mono text-xs">{row.ip_address}</span>
                                    <div className="flex items-center gap-2">
                                        <span className={`text-xs font-medium ${row.attempts >= 5 ? 'text-red-600' : 'text-slate-500'}`}>
                                            {row.attempts} attempts
                                        </span>
                                        {canManage && row.ip_address && !blockedSet.has(row.ip_address) && (
                                            <button
                                                onClick={() => ban(row.ip_address, 60, `${row.attempts} failed logins in the last hour`)}
                                                disabled={busy}
                                                className="text-xs px-2 py-0.5 rounded-lg border border-red-300 text-red-700 hover:bg-red-50 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-900/20 disabled:opacity-50"
                                            >
                                                Ban
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </div>
    );
}
