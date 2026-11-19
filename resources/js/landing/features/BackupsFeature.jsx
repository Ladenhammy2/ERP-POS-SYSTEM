import React from 'react';
import {
    ArrowLeft, ArrowRight, DatabaseBackup, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle, Zap,
    Eye, ClipboardList, History, Download,
    AlertTriangle, HardDrive, BadgeCheck, Timer,
    Globe,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Timer,
        title: 'Automatic, on a rhythm you set',
        body: 'The scheduler checks every minute — snapshots fire at your configured interval (default: hourly) without anyone remembering anything.',
    },
    {
        icon: HardDrive,
        title: 'File backups too, nightly',
        body: 'Database isn\u2019t the only thing worth keeping — uploaded files get their own daily run, alongside nightly binlog shipping for point-in-time recovery.',
    },
    {
        icon: History,
        title: 'Every run is a record',
        body: 'Each backup writes a run row — when it started, how it ended, how big the file is. "Do we have a recent backup?" has a real answer.',
    },
    {
        icon: Download,
        title: 'Download when you need it',
        body: 'Any snapshot downloads straight from the list — rate-limited, permission-gated, and the big file streams rather than dying mid-transfer.',
    },
    {
        icon: BadgeCheck,
        title: 'Verify before you trust it',
        body: 'A backup you can\u2019t restore is decoration — the verify action checks the archive\u2019s integrity so a corrupt file doesn\u2019t fake your safety.',
    },
    {
        icon: Zap,
        title: 'Run one on demand',
        body: 'Before a risky change or a big import, force a snapshot now — the schedule doesn\u2019t own you.',
    },
    {
        icon: ClipboardList,
        title: 'Retention with real limits',
        body: 'Keep N days, cap the file count, cap total size — old snapshots prune themselves so the disk doesn\u2019t become the incident.',
    },
    {
        icon: Globe,
        title: 'Offsite copies ship nightly',
        body: 'Binlogs ship out on their own nightly schedule with a separate retention cap — the server burning down isn\u2019t the same as the data dying.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Set the policy once', body: 'Interval, retention days, file caps and whether it\u2019s enabled at all — five minutes in settings, then forget it exists.' },
    { n: '02', title: 'Snapshots write themselves', body: 'The scheduler runs every minute; when the interval is due, a fresh archive lands and a run row records it.' },
    { n: '03', title: 'Retention prunes quietly', body: 'Age, count and size caps roll old archives off — the vault stays useful instead of becoming a disk-full incident.' },
    { n: '04', title: 'Verify & download when it matters', body: 'Check integrity from the list, pull a copy locally, or force a fresh run before that big migration.' },
];

const TRUST = [
    { icon: Lock, title: 'Backups are permission-gated', body: 'View, manage and download are separate permissions — a staff member who can see the list can\u2019t necessarily pull the data.' },
    { icon: ShieldCheck, title: 'Downloads are rate-limited', body: 'Bulk pulls are throttled per user — a compromised session can\u2019t exfiltrate the vault at wire speed.' },
    { icon: BadgeCheck, title: 'Integrity is checkable', body: 'The verify action proves an archive opens and parses — you find out a backup is bad while checking, not while restoring.' },
    { icon: History, title: 'Runs can\u2019t overlap', body: 'Scheduled jobs lock against each other — two backups never write over each other mid-snapshot.' },
    { icon: AlertTriangle, title: 'The schedule is honest', body: 'If backups are disabled or a run fails, the run log shows it — you see a gap in the list instead of assuming coverage.' },
    { icon: Eye, title: 'Old files die on schedule', body: 'Retention is enforced by the same process that creates the archives — the vault can\u2019t silently grow past its caps.' },
];

const CAN = [
    'Snapshot the database automatically on your interval',
    'Back up uploaded files and ship binlogs every night',
    'Keep a run history with sizes, status and timestamps',
    'Download any snapshot, verify its integrity first',
    'Force a manual run before a risky operation',
    'Bound the vault — retention days, max files, max size',
];

const CANT = [
    'Let a backup job run over a previous one — jobs lock',
    'Pretend coverage when disabled — the run list shows the gap',
    'Let any viewer download — that\u2019s a separate permission',
    'Grow past its own retention caps',
    'Ship a corrupt archive undetected — verify catches it',
    'Lose offsite copies to one disk — binlogs go out nightly',
];

/* ----------------------------- mocks ----------------------------- */

function RunsMock() {
    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Backup runs</p>
                    <p className="text-[11px] text-slate-400">Interval: hourly · retention: 14 days · max 20 files</p>
                </div>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full flex items-center gap-1">
                    <CheckCircle2 size={10} /> HEALTHY
                </span>
            </div>
            <div className="space-y-1.5">
                {[
                    ['backup-2026-03-11-1400.sql.gz', 'today 14:00', '184.2 MB', 'Verified'],
                    ['backup-2026-03-11-1300.sql.gz', 'today 13:00', '183.9 MB', 'OK'],
                    ['backup-2026-03-11-1200.sql.gz', 'today 12:00', '183.7 MB', 'OK'],
                    ['files-2026-03-11-0220.tar.gz', 'nightly files', '412.6 MB', 'OK'],
                ].map(([f, t, s, v]) => (
                    <div key={f} className="flex items-center justify-between rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 text-[12px]">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700 truncate font-mono text-[11px]">{f}</p>
                            <p className="text-[10px] text-slate-400">{t}</p>
                        </div>
                        <div className="flex items-center gap-2.5 shrink-0">
                            <span className="text-[10px] text-slate-400">{s}</span>
                            <span className={`text-[9px] font-bold px-2 py-0.5 rounded-full ${v === 'Verified' ? 'text-[#00b4a0] bg-[#e6faf7]' : 'text-slate-500 bg-slate-100'}`}>{v}</span>
                        </div>
                    </div>
                ))}
            </div>
            <div className="grid grid-cols-3 gap-2.5 text-center">
                {[
                    ['Last run', '38 min ago'],
                    ['Vault size', '2.1 GB'],
                    ['Offsite', 'nightly'],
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

function SettingsMock() {
    return (
        <div className="space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <ClipboardList size={16} className="text-[#0795ad]" /> The policy, once
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Automatic backups', 'enabled'],
                    ['Interval', 'every 60 minutes'],
                    ['Keep for', '14 days'],
                    ['Vault limits', '20 files · 2 GB max'],
                    ['Offsite binlogs', 'nightly · keep 60'],
                ].map(([k, v]) => (
                    <div key={k} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <span className="text-slate-500">{k}</span>
                        <b className="text-slate-700">{v}</b>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Five settings, then it runs itself — the schedule owns the remembering, not you.</p>
        </div>
    );
}

function VerifyMock() {
    return (
        <div className="space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <BadgeCheck size={16} className="text-[#0795ad]" /> Verify before you trust it
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Archive opens', 'gzip stream reads to the end'],
                    ['Contents parse', 'table manifests found intact'],
                    ['Size on record', '184.2 MB matches the run row'],
                ].map(([t, d]) => (
                    <div key={t} className="flex items-start gap-2.5 rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <CheckCircle2 size={14} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                        <div>
                            <p className="font-semibold text-slate-700">{t}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-[#e6faf7]/50 border border-[#00b4a0]/15 px-3.5 py-2.5 text-[11px] text-slate-600 flex items-start gap-2">
                <AlertTriangle size={13} className="mt-0.5 shrink-0 text-[#f08a3c]" />
                A corrupt archive would fail this check — discovered now, not mid-restore.
            </div>
        </div>
    );
}

function PruneMock() {
    return (
        <div className="space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <History size={16} className="text-[#0795ad]" /> Retention keeps the vault lean
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['backup-2026-02-24-2300.sql.gz', '16 days old → pruned', 'text-rose-400'],
                    ['backup-2026-03-10-2300.sql.gz', 'oldest kept — inside window', 'text-[#00b4a0]'],
                    ['files-2026-03-11-0220.tar.gz', 'nightly · kept', 'text-[#00b4a0]'],
                ].map(([f, s, tint]) => (
                    <div key={f} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <span className="font-mono text-[10px] text-slate-500 truncate">{f}</span>
                        <span className={`text-[10px] font-bold ${tint} shrink-0 ml-2`}>{s}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Age, count and size caps roll old archives off — the disk never becomes the incident.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Setup',
        title: 'Five minutes of policy, then forget it',
        body: 'Interval, retention, caps — the scheduler checks every minute and fires when due. Nobody\u2019s job is "remember to back up".',
        mock: <SettingsMock />,
    },
    {
        tag: 'Confidence',
        title: 'A backup you verified, not one you hope works',
        body: 'The verify action opens and parses the archive — the difference between a safety net and a decoration.',
        mock: <VerifyMock />,
    },
    {
        tag: 'Hygiene',
        title: 'Old archives clean themselves up',
        body: 'Retention days, file caps and size limits roll the vault forward — disk-full is the one backup failure you never see.',
        mock: <PruneMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function BackupsFeature({ onBack, onRegister, onLogin }) {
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
                        <DatabaseBackup size={18} className="text-[#4be0cb]" /> Scheduled Backups
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-16 sm:pt-20 sm:pb-20">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Scheduled Backups
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Backups nobody<br />has to remember.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        The database snapshots itself on your schedule, files back
                        up nightly, binlogs ship offsite — and every archive can be
                        verified and downloaded when it matters.
                    </p>
                    <div className="reveal mt-9 flex flex-col sm:flex-row sm:flex-wrap justify-center gap-3.5 sm:gap-4">
                        <button onClick={onRegister} className="inline-flex items-center justify-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('backup-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Automated snapshots &middot; nightly file &amp; binlog shipping &middot; verified archives
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative pt-14 sm:pt-16 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-10 lg:gap-14 items-start">
                    <div className="reveal lg:col-span-3"><RunsMock /></div>
                    <div className="reveal lg:col-span-2 border-t border-slate-200/80 lg:border-0 pt-8 lg:pt-0" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Coverage you can point at</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Automatic database snapshots on your interval — default hourly',
                                'Nightly file backups and offsite binlog shipping',
                                'Every run logged — coverage is provable, not assumed',
                                'Verify, download, or force a run on demand',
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
            <section className="py-14 sm:py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Belt and suspenders</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Three schedules, one vault, zero rituals</h2>
                        <p className="mt-5 text-slate-500">Database on the interval, files and binlogs nightly — the boring, critical work that only gets done when it does itself.</p>
                    </div>
                    <div className="mt-12 sm:mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-x-10 gap-y-10">
                        {CAPABILITIES.map((d, i) => (
                            <div key={d.title} className="reveal" style={{ '--reveal-delay': `${(i % 4) * 80}ms` }}>
                                <span className="inline-flex items-center gap-2.5 text-[#00b4a0]">
                                        <d.icon size={18} />
                                        <h3 className="text-[15px] font-bold text-slate-900">{d.title}</h3>
                                    </span>
                                <p className="mt-2 text-[13px] text-slate-500 leading-relaxed">{d.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* how it works */}
            <section id="backup-flow" className="py-14 sm:py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> Set once, run forever
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">The lifecycle of a snapshot</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">The best backup policy is the one nobody has to think about — this one runs itself and shows its work.</p>
                    </div>
                    <div className="mt-12 sm:mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-x-10 gap-y-10">
                        {HOW_STEPS.map((s, i) => (
                            <div key={s.n} className="reveal" style={{ '--reveal-delay': `${i * 90}ms` }}>
                                <span className="text-[11px] font-bold tracking-[0.2em] text-slate-300">STEP {s.n}</span>
                                <h3 className="mt-3 text-base font-bold text-slate-900">{s.title}</h3>
                                <p className="mt-2.5 text-sm text-slate-500 leading-relaxed">{s.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* trust strip */}
            <section className="py-14 sm:py-16 lg:py-24 relative overflow-hidden">
                <div className="absolute inset-0" style={{ background: 'linear-gradient(130deg, #0f172a 0%, #155e6b 62%, #0795ad 130%)' }} />
                <div className="pointer-events-none absolute -top-24 -left-24 w-96 h-96 rounded-full bg-[#00b4a0]/20 blur-3xl" />
                <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">A vault, not a folder</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">The copies are guarded like the originals</h2>
                        <p className="mt-5 text-slate-300">A backup contains everything. So it gets the same gates, the same throttles and the same honest logging as the live data.</p>
                    </div>
                    <div className="mt-12 sm:mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-x-10 gap-y-10">
                        {TRUST.map((t, i) => (
                            <div key={t.title} className="reveal" style={{ '--reveal-delay': `${(i % 3) * 90}ms` }}>
                                <span className="inline-flex items-center gap-2.5 text-[#8ef0e2]">
                                    <t.icon size={18} />
                                    <h3 className="text-[15px] font-bold text-white">{t.title}</h3>
                                </span>
                                <p className="mt-2.5 text-sm text-slate-300 leading-relaxed">{t.body}</p>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            {/* scenarios */}
            <section className="py-14 sm:py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">In practice</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What coverage looks like daily</h2>
                    </div>
                    <div className="mt-10 sm:mt-14 space-y-12 sm:space-y-16">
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
            <section className="py-14 sm:py-16 lg:py-24">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Straight talk</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">What it does — and what it never will</h2>
                    </div>
                    <div className="mt-12 sm:mt-14 grid md:grid-cols-2 gap-x-10 gap-y-10">
                        <div className="reveal">
                            <h3 className="flex items-center gap-2.5 font-bold text-slate-900"><CheckCircle2 size={20} className="text-[#00b4a0]" /> It can</h3>
                            <ul className="mt-5 space-y-3">
                                {CAN.map((c) => (
                                    <li key={c} className="flex items-start gap-2.5 text-sm text-slate-600"><CheckCircle2 size={15} className="mt-0.5 shrink-0 text-[#00b4a0]" /> {c}</li>
                                ))}
                            </ul>
                        </div>
                        <div className="reveal border-t border-slate-200/80 pt-8 md:border-0 md:pt-0" style={{ '--reveal-delay': '90ms' }}>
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

            {/* CTA */}
            <section className="py-14 sm:py-16 lg:py-20 bg-[#faf7fd]">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center reveal">
                    <DatabaseBackup size={26} className="mx-auto text-[#00b4a0]" />
                    <h2 className="mt-5 text-3xl sm:text-4xl font-extrabold tracking-tight text-slate-900">Sleep better tonight</h2>
                    <p className="mt-4 max-w-xl mx-auto text-slate-500">Backups run on every plan — the worst day is the day you'll be glad they did.</p>
                    <div className="mt-8 flex flex-col sm:flex-row sm:flex-wrap justify-center gap-3.5 sm:gap-4">
                        <button onClick={onRegister} className="inline-flex items-center justify-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>Start your free trial <ArrowRight size={16} /></button>
                        <button onClick={onBack} className="text-sm font-semibold text-slate-600 border-2 border-slate-200 px-8 py-3.5 rounded-full hover:bg-white transition">Explore all features</button>
                    </div>
                </div>
            </section>

            <LandingFooter onLogin={onLogin} onRegister={onRegister} />
        </div>
    );
}
