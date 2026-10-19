import React, { useEffect, useMemo } from 'react';
import { DataTable, useDateFormatter, useServerTable } from '@shared';

const MODULE_OPTIONS = [
    'sales', 'purchases', 'products', 'customers', 'suppliers', 'pos_registers',
    'stock_transfer', 'stock_adjustment', 'expense', 'employee', 'payroll',
    'user', 'role', 'permission', 'settings', 'company', 'branch', 'auth',
    'crm', 'repair', 'accounting', 'notifications', 'system_monitor',
].map((m) => ({ value: m, label: m.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()) }));

/**
 * Live activity feed — audit_logs paged server-side. The auto-refresh
 * poll re-runs the current page's query via table.refresh().
 */
export default function ActivityTab({ params, permissions, pollSeconds }) {
    const { formatDateTime } = useDateFormatter();

    const table = useServerTable('system-monitor/api/activity', {
        baseParams: params,
        debounceMs: 400,
    });

    useEffect(() => {
        if (!pollSeconds) return undefined;
        const id = setInterval(() => { if (!document.hidden) table.refresh(); }, pollSeconds * 1000);
        return () => clearInterval(id);
    }, [pollSeconds]);

    const sensitiveActions = table.extra?.sensitive_actions || [];

    const columns = useMemo(() => [
        { key: 'created_at', label: 'Time', render: (r) => formatDateTime(r.created_at) },
        { key: 'user_name', label: 'User', render: (r) => r.user_name || 'System' },
        {
            key: 'module', label: 'Module',
            render: (r) => (
                <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">
                    {r.module}
                </span>
            ),
        },
        {
            key: 'action', label: 'Action',
            render: (r) => {
                const sensitive = sensitiveActions.includes(r.action);
                return (
                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${sensitive
                        ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'
                        : 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300'}`}>
                        {r.action}
                    </span>
                );
            },
        },
        {
            key: 'description', label: 'Reference',
            render: (r) => (
                <div>
                    <div className="text-sm">{r.subject_name || '—'}</div>
                    <div className="text-xs text-slate-400 truncate max-w-md">{r.description}</div>
                </div>
            ),
        },
        { key: 'company_name', label: 'Company', render: (r) => r.company_name || '—' },
        { key: 'ip_address', label: 'IP', render: (r) => <span className="text-xs">{r.ip_address || '—'}</span> },
    ], [formatDateTime, sensitiveActions]);

    const filters = [
        { key: 'module', label: 'Module', options: MODULE_OPTIONS },
        {
            key: 'sensitive', label: 'Severity',
            options: [{ value: '1', label: 'Sensitive actions only' }],
        },
    ];

    return (
        <DataTable
            title="Activity Feed"
            columns={columns}
            {...table.tableProps}
            searchable={true}
            filters={filters}
            emptyMessage="No activity recorded."
            showAddedOn={false}
        />
    );
}
