import React from 'react';
import {
    ArrowLeft, ArrowRight, Gift, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle,
    Clock, Eye, Store, Crown,
    AlertTriangle, History, Percent, Ticket, Trophy,
    Coins, HandCoins, WifiOff, Sparkles,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Coins, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Points that earn on real sales',
        body: 'Customers earn on every completed sale — rates you set per company, with tier multipliers for your regulars.',
    },
    {
        icon: Crown, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Tiers with real multipliers',
        body: 'Bronze, Silver, Gold — spend thresholds promote a customer, and their earn rate climbs with the tier. Loyalty that visibly rewards.',
    },
    {
        icon: History, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'An append-only ledger',
        body: 'Every point movement is a row — earned, redeemed, expired, refunded, adjusted. A balance is a sum of history, not a number someone typed.',
    },
    {
        icon: HandCoins, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Redeem at the till, FIFO by default',
        body: 'Oldest points burn first — so expiring balances get used before fresh ones. Cashiers see the live balance at checkout.',
    },
    {
        icon: Clock, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Points that expire gracefully',
        body: 'Earned points age out on a schedule you choose — expiry writes its own ledger rows, so a customer\u2019s "where did my points go" has a paper trail.',
    },
    {
        icon: Percent, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Promotions beyond "X% off"',
        body: 'Discounts, BOGO, bundles, spend-based deals, happy hours — with stacking rules, exclusivity and time windows that the engine enforces identically everywhere.',
    },
    {
        icon: Ticket, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Promo codes, controlled',
        body: 'Issue codes with usage caps and validity windows — bulk-generate, export, validate at the till. A code can\u2019t exceed its own terms.',
    },
    {
        icon: WifiOff, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Promos and points, even offline',
        body: 'The offline snapshot carries promotions, codes and balances — the terminal applies them disconnected, and sync flags any anomaly for review.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Turn the program on', body: 'Set the earn rate, the redemption value and expiry — the program applies company-wide from the next sale.' },
    { n: '02', title: 'Customers earn automatically', body: 'Every completed sale writes ledger rows — tier multipliers apply, balances update, no cashier ritual needed.' },
    { n: '03', title: 'They burn oldest-first', body: 'Redemptions consume the oldest points before fresh ones — and anything that ages out expires as its own ledger entry.' },
    { n: '04', title: 'Watch it and adjust', body: 'Overview reports, per-customer accounts, manual adjustments with permission, and an audit tab that flags sync anomalies.' },
];

const TRUST = [
    { icon: History, title: 'A balance you can audit', body: 'Nothing updates a balance directly — every change is a ledger row with a reason. Disputes read the history, not a guess.' },
    { icon: ShieldCheck, title: 'Same price, every surface', body: 'One pricing engine, two implementations — PHP and JS are parity-tested, so the browser, the API and the offline terminal quote identical discounts.' },
    { icon: Lock, title: 'Server computes, always', body: 'Discounts and redemptions are validated server-side — a cart can request a code, but only the engine decides what it\u2019s worth.' },
    { icon: AlertTriangle, title: 'Refunds give points back honestly', body: 'A reversed sale restores redeemed points and claws back earned ones — loyalty math survives a return, in both directions.' },
    { icon: Eye, title: 'Anomalies flag, not fudge', body: 'Offline redemptions that don\u2019t reconcile land as FLAGGED audit rows for a human — the engine never quietly adjudicates your customers\u2019 points.' },
    { icon: Store, title: 'Scoped like the rest', body: 'The program belongs to the company; permissions gate viewing, managing, adjusting and exporting separately.' },
];

const CAN = [
    'Earn points on sales with per-tier multipliers',
    'Keep an append-only ledger — earn, redeem, expire, refund, adjust',
    'Run BOGO, bundles, discounts, spend deals and happy hours',
    'Issue promo codes with caps and windows, exportable in bulk',
    'Apply promos and redeem points at the till — online and offline',
    'Simulate a promotion against a cart before you ship it',
];

const CANT = [
    'Edit a balance without a ledger row — adjustments log too',
    'Stack what you marked exclusive — engine-enforced, not cashier-enforced',
    'Honor a dead promo code — caps and windows are checked at validation',
    'Lose points in a refund — reversals restore both directions',
    'Give two prices for the same cart — PHP/JS parity is test-pinned',
    'Hide an offline mismatch — it lands FLAGGED for human review',
];

/* ----------------------------- mocks ----------------------------- */

function ProgramMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Gift size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">Amina Wanjiru — loyalty account</p>
                    <p className="text-[11px] text-slate-400">Gold tier · member since Jan 2025</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">2,340 pts</span>
            </div>
            <div className="rounded-xl bg-white border border-slate-100 p-3.5 space-y-1.5">
                <p className="text-[10px] font-bold uppercase tracking-widest text-slate-400 pb-1">Ledger — newest first</p>
                {[
                    ['Earned', '+96 pts', 'INV-2026-0341 · Gold ×1.5', 'text-[#00b4a0]'],
                    ['Redeemed', '−500 pts', 'INV-2026-0338 · oldest first', 'text-[#d15ba3]'],
                    ['Refund reversal', '+200 pts', 'INV-2026-0289 returned', 'text-[#6366f1]'],
                    ['Expired', '−80 pts', 'points aged out Feb 28', 'text-slate-400'],
                ].map(([a, p, d, tint]) => (
                    <div key={d} className="flex items-center justify-between text-[12px]">
                        <span className="text-slate-600 truncate">{a} <span className="text-[10px] text-slate-400">· {d}</span></span>
                        <b className={`shrink-0 ml-2 ${tint}`}>{p}</b>
                    </div>
                ))}
            </div>
            <div className="grid grid-cols-3 gap-2.5 text-center">
                {[
                    ['Lifetime earned', '8,412'],
                    ['This month', '+640'],
                    ['Tier progress', 'Gold → keeps ×1.5'],
                ].map(([k, v]) => (
                    <div key={k} className="bg-white rounded-xl border border-slate-100 py-2.5 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[11px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
        </div>
    );
}

function PromoMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Percent size={16} className="text-[#0795ad]" /> Promotion — Weekend BOGO
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Type', 'Buy 2 get 1 free — beverages'],
                    ['Window', 'Sat 00:00 → Sun 23:59 weekly'],
                    ['Stacking', 'exclusive — won\u2019t combine'],
                    ['Code', 'not required — auto-applies'],
                ].map(([k, v]) => (
                    <div key={k} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <span className="text-slate-500">{k}</span>
                        <b className="text-slate-700 text-right">{v}</b>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-[#e6faf7]/50 border border-[#00b4a0]/15 px-3.5 py-2.5 text-[11px] text-slate-600 flex items-start gap-2">
                <Sparkles size={13} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                The cart engine evaluates it the same way in the browser, the API and the offline terminal — parity is test-pinned.
            </div>
        </div>
    );
}

function RedeemMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <HandCoins size={16} className="text-[#0795ad]" /> Redeeming at the till
            </p>
            <div className="rounded-xl bg-[#faf7fd] px-3.5 py-3 text-[12px] space-y-1.5">
                <p className="flex justify-between"><span className="text-slate-500">Cart total</span><b className="text-slate-700">$86.40</b></p>
                <p className="flex justify-between"><span className="text-slate-500">Amina\u2019s balance</span><b className="text-slate-700">2,340 pts</b></p>
                <p className="flex justify-between"><span className="text-slate-500">Redeem 1,000 pts</span><b className="text-[#00b4a0]">−$10.00</b></p>
                <p className="flex justify-between border-t border-dashed border-slate-200 pt-1.5"><span className="text-slate-700 font-bold">New total</span><b className="text-slate-900">$76.40</b></p>
            </div>
            <p className="text-[11px] text-slate-400">Oldest points burn first — the 800 expiring next month go before January\u2019s fresh earn.</p>
        </div>
    );
}

function AuditMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Eye size={16} className="text-[#0795ad]" /> When sync can\u2019t reconcile
            </p>
            <div className="rounded-xl bg-amber-50/70 border border-amber-100 px-3.5 py-3 space-y-1.5">
                <p className="text-[12px] font-semibold text-slate-700 flex items-center gap-2">
                    <AlertTriangle size={13} className="text-[#f08a3c]" /> FLAGGED — offline redeem over cap
                </p>
                <p className="text-[11px] text-slate-500">OFF-T2-0019 tried to burn 4,000 pts; the program\u2019s offline cap is 2,000. Sale posted, redemption held for review.</p>
            </div>
            <div className="flex gap-2.5 text-[11px] font-bold">
                <span className="flex-1 text-center text-white rounded-xl py-2.5" style={{ background: 'linear-gradient(90deg, #0795ad, #14b8cf)' }}>Resolve — honor it</span>
                <span className="flex-1 text-center text-slate-500 bg-slate-100 rounded-xl py-2.5">Resolve — drop it</span>
            </div>
            <p className="text-[11px] text-slate-400">A human adjudicates flagged anomalies — the engine never quietly decides your customers\u2019 points.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Promotions',
        title: 'Deals with rules, not vibes',
        body: 'BOGO, bundles, spend thresholds and happy hours — with stacking flags, exclusivity and windows the engine enforces identically on every surface.',
        mock: <PromoMock />,
    },
    {
        tag: 'Redemption',
        title: 'Points burn oldest-first, on paper',
        body: 'The cashier sees the balance, the customer pays less, and the ledger records exactly which points died to make it happen.',
        mock: <RedeemMock />,
    },
    {
        tag: 'Honesty',
        title: 'Edge cases get reviewed, not guessed',
        body: 'Offline activity that can\u2019t reconcile lands as a FLAGGED audit row — you decide whether the customer keeps the points.',
        mock: <AuditMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function LoyaltyFeature({ onBack, onRegister, onLogin }) {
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
                        <Gift size={18} className="text-[#4be0cb]" /> Loyalty &amp; Promotions
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Loyalty &amp; Promotions
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Make them<br />come back.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Tiered points with an audit-proof ledger, plus BOGO,
                        bundles, promo codes and happy hours — priced identically
                        on the web, the till and offline.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('loyalty-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Append-only points ledger &middot; PHP/JS pricing parity &middot; works offline
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><ProgramMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Two engines, one engine</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Tiered loyalty — earn, multiply, redeem oldest-first, expire cleanly',
                                'Promotions — BOGO, bundles, discounts, spend deals, happy hours',
                                'Promo codes with caps, windows and bulk export',
                                'The same deterministic engine in PHP and JS — identical answers',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Retention, engineered</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Points and promos that mean the same thing everywhere</h2>
                        <p className="mt-5 text-slate-500">A discount that computes differently online than at the till is a bug wearing a costume. This engine is parity-tested so it can't drift.</p>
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
            <section id="loyalty-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The points lifecycle
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Earn, burn, expire — all on the record</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">A point is a ledger entry, not a field on a profile — every transition is provable months later.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Why it's safe to sell</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Generosity, with an audit trail</h2>
                        <p className="mt-5 text-slate-300">Discounts and points are money wearing friendlier clothes — so they're guarded with the same rigor as cash.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">A regular's Saturday, from the system's side</h2>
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
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center"><Trophy size={24} /></span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Regulars are cheaper than ads</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">Points, tiers and promos ship with the platform — your next loyal customer is already at the till.</p>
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
