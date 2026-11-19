import React from 'react';
import {
    Monitor, PackageCheck, HandCoins, BarChart3,
    WifiOff, RefreshCw, CheckCircle2, TrendingUp,
} from 'lucide-react';

const OFFLINE_POINTS = [
    'Sales queue on the device — no lost tickets',
    'Syncs automatically, never double-posts',
    'Held sales & receipts keep working',
];

const OUTBOX = [
    { ref: 'INV-2081', synced: true },
    { ref: 'INV-2082', synced: false },
    { ref: 'INV-2083', synced: false },
];

const WEEK = [
    { d: 'M', h: 42 }, { d: 'T', h: 68 }, { d: 'W', h: 50 },
    { d: 'T', h: 82 }, { d: 'F', h: 60 }, { d: 'S', h: 95 }, { d: 'S', h: 74 },
];

const CARDS = [
    {
        n: '02',
        icon: PackageCheck,
        tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Stock, batches & expiry',
        body: 'FEFO batch picking, expiry alerts, transfers and adjustments — accurate stock across every branch.',
    },
    {
        n: '03',
        icon: HandCoins,
        tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Sales & credit ledgers',
        body: 'Cash, credit and held sales with customer limits, running ledgers, returns and exchange handling.',
    },
];

export default function Pillars() {
    return (
        <section className="relative py-20 lg:py-28 overflow-hidden">
            {/* pastel washes */}
            <div className="pointer-events-none absolute -top-32 -right-40 w-[34rem] h-[34rem] rounded-full bg-[#e6faf7] blur-3xl opacity-70" />
            <div className="pointer-events-none absolute bottom-0 -left-48 w-[30rem] h-[30rem] rounded-full bg-[#fdeef7] blur-3xl opacity-60" />

            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                    <div className="max-w-xl">
                        <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                            <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                            Why Sehacore
                        </span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            Everything your counter needs
                        </h2>
                    </div>
                    <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">
                        Four pillars carry the whole shop — sell, stock, collect
                        and report, all from the same till.
                    </p>
                </div>

                <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
                    {/* 01 — flagship: offline POS */}
                    <div
                        className="reveal relative sm:col-span-2 rounded-3xl p-8 lg:p-10 overflow-hidden text-white shadow-xl hover:shadow-2xl hover:-translate-y-1 transition-all duration-300"
                        style={{ background: 'linear-gradient(130deg, #0f172a 0%, #155e6b 62%, #0795ad 130%)' }}
                    >
                        <div className="pointer-events-none absolute -top-24 -left-24 w-72 h-72 rounded-full bg-[#00b4a0]/20 blur-3xl" />
                        <span className="absolute -top-2 right-4 text-[4.5rem] font-extrabold text-white/5 select-none leading-none">01</span>

                        <div className="relative grid md:grid-cols-2 gap-8 items-center">
                            <div>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-white/10 ring-1 ring-white/15 px-3 py-1 text-[11px] font-semibold uppercase tracking-wider text-[#8ef0e2]">
                                    <WifiOff size={12} /> Flagship
                                </span>
                                <span className="mt-5 inline-flex w-14 h-14 rounded-2xl bg-white/10 ring-1 ring-white/15 items-center justify-center text-[#8ef0e2]">
                                    <Monitor size={26} />
                                </span>
                                <h3 className="mt-5 text-2xl font-extrabold tracking-tight">Offline POS terminal</h3>
                                <p className="mt-3 text-sm text-slate-300 leading-relaxed">
                                    Sell with zero internet — every sale queues on the device and
                                    syncs to the server when you reconnect.
                                </p>
                                <ul className="mt-5 space-y-2">
                                    {OFFLINE_POINTS.map((pt) => (
                                        <li key={pt} className="flex items-center gap-2.5 text-[13px] text-slate-200">
                                            <CheckCircle2 size={15} className="shrink-0 text-[#4be0cb]" />
                                            {pt}
                                        </li>
                                    ))}
                                </ul>
                            </div>

                            {/* outbox mini-visual */}
                            <div className="rounded-2xl bg-white/[0.07] ring-1 ring-white/10 p-5 backdrop-blur-sm">
                                <div className="flex items-center justify-between">
                                    <p className="inline-flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wider text-white/60">
                                        <WifiOff size={13} /> Offline outbox
                                    </p>
                                    <span className="text-[11px] font-medium text-white/40">3 sales</span>
                                </div>
                                <div className="mt-4 space-y-2.5">
                                    {OUTBOX.map((q) => (
                                        <div key={q.ref} className="flex items-center justify-between rounded-xl bg-white/[0.08] ring-1 ring-white/10 px-4 py-3">
                                            <span className="text-sm font-bold tracking-wide">{q.ref}</span>
                                            {q.synced ? (
                                                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#4be0cb]">
                                                    <CheckCircle2 size={14} /> Synced
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-amber-300">
                                                    <RefreshCw size={13} /> Queued
                                                </span>
                                            )}
                                        </div>
                                    ))}
                                </div>
                                <p className="mt-4 text-[11px] text-white/45">
                                    Posts automatically the moment you're back online
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* 02 & 03 — compact pillars */}
                    {CARDS.map((p, i) => (
                        <div
                            key={p.n}
                            className="reveal group relative bg-white border border-slate-100 rounded-3xl p-7 shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300 overflow-hidden"
                            style={{ '--reveal-delay': `${(i + 1) * 90}ms` }}
                        >
                            <span className="absolute -top-2 right-4 text-[4.5rem] font-extrabold text-slate-100 select-none leading-none">
                                {p.n}
                            </span>
                            <span className={`relative inline-flex w-14 h-14 rounded-2xl items-center justify-center transition-transform duration-300 group-hover:scale-110 ${p.tint}`}>
                                <p.icon size={26} />
                            </span>
                            <h3 className="relative mt-6 text-lg font-bold text-slate-900">{p.title}</h3>
                            <p className="relative mt-3 text-sm text-slate-500 leading-relaxed">{p.body}</p>
                        </div>
                    ))}

                    {/* 04 — reports, wide with mini chart */}
                    <div
                        className="reveal group relative sm:col-span-2 bg-white border border-slate-100 rounded-3xl p-8 lg:p-10 shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300 overflow-hidden"
                        style={{ '--reveal-delay': '180ms' }}
                    >
                        <span className="absolute -top-2 right-4 text-[4.5rem] font-extrabold text-slate-100 select-none leading-none">04</span>
                        <div className="relative grid md:grid-cols-2 gap-8 items-center">
                            <div>
                                <span className="inline-flex w-14 h-14 rounded-2xl bg-[#fdeef7] text-[#d15ba3] items-center justify-center transition-transform duration-300 group-hover:scale-110">
                                    <BarChart3 size={26} />
                                </span>
                                <h3 className="mt-6 text-xl font-extrabold text-slate-900 tracking-tight">Reports & analytics</h3>
                                <p className="mt-3 text-sm text-slate-500 leading-relaxed">
                                    P&amp;L, stock, dead stock, trends and tax — 24+ live reports
                                    scoped to company and branch.
                                </p>
                            </div>
                            <div className="rounded-2xl border border-slate-100 bg-[#faf7fd] p-5">
                                <div className="flex items-center justify-between">
                                    <p className="text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                                        Sales this week
                                    </p>
                                    <span className="inline-flex items-center gap-1 rounded-full bg-[#e6faf7] px-2.5 py-1 text-[11px] font-bold text-[#00b4a0]">
                                        <TrendingUp size={12} /> +18%
                                    </span>
                                </div>
                                <div className="mt-4 flex h-20 items-end gap-1.5">
                                    {WEEK.map((b, i) => (
                                        <span
                                            key={i}
                                            className="flex-1 rounded-t-md bg-gradient-to-t from-[#0795ad]/20 to-[#00b4a0]"
                                            style={{ height: `${b.h}%` }}
                                        />
                                    ))}
                                </div>
                                <div className="mt-2 flex gap-1.5 text-[10px] font-semibold text-slate-400">
                                    {WEEK.map((b, i) => (
                                        <span key={i} className="flex-1 text-center">{b.d}</span>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
