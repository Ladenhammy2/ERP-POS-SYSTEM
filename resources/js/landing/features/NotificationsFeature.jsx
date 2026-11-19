import React from 'react';
import {
    ArrowLeft, ArrowRight, Send, Mail, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle, Zap,
    MessageCircle, Smartphone, Bell, Clock, Eye, FileText,
    RotateCcw, Settings2, AlertTriangle, Globe,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Mail, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Email, fully branded',
        body: 'Receipts, alerts and statements go out as clean HTML — per-company templates you edit, not a vendor\u2019s fixed layout.',
    },
    {
        icon: MessageCircle, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'SMS & WhatsApp',
        body: 'The channels your customers actually read — notifications reach them where they are, not just their inbox.',
    },
    {
        icon: Bell, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'In-app & push',
        body: 'Staff get in-app alerts; devices registered for push get pinged even when the tab is closed — tokens managed per device.',
    },
    {
        icon: FileText, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Templates per trigger',
        body: 'Every event — sale, repair update, expiry alert — maps to a template your company can edit and preview before it ever sends.',
    },
    {
        icon: Clock, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Queued, not fired-and-forgotten',
        body: 'Dispatch runs through a queue — a slow mail server or an offline gateway never loses a customer-facing message.',
    },
    {
        icon: ListChecks, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'A log of everything',
        body: 'Every attempt lands in the delivery log: channel, recipient, status, failure reason. "Did it send?" is a lookup, not a guess.',
    },
    {
        icon: RotateCcw, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Resend from the log',
        body: 'A failed send retries from its own log row — the new attempt is logged too, so the trail stays complete.',
    },
    {
        icon: Eye, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Preview & test before trusting',
        body: 'Preview any template with real variables and fire a test email at your settings — you see what customers see before they do.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Configure the channels', body: 'Mail, SMS, WhatsApp and push credentials live in settings — test each one before a customer ever hears from it.' },
    { n: '02', title: 'Tune the templates', body: 'Each trigger has an editable template — brand the wording, preview it with real variables, save.' },
    { n: '03', title: 'Events fire the sends', body: 'A sale completes, a repair status moves, stock runs low — the right template queues for the right channel automatically.' },
    { n: '04', title: 'Watch the log', body: 'Delivered, failed, retried — the log shows every attempt per recipient with the reason, and resends take one click.' },
];

const TRUST = [
    { icon: ListChecks, title: 'Nothing silent', body: 'Every dispatch attempt writes a log row — you can always answer "did the customer get it?" with data.' },
    { icon: ShieldCheck, title: 'Per-company templates', body: 'Templates are stored against your company — another tenant\u2019s wording can never leak into your sends.' },
    { icon: Lock, title: 'Credentials stay server-side', body: 'Gateway keys and mail settings live in server config — browsers never see the secrets that send on your behalf.' },
    { icon: Eye, title: 'Proof before production', body: 'Preview endpoints and a dedicated test-email action mean a template is verified before it faces a customer.' },
    { icon: RotateCcw, title: 'Retries aren\u2019t magic', body: 'Resend creates a fresh, logged attempt — the log reads as an honest history, not a rewritten one.' },
    { icon: Smartphone, title: 'Push is opt-in per device', body: 'Devices register tokens explicitly and unregister just as cleanly — notifications go where they\u2019re welcome.' },
];

const CAN = [
    'Reach customers on email, SMS, WhatsApp — and staff in-app or via push',
    'Customize every trigger template per company, with live preview',
    'Queue dispatch so slow gateways never drop a message',
    'Log every send attempt with channel, status and failure reason',
    'Resend a failed notification from its log row in one click',
    'Verify settings with a test email before trusting them with customers',
];

const CANT = [
    'Send without a trace — every attempt is logged',
    'Let one company\u2019s template leak into another\u2019s sends',
    'Lose a message to a slow gateway — dispatch is queued',
    'Hide a failure — the log keeps the reason next to the attempt',
    'Push to a device that never opted in — tokens are explicit registrations',
    'Expose gateway secrets to the browser — they stay on the server',
];

/* ----------------------------- mocks ----------------------------- */

function LogMock() {
    const rows = [
        { ch: 'Email', to: 'alice@retailgroup.co', what: 'Receipt — INV-2041', st: 'Delivered', cls: 'text-[#00b4a0] bg-[#e6faf7]' },
        { ch: 'SMS', to: '+254 7•• ••• 234', what: 'Repair JS-0118 ready', st: 'Delivered', cls: 'text-[#00b4a0] bg-[#e6faf7]' },
        { ch: 'WhatsApp', to: '+254 7•• ••• 901', what: 'Order PO-2026-0041', st: 'Queued', cls: 'text-[#f08a3c] bg-[#fff3e8]' },
        { ch: 'Email', to: 'b.kimani@—', what: 'Statement — Nov', st: 'Failed · SMTP 550', cls: 'text-[#d15ba3] bg-[#fdeef7]' },
    ];
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Send size={18} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">Delivery log</p>
                    <p className="text-[11px] text-slate-400">Every attempt, every channel</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">
                    Live
                </span>
            </div>
            <div className="overflow-hidden rounded-xl border border-slate-100 bg-white">
                <table className="w-full text-[11px]">
                    <thead>
                        <tr className="bg-[#faf7fd] text-slate-400">
                            {['Channel', 'What', 'Status'].map((h) => (
                                <th key={h} className="px-3 py-1.5 text-left font-semibold">{h}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r, i) => (
                            <tr key={i} className="border-t border-slate-50">
                                <td className="px-3 py-2 font-semibold text-slate-700">{r.ch}</td>
                                <td className="px-3 py-2 text-slate-500">{r.what}<span className="block text-[10px] text-slate-400">{r.to}</span></td>
                                <td className="px-3 py-2"><span className={`text-[10px] font-bold px-2 py-0.5 rounded-full ${r.cls}`}>{r.st}</span></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <RotateCcw size={12} className="text-[#0795ad]" /> Failed rows carry a resend button — retried and logged again.
            </p>
        </div>
    );
}

function TemplateMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <FileText size={16} className="text-[#0795ad]" /> Template — repair ready
                </p>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Active</span>
            </div>
            <div className="rounded-xl bg-[#faf7fd] border border-slate-100 px-4 py-3 text-[12px] text-slate-600 italic">
                "Hi {'{customer_name}'}, your {'{device}'} is ready for pickup — job {'{job_number}'}. Total due: {'{amount}'}. — {'{company_name}'}"
            </div>
            <div className="rounded-xl border border-[#00b4a0]/20 bg-[#e6faf7]/40 px-4 py-3 text-[12px] text-slate-600">
                <p className="text-[10px] font-bold uppercase tracking-widest text-[#00b4a0] mb-1">Preview with real variables</p>
                "Hi Brian, your iPhone 13 is ready for pickup — job JS-0118. Total due: $85.00. — Sehacore Repairs"
            </div>
        </div>
    );
}

function ChannelMock() {
    const channels = [
        { icon: Mail, name: 'Email', note: 'SMTP configured', ok: true },
        { icon: MessageCircle, name: 'SMS', note: 'Gateway connected', ok: true },
        { icon: Globe, name: 'WhatsApp', note: 'Business API linked', ok: true },
        { icon: Bell, name: 'Push', note: '3 devices registered', ok: true },
    ];
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Settings2 size={16} className="text-[#0795ad]" /> Channel settings
            </p>
            <div className="grid grid-cols-2 gap-2.5">
                {channels.map((c) => (
                    <div key={c.name} className="rounded-xl bg-[#faf7fd] border border-slate-100 px-3.5 py-3">
                        <p className="flex items-center gap-2 text-[12px] font-bold text-slate-700">
                            <c.icon size={14} className="text-[#0795ad]" /> {c.name}
                        </p>
                        <p className="mt-1 text-[10px] text-slate-400 flex items-center gap-1">
                            <CheckCircle2 size={10} className="text-[#00b4a0]" /> {c.note}
                        </p>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Mail size={12} className="text-[#0795ad]" /> "Send test email" fires one at you before a customer ever sees it.
            </p>
        </div>
    );
}

function ResendMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <AlertTriangle size={16} className="text-[#f08a3c]" /> One failure, handled
                </p>
                <span className="text-[10px] font-bold text-[#d15ba3] bg-[#fdeef7] px-2.5 py-1 rounded-full">SMTP 550</span>
            </div>
            <div className="space-y-1.5 text-[11px] text-slate-500">
                <p className="flex justify-between"><span>Statement — Nov · to b.kimani@—</span><span className="text-[#d15ba3] font-bold">Failed 09:41</span></p>
                <p className="flex justify-between"><span className="flex items-center gap-1.5"><RotateCcw size={11} className="text-[#0795ad]" /> Resent after mailbox fix</span><span className="text-[#00b4a0] font-bold">Delivered 10:12</span></p>
            </div>
            <p className="text-[11px] text-slate-400">
                The resend is its own log row — the history reads like the truth, not a cleaned-up version of it.
            </p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Templates',
        title: 'Your voice, not a vendor\u2019s',
        body: 'Every trigger has an editable, per-company template — preview it with real variables before it ever faces a customer.',
        mock: <TemplateMock />,
    },
    {
        tag: 'Channels',
        title: 'Wherever the customer is',
        body: 'Email for documents, SMS and WhatsApp for the urgent, in-app and push for staff — each channel configured, tested and logged independently.',
        mock: <ChannelMock />,
    },
    {
        tag: 'Delivery log',
        title: 'Failures are findable — and fixable',
        body: 'When a send fails, the log says why. Fix the cause, resend from the row, and the retry lands in the same honest history.',
        mock: <ResendMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function NotificationsFeature({ onBack, onRegister, onLogin }) {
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
                        <Send size={18} className="text-[#4be0cb]" /> Notification Center
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Notification Center
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Every message,<br />sent and accounted for.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Email, SMS, WhatsApp, in-app and push — your own templates, queued
                        dispatch, and a delivery log that can always answer
                        &ldquo;did it send?&rdquo;
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('notifications-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Queued dispatch &middot; per-company templates &middot; every attempt logged
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><LogMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Messaging with a paper trail</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Email, SMS, WhatsApp, in-app and push — one center',
                                'Per-company templates, previewed before they send',
                                'Queued dispatch — nothing lost to a slow gateway',
                                'Every attempt logged; failures resend in one click',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Every channel, one desk</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Outbound, under control</h2>
                        <p className="mt-5 text-slate-500">Receipts, alerts and updates reach the right person on the right channel — with a record you can audit.</p>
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
            <section id="notifications-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> How it works
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Configure once, send forever</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">Channels and templates are setup; events do the sending; the log does the remembering.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Delivery &amp; control</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Messaging that answers for itself</h2>
                        <p className="mt-5 text-slate-300">Templates, credentials, queues and logs — the machinery stays honest and stays yours.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What sending looks like</h2>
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Never wonder if it sent</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">The notification center ships with every plan — alongside POS, repairs, loyalty and the rest of the platform.</p>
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
