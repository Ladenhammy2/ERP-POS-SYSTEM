import React, { useEffect, useMemo } from 'react';
import axios from 'axios';
import { CheckCircle2, ShieldCheck } from 'lucide-react';
import { DataTable, useDateFormatter, useServerTable, useToast, useT } from '@shared';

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
    const t = useT();
    const SEVERITY_LABELS = { critical: t('critical'), warning: t('warning'), info: t('info') };
    const ALERT_STATUS_LABELS = { open: t('open'), acknowledged: t('acknowledged'), resolved: t('resolved') };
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
            toast.success(action === 'acknowledge' ? t('Alert acknowledged') : t('Alert resolved'));
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Update failed'));
        }
    };

    const columns = useMemo(() => [
        {
            key: 'severity', label: t('Severity'),
            render: (r) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${severityBadge[r.severity] || severityBadge.info}`}>
                    {SEVERITY_LABELS[r.severity] || r.severity}
                </span>
            ),
        },
        { key: 'rule', label: t('Rule'), render: (r) => <span className="font-mono text-xs">{r.rule}</span> },
        {
            key: 'message', label: t('Message'),
            render: (r) => (
                <div>
                    <div className="text-sm">{r.message}</div>
                    {r.company_name && <div className="text-xs text-slate-400">{r.company_name}</div>}
                </div>
            ),
        },
        { key: 'triggered_at', label: t('Triggered'), render: (r) => formatDateTime(r.triggered_at) },
        {
            key: 'status', label: t('Status'),
            render: (r) => (
                <div>
                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${statusBadge[r.status] || ''}`}>
                        {ALERT_STATUS_LABELS[r.status] || r.status}
                    </span>
                    {r.acknowledged_by_name && (
                        <div className="text-xs text-slate-400 mt-0.5">{t('by')} {r.acknowledged_by_name}</div>
                    )}
                </div>
            ),
        },
        ...(canManage ? [{
            key: 'actions', label: t('Actions'), className: 'text-right', exportable: false,
            render: (r) => (
                <div className="inline-flex gap-1.5">
                    {r.status === 'open' && (
                        <button
                            onClick={() => transition(r, 'acknowledge')}
                            className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-lg border border-amber-300 text-amber-700 hover:bg-amber-50 dark:border-amber-800 dark:text-amber-300 dark:hover:bg-amber-900/20"
                        >
                            <CheckCircle2 className="w-3.5 h-3.5" /> {t('Ack')}
                        </button>
                    )}
                    {r.status !== 'resolved' && (
                        <button
                            onClick={() => transition(r, 'resolve')}
                            className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-lg border border-green-300 text-green-700 hover:bg-green-50 dark:border-green-800 dark:text-green-300 dark:hover:bg-green-900/20"
                        >
                            <ShieldCheck className="w-3.5 h-3.5" /> {t('Resolve')}
                        </button>
                    )}
                </div>
            ),
        }] : []),
    ], [canManage, formatDateTime, t]);

    const filters = [
        {
            key: 'status', label: t('Status'),
            options: [
                { value: 'open', label: t('Open') },
                { value: 'acknowledged', label: t('Acknowledged') },
                { value: 'resolved', label: t('Resolved') },
            ],
        },
        {
            key: 'severity', label: t('Severity'),
            options: [
                { value: 'critical', label: t('Critical') },
                { value: 'warning', label: t('Warning') },
                { value: 'info', label: t('Info') },
            ],
        },
    ];

    return (
        <DataTable
            title={t('Alerts')}
            columns={columns}
            {...table.tableProps}
            searchable={true}
            filters={filters}
            emptyMessage={t('No alerts — all rules are within thresholds.')}
            showAddedOn={false}
        />
    );
}
