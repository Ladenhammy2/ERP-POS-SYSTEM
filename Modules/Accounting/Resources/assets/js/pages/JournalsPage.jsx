import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Eye, Undo2, CheckCircle2, Trash2 } from 'lucide-react';
import {
    DataTable, FilterDropdown, Modal, Button,
    DeleteConfirmation, DateRangePicker, FormLabel,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useServerTable,
    BRANCH_FILTER,
} from '@shared';
import JournalFormPage from './JournalFormPage';
import { canImplied, canExact } from '../permissions';

const SOURCE_OPTIONS = [
    { value: 'pos_sale', label: 'POS Sale' },
    { value: 'pos_sale_payment', label: 'Sale Payment' },
    { value: 'sales_return', label: 'Sales Return' },
    { value: 'goods_received', label: 'Goods Received' },
    { value: 'purchase_payment', label: 'Purchase Payment' },
    { value: 'expense', label: 'Expense' },
    { value: 'expense_payment', label: 'Expense Payment' },
    { value: 'stock_adjustment', label: 'Stock Adjustment' },
    { value: 'payslip_accrual', label: 'Payroll Accrual' },
    { value: 'payslip_payment', label: 'Payroll Payment' },
    { value: 'fund_transfer', label: 'Fund Transfer' },
    { value: 'opening_balance', label: 'Opening Balance' },
    { value: 'manual_journal', label: 'Manual Journal' },
    { value: 'journal_reversal', label: 'Reversal' },
];

const STATUS_BADGE = {
    draft: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    posted: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    voided: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
};

export default function JournalsPage({ permissions = [] }) {
    const toast = useToast();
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
    const [sourceFilter, setSourceFilter] = useState('');
    const [accountFilter, setAccountFilter] = useState('');

    const [view, setView] = useState('list'); // list | create
    const [detail, setDetail] = useState(null);
    const [voiding, setVoiding] = useState(null);
    const [voidReason, setVoidReason] = useState('');
    const [voidSaving, setVoidSaving] = useState(false);
    const [discarding, setDiscarding] = useState(null);

    const fetchAccounts = useCallback(() => {
        axios.get('accounting/api/accounts')
            .then((res) => setAccounts(res.data.data || []))
            .catch(() => {});
    }, []);

    const journalsTable = useServerTable('accounting/api/journals', {
        baseParams: {
            from: from || undefined,
            to: to || undefined,
            status: statusFilter || undefined,
            source_type: sourceFilter || undefined,
            account_id: accountFilter || undefined,
        },
        defaultSort: 'entry_date',
        defaultDir: 'desc',
    });

    useEffect(() => { fetchAccounts(); }, [fetchAccounts]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'status', label: 'Status', options: [{ value: 'draft', label: 'Draft (awaiting approval)' }, { value: 'posted', label: 'Posted' }, { value: 'voided', label: 'Voided' }] },
        { key: 'source_type', label: 'Source', options: SOURCE_OPTIONS },
        { key: 'account_id', label: 'Account', options: accounts.map((a) => ({ value: String(a.id), label: `${a.account_number} — ${a.name}` })) },
    ], [accounts]);

    const filterValues = useMemo(() => ({
        status: statusFilter,
        source_type: sourceFilter,
        account_id: accountFilter ? String(accountFilter) : '',
    }), [statusFilter, sourceFilter, accountFilter]);

    const handleFilterChange = useCallback((values) => {
        setStatusFilter(values.status ?? '');
        setSourceFilter(values.source_type || '');
        setAccountFilter(values.account_id || '');
    }, []);

    const openDetail = (row) => {
        axios.get(`accounting/api/journals/${row.id}`)
            .then((res) => setDetail(res.data.data))
            .catch(() => toast.error('Failed to load journal'));
    };

    const columns = useMemo(() => [
        { key: 'journal_no', label: 'Journal #', sortable: true, render: (r) => <span className="font-mono font-medium whitespace-nowrap">{r.journal_no}</span> },
        { key: 'entry_date', label: 'Date', sortable: true, format: 'date' },
        { key: 'source_type', label: 'Source', sortable: true, render: (r) => <span className="text-xs whitespace-nowrap capitalize">{(r.source_type || 'manual').replace(/_/g, ' ')}</span> },
        { key: 'reference_number', label: 'Reference', render: (r) => <span className="text-xs font-mono whitespace-nowrap">{r.reference_number || '—'}</span> },
        { key: 'memo', label: 'Memo', render: (r) => <span className="text-xs text-slate-500">{r.memo || '—'}</span> },
        { key: 'total_debit', label: 'Debit', className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.lines?.reduce((s, l) => s + parseFloat(l.debit || 0), 0) ?? 0, currencyCode)}</span> },
        { key: 'total_credit', label: 'Credit', className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.lines?.reduce((s, l) => s + parseFloat(l.credit || 0), 0) ?? 0, currencyCode)}</span> },
        { key: 'status', label: 'Status', sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{r.status}</span>
        ) },
        { key: 'creator', label: 'Created By', render: (r) => <span className="text-xs whitespace-nowrap">{r.creator?.name || '—'}</span> },
    ], [formatCurrency, currencyCode]);

    const approveJournal = (r) => {
        axios.post(`accounting/api/journals/${r.id}/approve`)
            .then((res) => { toast.success(res.data.message); journalsTable.refresh(); setDetail(null); })
            .catch((err) => toast.error(err.response?.data?.message || 'Failed to approve journal'));
    };

    const rowActions = useMemo(() => [
        { label: 'View', icon: Eye, onClick: (r) => openDetail(r) },
        ...(canApprove ? [{ label: 'Approve & Post', icon: CheckCircle2, show: (r) => r.status === 'draft', onClick: (r) => approveJournal(r) }] : []),
        ...(canCreate ? [{ label: 'Discard Draft', icon: Trash2, danger: true, show: (r) => r.status === 'draft', onClick: (r) => setDiscarding(r) }] : []),
        ...(canVoid ? [{ label: 'Void', icon: Undo2, danger: true, show: (r) => r.status === 'posted', onClick: (r) => { setVoidReason(''); setVoiding(r); } }] : []),
    ], [canApprove, canCreate, canVoid]);

    const totals = useMemo(() => ({
        total_debit: (rows) => formatCurrency(rows.reduce((s, r) => s + (r.lines?.reduce((a, l) => a + parseFloat(l.debit || 0), 0) || 0), 0), currencyCode),
        total_credit: (rows) => formatCurrency(rows.reduce((s, r) => s + (r.lines?.reduce((a, l) => a + parseFloat(l.credit || 0), 0) || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    if (view === 'create') {
        return (
            <JournalFormPage
                accounts={accounts}
                onBack={() => setView('list')}
                onPosted={() => { setView('list'); journalsTable.refresh(); }}
            />
        );
    }

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Journal Entries</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">Posted journals are immutable — corrections are made by voiding, which posts a reversal</p>
                </div>
                {canCreate && (
                    <Button icon={Plus} onClick={() => setView('create')}>New Journal</Button>
                )}
            </div>

            <FilterDropdown variant="section" storageKey="accounting:journal-filters" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            <DataTable
                title="Journal Entries"
                columns={columns}
                {...journalsTable.tableProps}
                filterValues={filterValues}
                onFilterChange={handleFilterChange}
                searchable
                exportable
                permissions={permissions}
                exportFilename="journals"
                emptyMessage="No journal entries yet — POS sales, purchases and expenses post here automatically."
                rowActions={rowActions}
                totals={totals}
                showAddedOn={false}
                onRowClick={(r) => openDetail(r)}
                actions={<DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />}
            />

            {/* Journal detail */}
            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={detail ? `Journal ${detail.journal_no}` : ''} size="xl">
                {detail && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                            <div><div className="text-xs text-slate-400">Date</div><div className="font-medium">{formatDate(detail.entry_date)}</div></div>
                            <div><div className="text-xs text-slate-400">Source</div><div className="font-medium capitalize">{(detail.source_type || 'manual').replace(/_/g, ' ')}</div></div>
                            <div><div className="text-xs text-slate-400">Reference</div><div className="font-medium font-mono">{detail.reference_number || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">Status</div><div className="font-medium capitalize">{detail.status}{detail.reversalJournal ? ` → ${detail.reversalJournal.journal_no}` : ''}</div></div>
                        </div>
                        {detail.memo && <p className="text-sm text-slate-500">{detail.memo}</p>}
                        {detail.currency_code && (
                            <div className="text-xs px-3 py-2 rounded-lg bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300">
                                FX capture — document total {detail.currency_code} {parseFloat(detail.foreign_amount).toLocaleString(undefined, { minimumFractionDigits: 2 })}
                                {detail.fx_rate ? ` @ ${parseFloat(detail.fx_rate)} per 1 ${detail.currency_code} → ${currencyCode || 'base'}` : ' (conversion rate not recorded)'}
                            </div>
                        )}
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs uppercase text-slate-400 border-b border-slate-200 dark:border-slate-700">
                                    <th className="py-2">Account</th>
                                    <th className="py-2">Memo</th>
                                    <th className="py-2 text-right">Debit</th>
                                    <th className="py-2 text-right">Credit</th>
                                </tr>
                            </thead>
                            <tbody>
                                {(detail.lines || []).map((l) => (
                                    <tr key={l.id} className="border-b border-slate-100 dark:border-slate-800">
                                        <td className="py-2"><span className="font-mono text-xs">{l.account?.account_number}</span> {l.account?.name}</td>
                                        <td className="py-2 text-xs text-slate-500">{l.memo || '—'}</td>
                                        <td className="py-2 text-right font-medium">{parseFloat(l.debit) > 0 ? formatCurrency(l.debit, currencyCode) : ''}</td>
                                        <td className="py-2 text-right font-medium">{parseFloat(l.credit) > 0 ? formatCurrency(l.credit, currencyCode) : ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="font-semibold">
                                    <td className="py-2" colSpan={2}>Totals</td>
                                    <td className="py-2 text-right">{formatCurrency((detail.lines || []).reduce((s, l) => s + parseFloat(l.debit || 0), 0), currencyCode)}</td>
                                    <td className="py-2 text-right">{formatCurrency((detail.lines || []).reduce((s, l) => s + parseFloat(l.credit || 0), 0), currencyCode)}</td>
                                </tr>
                            </tfoot>
                        </table>
                        {(canApprove || canCreate) && detail.status === 'draft' && (
                            <div className="flex justify-end gap-2">
                                {canCreate && <Button variant="danger_outline" icon={Trash2} onClick={() => { setDiscarding(detail); setDetail(null); }}>Discard Draft</Button>}
                                {canApprove && <Button icon={CheckCircle2} onClick={() => approveJournal(detail)}>Approve &amp; Post</Button>}
                            </div>
                        )}
                        {canVoid && detail.status === 'posted' && (
                            <div className="flex justify-end">
                                <Button variant="danger_outline" icon={Undo2} onClick={() => { setVoidReason(''); setVoiding(detail); setDetail(null); }}>Void via Reversal</Button>
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            {/* Void — reason is mandatory and stored with who/when */}
            <Modal
                isOpen={!!voiding}
                onClose={() => setVoiding(null)}
                title={voiding ? `Void ${voiding.journal_no}` : ''}
                size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setVoiding(null)}>Cancel</Button>
                        <Button variant="danger" icon={Undo2} loading={voidSaving} disabled={voidReason.trim().length < 5}
                            onClick={() => {
                                setVoidSaving(true);
                                axios.post(`accounting/api/journals/${voiding.id}/void`, { reason: voidReason.trim() })
                                    .then((res) => { toast.success(res.data.message); setVoiding(null); journalsTable.refresh(); })
                                    .catch((err) => toast.error(err.response?.data?.message || 'Failed to void journal'))
                                    .finally(() => setVoidSaving(false));
                            }}>Void via Reversal</Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        A reversal journal will be posted — the original entry is preserved for audit. The reason is stored with who and when.
                    </p>
                    <div>
                        <FormLabel required>Reason for voiding</FormLabel>
                        <textarea
                            value={voidReason}
                            onChange={(e) => setVoidReason(e.target.value)}
                            rows={3}
                            minLength={5}
                            maxLength={500}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder="e.g. Duplicate entry booked in error"
                        />
                    </div>
                </div>
            </Modal>

            {/* Discard-draft confirmation */}
            <DeleteConfirmation
                isOpen={!!discarding}
                onClose={() => setDiscarding(null)}
                onConfirm={() => {
                    axios.delete(`accounting/api/journals/${discarding.id}`)
                        .then((res) => { toast.success(res.data.message); setDiscarding(null); journalsTable.refresh(); })
                        .catch((err) => toast.error(err.response?.data?.message || 'Failed to discard draft'));
                }}
                title="Discard Draft"
                message={`Discard draft ${discarding?.journal_no}? It never posted to the ledger — no accounting effect.`}
            />
        </div>
    );
}
