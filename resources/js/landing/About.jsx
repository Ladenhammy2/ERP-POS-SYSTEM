import React from 'react';
import { WifiOff, Building2, PackageCheck } from 'lucide-react';
import aboutPos from './about-pos.jpg';

const POINTS = [
    {
        icon: WifiOff,
        title: 'Offline-first by design',
        body: 'The terminal keeps ringing sales with no connection — synced, idempotent and audit-safe.',
    },
    {
        icon: Building2,
        title: 'Multi-branch & multi-company',
        body: 'One login runs every shop you own. Each user sees exactly the branches you assign.',
    },
    {
        icon: PackageCheck,
        title: 'Expiry-aware inventory',
        body: 'FEFO picking and short-expiry warnings stop expired stock ever reaching the counter.',
    },
];

export default function About() {
    return (
        <section id="about" className="relative py-14 sm:py-20 lg:py-28 overflow-hidden">
            <div className="pointer-events-none absolute top-20 -left-40 w-[30rem] h-[30rem] rounded-full bg-[#eef3ff] blur-3xl opacity-70" />
            <div className="pointer-events-none absolute -bottom-24 -right-40 w-[28rem] h-[28rem] rounded-full bg-[#fdeef7] blur-3xl opacity-60" />

            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid lg:grid-cols-2 gap-10 sm:gap-16 lg:gap-20 items-center lg:items-stretch">
                {/* visual */}
                <div className="reveal order-2 lg:order-1">
                    <img
                        src={aboutPos}
                        alt="Cashier serving a customer at a boutique POS counter"
                        className="w-full rounded-3xl lg:h-full lg:object-cover"
                        loading="lazy"
                    />
                </div>

                {/* copy */}
                <div className="reveal order-1 lg:order-2 lg:self-center">
                    <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                        <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                        About Sehacore
                    </span>
                    <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight leading-tight">
                        Built for real shops, not just demos
                    </h2>
                    <p className="mt-5 text-slate-500 leading-relaxed">
                        Sehacore is a complete business platform — point of sale, inventory, purchasing,
                        customer credit, HR and accounting — engineered for businesses where the internet
                        drops, stock expires and every shilling counts.
                    </p>

                    <div className="mt-9 space-y-5">
                        {POINTS.map((pt) => (
                            <div key={pt.title} className="flex gap-4">
                                <pt.icon size={18} className="mt-0.5 shrink-0 text-[#00b4a0]" />
                                <div>
                                    <p className="font-bold text-slate-900">{pt.title}</p>
                                    <p className="mt-1 text-sm text-slate-500 leading-relaxed">{pt.body}</p>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </section>
    );
}
