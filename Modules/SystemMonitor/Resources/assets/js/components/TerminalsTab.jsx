import React, { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { DataTable, useCurrencyFormatter, useDateFormatter, useT } from '@shared';
import { timeAgo } from './format';

const statusBadge = {
    online: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    idle: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    offline: 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
};

/**
 * POS registers as terminals — OPEN + live cashier session = online,
 * OPEN + stale session = idle, CLOSED = offline.
 */
export default function TerminalsTab({ params, pollSeconds }) {
    const t = useT();
    const STATUS_LABELS = { online: t('online'), idle: t('idle'), offline: t('offline') };
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDateTime } = useDateFormatter();
    const [rows, setRows] = useState([]);
    const [loading, setLoading] = useState(true);
    const paramsRef = useRef(params);
    paramsRef.current = params;

    const load = async () => {
        try {
            const res = await axios.get('system-monitor/api/terminals', { params: paramsRef.current });
            setRows(res.data?.rows || []);
        } catch (e) {}
        setLoading(false);
    };

    useEffect(() => { setLoading(true); load(); }, [JSON.stringify(params)]);
    useEffect(() => {
        if (!pollSeconds) return undefined;
        const id = setInterval(() => { if (!document.hidden) load(); }, pollSeconds * 1000);
        return () => clearInterval(id);
    }, [pollSeconds]);

    const columns = useMemo(() => [
        { key: 'register_no', label: t('Register'), render: (r) => <span className="font-medium">{r.register_no || `#${r.id}`}</span> },
        {
            key: 'status', label: t('Status'),
            render: (r) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${statusBadge[r.status] || statusBadge.offline}`}>
                    {STATUS_LABELS[r.status] || r.status}
                </span>
            ),
        },
        { key: 'cashier', label: t('Cashier'), render: (r) => r.cashier || '—' },
        {
            key: 'branch', label: t('Branch'),
            render: (r) => (
                <div>
                    <div>{r.branch}</div>
                    <div className="text-xs text-slate-400">{r.company || ''}</div>
                </div>
            ),
        },
        { key: 'opened_at', label: t('Opened'), render: (r) => r.opened_at ? formatDateTime(r.opened_at) : '—' },
        {
            key: 'cashier_last_seen_seconds', label: t('Cashier last seen'),
            render: (r) => r.cashier_last_seen_seconds != null ? timeAgo(r.cashier_last_seen_seconds, t) : '—',
        },
        { key: 'total_sales', label: t('Sales'), render: (r) => r.register_status === 'OPEN' ? formatCurrency(r.total_sales ?? 0) : '—' },
        { key: 'expected_cash', label: t('Expected cash'), render: (r) => r.register_status === 'OPEN' ? formatCurrency(r.expected_cash ?? 0) : '—' },
        {
            key: 'variance', label: t('Variance'),
            render: (r) => {
                if (r.register_status === 'OPEN' || r.variance === null || r.variance === undefined) return '—';
                const v = Number(r.variance);
                return <span className={v < 0 ? 'text-red-600' : v > 0 ? 'text-amber-600' : ''}>{formatCurrency(v)}</span>;
            },
        },
    ], [formatCurrency, formatDateTime, t]);

    return (
        <DataTable
            title={t('Terminals')}
            columns={columns}
            data={rows}
            loading={loading}
            searchable={true}
            emptyMessage={t('No registers found.')}
        />
    );
}
