import React, { useEffect, useMemo } from 'react';
import { DataTable, useDateFormatter, useServerTable, useT } from '@shared';

/**
 * Live activity feed — audit_logs paged server-side. The auto-refresh
 * poll re-runs the current page's query via table.refresh().
 */
export default function ActivityTab({ params, permissions, pollSeconds }) {
    const t = useT();
    const MODULE_OPTIONS = [
        { value: 'sales', label: t('Sales') }, { value: 'purchases', label: t('Purchases') },
        { value: 'products', label: t('Products') }, { value: 'customers', label: t('Customers') },
        { value: 'suppliers', label: t('Suppliers') }, { value: 'pos_registers', label: t('Pos registers') },
        { value: 'stock_transfer', label: t('Stock transfer') }, { value: 'stock_adjustment', label: t('Stock adjustment') },
        { value: 'expense', label: t('Expense') }, { value: 'employee', label: t('Employee') },
        { value: 'payroll', label: t('Payroll') }, { value: 'user', label: t('User') },
        { value: 'role', label: t('Role') }, { value: 'permission', label: t('Permission') },
        { value: 'settings', label: t('Settings') }, { value: 'company', label: t('Company') },
        { value: 'branch', label: t('Branch') }, { value: 'auth', label: t('Auth') },
        { value: 'crm', label: t('Crm') }, { value: 'repair', label: t('Repair') },
        { value: 'accounting', label: t('Accounting') }, { value: 'notifications', label: t('Notifications') },
        { value: 'system_monitor', label: t('System monitor') },
    ];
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
        { key: 'created_at', label: t('Time'), render: (r) => formatDateTime(r.created_at) },
        { key: 'user_name', label: t('User'), render: (r) => r.user_name || t('System') },
        {
            key: 'module', label: t('Module'),
            render: (r) => (
                <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">
                    {r.module}
                </span>
            ),
        },
        {
            key: 'action', label: t('Action'),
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
            key: 'description', label: t('Reference'),
            render: (r) => (
                <div>
                    <div className="text-sm">{r.subject_name || '—'}</div>
                    <div className="text-xs text-slate-400 truncate max-w-md">{r.description}</div>
                </div>
            ),
        },
        { key: 'company_name', label: t('Company'), render: (r) => r.company_name || '—' },
        { key: 'ip_address', label: t('IP'), render: (r) => <span className="text-xs">{r.ip_address || '—'}</span> },
    ], [formatDateTime, sensitiveActions, t]);

    const filters = [
        { key: 'module', label: t('Module'), options: MODULE_OPTIONS },
        {
            key: 'sensitive', label: t('Severity'),
            options: [{ value: '1', label: t('Sensitive actions only') }],
        },
    ];

    return (
        <DataTable
            title={t('Activity Feed')}
            columns={columns}
            {...table.tableProps}
            searchable={true}
            filters={filters}
            emptyMessage={t('No activity recorded.')}
            showAddedOn={false}
        />
    );
}
