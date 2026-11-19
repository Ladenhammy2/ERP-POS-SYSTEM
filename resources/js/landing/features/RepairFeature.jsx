import React from 'react';
import {
    ArrowLeft, ArrowRight, Wrench, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle, Zap,
    Smartphone, Bell, Clock, Eye, ClipboardList,
    HandCoins, Printer, KeyRound, Receipt, Ban,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: ClipboardList, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Job-sheet intake',
        body: 'Device, brand and model, reported fault, customer, checklists — a complete intake in under a minute, printable for the bench.',
    },
    {
        icon: Clock, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Custom statuses, real timeline',
        body: 'Define your own workflow stages; every move writes an append-only status log — you can always answer "when did this change?"',
    },
    {
        icon: Bell, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Customers told automatically',
        body: 'Status changes and ready-for-pickup moments push notifications through your channels — no more phone calls asking "is it done?"',
    },
    {
        icon: HandCoins, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Deposits & refunds',
        body: 'Take an advance at intake, apply it to the final invoice, or refund it — deposits track their own application trail.',
    },
    {
        icon: Smartphone, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Device catalog & IMEI flags',
        body: 'Brands and models cataloged once; flagged IMEIs surface at intake — a blocked device gets noticed before it gets worked on.',
    },
    {
        icon: KeyRound, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Credential vault',
        body: 'Device passcodes stored for the tech — revealed only through a permission-gated, logged action, never left on a job sheet.',
    },
    {
        icon: ClipboardList, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Checklists per job',
        body: 'Intake and bench checklists standardize the work — the same inspection whether it\u2019s your senior tech or the new hire.',
    },
    {
        icon: Receipt, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Straight to invoice',
        body: 'A finished job converts to a real sale — parts, labor and deposit application on one invoice, paid through normal checkout.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Book it in', body: 'Job sheet captures the device, the fault, the customer — plus passcode to the vault and a printed receipt for their pocket.' },
    { n: '02', title: 'Work the board', body: 'Statuses move the job through your custom workflow; every hop logs and can notify the customer.' },
    { n: '03', title: 'Bill the job', body: 'Parts and labor flow to an invoice; the intake deposit applies automatically.' },
    { n: '04', title: 'Collect & close', body: 'Customer pays, gets notified and walks out — the status log holds the whole story.' },
];

const TRUST = [
    { icon: KeyRound, title: 'Passcodes behind a gate', body: 'Device credentials reveal only through a permission-gated, logged action — not printed on job sheets, not visible to everyone.' },
    { icon: ListChecks, title: 'Append-only status log', body: 'Every status move is a new row — who moved it, when, from what to what. History can\u2019t be edited into a different story.' },
    { icon: Ban, title: 'Flagged devices surface', body: 'IMEI flags check at intake — a blocked or blacklisted device raises attention before work starts.' },
    { icon: HandCoins, title: 'Deposits accounted', body: 'Advances apply to the invoice or refund — never a floating credit someone has to remember.' },
    { icon: ShieldCheck, title: 'Invoices are real sales', body: 'Job billing posts through the same sale pipeline as the till — accounting, stock and customer records stay consistent.' },
    { icon: Lock, title: 'Scoped like the rest', body: 'Company and branch scoping holds — a workshop sees its own jobs, not the franchise\u2019s.' },
];

const CAN = [
    'Book a complete job sheet in under a minute — device, fault, customer, checklist',
    'Define your own status workflow with an append-only move log',
    'Notify customers automatically on status changes and pickup readiness',
    'Take deposits at intake and apply or refund them against the final bill',
    'Catalog brands and models; flag risky IMEIs before work starts',
    'Store device passcodes in a gated, logged credential vault',
    'Print the job sheet and convert the finished job to a real invoice',
];

const CANT = [
    'Let a passcode sit exposed — reveals are gated and logged',
    'Rewrite a job\u2019s history — status moves are append-only',
    'Lose track of a deposit — applications and refunds are recorded',
    'Let a flagged IMEI slip through intake unnoticed',
    'Bill outside the ledger — invoices post as real sales',
    'Show another branch\u2019s jobs — scoping holds across the module',
];

/* ----------------------------- mocks ----------------------------- */

function JobSheetMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Wrench size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">JS-0118 — iPhone 13</p>
                    <p className="text-[11px] text-slate-400">Brian Kimani · cracked screen · intake checklist 6/6</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">
                    In repair
                </span>
            </div>
            {/* status timeline */}
            <div className="space-y-0">
                {[
                    ['Booked in', 'Mon 09:12', true],
                    ['Diagnosed — screen + digitizer', 'Mon 15:40', true],
                    ['Part arrived — OEM panel', 'Tue 11:05', true],
                    ['In repair', 'now', false],
                    ['Ready for pickup', '—', false],
                ].map(([s, d, done], i, arr) => (
                    <div key={s} className="flex gap-3">
                        <div className="flex flex-col items-center">
                            <span className={`w-3 h-3 rounded-full mt-1 shrink-0 ${done ? 'bg-[#00b4a0]' : 'bg-slate-200'} ${!done && i === arr.findIndex((x) => !x[2]) ? 'ring-4 ring-[#00b4a0]/20' : ''}`} />
                            {i < arr.length - 1 && <span className={`w-px flex-1 ${done ? 'bg-[#00b4a0]/40' : 'bg-slate-200'}`} />}
                        </div>
                        <div className="pb-3">
                            <p className={`text-[12px] font-semibold ${done ? 'text-slate-700' : 'text-slate-400'}`}>{s}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                    </div>
                ))}
            </div>
            <div className="flex items-center justify-between rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 text-[11px]">
                <span className="text-slate-500">Deposit taken at intake</span>
                <b className="text-[#00b4a0]">$30.00</b>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Printer size={12} className="text-[#0795ad]" /> Customer left with a printed job receipt — and the timeline keeps writing itself.
            </p>
        </div>
    );
}

function NotifyMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Bell size={16} className="text-[#0795ad]" /> Status change → customer told
            </p>
            <div className="space-y-2">
                <div className="rounded-xl bg-[#faf7fd] px-3.5 py-2.5 text-[11px] text-slate-500 flex justify-between">
                    <span>JS-0118 moved <b className="text-slate-700">In repair → Ready for pickup</b></span>
                    <span className="text-slate-400">now</span>
                </div>
                <div className="rounded-xl bg-[#e6faf7]/50 border border-[#00b4a0]/15 px-3.5 py-3 text-[12px] text-slate-600 italic">
                    "Hi Brian, your iPhone 13 is ready for pickup — job JS-0118. Total due: $55.00 (after $30 deposit)."
                </div>
                <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                    <CheckCircle2 size={11} className="text-[#00b4a0]" /> SMS delivered · logged · template yours to edit
                </p>
            </div>
        </div>
    );
}

function DepositMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <HandCoins size={16} className="text-[#0795ad]" /> Deposit lifecycle — JS-0118
            </p>
            <div className="space-y-1.5 text-[11px] text-slate-500">
                <p className="flex justify-between"><span>Deposit taken at intake</span><b className="text-slate-700">$30.00</b></p>
                <p className="flex justify-between"><span>Applied to invoice INV-2057</span><b className="text-[#d15ba3]">−$30.00</b></p>
                <p className="flex justify-between border-t border-slate-50 pt-1.5"><span className="font-semibold text-slate-700">Balance collected at pickup</span><b className="text-slate-800">$55.00</b></p>
            </div>
            <div className="rounded-xl bg-[#faf7fd] px-3.5 py-2.5 text-[11px] text-slate-500 flex items-center gap-2">
                <Eye size={12} className="text-[#0795ad] shrink-0" /> Cancelled job? Refund flows through the same recorded path — no floating credits.
            </div>
        </div>
    );
}

function VaultMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <KeyRound size={16} className="text-[#0795ad]" /> Device passcode vault
            </p>
            <div className="space-y-2 text-[11px]">
                <div className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                    <span className="text-slate-600">JS-0118 · iPhone 13 passcode</span>
                    <span className="font-mono text-slate-400">••••••</span>
                </div>
                <div className="space-y-1 pt-1">
                    {[
                        ['14:02 — Tech. Wanjiru revealed passcode', true],
                        ['09:12 — Intake stored encrypted passcode', true],
                    ].map(([e]) => (
                        <p key={e} className="flex items-center gap-1.5 text-slate-500"><CheckCircle2 size={11} className="text-[#00b4a0]" /> {e}</p>
                    ))}
                </div>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Lock size={12} className="text-[#00b4a0]" /> Reveal is permission-gated and lands in the audit log — never printed on the job sheet.
            </p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Customer updates',
        title: 'The status change does the calling',
        body: 'Move a job to Ready and the customer hears it on your configured channel — from your editable template. Fewer "is it done?" calls, happier pickups.',
        mock: <NotifyMock />,
    },
    {
        tag: 'Deposits',
        title: 'Advances that apply themselves',
        body: 'Take a deposit at intake, watch it apply to the final invoice — or refund it through the same recorded path if the job doesn\u2019t proceed.',
        mock: <DepositMock />,
    },
    {
        tag: 'Credentials',
        title: 'Passcodes without the sticky note',
        body: 'The tech needs the phone unlocked; the customer needs it private. The vault stores it, the gate logs every reveal, and the job sheet stays clean.',
        mock: <VaultMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function RepairFeature({ onBack, onRegister, onLogin }) {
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
                        <Wrench size={18} className="text-[#4be0cb]" /> Repairs &amp; Service Jobs
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Repairs &amp; Service Jobs
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        From "it's broken"<br />to "it's ready" — tracked.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Job sheets, custom statuses, deposits, IMEI flags and a credential
                        vault — with customers notified automatically and the finished job
                        billing through a real invoice.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('repair-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See the workflow
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Append-only status log &middot; gated credential vault &middot; invoices as real sales
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><JobSheetMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">A workshop that remembers</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Job sheets with checklists — complete intake in under a minute',
                                'Custom statuses with an append-only move log',
                                'Deposits that apply — or refund — through recorded paths',
                                'Automated customer updates on every status change',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The whole bench</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Intake to invoice, nothing verbal</h2>
                        <p className="mt-5 text-slate-500">The job, the device, the money and the customer — all tracked, all connected to the same system that runs your till.</p>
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

            {/* workflow */}
            <section id="repair-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The workflow
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Four moves to a paid pickup</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">Book, work, bill, collect — each step writes into the next, and the customer hears about the ones that matter.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Care &amp; custody</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Other people\u2019s devices, handled properly</h2>
                        <p className="mt-5 text-slate-300">Customers hand you their phone — and often their passcode. The controls are built for that responsibility.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What a job looks like inside</h2>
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
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center"><Zap size={24} /></span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Run the bench like the till</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">Repairs &amp; service jobs ship with every plan — alongside notifications, inventory, loyalty and the rest of the platform.</p>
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
