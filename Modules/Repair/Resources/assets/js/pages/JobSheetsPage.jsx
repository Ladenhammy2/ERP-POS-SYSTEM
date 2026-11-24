import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Printer, Pencil, Trash2, ArrowRightLeft, FileText, Eye, Wallet, Undo2 } from 'lucide-react';
import {
    DataTable, Button, Modal, FormLabel, BRANCH_FILTER,
    useToast, fetchAllPages, useServerTable, useCurrencyFormatter, useDateFormatter, useIdempotentSubmit, useT,
} from '@shared';
import { canImplied, canExact } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function JobSheetsPage({ permissions = [], onCreate, onEdit, onBill }) {
    const toast = useToast();
    const t = useT();
    const DEPOSIT_METHODS = [
        { value: 'CASH', label: t('Cash') },
        { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
        { value: 'CHEQUE', label: t('Cheque') },
        { value: 'MOBILE_MONEY', label: t('Mobile Money') },
        { value: 'CASH_UNLINKED', label: t('Cash (unlinked)') },
    ];
    const PART_STATUS_LABELS = { estimated: t('estimated'), allocated: t('allocated'), used: t('used'), cancelled: t('cancelled') };
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const canManage = canImplied(permissions, 'repair.job_sheets.manage');
    const canStatus = canImplied(permissions, 'repair.job_sheets.status');
    const canInvoice = canImplied(permissions, 'repair.invoices.manage');
    const canArchive = canImplied(permissions, 'repair.archive_jobs');
    // Exact-match codes — repair.manage does NOT imply them server-side.
    const canReveal = canExact(permissions, 'repair.reveal_credentials');
    const canRefundDeposit = canExact(permissions, 'repair.refund_deposits');
    const canExport = canImplied(permissions, 'repair.export') && canExact(permissions, 'export.view');

    const jobSheetsTable = useServerTable('repair/api/job-sheets');
    const [statuses, setStatuses] = useState([]);
    const [technicians, setTechnicians] = useState([]);
    const [brands, setBrands] = useState([]);
    const [statusJob, setStatusJob] = useState(null);
    const [statusForm, setStatusForm] = useState({ status_id: '', note: '' });
    const [deleting, setDeleting] = useState(null);
    const [archiveReason, setArchiveReason] = useState('');
    const [viewing, setViewing] = useState(null);
    const [revealReason, setRevealReason] = useState('');
    const [revealed, setRevealed] = useState(null);
    const [depositInfo, setDepositInfo] = useState(null);
    const [depositForm, setDepositForm] = useState(null);
    const [refunding, setRefunding] = useState(null);
    const [refundForm, setRefundForm] = useState({ amount: '', payment_method: 'CASH', reason: '' });
    const depositSubmit = useIdempotentSubmit();
    const refundSubmit = useIdempotentSubmit();
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        axios.get('repair/api/statuses').then((r) => setStatuses(r.data.data || [])).catch(() => {});
        axios.get('repair/api/lookup/technicians').then((r) => setTechnicians(r.data.data || [])).catch(() => {});
        fetchAllPages('repair/api/brands').then((rows) => setBrands(rows)).catch(() => {});
    }, []);

    const saveStatus = async () => {
        if (!statusForm.status_id) return;
        setSaving(true);
        try {
            await axios.post(`repair/api/job-sheets/${statusJob.id}/status`, statusForm);
            toast.success(t('Status updated'));
            setStatusJob(null);
            jobSheetsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Status update failed'));
        } finally {
            setSaving(false);
        }
    };

    const destroy = async () => {
        setSaving(true);
        try {
            await axios.delete(`repair/api/job-sheets/${deleting.id}`, { data: { reason: archiveReason.trim() } });
            toast.success(t('Job sheet archived'));
            setDeleting(null);
            jobSheetsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Archive failed'));
        } finally {
            setSaving(false);
        }
    };

    const reveal = async () => {
        setSaving(true);
        try {
            const res = await axios.post(`repair/api/job-sheets/${viewing.id}/reveal-credentials`, { reason: revealReason.trim() });
            setRevealed(res.data.data?.device_password ?? '');
            // Auto-hide — the secret shouldn't sit on an unattended screen.
            setTimeout(() => setRevealed(null), 30000);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Reveal failed'));
        } finally {
            setSaving(false);
        }
    };

    const loadDeposits = async (jobId) => {
        try { const r = await axios.get(`repair/api/job-sheets/${jobId}/deposits`); setDepositInfo(r.data); }
        catch (e) { setDepositInfo(null); }
    };

    const closeViewing = () => { setViewing(null); setRevealed(null); setRevealReason(''); setDepositInfo(null); setDepositForm(null); setRefunding(null); };

    const takeDeposit = () => depositSubmit.guard(async () => {
        setSaving(true);
        try {
            const res = await axios.post(`repair/api/job-sheets/${viewing.id}/deposits`, {
                client_request_id: depositSubmit.requestId(),
                ...depositForm,
            });
            depositSubmit.rotateRequestId();
            toast.success(res.data.message || t('Deposit recorded'));
            setDepositForm(null);
            loadDeposits(viewing.id);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Deposit failed'));
        } finally {
            setSaving(false);
        }
    });

    const refundDeposit = () => refundSubmit.guard(async () => {
        setSaving(true);
        try {
            const res = await axios.post(`repair/api/deposits/${refunding.id}/refund`, {
                client_request_id: refundSubmit.requestId(),
                ...refundForm,
            });
            refundSubmit.rotateRequestId();
            toast.success(res.data.message || t('Refund recorded'));
            setRefunding(null);
            loadDeposits(viewing.id);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Refund failed'));
        } finally {
            setSaving(false);
        }
    });

    const statusChip = (s) => s ? (
        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold text-white" style={{ backgroundColor: s.color || '#6b7280' }}>
            {s.name}
        </span>
    ) : '—';

    const filters = useMemo(() => [
        { key: 'status_id', label: t('Status'), options: statuses.map((s) => ({ value: s.id, label: s.name })) },
        { key: 'technician_id', label: t('Technician'), options: technicians.map((tech) => ({ value: tech.id, label: tech.name })) },
        { key: 'brand_id', label: t('Brand'), options: brands.map((b) => ({ value: b.id, label: b.name })) },
        BRANCH_FILTER,
    ], [statuses, technicians, brands, t]);

    const columns = useMemo(() => [
        { key: 'job_sheet_no', label: t('Job Sheet'), render: (r) => <span className="font-medium">{r.job_sheet_no}</span> },
        { key: 'customer', label: t('Customer'), render: (r) => r.customer?.name || '—' },
        { key: 'device', label: t('Device'), render: (r) => [r.brand?.name, r.deviceModel?.name].filter(Boolean).join(' ') || '—' },
        { key: 'serial_imei', label: t('Serial / IMEI'), render: (r) => r.serial_imei || '—' },
        { key: 'technician', label: t('Technician'), render: (r) => r.technician?.name || '—' },
        { key: 'status', label: t('Status'), render: (r) => statusChip(r.status) },
        { key: 'expected_delivery_at', label: t('Expected'), render: (r) => formatDate(r.expected_delivery_at) || '—' },
        { key: 'sale', label: t('Invoice'), render: (r) => r.sale ? `${r.sale.invoice_no}` : '—' },
    ], [formatDate, t]);

    const rowActions = useMemo(() => [
        { label: t('View'), icon: Eye, onClick: async (r) => {
            try {
                const res = await axios.get(`repair/api/job-sheets/${r.id}`);
                setViewing(res.data.data);
                loadDeposits(r.id);
            }
            catch (e) { toast.error(t('Failed to load job sheet')); }
        }},
        { label: t('Print Intake Receipt'), icon: Printer, onClick: (r) => window.open(`repair/api/job-sheets/${r.id}/print`, '_blank') },
        canManage && { label: t('Edit'), icon: Pencil, onClick: (r) => onEdit(r) },
        canStatus && { label: t('Update Status'), icon: ArrowRightLeft, onClick: (r) => { setStatusJob(r); setStatusForm({ status_id: r.status_id || '', note: '' }); } },
        canInvoice && { label: t('Convert to Invoice'), icon: FileText, onClick: (r) => onBill(r), show: (r) => !r.sale_id },
        canArchive && { label: t('Archive'), icon: Trash2, danger: true, onClick: (r) => { setArchiveReason(''); setDeleting(r); }, show: (r) => !r.sale_id && !r.status?.is_terminal },
    ].filter(Boolean), [canManage, canStatus, canInvoice, canArchive, onEdit, onBill, toast, t]);

    // Technicians (status-only) can't close jobs — hide closing statuses.
    const selectableStatuses = useMemo(
        () => statuses.filter((s) => canManage || !s.is_terminal || s.id === statusJob?.status_id),
        [statuses, canManage, statusJob]
    );
    const targetStatus = statuses.find((s) => String(s.id) === String(statusForm.status_id));
    const releaseUnpaid = !!targetStatus?.releases_device && statusJob?.sale?.payment_status !== 'PAID';

    return (
        <div className="space-y-6">
            <DataTable
                title={t('Repair Job Sheets')}
                permissions={permissions}
                columns={columns}
                {...jobSheetsTable.tableProps}
                searchable
                exportable={canExport}
                searchPlaceholder={t('Search job no., customer, serial…')}
                filters={filters}
                exportFilename="repair-job-sheets"
                emptyMessage={t('No job sheets yet — click New Job Sheet to log a repair.')}
                rowActions={rowActions}
                actions={canManage && <Button icon={Plus} size="sm" onClick={onCreate}>{t('New Job Sheet')}</Button>}
            />

            {/* Quick status change */}
            <Modal isOpen={!!statusJob} onClose={() => setStatusJob(null)} title={t('Update Status — {no}', { no: statusJob?.job_sheet_no })} size="sm">
                <div className="space-y-4">
                    <div>
                        <FormLabel required>{t('Status')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={statusForm.status_id} onChange={(e) => setStatusForm({ ...statusForm, status_id: e.target.value })}>
                            <option value="">{t('Select status…')}</option>
                            {selectableStatuses.map((s) => <option key={s.id} value={s.id}>{s.name}{s.releases_device ? ` ${t('(hands device back)')}` : ''}{s.notify_customer ? ` ${t('(notifies customer)')}` : ''}</option>)}
                        </select>
                    </div>
                    {releaseUnpaid && (
                        <p className="text-sm text-amber-700 dark:text-amber-400">
                            {statusJob?.sale
                                ? t('Invoice {no} is not fully paid. Collect payment first — releasing unpaid needs manager permission and a note.', { no: statusJob.sale.invoice_no })
                                : t('This job has not been invoiced. Bill it first — releasing without an invoice needs manager permission and a note.')}
                        </p>
                    )}
                    <div>
                        <FormLabel required={releaseUnpaid}>{t('Note')}</FormLabel>
                        <input className={`${inputCls} mt-1.5`} maxLength={500} value={statusForm.note} onChange={(e) => setStatusForm({ ...statusForm, note: e.target.value })} placeholder={releaseUnpaid ? t('Why is the device leaving unpaid?') : t('Optional note for the log')} />
                    </div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setStatusJob(null)}>{t('Cancel')}</Button>
                    <Button onClick={saveStatus} disabled={saving || !statusForm.status_id}>{saving ? t('Saving…') : t('Update')}</Button>
                </div>
            </Modal>

            {/* Detail view */}
            <Modal isOpen={!!viewing} onClose={closeViewing} title={t('Job Sheet {no}', { no: viewing?.job_sheet_no })} size="xl">
                {viewing && (
                    <div className="space-y-4 text-sm">
                        <div className="grid grid-cols-2 gap-4">
                            <div><span className="text-gray-500">{t('Customer')}:</span> <span className="font-medium">{viewing.customer?.name}</span></div>
                            <div><span className="text-gray-500">{t('Device')}:</span> <span className="font-medium">{[viewing.brand?.name, viewing.deviceModel?.name].filter(Boolean).join(' ') || '—'}</span></div>
                            <div><span className="text-gray-500">{t('Serial/IMEI')}:</span> {viewing.serial_imei || (viewing.anonymized_at ? t('Anonymized') : '—')}</div>
                            <div><span className="text-gray-500">{t('Technician')}:</span> {viewing.technician?.name || '—'}</div>
                            <div><span className="text-gray-500">{t('Status')}:</span> {statusChip(viewing.status)}</div>
                            <div><span className="text-gray-500">{t('Expected')}:</span> {formatDate(viewing.expected_delivery_at) || '—'}</div>
                            <div><span className="text-gray-500">{t('Warranty')}:</span>{' '}
                                {viewing.warranty_until
                                    ? <span className={viewing.warranty_active ? 'text-emerald-600 font-medium' : 'text-gray-400'}>{formatDate(viewing.warranty_until)}{viewing.warranty_active ? ` ${t('(active)')}` : ` ${t('(expired)')}`}</span>
                                    : <span className="text-gray-400">{viewing.warranty_days ? t('{days} days from release', { days: viewing.warranty_days }) : t('None')}</span>}
                            </div>
                        </div>
                        {viewing.has_password && canReveal && (
                            <div className="p-3 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20">
                                <div className="text-gray-600 dark:text-slate-300 mb-2">{t('Device password / pattern is stored. Viewing it is audited.')}</div>
                                {revealed !== null ? (
                                    <div className="font-mono text-base font-semibold text-gray-900 dark:text-white">{revealed} <span className="text-xs font-normal text-gray-500">{t('(hides in 30s)')}</span></div>
                                ) : (
                                    <div className="flex gap-2">
                                        <input className={inputCls} maxLength={255} value={revealReason} onChange={(e) => setRevealReason(e.target.value)} placeholder={t('Reason (e.g. testing after screen replacement)')} />
                                        <Button size="sm" onClick={reveal} disabled={saving || revealReason.trim().length < 5}>{t('Reveal')}</Button>
                                    </div>
                                )}
                            </div>
                        )}
                        {viewing.issue_description && <div><div className="text-gray-500 mb-1">{t('Issue')}</div><p>{viewing.issue_description}</p></div>}
                        {viewing.condition_notes && <div><div className="text-gray-500 mb-1">{t('Condition')}</div><p>{viewing.condition_notes}</p></div>}
                        {!!viewing.checklist_results?.length && (
                            <div>
                                <div className="text-gray-500 mb-1">{t('Checklist')}</div>
                                <ul className="list-disc list-inside space-y-0.5">
                                    {viewing.checklist_results.map((c, i) => (
                                        <li key={i}>{c.checked ? '✓' : '✗'} {c.label}{c.note ? ` — ${c.note}` : ''}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {!!viewing.parts?.length && (
                            <div>
                                <div className="text-gray-500 mb-1">{t('Parts')}</div>
                                <table className="w-full text-sm">
                                    <thead><tr className="text-left text-gray-500"><th>{t('Part')}</th><th className="text-right">{t('Qty')}</th><th className="text-right">{t('Price')}</th><th>{t('Status')}</th></tr></thead>
                                    <tbody>
                                        {viewing.parts.map((p) => (
                                            <tr key={p.id} className="border-t border-gray-100 dark:border-slate-700">
                                                <td className="py-1">{p.product?.name}</td>
                                                <td className="py-1 text-right">{p.quantity}</td>
                                                <td className="py-1 text-right">{formatCurrency(p.unit_price)}</td>
                                                <td className="py-1 capitalize">{PART_STATUS_LABELS[p.status] || p.status}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        {!!viewing.status_logs?.length && (
                            <div>
                                <div className="text-gray-500 mb-1">{t('Status History')}</div>
                                <ul className="space-y-1">
                                    {viewing.status_logs.map((l) => (
                                        <li key={l.id} className="text-xs text-gray-600 dark:text-slate-400">
                                            {(l.from_status?.name || t('Created'))} → {l.to_status?.name} · {l.changed_by?.name || t('System')} · {formatDate(l.created_at)} {l.note ? `· ${l.note}` : ''}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {viewing.sale && <div className="text-indigo-600 dark:text-indigo-400 font-medium">{t('Invoiced')}: {viewing.sale.invoice_no} ({formatCurrency(viewing.sale.grand_total)})</div>}

                        {/* Optional deposits — customer money held for this job */}
                        <div className="rounded-lg border border-gray-200 dark:border-slate-700 p-3">
                            <div className="flex items-center justify-between mb-2">
                                <div className="text-gray-600 dark:text-slate-300 font-medium">
                                    {t('Deposits')}{depositInfo?.held_balance > 0 ? ` — ${t('held')}: ${formatCurrency(depositInfo.held_balance)}` : ''}
                                </div>
                                {canInvoice && !viewing.sale && !viewing.status?.is_terminal && (
                                    <Button size="sm" variant="secondary" icon={Wallet}
                                        onClick={() => setDepositForm({ amount: depositInfo?.suggested_amount || '', payment_method: 'CASH', reference_no: '', notes: '' })}>
                                        {t('Take Deposit')}
                                    </Button>
                                )}
                            </div>
                            {!(depositInfo?.data || []).length && (
                                <p className="text-xs text-gray-400">{t('No deposits. Deposits are optional; when invoiced they settle the invoice first.')}</p>
                            )}
                            {(depositInfo?.data || []).map((d) => (
                                <div key={d.id} className="flex items-center gap-3 py-1.5 border-t border-gray-100 dark:border-slate-700 text-xs">
                                    <span className="font-mono">{d.deposit_no}</span>
                                    <span>{formatCurrency(d.amount)} {d.payment_method}</span>
                                    {parseFloat(d.applied_amount) > 0 && <span className="text-emerald-600">{t('applied')} {formatCurrency(d.applied_amount)}</span>}
                                    {parseFloat(d.refunded_amount) > 0 && <span className="text-amber-600">{t('refunded')} {formatCurrency(d.refunded_amount)}</span>}
                                    <span className="flex-1" />
                                    {parseFloat(d.balance) > 0.0001 && canRefundDeposit && (
                                        <button className="text-red-500 hover:text-red-700 inline-flex items-center gap-1"
                                            onClick={() => { setRefunding(d); setRefundForm({ amount: d.balance, payment_method: 'CASH', reason: '' }); }}>
                                            <Undo2 className="w-3.5 h-3.5" /> {t('Refund')} {formatCurrency(d.balance)}
                                        </button>
                                    )}
                                    {parseFloat(d.balance) <= 0.0001 && <span className="text-gray-400">{t('settled')}</span>}
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </Modal>

            {/* Take deposit */}
            <Modal isOpen={!!depositForm} onClose={() => setDepositForm(null)} title={t('Take Deposit — {no}', { no: viewing?.job_sheet_no })} size="sm">
                {depositForm && (
                    <div className="space-y-4">
                        {depositInfo?.suggested_amount > 0 && (
                            <p className="text-xs text-indigo-600">{t('Suggested: {amount} ({pct}% of the estimate)', { amount: formatCurrency(depositInfo.suggested_amount), pct: depositInfo.suggest_percent })}</p>
                        )}
                        <div>
                            <FormLabel required>{t('Amount')}</FormLabel>
                            <input type="number" min="0.01" step="0.01" className={`${inputCls} mt-1.5`} value={depositForm.amount} onChange={(e) => setDepositForm({ ...depositForm, amount: e.target.value })} />
                        </div>
                        <div>
                            <FormLabel required>{t('Method')}</FormLabel>
                            <select className={`${inputCls} mt-1.5`} value={depositForm.payment_method} onChange={(e) => setDepositForm({ ...depositForm, payment_method: e.target.value })}>
                                {DEPOSIT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                            </select>
                            <p className="text-xs text-gray-400 mt-1">{t('Cash deposits need an open register and count on its Z-report.')}</p>
                        </div>
                        <div><FormLabel>{t('Reference')}</FormLabel><input className={`${inputCls} mt-1.5`} maxLength={255} value={depositForm.reference_no} onChange={(e) => setDepositForm({ ...depositForm, reference_no: e.target.value })} placeholder={t('Receipt / transaction no.')} /></div>
                        <div><FormLabel>{t('Notes')}</FormLabel><input className={`${inputCls} mt-1.5`} maxLength={1000} value={depositForm.notes} onChange={(e) => setDepositForm({ ...depositForm, notes: e.target.value })} /></div>
                    </div>
                )}
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setDepositForm(null)}>{t('Cancel')}</Button>
                    <Button onClick={takeDeposit} disabled={saving || !(parseFloat(depositForm?.amount) > 0)}>{saving ? t('Saving…') : t('Record Deposit')}</Button>
                </div>
            </Modal>

            {/* Refund deposit */}
            <Modal isOpen={!!refunding} onClose={() => setRefunding(null)} title={t('Refund {no}', { no: refunding?.deposit_no })} size="sm">
                {refunding && (
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">{t('Remaining balance: {balance}. Refunding is audited; the deposit taker can\'t refund their own deposit.', { balance: formatCurrency(refunding.balance) })}</p>
                        <div>
                            <FormLabel required>{t('Amount')}</FormLabel>
                            <input type="number" min="0.01" max={refunding.balance} step="0.01" className={`${inputCls} mt-1.5`} value={refundForm.amount} onChange={(e) => setRefundForm({ ...refundForm, amount: e.target.value })} />
                        </div>
                        <div>
                            <FormLabel required>{t('Method')}</FormLabel>
                            <select className={`${inputCls} mt-1.5`} value={refundForm.payment_method} onChange={(e) => setRefundForm({ ...refundForm, payment_method: e.target.value })}>
                                {DEPOSIT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                            </select>
                            <p className="text-xs text-gray-400 mt-1">{t('Cash refunds leave through your open drawer.')}</p>
                        </div>
                        <div>
                            <FormLabel required>{t('Reason')}</FormLabel>
                            <textarea rows={2} maxLength={500} className={`${inputCls} mt-1.5`} value={refundForm.reason} onChange={(e) => setRefundForm({ ...refundForm, reason: e.target.value })} placeholder={t('Why is the deposit being returned? (min. 5 characters)')} />
                        </div>
                    </div>
                )}
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setRefunding(null)}>{t('Cancel')}</Button>
                    <Button variant="danger" onClick={refundDeposit} disabled={saving || !(parseFloat(refundForm.amount) > 0) || refundForm.reason.trim().length < 5}>{saving ? t('Refunding…') : t('Refund')}</Button>
                </div>
            </Modal>

            <Modal isOpen={!!deleting} onClose={() => setDeleting(null)} title={t('Archive {no}', { no: deleting?.job_sheet_no })} size="sm">
                <p className="text-sm text-gray-600 dark:text-slate-400">
                    {t('Only open, never-invoiced jobs can be archived. The reason is recorded in the job history and audit log.')}
                </p>
                <div className="mt-4">
                    <FormLabel required>{t('Reason')}</FormLabel>
                    <textarea rows={3} maxLength={500} className={`${inputCls} mt-1.5`} value={archiveReason} onChange={(e) => setArchiveReason(e.target.value)} placeholder={t('e.g. Duplicate of REP-2026-0042 (min. 5 characters)')} />
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setDeleting(null)}>{t('Cancel')}</Button>
                    <Button variant="danger" onClick={destroy} disabled={saving || archiveReason.trim().length < 5}>{saving ? t('Archiving…') : t('Archive')}</Button>
                </div>
            </Modal>
        </div>
    );
}
