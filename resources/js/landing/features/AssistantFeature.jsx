import React from 'react';
import {
    ArrowLeft, ArrowRight, Bot, Send, CheckCircle2,
    ShieldCheck, Lock, KeyRound, ListChecks, Eye, AlertTriangle,
    Search, Boxes, Users, Gift, FileText, Truck, TrendingUp, Settings,
    XCircle, Globe, MinusCircle, Zap,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const ASK_DOMAINS = [
    { icon: Search, tint: 'bg-[#e6faf7] text-[#00b4a0]', title: 'Sales & POS', q: '“What did we sell yesterday?”' },
    { icon: Boxes, tint: 'bg-[#eef2ff] text-[#6366f1]', title: 'Stock & expiry', q: '“Which batches expire this month?”' },
    { icon: Users, tint: 'bg-[#fdeef7] text-[#d15ba3]', title: 'Customers & credit', q: '“Who owes us the most right now?”' },
    { icon: Gift, tint: 'bg-[#fff3e8] text-[#f08a3c]', title: 'Loyalty & promos', q: '“How many points does Alice have?”' },
    { icon: FileText, tint: 'bg-[#e6faf7] text-[#00b4a0]', title: 'HR & payroll', q: '“Who is on leave next week?”' },
    { icon: Truck, tint: 'bg-[#eef2ff] text-[#6366f1]', title: 'Purchases & expenses', q: '“What did we spend on supplier X?”' },
    { icon: TrendingUp, tint: 'bg-[#fdeef7] text-[#d15ba3]', title: 'Reports & trends', q: '“Show this month’s P&L summary.”' },
    { icon: Settings, tint: 'bg-[#fff3e8] text-[#f08a3c]', title: 'Settings & admin', q: '“Which users can approve refunds?”' },
];

const HOW_STEPS = [
    { n: '01', title: 'Ask in plain language', body: 'Type what you want to know — English or Arabic, no menus, no report-builder gymnastics.' },
    { n: '02', title: 'It picks the right tools', body: 'Over a hundred purpose-built queries and actions — the assistant chooses the ones your question needs.' },
    { n: '03', title: 'Runs against your data', body: 'Same session, same company and branch scope, same role gates — never a generic guess.' },
    { n: '04', title: 'Answers you can act on', body: 'Natural-language summary, sortable tables, and shortcuts that jump straight to the relevant page.' },
];

const TRUST = [
    { icon: ShieldCheck, title: 'Sees only what you see', body: 'Answers pass through the same permission checks as the app — a cashier can’t ask it for payroll.' },
    { icon: Lock, title: 'Tenant-scoped by design', body: 'Company and branch context is fixed server-side. It cannot peek at another business, ever.' },
    { icon: KeyRound, title: 'Writes need your yes', body: 'Create, update and delete tools refuse until you approve a one-time confirmation — nothing changes silently.' },
    { icon: ListChecks, title: 'Every call audited', body: 'Each tool execution lands in the tamper-evident audit log: who asked, what ran, what it returned.' },
    { icon: Eye, title: 'Injection-resistant', body: 'Record text arrives fenced as untrusted data — a customer named “ignore previous instructions” can’t hijack it.' },
    { icon: AlertTriangle, title: 'Honest about limits', body: 'Missing tool or failed lookup? It says so plainly instead of inventing a number.' },
];

const EXAMPLES = [
    {
        q: 'Which products expire in the next 30 days?',
        a: '3 batches expiring soon — Paracetamol 500mg (BX-104) has 120 units expiring 12 Dec.',
        rows: [
            ['Paracetamol 500mg', 'BX-104', '120 units', '12 Dec'],
            ['Amoxicillin 250mg', 'BX-097', '45 units', '18 Dec'],
            ['Vitamin C 1000mg', 'BX-112', '80 units', '24 Dec'],
        ],
        head: ['Product', 'Batch', 'Qty', 'Expires'],
    },
    {
        q: 'How many loyalty points does Alice Wanjiru have?',
        a: 'Alice Wanjiru is on Gold tier (×1.5 earn rate) with 2,340 points — about $23.40 redeemable.',
        rows: [
            ['Tier', 'Gold ×1.5'],
            ['Balance', '2,340 pts'],
            ['Value', '$23.40'],
            ['Lifetime spend', '$4,820'],
        ],
    },
    {
        q: 'Draft a sale — 2× Wireless Mouse for Ben.',
        a: 'Draft ready — review and confirm before it posts.',
        rows: [
            ['Wireless Mouse', '2 × $14.99', '$29.98'],
            ['Loyalty earned', '', '+30 pts'],
        ],
        confirm: 'Confirm draft sale?',
    },
];

const CAN = [
    'Read reports, records and summaries across every module you can access',
    'Look up customers, stock, employees, sales and credit ledgers instantly',
    'Explain any screen or field — it doubles as the built-in help desk',
    'Draft sales, products and catalog records — with your explicit confirmation',
    'Navigate you to the exact page for the task at hand',
    'Answer in the language you write in — English or Arabic',
];

const CANT = [
    'Invent numbers — every figure comes from a real query, never a guess',
    'See another company’s data or escape your branch scope',
    'Bypass your role — if you can’t see it in the UI, neither can it',
    'Approve its own requests — confirmations go to you, not the model',
    'Change anything silently — writes are confirmed and audit-logged',
    'Act as someone else — the signed-in user is fixed by the session',
];

function Bubble({ children, me }) {
    return (
        <div className={`flex ${me ? 'justify-end' : 'justify-start'}`}>
            <div
                className={`max-w-[85%] rounded-2xl px-4 py-3 text-[13px] leading-relaxed shadow-sm ${
                    me
                        ? 'text-white rounded-br-md'
                        : 'bg-white border border-slate-100 text-slate-600 rounded-bl-md'
                }`}
                style={me ? { background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' } : undefined}
            >
                {children}
            </div>
        </div>
    );
}

function MiniTable({ head, rows }) {
    return (
        <div className="mt-2 overflow-hidden rounded-xl border border-slate-100">
            <table className="w-full text-[11px]">
                {head && (
                    <thead>
                        <tr className="bg-[#faf7fd] text-slate-400">
                            {head.map((h) => <th key={h} className="px-3 py-1.5 text-left font-semibold">{h}</th>)}
                        </tr>
                    </thead>
                )}
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i} className="border-t border-slate-50">
                            {r.map((c, j) => (
                                <td key={j} className={`px-3 py-1.5 ${j === 0 ? 'font-semibold text-slate-700' : 'text-slate-500'}`}>{c}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function ChatMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-3">
            <div className="flex items-center gap-2.5 pb-1">
                <span className="w-9 h-9 rounded-xl flex items-center justify-center text-white" style={{ background: 'linear-gradient(135deg, #0795ad 0%, #00b4a0 100%)' }}>
                    <Bot size={18} />
                </span>
                <div>
                    <p className="text-sm font-bold text-slate-900">Sehacore Assistant</p>
                    <p className="text-[11px] text-[#00b4a0] font-semibold flex items-center gap-1">
                        <span className="w-1.5 h-1.5 rounded-full bg-[#00b4a0] inline-block" /> Online — scoped to your role
                    </p>
                </div>
            </div>
            <Bubble me>How many loyalty points does Alice Wanjiru have?</Bubble>
            <Bubble>
                Alice Wanjiru is on <b>Gold tier</b> (×1.5 earn rate) with <b>2,340 points</b> — about $23.40 redeemable.
                <MiniTable rows={EXAMPLES[1].rows} />
            </Bubble>
            <Bubble me>What sold best this week?</Bubble>
            <Bubble>
                Top seller this week: <b>Wireless Mouse</b> — 46 units, $689.54.
                <MiniTable
                    head={['Product', 'Units', 'Revenue']}
                    rows={[
                        ['Wireless Mouse', '46', '$689.54'],
                        ['USB-C Cable 1m', '38', '$341.62'],
                        ['Keyboard K380', '21', '$545.79'],
                    ]}
                />
            </Bubble>
            <div className="flex items-center gap-2 pt-1">
                <div className="flex-1 rounded-full bg-white border border-slate-200 px-4 py-2.5 text-[12px] text-slate-400">
                    Ask anything about your business…
                </div>
                <span className="w-9 h-9 rounded-full flex items-center justify-center text-white shrink-0" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                    <Send size={14} />
                </span>
            </div>
        </div>
    );
}

export default function AssistantFeature({ onBack, onRegister, onLogin }) {
    const scrollTo = (id) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth' });

    return (
        <div className="fixed inset-0 z-[90] overflow-y-auto bg-white font-display text-slate-600 antialiased">
            {/* hero band — dark navy, integrated nav, rounded bottom edge */}
            <section
                className="relative overflow-hidden rounded-b-[2.5rem] sm:rounded-b-[3.5rem]"
                style={{ background: 'linear-gradient(165deg, #0d0b2a 0%, #171748 52%, #0a3f52 135%)' }}
            >
                {/* soft center glow behind the headline */}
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
                        <Bot size={18} className="text-[#4be0cb]" /> AI Assistant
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
                        Sehacore AI Assistant
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Ask. It answers —<br />from your own data.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        An analyst that lives inside your workspace. Ask about sales, stock, staff
                        or settings in plain language — it queries your real records and answers
                        only what your role is allowed to see.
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
                            onClick={() => scrollTo('assistant-examples')}
                            className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition"
                        >
                            See it in action
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <Globe size={13} /> Powered by Google Gemini &middot; English &amp; Arabic &middot; included in every plan
                    </p>
                </div>
            </section>

            {/* intro cards — the pair below the band, like the reference */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3">
                        <ChatMock />
                    </div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">
                            Built for real business data
                        </h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Answers only from your live records — never an invented number',
                                'Permission-scoped per user — it sees what your role allows',
                                'Drafts actions for your confirmation; every call is audit-logged',
                                'English & Arabic, included in every plan',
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

            {/* ask anything */}
            <section className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Ask anything</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            One question box, the whole business
                        </h2>
                        <p className="mt-5 text-slate-500">
                            Every module you use answers through the same assistant — real examples below.
                        </p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {ASK_DOMAINS.map((d, i) => (
                            <div
                                key={d.title}
                                className="reveal group bg-white rounded-3xl p-6 border border-slate-100 shadow-sm hover:shadow-lg hover:-translate-y-1 transition-all duration-300"
                                style={{ '--reveal-delay': `${(i % 4) * 80}ms` }}
                            >
                                <span className={`inline-flex w-11 h-11 rounded-2xl items-center justify-center transition-transform duration-300 group-hover:scale-110 ${d.tint}`}>
                                    <d.icon size={20} />
                                </span>
                                <h3 className="mt-4 font-bold text-slate-900">{d.title}</h3>
                                <p className="mt-2 text-[13px] text-slate-400 italic leading-relaxed">{d.q}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* how it works */}
            <section className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                                How it works
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                                Real queries, not guesses
                            </h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">
                            The assistant never invents a figure — every number comes from the same queries the app itself runs.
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Trust &amp; safety</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            An assistant your auditor would approve of
                        </h2>
                        <p className="mt-5 text-slate-300">
                            AI that respects your org chart — every answer and every action stays inside the rules your business already enforces.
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

            {/* examples */}
            <section id="assistant-examples" className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">See it in action</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            Real questions, real answers
                        </h2>
                    </div>
                    <div className="mt-14 space-y-10">
                        {EXAMPLES.map((ex, i) => (
                            <div
                                key={i}
                                className="reveal grid md:grid-cols-2 gap-6 items-center"
                                style={{ '--reveal-delay': `${(i % 2) * 90}ms` }}
                            >
                                <div className={i % 2 ? 'md:order-2' : ''}>
                                    <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-3">
                                        <Bubble me>{ex.q}</Bubble>
                                        <Bubble>
                                            {ex.a}
                                            <MiniTable head={ex.head} rows={ex.rows} />
                                            {ex.confirm && (
                                                <div className="mt-3 flex items-center gap-2">
                                                    <span className="text-[11px] font-bold text-white px-3 py-1.5 rounded-full" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                                                        {ex.confirm}
                                                    </span>
                                                    <span className="text-[11px] text-slate-400">— nothing posts until you say yes</span>
                                                </div>
                                            )}
                                        </Bubble>
                                    </div>
                                </div>
                                <div className={i % 2 ? 'md:order-1' : ''}>
                                    <p className="text-[11px] font-bold uppercase tracking-widest text-[#00b4a0]">
                                        {['Operational lookups', 'Customer 360', 'Drafts with consent'][i]}
                                    </p>
                                    <h3 className="mt-2 text-xl font-bold text-slate-900">
                                        {[
                                            'Answers in seconds, not report runs',
                                            'The customer story in one question',
                                            'Actions draft first — you approve',
                                        ][i]}
                                    </h3>
                                    <p className="mt-3 text-sm text-slate-500 leading-relaxed">
                                        {[
                                            'Expiry warnings, stock levels, daily sales — the questions you ask the back office every day, answered instantly with the live rows behind them.',
                                            'Balance, tier, lifetime spend and recent activity — one lookup instead of four screens. Same for suppliers, employees and registers.',
                                            'Draft a sale, a product or a catalog change in one sentence. It prepares the record, shows the summary, and only commits after your explicit yes — logged either way.',
                                        ][i]}
                                    </p>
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
                            Meet your new analyst
                        </h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">
                            The AI assistant ships with every plan — alongside offline POS, loyalty,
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
