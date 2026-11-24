import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Scale, TrendingUp, Landmark, ScrollText, HandCoins, Truck, Waves } from 'lucide-react';
import {
    DataTable, FilterDropdown, KpiCard, AsyncSelect,
    DateRangePicker, DateChooser,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useToast,
    useServerTable, useT,
} from '@shared';

const TYPE_BADGE = {
    asset: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    liability: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    equity: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
    income: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    expense: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

export default function AccountingReportsPage({ permissions = [], ledgerRequest = null, onLedgerRequestHandled }) {
    const toast = useToast();
    const t = useT();
    const REPORT_TABS = [
        { key: 'trial_balance', label: t('Trial Balance'), icon: Scale },
        { key: 'profit_loss', label: t('Profit & Loss'), icon: TrendingUp },
        { key: 'balance_sheet', label: t('Balance Sheet'), icon: Landmark },
        { key: 'ledger', label: t('General Ledger'), icon: ScrollText },
        { key: 'ar_ageing', label: t('AR Ageing'), icon: HandCoins },
        { key: 'ap_ageing', label: t('AP Ageing'), icon: Truck },
        { key: 'cash_flow', label: t('Cash Flow'), icon: Waves },
    ];
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [tab, setTab] = useState('trial_balance');
    const [from, setFrom] = useState(() => {
        const d = new Date(); d.setMonth(0, 1); return d.toISOString().slice(0, 10);
    });
    const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
    const [asOf, setAsOf] = useState(() => new Date().toISOString().slice(0, 10));
    const [branchId, setBranchId] = useState('');

    const [accounts, setAccounts] = useState([]);
    const [ledgerAccountId, setLedgerAccountId] = useState('');
    const [ledgerSubType, setLedgerSubType] = useState(null); // {code, account_type, name}

    const [tb, setTb] = useState({ data: [], totals: null });
    const [pl, setPl] = useState(null);
    const [bs, setBs] = useState(null);
    const [loading, setLoading] = useState(false);

    // AR/AP ageing
    const [ageingView, setAgeingView] = useState('summary'); // 'summary' | 'details'
    const [ageingContactId, setAgeingContactId] = useState('');
    const [ageingContactName, setAgeingContactName] = useState('');

    // Cash flow
    const [cfView, setCfView] = useState('accounts'); // 'accounts' | 'categories' | 'details'
    const [cfAccountId, setCfAccountId] = useState('');
    const [paymentAccounts, setPaymentAccounts] = useState([]);

    useEffect(() => {
        axios.get('accounting/api/accounts').then((res) => setAccounts(res.data.data || [])).catch(() => {});
        axios.get('accounting/api/payment-accounts').then((res) => setPaymentAccounts(res.data.data || [])).catch(() => {});
    }, []);

    // Deep links: Chart of Accounts Ledger row action (account id) and
    // Account Sub Types Ledger row action ({code, account_type, name}).
    useEffect(() => {
        if (ledgerRequest?.accountId) {
            setTab('ledger');
            setLedgerSubType(null);
            setLedgerAccountId(ledgerRequest.accountId);
            onLedgerRequestHandled?.();
        } else if (ledgerRequest?.subType) {
            setTab('ledger');
            setLedgerAccountId('');
            setLedgerSubType(ledgerRequest.subType);
            onLedgerRequestHandled?.();
        }
    }, [ledgerRequest]);

    const fetchReport = useCallback(() => {
        setLoading(true);
        const params = {};
        if (branchId) params.branch_id = branchId;

        let req;
        if (tab === 'trial_balance') {
            if (from) params.from = from;
            if (to) params.to = to;
            req = axios.get('accounting/api/accounting/reports/trial-balance', { params })
                .then((res) => {
                    // Textbook trial balance: each account's closing balance
                    // sits in its own Debit or Credit column; footings equal.
                    const rows = (res.data.data || []).map((r) => ({
                        ...r,
                        balance_debit: Math.max(r.net, 0),
                        balance_credit: Math.max(-r.net, 0),
                    }));
                    setTb({
                        data: rows,
                        totals: {
                            debit: rows.reduce((s, r) => s + r.balance_debit, 0),
                            credit: rows.reduce((s, r) => s + r.balance_credit, 0),
                        },
                    });
                });
        } else if (tab === 'profit_loss') {
            if (from) params.from = from;
            if (to) params.to = to;
            req = axios.get('accounting/api/accounting/reports/profit-loss', { params })
                .then((res) => setPl(res.data));
        } else if (tab === 'balance_sheet') {
            if (asOf) params.as_of = asOf;
            req = axios.get('accounting/api/accounting/reports/balance-sheet', { params })
                .then((res) => setBs(res.data));
        } else if (tab === 'ar_ageing' || tab === 'ap_ageing') {
            // Server-driven via ageingTable below — no fetchReport request.
            setLoading(false);
            return;
        }

        if (!req) { setLoading(false); return; }
        req.catch(() => toast.error(t('Failed to load report')))
            .finally(() => setLoading(false));
    }, [tab, from, to, asOf, branchId, ageingView, ageingContactId, cfAccountId, toast]);

    useEffect(() => { fetchReport(); }, [fetchReport]);

    // The ledger is a running-balance statement — paginated and searched
    // server-side; each row carries its true cumulative balance.
    const ledgerBaseParams = useMemo(() => {
        const p = {};
        if (branchId) p.branch_id = branchId;
        if (from) p.from = from;
        if (to) p.to = to;
        if (ledgerSubType) {
            p.account_sub_type = ledgerSubType.code;
            p.account_type = ledgerSubType.account_type;
        } else if (ledgerAccountId) {
            p.account_id = ledgerAccountId;
        }
        return p;
    }, [branchId, from, to, ledgerAccountId, ledgerSubType]);

    const ledgerTable = useServerTable('accounting/api/accounting/reports/ledger', {
        baseParams: ledgerBaseParams,
    });
    const ledger = ledgerTable.extra;

    // Cash flow — the transactions view is server-driven; the accounts and
    // categories views render the bounded aggregates returned alongside it.
    const cfBaseParams = useMemo(() => {
        const p = {};
        if (branchId) p.branch_id = branchId;
        if (from) p.from = from;
        if (to) p.to = to;
        if (cfAccountId) p.account_id = cfAccountId;
        return p;
    }, [branchId, from, to, cfAccountId]);

    const cfTable = useServerTable('accounting/api/accounting/reports/cash-flow', {
        baseParams: cfBaseParams,
    });
    const cf = cfTable.extra;

    // AR/AP ageing — both views are paginated server-side; `extra` carries
    // view/buckets/totals alongside the page rows.
    const isArTab = tab === 'ar_ageing';
    const ageingBaseParams = useMemo(() => {
        const p = { view: ageingView };
        if (branchId) p.branch_id = branchId;
        if (asOf) p.as_of = asOf;
        if (ageingContactId) p.contact_id = ageingContactId;
        return p;
    }, [ageingView, branchId, asOf, ageingContactId]);

    const ageingTable = useServerTable(
        isArTab ? 'accounting/api/accounting/reports/ageing-receivable' : 'accounting/api/accounting/reports/ageing-payable',
        { baseParams: ageingBaseParams },
    );
    const ageing = ageingTable.extra;

    // Clear the contact filter when switching between AR and AP ageing.
    const prevTabRef = React.useRef(tab);
    useEffect(() => {
        if (prevTabRef.current !== tab) {
            if (tab === 'ar_ageing' || tab === 'ap_ageing') {
                setAgeingContactId('');
                setAgeingContactName('');
            }
            prevTabRef.current = tab;
        }
    }, [tab]);

    const filterConfig = useMemo(() => [
        { key: 'branch_id', label: t('Branch'), asyncOptions: { endpoint: 'api/branches/search', valueKey: 'id', labelKey: 'name' } },
    ], []);

    const filterValues = useMemo(() => ({ branch_id: branchId ? String(branchId) : '' }), [branchId]);

    // ── columns ──────────────────────────────────────────────────────────

    const tbColumns = useMemo(() => [
        { key: 'account_number', label: t('Code'), sortable: true, render: (r) => <span className="font-mono whitespace-nowrap">{r.account_number}</span> },
        { key: 'name', label: t('Account'), sortable: true, render: (r) => <span className="whitespace-nowrap">{r.name}</span> },
        { key: 'account_type', label: t('Type'), className: 'text-center', render: (r) => <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${TYPE_BADGE[r.account_type] || ''}`}>{t(r.account_type)}</span> },
        { key: 'balance_debit', label: t('Debit'), sortable: true, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.balance_debit, currencyCode)}</span> },
        { key: 'balance_credit', label: t('Credit'), sortable: true, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.balance_credit, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const tbTotals = useMemo(() => ({
        balance_debit: () => formatCurrency(tb.totals?.debit ?? 0, currencyCode),
        balance_credit: () => formatCurrency(tb.totals?.credit ?? 0, currencyCode),
    }), [tb.totals, formatCurrency, currencyCode]);

    const plColumns = useMemo(() => [
        { key: 'account_number', label: t('Code'), render: (r) => <span className="font-mono whitespace-nowrap">{r.account_number}</span> },
        { key: 'name', label: t('Account'), render: (r) => <span className="whitespace-nowrap">{r.name}</span> },
        { key: 'amount', label: t('Amount'), className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.amount, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const bsColumns = plColumns;

    // Running-balance statement — chronological order only, no column sorting.
    const ledgerColumns = useMemo(() => [
        { key: 'entry_date', label: t('Date'), sortable: false, format: 'date' },
        { key: 'journal_no', label: t('Journal'), sortable: false, render: (r) => <span className="font-mono whitespace-nowrap">{r.journal_no}</span> },
        { key: 'source_type', label: t('Source'), sortable: false, render: (r) => <span className="text-xs capitalize whitespace-nowrap">{t((r.source_type || 'manual').replace(/_/g, ' '))}</span> },
        { key: 'reference_number', label: t('Ref'), sortable: false, render: (r) => <span className="text-xs font-mono">{r.reference_number || '—'}</span> },
        { key: 'account', label: t('Account'), sortable: false, render: (r) => <span className="text-xs whitespace-nowrap">{r.account || '—'}</span> },
        { key: 'memo', label: t('Memo'), sortable: false, render: (r) => <span className="text-xs text-slate-500">{r.memo || '—'}</span> },
        { key: 'debit', label: t('Debit'), sortable: false, className: 'text-right', render: (r) => <span className="whitespace-nowrap">{r.debit > 0 ? formatCurrency(r.debit, currencyCode) : ''}</span> },
        { key: 'credit', label: t('Credit'), sortable: false, className: 'text-right', render: (r) => <span className="whitespace-nowrap">{r.credit > 0 ? formatCurrency(r.credit, currencyCode) : ''}</span> },
        { key: 'balance', label: t('Balance'), sortable: false, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.balance, currencyCode)}</span> },
    ], [formatCurrency, currencyCode, formatDate]);

    // ── ageing columns ──────────────────────────────────────────────────

    const isAr = tab === 'ar_ageing';
    const contactLabel = isAr ? 'Customer' : 'Supplier';
    const contactEndpoint = isAr ? 'api/customers/search' : 'api/suppliers/search';
    const contactResolve = isAr ? 'api/customers' : 'api/suppliers';

    const ageingSummaryColumns = useMemo(() => {
        const bucketCols = (ageing?.buckets || []).map((b) => ({
            key: `bucket_${b.key}`,
            label: b.label,
            className: 'text-right',
            render: (r) => <span className="whitespace-nowrap">{r.buckets?.[b.key] ? formatCurrency(r.buckets[b.key], currencyCode) : '—'}</span>,
        }));
        return [
            { key: 'contact_name', label: contactLabel, sortable: true, render: (r) => <span className="font-medium whitespace-nowrap">{r.contact_name}</span> },
            ...bucketCols,
            { key: 'total_due', label: t('Total Due'), sortable: true, className: 'text-right', render: (r) => <span className="font-semibold whitespace-nowrap">{formatCurrency(r.total_due, currencyCode)}</span> },
        ];
    }, [ageing?.buckets, contactLabel, formatCurrency, currencyCode]);

    const ageingSummaryTotals = useMemo(() => {
        if (!ageing?.totals) return null;
        const totalsMap = { contact_name: () => t('Total'), total_due: () => formatCurrency(ageing.totals.total_due, currencyCode) };
        (ageing.buckets || []).forEach((b) => { totalsMap[`bucket_${b.key}`] = () => formatCurrency(ageing.totals[b.key] ?? 0, currencyCode); });
        return totalsMap;
    }, [ageing, formatCurrency, currencyCode]);

    const BUCKET_BADGE = {
        current: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
        range_0: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
        range_1: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400',
        range_2: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
        over: 'bg-red-200 text-red-800 dark:bg-red-900/50 dark:text-red-300',
    };

    const ageingDetailColumns = useMemo(() => [
        { key: 'doc_date', label: t('Date'), sortable: true, format: 'date' },
        { key: 'ref', label: t('Ref #'), render: (r) => <span className="font-mono whitespace-nowrap">{r.ref}</span> },
        { key: 'contact_name', label: contactLabel, sortable: true, render: (r) => <span className="whitespace-nowrap">{r.contact_name}</span> },
        { key: 'due_date', label: t('Due Date'), sortable: true, format: 'date' },
        { key: 'days_overdue', label: t('Age'), sortable: true, className: 'text-center', render: (r) => <span className="whitespace-nowrap">{r.days_overdue > 0 ? t('{n}d', { n: r.days_overdue }) : '—'}</span> },
        { key: 'amount', label: t('Amount'), className: 'text-right', render: (r) => <span className="whitespace-nowrap">{formatCurrency(r.amount, currencyCode)}</span> },
        { key: 'paid', label: t('Paid'), className: 'text-right', render: (r) => <span className="whitespace-nowrap">{formatCurrency(r.paid, currencyCode)}</span> },
        { key: 'balance', label: t('Balance'), sortable: true, className: 'text-right', render: (r) => <span className="font-semibold whitespace-nowrap">{formatCurrency(r.balance, currencyCode)}</span> },
        { key: 'bucket', label: t('Status'), render: (r) => <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium whitespace-nowrap ${BUCKET_BADGE[r.bucket] || ''}`}>{t(r.bucket_label)}</span> },
    ], [contactLabel, formatCurrency, currencyCode]);

    const ageingDetailTotals = useMemo(() => {
        if (!ageing?.totals) return null;
        return {
            doc_date: () => t('Total'),
            amount: () => formatCurrency(ageing.totals.amount, currencyCode),
            paid: () => formatCurrency(ageing.totals.paid, currencyCode),
            balance: () => formatCurrency(ageing.totals.balance, currencyCode),
        };
    }, [ageing, formatCurrency, currencyCode]);

    // ── cash flow columns ───────────────────────────────────────────────

    const cfAccountColumns = useMemo(() => [
        { key: 'account_number', label: t('Code'), render: (r) => <span className="font-mono whitespace-nowrap">{r.account_number}</span> },
        { key: 'name', label: t('Account'), sortable: true, render: (r) => <span className="whitespace-nowrap">{r.name}</span> },
        { key: 'opening', label: t('Opening'), className: 'text-right', render: (r) => <span className="whitespace-nowrap">{formatCurrency(r.opening, currencyCode)}</span> },
        { key: 'inflow', label: t('Money In'), sortable: true, className: 'text-right', render: (r) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(r.inflow, currencyCode)}</span> },
        { key: 'outflow', label: t('Money Out'), sortable: true, className: 'text-right', render: (r) => <span className="text-red-500 whitespace-nowrap">{formatCurrency(r.outflow, currencyCode)}</span> },
        { key: 'net', label: t('Net'), sortable: true, className: 'text-right', render: (r) => <span className={`font-medium whitespace-nowrap ${r.net < 0 ? 'text-red-500' : ''}`}>{formatCurrency(r.net, currencyCode)}</span> },
        { key: 'closing', label: t('Closing'), className: 'text-right', render: (r) => <span className="font-semibold whitespace-nowrap">{formatCurrency(r.closing, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const cfAccountTotals = useMemo(() => {
        if (!cf?.totals) return null;
        return {
            name: () => t('Total'),
            opening: () => formatCurrency(cf.totals.opening, currencyCode),
            inflow: () => formatCurrency(cf.totals.inflow, currencyCode),
            outflow: () => formatCurrency(cf.totals.outflow, currencyCode),
            net: () => formatCurrency(cf.totals.net, currencyCode),
            closing: () => formatCurrency(cf.totals.closing, currencyCode),
        };
    }, [cf, formatCurrency, currencyCode]);

    const cfCategoryColumns = useMemo(() => [
        { key: 'label', label: t('Category'), sortable: true, render: (r) => <span className="whitespace-nowrap">{r.label}</span> },
        { key: 'inflow', label: t('Money In'), sortable: true, className: 'text-right', render: (r) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatCurrency(r.inflow, currencyCode)}</span> },
        { key: 'outflow', label: t('Money Out'), sortable: true, className: 'text-right', render: (r) => <span className="text-red-500 whitespace-nowrap">{formatCurrency(r.outflow, currencyCode)}</span> },
        { key: 'net', label: t('Net'), sortable: true, className: 'text-right', render: (r) => <span className={`font-medium whitespace-nowrap ${r.net < 0 ? 'text-red-500' : ''}`}>{formatCurrency(r.net, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const cfCategoryTotals = useMemo(() => {
        if (!cf?.totals) return null;
        return {
            label: () => t('Total'),
            inflow: () => formatCurrency(cf.totals.inflow, currencyCode),
            outflow: () => formatCurrency(cf.totals.outflow, currencyCode),
            net: () => formatCurrency(cf.totals.net, currencyCode),
        };
    }, [cf, formatCurrency, currencyCode]);

    const cfDetailColumns = useMemo(() => [
        { key: 'entry_date', label: t('Date'), sortable: true, format: 'date' },
        { key: 'journal_no', label: t('Journal'), render: (r) => <span className="font-mono whitespace-nowrap">{r.journal_no}</span> },
        { key: 'category', label: t('Category'), sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{r.category}</span> },
        { key: 'reference_number', label: t('Ref'), render: (r) => <span className="text-xs font-mono">{r.reference_number || '—'}</span> },
        { key: 'account', label: t('Account'), render: (r) => <span className="text-xs whitespace-nowrap">{r.account}</span> },
        { key: 'memo', label: t('Memo'), render: (r) => <span className="text-xs text-slate-500">{r.memo || '—'}</span> },
        { key: 'money_in', label: t('Money In'), sortable: true, className: 'text-right', render: (r) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{r.money_in > 0 ? formatCurrency(r.money_in, currencyCode) : ''}</span> },
        { key: 'money_out', label: t('Money Out'), sortable: true, className: 'text-right', render: (r) => <span className="text-red-500 whitespace-nowrap">{r.money_out > 0 ? formatCurrency(r.money_out, currencyCode) : ''}</span> },
    ], [formatCurrency, currencyCode]);

    const cfDetailTotals = useMemo(() => {
        if (!cf?.totals) return null;
        return {
            journal_no: () => t('Total'),
            money_in: () => formatCurrency(cf.totals.inflow, currencyCode),
            money_out: () => formatCurrency(cf.totals.outflow, currencyCode),
        };
    }, [cf, formatCurrency, currencyCode]);

    const viewDetailsForContact = (row) => {
        setAgeingContactId(String(row.contact_id || ''));
        setAgeingContactName(row.contact_name);
        setAgeingView('details');
    };

    const plSection = (title, rows, total, color) => (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
            <div className="flex items-center justify-between mb-3">
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{title}</h3>
                <span className={`text-sm font-bold ${color}`}>{formatCurrency(total ?? 0, currencyCode)}</span>
            </div>
            <table className="w-full text-sm">
                <tbody>
                    {(rows || []).map((r) => (
                        <tr key={r.account_id ?? r.account_number} className="border-b border-slate-100 dark:border-slate-800 last:border-0">
                            <td className="py-1.5"><span className="font-mono text-xs text-slate-400 mr-2">{r.account_number}</span>{r.name}</td>
                            <td className="py-1.5 text-right font-medium">{formatCurrency(r.amount, currencyCode)}</td>
                        </tr>
                    ))}
                    {(!rows || rows.length === 0) && <tr><td className="py-3 text-sm text-slate-400">{t('No activity in this period.')}</td></tr>}
                </tbody>
            </table>
        </div>
    );

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Financial Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Trial balance, profit & loss, balance sheet and per-account ledgers')}</p>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {REPORT_TABS.map((tabDef) => {
                        const Icon = tabDef.icon;
                        const active = tab === tabDef.key;
                        return (
                            <button key={tabDef.key} onClick={() => setTab(tabDef.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${active ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'}`}>
                                <Icon className="w-4 h-4" />
                                {tabDef.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {(tab === 'profit_loss' || tab === 'balance_sheet') && (
                <div className="flex flex-wrap items-center gap-3">
                    {tab === 'profit_loss' ? (
                        <DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />
                    ) : (
                        <div className="flex items-center gap-2">
                            <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('As of')}</label>
                            <DateChooser value={asOf} onChange={setAsOf} buttonClassName="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                        </div>
                    )}
                </div>
            )}

            <FilterDropdown variant="section" storageKey={`accounting:report-filters:${tab}`} filters={filterConfig} values={filterValues} onChange={(v) => setBranchId(v.branch_id || '')} onClear={() => setBranchId('')} />

            {tab === 'trial_balance' && (
                <DataTable title={t('Trial Balance')} columns={tbColumns} data={tb.data} loading={loading} searchable exportable permissions={permissions} exportFilename="trial-balance" totals={tbTotals} showAddedOn={false} emptyMessage={t('No posted journal activity in this period.')} actions={<DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />} />
            )}

            {tab === 'profit_loss' && pl && (
                <div className="space-y-6">
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <KpiCard title={t('Total Income')} value={formatCurrency(pl.total_income, currencyCode)} icon={TrendingUp} color="green" />
                        <KpiCard title={t('Total Expenses')} value={formatCurrency(pl.total_expenses, currencyCode)} icon={Scale} color="red" />
                        <KpiCard title={t('Net Profit')} value={formatCurrency(pl.net_profit, currencyCode)} icon={Landmark} color={pl.net_profit >= 0 ? 'indigo' : 'red'} />
                    </div>
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        {plSection(t('Income'), pl.income, pl.total_income, 'text-green-600 dark:text-green-400')}
                        {plSection(t('Expenses'), pl.expenses, pl.total_expenses, 'text-red-600 dark:text-red-400')}
                    </div>
                </div>
            )}

            {tab === 'balance_sheet' && bs && (
                <div className="space-y-6">
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <KpiCard title={t('Assets')} value={formatCurrency(bs.total_assets, currencyCode)} icon={Landmark} color="blue" />
                        <KpiCard title={t('Liabilities')} value={formatCurrency(bs.total_liabilities, currencyCode)} icon={Scale} color="red" />
                        <KpiCard title={t('Equity')} value={formatCurrency(bs.total_equity, currencyCode)} icon={TrendingUp} color="purple" />
                    </div>
                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        {plSection(t('Assets'), bs.assets, bs.total_assets, 'text-blue-600 dark:text-blue-400')}
                        {plSection(t('Liabilities'), bs.liabilities, bs.total_liabilities, 'text-red-600 dark:text-red-400')}
                        {plSection(t('Equity'), bs.equity, bs.total_equity, 'text-purple-600 dark:text-purple-400')}
                    </div>
                    <div className={`text-sm font-medium ${Math.abs(bs.total_assets - bs.total_liabilities - bs.total_equity) < 0.01 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                        {t('Assets − (Liabilities + Equity) = {amount}', { amount: formatCurrency(bs.total_assets - bs.total_liabilities - bs.total_equity, currencyCode) })}
                    </div>
                </div>
            )}

            {tab === 'ledger' && (
                <div className="space-y-4">
                    {ledger?.account && (
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <KpiCard title={ledger.account.account_number !== '—' ? `${ledger.account.account_number} — ${ledger.account.name}` : ledger.account.name} value={t(ledger.account.account_type)} icon={ScrollText} color="indigo" />
                            <KpiCard title={t('Opening Balance')} value={formatCurrency(ledger.opening_balance, currencyCode)} icon={Scale} color="blue" />
                            <KpiCard title={t('Closing Balance')} value={formatCurrency(ledger.closing_balance, currencyCode)} icon={Landmark} color="green" />
                        </div>
                    )}
                    <DataTable
                        title={t('Ledger Entries')}
                        columns={ledgerColumns}
                        {...ledgerTable.tableProps}
                        searchable
                        exportable
                        permissions={permissions}
                        exportFilename="general-ledger"
                        showAddedOn={false}
                        emptyMessage={(ledgerAccountId || ledgerSubType) ? t('No ledger entries in this window.') : t('Select an account to view its ledger.')}
                        actions={
                            <div className="flex items-center gap-2">
                                {ledgerSubType ? (
                                    <span className="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-indigo-200 bg-indigo-50 dark:bg-indigo-900/30 dark:border-indigo-800 text-sm font-medium text-indigo-700 dark:text-indigo-300">
                                        {t('Sub-type:')} {ledgerSubType.name}
                                        <button onClick={() => setLedgerSubType(null)} className="text-indigo-400 hover:text-indigo-600 dark:hover:text-indigo-200" title={t('Back to account picker')}>×</button>
                                    </span>
                                ) : (
                                    <div className="w-64">
                                        <AsyncSelect
                                            value={ledgerAccountId}
                                            onChange={setLedgerAccountId}
                                            options={accounts}
                                            valueKey="id"
                                            itemLabel={(a) => `${a.account_number} — ${a.name}`}
                                            placeholder={t('Select account')}
                                        />
                                    </div>
                                )}
                                <DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />
                            </div>
                        }
                    />
                </div>
            )}

            {(tab === 'ar_ageing' || tab === 'ap_ageing') && (
                <DataTable
                    title={t('{type} Ageing — {view} (as of {date})', { type: t(isAr ? 'Accounts Receivable' : 'Accounts Payable'), view: (ageingView === 'summary' ? t('Summary') : t('Details')), date: formatDate(asOf) })}
                    columns={ageingView === 'summary' ? ageingSummaryColumns : ageingDetailColumns}
                    {...ageingTable.tableProps}
                    searchable
                    exportable
                    permissions={permissions}
                    exportFilename={`${isAr ? 'ar' : 'ap'}-ageing-${ageingView}`}
                    totals={ageingView === 'summary' ? ageingSummaryTotals : ageingDetailTotals}
                    showAddedOn={false}
                    emptyMessage={(isAr ? t('No outstanding customer invoices as of this date.') : t('No outstanding supplier bills as of this date.'))}
                    rowActions={ageingView === 'summary' ? (row) => [{
                        label: t('View Details'),
                        icon: ScrollText,
                        onClick: () => viewDetailsForContact(row),
                    }] : undefined}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="inline-flex rounded-lg border border-slate-200 dark:border-slate-700 overflow-hidden">
                                {[['summary', t('Summary')], ['details', t('Details')]].map(([v, l]) => (
                                    <button key={v} onClick={() => setAgeingView(v)}
                                        className={`px-3 py-2 text-xs font-medium ${ageingView === v ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700'}`}>
                                        {l}
                                    </button>
                                ))}
                            </div>
                            {ageingContactId ? (
                                <span className="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-indigo-200 bg-indigo-50 dark:bg-indigo-900/30 dark:border-indigo-800 text-sm font-medium text-indigo-700 dark:text-indigo-300">
                                    {t(contactLabel)}: {ageingContactName || `#${ageingContactId}`}
                                    <button onClick={() => { setAgeingContactId(''); setAgeingContactName(''); }} className="text-indigo-400 hover:text-indigo-600 dark:hover:text-indigo-200" title={t('Clear filter')}>×</button>
                                </span>
                            ) : (
                                <div className="w-56">
                                    <AsyncSelect
                                        endpoint={contactEndpoint}
                                        resolveEndpoint={(v) => `${contactResolve}/${v}`}
                                        value={ageingContactId}
                                        onChange={(v, item) => { setAgeingContactId(v || ''); setAgeingContactName(item ? (item.name || '') : ''); }}
                                        valueKey="id"
                                        itemLabel={(i) => i.name}
                                        placeholder={t('Filter {contact}', { contact: t(contactLabel) })}
                                    />
                                </div>
                            )}
                            <div className="flex items-center gap-2">
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('As of')}</label>
                                <DateChooser value={asOf} onChange={setAsOf} buttonClassName="px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                            </div>
                        </div>
                    }
                />
            )}

            {tab === 'cash_flow' && (
                <div className="space-y-6">
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-4">
                        <KpiCard title={t('Opening')} value={formatCurrency(cf?.totals?.opening ?? 0, currencyCode)} icon={Landmark} color="blue" />
                        <KpiCard title={t('Money In')} value={formatCurrency(cf?.totals?.inflow ?? 0, currencyCode)} icon={TrendingUp} color="green" />
                        <KpiCard title={t('Money Out')} value={formatCurrency(cf?.totals?.outflow ?? 0, currencyCode)} icon={Scale} color="red" />
                        <KpiCard title={t('Net Flow')} value={formatCurrency(cf?.totals?.net ?? 0, currencyCode)} icon={Waves} color={(cf?.totals?.net ?? 0) >= 0 ? 'indigo' : 'red'} />
                        <KpiCard title={t('Closing')} value={formatCurrency(cf?.totals?.closing ?? 0, currencyCode)} icon={Landmark} color="indigo" />
                    </div>

                    <DataTable
                        title={t('Cash Flow — {view}', { view: t(cfView === 'accounts' ? 'By Account' : cfView === 'categories' ? 'By Category' : 'Transactions') })}
                        columns={cfView === 'accounts' ? cfAccountColumns : cfView === 'categories' ? cfCategoryColumns : cfDetailColumns}
                        {...(cfView === 'details'
                            ? cfTable.tableProps
                            : { data: (cfView === 'accounts' ? cf?.accounts : cf?.categories) || [], loading: cfTable.loading })}
                        searchable
                        exportable
                        permissions={permissions}
                        exportFilename={`cash-flow-${cfView}`}
                        totals={cfView === 'accounts' ? cfAccountTotals : cfView === 'categories' ? cfCategoryTotals : cfDetailTotals}
                        showAddedOn={false}
                        emptyMessage={t('No cash movements in this period.')}
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="inline-flex rounded-lg border border-slate-200 dark:border-slate-700 overflow-hidden">
                                    {[['accounts', t('By Account')], ['categories', t('By Category')], ['details', t('Transactions')]].map(([v, l]) => (
                                        <button key={v} onClick={() => setCfView(v)}
                                            className={`px-3 py-2 text-xs font-medium ${cfView === v ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-700'}`}>
                                            {l}
                                        </button>
                                    ))}
                                </div>
                                <select
                                    value={cfAccountId}
                                    onChange={(e) => setCfAccountId(e.target.value)}
                                    className="px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                >
                                    <option value="">{t('All payment accounts')}</option>
                                    {paymentAccounts.map((a) => (
                                        <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                    ))}
                                </select>
                                <DateRangePicker startDate={from} endDate={to} onChange={(s, e) => { setFrom(s || ''); setTo(e || ''); }} />
                            </div>
                        }
                    />
                </div>
            )}
        </div>
    );
}
