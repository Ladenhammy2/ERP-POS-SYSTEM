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
        title: 'Stock, batches & expiry',
        body: 'FEFO batch picking, expiry alerts, transfers and adjustments — accurate stock across every branch.',
    },
    {
        n: '03',
        icon: HandCoins,
        title: 'Sales & credit ledgers',
        body: 'Cash, credit and held sales with customer limits, running ledgers, returns and exchange handling.',
    },
];

export default function Pillars() {
    return (
        <section className="relative py-14 sm:py-20 lg:py-28 overflow-hidden">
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

                <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-x-10 gap-y-12">
                    {/* 01 — flagship: offline POS */}
                    <div className="reveal sm:col-span-2">
                        <div className="grid md:grid-cols-2 gap-10">
                            <div>
                                <span className="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[#00b4a0]">
                                    <WifiOff size={12} /> Flagship
                                </span>
                                <h3 className="mt-4 flex items-center gap-2.5 text-2xl font-extrabold tracking-tight text-slate-900">
                                    <Monitor size={24} className="text-[#00b4a0]" /> Offline POS terminal
                                </h3>
                                <p className="mt-3 text-sm text-slate-500 leading-relaxed">
                                    Sell with zero internet — every sale queues on the device and
                                    syncs to the server when you reconnect.
                                </p>
                                <ul className="mt-5 space-y-2">
                                    {OFFLINE_POINTS.map((pt) => (
                                        <li key={pt} className="flex items-center gap-2.5 text-[13px] text-slate-600">
                                            <CheckCircle2 size={15} className="shrink-0 text-[#00b4a0]" />
                                            {pt}
                                        </li>
                                    ))}
                                </ul>
                            </div>

                            {/* outbox mini-list */}
                            <div>
                                <p className="inline-flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                                    <WifiOff size={13} /> Offline outbox
                                    <span className="font-medium text-slate-300 normal-case">· 3 sales</span>
                                </p>
                                <ul className="mt-4 divide-y divide-slate-100">
                                    {OUTBOX.map((q) => (
                                        <li key={q.ref} className="flex items-center justify-between py-2.5">
                                            <span className="text-sm font-bold tracking-wide text-slate-800">{q.ref}</span>
                                            {q.synced ? (
                                                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#00b4a0]">
                                                    <CheckCircle2 size={14} /> Synced
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-amber-500">
                                                    <RefreshCw size={13} /> Queued
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                                <p className="mt-3 text-[11px] text-slate-400">
                                    Posts automatically the moment you're back online
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* 02 & 03 — compact pillars */}
                    {CARDS.map((p, i) => (
                        <div
                            key={p.n}
                            className="reveal"
                            style={{ '--reveal-delay': `${(i + 1) * 90}ms` }}
                        >
                            <span className="inline-flex items-center gap-2.5 text-[#00b4a0]">
                                <p.icon size={18} />
                                <h3 className="text-base font-bold text-slate-900">{p.title}</h3>
                            </span>
                            <p className="mt-2.5 text-sm text-slate-500 leading-relaxed">{p.body}</p>
                        </div>
                    ))}

                    {/* 04 — reports, wide with mini chart */}
                    <div className="reveal sm:col-span-2" style={{ '--reveal-delay': '180ms' }}>
                        <div className="grid md:grid-cols-2 gap-10 items-center">
                            <div>
                                <span className="inline-flex items-center gap-2.5 text-[#00b4a0]">
                                    <BarChart3 size={18} />
                                    <h3 className="text-base font-bold text-slate-900">Reports & analytics</h3>
                                </span>
                                <p className="mt-2.5 text-sm text-slate-500 leading-relaxed">
                                    P&amp;L, stock, dead stock, trends and tax — 24+ live reports
                                    scoped to company and branch.
                                </p>
                            </div>
                            <div>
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
