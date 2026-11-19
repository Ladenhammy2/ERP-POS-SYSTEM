import React from 'react';
import { Download, WifiOff, BarChart3, PackageCheck } from 'lucide-react';
import heroBg from './hero-bg.jpg';

const MINI_POINTS = [
    { icon: WifiOff, label: 'Sells with zero internet' },
    { icon: PackageCheck, label: 'Batch & expiry aware' },
    { icon: BarChart3, label: '24+ live reports' },
];

/**
 * Hero — full-bleed: the dashboard screenshot sits as a background
 * image anchored to the right edge, dissolving leftward through a
 * linear mask so the copy column stays clean. Confetti shapes keep
 * the "Posing"-style motion over it.
 */
export default function Hero({ onRegister }) {
    return (
        <section id="home" className="relative overflow-hidden">
            {/* Screenshot background — visible right, fading left */}
            <div className="absolute inset-0" aria-hidden="true">
                {/* mobile — centered crop dissolving downward into the copy */}
                <img
                    src={heroBg}
                    alt=""
                    loading="eager"
                    className="absolute inset-0 h-full w-full object-cover object-center sm:hidden"
                    style={{
                        WebkitMaskImage: 'linear-gradient(to bottom, black 45%, transparent 88%)',
                        maskImage: 'linear-gradient(to bottom, black 45%, transparent 88%)',
                    }}
                />
                {/* sm+ — right-anchored, fading left */}
                <img
                    src={heroBg}
                    alt=""
                    loading="eager"
                    className="absolute inset-0 hidden sm:block h-full w-full object-cover object-right-top"
                    style={{
                        WebkitMaskImage: 'linear-gradient(to left, black 50%, transparent 92%)',
                        maskImage: 'linear-gradient(to left, black 50%, transparent 92%)',
                    }}
                />
                {/* mobile wash — uniform, keeps text readable over the photo */}
                <div className="absolute inset-0 bg-white/60 sm:hidden" />
                {/* sm+ wash — white over the copy side, clear on the image edge */}
                <div className="absolute inset-0 hidden sm:block bg-gradient-to-r from-white via-white/85 to-white/60 lg:via-white/55 lg:to-white/5" />
                {/* melt into the next section */}
                <div className="absolute inset-x-0 bottom-0 h-24 bg-gradient-to-t from-white to-transparent" />
            </div>

            {/* pastel washes */}
            <div className="pointer-events-none absolute -top-40 -right-40 w-[42rem] h-[42rem] rounded-full bg-[#fdeef7] blur-3xl opacity-80" />
            <div className="pointer-events-none absolute top-64 -left-52 w-[36rem] h-[36rem] rounded-full bg-[#eef3ff] blur-3xl opacity-80" />

            {/* confetti shapes over the image */}
            <span className="float-slow pointer-events-none absolute top-16 right-[38%] w-5 h-5 border-[3px] border-[#f5a3c7] rounded-full hidden lg:block" />
            <span className="float-slow pointer-events-none absolute top-40 right-6 w-0 h-0 border-l-[11px] border-r-[11px] border-b-[18px] border-l-transparent border-r-transparent border-b-[#7dd3fc] hidden lg:block" style={{ animationDelay: '1.2s' }} />
            <span className="float-slow pointer-events-none absolute bottom-24 right-[46%] w-4 h-4 rotate-45 border-[3px] border-[#00b4a0] hidden lg:block" style={{ animationDelay: '0.6s' }} />

            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="flex items-center lg:min-h-[88vh] py-16 lg:py-24">
                    <div className="reveal max-w-2xl">
                        <span className="inline-flex items-center gap-2 text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                            <span className="w-8 h-[2px] bg-[#00b4a0] inline-block" />
                            All-in-one business suite
                        </span>
                        <h1 className="mt-5 text-4xl sm:text-5xl lg:text-[3.6rem] font-extrabold text-slate-900 leading-[1.1] tracking-tight">
                            Point of sale that keeps selling —{' '}
                            <span className="text-transparent bg-clip-text" style={{ backgroundImage: 'linear-gradient(90deg,#0795ad,#00b4a0)' }}>
                                even offline
                            </span>
                        </h1>
                        <p className="mt-6 text-base sm:text-lg text-slate-500 leading-relaxed max-w-xl">
                            Sehacore runs your whole shop from one platform: a POS terminal that works without internet,
                            batch &amp; expiry-aware inventory, credit ledgers, purchases, HR and 24+ live reports —
                            across every branch you own.
                        </p>
                        <div className="mt-9 flex flex-wrap items-center gap-4">
                            <button
                                onClick={onRegister}
                                className="text-white font-semibold px-8 py-3.5 rounded-full shadow-xl hover:opacity-90 transition"
                                style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                            >
                                Start Free Trial
                            </button>
                            <a
                                href="downloads/sehacore.apk"
                                className="inline-flex items-center gap-2 font-semibold px-8 py-3.5 rounded-full border-2 border-slate-200 bg-white/70 backdrop-blur-sm text-slate-700 hover:border-[#14b8cf] hover:text-[#0795ad] transition"
                            >
                                <Download size={17} />
                                Get the App
                            </a>
                        </div>
                        <p className="mt-5 text-sm text-slate-400">
                            Free trial on every plan · No card required · Android app included
                        </p>

                        <div className="mt-12 pt-8 border-t border-slate-200/70 flex flex-wrap gap-x-8 gap-y-4">
                            {MINI_POINTS.map((m) => (
                                <span key={m.label} className="inline-flex items-center gap-2.5 text-sm font-semibold text-slate-700">
                                    <span className="w-8 h-8 rounded-xl bg-white shadow-sm ring-1 ring-slate-900/5 text-[#00b4a0] flex items-center justify-center">
                                        <m.icon size={15} />
                                    </span>
                                    {m.label}
                                </span>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
