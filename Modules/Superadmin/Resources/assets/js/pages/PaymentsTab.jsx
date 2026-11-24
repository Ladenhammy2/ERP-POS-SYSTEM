import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { CheckCircle, XCircle, RefreshCw, Eye } from 'lucide-react';
import { DataTable, Button, Modal, FormLabel, useToast, useServerTable, useT } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

const STATUS_STYLES = {
    pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    approved: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

export default function PaymentsTab() {
    const toast = useToast();
    const t = useT();
    const PAYMENT_STATUS_LABELS = { pending: t('pending'), approved: t('approved'), rejected: t('rejected') };
    const { bill } = useBillingFormatter();
    const [reviewing, setReviewing] = useState(null);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    const table = useServerTable('superadmin/api/payments', {
        baseParams: { status: 'pending' },
        defaultSort: 'id', defaultDir: 'desc',
    });

    const review = async (action) => {
        if (action === 'reject' && !note.trim()) {
            toast.error(t('A decline reason is required — it is sent to the tenant.'));
            return;
        }
        setBusy(true);
        try {
            const res = await axios.post(`superadmin/api/payments/${reviewing.id}/${action}`, { note });
            toast.success(res.data.message);
            setReviewing(null);
            setNote('');
            table.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Review failed'));
        } finally {
            setBusy(false);
        }
    };

    const columns = useMemo(() => [
        { key: 'company', label: t('Business'), accessor: (row) => row.company?.name || '',
            render: (row) => row.company?.name || '—' },
        { key: 'package', label: t('Package'), accessor: (row) => row.subscription?.package?.name || '',
            render: (row) => row.subscription?.package?.name || '—' },
        { key: 'amount', label: t('Amount'), sortable: true, render: (row) => bill(row.amount) },
        { key: 'method', label: t('Method') },
        { key: 'reference', label: t('Reference') },
        { key: 'status', label: t('Status'), render: (row) => (
            <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STATUS_STYLES[row.status] || ''}`}>{PAYMENT_STATUS_LABELS[row.status] || row.status}</span>
        ) },
        { key: 'created_at', label: t('Submitted'), format: 'datetime', sortable: true },
    ], [bill, t]);

    const rowActions = useMemo(() => [
        { key: 'review', label: t('Review'), icon: Eye, onClick: (row) => { setReviewing(row); setNote(''); } },
    ], [t]);

    const tableFilters = useMemo(() => [
        { key: 'status', label: t('Status'), options: [
            { value: 'pending', label: t('Pending') }, { value: 'approved', label: t('Approved') },
            { value: 'rejected', label: t('Rejected') },
        ], accessor: (row) => row.status },
    ], [t]);

    return (
        <>
            <DataTable
                title={t('Offline Payments')}
                columns={columns}
                {...table.tableProps}
                searchable
                searchPlaceholder={t('Search business or reference…')}
                filters={tableFilters}
                emptyMessage={t('No payments awaiting review.')}
                rowActions={rowActions}
                actions={<Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => table.refresh()}>{t('Refresh')}</Button>}
            />

            <Modal isOpen={!!reviewing} onClose={() => setReviewing(null)} title={t('Review Payment')} size="md">
                {reviewing && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 gap-4 text-sm">
                            <div><FormLabel>{t('Business')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{reviewing.company?.name}</p></div>
                            <div><FormLabel>{t('Package')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{reviewing.subscription?.package?.name}</p></div>
                            <div><FormLabel>{t('Amount')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{bill(reviewing.amount)}</p></div>
                            <div><FormLabel>{t('Reference')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{reviewing.reference || '—'}</p></div>
                        </div>
                        {reviewing.payer_note && (
                            <div>
                                <FormLabel>{t('Tenant notes')}</FormLabel>
                                <p className="mt-1 whitespace-pre-wrap text-sm text-slate-800 dark:text-slate-200">{reviewing.payer_note}</p>
                            </div>
                        )}
                        {reviewing.proof_path && (
                            <div>
                                <FormLabel>{t('Payment Proof')}</FormLabel>
                                <a href={`superadmin/api/payments/${reviewing.id}/proof`} target="_blank" rel="noreferrer"
                                    className="mt-1 inline-block text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                                    {t('View uploaded proof')}
                                </a>
                            </div>
                        )}
                        <div>
                            <FormLabel>{t('Review note (required to decline — sent to the tenant)')}</FormLabel>
                            <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={2}
                                className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
                        </div>
                        {reviewing.status === 'pending' && (
                            <div className="flex justify-end gap-2">
                                <Button variant="danger" icon={XCircle} disabled={busy || !note.trim()} onClick={() => review('reject')}>{t('Decline')}</Button>
                                <Button variant="primary" icon={CheckCircle} disabled={busy} onClick={() => review('approve')}>{t('Approve & Activate')}</Button>
                            </div>
                        )}
                    </div>
                )}
            </Modal>
        </>
    );
}
