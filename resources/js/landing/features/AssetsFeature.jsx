import React from 'react';
import {
    ArrowLeft, ArrowRight, Landmark, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle, Zap,
    Monitor, Wrench, Clock, Eye, ClipboardList, Store,
    UserCheck, History, Paperclip, ImageIcon, RotateCcw,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Landmark, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'A real asset register',
        body: 'Every item — vehicle, laptop, machine, freezer — on one record with category, value, branch and a photo for identification.',
    },
    {
        icon: UserCheck, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Know who has what',
        body: 'Allocate an asset to a person or a branch — custody is a record, not a hallway rumor.',
    },
    {
        icon: RotateCcw, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Revocations keep the story',
        body: 'Hand it back and the revocation lands in a separate history — you can always see who held it, when, and when it came home.',
    },
    {
        icon: Wrench, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Maintenance on the record',
        body: 'Services, repairs and inspections log against the asset with cost, notes and attachments — receipts and invoices attached.',
    },
    {
        icon: History, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Complete = documented',
        body: 'A maintenance job closes with a complete action — open work stays visible until someone signs it off.',
    },
    {
        icon: ImageIcon, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Photos, not descriptions',
        body: 'An asset carries its image — the laptop in the record is the laptop in the locker.',
    },
    {
        icon: Store, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Branch-level custody',
        body: 'Assets belong to a company and a branch — each location answers for its own equipment.',
    },
    {
        icon: ClipboardList, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Your categories, your fields',
        body: 'Asset categories and module settings shape the register to your business — vehicles track differently than servers.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Register the asset', body: 'Name, category, value, branch, photo — the item enters the books once and stays findable forever.' },
    { n: '02', title: 'Allocate custody', body: 'Hand it to a person or a branch — the allocation records who is responsible from that moment.' },
    { n: '03', title: 'Log the upkeep', body: 'Services and repairs land on the asset with costs and attachments — open maintenance stays visible until completed.' },
    { n: '04', title: 'Revoke & reuse', body: 'Custody returns through revocation — history intact, the asset ready for its next holder.' },
];

const TRUST = [
    { icon: History, title: 'Custody has a memory', body: 'Allocations and revocations are separate records — the chain of who-held-what can always be reconstructed.' },
    { icon: ListChecks, title: 'Maintenance, itemized', body: 'Every service carries cost, notes and completion state — "we fixed that" becomes a documented fact with attachments.' },
    { icon: Lock, title: 'Scoped per branch', body: 'A location answers for its own equipment — head office sees the whole register, a branch sees its shelf.' },
    { icon: Paperclip, title: 'Proof attaches', body: 'Service invoices, photos and documents attach to the maintenance record — the paper trail files itself.' },
    { icon: Eye, title: 'Open work can\u2019t hide', body: 'Incomplete maintenance stays listed until someone completes it — scheduled upkeep doesn\u2019t quietly lapse.' },
    { icon: ShieldCheck, title: 'Same tenant walls', body: 'Company and branch scoping applies to assets exactly like stock and sales.' },
];

const CAN = [
    'Register every asset with category, value, branch and photo',
    'Allocate items to people or branches — custody is a record',
    'Revoke allocations with the whole hand-over history preserved',
    'Log maintenance with cost, notes, attachments and completion state',
    'See open vs completed upkeep at a glance',
    'Scope the register per company and per branch like everything else',
];

const CANT = [
    'Lose custody — allocations and revocations are separate, kept records',
    'Let a service lapse silently — open maintenance stays visible until completed',
    'Confuse the register — the asset\u2019s photo is on its record',
    'Blur branches — each location answers for its own equipment',
    'Misplace the paperwork — invoices and receipts attach to the record',
    'Mix tenants — the same company walls hold here too',
];

/* ----------------------------- mocks ----------------------------- */

function AssetMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Monitor size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">MacBook Pro 14&rdquo; — AST-0042</p>
                    <p className="text-[11px] text-slate-400">IT Equipment · Main Branch · $2,140.00</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">
                    Allocated
                </span>
            </div>
            <div className="rounded-xl bg-white border border-slate-100 p-3.5 space-y-2">
                <p className="text-[10px] font-bold uppercase tracking-widest text-slate-400">Custody chain</p>
                {[
                    ['Registered', 'Jan 2025', 'System'],
                    ['Allocated → Brian Kimani (IT)', '03 Feb', 'current holder'],
                    ['Prev: Store pool', 'Jan', 'revoked 03 Feb'],
                ].map(([e, d, tag]) => (
                    <div key={e} className="flex items-center justify-between text-[11px]">
                        <span className="text-slate-600">{e}</span>
                        <span className="text-slate-400 shrink-0 ml-2">{d}{tag && <b className="text-[#0795ad] ml-1">· {tag}</b>}</span>
                    </div>
                ))}
            </div>
            <div className="grid grid-cols-2 gap-2.5 text-center">
                {[
                    ['Maintenance entries', '3'],
                    ['Upkeep to date', '$180.00'],
                ].map(([k, v]) => (
                    <div key={k} className="bg-white rounded-xl border border-slate-100 py-2.5 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[14px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
        </div>
    );
}

function AllocateMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <UserCheck size={16} className="text-[#0795ad]" /> Allocation — AST-0042
            </p>
            <div className="flex items-center gap-3 text-[12px] font-semibold text-slate-600">
                <span className="flex items-center gap-1.5"><Store size={14} className="text-[#00b4a0]" /> Store pool</span>
                <ArrowRight size={14} className="text-slate-300" />
                <span className="flex items-center gap-1.5"><UserCheck size={14} className="text-[#6366f1]" /> Brian Kimani · IT</span>
            </div>
            <div className="rounded-xl bg-[#faf7fd] px-3.5 py-2.5 text-[11px] text-slate-500">
                Allocated by Mariam · 03 Feb, 10:14 — with the note "permanent assignment, replaces AST-0019".
            </div>
            <p className="text-[11px] text-slate-400">From this moment, Brian is the recorded custodian — until a revocation says otherwise.</p>
        </div>
    );
}

function MaintenanceMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Wrench size={16} className="text-[#0795ad]" /> Maintenance — AST-0042
                </p>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Completed</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Battery replacement', '$120.00', 'invoice-8821.pdf attached', true],
                    ['Screen calibration', '$60.00', 'no attachment', true],
                    ['Firmware check', '—', 'scheduled Fri', false],
                ].map(([s, c, note, done]) => (
                    <div key={s} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div>
                            <p className="font-semibold text-slate-700">{s}</p>
                            <p className="text-[10px] text-slate-400 flex items-center gap-1">
                                {note.includes('.pdf') ? <Paperclip size={9} /> : null}{note}
                            </p>
                        </div>
                        <span className="flex items-center gap-2">
                            <b className="text-slate-700">{c}</b>
                            {done ? <CheckCircle2 size={13} className="text-[#00b4a0]" /> : <Clock size={13} className="text-[#f08a3c]" />}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function RevokeMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <RotateCcw size={16} className="text-[#0795ad]" /> Revoked — kept, not erased
            </p>
            <div className="space-y-1.5 text-[11px] text-slate-500">
                <p className="flex justify-between"><span>Brian Kimani → store pool</span><span className="text-slate-400">03 Feb</span></p>
                <p className="flex justify-between"><span>Store pool → Grace Otieno (Sales)</span><span className="text-slate-400">15 Aug</span></p>
                <p className="flex justify-between"><span>Grace Otieno → Brian Kimani</span><span className="text-[#0795ad] font-bold">current</span></p>
            </div>
            <div className="rounded-xl bg-[#e6faf7]/50 border border-[#00b4a0]/15 px-3.5 py-2.5 text-[11px] text-slate-600 flex items-start gap-2">
                <History size={13} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                Every hand-off lives in the revoked list — the audit question "who had it in August?" takes five seconds.
            </div>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Custody',
        title: 'Hand-overs with a paper trail',
        body: 'Allocate an asset to a person or a branch — the record names who\u2019s responsible, when it changed hands, and by whose action.',
        mock: <AllocateMock />,
    },
    {
        tag: 'Upkeep',
        title: 'Maintenance with receipts',
        body: 'Services log with cost, notes and attachments; scheduled work stays visibly open until someone completes it.',
        mock: <MaintenanceMock />,
    },
    {
        tag: 'History',
        title: 'The story survives the hand-offs',
        body: 'Revocations live in their own list — the full chain of custody is always one filter away, years later.',
        mock: <RevokeMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function AssetsFeature({ onBack, onRegister, onLogin }) {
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
                        <Landmark size={18} className="text-[#4be0cb]" /> Assets Management
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Assets Management
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Your equipment,<br />on the record.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        A fixed-asset register with photos, custody allocations and
                        revocations, and maintenance history with attachments —
                        per branch, permanently.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('assets-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Custody chains preserved &middot; maintenance with attachments &middot; branch-scoped
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><AssetMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">What you own, who holds it</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'One register — every asset with category, value, branch and photo',
                                'Allocations name the custodian; revocations keep the history',
                                'Maintenance logs carry cost, attachments and completion state',
                                'Branch-scoped like stock and sales — each site answers for its kit',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The whole register</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Everything a fixed asset does, logged</h2>
                        <p className="mt-5 text-slate-500">Registration, custody, upkeep and history — the questions "where is it?", "who has it?" and "what did it cost us?" always have answers.</p>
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
            <section id="assets-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The lifecycle
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Register, allocate, maintain, repeat</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">An asset writes its own biography — who held it, what it needed, what it cost — for as long as you own it.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Accountability</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Custody that stands up to questions</h2>
                        <p className="mt-5 text-slate-300">When an auditor — or an insurer — asks about an asset, the register answers with records, not memory.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What an asset's life looks like</h2>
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Own less confusion, more certainty</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">Asset management ships with every plan — alongside inventory, repairs, accounting and the rest of the platform.</p>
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
