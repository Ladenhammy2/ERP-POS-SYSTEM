import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Plus, ArrowLeft, Link2, Unlink, CheckCircle2, Zap, Upload } from 'lucide-react';
import { canImplied } from '../permissions';
import {
    DataTable, Modal, Button, FormLabel, AsyncSelect, DateChooser, DeleteConfirmation,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast,
} from '@shared';

const SOURCES = [
    { value: 'bank', label: 'Bank statement' },
    { value: 'mobile_money', label: 'Mobile money' },
    { value: 'cash', label: 'Cash count' },
    { value: 'other', label: 'Other' },
];

export default function ReconciliationPage({ permissions = [] }) {
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const canCreate = canImplied(permissions, 'journals.create');

    const [accounts, setAccounts] = useState([]);
    const [list, setList] = useState([]);
    const [loading, setLoading] = useState(false);
    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState({ account_id: '', period_start: '', period_end: '', opening_balance: '', closing_balance: '', source: 'bank' });
    const [detail, setDetail] = useState(null);
    const [importing, setImporting] = useState(false);
    const [csv, setCsv] = useState('');
    const [matchPick, setMatchPick] = useState({}); // recon_line_id -> journal_line_id
    const [closing, setClosing] = useState('');
    const [deleting, setDeleting] = useState(null);
    const [busy, setBusy] = useState(false);

    const fetchAccounts = useCallback(() => {
        axios.get('accounting/api/payment-accounts')
            .then((res) => setAccounts(res.data.data || res.data || []))
            .catch(() => {});
    }, []);

    const fetchList = useCallback(() => {
        setLoading(true);
        axios.get('accounting/api/reconciliations')
            .then((res) => setList(res.data.data || []))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    const fetchDetail = useCallback((id) => {
        axios.get(`accounting/api/reconciliations/${id}`)
            .then((res) => {
                setDetail(res.data.data);
                setClosing(res.data.data?.statement?.closing_balance ?? '');
            })
            .catch(() => {});
    }, []);

    useEffect(() => { fetchAccounts(); fetchList(); }, [fetchAccounts, fetchList]);

    const createStatement = () => {
        setBusy(true);
        axios.post('accounting/api/reconciliations', {
            ...form,
            opening_balance: parseFloat(form.opening_balance),
            closing_balance: form.closing_balance === '' ? null : parseFloat(form.closing_balance),
        })
            .then((res) => { toast.success('Statement created'); setCreating(false); fetchList(); fetchDetail(res.data.data.id); })
            .catch((err) => toast.error(err.response?.data?.message || 'Failed to create statement'))
            .finally(() => setBusy(false));
    };

    const importCsv = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/lines`, { csv })
            .then((res) => {
                toast.success(res.data.message);
                (res.data.errors || []).slice(0, 5).forEach((e) => toast.error(e));
                setImporting(false); setCsv(''); fetchDetail(detail.statement.id);
            })
            .catch((err) => toast.error(err.response?.data?.message || 'Import failed'))
            .finally(() => setBusy(false));
    };

    const autoMatch = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/auto-match`)
            .then((res) => { toast.success(res.data.message); fetchDetail(detail.statement.id); })
            .catch((err) => toast.error(err.response?.data?.message || 'Auto-match failed'))
            .finally(() => setBusy(false));
    };

    const manualMatch = (lineId) => {
        const jl = matchPick[lineId];
        if (!jl) return;
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/match`, { recon_line_id: lineId, journal_line_id: jl })
            .then(() => fetchDetail(detail.statement.id))
            .catch((err) => toast.error(err.response?.data?.message || 'Match failed'));
    };

    const unmatch = (lineId) => {
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/unmatch`, { recon_line_id: lineId })
            .then(() => fetchDetail(detail.statement.id))
            .catch((err) => toast.error(err.response?.data?.message || 'Unmatch failed'));
    };

    const confirmStatement = () => {
        setBusy(true);
        axios.post(`accounting/api/reconciliations/${detail.statement.id}/confirm`, { closing_balance: parseFloat(closing) })
            .then((res) => { toast.success(res.data.message); fetchDetail(detail.statement.id); fetchList(); })
            .catch((err) => toast.error(err.response?.data?.message || 'Confirm failed'))
            .finally(() => setBusy(false));
    };

    // ── List view ────────────────────────────────────────────────────
    if (!detail) {
        return (
            <div className="space-y-5">
                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-lg font-semibold text-slate-800 dark:text-white">Statement Reconciliation</h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400">Match bank / mobile-money statement lines against posted journal entries on payment accounts</p>
                    </div>
                    {canCreate && <Button icon={Plus} onClick={() => setCreating(true)}>New Statement</Button>}
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                            <tr>
                                <th className="px-4 py-2 text-left">Account</th>
                                <th className="px-4 py-2 text-left">Period</th>
                                <th className="px-4 py-2 text-left">Source</th>
                                <th className="px-4 py-2 text-right">Opening</th>
                                <th className="px-4 py-2 text-right">Closing</th>
                                <th className="px-4 py-2 text-right">Matched</th>
                                <th className="px-4 py-2 text-left">Status</th>
                                <th className="px-4 py-2 text-right"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {list.map((s) => (
                                <tr key={s.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/50 cursor-pointer" onClick={() => fetchDetail(s.id)}>
                                    <td className="px-4 py-2 font-medium">{s.account?.account_number} {s.account?.name}</td>
                                    <td className="px-4 py-2 text-slate-500">{formatDate(s.period_start)} — {formatDate(s.period_end)}</td>
                                    <td className="px-4 py-2 capitalize">{s.source?.replace('_', ' ')}</td>
                                    <td className="px-4 py-2 text-right">{formatCurrency(s.opening_balance, currencyCode)}</td>
                                    <td className="px-4 py-2 text-right">{s.closing_balance != null ? formatCurrency(s.closing_balance, currencyCode) : '—'}</td>
                                    <td className="px-4 py-2 text-right">{s.matched_lines_count ?? 0}/{s.lines_count ?? 0}</td>
                                    <td className="px-4 py-2">
                                        <span className={`px-2 py-0.5 rounded-full text-xs ${s.status === 'confirmed' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400'}`}>
                                            {s.status}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2 text-right">
                                        {s.status !== 'confirmed' && canCreate && (
                                            <button onClick={(e) => { e.stopPropagation(); setDeleting(s); }} className="text-xs text-red-500 hover:underline">Delete</button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {!loading && list.length === 0 && (
                                <tr><td colSpan={8} className="px-4 py-8 text-center text-slate-400">No statements yet — create one to start reconciling.</td></tr>
                            )}
                        </tbody>
                    </table>
                </div>

                <Modal isOpen={creating} onClose={() => setCreating(false)} title="New Statement" size="md"
                    footer={
                        <div className="flex justify-end gap-2">
                            <Button variant="secondary" onClick={() => setCreating(false)}>Cancel</Button>
                            <Button onClick={createStatement} loading={busy}
                                disabled={!form.account_id || !form.period_start || !form.period_end || form.opening_balance === ''}>Create</Button>
                        </div>
                    }>
                    <div className="space-y-4">
                        <div>
                            <FormLabel required>Payment account</FormLabel>
                            <AsyncSelect value={form.account_id} onChange={(v) => setForm({ ...form, account_id: v })}
                                options={accounts} valueKey="id" itemLabel={(a) => `${a.account_number} — ${a.name}`} placeholder="Select account" />
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div><FormLabel required>Period start</FormLabel><DateChooser value={form.period_start} onChange={(v) => setForm({ ...form, period_start: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" /></div>
                            <div><FormLabel required>Period end</FormLabel><DateChooser value={form.period_end} onChange={(v) => setForm({ ...form, period_end: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" /></div>
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <FormLabel required>Opening balance</FormLabel>
                                <input type="number" step="0.01" value={form.opening_balance} onChange={(e) => setForm({ ...form, opening_balance: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                            </div>
                            <div>
                                <FormLabel>Closing balance</FormLabel>
                                <input type="number" step="0.01" value={form.closing_balance} onChange={(e) => setForm({ ...form, closing_balance: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder="Fill at confirm time" />
                            </div>
                        </div>
                        <div>
                            <FormLabel required>Source</FormLabel>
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
                            .then(() => { toast.success('Statement deleted'); setDeleting(null); fetchList(); })
                            .catch((err) => toast.error(err.response?.data?.message || 'Delete failed'));
                    }}
                    title="Delete Statement"
                    message={`Delete statement #${deleting?.id}? Its imported lines go with it — journal entries are untouched.`}
                />
            </div>
        );
    }

    // ── Detail view ──────────────────────────────────────────────────
    const s = detail.statement;
    const summary = detail.summary || {};
    const open = s.status !== 'confirmed';

    return (
        <div className="space-y-5">
            <div className="flex items-center justify-between gap-4">
                <div>
                    <h2 className="text-lg font-semibold text-slate-800 dark:text-white">
                        {s.account?.account_number} {s.account?.name} · {formatDate(s.period_start)} — {formatDate(s.period_end)}
                        <span className={`ml-3 px-2 py-0.5 rounded-full text-xs ${open ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' : 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'}`}>{s.status}</span>
                    </h2>
                    <p className="text-sm text-slate-500 dark:text-slate-400 capitalize">{s.source?.replace('_', ' ')} statement · expected closing {formatCurrency(summary.expected_closing ?? 0, currencyCode)}{summary.ties ? ' — ties out' : ''}</p>
                </div>
                <div className="flex gap-2">
                    <Button variant="secondary" icon={ArrowLeft} onClick={() => { setDetail(null); fetchList(); }}>Back</Button>
                    {open && canCreate && (
                        <>
                            <Button variant="outline" icon={Upload} onClick={() => setImporting(true)}>Import CSV</Button>
                            <Button variant="outline" icon={Zap} onClick={autoMatch} loading={busy}>Auto-match</Button>
                        </>
                    )}
                </div>
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3"><div className="text-xs text-slate-400">Opening</div><div className="font-semibold">{formatCurrency(s.opening_balance, currencyCode)}</div></div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3"><div className="text-xs text-slate-400">Statement lines</div><div className="font-semibold">{summary.matched}/{summary.lines} matched</div></div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3"><div className="text-xs text-slate-400">Unmatched journal lines</div><div className="font-semibold">{summary.unmatched_journal_lines ?? 0}</div></div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3"><div className="text-xs text-slate-400">Expected closing</div><div className="font-semibold">{formatCurrency(summary.expected_closing ?? 0, currencyCode)}</div></div>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                <table className="w-full text-sm">
                    <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                        <tr>
                            <th className="px-4 py-2 text-left">Date</th>
                            <th className="px-4 py-2 text-left">Description</th>
                            <th className="px-4 py-2 text-left">Reference</th>
                            <th className="px-4 py-2 text-right">Amount</th>
                            <th className="px-4 py-2 text-left">Match</th>
                            {open && <th className="px-4 py-2 text-right w-64">Action</th>}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {(s.lines || []).map((l) => (
                            <tr key={l.id}>
                                <td className="px-4 py-2 text-slate-500">{formatDate(l.line_date)}</td>
                                <td className="px-4 py-2">{l.description || '—'}</td>
                                <td className="px-4 py-2 text-slate-500 font-mono text-xs">{l.reference || '—'}</td>
                                <td className={`px-4 py-2 text-right font-medium ${l.amount < 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                    {formatCurrency(l.amount, currencyCode)}
                                </td>
                                <td className="px-4 py-2">
                                    {l.matched_journal_line_id
                                        ? <span className="text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">{l.journal_line?.journal?.journal_no || 'matched'} · {l.match_type}</span>
                                        : <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">unmatched</span>}
                                </td>
                                {open && (
                                    <td className="px-4 py-2 text-right">
                                        {l.matched_journal_line_id ? (
                                            canCreate && <button onClick={() => unmatch(l.id)} className="inline-flex items-center gap-1 text-xs text-slate-500 hover:text-red-500"><Unlink className="w-3 h-3" />Unmatch</button>
                                        ) : canCreate && (
                                            <div className="flex items-center justify-end gap-1">
                                                <select
                                                    value={matchPick[l.id] || ''}
                                                    onChange={(e) => setMatchPick({ ...matchPick, [l.id]: e.target.value })}
                                                    className="max-w-[180px] px-2 py-1 text-xs rounded border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800"
                                                >
                                                    <option value="">Pick journal line…</option>
                                                    {(detail.candidate_journal_lines || [])
                                                        .filter((j) => (l.amount > 0 ? parseFloat(j.debit) > 0 : parseFloat(j.credit) > 0))
                                                        .map((j) => (
                                                            <option key={j.id} value={j.id}>
                                                                {j.journal_no} · {formatDate(j.entry_date)} · {formatCurrency(l.amount > 0 ? j.debit : j.credit, currencyCode)}
                                                            </option>
                                                        ))}
                                                </select>
                                                <button onClick={() => manualMatch(l.id)} disabled={!matchPick[l.id]} className="inline-flex items-center gap-1 px-2 py-1 text-xs text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800 rounded-lg disabled:opacity-40">
                                                    <Link2 className="w-3 h-3" />Match
                                                </button>
                                            </div>
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                        {(s.lines || []).length === 0 && (
                            <tr><td colSpan={6} className="px-4 py-8 text-center text-slate-400">No lines yet — import a CSV or add lines.</td></tr>
                        )}
                    </tbody>
                </table>
            </div>

            {open && canCreate && (s.lines || []).length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 flex items-end gap-4">
                    <div className="flex-1">
                        <FormLabel required>Closing balance</FormLabel>
                        <input type="number" step="0.01" value={closing} onChange={(e) => setClosing(e.target.value)} className="mt-1 w-64 px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                        <p className="mt-1 text-xs text-slate-500">
                            Expected {formatCurrency(summary.expected_closing ?? 0, currencyCode)}
                            {closing !== '' && Math.abs(parseFloat(closing) - (summary.expected_closing ?? 0)) <= 0.01
                                ? <span className="text-green-600"> — ties out</span>
                                : closing !== '' && <span className="text-red-500"> — does not tie</span>}
                        </p>
                    </div>
                    <Button icon={CheckCircle2} onClick={confirmStatement} loading={busy}
                        disabled={closing === '' || Math.abs(parseFloat(closing) - (summary.expected_closing ?? 0)) > 0.01}>
                        Confirm Statement
                    </Button>
                </div>
            )}

            <Modal isOpen={importing} onClose={() => setImporting(false)} title="Import Statement Lines" size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setImporting(false)}>Cancel</Button>
                        <Button onClick={importCsv} loading={busy} disabled={!csv.trim()}>Import</Button>
                    </div>
                }>
                <div className="space-y-3">
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        One line per row: <code>YYYY-MM-DD, description, amount[, reference]</code>.
                        Positive amounts are money into the account, negative are money out. d/m/Y and m/d/Y dates are also accepted.
                    </p>
                    <textarea
                        value={csv}
                        onChange={(e) => setCsv(e.target.value)}
                        rows={10}
                        className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono"
                        placeholder={"2026-10-01,POS deposit,1250.00,DEP-001\n2026-10-02,Bank fee,-15.00"}
                    />
                </div>
            </Modal>
        </div>
    );
}
