import React, { useState } from 'react';
import axios from 'axios';
import { CheckCircle2, Eye } from 'lucide-react';
import {
    useToast, DataTable, Button, Modal, FormLabel,
    useServerTable, useDateFormatter, useT,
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
    const t = useT();
    const STATUS_LABELS = { FLAGGED: t('Flagged'), REVIEWED: t('Reviewed'), RESOLVED: t('Resolved') };
    const TYPE_LABELS = {
        SINGLE_USE_REUSED: t('Single use reused'), POINTS_OVERDRAFT: t('Points overdraft'),
        PROMO_VERSION_MISMATCH: t('Promo version mismatch'), TOTAL_DISCREPANCY: t('Total discrepancy'),
        LINE_DISCOUNT: t('Line discount'),
    };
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
            toast.success(t('Audit updated'));
            setDetail(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update audit'));
        } finally {
            setResolving(false);
        }
    };

    const columns = [
        { key: 'created_at', label: t('When'), sortable: true, render: (r) => (
            <span className="text-xs text-slate-500">{r.created_at ? formatDateTime(r.created_at) : '—'}</span>
        ) },
        { key: 'offline_ref', label: t('Offline ref'), render: (r) => (
            <span className="font-mono text-xs text-slate-600 dark:text-slate-300">{r.offline_ref || '—'}</span>
        ) },
        { key: 'device_id', label: t('Device'), render: (r) => <span className="text-xs text-slate-500">{r.device_id || '—'}</span> },
        { key: 'sale', label: t('Sale'), render: (r) => (
            <span className="text-xs text-slate-500">{r.sale ? r.sale.invoice_no : '—'}</span>
        ) },
        { key: 'type', label: t('Type'), render: (r) => (
            <span className="text-xs font-medium text-amber-600 dark:text-amber-400">{r.type ? TYPE_LABELS[r.type] || (r.type || '').replace(/_/g, ' ') : '—'}</span>
        ) },
        { key: 'status', label: t('Status'), sortable: true, render: (r) => (
            <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[r.status] || STATUS_BADGE.FLAGGED}`}>{STATUS_LABELS[r.status] || r.status}</span>
        ) },
    ];

    const rowActions = [
        { label: t('Review'), icon: Eye, show: () => true, onClick: openDetail },
    ];

    const issues = (detail?.details_json?.issues || []);

    return (
        <div className="space-y-4">
            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder={t('Search audits...')}
                exportFilename="loyalty-sync-audits"
                filters={[
                    { key: 'status', label: t('Status'), options: ['FLAGGED', 'REVIEWED', 'RESOLVED'].map((s) => ({ value: s, label: STATUS_LABELS[s] })) },
                ]}
            />

            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={t('Sync audit — {ref}', { ref: detail?.offline_ref || `#${detail?.id}` })} size="lg"
                footer={detail?.status === 'FLAGGED' && canManage ? (
                    <div className="flex items-center justify-between w-full">
                        <select className={`${inputCls} !w-40`} value={resolveForm.status} onChange={(e) => setResolveForm((p) => ({ ...p, status: e.target.value }))}>
                            <option value="REVIEWED">{t('Mark reviewed')}</option>
                            <option value="RESOLVED">{t('Mark resolved')}</option>
                        </select>
                        <Button variant="primary" size="sm" onClick={handleResolve} loading={resolving} icon={CheckCircle2}>{t('Update')}</Button>
                    </div>
                ) : null}>
                <div className="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
                    {detail && (
                        <>
                            <div className="grid grid-cols-2 gap-3 text-sm">
                                <div><span className="text-slate-400">{t('Offline ref')}:</span> <span className="font-mono text-slate-700 dark:text-slate-200">{detail.offline_ref || '—'}</span></div>
                                <div><span className="text-slate-400">{t('Device')}:</span> <span className="text-slate-700 dark:text-slate-200">{detail.device_id || '—'}</span></div>
                                <div><span className="text-slate-400">{t('Sale')}:</span> <span className="text-slate-700 dark:text-slate-200">{detail.sale?.invoice_no || '—'}</span></div>
                                <div><span className="text-slate-400">{t('Type')}:</span> <span className="text-slate-700 dark:text-slate-200">{detail.type ? TYPE_LABELS[detail.type] || (detail.type || '').replace(/_/g, ' ') : '—'}</span></div>
                                <div><span className="text-slate-400">{t('Status')}:</span> <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[detail.status]}`}>{t(detail.status)}</span></div>
                                <div><span className="text-slate-400">{t('Created')}:</span> <span className="text-slate-700 dark:text-slate-200">{detail.created_at ? formatDateTime(detail.created_at) : '—'}</span></div>
                            </div>

                            {issues.length > 0 && (
                                <div>
                                    <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">{t('Issues')}</h4>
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
                                    <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">{t('Details')}</h4>
                                    <pre className="text-xs bg-slate-50 dark:bg-slate-800 rounded-lg p-3 overflow-x-auto text-slate-600 dark:text-slate-300">
                                        {JSON.stringify(detail.details_json, null, 2)}
                                    </pre>
                                </div>
                            )}

                            {detail.status === 'FLAGGED' && canManage && (
                                <div>
                                    <FormLabel>{t('Resolution note')}</FormLabel>
                                    <input className={inputCls} value={resolveForm.note} onChange={(e) => setResolveForm((p) => ({ ...p, note: e.target.value }))} placeholder={t('Optional note')} />
                                </div>
                            )}
                        </>
                    )}
                </div>
            </Modal>
        </div>
    );
}
