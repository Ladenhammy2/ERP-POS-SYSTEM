import React from 'react';
import { WifiOff, Building2, PackageCheck } from 'lucide-react';
import aboutPos from './about-pos.jpg';

const POINTS = [
    {
        icon: WifiOff,
        tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Offline-first by design',
        body: 'The terminal keeps ringing sales with no connection — synced, idempotent and audit-safe.',
    },
    {
        icon: Building2,
        tint: 'bg-[#eef0ff] text-[#6a5cff]',
        title: 'Multi-branch & multi-company',
        body: 'One login runs every shop you own. Each user sees exactly the branches you assign.',
    },
    {
        icon: PackageCheck,
        tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Expiry-aware inventory',
        body: 'FEFO picking and short-expiry warnings stop expired stock ever reaching the counter.',
    },
];

export default function About() {
    return (
        <section id="about" className="relative py-20 lg:py-28 overflow-hidden">
            <div className="pointer-events-none absolute top-20 -left-40 w-[30rem] h-[30rem] rounded-full bg-[#eef3ff] blur-3xl opacity-70" />
            <div className="pointer-events-none absolute -bottom-24 -right-40 w-[28rem] h-[28rem] rounded-full bg-[#fdeef7] blur-3xl opacity-60" />

            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid lg:grid-cols-2 gap-16 lg:gap-20 items-center lg:items-stretch">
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

                    <div className="mt-9 space-y-1.5">
                        {POINTS.map((pt) => (
                            <div key={pt.title} className="group flex gap-5 rounded-2xl px-4 py-4 -mx-4 transition-colors duration-300 hover:bg-[#faf7fd]">
                                <span className={`shrink-0 inline-flex w-11 h-11 rounded-xl items-center justify-center transition-transform duration-300 group-hover:scale-110 ${pt.tint}`}>
                                    <pt.icon size={20} />
                                </span>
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
