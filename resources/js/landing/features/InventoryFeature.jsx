import React from 'react';
import {
    ArrowLeft, ArrowRight, Boxes, Package, CheckCircle2,
    ShieldCheck, Lock, ListChecks, Eye, AlertTriangle, Ban,
    Layers, CalendarX, ArrowLeftRight, PackagePlus, SlidersHorizontal,
    Bell, Store, WifiOff, Scale, XCircle, MinusCircle, Zap,
    ClipboardList, Truck, Clock,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    { icon: Boxes, tint: 'bg-[#e6faf7] text-[#00b4a0]', title: 'Live branch quantities', body: 'On-hand per branch, updated the moment a sale, purchase or transfer posts — no nightly counts.' },
    { icon: Layers, tint: 'bg-[#eef2ff] text-[#6366f1]', title: 'Batches & FEFO', body: 'Every lot tracked by batch and expiry — the oldest-expiring stock always sells first, automatically.' },
    { icon: CalendarX, tint: 'bg-[#fdeef7] text-[#d15ba3]', title: 'Expiry guard', body: 'Expired stock can\u2019t reach a sale — the server rejects it, and a write-off adjustment is one step away.' },
    { icon: ArrowLeftRight, tint: 'bg-[#fff3e8] text-[#f08a3c]', title: 'Branch transfers', body: 'Move stock between shelves with receipts at both ends — in-transit quantities stay visible.' },
    { icon: PackagePlus, tint: 'bg-[#e6faf7] text-[#00b4a0]', title: 'Opening stock', body: 'Bring your existing shelves in fast — quantities, costs and expiry dates captured per batch.' },
    { icon: SlidersHorizontal, tint: 'bg-[#eef2ff] text-[#6366f1]', title: 'Adjustments & write-offs', body: 'Damages, shrinkage and recounts post as reason-coded corrections — never silent edits.' },
    { icon: Bell, tint: 'bg-[#fdeef7] text-[#d15ba3]', title: 'Reorder & expiry alerts', body: 'Low-stock thresholds per branch and 30-day expiry warnings surface before they cost a sale.' },
    { icon: WifiOff, tint: 'bg-[#fff3e8] text-[#f08a3c]', title: 'Offline-proof selling', body: 'The till keeps drawing stock offline; the server re-validates every replayed sale on sync.' },
];

const HOW_STEPS = [
    { n: '01', title: 'Receive', body: 'Purchases and opening stock land as batches — supplier, unit cost and expiry captured once, per lot.' },
    { n: '02', title: 'Shelve by lot', body: 'On-hand lives per branch, per product, per batch — stock is never a single undifferentiated pile.' },
    { n: '03', title: 'Sell & move', body: 'Sales draw FEFO automatically; transfers move lots between branches with receipts at both ends.' },
    { n: '04', title: 'Count & reconcile', body: 'Alerts flag low stock and short dates; reason-coded adjustments correct reality — audit-trailed.' },
];

const TRUST = [
    { icon: ListChecks, title: 'Every movement logged', body: 'Sale, purchase, transfer, adjustment — each movement records who did it, when, and why.' },
    { icon: Ban, title: 'Expired never sells', body: 'A server-side policy strips expired lots from every picker and flat-out rejects a forced pick — at the till and in the back office.' },
    { icon: Store, title: 'Branch-scoped truth', body: 'Each shelf reports its own numbers. Permissions decide who can transfer, adjust or write off.' },
    { icon: WifiOff, title: 'Honest offline', body: 'Offline sales draw down the device snapshot, then re-validate server-side on sync — oversells surface as flagged discrepancies, never silent.' },
    { icon: Scale, title: 'Costing that holds up', body: 'Weighted-average or FIFO valuation stays consistent from purchase through to the accounting ledger.' },
    { icon: Lock, title: 'Tenant-isolated', body: 'Company and branch scope is enforced on every query — nobody sees another business\u2019s shelves.' },
];

const CAN = [
    'Track live on-hand quantities per branch, per product, per batch',
    'Draw stock FEFO — the oldest-expiring lot sells first, automatically',
    'Block expired stock at sale time and warn on lots expiring within 30 days',
    'Transfer between branches with receipts, in-transit status and a full trail',
    'Post opening stock and reason-coded adjustments in minutes',
    'Keep selling through outages — offline sales reconcile on sync',
];

const CANT = [
    'Sell you expired stock — the server rejects it outright',
    'Let a transfer vanish — both ends are receipted and logged',
    'Hide a shrinkage — adjustments need a reason and a named user',
    'Let an offline till oversell silently — mismatches are flagged, not dropped',
    'Split stock from accounting — valuation posts straight to the ledger',
    'Mix up branches — every shelf reports its own numbers',
];

/* ----------------------------- mocks ----------------------------- */

function StockMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            {/* product header */}
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Package size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900 truncate">Amoxicillin 250mg — Capsules</p>
                    <p className="text-[11px] text-slate-400">SKU AMX-250 · Antibiotics</p>
                </div>
                <span className="text-[11px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">
                    300 units
                </span>
            </div>

            {/* branch split */}
            <div className="grid grid-cols-2 gap-2.5">
                {[
                    { branch: 'Main Branch', qty: '214 units' },
                    { branch: 'Westside', qty: '86 units' },
                ].map((b) => (
                    <div key={b.branch} className="flex items-center gap-2.5 bg-white rounded-xl border border-slate-100 px-3.5 py-3">
                        <Store size={15} className="text-[#0795ad] shrink-0" />
                        <div className="min-w-0">
                            <p className="text-[11px] font-bold text-slate-700 truncate">{b.branch}</p>
                            <p className="text-[11px] text-slate-400">{b.qty} on hand</p>
                        </div>
                    </div>
                ))}
            </div>

            {/* batches */}
            <div className="overflow-hidden rounded-xl border border-slate-100 bg-white">
                <table className="w-full text-[11px]">
                    <thead>
                        <tr className="bg-[#faf7fd] text-slate-400">
                            {['Batch', 'Qty', 'Expiry', 'Status'].map((h) => (
                                <th key={h} className="px-3 py-1.5 text-left font-semibold">{h}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        <tr className="border-t border-slate-50">
                            <td className="px-3 py-1.5 font-semibold text-slate-700">BX-097</td>
                            <td className="px-3 py-1.5 text-slate-500">45</td>
                            <td className="px-3 py-1.5 text-slate-500">18 Dec</td>
                            <td className="px-3 py-1.5"><span className="text-[10px] font-bold text-[#f08a3c] bg-[#fff3e8] px-2 py-0.5 rounded-full">FEFO — sells first</span></td>
                        </tr>
                        <tr className="border-t border-slate-50">
                            <td className="px-3 py-1.5 font-semibold text-slate-700">BX-104</td>
                            <td className="px-3 py-1.5 text-slate-500">120</td>
                            <td className="px-3 py-1.5 text-slate-500">12 Jan</td>
                            <td className="px-3 py-1.5"><span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2 py-0.5 rounded-full">In date</span></td>
                        </tr>
                        <tr className="border-t border-slate-50">
                            <td className="px-3 py-1.5 font-semibold text-slate-700">BX-112</td>
                            <td className="px-3 py-1.5 text-slate-500">135</td>
                            <td className="px-3 py-1.5 text-slate-500">02 Mar</td>
                            <td className="px-3 py-1.5"><span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2 py-0.5 rounded-full">In date</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Layers size={12} className="text-[#00b4a0]" /> Oldest expiry draws first — expired lots never reach the till.
            </p>
        </div>
    );
}

function TransferMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <ArrowLeftRight size={16} className="text-[#0795ad]" /> Transfer TR-1042
                </p>
                <span className="text-[10px] font-bold text-[#f08a3c] bg-[#fff3e8] px-2.5 py-1 rounded-full">In transit</span>
            </div>
            <div className="flex items-center gap-3 text-[12px] font-semibold text-slate-600">
                <span className="flex items-center gap-1.5"><Store size={14} className="text-[#00b4a0]" /> Main Branch</span>
                <Truck size={15} className="text-slate-300" />
                <span className="flex items-center gap-1.5"><Store size={14} className="text-[#6366f1]" /> Westside</span>
            </div>
            <div className="space-y-1.5 text-[12px] text-slate-500">
                <p className="flex justify-between"><span>Amoxicillin 250mg · BX-104</span><b className="text-slate-700">40 units</b></p>
                <p className="flex justify-between"><span>Vitamin C 1000mg · BX-112</span><b className="text-slate-700">25 units</b></p>
                <p className="flex justify-between"><span>Paracetamol 500mg · BX-097</span><b className="text-slate-700">60 units</b></p>
            </div>
            <p className="text-[11px] text-slate-400 border-t border-slate-50 pt-3">
                Sent by <b className="text-slate-500">Mariam</b> · awaiting receipt at Westside — quantities stay visible in transit.
            </p>
        </div>
    );
}

function ExpiryMock() {
    return (
        <div className="rounded-3xl bg-white border border-amber-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center gap-2.5">
                <span className="w-9 h-9 rounded-xl bg-amber-50 text-amber-500 flex items-center justify-center">
                    <AlertTriangle size={17} />
                </span>
                <div>
                    <p className="text-sm font-bold text-slate-900">Short-expiry warning</p>
                    <p className="text-[11px] text-slate-400">Shown before checkout completes</p>
                </div>
            </div>
            <div className="rounded-xl bg-amber-50/70 border border-amber-100 px-4 py-3 text-[12px] text-slate-600 space-y-1.5">
                <p className="flex justify-between"><span>Paracetamol 500mg</span><span>batch <b>BX-104</b> · expires in <b>18 days</b></span></p>
                <p className="flex justify-between"><span>Antacid Suspension</span><span>batch <b>AN-031</b> · expires in <b>26 days</b></span></p>
            </div>
            <p className="text-[11px] text-slate-400">
                FEFO draws these lots first — the warning keeps the sale honest, it never blocks it.
            </p>
        </div>
    );
}

function AdjustMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <ClipboardList size={16} className="text-[#0795ad]" /> Adjustment ADJ-218
                </p>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Posted</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    { name: 'Amoxicillin 250mg', change: '−6', why: 'Damaged in transit' },
                    { name: 'Insulin Pen 100IU', change: '−2', why: 'Cold-chain failure' },
                    { name: 'Vitamin C 1000mg', change: '+4', why: 'Recount correction' },
                ].map((r) => (
                    <div key={r.name} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div>
                            <p className="font-semibold text-slate-700">{r.name}</p>
                            <p className="text-[11px] text-slate-400">{r.why}</p>
                        </div>
                        <b className={r.change.startsWith('+') ? 'text-[#00b4a0]' : 'text-[#d15ba3]'}>{r.change}</b>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Clock size={12} /> Reason-coded, named user, timestamp — permanent part of the audit trail.
            </p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Transfers',
        title: 'Move stock without the phone calls',
        body: 'Send a transfer from one shelf to another — the receiving branch sees it arrive, quantities stay visible while in transit, and both ends of the paperwork write themselves.',
        mock: <TransferMock />,
    },
    {
        tag: 'Expiry control',
        title: 'Warnings before the bin, not after',
        body: 'Thirty days out, the till starts flagging short-dated lots at checkout — while FEFO quietly draws them first. Expired stock never reaches a picker; write-offs stay reason-coded.',
        mock: <ExpiryMock />,
    },
    {
        tag: 'Adjustments',
        title: 'Correct the shelf, keep the story',
        body: 'Damages, shrinkage and recounts post as reason-coded adjustments with a named user and timestamp — the numbers get fixed and the audit trail stays intact.',
        mock: <AdjustMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function InventoryFeature({ onBack, onRegister, onLogin }) {
    const scrollTo = (id) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth' });

    return (
        <div className="fixed inset-0 z-[90] overflow-y-auto bg-white font-display text-slate-600 antialiased">
            {/* hero band — dark navy, integrated nav, rounded bottom edge */}
            <section
                className="relative overflow-hidden rounded-b-[2.5rem] sm:rounded-b-[3.5rem]"
                style={{ background: 'linear-gradient(165deg, #0d0b2a 0%, #171748 52%, #0a3f52 135%)' }}
            >
                <div
                    className="pointer-events-none absolute inset-0"
                    style={{ background: 'radial-gradient(55% 45% at 50% 38%, rgba(20,184,207,0.18), transparent 70%)' }}
                />

                {/* nav */}
                <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-20 flex items-center justify-between">
                    <button
                        onClick={onBack}
                        className="inline-flex items-center gap-2 text-sm font-semibold text-white/70 hover:text-white transition-colors"
                    >
                        <ArrowLeft size={17} /> Back to features
                    </button>
                    <span className="hidden sm:flex items-center gap-2 text-sm font-bold text-white">
                        <Boxes size={18} className="text-[#4be0cb]" /> Inventory
                    </span>
                    <button
                        onClick={onRegister}
                        className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition"
                        style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                    >
                        Start Free
                    </button>
                </div>

                {/* hero copy */}
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Inventory &amp; Stock Tracking
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Know what you have.<br />On every shelf.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Live quantities per branch, batches with first-expiry-first-out drawdown,
                        transfers, adjustments and alerts — stock that tells the truth,
                        online or off.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button
                            onClick={onRegister}
                            className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition"
                            style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                        >
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button
                            onClick={() => scrollTo('inventory-flow')}
                            className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition"
                        >
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Server-enforced expiry policy &middot; branch-scoped &middot; fully audit-trailed
                    </p>
                </div>
            </section>

            {/* intro cards — product stock view + core focus */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3">
                        <StockMock />
                    </div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">
                            Stock you can trust
                        </h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'One number per shelf — live, per branch, never a spreadsheet estimate',
                                'FEFO batch drawdown — oldest-expiring lots sell first, automatically',
                                'Expired stock can\u2019t be sold — the server rejects it outright',
                                'Every movement audit-trailed — who, when, what and why',
                            ].map((pt) => (
                                <li key={pt} className="flex items-start gap-3 text-sm text-slate-600">
                                    <CheckCircle2 size={17} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                                    {pt}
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Everything counts</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            From the loading dock to the till
                        </h2>
                        <p className="mt-5 text-slate-500">
                            The whole lifecycle of a unit of stock — receiving, shelving, selling and correcting — lives in one ledger.
                        </p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {CAPABILITIES.map((d, i) => (
                            <div
                                key={d.title}
                                className="reveal group bg-white rounded-3xl p-6 border border-slate-100 shadow-sm hover:shadow-lg hover:-translate-y-1 transition-all duration-300"
                                style={{ '--reveal-delay': `${(i % 4) * 80}ms` }}
                            >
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
            <section id="inventory-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                                How it works
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                                One unit, one story — start to finish
                            </h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">
                            Every quantity on screen is the sum of real movements — nothing is typed over, everything is traceable.
                        </p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {HOW_STEPS.map((s, i) => (
                            <div
                                key={s.n}
                                className="reveal relative bg-white border border-slate-100 rounded-3xl p-7 shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300 overflow-hidden"
                                style={{ '--reveal-delay': `${i * 90}ms` }}
                            >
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
                <div
                    className="absolute inset-0"
                    style={{ background: 'linear-gradient(130deg, #0f172a 0%, #155e6b 62%, #0795ad 130%)' }}
                />
                <div className="pointer-events-none absolute -top-24 -left-24 w-96 h-96 rounded-full bg-[#00b4a0]/20 blur-3xl" />
                <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Accuracy &amp; control</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            Stock figures your accountant trusts
                        </h2>
                        <p className="mt-5 text-slate-300">
                            The rules that keep inventory honest run on the server — not on good intentions at the till.
                        </p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
                        {TRUST.map((t, i) => (
                            <div
                                key={t.title}
                                className="reveal rounded-3xl bg-white/[0.07] ring-1 ring-white/10 backdrop-blur-sm p-7 hover:bg-white/[0.11] transition-colors duration-300"
                                style={{ '--reveal-delay': `${(i % 3) * 90}ms` }}
                            >
                                <span className="inline-flex w-11 h-11 rounded-2xl bg-white/10 ring-1 ring-white/15 items-center justify-center text-[#8ef0e2]">
                                    <t.icon size={20} />
                                </span>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">A day in stock</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            The jobs it quietly does for you
                        </h2>
                    </div>
                    <div className="mt-14 space-y-10">
                        {SCENARIOS.map((sc, i) => (
                            <div
                                key={sc.tag}
                                className="reveal grid md:grid-cols-2 gap-6 items-center"
                                style={{ '--reveal-delay': `${(i % 2) * 90}ms` }}
                            >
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            What it does — and what it never will
                        </h2>
                    </div>
                    <div className="mt-14 grid md:grid-cols-2 gap-6">
                        <div className="reveal rounded-3xl bg-[#e6faf7]/60 border border-[#00b4a0]/15 p-8">
                            <h3 className="flex items-center gap-2.5 font-bold text-slate-900">
                                <CheckCircle2 size={20} className="text-[#00b4a0]" /> It can
                            </h3>
                            <ul className="mt-5 space-y-3">
                                {CAN.map((c) => (
                                    <li key={c} className="flex items-start gap-2.5 text-sm text-slate-600">
                                        <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                                        {c}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="reveal rounded-3xl bg-white border border-slate-100 shadow-sm p-8" style={{ '--reveal-delay': '90ms' }}>
                            <h3 className="flex items-center gap-2.5 font-bold text-slate-900">
                                <MinusCircle size={20} className="text-slate-400" /> It never will
                            </h3>
                            <ul className="mt-5 space-y-3">
                                {CANT.map((c) => (
                                    <li key={c} className="flex items-start gap-2.5 text-sm text-slate-500">
                                        <XCircle size={15} className="mt-0.5 shrink-0 text-slate-300" />
                                        {c}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            {/* CTA band */}
            <section className="py-16 lg:py-20">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div
                        className="reveal relative rounded-3xl p-10 lg:p-14 text-center text-white shadow-2xl overflow-hidden"
                        style={{ background: 'linear-gradient(135deg, #0795ad 0%, #00b4a0 100%)' }}
                    >
                        <div className="pointer-events-none absolute -top-20 -right-20 w-72 h-72 rounded-full bg-white/10 blur-3xl" />
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center">
                            <Zap size={24} />
                        </span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold tracking-tight">
                            Count once, trust always
                        </h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">
                            Inventory ships with every plan — alongside POS, purchases, loyalty,
                            accounting and the rest of the platform.
                        </p>
                        <div className="relative mt-8 flex flex-wrap justify-center gap-4">
                            <button
                                onClick={onRegister}
                                className="inline-flex items-center gap-2.5 text-sm font-semibold bg-white text-[#0795ad] px-8 py-3.5 rounded-full shadow-lg hover:opacity-95 transition"
                            >
                                Start your free trial <ArrowRight size={16} />
                            </button>
                            <button
                                onClick={onBack}
                                className="text-sm font-semibold text-white border-2 border-white/40 px-8 py-3.5 rounded-full hover:bg-white/10 transition"
                            >
                                Explore all features
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <LandingFooter onLogin={onLogin} onRegister={onRegister} />
        </div>
    );
}
