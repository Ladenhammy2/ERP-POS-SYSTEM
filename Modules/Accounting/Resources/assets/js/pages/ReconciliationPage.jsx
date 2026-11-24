import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import {
    Plus, ArrowLeft, Link2, Unlink, CheckCircle2, Zap, Upload, Trash2,
    ChevronDown, ChevronRight, BookOpen, Search, X,
} from 'lucide-react';
import { canImplied } from '../permissions';
import {
    DataTable, Modal, Button, FormLabel, AsyncSelect, DateChooser,
    DeleteConfirmation, FilterDropdown,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast, useServerTable, useT,
} from '@shared';

const TIE = 0.01;

export default function ReconciliationPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const SOURCES = [
        { value: 'bank', label: t('Bank statement') },
        { value: 'mobile_money', label: t('Mobile money') },
        { value: 'cash', label: t('Cash count') },
        { value: 'other', label: t('Other') },
    ];
    const LINE_STATUS = {
        open: { label: t('open'), cls: 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' },
        partial: { label: t('partial'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
        matched: { label: t('matched'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
        booked: { label: t('booked'), cls: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    };
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const canCreate = canImplied(permissions, 'journals.create');

    const [accounts, setAccounts] = useState([]);
    const [contraAccounts, setContraAccounts] = useState([]);

    const [view, setView] = useState('list'); // list | detail
    const [detail, setDetail] = useState(null); // {statement, candidate_journal_lines, summary}
    const [closing, setClosing] = useState('');

    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState({ account_id: '', period_start: '', period_end: '', opening_balance: '', closing_balance: '', source: 'bank' });
    const [statusFilter, setStatusFilter] = useState('');
    const [accountFilter, setAccountFilter] = useState('');

    const [importing, setImporting] = useState(false);
    const [csv, setCsv] = useState('');
    const [allowDupes, setAllowDupes] = useState(false);
    const [matchFor, setMatchFor] = useState(null);   // line object being matched
    const [picked, setPicked] = useState({});          // journal_line_id -> true
    const [pickSearch, setPickSearch] = useState('');
    const [writeOffFor, setWriteOffFor] = useState(null);
    const [woForm, setWoForm] = useState({ account_id: '', memo: '', entry_date: '' });
    const [deleting, setDeleting] = useState(null);
    const [deletingLine, setDeletingLine] = useState(null);
    const [expanded, setExpanded] = useState({});
    const [busy, setBusy] = useState(false);

    const table = useServerTable('accounting/api/reconciliations', {
        baseParams: { status: statusFilter || undefined, account_id: accountFilter || undefined },
        defaultSort: 'period_end',
        defaultDir: 'desc',
    });

    const fetchAccounts = useCallback(() => {
        axios.get('accounting/api/payment-accounts')
            .then((res) => setAccounts(res.data.data || res.data || []))
            .catch(() => {});
        axios.get('accounting/api/accounts', { params: { is_active: 1 } })
            .then((res) => setContraAccounts(res.data.data || []))
            .catch(() => {});
    }, []);

    useEffect(() => { fetchAccounts(); }, [fetchAccounts]);

    const fetchDetail = useCallback((id) => {
        axios.get(`accounting/api/reconciliations/${id}`)
            .then((res) => {
                setDetail(res.data.data);
                setClosing(res.data.data?.statement?.closing_balance ?? '');
                setExpanded({});
            })
            .catch(() => toast.error(t('Failed to load statement')));
    }, [toast]);

    const openDetail = (row) => { setView('detail'); fetchDetail(row.id); };
    const backToList = () => { setView('list'); setDetail(null); table.refresh(); };

    const filterConfig = useMemo(() => [
        { key: 'status', label: t('Status'), options: [{ value: 'open', label: t('Open') }, { value: 'confirmed', label: t('Confirmed') }] },
        { key: 'account_id', label: t('Account'), options: accounts.map((a) => ({ value: String(a.id), label: `${a.account_number} — ${a.name}` })) },
    ], [accounts]);
    const filterValues = useMemo(() => ({ status: statusFilter, account_id: accountFilter ? String(accountFilter) : '' }), [statusFilter, accountFilter]);
    const handleFilterChange = useCallback((values) => {
        setStatusFilter(values.status ?? '');
        setAccountFilter(values.account_id || '');
    }, []);

    const createStatement = () => {
        setBusy(true);
        axios.post('accounting/api/reconciliations', {
            ...form,
            opening_balance: parseFloat(form.opening_balance),
            closing_balance: form.closing_balance === '' ? null : parseFloat(form.closing_balance),
        })
            .then((res) => { toast.success(t('Statement created')); setCreating(false); setView('detail'); fetchDetail(res.data.data.id); table.refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to create statement')))
            .finally(() => setBusy(false));
    };

    const refresh = () => fetchDetail(detail.statement.id);

    const importCsv = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/lines`, { csv, allow_duplicates: allowDupes })
            .then((res) => {
                toast.success(res.data.message);
                (res.data.errors || []).slice(0, 5).forEach((e) => toast.error(e));
                (res.data.duplicates || []).slice(0, 3).forEach((d) => toast.info ? toast.info(t('{ref} skipped (duplicate)', { ref: d })) : null);
                setImporting(false); setCsv(''); setAllowDupes(false); refresh();
            })
            .catch((err) => toast.error(err.response?.data?.message || t('Import failed')))
            .finally(() => setBusy(false));
    };

    const autoMatch = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/auto-match`)
            .then((res) => { toast.success(res.data.message); refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Auto-match failed')))
            .finally(() => setBusy(false));
    };

    const submitMatch = () => {
        const ids = Object.keys(picked).filter((k) => picked[k]).map(Number);
        if (!ids.length || !matchFor) return;
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/match`, { recon_line_id: matchFor.id, journal_line_ids: ids })
            .then((res) => { toast.success(res.data.message); setMatchFor(null); setPicked({}); refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Match failed')))
            .finally(() => setBusy(false));
    };

    const unmatch = (line, matchId = null) => {
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/unmatch`, { recon_line_id: line.id, match_id: matchId })
            .then(() => refresh())
            .catch((err) => toast.error(err.response?.data?.message || t('Unmatch failed')));
    };

    const submitWriteOff = () => {
        if (!woForm.account_id || !writeOffFor) return;
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/lines/${writeOffFor.id}/write-off`, woForm)
            .then((res) => { toast.success(res.data.message); setWriteOffFor(null); setWoForm({ account_id: '', memo: '', entry_date: '' }); refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Write-off failed')))
            .finally(() => setBusy(false));
    };

    const unbook = (line) => {
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/lines/${line.id}/unbook`)
            .then((res) => { toast.success(res.data.message); refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Unbook failed')));
    };

    const confirmStatement = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/confirm`, { closing_balance: parseFloat(closing) })
            .then((res) => { toast.success(res.data.message); refresh(); table.refresh(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Confirm failed')))
            .finally(() => setBusy(false));
    };

    // ── List view ────────────────────────────────────────────────────
    if (view === 'list') {
        const columns = [
            { key: 'account', label: t('Account'), render: (r) => <span className="font-medium whitespace-nowrap">{r.account?.account_number} {r.account?.name}</span> },
            { key: 'period_start', label: t('Period'), sortable: true, render: (r) => <span className="text-slate-500 whitespace-nowrap">{formatDate(r.period_start)} — {formatDate(r.period_end)}</span> },
            { key: 'source', label: t('Source'), render: (r) => <span className="capitalize">{t((r.source || '').replace('_', ' '))}</span> },
            { key: 'opening_balance', label: t('Opening'), sortable: true, className: 'text-right', render: (r) => formatCurrency(r.opening_balance, currencyCode) },
            { key: 'closing_balance', label: t('Closing'), sortable: true, className: 'text-right', render: (r) => r.closing_balance != null ? formatCurrency(r.closing_balance, currencyCode) : '—' },
            { key: 'resolved', label: t('Resolved'), className: 'text-right', render: (r) => <span className={r.resolved_lines_count === r.lines_count && r.lines_count > 0 ? 'text-green-600 font-medium' : ''}>{r.resolved_lines_count ?? 0}/{r.lines_count ?? 0}</span> },
            { key: 'status', label: t('Status'), sortable: true, render: (r) => (
                <span className={`px-2 py-0.5 rounded-full text-xs capitalize ${r.status === 'confirmed' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400'}`}>{r.status === 'confirmed' ? t('confirmed') : t('open')}</span>
            ) },
        ];

        const rowActions = canCreate ? [
            { label: t('Delete'), icon: Trash2, danger: true, show: (r) => r.status !== 'confirmed', onClick: (r) => setDeleting(r) },
        ] : [];

        return (
            <div className="space-y-5">
                <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                    <div>
                        <h2 className="text-lg font-semibold text-slate-800 dark:text-white">{t('Statement Reconciliation')}</h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400">{t('Match bank / mobile-money statement lines to posted journal lines on payment accounts — or write off what the ledger never saw')}</p>
                    </div>
                    {canCreate && <Button icon={Plus} onClick={() => { setForm({ account_id: '', period_start: '', period_end: '', opening_balance: '', closing_balance: '', source: 'bank' }); setCreating(true); }}>{t('New Statement')}</Button>}
                </div>

                <FilterDropdown variant="section" storageKey="accounting:recon-filters" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

                <DataTable
                    title={t('Statements')}
                    columns={columns}
                    {...table.tableProps}
                    filterValues={filterValues}
                    onFilterChange={handleFilterChange}
                    searchable
                    permissions={permissions}
                    emptyMessage={t('No statements yet — create one to start reconciling.')}
                    rowActions={rowActions}
                    onRowClick={openDetail}
                />

                <Modal isOpen={creating} onClose={() => setCreating(false)} title={t('New Statement')} size="md"
                    footer={
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" onClick={() => setCreating(false)}>{t('Cancel')}</Button>
                            <Button onClick={createStatement} loading={busy}
                                disabled={!form.account_id || !form.period_start || !form.period_end || form.opening_balance === ''}>{t('Create')}</Button>
                        </div>
                    }>
                    <div className="space-y-4">
                        <div>
                            <FormLabel required>{t('Payment account')}</FormLabel>
                            <AsyncSelect value={form.account_id} onChange={(v) => setForm({ ...form, account_id: v })}
                                options={accounts} valueKey="id" itemLabel={(a) => `${a.account_number} — ${a.name}`} placeholder={t('Select account')} />
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div><FormLabel required>{t('Period start')}</FormLabel><DateChooser value={form.period_start} onChange={(v) => setForm({ ...form, period_start: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" /></div>
                            <div><FormLabel required>{t('Period end')}</FormLabel><DateChooser value={form.period_end} onChange={(v) => setForm({ ...form, period_end: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" /></div>
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <FormLabel required>{t('Opening balance')}</FormLabel>
                                <input type="number" step="0.01" value={form.opening_balance} onChange={(e) => setForm({ ...form, opening_balance: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                            </div>
                            <div>
                                <FormLabel>{t('Closing balance')}</FormLabel>
                                <input type="number" step="0.01" value={form.closing_balance} onChange={(e) => setForm({ ...form, closing_balance: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder={t('Fill at confirm time')} />
                            </div>
                        </div>
                        <div>
                            <FormLabel required>{t('Source')}</FormLabel>
                            <select value={form.source} onChange={(e) => setForm({ ...form, source: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm">
                                {SOURCES.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
                            </select>
                        </div>
                    </div>
                </Modal>

                <DeleteConfirmation
                    isOpen={!!deleting}
                    onClose={() => setDeleting(null)}
                    onConfirm={() => {
                        axios.delete(`accounting/api/reconciliations/${deleting.id}`)
                            .then(() => { toast.success(t('Statement deleted')); setDeleting(null); table.refresh(); })
                            .catch((err) => toast.error(err.response?.data?.message || t('Delete failed')));
                    }}
                    title={t('Delete Statement')}
                    message={t('Delete statement #{id}? Its imported lines and matches go with it — journal entries are untouched.', { id: deleting?.id })}
                />
            </div>
        );
    }

    // ── Detail workbench ─────────────────────────────────────────────
    if (!detail) {
        return <div className="py-12 text-center text-slate-400 text-sm">{t('Loading statement…')}</div>;
    }

    const s = detail.statement;
    const lines = s.lines || [];
    const summary = detail.summary || {};
    const open = s.status !== 'confirmed';
    const closingNum = closing === '' ? null : parseFloat(closing);
    // QB difference: declared closing − (opening + Σ resolved lines) → 0 when done.
    const opening = parseFloat(s.opening_balance || 0);
    const cleared = summary.cleared_amount ?? 0;
    const liveDifference = closingNum !== null ? closingNum - (opening + cleared) : null;
    // The confirm gate uses the server's basis: closing vs opening + Σ ALL lines.
    const expected = summary.expected_closing ?? null;
    const expectedDiff = closingNum !== null && expected !== null ? closingNum - expected : null;
    const canConfirm = open && canCreate && expectedDiff !== null && Math.abs(expectedDiff) <= TIE && (summary.unresolved ?? 1) === 0;

    const candidatesFor = (line) => {
        const inflow = parseFloat(line.amount) > 0;
        const dir = (detail.candidate_journal_lines || []).filter((j) => inflow ? parseFloat(j.debit) > 0 : parseFloat(j.credit) > 0);
        const term = pickSearch.trim().toLowerCase();
        if (!term) return dir;
        return dir.filter((j) => [j.journal_no, j.memo, j.entry_date].some((v) => String(v || '').toLowerCase().includes(term)));
    };

    const pickedSum = matchFor
        ? (detail.candidate_journal_lines || []).filter((j) => picked[j.id])
            .reduce((sum, j) => sum + parseFloat(parseFloat(matchFor.amount) > 0 ? j.debit : j.credit || 0), 0)
        : 0;
    const needed = matchFor ? Math.abs(parseFloat(matchFor.amount)) - (matchFor.covered_amount || 0) : 0;

    const woOptions = contraAccounts.filter((a) =>
        a.id !== s.account_id
        && !a.is_payment_account
        && a.account_sub_type && !String(a.account_sub_type).endsWith('_group'));

    const toggle = (id) => setExpanded((e) => ({ ...e, [id]: !e[id] }));

    return (
        <div className="space-y-5">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h2 className="text-lg font-semibold text-slate-800 dark:text-white">
                        {s.account?.account_number} {s.account?.name} · {formatDate(s.period_start)} — {formatDate(s.period_end)}
                        <span className={`ml-3 px-2 py-0.5 rounded-full text-xs ${open ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'}`}>{s.status === 'confirmed' ? t('confirmed') : t('open')}</span>
                    </h2>
                    <p className="text-sm text-slate-500 dark:text-slate-400 capitalize">{t('{source} statement', { source: SOURCES.find((x) => x.value === s.source)?.label || (s.source || '').replace('_', ' ') })}{open && ` · ${t('{n} unmatched journal line(s) still open', { n: summary.unmatched_journal_lines ?? 0 })}`}</p>
                </div>
                <div className="flex gap-2">
                    <Button variant="secondary" icon={ArrowLeft} onClick={backToList}>{t('Back')}</Button>
                    {open && canCreate && (
                        <>
                            <Button variant="outline" icon={Upload} onClick={() => setImporting(true)}>{t('Import')}</Button>
                            <Button variant="outline" icon={Zap} onClick={autoMatch} loading={busy} disabled={!lines.length}>{t('Auto-match')}</Button>
                        </>
                    )}
                </div>
            </div>

            {/* QB cleared-balance dashboard — the whole state in four numbers */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
                    <div className="text-xs text-slate-400">{t('Ending balance')}</div>
                    <div className="font-semibold">{closingNum !== null ? formatCurrency(closingNum, currencyCode) : (s.closing_balance != null ? formatCurrency(s.closing_balance, currencyCode) : '—')}</div>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
                    <div className="text-xs text-slate-400">{t('Cleared (resolved)')}</div>
                    <div className="font-semibold">{formatCurrency(opening + cleared, currencyCode)}</div>
                    <div className="text-xs text-slate-400">{t('opening {amt}', { amt: formatCurrency(opening, currencyCode) })} + {formatCurrency(cleared, currencyCode)}</div>
                </div>
                <div className={`bg-white dark:bg-slate-900 rounded-xl border p-3 ${liveDifference !== null && Math.abs(liveDifference) <= TIE ? 'border-green-300 dark:border-green-800' : 'border-slate-200 dark:border-slate-800'}`}>
                    <div className="text-xs text-slate-400">{t('Difference')}</div>
                    <div className={`font-semibold ${liveDifference !== null && Math.abs(liveDifference) <= TIE ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>
                        {liveDifference === null ? '—' : formatCurrency(liveDifference, currencyCode)}
                    </div>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
                    <div className="text-xs text-slate-400">{t('Lines resolved')}</div>
                    <div className="font-semibold">{summary.resolved ?? 0}/{summary.lines ?? 0}</div>
                    <div className="text-xs text-slate-400">{summary.open ? `${summary.open} ${t('open')}` : ''}{summary.partial ? ` · ${summary.partial} ${t('partial')}` : ''}{summary.booked ? ` · ${summary.booked} ${t('booked')}` : ''}</div>
                </div>
            </div>
            {lines.length > 0 && (
                <div className="h-1.5 rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden">
                    <div className="h-full bg-green-500 transition-all" style={{ width: `${summary.lines ? Math.round((summary.resolved / summary.lines) * 100) : 0}%` }} />
                </div>
            )}

            {/* Statement lines */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <table className="w-full text-sm">
                    <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                        <tr>
                            <th className="px-2 py-2 w-8"></th>
                            <th className="px-4 py-2 text-left">{t('Date')}</th>
                            <th className="px-4 py-2 text-left">{t('Description')}</th>
                            <th className="px-4 py-2 text-left">{t('Reference')}</th>
                            <th className="px-4 py-2 text-right">{t('Amount')}</th>
                            <th className="px-4 py-2 text-right">{t('Covered')}</th>
                            <th className="px-4 py-2 text-left">{t('Status')}</th>
                            {open && <th className="px-4 py-2 text-right w-72">{t('Action')}</th>}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {lines.map((l) => {
                            const resolved = !!l.resolved;
                            const covered = l.covered_amount || 0;
                            const isBooked = l.status === 'booked';
                            const isOpen = expanded[l.id];
                            return (
                                <React.Fragment key={l.id}>
                                    <tr className="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                        <td className="px-2 py-2 text-center">
                                            <button onClick={() => toggle(l.id)} className="text-slate-400 hover:text-slate-600">
                                                {isOpen ? <ChevronDown className="w-4 h-4" /> : <ChevronRight className="w-4 h-4" />}
                                            </button>
                                        </td>
                                        <td className="px-4 py-2 text-slate-500 whitespace-nowrap">{formatDate(l.line_date)}</td>
                                        <td className="px-4 py-2">{l.description || '—'}</td>
                                        <td className="px-4 py-2 text-slate-500 font-mono text-xs">{l.reference || '—'}</td>
                                        <td className={`px-4 py-2 text-right font-medium whitespace-nowrap ${parseFloat(l.amount) < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                            {formatCurrency(l.amount, currencyCode)}
                                        </td>
                                        <td className={`px-4 py-2 text-right whitespace-nowrap ${resolved ? 'text-green-600' : 'text-slate-500'}`}>
                                            {isBooked ? '—' : `${formatCurrency(covered, currencyCode)} / ${formatCurrency(Math.abs(parseFloat(l.amount)), currencyCode)}`}
                                        </td>
                                        <td className="px-4 py-2">
                                            <span className={`text-xs px-2 py-0.5 rounded-full ${LINE_STATUS[l.status]?.cls || LINE_STATUS.open.cls}`}>
                                                {isBooked ? `${LINE_STATUS.booked.label} · ${l.booked_journal?.journal_no || ''}` : LINE_STATUS[l.status]?.label || l.status}
                                            </span>
                                        </td>
                                        {open && (
                                            <td className="px-4 py-2 text-right whitespace-nowrap">
                                                {canCreate && !isBooked && !resolved && (
                                                    <button onClick={() => { setMatchFor(l); setPicked({}); setPickSearch(''); }} className="inline-flex items-center gap-1 px-2 py-1 text-xs text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800 rounded-lg mr-1"><Link2 className="w-3 h-3" />{t('Match')}</button>
                                                )}
                                                {canCreate && !isBooked && (
                                                    <button onClick={() => { setWriteOffFor(l); setWoForm({ account_id: '', memo: l.description || '', entry_date: l.line_date }); }} className="inline-flex items-center gap-1 px-2 py-1 text-xs text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-slate-700 rounded-lg mr-1"><BookOpen className="w-3 h-3" />{t('Write-off')}</button>
                                                )}
                                                {canCreate && (l.matches || []).length > 0 && (
                                                    <button onClick={() => unmatch(l)} className="inline-flex items-center gap-1 px-2 py-1 text-xs text-slate-500 hover:text-red-500 mr-1"><Unlink className="w-3 h-3" /></button>
                                                )}
                                                {canCreate && !isBooked && (
                                                    <button onClick={() => setDeletingLine(l)} className="inline-flex items-center px-1 py-1 text-xs text-slate-400 hover:text-red-500"><Trash2 className="w-3 h-3" /></button>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                    {isOpen && (
                                        <tr className="bg-slate-50/60 dark:bg-slate-800/30">
                                            <td></td>
                                            <td colSpan={open ? 7 : 7} className="px-4 py-2">
                                                {(l.matches || []).length === 0 && !isBooked && (
                                                    <span className="text-xs text-slate-400">{t('No journal lines attached yet.')}</span>
                                                )}
                                                {(l.matches || []).map((m) => (
                                                    <div key={m.id} className="flex items-center gap-3 text-xs py-1">
                                                        <span className="font-mono font-medium">{m.journal_line?.journal?.journal_no || '—'}</span>
                                                        <span className="text-slate-500">{m.journal_line?.journal?.entry_date ? formatDate(m.journal_line.journal.entry_date) : ''}</span>
                                                        <span className="font-medium">{formatCurrency(parseFloat(l.amount) > 0 ? m.journal_line?.debit : m.journal_line?.credit, currencyCode)}</span>
                                                        <span className="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-700 text-slate-500 dark:text-slate-300">{m.match_type}</span>
                                                        {m.journal_line?.journal?.status === 'voided' && (
                                                            <span className="px-1.5 py-0.5 rounded bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-400">{t('journal voided')}</span>
                                                        )}
                                                        {open && canCreate && (
                                                            <button onClick={() => unmatch(l, m.id)} className="text-slate-400 hover:text-red-500"><X className="w-3 h-3" /></button>
                                                        )}
                                                    </div>
                                                ))}
                                                {isBooked && l.booked_journal && (
                                                    <div className="flex items-center gap-3 text-xs py-1">
                                                        <span>{t('Booked to journal')} <span className="font-mono font-medium">{l.booked_journal.journal_no}</span></span>
                                                        <span className={`px-1.5 py-0.5 rounded ${l.booked_journal.status === 'draft' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' : l.booked_journal.status === 'posted' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-red-100 text-red-600'}`}>
                                                            {l.booked_journal.status === 'draft' ? t('awaiting approval') : t(l.booked_journal.status)}
                                                        </span>
                                                        {open && canCreate && l.booked_journal.status === 'draft' && (
                                                            <button onClick={() => unbook(l)} className="text-slate-400 hover:text-red-500 underline">{t('unbook')}</button>
                                                        )}
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    )}
                                </React.Fragment>
                            );
                        })}
                        {lines.length === 0 && (
                            <tr><td colSpan={open ? 8 : 7} className="px-4 py-8 text-center text-slate-400">{t('No lines yet — import a CSV to start.')}</td></tr>
                        )}
                    </tbody>
                </table>
            </div>

            {/* Confirm bar — QB's "difference must be zero" gate */}
            {open && canCreate && lines.length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 flex flex-wrap items-end gap-4">
                    <div className="flex-1 min-w-56">
                        <FormLabel required>{t('Closing balance')}</FormLabel>
                        <input type="number" step="0.01" value={closing} onChange={(e) => setClosing(e.target.value)} className="mt-1 w-64 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                        <p className="mt-1 text-xs text-slate-500">
                            {t('Expected')} {formatCurrency(expected ?? 0, currencyCode)}
                            {expectedDiff !== null && (Math.abs(expectedDiff) <= TIE
                                ? <span className="text-green-600"> — {t('ties out')}</span>
                                : <span className="text-red-500"> — {t('off by {amt}', { amt: formatCurrency(expectedDiff, currencyCode) })}</span>)}
                            {(summary.unresolved ?? 0) > 0 && <span className="text-amber-600"> · {t('{n} line(s) unresolved', { n: summary.unresolved })}</span>}
                        </p>
                    </div>
                    <Button icon={CheckCircle2} onClick={confirmStatement} loading={busy} disabled={!canConfirm}>
                        {t('Confirm Statement')}
                    </Button>
                </div>
            )}

            {/* Import modal */}
            <Modal isOpen={importing} onClose={() => setImporting(false)} title={t('Import Statement Lines')} size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setImporting(false)}>{t('Cancel')}</Button>
                        <Button onClick={importCsv} loading={busy} disabled={!csv.trim()}>{t('Import')}</Button>
                    </div>
                }>
                <div className="space-y-3">
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        {t("One line per row:")} <code>date, description, amount[, reference]</code>.{' '}
                        {t('Positive amounts are money into the account, negative are money out. ISO dates always work; the company\'s own date format is accepted too. Exact duplicates are skipped — re-importing the same file is safe.')}
                    </p>
                    <input
                        type="file" accept=".csv,.txt"
                        onChange={(e) => {
                            const f = e.target.files?.[0];
                            if (!f) return;
                            const reader = new FileReader();
                            reader.onload = () => setCsv(String(reader.result || ''));
                            reader.readAsText(f);
                        }}
                        className="block w-full text-xs text-slate-500 file:mr-3 file:px-3 file:py-1.5 file:rounded-lg file:border file:border-slate-200 dark:file:border-slate-700 file:bg-white dark:file:bg-slate-800 file:text-xs"
                    />
                    <textarea
                        value={csv}
                        onChange={(e) => setCsv(e.target.value)}
                        rows={9}
                        className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono"
                        placeholder={"2026-10-01,POS deposit,1250.00,DEP-001\n2026-10-02,Bank fee,-15.00"}
                    />
                    <label className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                        <input type="checkbox" checked={allowDupes} onChange={(e) => setAllowDupes(e.target.checked)} className="rounded" />
                        {t('Import duplicate rows too (skips dedupe)')}
                    </label>
                </div>
            </Modal>

            {/* Match picker — Odoo-style: tick the journal lines that sum to the bank movement */}
            <Modal isOpen={!!matchFor} onClose={() => setMatchFor(null)} title={t('Match to Journal Lines')} size="lg"
                footer={
                    <div className="flex items-center justify-between gap-4">
                        <div className="text-xs text-slate-500">
                            {t('Selected')} <span className="font-semibold">{formatCurrency(pickedSum, currencyCode)}</span>
                            {' '}{t('of needed')} <span className="font-semibold">{formatCurrency(Math.max(needed, 0), currencyCode)}</span>
                            {matchFor && Math.abs(pickedSum - needed) <= TIE && pickedSum > 0 && <span className="text-green-600 font-medium"> — {t('exact')}</span>}
                        </div>
                        <div className="flex gap-2">
                            <Button variant="secondary" onClick={() => setMatchFor(null)}>{t('Cancel')}</Button>
                            <Button onClick={submitMatch} loading={busy} disabled={pickedSum === 0}>{t('Match Selected')}</Button>
                        </div>
                    </div>
                }>
                {matchFor && (
                    <div className="space-y-3">
                        <div className="text-xs px-3 py-2 rounded-lg bg-slate-50 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                            {t('Statement line')} <span className="font-medium">{formatDate(matchFor.line_date)}</span> · {matchFor.description || t('no description')} ·{' '}
                            <span className="font-semibold">{formatCurrency(matchFor.amount, currencyCode)}</span>
                            {(matchFor.covered_amount || 0) > 0 && <span> · {t('already covered')} {formatCurrency(matchFor.covered_amount, currencyCode)}</span>}
                        </div>
                        <div className="relative">
                            <Search className="w-4 h-4 absolute left-3 top-2.5 text-slate-400" />
                            <input value={pickSearch} onChange={(e) => setPickSearch(e.target.value)} placeholder={t('Filter by journal #, memo or date…')}
                                className="w-full pl-9 pr-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                        </div>
                        <div className="max-h-72 overflow-y-auto border border-slate-200 dark:border-slate-700 rounded-lg divide-y divide-slate-100 dark:divide-slate-800">
                            {candidatesFor(matchFor).map((j) => {
                                const amt = parseFloat(parseFloat(matchFor.amount) > 0 ? j.debit : j.credit);
                                return (
                                    <label key={j.id} className="flex items-center gap-3 px-3 py-2 text-sm hover:bg-slate-50 dark:hover:bg-slate-800/50 cursor-pointer">
                                        <input type="checkbox" checked={!!picked[j.id]} onChange={(e) => setPicked({ ...picked, [j.id]: e.target.checked })} className="rounded" />
                                        <span className="font-mono text-xs font-medium w-32">{j.journal_no}</span>
                                        <span className="text-xs text-slate-500 w-24">{formatDate(j.entry_date)}</span>
                                        <span className="text-xs text-slate-400 flex-1 truncate">{j.memo || '—'}</span>
                                        <span className="font-medium whitespace-nowrap">{formatCurrency(amt, currencyCode)}</span>
                                    </label>
                                );
                            })}
                            {candidatesFor(matchFor).length === 0 && (
                                <div className="px-4 py-8 text-center text-xs text-slate-400">{t('No unclaimed journal lines in this direction inside the match window.')}</div>
                            )}
                        </div>
                    </div>
                )}
            </Modal>

            {/* Write-off modal — the Odoo path for ledger-invisible bank movements */}
            <Modal isOpen={!!writeOffFor} onClose={() => setWriteOffFor(null)} title={t('Write Off Statement Line')} size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setWriteOffFor(null)}>{t('Cancel')}</Button>
                        <Button onClick={submitWriteOff} loading={busy} disabled={!woForm.account_id}>{t('Book as Draft Journal')}</Button>
                    </div>
                }>
                {writeOffFor && (
                    <div className="space-y-4">
                        <div className="text-xs px-3 py-2 rounded-lg bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300">
                            {formatDate(writeOffFor.line_date)} · {formatCurrency(writeOffFor.amount, currencyCode)} — {t('creates a DRAFT journal')}
                            {parseFloat(writeOffFor.amount) > 0 ? t(' crediting the contra account') : t(' debiting the contra account')};
                            {' '}{t('it posts to the ledger only after approval in Journals.')}
                        </div>
                        <div>
                            <FormLabel required>{t('Contra account')}</FormLabel>
                            <AsyncSelect value={woForm.account_id} onChange={(v) => setWoForm({ ...woForm, account_id: v })}
                                options={woOptions} valueKey="id" itemLabel={(a) => `${a.account_number} — ${a.name}`} placeholder={t('e.g. Bank Charges')} />
                        </div>
                        <div>
                            <FormLabel>{t('Entry date')}</FormLabel>
                            <DateChooser value={woForm.entry_date} onChange={(v) => setWoForm({ ...woForm, entry_date: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                            <p className="mt-1 text-xs text-slate-400">{t('Defaults to the line date — if that period is closed, pick a date in an open period.')}</p>
                        </div>
                        <div>
                            <FormLabel>{t('Memo')}</FormLabel>
                            <input value={woForm.memo} onChange={(e) => setWoForm({ ...woForm, memo: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                        </div>
                    </div>
                )}
            </Modal>

            <DeleteConfirmation
                isOpen={!!deletingLine}
                onClose={() => setDeletingLine(null)}
                onConfirm={() => {
                    axios.delete(`accounting/api/reconciliations/${detail.statement.id}/lines/${deletingLine.id}`)
                        .then(() => { toast.success(t('Line removed')); setDeletingLine(null); refresh(); })
                        .catch((err) => toast.error(err.response?.data?.message || t('Delete failed')));
                }}
                title={t('Delete Statement Line')}
                message={t('Remove this line and its matches? Journal entries are untouched.')}
            />
        </div>
    );
}
