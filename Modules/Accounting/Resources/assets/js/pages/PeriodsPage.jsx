import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Lock, Unlock } from 'lucide-react';
import { DataTable, Modal, Button, FormLabel, useDateFormatter, useToast, useLiveRefresh, useT } from '@shared';

// A period is closed only when the last close is newer than the last
// reopen — both timestamps are kept server-side for the audit trail.
const isClosed = (p) => !!p.closed_at && (!p.reopened_at || new Date(p.closed_at) > new Date(p.reopened_at));

export default function PeriodsPage() {
    const toast = useToast();
    const t = useT();
    const MONTHS = [t('January'), t('February'), t('March'), t('April'), t('May'), t('June'), t('July'), t('August'), t('September'), t('October'), t('November'), t('December')];
    const { formatDateTime } = useDateFormatter();
    const [periods, setPeriods] = useState([]);
    const [loading, setLoading] = useState(false);
    const [year, setYear] = useState(new Date().getFullYear());
    const [month, setMonth] = useState(new Date().getMonth() + 1);
    const [reopening, setReopening] = useState(null);
    const [reopenReason, setReopenReason] = useState('');
    const [reopeningSaving, setReopeningSaving] = useState(false);

    const fetchPeriods = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get('accounting/api/accounting-periods')
            .then((res) => setPeriods(res.data.data || []))
            .catch(() => { if (!silent) toast.error(t('Failed to load periods')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { fetchPeriods(); }, [fetchPeriods]);
    useLiveRefresh(() => fetchPeriods({ silent: true }));

    const close = () => {
        axios.post('accounting/api/accounting-periods/close', { year, month })
            .then((res) => { toast.success(res.data.message); fetchPeriods(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to close period')));
    };

    const reopen = () => {
        setReopeningSaving(true);
        axios.post('accounting/api/accounting-periods/reopen', {
            year: reopening.year,
            month: reopening.month,
            reason: reopenReason,
        })
            .then((res) => { toast.success(res.data.message); setReopening(null); setReopenReason(''); fetchPeriods(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to reopen period')))
            .finally(() => setReopeningSaving(false));
    };

    const columns = useMemo(() => [
        { key: 'period', label: t('Period'), sortable: true, render: (r) => <span className="font-medium whitespace-nowrap">{MONTHS[r.month - 1]} {r.year}</span> },
        { key: 'closed_at', label: t('Closed At'), format: 'datetime' },
        { key: 'closer', label: t('Closed By'), render: (r) => <span className="text-xs whitespace-nowrap">{r.closer?.name || '—'}</span> },
        { key: 'reopened_at', label: t('Last Reopened'), format: 'datetime' },
        { key: 'reopener', label: t('Reopened By'), render: (r) => <span className="text-xs whitespace-nowrap">{r.reopener?.name || '—'}</span> },
        { key: 'reopen_reason', label: t('Reopen Reason'), render: (r) => <span className="text-xs text-slate-500">{r.reopen_reason || '—'}</span> },
        { key: 'status', label: t('Status'), className: 'text-center', render: (r) => isClosed(r)
            ? <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">{t('Closed')}</span>
            : <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">{t('Open')}</span> },
    ], []);

    const rowActions = useMemo(() => [
        { label: t('Reopen'), icon: Unlock, variant: 'warning', show: (r) => isClosed(r), onClick: (r) => { setReopening(r); setReopenReason(''); } },
    ], []);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Accounting Periods')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Closing a month blocks any journal entries dated inside it — reopening requires a documented reason and is fully audited')}</p>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                <div className="flex flex-wrap items-end gap-3">
                    <div>
                        <FormLabel required>{t('Year')}</FormLabel>
                        <input type="number" min="2000" max="2100" value={year} onChange={(e) => setYear(parseInt(e.target.value) || year)} className="mt-1 w-28 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div>
                        <FormLabel required>{t('Month')}</FormLabel>
                        <select value={month} onChange={(e) => setMonth(parseInt(e.target.value))} className="mt-1 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm">
                            {MONTHS.map((m, i) => <option key={i} value={i + 1}>{m}</option>)}
                        </select>
                    </div>
                    <Button icon={Lock} onClick={close}>{t('Close Period')}</Button>
                </div>
            </div>

            <DataTable
                title={t('Periods')}
                columns={columns}
                data={periods}
                loading={loading}
                searchable={false}
                exportable={false}
                permissions={[]}
                emptyMessage={t('No closed periods yet — all months are open for posting.')}
                rowActions={rowActions}
                showAddedOn={false}
            />

            {/* Reopen — reason is mandatory and stored with who/when */}
            <Modal
                isOpen={!!reopening}
                onClose={() => setReopening(null)}
                title={reopening ? t('Reopen {month} {year}', { month: MONTHS[reopening.month - 1], year: reopening.year }) : ''}
                size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setReopening(null)}>{t('Cancel')}</Button>
                        <Button variant="warning" icon={Unlock} onClick={reopen} loading={reopeningSaving} disabled={reopenReason.trim().length < 5}>{t('Reopen Period')}</Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        {t('Reopening allows new postings dated in this month — the event, your identity and the reason are recorded in the audit trail.')}
                    </p>
                    <div>
                        <FormLabel required>{t('Reason for reopening')}</FormLabel>
                        <textarea
                            value={reopenReason}
                            onChange={(e) => setReopenReason(e.target.value)}
                            rows={3}
                            minLength={5}
                            maxLength={500}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('e.g. Audit adjustment required for invoice #1234')}
                        />
                    </div>
                </div>
            </Modal>
        </div>
    );
}
