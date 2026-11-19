import React from 'react';
import {
    ArrowLeft, ArrowRight, Truck, Package, PackageCheck, CheckCircle2,
    ShieldCheck, Lock, ListChecks, Ban, Scale, XCircle, MinusCircle, Zap,
    ClipboardList, Clock, Layers, Store, FileText, Receipt,
    CalendarClock, CreditCard, HandCoins, Upload, RotateCcw, BarChart3,
    Wallet, Eye, Landmark, Building2, Repeat,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Building2, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Supplier records that mean something',
        body: 'Codes auto-generate, contacts, tax and registration numbers, payment terms, lead times and bank details live on one card — bank accounts encrypted at rest.',
    },
    {
        icon: Upload, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Bulk supplier import',
        body: 'Download the template, preview the rows, fix what\'s flagged, import — hundreds of vendors onboard in minutes, not days of typing.',
    },
    {
        icon: FileText, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Purchase orders',
        body: 'PO-YYYY-#### numbering, expected and due dates, per-line discounts, order tax and shipping charges — with the last price you paid each supplier remembered per product.',
    },
    {
        icon: PackageCheck, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Receiving you can\u2019t fake',
        body: 'Goods land as GRNs against the PO — line by line, partial receipts welcome. You physically can\u2019t receive more than was ordered.',
    },
    {
        icon: HandCoins, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Payments on what arrived',
        body: 'Multiple payments per PO with method tracking. Balance due counts only the received value — you never owe for stock still on a truck.',
    },
    {
        icon: Eye, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Supplier 360',
        body: 'Every PO, payment, return and ledger entry on one supplier page — with a printable PDF ledger for the statement conversation.',
    },
    {
        icon: Layers, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Straight into stock',
        body: 'Received goods become batches with expiry dates — feeding the same FEFO chain the till draws from. No re-entry, no drift.',
    },
    {
        icon: BarChart3, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Four report families',
        body: 'Purchases by supplier, branch, product, buyer or method; product buying analysis; payment and outstanding reports; supplier rankings.',
    },
];

const HOW_STEPS = [
    {
        n: '01', title: 'Profile the supplier',
        body: 'One record per vendor — terms, lead time, contacts, banking — or import the whole address book from a spreadsheet.',
    },
    {
        n: '02', title: 'Raise the purchase order',
        body: 'Numbered POs with expected dates, line discounts, tax and shipping. The system even recalls what you last paid this supplier for each item.',
    },
    {
        n: '03', title: 'Receive against it',
        body: 'GRNs book goods in line by line — partial deliveries keep the PO open. Stock lands as sellable batches the moment it\u2019s counted.',
    },
    {
        n: '04', title: 'Pay & reconcile',
        body: 'Pay in as many installments as needed — the ledger tracks paid, due and outstanding per supplier, per branch, forever.',
    },
];

const TRUST = [
    {
        icon: Ban, title: 'Over-receipt is impossible',
        body: 'The server caps every line at ordered-minus-received under a row lock — ten people can\u2019t accidentally book in 120 when 100 were ordered.',
    },
    {
        icon: Scale, title: 'You owe for what arrived',
        body: 'Balance due is computed on the received value, prorated through discounts, tax and shipping — a half-delivered PO can never demand its full total.',
    },
    {
        icon: Lock, title: 'Bank details encrypted',
        body: 'Supplier payout accounts are encrypted at rest — a stolen database dump doesn\u2019t hand anyone a routing number.',
    },
    {
        icon: ShieldCheck, title: 'Numbers that can\u2019t fork',
        body: 'PO and GRN numbers come from a shared sequence — retries and double-clicks can\u2019t mint two documents with one number.',
    },
    {
        icon: Store, title: 'Branch-scoped books',
        body: 'Orders, receipts and payments belong to a company and a branch — a location sees its own payables, never the group\u2019s.',
    },
    {
        icon: ListChecks, title: 'Deletable, not erasable',
        body: 'POs soft-delete into the recycle bin with the movement trail intact — corrections stay corrections, never disappearances.',
    },
];

const CAN = [
    'Run the full cycle — supplier → purchase order → GRN → payment → ledger',
    'Receive partial deliveries while the PO stays open for the remainder',
    'Track paid, due and outstanding per supplier, PO, branch or buyer',
    'Remember what you last paid each supplier for every product',
    'Import hundreds of suppliers from a spreadsheet with preview checks',
    'Print a supplier\u2019s ledger PDF for reconciliation calls',
];

const CANT = [
    'Book in more than was ordered — the cap is enforced under a lock',
    'Ask you to pay for stock that hasn\u2019t been received',
    'Lose the trail — every receipt, payment and adjustment is logged',
    'Duplicate a PO number, even if a request is retried or double-sent',
    'Leak bank details — payout accounts are encrypted at rest',
    'Let one branch\u2019s payables blur into another\u2019s',
];

/* ----------------------------- mocks ----------------------------- */

function PoMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            {/* header */}
            <div className="flex items-center gap-3 pb-1">
                <span className="w-10 h-10 rounded-xl bg-white border border-slate-100 flex items-center justify-center text-[#00b4a0]">
                    <FileText size={20} />
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-bold text-slate-900">PO-2026-0041</p>
                    <p className="text-[11px] text-slate-400">MedSupply Ltd · expected 24 Nov</p>
                </div>
                <span className="text-[10px] font-bold text-[#f08a3c] bg-[#fff3e8] px-2.5 py-1 rounded-full shrink-0">
                    Partially received
                </span>
            </div>

            {/* lines */}
            <div className="overflow-hidden rounded-xl border border-slate-100 bg-white">
                <table className="w-full text-[11px]">
                    <thead>
                        <tr className="bg-[#faf7fd] text-slate-400">
                            {['Item', 'Ordered', 'Received', ''].map((h) => (
                                <th key={h} className="px-3 py-1.5 text-left font-semibold">{h}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {[
                            ['Paracetamol 500mg', '200', '200', true],
                            ['Amoxicillin 250mg', '150', '80', false],
                            ['Vitamin C 1000mg', '100', '0', false],
                        ].map(([name, ord, rec, done]) => (
                            <tr key={name} className="border-t border-slate-50">
                                <td className="px-3 py-1.5 font-semibold text-slate-700">{name}</td>
                                <td className="px-3 py-1.5 text-slate-500">{ord}</td>
                                <td className="px-3 py-1.5 text-slate-500">{rec}</td>
                                <td className="px-3 py-1.5">
                                    {done
                                        ? <CheckCircle2 size={13} className="text-[#00b4a0]" />
                                        : <Clock size={13} className="text-[#f08a3c]" />}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {/* progress + money */}
            <div>
                <div className="flex justify-between text-[11px] font-semibold text-slate-500">
                    <span>Receiving progress</span><span>62%</span>
                </div>
                <div className="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                    <div className="h-full w-[62%] rounded-full" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }} />
                </div>
            </div>
            <div className="grid grid-cols-3 gap-2.5 text-center">
                {[
                    ['PO total', '$4,820.00'],
                    ['Received value', '$2,892.00'],
                    ['Balance due', '$892.00'],
                ].map(([k, v]) => (
                    <div key={k} className="bg-white rounded-xl border border-slate-100 py-2.5 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[13px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400 flex items-center gap-1.5">
                <Scale size={12} className="text-[#00b4a0]" /> Balance due counts only the $2,892 that actually arrived.
            </p>
        </div>
    );
}

function ReceiveMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <PackageCheck size={16} className="text-[#0795ad]" /> GRN-0091
                </p>
                <span className="text-[10px] font-bold text-[#00b4a0] bg-[#e6faf7] px-2.5 py-1 rounded-full">Booked in</span>
            </div>
            <p className="text-[12px] text-slate-500">Receiving against <b className="text-slate-700">PO-2026-0041</b> · Main Branch</p>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Amoxicillin 250mg', 'ordered 150', '+80 today', '70 remaining'],
                    ['Vitamin C 1000mg', 'ordered 100', '—', 'awaiting supplier'],
                ].map(([name, a, b, c]) => (
                    <div key={name} className="rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <p className="font-semibold text-slate-700">{name}</p>
                        <p className="text-[11px] text-slate-400">{a} · <b className="text-[#0795ad]">{b}</b> · {c}</p>
                    </div>
                ))}
            </div>
            <div className="flex items-start gap-2 rounded-xl bg-[#e6faf7]/60 border border-[#00b4a0]/15 px-3.5 py-2.5 text-[11px] text-slate-500">
                <Ban size={13} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                Tried booking in 90? The cap is ordered − received = 80. The server simply refuses the extra 10.
            </div>
        </div>
    );
}

function PaymentMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                    <HandCoins size={16} className="text-[#0795ad]" /> Payments — PO-2026-0041
                </p>
                <span className="text-[10px] font-bold text-[#f08a3c] bg-[#fff3e8] px-2.5 py-1 rounded-full">Partially paid</span>
            </div>
            <div className="space-y-2 text-[12px]">
                {[
                    ['Bank transfer', '12 Nov', '$1,500.00'],
                    ['Cash', '15 Nov', '$500.00'],
                ].map(([m, d, amt]) => (
                    <div key={m + d} className="flex items-center justify-between rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                        <span className="flex items-center gap-2 font-semibold text-slate-700">
                            <CreditCard size={13} className="text-slate-400" /> {m}
                            <span className="text-[11px] font-normal text-slate-400">· {d}</span>
                        </span>
                        <b className="text-slate-800">{amt}</b>
                    </div>
                ))}
            </div>
            <div>
                <div className="flex justify-between text-[11px] font-semibold text-slate-500">
                    <span>$2,000 paid of $2,892 received value</span><span>$892 due</span>
                </div>
                <div className="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                    <div className="h-full w-[69%] rounded-full" style={{ background: 'linear-gradient(90deg, #00b4a0 0%, #14b8cf 100%)' }} />
                </div>
            </div>
        </div>
    );
}

function SupplierMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <div className="flex items-center gap-3">
                <span className="w-10 h-10 rounded-xl bg-[#e6faf7] text-[#00b4a0] flex items-center justify-center font-extrabold text-sm">MS</span>
                <div>
                    <p className="text-sm font-bold text-slate-900">MedSupply Ltd</p>
                    <p className="text-[11px] text-slate-400">SUP-0012 · Wholesaler · Net 30 · 4-day lead</p>
                </div>
            </div>
            <div className="grid grid-cols-3 gap-2 text-center">
                {[
                    ['Lifetime', '$48.2k'],
                    ['Open POs', '3'],
                    ['Outstanding', '$2.9k'],
                ].map(([k, v]) => (
                    <div key={k} className="rounded-xl bg-[#faf7fd] py-2 px-1">
                        <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">{k}</p>
                        <p className="text-[13px] font-extrabold text-slate-800 mt-0.5">{v}</p>
                    </div>
                ))}
            </div>
            <div className="space-y-1.5 text-[11px] text-slate-500">
                <p className="flex justify-between"><span className="flex items-center gap-1.5"><FileText size={11} /> PO-2026-0041</span><span>+$4,820.00</span></p>
                <p className="flex justify-between"><span className="flex items-center gap-1.5"><PackageCheck size={11} /> GRN-0091 received</span><span className="text-slate-400">stock +280u</span></p>
                <p className="flex justify-between"><span className="flex items-center gap-1.5"><CreditCard size={11} /> Bank payment</span><span className="text-[#d15ba3]">−$1,500.00</span></p>
                <p className="flex justify-between"><span className="flex items-center gap-1.5"><RotateCcw size={11} /> Return to supplier</span><span className="text-[#d15ba3]">−$240.00</span></p>
            </div>
            <p className="text-[11px] text-[#0795ad] font-semibold flex items-center gap-1.5">
                <Receipt size={12} /> Printable ledger PDF — one click for the statement call.
            </p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Partial receiving',
        title: 'Take what arrives, keep the rest open',
        body: 'A 200-unit order showing up as 80 today isn\u2019t a problem — the GRN books the 80, the PO keeps the remaining 120 open, and your balance only counts what landed.',
        mock: <ReceiveMock />,
    },
    {
        tag: 'Payments',
        title: 'Pay in pieces, always know the tab',
        body: 'Deposit on order, balance on delivery, a late top-up after reconciliation — every payment lands on the PO with method and date, and the supplier\u2019s outstanding figure stays honest.',
        mock: <PaymentMock />,
    },
    {
        tag: 'Supplier 360',
        title: 'The whole relationship on one page',
        body: 'Lifetime spend, open orders, outstanding balance, returns and every ledger entry — plus a printable PDF statement for when the supplier\u2019s books disagree with yours.',
        mock: <SupplierMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function PurchasesFeature({ onBack, onRegister, onLogin }) {
    const scrollTo = (id) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth' });

    return (
        <div className="fixed inset-0 z-[90] overflow-y-auto bg-white font-display text-slate-600 antialiased">
            {/* hero band — dark navy, integrated nav, rounded bottom edge */}
            <section
                className="relative overflow-hidden rounded-b-[2.5rem] sm:rounded-b-[3.5rem]"
                style={{ background: 'linear-gradient(165deg, #0d0b2a 0%, #171748 52%, #0a3f52 135%)' }}
            >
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
                        <Truck size={18} className="text-[#4be0cb]" /> Purchases &amp; Suppliers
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
                        Purchases &amp; Suppliers
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Buy right. Receive once.<br />Pay exactly what's due.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Suppliers, purchase orders, goods-received notes and payments on one
                        rail — stock lands as sellable batches the moment it's counted, and
                        you only ever owe for what actually arrived.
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
                            onClick={() => scrollTo('purchases-flow')}
                            className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition"
                        >
                            See the lifecycle
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Over-receipt capped server-side &middot; encrypted bank details &middot; payables on received value
                    </p>
                </div>
            </section>

            {/* intro cards — live PO view + core focus */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3">
                        <PoMock />
                    </div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">
                            Buying, without the blind spots
                        </h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'One flow — supplier, order, receipt, payment, ledger',
                                'Partial deliveries stay open until the last unit lands',
                                'Payables computed on received value, never the paper total',
                                'Every document numbered, scoped and audit-trailed',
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

            {/* capabilities */}
            <section className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">The whole purchasing desk</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            From vendor list to vendor ledger
                        </h2>
                        <p className="mt-5 text-slate-500">
                            Everything between "we should order that" and "that invoice is settled" — in one connected flow.
                        </p>
                    </div>
                    <div className="mt-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {CAPABILITIES.map((d, i) => (
                            <div
                                key={d.title}
                                className="reveal group bg-white rounded-3xl p-6 border border-slate-100 shadow-sm hover:shadow-lg hover:-translate-y-1 transition-all duration-300"
                                style={{ '--reveal-delay': `${(i % 4) * 80}ms` }}
                            >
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

            {/* lifecycle */}
            <section id="purchases-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                                The lifecycle
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                                Order, receive, pay — nothing slips
                            </h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">
                            Each step writes the next — receiving draws from the PO, payments draw from what was received.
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Controls &amp; integrity</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            Payables your auditor signs off on
                        </h2>
                        <p className="mt-5 text-slate-300">
                            The honesty rules run on the server — a rushed receiver or a double-click can't bend them.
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

            {/* scenarios */}
            <section className="py-16 lg:py-24 bg-[#faf7fd]">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="text-center max-w-2xl mx-auto reveal">
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">In practice</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                            What a purchase actually looks like
                        </h2>
                    </div>
                    <div className="mt-14 space-y-10">
                        {SCENARIOS.map((sc, i) => (
                            <div
                                key={sc.tag}
                                className="reveal grid md:grid-cols-2 gap-6 items-center"
                                style={{ '--reveal-delay': `${(i % 2) * 90}ms` }}
                            >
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
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">
                            Put purchasing on rails
                        </h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">
                            Purchases &amp; suppliers ship with every plan — alongside inventory,
                            POS, loyalty, accounting and the rest of the platform.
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
