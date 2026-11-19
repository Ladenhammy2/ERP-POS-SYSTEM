import React from 'react';
import {
    UserPlus, Store, ShoppingCart, TrendingUp, ArrowRight,
} from 'lucide-react';

const STEPS = [
    {
        icon: UserPlus,
        title: 'Create your workspace',
        body: 'Register your company in minutes — the free trial needs an email, not a credit card.',
    },
    {
        icon: Store,
        title: 'Set up your business',
        body: 'Add branches and registers, import products and opening stock, set currency and taxes.',
    },
    {
        icon: ShoppingCart,
        title: 'Start selling',
        body: 'Open the POS terminal on any device — scanning, promos and loyalty work online and offline.',
    },
    {
        icon: TrendingUp,
        title: 'Grow with insight',
        body: 'Live reports and the AI assistant turn today\u2019s sales into tomorrow\u2019s decisions.',
    },
];

export default function GetStarted({ onRegister }) {
    return (
        <section id="get-started" className="relative py-14 sm:py-20 lg:py-28 overflow-hidden bg-white">
            {/* pastel washes */}
            <div className="pointer-events-none absolute -top-40 -left-40 w-[32rem] h-[32rem] rounded-full bg-[#e6faf7] blur-3xl opacity-60" />
            <div className="pointer-events-none absolute -bottom-40 -right-40 w-[32rem] h-[32rem] rounded-full bg-[#eef2ff] blur-3xl opacity-60" />

            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="text-center max-w-2xl mx-auto reveal">
                    <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                        How it works
                    </span>
                    <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                        From sign-up to first sale in four steps
                    </h2>
                    <p className="mt-5 text-slate-500">
                        No consultants, no week-long installs — register, set up
                        and start running your business the same day.
                    </p>
                </div>

                <div className="mt-12 sm:mt-16 grid sm:grid-cols-2 lg:grid-cols-4 gap-x-10 gap-y-10">
                    {STEPS.map((s, i) => (
                        <div
                            key={s.title}
                            className="reveal"
                            style={{ '--reveal-delay': `${i * 90}ms` }}
                        >
                            <span className="text-[11px] font-bold tracking-[0.2em] text-slate-300">
                                STEP 0{i + 1}
                            </span>
                            <span className="mt-3 flex items-center gap-2.5 text-[#00b4a0]">
                                <s.icon size={18} />
                                <h3 className="text-base font-bold text-slate-900">{s.title}</h3>
                            </span>
                            <p className="mt-2.5 text-sm text-slate-500 leading-relaxed">{s.body}</p>
                        </div>
                    ))}
                </div>

                <div className="mt-12 text-center reveal">
                    <button
                        onClick={onRegister}
                        className="w-full sm:w-auto inline-flex items-center justify-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-lg hover:opacity-90 transition"
                        style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                    >
                        Start your free trial
                        <ArrowRight size={16} />
                    </button>
                    <p className="mt-3 text-xs text-slate-400">
                        No credit card required &middot; Set up in an afternoon
                    </p>
                </div>
            </div>
        </section>
    );
}
