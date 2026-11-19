import React from 'react';
import {
    ArrowLeft, ArrowRight, Bell, CalendarX, CalendarClock, CheckCircle2,
    ShieldCheck, Lock, ListChecks, Ban, Scale, XCircle, MinusCircle, Zap,
    ClipboardList, Clock, Layers, Store, FileText,
    AlertTriangle, Package, PackageX, ShoppingCart, RotateCcw,
    WifiOff, TrendingDown, BarChart3, Eye, Truck,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: CalendarClock, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'A 30-day expiry radar',
        body: 'Every batch with an expiry date shows up on the dashboard a month out — by product, by branch, with quantities and days remaining.',
    },
    {
        icon: ShoppingCart, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Warnings at the till',
        body: 'If a sale will draw a short-dated batch, checkout flags it before posting — the cashier knows exactly which lot and how many days are left.',
    },
    {
        icon: Ban, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Expired simply can\u2019t sell',
        body: 'Expired lots never appear in pickers, an explicit pick is refused with a clear error, and a sale coverable only by expired stock is blocked outright.',
    },
    {
        icon: Layers, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'FEFO does the first pass',
        body: 'First-expiry-first-out drawdown means the risky lot sells before the fresh one — automatically, on every sale.',
    },
    {
        icon: Bell, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Reorder levels per product',
        body: 'Set a reorder level and reorder quantity on any product — when on-hand dips to it, the product lands on the alert list.',
    },
    {
        icon: Package, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Suggested order quantities',
        body: 'The alert doesn\u2019t just say "low" — it proposes how many to buy: your reorder quantity, or the shortfall to the level, whichever is larger.',
    },
    {
        icon: Store, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Branch-aware, not blurry',
        body: 'Alerts name the shelves holding the stock — a shortage at Westside never masquerades as plenty because Main is full.',
    },
    {
        icon: BarChart3, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Reports when you need depth',
        body: 'Full batch-expiry reporting by product and branch, plus a low-stock report — the widgets flag it, the reports explain it.',
    },
];

const HOW_STEPS = [
    {
        n: '01', title: 'Set the tripwires',
        body: 'Give products a reorder level and order quantity; received batches carry their expiry dates. That\u2019s the whole setup.',
    },
    {
        n: '02', title: 'Watch the radar',
        body: 'The dashboard keeps two live lists — batches expiring within 30 days, and products at or below reorder level, out-of-stock first.',
    },
    {
        n: '03', title: 'Act at the till',
        body: 'FEFO draws the oldest-expiring lot automatically; checkout warns when the lot being sold is short-dated; expired stock is refused outright.',
    },
    {
        n: '04', title: 'Reorder or write off',
        body: 'Suggested quantities tell you what to buy; expired stock exits through a reason-coded write-off — never quietly deleted.',
    },
];

const TRUST = [
    {
        icon: Ban, title: 'Two walls, not one',
        body: 'Expired lots are filtered out of every picker AND rejected again server-side if forced — at the till, on sale forms, and on offline sync replay.',
    },
    {
        icon: Clock, title: 'Today means your today',
        body: 'Expiry is judged in the company timezone, not the server clock — a midnight-boundary batch never expires early or late by accident.',
    },
    {
        icon: AlertTriangle, title: 'Warns where it should',
        body: 'Short-dated sales warn but never block — the decision stays with the person at the counter. Blocking is reserved for truly expired stock.',
    },
    {
        icon: Scale, title: 'The same math everywhere',
        body: 'The checkout warning walks the same FEFO order the backend allocates — the batch it flags is the batch the sale will actually draw.',
    },
    {
        icon: WifiOff, title: 'Offline doesn\u2019t forgive',
        body: 'A sale queued offline still hits the expiry wall on sync — expired stock is the one thing replay never negotiates on.',
    },
    {
        icon: Lock, title: 'Scoped to your shelves',
        body: 'Alerts respect branch and permission boundaries — each user sees the shortages and expiries their role is meant to see.',
    },
];

const CAN = [
    'Flag every batch expiring within 30 days, per branch, on the dashboard',
    'Warn at checkout when a sale will draw a short-dated lot — before it posts',
    'Refuse expired stock outright: hidden in pickers, rejected if forced',
    'List products at or below reorder level, out-of-stock items first',
    'Suggest the order quantity — the shortfall or your reorder qty, whichever is bigger',
    'Report batch expiry and low stock in full when a widget isn\u2019t enough',
];

const CANT = [
    'Sell you an expired unit — server policy, not a setting someone can toggle off',
    'Let a short-dated sale slip by unnoticed — the warning names the batch and days left',
    'Cry wolf — the checkout warning counts only batches the sale will actually consume',
    'Hide a stockout behind another branch\u2019s shelves — locations are named per product',
    'Guess what to reorder — the suggestion is computed from your own level and on-hand',
    'Make expired stock vanish — it exits through a reason-coded write-off, audit-trailed',
];

/* ----------------------------- mocks ----------------------------- */

function AlertsMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#f08a3c]">
                    <Bell size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">Today&rsquo;s alerts</p>
                    <p className="text-[11px] text-slate-400">Main Branch · live</p>
                </div>
                <span className="text-[10px] font-bold text-[#d15ba3] bg-[#fdeef7] px-2.5 py-1 rounded-full shrink-0">
                    6 need attention
                </span>
            </div>

            <div className="grid sm:grid-cols-2 gap-3">
                {/* expiry column */}
                <div className="rounded-xl bg-white border border-slate-100 p-3.5 space-y-2">
                    <p className="text-[10px] font-bold uppercase tracking-widest text-[#f08a3c] flex items-center gap-1.5">
                        <CalendarX size={12} /> Expiring within 30 days
                    </p>
                    {[
                        ['Paracetamol 500mg', 'BX-104', '18d'],
                        ['Amoxicillin 250mg', 'BX-097', '23d'],
                        ['Antacid Susp.', 'AN-031', '26d'],
                    ].map(([n, b, d]) => (
                        <div key={b} className="flex items-center justify-between text-[11px]">
                            <span className="text-slate-600 truncate">{n} <span className="text-slate-400">· {b}</span></span>
                            <span className="font-bold text-[#f08a3c] shrink-0 ml-2">{d}</span>
                        </div>
                    ))}
                </div>
                {/* reorder column */}
                <div className="rounded-xl bg-white border border-slate-100 p-3.5 space-y-2">
                    <p className="text-[10px] font-bold uppercase tracking-widest text-[#d15ba3] flex items-center gap-1.5">
                        <PackageX size={12} /> At or below reorder level
                    </p>
                    {[
                        ['Insulin Pen 100IU', '0 on hand', 'out_of_stock'],
                        ['Vitamin C 1000mg', '12 of 50', 'low'],
                        ['Cough Syrup 100ml', '8 of 30', 'low'],
                    ].map(([n, s, st]) => (
                        <div key={n} className="flex items-center justify-between text-[11px]">
                            <span className="text-slate-600 truncate">{n}</span>
                            <span className={`font-bold shrink-0 ml-2 ${st === 'out_of_stock' ? 'text-[#d15ba3]' : 'text-slate-500'}`}>
                                {s}
                            </span>
                        </div>
                    ))}
                </div>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Eye size={12} className="text-[#00b4a0]" /> Out-of-stock sorts first — then biggest shortfall.
            </p>
        </div>
    );
}

function RadarMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <CalendarClock size={16} className="text-[#0795ad]" /> Expiry radar
                </p>
                <span className="text-[10px] font-bold text-slate-400 bg-[#faf7fd] px-2.5 py-1 rounded-full">30-day window</span>
            </div>
            <div className="overflow-hidden rounded-xl border border-slate-100">
                <table className="w-full text-[11px]">
                    <thead>
                        <tr className="bg-[#faf7fd] text-slate-400">
                            {['Product', 'Batch', 'Qty', 'Days left'].map((h) => (
                                <th key={h} className="px-3 py-1.5 text-left font-semibold">{h}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {[
                            ['Insulin Pen 100IU', 'IN-012', '20', '4d', 'text-[#d15ba3] bg-[#fdeef7]'],
                            ['Paracetamol 500mg', 'BX-104', '120', '18d', 'text-[#f08a3c] bg-[#fff3e8]'],
                            ['Amoxicillin 250mg', 'BX-097', '45', '23d', 'text-[#f08a3c] bg-[#fff3e8]'],
                        ].map(([n, b, q, d, chip]) => (
                            <tr key={b} className="border-t border-slate-50">
                                <td className="px-3 py-1.5 font-semibold text-slate-700">{n}</td>
                                <td className="px-3 py-1.5 text-slate-500">{b}</td>
                                <td className="px-3 py-1.5 text-slate-500">{q}</td>
                                <td className="px-3 py-1.5"><span className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${chip}`}>{d}</span></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <p className="text-[11px] text-slate-400">
                Company-timezone aware — a batch expiring today is flagged from the first minute of your day, not the server&rsquo;s.
            </p>
        </div>
    );
}

function CheckoutWarnMock() {
    return (
        <div className="rounded-3xl bg-white border border-amber-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center gap-2.5">
                <span className="w-9 h-9 rounded-xl bg-amber-50 text-amber-500 flex items-center justify-center">
                    <AlertTriangle size={17} />
                </span>
                <div>
                    <p className="text-sm font-bold text-slate-900">Short-expiry warning</p>
                    <p className="text-[11px] text-slate-400">Checkout · before the sale posts</p>
                </div>
            </div>
            <div className="rounded-xl bg-amber-50/70 border border-amber-100 px-4 py-3 text-[12px] text-slate-600 space-y-1.5">
                <p className="flex justify-between"><span>Paracetamol 500mg</span><span>batch <b>BX-104</b> · expires in <b>18 days</b></span></p>
                <p className="text-[11px] text-slate-400">This sale will draw 2 units from this lot — FEFO order, same as the server will allocate.</p>
            </div>
            <div className="flex items-center gap-2">
                <span className="text-[11px] font-bold text-white px-3 py-1.5 rounded-full" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                    Proceed with sale
                </span>
                <span className="text-[11px] text-slate-400">— a warning, not a wall</span>
            </div>
        </div>
    );
}

function ReorderMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <PackageX size={16} className="text-[#0795ad]" /> Reorder list
                </p>
                <span className="text-[10px] font-bold text-slate-400 bg-[#faf7fd] px-2.5 py-1 rounded-full">Sorted: stockouts first</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Insulin Pen 100IU', '0 on hand · level 10', 'Order 50', 'text-[#d15ba3] bg-[#fdeef7]'],
                    ['Vitamin C 1000mg', '12 on hand · level 50', 'Order 100', 'text-[#f08a3c] bg-[#fff3e8]'],
                    ['Cough Syrup 100ml', '8 on hand · level 30', 'Order 30', 'text-[#f08a3c] bg-[#fff3e8]'],
                ].map(([n, s, o, chip]) => (
                    <div key={n} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div>
                            <p className="font-semibold text-slate-700">{n}</p>
                            <p className="text-[11px] text-slate-400">{s}</p>
                        </div>
                        <span className={`text-[10px] font-bold px-2.5 py-1 rounded-full shrink-0 ml-2 ${chip}`}>{o}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Truck size={12} className="text-[#0795ad]" /> Suggested order = the larger of your reorder quantity and the shortfall — straight into a PO.
            </p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Expiry radar',
        title: 'Thirty days of warning, every day',
        body: 'The dashboard keeps a live list of every batch inside the expiry window — product, lot, quantity and days left — so a write-off is a decision, never a surprise.',
        mock: <RadarMock />,
    },
    {
        tag: 'At the till',
        title: 'The cashier knows before the receipt prints',
        body: 'When the sale is about to draw a short-dated batch, checkout names the lot and the days remaining — then lets the human decide. Warnings for the near-dated, refusals for the expired.',
        mock: <CheckoutWarnMock />,
    },
    {
        tag: 'Reordering',
        title: 'The alert tells you how much to buy',
        body: 'Every low-stock row carries a suggested order — your reorder quantity, or the shortfall back up to the level, whichever is larger. Stockouts sort to the top.',
        mock: <ReorderMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function ExpiryFeature({ onBack, onRegister, onLogin }) {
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
                        <Bell size={18} className="text-[#4be0cb]" /> Expiry &amp; Reorder Alerts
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
                        Expiry &amp; Reorder Alerts
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Sell it before it expires.<br />Restock before it runs out.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        A 30-day radar on every batch, a warning the moment a short-dated lot
                        reaches the till, and a reorder list that already knows how much to buy.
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
                            onClick={() => scrollTo('expiry-flow')}
                            className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition"
                        >
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Expired stock is refused server-side &middot; warnings never block a good sale
                    </p>
                </div>
            </section>

            {/* intro cards — alerts widget + core focus */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3">
                        <AlertsMock />
                    </div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">
                            Two leaks, both plugged
                        </h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Expiry — batches radar-flagged 30 days out, warned at checkout, refused when dead',
                                'Stockouts — reorder levels trip the moment on-hand hits them',
                                'Suggested order quantities — the buy list writes itself',
                                'FEFO underneath it all — oldest-expiring stock sells first',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Always watching</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            Alerts that earn their noise
                        </h2>
                        <p className="mt-5 text-slate-500">
                            Every flag is computed from live stock — nothing cries wolf, everything points at a real row.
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
            <section id="expiry-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                                How it works
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                                Set two numbers, sleep better
                            </h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">
                            Reorder level and order quantity on the product, an expiry date on the batch — the alerts take it from there.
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Enforcement &amp; precision</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            Soft warnings, hard walls — in the right places
                        </h2>
                        <p className="mt-5 text-slate-300">
                            Short-dated stock warns, expired stock refuses, and the math is identical at the counter and on the server.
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">In practice</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            What the alerts look like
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            Stop discovering waste after the fact
                        </h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">
                            Expiry &amp; reorder alerts ship with every plan — alongside inventory,
                            purchases, POS, loyalty and the rest of the platform.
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
