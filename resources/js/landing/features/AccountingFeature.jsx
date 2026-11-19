import React from 'react';
import {
    ArrowLeft, ArrowRight, Calculator, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle,
    Eye, Store, Scale,
    AlertTriangle, BookOpen, Landmark, FileText,
    RefreshCw, Wallet, BadgeCheck,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: BookOpen, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'A ledger that writes itself',
        body: 'Every sale, purchase, payment and payroll run posts its own journal — the books stay current because nobody has to do the bookkeeping.',
    },
    {
        icon: ListChecks, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Journals with a lifecycle',
        body: 'Draft, approve, void — posted entries don\u2019t get edited or erased. Corrections happen by reversal, the way auditors expect.',
    },
    {
        icon: Scale, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Your chart, not ours',
        body: 'Accounts and sub-types shape to your business — and an account mapping decides which ledger account each kind of event lands in.',
    },
    {
        icon: Lock, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Periods that actually close',
        body: 'Close an accounting period and it locks — reopen it deliberately if you must. Last year\u2019s numbers stop drifting under you.',
    },
    {
        icon: Wallet, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Money accounts that reconcile',
        body: 'Cash drawers, banks, mobile money — each payment account maps to the ledger, with deposits, withdrawals and transfers between them.',
    },
    {
        icon: Landmark, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Bank reconciliation, done properly',
        body: 'Import statement lines, auto-match against the books, handle stragglers with write-offs and unbookings — then confirm the statement.',
    },
    {
        icon: FileText, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'The reports accountants ask for',
        body: 'Trial balance, profit &amp; loss, balance sheet, account ledger, receivable and payable ageing, and cash flow — seven families, same live data.',
    },
    {
        icon: BadgeCheck, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'An integrity scanner that heals',
        body: 'A built-in check finds documents that should have posted but didn\u2019t — and reposts them, so a gap is a fix, not an investigation.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Work normally', body: 'Sell, buy, pay suppliers, run payroll — each completed document posts its journal automatically, mapped through your account mappings.' },
    { n: '02', title: 'Watch the money accounts', body: 'Cash, banks and mobile wallets track in and out — deposits, withdrawals and transfers keep the drawer honest against the ledger.' },
    { n: '03', title: 'Reconcile the bank', body: 'Import a statement, auto-match its lines to the books, write off or unbook the strays — confirm when every line has a home.' },
    { n: '04', title: 'Close and report', body: 'Lock the period, then pull trial balance, P&amp;L, balance sheet, ageing and cash flow — all reading the same live ledger.' },
];

const TRUST = [
    { icon: Lock, title: 'Posted means posted', body: 'Approved journals can\u2019t be edited or deleted — voiding writes a reversal. The ledger tells the truth even about its own corrections.' },
    { icon: RefreshCw, title: 'The scanner checks its own work', body: 'The integrity pass hunts for documents missing their journals and reposts them — the system audits itself before your accountant has to.' },
    { icon: Scale, title: 'Mapping, not magic', body: 'Which account a sale or a wage hits is a visible, editable mapping — the posting rules are configuration you own, not hidden code.' },
    { icon: AlertTriangle, title: 'Unmatched lines can\u2019t hide', body: 'A statement only confirms when its lines are matched, written off or unbooked — reconciliation is a proof, not a vibe.' },
    { icon: Store, title: 'Scoped per branch and module', body: 'The ledger respects company and branch walls — and the accounting module itself is enforced server-side per subscription, not hidden in a menu.' },
    { icon: Eye, title: 'Every source is clickable', body: 'A journal traces back to the sale, payment or payroll that created it — numbers always resolve to documents.' },
];

const CAN = [
    'Post journals automatically from sales, purchases, payments and payroll',
    'Approve, void and open-balance journals — with the audit trail attached',
    'Move money between payment accounts — deposits, withdrawals, transfers',
    'Reconcile bank statements — import, auto-match, write off, confirm',
    'Close and reopen accounting periods deliberately',
    'Report trial balance, P&L, balance sheet, ledger, ageing and cash flow',
];

const CANT = [
    'Rewrite history — posted journals void, they don\u2019t edit or delete',
    'Let a period silently drift — closing locks it, reopening is explicit',
    'Leave a document unposted unnoticed — the integrity scanner finds it',
    'Confirm a statement with unexplained lines — every line needs a home',
    'Bypass the module gate server-side — permissions re-check per request',
    'Show one branch\u2019s books to another — scoping holds in the ledger',
];

/* ----------------------------- mocks ----------------------------- */

function JournalMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Journal — INV-2026-0341</p>
                    <p className="text-[11px] text-slate-400">posted from sale · Main Branch · Mar 11</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">POSTED</span>
            </div>
            <div className="rounded-xl bg-white border border-slate-100 overflow-hidden">
                <table className="w-full text-[11px]">
                    <thead>
                        <tr className="text-left text-slate-400 uppercase tracking-wide text-[9px] border-b border-slate-100">
                            <th className="px-3.5 py-2">Account</th>
                            <th className="px-3.5 py-2 text-right">Debit</th>
                            <th className="px-3.5 py-2 text-right">Credit</th>
                        </tr>
                    </thead>
                    <tbody className="text-slate-600">
                        {[
                            ['Cash — Main drawer', '96.30', ''],
                            ['Sales revenue', '', '84.10'],
                            ['VAT payable', '', '12.20'],
                            ['Cost of goods sold', '58.00', ''],
                            ['Inventory — Main', '', '58.00'],
                        ].map(([a, d, c]) => (
                            <tr key={a} className="border-b border-slate-50 last:border-0">
                                <td className="px-3.5 py-1.5">{a}</td>
                                <td className="px-3.5 py-1.5 text-right font-mono text-slate-700">{d}</td>
                                <td className="px-3.5 py-1.5 text-right font-mono text-slate-700">{c}</td>
                            </tr>
                        ))}
                        <tr className="bg-slate-50/70 font-bold text-slate-800">
                            <td className="px-3.5 py-1.5">Balanced</td>
                            <td className="px-3.5 py-1.5 text-right font-mono">154.30</td>
                            <td className="px-3.5 py-1.5 text-right font-mono">154.30</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p className="text-[11px] text-slate-400">Written the moment the sale completed — revenue, tax and COGS all land where your mappings say.</p>
        </div>
    );
}

function ReconcileMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Landmark size={16} className="text-[#0795ad]" /> Statement — Bank · Main
                </p>
                <span className="text-[10px] font-bold text-[#6366f1] bg-[#eef2ff] px-2.5 py-1 rounded-full">38 / 41 matched</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['POS settlement 03/10', '$1,912.40', 'matched → deposit', 'text-[#00b4a0]'],
                    ['Supplier transfer — Mediserve', '$640.00', 'matched → payment', 'text-[#00b4a0]'],
                    ['Bank charge', '$12.50', 'write-off suggested', 'text-[#f08a3c]'],
                    ['Unknown credit', '$200.00', 'unmatched — needs review', 'text-rose-400'],
                ].map(([t, a, s, tint]) => (
                    <div key={t} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate">{t}</p>
                            <p className={`text-[10px] ${tint}`}>{s}</p>
                        </div>
                        <b className="text-slate-700 shrink-0 ml-2">{a}</b>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Auto-match pairs most lines; the rest get written off, unbooked or matched by hand — then the statement confirms.</p>
        </div>
    );
}

function IntegrityMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <BadgeCheck size={16} className="text-[#0795ad]" /> Integrity scan — heals itself
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['INV-2026-0297', 'completed sale · no journal', 'repost → writes the entry'],
                    ['PP-2026-0034', 'supplier payment · no journal', 'repost → writes the entry'],
                    ['PS-2026-0119', 'payslip paid · no journal', 'repost → writes the entry'],
                ].map(([t, d, s]) => (
                    <div key={t} className="flex items-start gap-2.5 rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <AlertTriangle size={13} className="mt-0.5 shrink-0 text-[#f08a3c]" />
                        <div className="min-w-0 flex-1">
                            <p className="font-semibold text-slate-700">{t}</p>
                            <p className="text-[10px] text-slate-400">{d} · <b className="text-[#0795ad]">{s}</b></p>
                        </div>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">A gap is a fixable row, not an audit panic — the scanner finds unposted documents and posts them.</p>
        </div>
    );
}

function ReportMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <FileText size={16} className="text-[#0795ad]" /> Seven report families
            </p>
            <div className="grid grid-cols-2 gap-2.5 text-[12px]">
                {[
                    'Trial balance', 'Profit &amp; loss',
                    'Balance sheet', 'Account ledger',
                    'Receivable ageing', 'Payable ageing',
                    'Cash flow', 'Opening balances',
                ].map((r) => (
                    <div key={r} className="rounded-xl bg-[#faf7fd] px-3 py-2.5 font-semibold text-slate-700 flex items-center gap-2">
                        <Scale size={12} className="text-[#00b4a0] shrink-0" /> {r}
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">All read the same live ledger — the P&amp;L can\u2019t disagree with the trial balance because there\u2019s only one source.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Reconciliation',
        title: 'The bank statement stops being a chore',
        body: 'Import the lines, let auto-match pair them to deposits and payments, write off the bank charge, hunt the odd credit — confirm when it\u2019s clean.',
        mock: <ReconcileMock />,
    },
    {
        tag: 'Self-healing',
        title: 'A gap becomes a fix, not a mystery',
        body: 'The integrity scan lists any document that should have posted and didn\u2019t — one repost action and the ledger is whole again.',
        mock: <IntegrityMock />,
    },
    {
        tag: 'Reporting',
        title: 'One ledger, seven answers',
        body: 'Trial balance, P&amp;L, balance sheet, ledger detail, AR/AP ageing and cash flow — all computed from the same journals, never two versions of the truth.',
        mock: <ReportMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function AccountingFeature({ onBack, onRegister, onLogin }) {
    const scrollTo = (id) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth' });

    return (
        <div className="fixed inset-0 z-[90] overflow-y-auto bg-white font-display text-slate-600 antialiased">
            {/* hero band */}
            <section
                className="relative overflow-hidden rounded-b-[2.5rem] sm:rounded-b-[3.5rem]"
                style={{ background: 'linear-gradient(165deg, #0d0b2a 0%, #171748 52%, #0a3f52 135%)' }}
            >
                <div
                    className="pointer-events-none absolute inset-0"
                    style={{ background: 'radial-gradient(55% 45% at 50% 38%, rgba(20,184,207,0.18), transparent 70%)' }}
                />
                <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-20 flex items-center justify-between">
                    <button onClick={onBack} className="inline-flex items-center gap-2 text-sm font-semibold text-white/70 hover:text-white transition-colors">
                        <ArrowLeft size={17} /> Back to features
                    </button>
                    <span className="hidden sm:flex items-center gap-2 text-sm font-bold text-white">
                        <Calculator size={18} className="text-[#4be0cb]" /> Accounting &amp; Reconciliation
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Accounting &amp; Reconciliation
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        The books write<br />themselves.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Every sale, purchase, payment and payroll run posts its
                        own journal — then statements auto-match, periods close,
                        and seven report families read the same live ledger.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('acct-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Auto-posted journals &middot; bank reconciliation &middot; self-healing integrity checks
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><JournalMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Bookkeeping as a byproduct</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Documents post journals automatically — revenue, tax, COGS, cash',
                                'Draft → approve → void lifecycle; nothing posted gets rewritten',
                                'Bank statements import, auto-match and confirm',
                                'Trial balance, P&L, balance sheet, ageing and cash flow built in',
                            ].map((pt) => (
                                <li key={pt} className="flex items-start gap-3 text-sm text-slate-600">
                                    <CheckCircle2 size={17} className="mt-0.5 shrink-0 text-[#00b4a0]" /> {pt}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            </section>

            {/* capabilities */}
            <section className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">A real general ledger</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Double-entry, without the double work</h2>
                        <p className="mt-5 text-slate-500">This isn't a sales report wearing an accounting costume — it's a proper ledger the rest of the platform posts into.</p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {CAPABILITIES.map((d, i) => (
                            <div key={d.title} className="reveal group bg-white rounded-3xl p-6 border border-slate-100 shadow-sm hover:shadow-lg hover:-translate-y-1 transition-all duration-300" style={{ '--reveal-delay': `${(i % 4) * 80}ms` }}>
                                <span className={`inline-flex w-11 h-11 rounded-2xl items-center justify-center transition-transform duration-300 group-hover:scale-110 ${d.tint}`}>
                                    <d.icon size={20} />
                                </span>
                                <h3 className="mt-4 font-bold text-slate-900">{d.title}</h3>
                                <p className="mt-2 text-[13px] text-slate-500 leading-relaxed">{d.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* how it works */}
            <section id="acct-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> Post → reconcile → close → report
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">A month in the ledger</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">The ledger fills itself as you work — your job is reconciliation, review and reports, not data entry.</p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {HOW_STEPS.map((s, i) => (
                            <div key={s.n} className="reveal relative bg-white border border-slate-100 rounded-3xl p-7 shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300 overflow-hidden" style={{ '--reveal-delay': `${i * 90}ms` }}>
                                <span className="absolute -top-2 right-4 text-[4.5rem] font-extrabold text-slate-100 select-none leading-none">{s.n}</span>
                                <h3 className="relative mt-2 text-lg font-bold text-slate-900">{s.title}</h3>
                                <p className="relative mt-3 text-sm text-slate-500 leading-relaxed">{s.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* trust strip */}
            <section className="py-16 lg:py-24 relative overflow-hidden">
                <div className="absolute inset-0" style={{ background: 'linear-gradient(130deg, #0f172a 0%, #155e6b 62%, #0795ad 130%)' }} />
                <div className="pointer-events-none absolute -top-24 -left-24 w-96 h-96 rounded-full bg-[#00b4a0]/20 blur-3xl" />
                <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Audit-grade</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Built for the person who checks the books</h2>
                        <p className="mt-5 text-slate-300">Accountants don't want clever — they want provable. Voiding over editing, matching over estimating, and a scanner that finds its own gaps.</p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
                        {TRUST.map((t, i) => (
                            <div key={t.title} className="reveal rounded-3xl bg-white/[0.07] ring-1 ring-white/10 backdrop-blur-sm p-7 hover:bg-white/[0.11] transition-colors duration-300" style={{ '--reveal-delay': `${(i % 3) * 90}ms` }}>
                                <span className="inline-flex w-11 h-11 rounded-2xl bg-white/10 ring-1 ring-white/15 items-center justify-center text-[#8ef0e2]"><t.icon size={20} /></span>
                                <h3 className="mt-4 font-bold text-white">{t.title}</h3>
                                <p className="mt-2 text-sm text-slate-300 leading-relaxed">{t.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* scenarios */}
            <section className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">In practice</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Month-end, minus the dread</h2>
                    </div>
                    <div className="mt-14 space-y-10">
                        {SCENARIOS.map((sc, i) => (
                            <div key={sc.tag} className="reveal grid md:grid-cols-2 gap-6 items-center" style={{ '--reveal-delay': `${(i % 2) * 90}ms` }}>
                                <div className={i % 2 ? 'md:order-2' : ''}>{sc.mock}</div>
                                <div className={i % 2 ? 'md:order-1' : ''}>
                                    <p className="text-[11px] font-bold uppercase tracking-widest text-[#00b4a0]">{sc.tag}</p>
                                    <h3 className="mt-2 text-xl font-bold text-slate-900">{sc.title}</h3>
                                    <p className="mt-3 text-sm text-slate-500 leading-relaxed">{sc.body}</p>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* can / can't */}
            <section className="py-16 lg:py-24">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Straight talk</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What it does — and what it never will</h2>
                    </div>
                    <div className="mt-14 grid md:grid-cols-2 gap-6">
                        <div className="reveal rounded-3xl bg-[#e6faf7]/60 border border-[#00b4a0]/15 p-8">
                            <h3 className="flex items-center gap-2.5 font-bold text-slate-900"><CheckCircle2 size={20} className="text-[#00b4a0]" /> It can</h3>
                            <ul className="mt-5 space-y-3">
                                {CAN.map((c) => (
                                    <li key={c} className="flex items-start gap-2.5 text-sm text-slate-600"><CheckCircle2 size={15} className="mt-0.5 shrink-0 text-[#00b4a0]" /> {c}</li>
                                ))}
                            </ul>
                        </div>
                        <div className="reveal rounded-3xl bg-white border border-slate-100 shadow-sm p-8" style={{ '--reveal-delay': '90ms' }}>
                            <h3 className="flex items-center gap-2.5 font-bold text-slate-900"><MinusCircle size={20} className="text-slate-400" /> It never will</h3>
                            <ul className="mt-5 space-y-3">
                                {CANT.map((c) => (
                                    <li key={c} className="flex items-start gap-2.5 text-sm text-slate-500"><XCircle size={15} className="mt-0.5 shrink-0 text-slate-300" /> {c}</li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            {/* CTA band */}
            <section className="py-16 lg:py-20">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal relative rounded-3xl p-10 lg:p-14 text-center text-white shadow-2xl overflow-hidden" style={{ background: 'linear-gradient(135deg, #0795ad 0%, #00b4a0 100%)' }}>
                        <div className="pointer-events-none absolute -top-20 -right-20 w-72 h-72 rounded-full bg-white/10 blur-3xl" />
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center"><Scale size={24} /></span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Close the month with confidence</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">The ledger already has everything — you just reconcile, review and report.</p>
                        <div className="relative mt-8 flex flex-wrap justify-center gap-4">
                            <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold bg-white text-[#0795ad] px-8 py-3.5 rounded-full shadow-lg hover:opacity-95 transition">Start your free trial <ArrowRight size={16} /></button>
                            <button onClick={onBack} className="text-sm font-semibold text-white border-2 border-white/40 px-8 py-3.5 rounded-full hover:bg-white/10 transition">Explore all features</button>
                        </div>
                    </div>
                </div>
            </section>

            <LandingFooter onLogin={onLogin} onRegister={onRegister} />
        </div>
    );
}
