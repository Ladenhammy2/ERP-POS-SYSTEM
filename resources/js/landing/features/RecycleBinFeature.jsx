import React from 'react';
import {
    ArrowLeft, ArrowRight, Trash2, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle, Zap,
    Store, RotateCcw, AlertTriangle,
    History, FileText, Receipt, Search,
    Undo2, Ban,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Trash2, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Deletes never mean "gone"',
        body: 'Sales, products, customers, suppliers, quotes, proformas, POs, expenses, returns, transfers, adjustments, GRNs and opening stock — a delete lands in the bin first, always.',
    },
    {
        icon: Undo2, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'One click, fully restored',
        body: 'Restoring isn\u2019t unchecking a box — the record comes back with its stock movements and accounting journals rebuilt, in one transaction.',
    },
    {
        icon: Search, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Find the mistake fast',
        body: 'A tab per record type with live counts, search by document number or name, sortable and paginated — the bin is a tool, not a graveyard.',
    },
    {
        icon: RotateCcw, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Stock comes back with it',
        body: 'A restored sale re-deducts its stock; a restored PO re-adds it — and its GRNs come back too. The shelf agrees with the document again.',
    },
    {
        icon: Receipt, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'The ledger follows',
        body: 'Restored documents repost their voided journals — sales, goods-received and payment entries all return to the books where they belong.',
    },
    {
        icon: Ban, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Protected history stays protected',
        body: 'A product with transaction history can\u2019t be hard-deleted; a sale with recorded returns can\u2019t either. The bin refuses to erase what other records depend on.',
    },
    {
        icon: AlertTriangle, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Force-delete is deliberate',
        body: 'Permanent deletion is a separate action — journals voided first, children cascaded, and a full snapshot written to the audit log before the record dies.',
    },
    {
        icon: Store, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Your bin, your branch only',
        body: 'The bin scopes to your company and your accessible branches — another site\u2019s deletions simply don\u2019t exist here.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Delete is soft by default', body: 'Removing a record parks it in the bin — nothing is erased on the first click, upstream checks refuse deletions that would strand dependencies.' },
    { n: '02', title: 'Find it in the bin', body: 'Thirteen record types in counted tabs — search the invoice number, the SKU, the supplier name.' },
    { n: '03', title: 'Restore as a transaction', body: 'Stock re-moves, journals repost, linked documents return — all inside one database transaction, all or nothing.' },
    { n: '04', title: 'Or let it go, properly', body: 'Force-delete voids journals, cascades children and archives a full snapshot to the audit log — then, and only then, it\u2019s gone.' },
];

const TRUST = [
    { icon: RotateCcw, title: 'Restores fail loudly, not wrongly', body: 'If a restored sale\u2019s stock has since sold, the restore refuses — it never clamps to zero and quietly overstates your shelf.' },
    { icon: Receipt, title: 'Journals can\u2019t be orphaned', body: 'Force-delete voids the accounting entries before removing the record — no document ever dies leaving live money behind it.' },
    { icon: History, title: 'The audit row outlives the record', body: 'A permanent delete first snapshots the entire record into the audit log — what existed is provable even after it\u2019s gone.' },
    { icon: Lock, title: 'Branch walls hold in the bin', body: 'Restore and delete verify the company and branch again server-side — a restricted user can\u2019t resurrect another site\u2019s sale.' },
    { icon: AlertTriangle, title: 'Honest collisions', body: 'Restore a product whose SKU was reused and you get a clear refusal, not a crash — rename the new one first.' },
    { icon: ShieldCheck, title: 'Fail closed, everywhere', body: 'No active company means an empty bin — the screen shows nothing rather than risk showing the wrong tenant\u2019s trash.' },
];

const CAN = [
    'Hold 13 record types — every module\u2019s deletions land in one bin',
    'Restore a sale with stock re-deducted and journals reposted',
    'Bring a PO back with its GRNs and payments re-entered in the ledger',
    'Search, sort and count trashed records per type',
    'Force-delete — with journals voided and an audit snapshot first',
    'Refuse deletions that would erase linked history',
];

const CANT = [
    'Erase on the first delete — everything parks in the bin first',
    'Restore over reused identifiers — a taken SKU gets a clear 422',
    'Hard-delete a product other records still reference',
    'Hard-delete a sale that has recorded returns — that history is permanent',
    'Show another company\u2019s or another branch\u2019s trash',
    'Drop a record without its story surviving in the audit log',
];

/* ----------------------------- mocks ----------------------------- */

function BinMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Recycle bin</p>
                    <p className="text-[11px] text-slate-400">Main Branch · everything deleted, in one place</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full">41 items</span>
            </div>
            <div className="flex flex-wrap gap-1.5">
                {[
                    ['Sales', '6', true], ['Products', '11', false], ['Customers', '3', false],
                    ['Purchases', '4', false], ['Expenses', '8', false], ['Transfers', '2', false], ['+7 more', '', false],
                ].map(([t, c, on]) => (
                    <span key={t} className={`text-[10px] font-bold px-2.5 py-1 rounded-full ${on ? 'bg-[#00b4a0] text-white' : 'bg-white border border-slate-200 text-slate-500'}`}>
                        {t}{c ? ` · ${c}` : ''}
                    </span>
                ))}
            </div>
            <div className="space-y-1.5">
                {[
                    ['INV-2026-0314', 'Walk-in customer · $96.30', 'deleted today'],
                    ['INV-2026-0309', 'Amina Wanjiru · $212.00', 'deleted yesterday'],
                    ['INV-2026-0298', 'Store credit sale · $45.50', 'deleted Mon'],
                ].map(([n, d, when]) => (
                    <div key={n} className="flex items-center justify-between rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 text-[12px]">
                        <div className="min-w-0">
                            <p className="font-semibold text-slate-700">{n}</p>
                            <p className="text-[10px] text-slate-400">{d} · {when}</p>
                        </div>
                        <div className="flex gap-1.5 shrink-0">
                            <span className="inline-flex items-center gap-1 text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2 py-1 rounded-lg"><RotateCcw size={10} /> Restore</span>
                            <span className="inline-flex items-center gap-1 text-[10px] font-bold text-rose-400 bg-rose-50 px-2 py-1 rounded-lg"><Trash2 size={10} /></span>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

function RestoreMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Undo2 size={16} className="text-[#0795ad]" /> Restoring INV-2026-0314
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Stock re-deducted', '12 units back off the shelf — availability verified first'],
                    ['Journals reposted', 'the sale and its payment entries return to the ledger'],
                    ['Items restored', 'every line, batch split and payment row intact'],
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
                If the stock is gone — sold since — the restore refuses outright rather than faking the count.
            </div>
        </div>
    );
}

function RefuseMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Ban size={16} className="text-rose-400" /> Delete forever — refused
            </p>
            <div className="rounded-xl bg-rose-50/70 border border-rose-100 px-3.5 py-3 space-y-2 text-[12px]">
                <p className="font-semibold text-slate-700">"Amoxicillin 250mg × 100" can't be permanently deleted</p>
                {[
                    'Referenced by 412 sale items across 3 years',
                    'Referenced by 26 purchase order lines',
                    'Stock movements and batches still point at it',
                ].map((r) => (
                    <p key={r} className="flex items-start gap-2 text-slate-500">
                        <XCircle size={13} className="mt-0.5 shrink-0 text-rose-300" /> {r}
                    </p>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Hard-deleting it would erase line history inside live documents — so the bin says no. Restoring it, though: one click.</p>
        </div>
    );
}

function AuditMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <History size={16} className="text-[#0795ad]" /> The audit row outlives it
            </p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['restored', 'sales INV-2026-0314', 'Mariam · 10:42 · today', 'text-[#00b4a0]'],
                    ['permanently_deleted', 'customers C-0041', 'Mariam · 10:15 · today', 'text-rose-400'],
                    ['restored', 'purchases PO-2026-0038', 'Admin · yesterday', 'text-[#00b4a0]'],
                ].map(([a, s, m, tint]) => (
                    <div key={`${a}-${s}`} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <div className="min-w-0">
                            <p className={`text-[11px] font-bold ${tint}`}>{a}</p>
                            <p className="text-[10px] text-slate-400 truncate">{s} · {m}</p>
                        </div>
                        <FileText size={13} className="text-slate-300 shrink-0 ml-2" />
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">A permanent delete snapshots the whole record into this log first — what existed stays provable after it\u2019s gone.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Undo that works',
        title: 'Restore means restore everything',
        body: 'One click re-deducts the stock, reposts the journals and brings the document back whole — if the stock can\u2019t support it, you hear about it.',
        mock: <RestoreMock />,
    },
    {
        tag: 'Guarded history',
        title: 'Some records refuse to die',
        body: 'Products referenced by transactions, sales with recorded returns — the bin protects what other documents depend on, with a clear explanation.',
        mock: <RefuseMock />,
    },
    {
        tag: 'Accountable',
        title: 'Even the erasure is on record',
        body: 'Every restore and every permanent delete writes an audit row — and a hard delete archives the full record first, so nothing vanishes unwitnessed.',
        mock: <AuditMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function RecycleBinFeature({ onBack, onRegister, onLogin }) {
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
                        <Trash2 size={18} className="text-[#4be0cb]" /> Recycle Bin
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Recycle Bin
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Deleted &ne; gone.<br />Until you mean it.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Every delete lands in the bin first. Restoring rebuilds
                        stock, journals and links in one transaction — and even a
                        permanent delete leaves its story in the audit log.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('bin-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> 13 record types &middot; transactional restores &middot; audit-surviving deletes
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><BinMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">Mistakes are reversible</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'A delete never erases — the record parks in the bin',
                                'Restore is a transaction: stock, journals and links rebuilt',
                                'Force-delete is guarded — history that others depend on stays',
                                'Every restore and erasure writes an audit row',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Not a trash can — a time machine</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Deletion, engineered</h2>
                        <p className="mt-5 text-slate-500">Most systems pretend deletes are simple. Yours holds inventory, accounting and documents together — so the bin does the real work.</p>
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
            <section id="bin-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> The lifecycle of a delete
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Park, find, restore — or erase properly</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">Nothing in the system dies quietly — each stage is deliberate, reversible until it deliberately isn't.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Why it matters</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">The bin is where data integrity gets tested</h2>
                        <p className="mt-5 text-slate-300">Restores touch stock. Deletes touch the ledger. This is the module that proves the system holds together under the worst action there is.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">The day someone deletes the wrong thing</h2>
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Delete with a safety net</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">The recycle bin watches every module — so a wrong click costs a search, not your records.</p>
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
