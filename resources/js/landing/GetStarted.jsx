import React from 'react';
import {
    UserPlus, Store, ShoppingCart, TrendingUp, ArrowRight,
} from 'lucide-react';

const STEPS = [
    {
        icon: UserPlus,
        tint: 'bg-[#e6faf7] text-[#00b4a0]',
        title: 'Create your workspace',
        body: 'Register your company in minutes — the free trial needs an email, not a credit card.',
    },
    {
        icon: Store,
        tint: 'bg-[#fdeef7] text-[#d15ba3]',
        title: 'Set up your business',
        body: 'Add branches and registers, import products and opening stock, set currency and taxes.',
    },
    {
        icon: ShoppingCart,
        tint: 'bg-[#fff3e8] text-[#f08a3c]',
        title: 'Start selling',
        body: 'Open the POS terminal on any device — scanning, promos and loyalty work online and offline.',
    },
    {
        icon: TrendingUp,
        tint: 'bg-[#eef2ff] text-[#6366f1]',
        title: 'Grow with insight',
        body: 'Live reports and the AI assistant turn today\u2019s sales into tomorrow\u2019s decisions.',
    },
];

export default function GetStarted({ onRegister }) {
    return (
        <section id="get-started" className="relative py-20 lg:py-28 overflow-hidden bg-white">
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

                <div className="mt-16 relative">
                    {/* connector — visible in the gaps between cards on lg */}
                    <div
                        aria-hidden="true"
                        className="hidden lg:block absolute top-[3.9rem] left-[6%] right-[6%] border-t-2 border-dashed border-slate-200"
                    />
                    <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                        {STEPS.map((s, i) => (
                            <div
                                key={s.title}
                                className="reveal relative bg-white border border-slate-100 rounded-3xl p-7 text-center shadow-sm hover:shadow-xl hover:-translate-y-1 transition-all duration-300 overflow-hidden"
                                style={{ '--reveal-delay': `${i * 90}ms` }}
                            >
                                <span className="absolute -top-2 right-4 text-[4.5rem] font-extrabold text-slate-100 select-none leading-none">
                                    0{i + 1}
                                </span>
                                <span className={`relative inline-flex w-16 h-16 rounded-2xl items-center justify-center transition-transform duration-300 hover:scale-110 ${s.tint}`}>
                                    <s.icon size={26} />
                                </span>
                                <h3 className="relative mt-5 text-lg font-bold text-slate-900">{s.title}</h3>
                                <p className="relative mt-3 text-sm text-slate-500 leading-relaxed">{s.body}</p>
                            </div>
                        ))}
                    </div>
                </div>

                <div className="mt-12 text-center reveal">
                    <button
                        onClick={onRegister}
                        className="inline-flex items-center gap-2.5 text-sm font-semibold text-white px-8 py-3.5 rounded-full shadow-lg hover:opacity-90 transition"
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
