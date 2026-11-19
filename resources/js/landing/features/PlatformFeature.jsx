import React from 'react';
import {
    ArrowLeft, ArrowRight, Smartphone, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle,
    Globe, Eye, ClipboardList, Store, RefreshCw,
    Bell, History, WifiOff, Monitor, Download,
    Printer, Rocket, CloudOff,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Globe,
        title: 'One URL, the whole platform',
        body: 'The same workspace runs in any modern browser — counter PC, office laptop, a phone in the stockroom. Nothing to install to get started.',
    },
    {
        icon: Download,
        title: 'Installs like a real app',
        body: 'It\u2019s a PWA — "Add to Home Screen" gives it an icon, its own window and a splash screen, on desktop and mobile alike.',
    },
    {
        icon: Smartphone,
        title: 'A native Android shell',
        body: 'Sehacore ships as a real Android app built on Capacitor — native splash, keyboard handling and status bar, same workspace inside.',
    },
    {
        icon: Printer,
        title: 'Native printing on Android',
        body: 'Receipts and documents print straight from the app to the counter printer — the web\u2019s print dialog isn\u2019t in your way at rush hour.',
    },
    {
        icon: Bell,
        title: 'Push that reaches the pocket',
        body: 'Firebase push notifications land on the Android app — approvals, alerts and messages reach staff who aren\u2019t at a desk.',
    },
    {
        icon: WifiOff,
        title: 'The terminal sells through outages',
        body: 'The POS terminal queues sales offline and syncs with full server revalidation — the web or app shell keeps working once the network is back.',
    },
    {
        icon: RefreshCw,
        title: 'Updates deploy, not download',
        body: 'New versions ship server-side — the shell reloads itself on activate, the Android app streams the update. No store resubmission for UI changes.',
    },
    {
        icon: Store,
        title: 'Same login, same permissions',
        body: 'A cashier\u2019s phone shows a cashier\u2019s world — roles, branches and company data are identical on every screen, enforced server-side.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Open the URL', body: 'Any modern browser — the whole platform loads as a single-page app, no installer required.' },
    { n: '02', title: 'Install it like an app', body: 'Add to Home Screen (PWA) or deploy the Android shell — icon, window, splash and native feel.' },
    { n: '03', title: 'Work from anywhere', body: 'Register on the counter, approvals on a phone, reports on a laptop — same data, same permissions.' },
    { n: '04', title: 'Stay current, automatically', body: 'Deploy once to the server — every surface picks up the new version on next load, no device-by-device updates.' },
];

const TRUST = [
    { icon: History, title: 'Updates are atomic', body: 'Build assets are content-hashed and the service worker swaps them on activate — nobody gets half an update mid-sale.' },
    { icon: Lock, title: 'A shell can\u2019t bypass the API', body: 'Every screen — browser, PWA, Android — talks to the same gated endpoints. The device is presentation; authority stays server-side.' },
    { icon: ShieldCheck, title: 'Push is registered, not broadcast', body: 'Devices register push tokens per user — notifications reach the right person\u2019s phone, not every install of the app.' },
    { icon: Eye, title: 'Offline is honest, not implied', body: 'The POS terminal genuinely sells offline. Everything else is online-first — the page says so instead of pretending.' },
    { icon: ClipboardList, title: 'Same tenant walls on glass', body: 'Company and branch scoping is identical on every surface — a phone can\u2019t see what the desktop can\u2019t.' },
    { icon: CloudOff, title: 'The app knows when it\u2019s down', body: 'A heartbeat checks the real API — a dead server behind live Wi-Fi is treated as offline, not green.' },
];

const CAN = [
    'Run the whole platform in any modern browser — nothing to install',
    'Install as a PWA with an icon, window and splash screen',
    'Ship as a native Android app with push, printing and splash polish',
    'Sell through outages on the POS terminal, sync after',
    'Update every surface from one server deploy',
    'Keep identical logins, roles and branch scope on every device',
];

const CANT = [
    'Pretend a phone is a different system — it\u2019s the same permissions',
    'Force a store roundtrip for a UI fix — updates stream from the server',
    'Claim everything works offline — only the POS terminal does',
    'Send pushes to phones that didn\u2019t register — tokens are per user',
    'Leave a device on a stale build — the shell swaps assets on activate',
    'Widen access on mobile — the server enforces the same gates',
];

/* ----------------------------- mocks ----------------------------- */

function DeviceMock() {
    return (
        <div className="space-y-4">
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <Globe size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">Sehacore — one workspace</p>
                    <p className="text-[11px] text-slate-400">sehacore.com · same login, every surface</p>
                </div>
            </div>
            <div className="grid grid-cols-3 gap-2.5">
                {[
                    [Monitor, 'Counter PC', 'POS terminal — cash drawer open', 'bg-[#e6faf7] text-[#00b4a0]'],
                    [Smartphone, 'Owner\u2019s phone', 'approvals · reports · alerts', 'bg-[#eef2ff] text-[#6366f1]'],
                    [Store, 'Stockroom tablet', 'counts · transfers · GRNs', 'bg-[#fdeef7] text-[#d15ba3]'],
                ].map(([Icon, d, s, tint]) => (
                    <div key={d} className="bg-white rounded-2xl border border-slate-100 p-3.5 text-center">
                        <span className={`inline-flex w-9 h-9 rounded-xl items-center justify-center ${tint}`}><Icon size={17} /></span>
                        <p className="mt-2 text-[11px] font-bold text-slate-700">{d}</p>
                        <p className="text-[9px] text-slate-400 leading-snug mt-0.5">{s}</p>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 flex items-center justify-between">
                <span className="text-[11px] text-slate-500 flex items-center gap-1.5"><ShieldCheck size={12} className="text-[#00b4a0]" /> Version v2.4.1 — every screen, simultaneously</span>
                <span className="text-[9px] font-bold text-[#0795ad] bg-[#e6faf7] px-2 py-0.5 rounded-full">SYNCED</span>
            </div>
        </div>
    );
}

function InstallMock() {
    return (
        <div className="space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Download size={16} className="text-[#0795ad]" /> Add to Home Screen
            </p>
            <div className="flex items-center gap-3 rounded-2xl bg-[#faf7fd] p-4">
                <span className="w-12 h-12 rounded-2xl flex items-center justify-center text-white text-lg font-extrabold shrink-0" style={{ background: 'linear-gradient(135deg, #0795ad, #00b4a0)' }}>S</span>
                <div className="flex-1 min-w-0">
                    <p className="text-[12px] font-bold text-slate-800">Sehacore POS</p>
                    <p className="text-[10px] text-slate-400">sehacore.com — installs in one tap</p>
                </div>
            </div>
            <div className="flex gap-2.5">
                <span className="flex-1 text-center text-[11px] font-bold text-white rounded-xl py-2.5" style={{ background: 'linear-gradient(90deg, #0795ad, #14b8cf)' }}>Install</span>
                <span className="flex-1 text-center text-[11px] font-bold text-slate-500 bg-slate-100 rounded-xl py-2.5">Not now</span>
            </div>
            <p className="text-[11px] text-slate-400">Installed, it opens in its own window with a splash — indistinguishable from a store app on the home screen.</p>
        </div>
    );
}

function PushMock() {
    return (
        <div className="space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Bell size={16} className="text-[#0795ad]" /> Push reaches the pocket
            </p>
            <div className="space-y-2">
                {[
                    ['Leave request approved', 'Grace\u2019s annual leave — 12–13 Mar', '2m ago'],
                    ['Register X-2 variance', 'Counted $8.50 short at close', '14m ago'],
                    ['Repair JS-0091 ready', 'Customer notified — collect today', '1h ago'],
                ].map(([t, d, ago]) => (
                    <div key={t} className="flex items-start gap-3 rounded-xl bg-[#faf7fd] px-3.5 py-3">
                        <span className="w-8 h-8 rounded-xl bg-white border border-slate-100 flex items-center justify-center shrink-0 text-[#00b4a0]"><Bell size={13} /></span>
                        <div className="min-w-0 flex-1">
                            <p className="text-[12px] font-semibold text-slate-700">{t}</p>
                            <p className="text-[10px] text-slate-400">{d}</p>
                        </div>
                        <span className="text-[9px] text-slate-300 shrink-0">{ago}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Each device registers a push token per user — alerts find the person, not just the app.</p>
        </div>
    );
}

function OfflineMock() {
    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <WifiOff size={16} className="text-[#f08a3c]" /> Terminal — offline mode
                </p>
                <span className="text-[10px] font-bold text-[#f08a3c] bg-[#fff3e8] px-2.5 py-1 rounded-full">OFFLINE</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['OFF-T2-0014', '$42.00 — cash', 'queued'],
                    ['OFF-T2-0015', '$18.75 — cash', 'queued'],
                    ['OFF-T2-0016', '$96.30 — cash', 'queued'],
                ].map(([r, a, s]) => (
                    <div key={r} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div>
                            <p className="font-semibold text-slate-700">{r}</p>
                            <p className="text-[10px] text-slate-400">{a}</p>
                        </div>
                        <span className="text-[10px] font-bold text-[#f08a3c]">{s}</span>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-[#e6faf7]/50 border border-[#00b4a0]/15 px-3.5 py-2.5 text-[11px] text-slate-600 flex items-start gap-2">
                <RefreshCw size={13} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                Network back → sales replay through the same server-side rules and land as real invoices.
            </div>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Any screen',
        title: 'Install in a tap, no IT visit',
        body: 'The PWA installs from the browser with a home-screen icon and its own window — or deploy the Android app for a store-listed native shell.',
        mock: <InstallMock />,
    },
    {
        tag: 'Away from the desk',
        title: 'The business reaches your pocket',
        body: 'Approvals, register variances and job-ready alerts arrive as native pushes on Android — staff act on them without opening the app first.',
        mock: <PushMock />,
    },
    {
        tag: 'The bad day',
        title: 'Internet down, tills still ringing',
        body: 'The POS terminal keeps selling offline — cash only, queued locally — then syncs each sale through the same server rules when the network returns.',
        mock: <OfflineMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function PlatformFeature({ onBack, onRegister, onLogin }) {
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
                        <Smartphone size={18} className="text-[#4be0cb]" /> Web · PWA · Android
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-16 sm:pt-20 sm:pb-20">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Web · PWA · Android
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        One workspace.<br />Every screen.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        The same platform in the browser, installed as a PWA,
                        or shipped as a native Android app — with push,
                        native printing and an offline-proof till.
                    </p>
                    <div className="reveal mt-9 flex flex-col sm:flex-row sm:flex-wrap justify-center gap-3.5 sm:gap-4">
                        <button onClick={onRegister} className="inline-flex items-center justify-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('platform-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Same permissions on every device &middot; updates from one deploy &middot; native Android shell
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative pt-14 sm:pt-16 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-10 lg:gap-14 items-start">
                    <div className="reveal lg:col-span-3"><DeviceMock /></div>
                    <div className="reveal lg:col-span-2 border-t border-slate-200/80 lg:border-0 pt-8 lg:pt-0" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Wherever the work is</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Browser-first — the full platform loads at one URL',
                                'Installable PWA — icon, window and splash on any OS',
                                'Native Android app with push and counter printing',
                                'Offline-capable POS terminal — the till survives the outage',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Every surface covered</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Counter, office, pocket — the same system</h2>
                        <p className="mt-5 text-slate-500">Not three apps that sync badly. One application, served to whichever screen is in front of you.</p>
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
            <section id="platform-flow" className="py-14 sm:py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> Deploy once, run everywhere
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">From URL to native shell</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">There's no device farm to manage — a server deploy reaches every surface at the next page load.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Same rules, every screen</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">The device is a window — the server is the law</h2>
                        <p className="mt-5 text-slate-300">A smaller screen doesn't mean a smaller ruleset. Whatever the glass, the same gates hold behind it.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Three surfaces, one day</h2>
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
                    <Rocket size={26} className="mx-auto text-[#00b4a0]" />
                    <h2 className="mt-5 text-3xl sm:text-4xl font-extrabold tracking-tight text-slate-900">Your business, in every pocket</h2>
                    <p className="mt-4 max-w-xl mx-auto text-slate-500">Start in a browser today; install it, pocket it, and put it on the counter tomorrow — same system throughout.</p>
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
