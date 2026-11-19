import React from 'react';
import {
    ArrowLeft, ArrowRight, Activity, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle,
    Eye, ClipboardList, Store, Users,
    AlertTriangle, History, Ban, UserX, KeyRound,
    BarChart3, Bell,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Users, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Who\u2019s on, right now',
        body: 'Live presence per session — user, page they\u2019re on, IP and device, first seen and last seen. "Is anyone still in the system?" is a list, not a guess.',
    },
    {
        icon: Store, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Every register, badge by badge',
        body: 'Open registers show whether the cashier is actually live — online, idle or offline — with float, expected cash and the day\u2019s totals.',
    },
    {
        icon: Bell, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Alerts with an owner',
        body: 'Rule breaches raise alerts with severity — acknowledge them, resolve them. Condition alerts auto-resolve when the breach clears; event alerts wait for a human.',
    },
    {
        icon: History, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'The activity feed, unfiltered',
        body: 'A live audit stream of what\u2019s happening — the same log the rest of the system writes, presented for watching rather than archaeology.',
    },
    {
        icon: KeyRound, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Security events surface',
        body: 'Failed logins, locked accounts, new devices, new IPs, password resets, session revocations — the auth story grouped per account and per IP.',
    },
    {
        icon: Ban, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Block an IP in one click',
        body: 'Failed-login clusters point at an address — block it from the same screen, unblock it just as fast. The response lives beside the evidence.',
    },
    {
        icon: UserX, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Kick a stale session',
        body: 'A presence row is a session — remove it and that login dies. The laptop someone left logged in at the branch stops being a risk.',
    },
    {
        icon: BarChart3, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Server vitals on charts',
        body: 'CPU load and disk usage chart over time — capacity problems show up as a climbing line, not a crashed till on a Saturday.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Every session checks in', body: 'Each logged-in user pulses their presence — page, IP, device — so "who\u2019s on" is a heartbeat list, not a login list.' },
    { n: '02', title: 'Registers report for duty', body: 'Open tills pair with the cashier\u2019s live session — a register that says OPEN but whose user went dark reads as idle, honestly.' },
    { n: '03', title: 'Rules raise alerts', body: 'Breaches create deduplicated alerts with severity — condition alerts clear themselves when the rule passes again.' },
    { n: '04', title: 'You act from the same screen', body: 'Acknowledge an alert, kick a session, block an IP — the evidence and the button live together.' },
];

const TRUST = [
    { icon: Lock, title: 'Watching is permission-gated', body: 'Viewing the monitor is its own permission; acting on it — kicks, blocks, alert states — is a second, separate one.' },
    { icon: ShieldCheck, title: 'Security events come from the audit log', body: 'Failed logins, new devices, lockouts — the monitor reads the same tamper-evident audit trail everything else writes.' },
    { icon: Eye, title: 'A live register can\u2019t lie', body: 'A till only shows "online" when its cashier\u2019s session is actually fresh — a closed laptop reads as idle, not green.' },
    { icon: Ban, title: 'Blocks apply at the gate', body: 'Blocked IPs are enforced on the way in — the list isn\u2019t advisory decoration.' },
    { icon: ClipboardList, title: 'Actions are accountable', body: 'Acknowledging an alert names the user who did it; blocking an IP logs who blocked it — the watchers are watched too.' },
    { icon: AlertTriangle, title: 'Deduped, not drowned', body: 'The same breach doesn\u2019t raise a thousand alerts — dedupe keys collapse repeats into one row that stays open until resolved.' },
];

const CAN = [
    'See live users — page, IP, device, first and last activity',
    'Watch every register — online, idle or offline, with cash figures',
    'Surface security events — failed logins, lockouts, new devices and IPs',
    'Raise, acknowledge and resolve alerts with deduplication',
    'Kick stale sessions and block abusive IPs from the same screen',
    'Chart server CPU and disk trends before they become outages',
];

const CANT = [
    'Show a dead session as alive — presence is heartbeat-based',
    'Let a monitor-viewer act — manage is a separate permission',
    'Flood you with duplicates — alerts dedupe by rule and key',
    'Let an event alert self-resolve — a human closes it, conditions auto-clear',
    'Hide who took an action — acks and blocks log the actor',
    'Block an IP from seeing the door — it\u2019s refused at the gate',
];

/* ----------------------------- mocks ----------------------------- */

function PresenceMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Live right now</p>
                    <p className="text-[11px] text-slate-400">7 sessions · 4 users · 2 branches</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full flex items-center gap-1">
                    <span className="w-1.5 h-1.5 rounded-full bg-[#00b4a0] animate-pulse" /> LIVE
                </span>
            </div>
            <div className="space-y-1.5">
                {[
                    ['Mariam Otieno', 'POS terminal · Reg 2', '192.168.1.44', 'now', 'text-[#00b4a0]'],
                    ['Brian Kimani', 'Reports · sales by branch', '192.168.1.12', '2m', 'text-[#00b4a0]'],
                    ['Grace Wanjiru', 'Inventory · counts', '10.4.0.8', '6m', 'text-[#00b4a0]'],
                    ['David Mwangi', 'Dashboard — idle 48m', '192.168.1.55', '48m', 'text-[#f08a3c]'],
                ].map(([n, p, ip, last, tint]) => (
                    <div key={n} className="flex items-center justify-between rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 text-[12px]">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate">{n}</p>
                            <p className="text-[10px] text-slate-400">{p} · {ip}</p>
                        </div>
                        <span className={`flex items-center gap-1.5 text-[10px] font-bold ${tint}`}>
                            <span className={`w-1.5 h-1.5 rounded-full ${tint.replace('text-', 'bg-')}`} /> {last}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function TerminalsMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Store size={16} className="text-[#0795ad]" /> Registers — status is earned
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Reg 2 · Mariam', 'OPEN since 08:00', 'float $200 · expected $1,912', 'ONLINE', 'text-[#00b4a0] bg-[#e6faf7]'],
                    ['Reg 1 · Grace', 'OPEN since 08:15', 'cashier idle 46 min', 'IDLE', 'text-[#f08a3c] bg-[#fff3e8]'],
                    ['Reg 3', 'closed 21:02 yesterday', 'variance $0.00', 'OFFLINE', 'text-slate-500 bg-slate-100'],
                ].map(([r, s, d, st, tint]) => (
                    <div key={r} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700">{r}</p>
                            <p className="text-[10px] text-slate-400">{s} · {d}</p>
                        </div>
                        <span className={`text-[9px] font-bold px-2 py-0.5 rounded-full ${tint}`}>{st}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">"Online" requires a fresh cashier session — a till with a dead laptop reads idle, not green.</p>
        </div>
    );
}

function SecurityMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <KeyRound size={16} className="text-[#0795ad]" /> Security — the auth story
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['5 failed logins · 203.0.113.44', 'last hour · unknown user', 'block this IP', 'text-rose-400'],
                    ['login_new_device — Mariam', 'first sign-in from a new phone', 'verified 09:12', 'text-[#6366f1]'],
                    ['account_locked — old cashier', 'after 6 failures · still locked', 'review', 'text-[#f08a3c]'],
                ].map(([t, d, a, tint]) => (
                    <div key={t} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate">{t}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                        <span className={`text-[10px] font-bold ${tint} shrink-0 ml-2`}>{a}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Failed-logins-per-IP clusters point straight at the block button — evidence and action on one screen.</p>
        </div>
    );
}

function AlertMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Bell size={16} className="text-[#0795ad]" /> Alerts — owned, not ambient
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Disk at 82%', 'server volume · warning', 'acknowledged by Admin', 'text-[#f08a3c]'],
                    ['Register X-3 over variance', 'cash-out mismatch · high', 'open · needs review', 'text-rose-400'],
                    ['Backup run failed', 'nightly files · high', 'auto-resolved 06:15', 'text-[#00b4a0]'],
                ].map(([t, d, s, tint]) => (
                    <div key={t} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700">{t}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                        <span className={`text-[10px] font-bold ${tint} shrink-0 ml-2`}>{s}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Condition alerts clear themselves when the breach passes — event alerts wait for a human to close them.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Watch',
        title: 'The till says open — is anyone on it?',
        body: 'Registers pair with the cashier\u2019s live session, so a till whose user went home reads idle — not "online" on a technicality.',
        mock: <TerminalsMock />,
    },
    {
        tag: 'Harden',
        title: 'The attack shows up as a pattern',
        body: 'Failed logins grouped per IP, new-device logins, locked accounts — the security tab reads the audit log and points at the block button.',
        mock: <SecurityMock />,
    },
    {
        tag: 'Respond',
        title: 'Every alert gets a name and an end',
        body: 'Alerts dedupe instead of flooding, acknowledge with the actor\u2019s name, and condition alerts self-resolve the moment the breach clears.',
        mock: <AlertMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function MonitorFeature({ onBack, onRegister, onLogin }) {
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
                        <Activity size={18} className="text-[#4be0cb]" /> System Monitor
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        System Monitor
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        See the whole<br />operation, live.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Who\u2019s online, which registers are truly manned, security
                        events, alerts and server vitals — one operations screen
                        for the whole business.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('monitor-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Live presence &middot; register truth &middot; security events &middot; server vitals
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><PresenceMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Eyes on everything at once</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Live sessions — user, page, IP, device, last seen',
                                'Registers badge online/idle/offline from real activity',
                                'Security events: failed logins, new devices, lockouts',
                                'Alerts to own, IPs to block, sessions to kick — plus server vitals',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The ops room</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Every signal that matters, one screen</h2>
                        <p className="mt-5 text-slate-500">Presence, tills, security, alerts and vitals — the questions an owner asks at 9pm, answered without calling anyone.</p>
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
            <section id="monitor-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> Signals in, actions out
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Watch, verify, act</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">The monitor isn't a picture of the past — every badge and button reflects what the system believes right now.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Trustworthy telemetry</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">A monitor that can't be fooled easily</h2>
                        <p className="mt-5 text-slate-300">Badges come from heartbeats and the audit log — not from what a session claims. And acting on what you see is gated like everything else.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">The 9pm check-in, from your couch</h2>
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
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center"><Activity size={24} /></span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Run it like you can see it</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">The monitor ships with every plan — because "is everything okay?" shouldn't require a phone call.</p>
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
