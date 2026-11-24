import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeftRight, Plus, Eye, Undo2, CheckCircle2, Trash2 } from 'lucide-react';
import { canImplied, canExact } from '../permissions';
import {
    DataTable, Modal, Button, FormLabel,
    AsyncSelect, DeleteConfirmation, DateRangePicker, DateChooser,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useServerTable,
    useIdempotentSubmit, useT,
} from '@shared';

const STATUS_BADGE = {
    draft: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    posted: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    voided: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
};

const accountLabel = (a) => (a ? `${a.account_number} — ${a.name}` : '—');
const debitLine = (r) => (r.lines || []).find((l) => parseFloat(l.debit) > 0);
const creditLine = (r) => (r.lines || []).find((l) => parseFloat(l.credit) > 0);

export default function TransfersPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const canCreate = canImplied(permissions, 'journals.create');
    const canApprove = canExact(permissions, 'journals.approve');
    const canVoid = canExact(permissions, 'journals.void');

    const [accounts, setAccounts] = useState([]);

    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [statusFilter, setStatusFilter] = useState('posted');

    const [detail, setDetail] = useState(null);
    const [voiding, setVoiding] = useState(null);
    const [discarding, setDiscarding] = useState(null);
    const [transferOpen, setTransferOpen] = useState(false);
    const [transfer, setTransfer] = useState({ from_account_id: '', to_account_id: '', amount: '', entry_date: new Date().toISOString().slice(0, 10), memo: '' });
    const [transferSaving, setTransferSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const fetchAccounts = useCallback(() => {
        axios.get('accounting/api/accounts')
            .then((res) => setAccounts(res.data.data || []))
            .catch(() => {});
    }, []);

    const transfersTable = useServerTable('accounting/api/journals', {
        baseParams: {
            source_type: 'fund_transfer',
            from: from || undefined,
            to: to || undefined,
            status: statusFilter || undefined,
        },
        defaultSort: 'entry_date',
        defaultDir: 'desc',
    });

    useEffect(() => { fetchAccounts(); }, [fetchAccounts]);

    const openDetail = (row) => {
        axios.get(`accounting/api/journals/${row.id}`)
            .then((res) => setDetail(res.data.data))
            .catch(() => toast.error(t('Failed to load transfer')));
    };

    const accountById = useMemo(() => {
        const map = new Map();
        accounts.forEach((a) => map.set(String(a.id), a));
        return map;
    }, [accounts]);

    const amount = parseFloat(transfer.amount) || 0;
    const fromAccount = accountById.get(String(transfer.from_account_id));
    const toAccount = accountById.get(String(transfer.to_account_id));
    // Crediting reduces a debit-normal account; debiting reduces a credit-normal one.
    const fromInsufficient = !!fromAccount && ['asset', 'expense'].includes(fromAccount.account_type) && amount > parseFloat(fromAccount.current_balance || 0) + 0.0001;
    const toInsufficient = !!toAccount && !['asset', 'expense'].includes(toAccount.account_type) && amount > parseFloat(toAccount.current_balance || 0) + 0.0001;
    const insufficient = fromInsufficient || toInsufficient;

    const balanceHint = (account, bad) => account ? (
        <div className={`mt-1 text-xs ${bad ? 'text-red-500 font-medium' : 'text-slate-400'}`}>
            {t('Available:')} {formatCurrency(account.current_balance ?? 0, currencyCode)}
            {bad && ` — ${t('insufficient balance')}`}
        </div>
    ) : null;

    const saveTransfer = () => guard(async () => {
        setTransferSaving(true);
        try {
            const res = await axios.post('accounting/api/account-transfers', {
                ...transfer,
                amount: parseFloat(transfer.amount) || 0,
                client_request_id: requestId(),
            });
            toast.success(res.data.message || t('Transfer saved as draft'));
            rotateRequestId();
            setTransferOpen(false);
            setTransfer({ from_account_id: '', to_account_id: '', amount: '', entry_date: new Date().toISOString().slice(0, 10), memo: '' });
            transfersTable.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save transfer'));
        } finally {
            setTransferSaving(false);
        }
    });

    const columns = useMemo(() => [
        { key: 'journal_no', label: t('Journal #'), sortable: true, render: (r) => <span className="font-mono font-medium whitespace-nowrap">{r.journal_no}</span> },
        { key: 'entry_date', label: t('Date'), sortable: true, format: 'date' },
        { key: 'from_account', label: t('From (Credit)'), sortable: false, render: (r) => <span className="text-xs whitespace-nowrap">{accountLabel(creditLine(r)?.account)}</span> },
        { key: 'to_account', label: t('To (Debit)'), sortable: false, render: (r) => <span className="text-xs whitespace-nowrap">{accountLabel(debitLine(r)?.account)}</span> },
        { key: 'amount', label: t('Amount'), sortable: true, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(debitLine(r)?.debit ?? 0, currencyCode)}</span> },
        { key: 'memo', label: t('Memo'), render: (r) => <span className="text-xs text-slate-500">{r.memo || '—'}</span> },
        { key: 'status', label: t('Status'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{t(r.status)}</span>
        ) },
        { key: 'creator', label: t('Created By'), render: (r) => <span className="text-xs whitespace-nowrap">{r.creator?.name || '—'}</span> },
    ], [formatCurrency, currencyCode]);

    const approveJournal = (r) => {
        axios.post(`accounting/api/journals/${r.id}/approve`)
            .then((res) => { toast.success(res.data.message); transfersTable.refresh(); setDetail(null); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to approve transfer')));
    };

    const rowActions = useMemo(() => [
        { label: t('View'), icon: Eye, onClick: (r) => openDetail(r) },
        ...(canApprove ? [{ label: t('Approve & Post'), icon: CheckCircle2, show: (r) => r.status === 'draft', onClick: (r) => approveJournal(r) }] : []),
        ...(canCreate ? [{ label: t('Discard Draft'), icon: Trash2, danger: true, show: (r) => r.status === 'draft', onClick: (r) => setDiscarding(r) }] : []),
        ...(canVoid ? [{ label: t('Void'), icon: Undo2, danger: true, show: (r) => r.status === 'posted', onClick: (r) => setVoiding(r) }] : []),
    ], [canApprove, canCreate, canVoid]);

    const totals = useMemo(() => ({
        amount: (rows) => formatCurrency(rows.reduce((s, r) => s + (parseFloat(debitLine(r)?.debit) || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Fund Transfers')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Move money between ledger accounts — posts a balanced debit/credit journal')}</p>
                </div>
                {canCreate && (
                    <Button icon={Plus} onClick={() => setTransferOpen(true)}>{t('New Transfer')}</Button>
                )}
            </div>

            <div className="flex flex-wrap items-center gap-3">
                <div className="flex items-center gap-2">
                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Status')}</label>
                    <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm">
                        <option value="">{t('All')}</option>
                        <option value="draft">{t('Draft (awaiting approval)')}</option>
                        <option value="posted">{t('Posted')}</option>
                        <option value="voided">{t('Voided')}</option>
                    </select>
                </div>
            </div>

            <DataTable
                title={t('Fund Transfers')}
                columns={columns}
                {...transfersTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="fund-transfers"
                emptyMessage={t('No transfers yet — use New Transfer to move funds between accounts.')}
                rowActions={rowActions}
                totals={totals}
                showAddedOn={false}
                onRowClick={(r) => openDetail(r)}
                actions={<DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />}
            />

            {/* Transfer detail */}
            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={detail ? t('Transfer {no}', { no: detail.journal_no }) : ''} size="lg">
                {detail && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                            <div><div className="text-xs text-slate-400">{t('Date')}</div><div className="font-medium">{formatDate(detail.entry_date)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('From')}</div><div className="font-medium">{accountLabel(creditLine(detail)?.account)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('To')}</div><div className="font-medium">{accountLabel(debitLine(detail)?.account)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Status')}</div><div className="font-medium capitalize">{t(detail.status)}{detail.reversalJournal ? ` → ${detail.reversalJournal.journal_no}` : ''}</div></div>
                        </div>
                        {detail.memo && <p className="text-sm text-slate-500">{detail.memo}</p>}
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs uppercase text-slate-400 border-b border-slate-200 dark:border-slate-700">
                                    <th className="py-2">{t('Account')}</th>
                                    <th className="py-2 text-right">{t('Debit')}</th>
                                    <th className="py-2 text-right">{t('Credit')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(detail.lines || []).map((l) => (
                                    <tr key={l.id} className="border-b border-slate-100 dark:border-slate-800">
                                        <td className="py-2"><span className="font-mono text-xs">{l.account?.account_number}</span> {l.account?.name}</td>
                                        <td className="py-2 text-right font-medium">{parseFloat(l.debit) > 0 ? formatCurrency(l.debit, currencyCode) : ''}</td>
                                        <td className="py-2 text-right font-medium">{parseFloat(l.credit) > 0 ? formatCurrency(l.credit, currencyCode) : ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {(canApprove || canCreate) && detail.status === 'draft' && (
                            <div className="flex justify-end gap-2">
                                {canCreate && <Button variant="danger_outline" icon={Trash2} onClick={() => { setDiscarding(detail); setDetail(null); }}>{t('Discard Draft')}</Button>}
                                {canApprove && <Button icon={CheckCircle2} onClick={() => approveJournal(detail)}>{t('Approve & Post')}</Button>}
                            </div>
                        )}
                        {canVoid && detail.status === 'posted' && (
                            <div className="flex justify-end">
                                <Button variant="danger_outline" icon={Undo2} onClick={() => { setVoiding(detail); setDetail(null); }}>{t('Void via Reversal')}</Button>
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            {/* Void confirmation */}
            <DeleteConfirmation
                isOpen={!!voiding}
                onClose={() => setVoiding(null)}
                onConfirm={() => {
                    axios.post(`accounting/api/journals/${voiding.id}/void`, {})
                        .then((res) => { toast.success(res.data.message); setVoiding(null); transfersTable.refresh(); })
                        .catch((err) => toast.error(err.response?.data?.message || t('Failed to void transfer')));
                }}
                title={t('Void Transfer')}
                message={t('Void {no}? A reversal journal will be posted — the original entry is preserved for audit.', { no: voiding?.journal_no })}
            />

            {/* Discard-draft confirmation */}
            <DeleteConfirmation
                isOpen={!!discarding}
                onClose={() => setDiscarding(null)}
                onConfirm={() => {
                    axios.delete(`accounting/api/journals/${discarding.id}`)
                        .then((res) => { toast.success(res.data.message); setDiscarding(null); transfersTable.refresh(); })
                        .catch((err) => toast.error(err.response?.data?.message || t('Failed to discard draft')));
                }}
                title={t('Discard Draft')}
                message={t('Discard draft {no}? It never posted — no funds move.', { no: discarding?.journal_no })}
            />

            {/* New transfer */}
            <Modal
                isOpen={transferOpen}
                onClose={() => setTransferOpen(false)}
                title={t('New Fund Transfer')}
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setTransferOpen(false)}>{t('Cancel')}</Button>
                        <Button onClick={saveTransfer} loading={transferSaving} disabled={insufficient || !transfer.from_account_id || !transfer.to_account_id || !(amount > 0)}>{t('Save as Draft')}</Button>
                    </div>
                }
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('From Account (credit)')}</FormLabel>
                        <AsyncSelect value={transfer.from_account_id} onChange={(v) => setTransfer({ ...transfer, from_account_id: v })} options={accounts} valueKey="id" itemLabel={(a) => `${a.account_number} — ${a.name}`} placeholder={t('Source account')} />
                        {balanceHint(fromAccount, fromInsufficient)}
                    </div>
                    <div>
                        <FormLabel required>{t('To Account (debit)')}</FormLabel>
                        <AsyncSelect value={transfer.to_account_id} onChange={(v) => setTransfer({ ...transfer, to_account_id: v })} options={accounts} valueKey="id" itemLabel={(a) => `${a.account_number} — ${a.name}`} placeholder={t('Destination account')} />
                        {balanceHint(toAccount, toInsufficient)}
                    </div>
                    <div>
                        <FormLabel required>{t('Amount')}</FormLabel>
                        <input type="number" min="0" step="0.01" value={transfer.amount} onChange={(e) => setTransfer({ ...transfer, amount: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div>
                        <FormLabel required>{t('Date')}</FormLabel>
                        <DateChooser value={transfer.entry_date} onChange={(v) => setTransfer({ ...transfer, entry_date: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Memo')}</FormLabel>
                        <input value={transfer.memo} onChange={(e) => setTransfer({ ...transfer, memo: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder={t('Optional')} />
                    </div>
                </div>
            </Modal>
        </div>
    );
}
