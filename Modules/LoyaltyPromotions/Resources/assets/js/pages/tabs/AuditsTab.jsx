import React, { useState } from 'react';
import axios from 'axios';
import { CheckCircle2, Eye } from 'lucide-react';
import {
    useToast, DataTable, Button, Modal, FormLabel,
    useServerTable, useDateFormatter,
} from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';

const STATUS_BADGE = {
    FLAGGED: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
    REVIEWED: 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
    RESOLVED: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
};

export default function AuditsTab({ canManage }) {
    const toast = useToast();
    const { formatDateTime } = useDateFormatter();
    const [detail, setDetail] = useState(null);
    const [resolveForm, setResolveForm] = useState({ status: 'RESOLVED', note: '' });
    const [resolving, setResolving] = useState(false);

    const table = useServerTable('loyalty/api/reports/audits', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    const openDetail = (row) => {
        setDetail(row);
        setResolveForm({ status: 'RESOLVED', note: '' });
    };

    const handleResolve = async () => {
        setResolving(true);
        try {
            await axios.post(`loyalty/api/reports/audits/${detail.id}/resolve`, {
                status: resolveForm.status,
                note: resolveForm.note || null,
            });
            toast.success('Audit updated');
            setDetail(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to update audit');
        } finally {
            setResolving(false);
        }
    };

    const columns = [
        { key: 'created_at', label: 'When', sortable: true, render: (r) => (
            <span className="text-xs text-slate-500">{r.created_at ? formatDateTime(r.created_at) : '—'}</span>
        ) },
        { key: 'offline_ref', label: 'Offline ref', render: (r) => (
            <span className="font-mono text-xs text-slate-600 dark:text-slate-300">{r.offline_ref || '—'}</span>
        ) },
        { key: 'device_id', label: 'Device', render: (r) => <span className="text-xs text-slate-500">{r.device_id || '—'}</span> },
        { key: 'sale', label: 'Sale', render: (r) => (
            <span className="text-xs text-slate-500">{r.sale ? r.sale.invoice_no : '—'}</span>
        ) },
        { key: 'type', label: 'Type', render: (r) => (
            <span className="text-xs font-medium text-amber-600 dark:text-amber-400">{(r.type || '').replace(/_/g, ' ') || '—'}</span>
        ) },
        { key: 'status', label: 'Status', sortable: true, render: (r) => (
            <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[r.status] || STATUS_BADGE.FLAGGED}`}>{r.status}</span>
        ) },
    ];

    const rowActions = [
        { label: 'Review', icon: Eye, show: () => true, onClick: openDetail },
    ];

    const issues = (detail?.details_json?.issues || []);

    return (
        <div className="space-y-4">
            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder="Search audits..."
                exportFilename="loyalty-sync-audits"
                filters={[
                    { key: 'status', label: 'Status', options: ['FLAGGED', 'REVIEWED', 'RESOLVED'].map((s) => ({ value: s, label: s })) },
                ]}
            />

            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={`Sync audit — ${detail?.offline_ref || `#${detail?.id}`}`} size="lg"
                footer={detail?.status === 'FLAGGED' && canManage ? (
                    <div className="flex items-center justify-between w-full">
                        <select className={`${inputCls} !w-40`} value={resolveForm.status} onChange={(e) => setResolveForm((p) => ({ ...p, status: e.target.value }))}>
                            <option value="REVIEWED">Mark reviewed</option>
                            <option value="RESOLVED">Mark resolved</option>
                        </select>
                        <Button variant="primary" size="sm" onClick={handleResolve} loading={resolving} icon={CheckCircle2}>Update</Button>
                    </div>
                ) : null}>
                <div className="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
                    {detail && (
                        <>
                            <div className="grid grid-cols-2 gap-3 text-sm">
                                <div><span className="text-slate-400">Offline ref:</span> <span className="font-mono text-slate-700 dark:text-slate-200">{detail.offline_ref || '—'}</span></div>
                                <div><span className="text-slate-400">Device:</span> <span className="text-slate-700 dark:text-slate-200">{detail.device_id || '—'}</span></div>
                                <div><span className="text-slate-400">Sale:</span> <span className="text-slate-700 dark:text-slate-200">{detail.sale?.invoice_no || '—'}</span></div>
                                <div><span className="text-slate-400">Type:</span> <span className="text-slate-700 dark:text-slate-200">{(detail.type || '').replace(/_/g, ' ') || '—'}</span></div>
                                <div><span className="text-slate-400">Status:</span> <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[detail.status]}`}>{detail.status}</span></div>
                                <div><span className="text-slate-400">Created:</span> <span className="text-slate-700 dark:text-slate-200">{detail.created_at ? formatDateTime(detail.created_at) : '—'}</span></div>
                            </div>

                            {issues.length > 0 && (
                                <div>
                                    <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">Issues</h4>
                                    <ul className="space-y-1">
                                        {issues.map((iss, i) => (
                                            <li key={i} className="text-sm text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 rounded-lg px-3 py-2">
                                                {typeof iss === 'string' ? iss : JSON.stringify(iss)}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {detail.details_json && (
                                <div>
                                    <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">Details</h4>
                                    <pre className="text-xs bg-slate-50 dark:bg-slate-800 rounded-lg p-3 overflow-x-auto text-slate-600 dark:text-slate-300">
                                        {JSON.stringify(detail.details_json, null, 2)}
                                    </pre>
                                </div>
                            )}

                            {detail.status === 'FLAGGED' && canManage && (
                                <div>
                                    <FormLabel>Resolution note</FormLabel>
                                    <input className={inputCls} value={resolveForm.note} onChange={(e) => setResolveForm((p) => ({ ...p, note: e.target.value }))} placeholder="Optional note" />
                                </div>
                            )}
                        </>
                    )}
                </div>
            </Modal>
        </div>
    );
}
