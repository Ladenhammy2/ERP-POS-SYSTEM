import React from 'react';
import {
    ArrowLeft, ArrowRight, Users, CheckCircle2,
    ShieldCheck, Lock, ListChecks, XCircle, MinusCircle, Zap,
    Clock, Eye, ClipboardList, Store, CalendarDays,
    UserCheck, History, Banknote, IdCard, CalendarClock,
    Timer, ScrollText, Wallet, HandCoins,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: IdCard, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Employee records that hold everything',
        body: 'Profiles, departments, roles and documents — contracts and IDs file under typed document records with their own audit log.',
    },
    {
        icon: CalendarClock, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Shifts people actually work',
        body: 'Define shift patterns once, assign them per employee — schedules live beside the attendance they produce.',
    },
    {
        icon: Timer, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Attendance with a correction trail',
        body: 'Daily records and clock events from registered locations, exceptions, timesheets — and corrections that request, approve and log instead of overwriting.',
    },
    {
        icon: CalendarDays, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Leave that counts properly',
        body: 'Leave types, requests, balances and a holiday calendar — working days are computed, balances update, reports close the loop.',
    },
    {
        icon: ScrollText, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Payroll periods that lock',
        body: 'Named, branch-scoped periods with overlap validation — once a period closes, its payslips stop shifting under you.',
    },
    {
        icon: Banknote, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Payslips with a real lifecycle',
        body: 'Generate a whole period in one run, then draft → approve → pay → cancel if needed — paying draws from a real payment account, like the till.',
    },
    {
        icon: Wallet, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Allowances, deductions, advances',
        body: 'Recurring or one-off adjustments per employee, plus advance-salary requests that staff raise themselves and you approve.',
    },
    {
        icon: UserCheck, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'A self-service portal for staff',
        body: 'Employees see their own payslips, leave balances, allowances and meetings — and file leave or advance requests without a paper trail.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Onboard the person', body: 'Profile, department, documents and a portal login — one record follows them from day one.' },
    { n: '02', title: 'Schedule & track', body: 'Assign a shift, then let daily attendance, events and timesheets write the truth — corrections go through approval.' },
    { n: '03', title: 'Handle leave & extras', body: 'Requests, balances, holidays, allowances and deductions accumulate on the employee — not in someone\u2019s notebook.' },
    { n: '04', title: 'Run payroll & pay', body: 'Generate the period\u2019s payslips, approve them, mark paid from a payment account — reports and portal copies follow automatically.' },
];

const TRUST = [
    { icon: Lock, title: 'Closed periods stay closed', body: 'A payroll period can be locked — edits and deletes are refused after that. Payday math can\u2019t quietly change afterwards.' },
    { icon: ListChecks, title: 'A payslip can\u2019t skip steps', body: 'Draft, approve, pay, cancel — each transition is explicit and permission-checked. Nobody marks a slip paid by accident.' },
    { icon: Wallet, title: 'Payment comes from real money', body: 'Marking a payslip paid draws on a chosen payment account — the same accounts the till uses, so cash and wages reconcile.' },
    { icon: Store, title: 'Branch-scoped staff', body: 'Employees, periods and attendance belong to a branch — a location sees its own rota, not the whole company\u2019s.' },
    { icon: History, title: 'Every admin action logged', body: 'Payslip edits, approvals, corrections and document touches write an audit row — payroll disputes check the log, not memories.' },
    { icon: Eye, title: 'Staff see only their own', body: 'The portal scopes every response to the logged-in employee — payslips and balances are private by construction, not by courtesy.' },
];

const CAN = [
    'Keep full employee records — departments, shifts, typed documents',
    'Track daily attendance with events, corrections, timesheets and locations',
    'Run leave types, requests, balances and a holiday calendar',
    'Generate payslips for a period, then approve, pay or cancel them',
    'Handle allowances, deductions and employee-raised advance requests',
    'Give staff a portal — payslips, leave, meetings and weekly plans',
];

const CANT = [
    'Rewrite a locked payroll period — closed means closed',
    'Skip the approval chain — payslips move through explicit statuses',
    'Overwite attendance silently — corrections request and approve',
    'Leak one branch\u2019s staff data to another',
    'Show an employee a colleague\u2019s payslip — the portal can\u2019t reach it',
    'Let a payroll edit pass unrecorded — the audit log catches it',
];

/* ----------------------------- mocks ----------------------------- */

function PayrollMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Payroll — February 2026</p>
                    <p className="text-[11px] text-slate-400">Period PP-2026-02 · Main Branch · 01–28 Feb</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full">Generated</span>
            </div>
            <div className="space-y-1.5">
                {[
                    ['PS-2026-0117', 'Amina Wanjiru', '$1,250.00', 'Paid', 'text-[#00b4a0] bg-[#e6faf7]'],
                    ['PS-2026-0118', 'Brian Kimani', '$1,080.40', 'Paid', 'text-[#00b4a0] bg-[#e6faf7]'],
                    ['PS-2026-0119', 'Grace Otieno', '$990.00', 'Approved', 'text-[#6366f1] bg-[#eef2ff]'],
                    ['PS-2026-0120', 'David Mwangi', '$1,105.75', 'Draft', 'text-slate-500 bg-slate-100'],
                ].map(([num, name, net, st, tint]) => (
                    <div key={num} className="flex items-center justify-between rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 text-[12px]">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate">{name}</p>
                            <p className="text-[10px] text-slate-400">{num}</p>
                        </div>
                        <div className="flex items-center gap-3 shrink-0">
                            <b className="text-slate-700">{net}</b>
                            <span className={`text-[9px] font-bold px-2 py-0.5 rounded-full ${tint}`}>{st}</span>
                        </div>
                    </div>
                ))}
            </div>
            <div className="grid grid-cols-3 gap-2.5 text-center">
                {[
                    ['Payslips', '24'],
                    ['Net pay', '$26,410.00'],
                    ['Paid via', 'Bank · Main'],
                ].map(([k, v]) => (
                    <div key={k} className="bg-white rounded-xl border border-slate-100 py-2.5 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[12px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
        </div>
    );
}

function AttendanceMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <Clock size={16} className="text-[#0795ad]" /> Attendance — today, Main Branch
                </p>
                <span className="text-[10px] font-bold text-slate-500 bg-slate-100 px-2.5 py-1 rounded-full">18 on shift</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Amina Wanjiru', '08:02 → on shift', 'Front gate terminal', 'text-[#00b4a0]'],
                    ['Brian Kimani', '07:55 → 16:10', '9h 15m · complete', 'text-[#00b4a0]'],
                    ['Grace Otieno', '08:31 → on shift', 'late 31m · flagged', 'text-[#f08a3c]'],
                    ['David Mwangi', 'correction pending', 'clocked out 14:20 → requested 16:00', 'text-[#6366f1]'],
                ].map(([n, t, d, tint]) => (
                    <div key={n} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div>
                            <p className="font-semibold text-slate-700">{n}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                        <span className={`text-[11px] font-semibold ${tint}`}>{t}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">A correction is a request — it lands on a supervisor\u2019s desk, not straight onto the record.</p>
        </div>
    );
}

function PortalMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <UserCheck size={16} className="text-[#0795ad]" /> Employee portal — Amina\u2019s view
            </p>
            <div className="grid grid-cols-3 gap-2.5 text-center">
                {[
                    ['Annual leave', '14 days left'],
                    ['Sick leave', '9 days left'],
                    ['Advance', 'none pending'],
                ].map(([k, v]) => (
                    <div key={k} className="bg-[#faf7fd] rounded-xl py-3 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[12px] font-bold text-slate-800 mt-1">{v}</p>
                    </div>
                ))}
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Payslip PS-2026-0117', 'Feb · $1,250.00', 'Download'],
                    ['Leave request — 12–13 Mar', 'annual · 2 working days', 'Pending approval'],
                    ['Meeting: stocktake brief', 'Thu 10:00 · you RSVP\u2019d', 'Accepted'],
                ].map(([t, d, s]) => (
                    <div key={t} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate">{t}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                        <span className="text-[10px] font-bold text-[#0795ad] shrink-0 ml-2">{s}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">She sees her own record — payslips, balances, requests. Nobody else\u2019s.</p>
        </div>
    );
}

function AdvanceMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <HandCoins size={16} className="text-[#0795ad]" /> Advance salary — raised by staff
            </p>
            <div className="rounded-xl bg-[#faf7fd] px-3.5 py-3 text-[12px] space-y-1">
                <p className="font-semibold text-slate-700">Grace Otieno · Sales</p>
                <p className="text-slate-500">Requesting <b className="text-slate-700">$200.00</b> against March pay — "school fees deadline."</p>
                <p className="text-[10px] text-slate-400">Filed from the employee portal · awaiting approval</p>
            </div>
            <div className="flex gap-2.5">
                <span className="flex-1 text-center text-[11px] font-bold text-white rounded-xl py-2.5" style={{ background: 'linear-gradient(90deg, #0795ad, #14b8cf)' }}>Approve</span>
                <span className="flex-1 text-center text-[11px] font-bold text-slate-500 bg-slate-100 rounded-xl py-2.5">Decline</span>
            </div>
            <p className="text-[11px] text-slate-400">Approved advances surface on the payslip — the deduction reconciles itself at payday.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Payroll',
        title: 'A whole month, settled in one run',
        body: 'Generate the period\u2019s payslips — allowances, deductions and advances folded in — then approve and pay each from a payment account. The lifecycle never lets a slip skip review.',
        mock: <PayrollMock />,
    },
    {
        tag: 'Attendance',
        title: 'The day writes itself — corrections get approval',
        body: 'Clock events at registered locations build the daily record; a missed punch becomes a correction request with an approver, not a quiet edit.',
        mock: <AttendanceMock />,
    },
    {
        tag: 'Self-service',
        title: 'HR stops being a help desk',
        body: 'Staff pull their own payslips, check balances, file leave and advances, RSVP to meetings and log weekly plans — your team stops photocopying.',
        mock: <PortalMock />,
    },
    {
        tag: 'Advances',
        title: 'A request with a paper trail, not a favor',
        body: 'Employees raise advance-salary requests in the portal; approved amounts flow into the payslip so the recovery is automatic and documented.',
        mock: <AdvanceMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function HrmFeature({ onBack, onRegister, onLogin }) {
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
                        <Users size={18} className="text-[#4be0cb]" /> HRM &amp; Payroll
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        HRM &amp; Payroll
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Your people,<br />beside your till.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Employees, shifts, attendance, leave, payroll and a staff
                        self-service portal — in the same system that runs your
                        sales, not a second HR app to sync.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('hrm-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Locked payroll periods &middot; approved corrections &middot; private employee portal
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><PayrollMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Hire to payday, one system</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Employee records, documents and department structure',
                                'Shifts, attendance events, timesheets and approved corrections',
                                'Leave types, balances and a holiday calendar that counts working days',
                                'Payroll periods, generated payslips and a draft→approve→pay lifecycle',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The whole people stack</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Everything between "you're hired" and "you're paid"</h2>
                        <p className="mt-5 text-slate-500">Not a bolt-on HR tool — the same company, the same branches, the same accounts that run the rest of the business.</p>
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
            <section id="hrm-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The month, end to end
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Schedule, track, request, pay</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">A payroll run is the last step of a month the system already recorded — not a spreadsheet rebuilt from memory.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Where trust matters most</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Payroll doesn't forgive sloppy software</h2>
                        <p className="mt-5 text-slate-300">People notice a wrong payslip instantly. So the system treats payroll the way it treats cash — gated, logged, reversible only on paper.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What a month looks like inside</h2>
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Payday without the spreadsheet</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">HRM &amp; payroll ships inside the same platform as your POS — staff sell, attend, request and get paid without leaving it.</p>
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
