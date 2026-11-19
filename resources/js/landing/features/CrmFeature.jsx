import React from 'react';
import {
    ArrowLeft, ArrowRight, UserCheck, Users, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle, Zap,
    FileText, Megaphone, Layers, Eye, Clock,
    Mail, KeyRound, ArrowRightLeft, PieChart,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Users, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Contacts, not spreadsheets',
        body: 'Every lead and customer on one card — source, owner, life stage, history — shared across the team instead of living in someone\u2019s inbox.',
    },
    {
        icon: Layers, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'A pipeline you can see',
        body: 'Life stages move contacts from cold lead to loyal customer — the board shows exactly where each relationship stands and who owns it.',
    },
    {
        icon: Clock, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Follow-ups that happen',
        body: 'Categorized follow-ups with statuses and owners — "call back Friday" becomes a tracked task, not a sticky note.',
    },
    {
        icon: FileText, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Proposals in minutes',
        body: 'Reusable templates merge your variables, render to PDF and send by email — tracked from draft to accepted.',
    },
    {
        icon: Megaphone, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Campaigns with a scoreboard',
        body: 'Launch a campaign to a contact list, then watch delivery analytics per recipient — sends, failures and engagement in one place.',
    },
    {
        icon: ArrowRightLeft, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Convert, don\u2019t retype',
        body: 'A won lead becomes a customer in one click — history intact, no re-keying, ready to sell and earn loyalty immediately.',
    },
    {
        icon: KeyRound, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'A client portal',
        body: 'Give a contact their own login — they see the documents and updates meant for them, scoped to their account only.',
    },
    {
        icon: PieChart, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Sources that tell the truth',
        body: 'Tag where every contact came from — then see which channels produce customers, not just names.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Capture the contact', body: 'Add a lead manually or in bulk — source, details and an owner from the first minute.' },
    { n: '02', title: 'Work the pipeline', body: 'Move them through life stages; every call, meeting and promise lands as a categorized follow-up.' },
    { n: '03', title: 'Propose & campaign', body: 'Send templated proposals as PDF, launch campaigns to lists, watch the delivery analytics roll in.' },
    { n: '04', title: 'Convert to customer', body: 'One click promotes the contact — sales, credit and loyalty pick up the relationship from there.' },
];

const TRUST = [
    { icon: Lock, title: 'Owned by someone', body: 'Contacts have an assignee — no orphaned leads, no two reps quietly calling the same account.' },
    { icon: ListChecks, title: 'History doesn\u2019t reset', body: 'Conversion, stage moves and follow-ups stay on the record — the story of the relationship survives the people changes.' },
    { icon: ShieldCheck, title: 'Templates render server-side', body: 'Proposal variables merge on the server — a client can\u2019t smuggle markup into their own PDF.' },
    { icon: KeyRound, title: 'Portal logins are real credentials', body: 'Contact logins are separate, scoped accounts — a portal user sees their documents, not your back office.' },
    { icon: Eye, title: 'Analytics from the log', body: 'Campaign numbers come from per-recipient delivery logs — not a "sent" counter someone can inflate.' },
    { icon: Users, title: 'Scoped like everything else', body: 'Company and branch boundaries apply to CRM exactly like stock and sales — tenant walls hold.' },
];

const CAN = [
    'Track every contact with source, owner, life stage and full history',
    'Manage categorized follow-ups with statuses — nothing falls through',
    'Send templated proposals as PDF by email, tracked through statuses',
    'Launch campaigns to contact lists with per-recipient delivery analytics',
    'Convert a won lead to a customer in one click, history included',
    'Give contacts a scoped client portal with their own login',
];

const CANT = [
    'Lose the thread — every stage move, follow-up and send stays on record',
    'Let two reps own the same account — assignment is explicit',
    'Send a proposal from a blank page — templates render your variables',
    'Claim a campaign "worked" — analytics come from delivery logs',
    'Let a portal contact wander — logins are scoped to their own documents',
    'Share your pipeline — tenant and branch walls apply like everywhere',
];

/* ----------------------------- mocks ----------------------------- */

function PipelineMock() {
    const stages = [
        { name: 'New lead', count: 4, dot: 'bg-[#6366f1]' },
        { name: 'Contacted', count: 3, dot: 'bg-[#f08a3c]' },
        { name: 'Proposal sent', count: 2, dot: 'bg-[#0795ad]' },
        { name: 'Customer', count: 9, dot: 'bg-[#00b4a0]' },
    ];
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Users size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">Pipeline — this month</p>
                    <p className="text-[11px] text-slate-400">18 contacts · 4 life stages</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full shrink-0">
                    +5 this week
                </span>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                {stages.map((s) => (
                    <div key={s.name} className="bg-white rounded-xl border border-slate-100 px-3 py-3 text-center">
                        <p className="text-xl font-extrabold text-slate-800">{s.count}</p>
                        <p className="text-[10px] font-semibold text-slate-400 mt-0.5 flex items-center justify-center gap-1">
                            <span className={`w-1.5 h-1.5 rounded-full ${s.dot}`} /> {s.name}
                        </p>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-white border border-slate-100 p-3.5 space-y-2">
                <p className="text-[10px] font-bold uppercase tracking-widest text-slate-400">Next follow-ups</p>
                {[
                    ['Alice Wanjiru', 'Send revised proposal', 'today'],
                    ['Kenya Retail Group', 'Quarterly review call', 'Fri'],
                ].map(([n, t, d]) => (
                    <div key={n} className="flex items-center justify-between text-[11px]">
                        <span className="text-slate-600 truncate"><b className="text-slate-700">{n}</b> · {t}</span>
                        <span className="font-bold text-[#0795ad] shrink-0 ml-2">{d}</span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function ProposalMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <FileText size={16} className="text-[#0795ad]" /> Proposal — Retail Fit-Out
                </p>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full">Sent</span>
            </div>
            <div className="rounded-xl border border-slate-100 overflow-hidden">
                <div className="bg-[#faf7fd] px-4 py-2.5 flex items-center justify-between text-[11px] text-slate-400">
                    <span>proposal-2026-014.pdf</span><span>rendered from template</span>
                </div>
                <div className="px-4 py-3 space-y-1.5 text-[11px] text-slate-500">
                    <p className="flex justify-between"><span>POS terminals ×4</span><b className="text-slate-700">$2,600.00</b></p>
                    <p className="flex justify-between"><span>Annual support plan</span><b className="text-slate-700">$480.00</b></p>
                    <p className="flex justify-between border-t border-slate-50 pt-1.5"><span>Total</span><b className="text-slate-800">$3,080.00</b></p>
                </div>
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Mail size={12} className="text-[#00b4a0]" /> Sent to alice@retailgroup.co — opens and status changes tracked.
            </p>
        </div>
    );
}

function CampaignMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Megaphone size={16} className="text-[#0795ad]" /> December promo blast
                </p>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Launched</span>
            </div>
            <div className="grid grid-cols-3 gap-2 text-center">
                {[
                    ['Recipients', '248'],
                    ['Delivered', '241'],
                    ['Failed', '7'],
                ].map(([k, v]) => (
                    <div key={k} className="rounded-xl bg-[#faf7fd] py-2 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[15px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
            <div>
                <div className="flex justify-between text-[11px] font-semibold text-slate-500">
                    <span>Delivery rate</span><span>97%</span>
                </div>
                <div className="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                    <div className="h-full w-[97%] rounded-full" style={{ background: 'linear-gradient(90deg, #00b4a0 0%, #14b8cf 100%)' }} />
                </div>
            </div>
            <p className="text-[11px] text-slate-400">Every recipient has a delivery log row — the seven failures name the reason.</p>
        </div>
    );
}

function ConvertMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center gap-3">
                <span className="w-10 h-10 rounded-xl bg-[#e6faf7] text-[#00b4a0] flex items-center justify-center font-extrabold text-sm">AW</span>
                <div className="flex-1">
                    <p className="text-sm font-bold text-slate-900">Alice Wanjiru</p>
                    <p className="text-[11px] text-slate-400">Lead → proposal accepted → converted</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Customer</span>
            </div>
            <div className="space-y-1.5 text-[11px] text-slate-500">
                {[
                    ['Added via referral', '02 Oct'],
                    ['First follow-up call', '06 Oct'],
                    ['Proposal sent', '14 Oct'],
                    ['Converted to customer', '21 Oct'],
                    ['First sale · INV-2041 · earned 84 pts', '22 Oct'],
                ].map(([e, d]) => (
                    <p key={e} className="flex justify-between"><span className="flex items-center gap-1.5"><CheckCircle2 size={11} className="text-[#00b4a0]" /> {e}</span><span className="text-slate-400">{d}</span></p>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">The whole story survives conversion — the customer record inherits it all.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Proposals',
        title: 'Template to inbox in two minutes',
        body: 'Pick the template, fill the variables, render — the client gets a clean PDF by email and you get a status trail from draft to accepted.',
        mock: <ProposalMock />,
    },
    {
        tag: 'Campaigns',
        title: 'Send once, measure honestly',
        body: 'Launch to a contact list and watch per-recipient delivery analytics — who got it, who didn\u2019t, and why. Cancel a running campaign if you need to.',
        mock: <CampaignMock />,
    },
    {
        tag: 'Conversion',
        title: 'A lead graduates with its history',
        body: 'Won the deal? One click converts the contact to a customer — every follow-up, proposal and note comes along, ready for sales and loyalty.',
        mock: <ConvertMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function CrmFeature({ onBack, onRegister, onLogin }) {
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
                        <UserCheck size={18} className="text-[#4be0cb]" /> CRM &amp; Customer Tracking
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        CRM &amp; Customer Tracking
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Every relationship,<br />from first hello to loyal.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Contacts, pipelines, follow-ups, proposals, campaigns and a client
                        portal — then one click converts a won lead into a customer your
                        till already knows.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('crm-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See the journey
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Assigned ownership &middot; portal logins scoped &middot; analytics from delivery logs
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><PipelineMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Relationships, in the system</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Contacts with sources, owners and life stages — not inbox archaeology',
                                'Follow-ups as tracked tasks, proposals as templated PDFs',
                                'Campaigns with per-recipient delivery analytics',
                                'Convert to customer in one click — sales and loyalty take over',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The whole desk</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Lead to loyal, on one rail</h2>
                        <p className="mt-5 text-slate-500">Pipeline, proposals, campaigns and the portal — connected to the same customer file your POS already uses.</p>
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

            {/* journey */}
            <section id="crm-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The journey
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Four steps, zero re-typing</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">The record the rep builds is the record the business keeps — nothing gets re-entered downstream.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Ownership &amp; integrity</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">A pipeline you can audit</h2>
                        <p className="mt-5 text-slate-300">Assignments, logs and rendered documents — relationship data with the same discipline as your ledger.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What working the pipeline looks like</h2>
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Know your customers by name</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">CRM ships with every plan — alongside POS, loyalty, accounting and the rest of the platform.</p>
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
