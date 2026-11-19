import React from 'react';
import {
    ArrowLeft, ArrowRight, Barcode, CheckCircle2,
    ShieldCheck, Lock, XCircle, MinusCircle,
    Eye, ClipboardList, Store, Printer,
    Tag, Truck, Ruler, Grid3x3, AlertTriangle,
    ScanBarcode, PackagePlus,
} from 'lucide-react';
import LandingFooter from '../LandingFooter';

const CAPABILITIES = [
    {
        icon: Printer, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Labels straight from the shelf list',
        body: 'Search by name, SKU or barcode, set quantities per product — a whole aisle\u2019s stickers queue up in one job.',
    },
    {
        icon: Truck, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Print from what you just received',
        body: 'Pick a purchase order or a GRN — its items land in the label queue with quantities attached. Receive, label, shelve: one motion.',
    },
    {
        icon: Tag, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'The label says what matters',
        body: 'Product name, price, your business name — plus packing and expiry dates per item, so a sticker can carry freshness, not just identity.',
    },
    {
        icon: Ruler, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Layouts matched to your printer',
        body: 'Sticker width and height, paper size, margins, row and column spacing, stickers per row — save presets instead of re-measuring every time.',
    },
    {
        icon: Grid3x3, tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Sheets or rolls, both shapes',
        body: 'Continuous-roll presets for dedicated label printers, sheet presets for a regular office printer — one default, switchable per job.',
    },
    {
        icon: Barcode, tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Four symbologies, automatic fallback',
        body: 'CODE128, EAN-13, UPC-A and Code 39 — a value a symbology can\u2019t encode (like letters in EAN-13) falls back to Code 128 instead of printing a broken strip.',
    },
    {
        icon: PackagePlus, tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Quantities per line, not reprints',
        body: 'Need 40 stickers for a box of 40 units? Set the quantity once — the run prints the right count per product.',
    },
    {
        icon: ClipboardList, tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Presets per company, a default per shop',
        body: 'Layouts belong to your company — mark one default and it pre-selects itself, while other presets stay one dropdown away.',
    },
];

const HOW_STEPS = [
    { n: '01', title: 'Save a layout once', body: 'Measure the sticker paper — dimensions, margins, gaps, per-row count — store it as a preset with a barcode type.' },
    { n: '02', title: 'Queue what needs stickers', body: 'Search products, or pull a whole PO/GRN — items land in the print queue with per-line quantities and dates.' },
    { n: '03', title: 'Pick the fields', body: 'Name, price, business name, packing and expiry dates toggle per job — a shelf label and a freshness label from the same queue.' },
    { n: '04', title: 'Print to any printer', body: 'Barcodes render as crisp vector SVG — the browser\u2019s print dialog handles the thermal roll or the office sheet alike.' },
];

const TRUST = [
    { icon: ShieldCheck, title: 'Real barcodes, not pictures', body: 'Labels render as SVG vectors through a barcode engine — they scan at the till, not just look the part.' },
    { icon: AlertTriangle, title: 'Wrong symbology can\u2019t print broken', body: 'A value that violates the chosen format degrades to Code 128 — and if nothing encodes it, you get text, not a fake bar pattern.' },
    { icon: Lock, title: 'Presets are yours, permissions gate the rest', body: 'Layouts scope to your company; viewing presets and editing them are separate permissions like everywhere else.' },
    { icon: Eye, title: 'Print what you received, not what you meant', body: 'GRN/PO sourcing pulls the real received lines — the label run mirrors the delivery note, not memory.' },
    { icon: Store, title: 'Shelf price comes from the product', body: 'The label prints the product\u2019s live price and your business name — same data the till charges.' },
    { icon: ClipboardList, title: 'Dates travel with the batch', body: 'Packing and expiry on received goods flow onto their stickers — freshness is printed at intake, not penciled later.' },
];

const CAN = [
    'Print labels for any product — search by name, SKU or scan',
    'Queue items straight from purchase orders and GRNs',
    'Carry name, price, business, packing and expiry dates per label',
    'Fit your hardware — sheets or continuous rolls, with saved presets',
    'Encode in CODE128, EAN-13, UPC-A or Code 39 with safe fallback',
    'Print N stickers per line in a single run',
];

const CANT = [
    'Print a barcode a scanner can\u2019t read — invalid input degrades honestly',
    'Forget your printer geometry — presets remember the measurements',
    'Pull label lines from memory — PO/GRN sourcing uses the real receipt',
    'Show another company\u2019s presets — they\u2019re company-scoped',
    'Charge a different price than the sticker — it\u2019s the same product record',
    'Make a manager of presets out of a viewer — permissions stay separate',
];

/* ----------------------------- mocks ----------------------------- */

function LabelMock() {
    return (
        <div className="rounded-3xl bg-[#faf7fd] border border-slate-100 shadow-xl p-5 space-y-4">
            <div className="flex items-center justify-between pb-1">
                <div>
                    <p className="text-sm font-bold text-slate-900">Print queue — 3 products</p>
                    <p className="text-[11px] text-slate-400">Preset: Shelf tag 38×25 · roll · CODE128</p>
                </div>
                <span className="text-[10px] font-bold text-[#0795ad] bg-[#e6faf7] px-2.5 py-1 rounded-full">64 stickers</span>
            </div>
            <div className="grid grid-cols-3 gap-2.5">
                {[
                    ['Amoxil 250mg', '$12.00', 'EXP 09/27'],
                    ['Vit C 1000mg', '$3.93', 'PKD 03/26'],
                    ['Paracetamol', '$6.50', 'EXP 11/27'],
                ].map(([n, p, d]) => (
                    <div key={n} className="bg-white rounded-xl border border-slate-200 p-2.5 text-center">
                        <p className="text-[10px] font-bold text-slate-800 leading-tight truncate">{n}</p>
                        <div className="my-1.5 h-7 flex items-center justify-center gap-px">
                            {[3,1,2,1,3,1,1,2,3,1,2,1].map((w, i) => (
                                <span key={i} className="bg-slate-800 inline-block h-full" style={{ width: `${w}px` }} />
                            ))}
                        </div>
                        <p className="text-[9px] font-mono text-slate-500">SKU-00{i === undefined ? '' : ''}4821</p>
                        <p className="text-[10px] font-extrabold text-slate-800 mt-0.5">{p} <span className="font-normal text-slate-400 text-[8px]">{d}</span></p>
                    </div>
                ))}
            </div>
            <div className="rounded-xl bg-white border border-slate-100 px-3.5 py-2.5 flex items-center justify-between text-[11px]">
                <span className="text-slate-500 flex items-center gap-1.5"><ScanBarcode size={12} className="text-[#00b4a0]" /> Scans at the till — vector, not a picture</span>
                <b className="text-slate-700">ready to print</b>
            </div>
        </div>
    );
}

function GrnMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Truck size={16} className="text-[#0795ad]" /> Label the delivery, not the memory
            </p>
            <div className="rounded-xl bg-[#faf7fd] px-3.5 py-3 space-y-2 text-[12px]">
                <p className="font-semibold text-slate-700">GRN-2026-0077 → label queue</p>
                {[
                    ['Amoxicillin 250mg × 100', 'qty 40 · EXP 09/2027'],
                    ['Ibuprofen 400mg × 50', 'qty 25 · EXP 06/2028'],
                    ['Cough syrup 100ml', 'qty 12 · EXP 01/2027'],
                ].map(([n, d]) => (
                    <div key={n} className="flex items-center justify-between">
                        <span className="text-slate-600 truncate">{n}</span>
                        <span className="text-[10px] text-slate-400 shrink-0 ml-2">{d}</span>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Received lines land in the queue with real quantities and batch dates — the stickers match the box, not someone\u2019s recall of it.</p>
        </div>
    );
}

function PresetMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Ruler size={16} className="text-[#0795ad]" /> Preset — Shelf tag 38×25
            </p>
            <div className="grid grid-cols-2 gap-2.5 text-[12px]">
                {[
                    ['Sticker', '38 × 25 mm'],
                    ['Paper', 'continuous roll'],
                    ['Margins', 'top 2 · left 3 mm'],
                    ['Per row', '3 stickers'],
                    ['Gap', 'row 2 · col 2 mm'],
                    ['Barcode', 'CODE128'],
                ].map(([k, v]) => (
                    <div key={k} className="rounded-xl bg-[#faf7fd] px-3 py-2">
                        <p className="text-[10px] text-slate-400">{k}</p>
                        <p className="font-bold text-slate-700">{v}</p>
                    </div>
                ))}
            </div>
            <p className="text-[11px] text-slate-400">Measured once, saved forever — next time the job just picks the preset.</p>
        </div>
    );
}

function FallbackMock() {
    return (
        <div className="rounded-3xl bg-white border border-slate-100 shadow-sm p-6 space-y-4">
            <p className="text-sm font-bold text-slate-900 flex items-center gap-2">
                <Barcode size={16} className="text-[#0795ad]" /> When the symbology says no
            </p>
            <div className="space-y-2 text-[12px]">
                <div className="rounded-xl bg-[#faf7fd] px-3.5 py-2.5">
                    <p className="font-semibold text-slate-700">SKU "VIT-C-1000" on EAN-13</p>
                    <p className="text-[10px] text-slate-400">EAN-13 encodes digits only — the letters would produce a broken strip</p>
                </div>
                <div className="flex items-center gap-2 text-[11px] font-semibold text-slate-600 px-1">
                    <span className="text-rose-400">EAN-13 ✕</span>
                    <ArrowRight size={12} className="text-slate-300" />
                    <span className="text-[#00b4a0]">CODE128 ✓ prints cleanly</span>
                </div>
            </div>
            <p className="text-[11px] text-slate-400">The fallback is automatic — a label either scans or prints text. It never prints something that only looks like a barcode.</p>
        </div>
    );
}

const SCENARIOS = [
    {
        tag: 'Intake',
        title: 'Receive, label, shelve — one motion',
        body: 'Pull the PO or GRN into the print queue and the received items bring their quantities and batch dates with them.',
        mock: <GrnMock />,
    },
    {
        tag: 'Layout',
        title: 'The printer\u2019s geometry, memorized',
        body: 'Sticker size, paper, margins, spacing, per-row count and symbology save as named presets — sheets and rolls both covered.',
        mock: <PresetMock />,
    },
    {
        tag: 'Honesty',
        title: 'A label either scans or says so',
        body: 'Values a symbology can\u2019t encode fall back to Code 128; unencodable ones render text — never a decorative fake.',
        mock: <FallbackMock />,
    },
];

/* ----------------------------- page ----------------------------- */

export default function LabelsFeature({ onBack, onRegister, onLogin }) {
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
                        <Barcode size={18} className="text-[#4be0cb]" /> Barcode &amp; Labels
                    </span>
                    <button onClick={onRegister} className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                        Start Free
                    </button>
                </div>
                <div className="relative max-w-3xl mx-auto px-4 sm:px-6 text-center pt-14 pb-28 sm:pt-20 sm:pb-36">
                    <span className="reveal text-[13px] font-bold tracking-[0.3em] uppercase text-[#4be0cb]">
                        Barcode &amp; Label Printing
                    </span>
                    <h1 className="reveal mt-5 text-4xl sm:text-5xl lg:text-6xl font-extrabold text-white tracking-tight leading-[1.06]">
                        Stickers that<br />actually scan.
                    </h1>
                    <p className="reveal mt-6 text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl mx-auto">
                        Print labels from the product list or straight off a
                        delivery — name, price, business and expiry on every
                        sticker, in your printer\u2019s exact geometry.
                    </p>
                    <div className="reveal mt-9 flex flex-wrap justify-center gap-4">
                        <button onClick={onRegister} className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                            Start your free trial <ArrowRight size={16} />
                        </button>
                        <button onClick={() => scrollTo('labels-flow')} className="text-sm font-semibold text-white/90 border-2 border-white/25 px-8 py-3.5 rounded-full hover:bg-white/10 transition">
                            See how it works
                        </button>
                    </div>
                    <p className="reveal mt-7 text-xs text-white/40 flex items-center justify-center gap-1.5">
                        <ShieldCheck size={13} /> Sheets or rolls &middot; 4 symbologies &middot; print from PO/GRN receipts
                    </p>
                </div>
            </section>

            {/* intro cards */}
            <section className="relative -mt-12 sm:-mt-16 z-10 px-4 sm:px-6 lg:px-8">
                <div className="max-w-6xl mx-auto grid lg:grid-cols-5 gap-6 items-start">
                    <div className="reveal lg:col-span-3"><LabelMock /></div>
                    <div className="reveal lg:col-span-2 bg-white rounded-3xl border border-slate-100 shadow-xl p-8" style={{ '--reveal-delay': '120ms' }}>
                        <span className="text-[12px] font-bold tracking-[0.2em] uppercase text-[#00b4a0]">Core focus</span>
                        <h2 className="mt-3 text-xl font-extrabold text-slate-900 tracking-tight">From product to sticker, honestly</h2>
                        <ul className="mt-6 space-y-4">
                            {[
                                'Queue labels from products — or whole POs and GRNs',
                                'Name, price, business, packing and expiry on the sticker',
                                'Saved presets for roll and sheet printers alike',
                                'Real SVG barcodes — symbology fallback, never a broken strip',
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">Small sticker, real engineering</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Everything a shelf label needs</h2>
                        <p className="mt-5 text-slate-500">The label is where your data meets the physical shelf — so it pulls from the same records the till charges from.</p>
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
            <section id="labels-flow" className="py-16 lg:py-24">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="reveal lg:flex lg:items-end lg:justify-between lg:gap-12">
                        <div className="max-w-xl">
                            <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                                <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" /> Preset → queue → print
                            </span>
                            <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">Measure once, print forever</h2>
                        </div>
                        <p className="mt-4 lg:mt-0 max-w-sm text-slate-500 lg:pb-1.5">The fiddly part — printer geometry — happens once. After that it's pick, quantity, print.</p>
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
                        <span className="text-[13px] font-semibold tracking-wide text-[#8ef0e2] uppercase">Under the ink</span>
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">A barcode is a promise to the scanner</h2>
                        <p className="mt-5 text-slate-300">Labels that don't scan are worse than no label — so this module treats encoding, sourcing and pricing as integrity problems.</p>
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
                        <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">From delivery dock to shelf edge</h2>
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
                        <span className="relative inline-flex w-14 h-14 rounded-2xl bg-white/15 ring-1 ring-white/20 items-center justify-center"><Printer size={24} /></span>
                        <h2 className="relative mt-6 text-3xl sm:text-4xl font-extrabold text-white tracking-tight">Label the whole shelf today</h2>
                        <p className="relative mt-4 max-w-xl mx-auto text-white/85">Label printing ships with every plan — plug in the printer you already own and start sticking.</p>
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
