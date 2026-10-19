import React, { useEffect, useMemo } from 'react';
import axios from 'axios';
import { CheckCircle2, ShieldCheck } from 'lucide-react';
import { DataTable, useDateFormatter, useServerTable, useToast } from '@shared';

const severityBadge = {
    critical: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    warning: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    info: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
};
const statusBadge = {
    open: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    acknowledged: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    resolved: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
};

/**
 * Alert queue — the collector opens one row per (rule, company); state
 * transitions require system_monitor.manage and are audited server-side.
 */
export default function AlertsTab({ canManage, params, pollSeconds }) {
    const { formatDateTime } = useDateFormatter();
    const toast = useToast();

    const table = useServerTable('system-monitor/api/alerts', { baseParams: params });

    useEffect(() => {
        if (!pollSeconds) return undefined;
        const id = setInterval(() => { if (!document.hidden) table.refresh(); }, pollSeconds * 1000);
        return () => clearInterval(id);
    }, [pollSeconds]);

    const transition = async (row, action) => {
        try {
            await axios.post(`system-monitor/api/alerts/${row.id}/${action}`);
            toast.success(`Alert ${action === 'acknowledge' ? 'acknowledged' : 'resolved'}`);
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Update failed');
        }
    };

    const columns = useMemo(() => [
        {
            key: 'severity', label: 'Severity',
            render: (r) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${severityBadge[r.severity] || severityBadge.info}`}>
                    {r.severity}
                </span>
            ),
        },
        { key: 'rule', label: 'Rule', render: (r) => <span className="font-mono text-xs">{r.rule}</span> },
        {
            key: 'message', label: 'Message',
            render: (r) => (
                <div>
                    <div className="text-sm">{r.message}</div>
                    {r.company_name && <div className="text-xs text-slate-400">{r.company_name}</div>}
                </div>
            ),
        },
        { key: 'triggered_at', label: 'Triggered', render: (r) => formatDateTime(r.triggered_at) },
        {
            key: 'status', label: 'Status',
            render: (r) => (
                <div>
                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${statusBadge[r.status] || ''}`}>
                        {r.status}
                    </span>
                    {r.acknowledged_by_name && (
                        <div className="text-xs text-slate-400 mt-0.5">by {r.acknowledged_by_name}</div>
                    )}
                </div>
            ),
        },
        ...(canManage ? [{
            key: 'actions', label: 'Actions', className: 'text-right', exportable: false,
            render: (r) => (
                <div className="inline-flex gap-1.5">
                    {r.status === 'open' && (
                        <button
                            onClick={() => transition(r, 'acknowledge')}
                            className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-lg border border-amber-300 text-amber-700 hover:bg-amber-50 dark:border-amber-800 dark:text-amber-300 dark:hover:bg-amber-900/20"
                        >
                            <CheckCircle2 className="w-3.5 h-3.5" /> Ack
                        </button>
                    )}
                    {r.status !== 'resolved' && (
                        <button
                            onClick={() => transition(r, 'resolve')}
                            className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-lg border border-green-300 text-green-700 hover:bg-green-50 dark:border-green-800 dark:text-green-300 dark:hover:bg-green-900/20"
                        >
                            <ShieldCheck className="w-3.5 h-3.5" /> Resolve
                        </button>
                    )}
                </div>
            ),
        }] : []),
    ], [canManage, formatDateTime]);

    const filters = [
        {
            key: 'status', label: 'Status',
            options: [
                { value: 'open', label: 'Open' },
                { value: 'acknowledged', label: 'Acknowledged' },
                { value: 'resolved', label: 'Resolved' },
            ],
        },
        {
            key: 'severity', label: 'Severity',
            options: [
                { value: 'critical', label: 'Critical' },
                { value: 'warning', label: 'Warning' },
                { value: 'info', label: 'Info' },
            ],
        },
    ];

    return (
        <DataTable
            title="Alerts"
            columns={columns}
            {...table.tableProps}
            searchable={true}
            filters={filters}
            emptyMessage="No alerts — all rules are within thresholds."
            showAddedOn={false}
        />
    );
}
