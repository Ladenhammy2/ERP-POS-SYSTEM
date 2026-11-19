import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Check } from 'lucide-react';

const limit = (v, unit) => (v ? `${v} ${unit}` : `Unlimited ${unit}`);

export default function Pricing({ onRegister }) {
    const [state, setState] = useState({ loading: true, packages: [], modules: [], currency: 'USD', error: false });

    useEffect(() => {
        axios.get('superadmin/api/packages/public')
            .then((res) => setState({
                loading: false,
                packages: res.data?.data || [],
                modules: res.data?.modules || [],
                currency: res.data?.billing_currency || 'USD',
                error: false,
            }))
            .catch(() => setState((s) => ({ ...s, loading: false, error: true })));
    }, []);

    const fmt = (price) => {
        try {
            return new Intl.NumberFormat(undefined, {
                style: 'currency', currency: state.currency, maximumFractionDigits: 2,
            }).format(price ?? 0);
        } catch {
            return `${state.currency} ${price ?? 0}`;
        }
    };

    return (
        <section id="pricing" className="relative py-14 sm:py-20 lg:py-28 bg-[#faf7fd]">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="text-center max-w-2xl mx-auto reveal">
                    <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                        Pricing
                    </span>
                    <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                        Simple plans that scale with you
                    </h2>
                    <p className="mt-5 text-slate-500">
                        Every plan includes the full platform — pick the size that fits your business.
                    </p>
                </div>

                {state.loading && (
                    <div className="mt-14 grid md:grid-cols-2 lg:grid-cols-3 gap-10 max-w-5xl mx-auto">
                        {[0, 1, 2].map((i) => (
                            <div key={i} className="space-y-3 animate-pulse">
                                <div className="h-5 w-28 rounded bg-slate-100" />
                                <div className="h-10 w-40 rounded bg-slate-100" />
                                <div className="h-3 w-full rounded bg-slate-100" />
                                <div className="h-3 w-full rounded bg-slate-100" />
                                <div className="h-3 w-2/3 rounded bg-slate-100" />
                            </div>
                        ))}
                    </div>
                )}

                {!state.loading && state.error && (
                    <p className="mt-14 text-center text-sm text-slate-400">
                        Plans could not be loaded right now — please try again shortly.
                    </p>
                )}

                {!state.loading && !state.error && state.packages.length === 0 && (
                    <p className="mt-14 text-center text-sm text-slate-400">
                        Plans are being finalised — contact us for early access.
                    </p>
                )}

                {!state.loading && !state.error && state.packages.length > 0 && (
                    <div className={`mt-10 sm:mt-14 grid gap-x-10 gap-y-10 max-w-5xl mx-auto ${
                        state.packages.length === 1 ? 'md:grid-cols-1 max-w-md'
                            : state.packages.length === 2 ? 'md:grid-cols-2'
                            : 'md:grid-cols-2 lg:grid-cols-3'
                    }`}>
                        {state.packages.map((pkg, i) => {
                            const featured = state.packages.length > 2 && i === 1;
                            // null enabled_modules = the full catalog; a set
                            // allowlist resolves to just its titles (stale or
                            // disabled names drop out via the catalog lookup).
                            const moduleTitles = state.modules
                                .filter((m) => !Array.isArray(pkg.enabled_modules) || pkg.enabled_modules.includes(m.name))
                                .map((m) => m.title);
                            return (
                                <div
                                    key={pkg.id}
                                    className={`reveal flex flex-col pt-8 ${
                                        featured ? 'border-t-2 border-[#14b8cf]' : 'border-t border-slate-200/80 sm:border-0'
                                    }`}
                                    style={{ '--reveal-delay': `${i * 90}ms` }}
                                >
                                    {featured && (
                                        <span
                                            className="-mt-8 mb-4 inline-flex w-fit text-[11px] font-bold text-white px-3.5 py-1 rounded-full"
                                            style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                                        >
                                            Most popular
                                        </span>
                                    )}
                                    <h3 className="text-lg font-bold text-slate-900">{pkg.name}</h3>
                                    {pkg.description && (
                                        <p className="mt-2 text-sm text-slate-500 leading-relaxed">{pkg.description}</p>
                                    )}
                                    <div className="mt-6 flex items-baseline gap-1.5">
                                        <span className="text-4xl font-extrabold text-slate-900">{fmt(pkg.price)}</span>
                                        <span className="text-sm text-slate-400">/ {pkg.interval}</span>
                                    </div>
                                    {pkg.trial_days > 0 && (
                                        <span className="mt-3 inline-flex w-fit text-[11px] font-bold text-[#00b4a0]">
                                            {pkg.trial_days}-day free trial
                                        </span>
                                    )}
                                    <div className="mt-7 flex-1">
                                        <ul className="space-y-3 text-sm text-slate-600">
                                            {[limit(pkg.branch_limit, 'branches'),
                                              limit(pkg.user_limit, 'users'),
                                              limit(pkg.product_limit, 'products'),
                                              limit(pkg.invoice_limit, 'invoices / month'),
                                            ].map((f) => (
                                                <li key={f} className="flex items-center gap-2.5">
                                                    <Check size={16} className="text-[#00b4a0] shrink-0" />
                                                    {f}
                                                </li>
                                            ))}
                                        </ul>
                                        <p className="mt-6 text-[11px] font-bold uppercase tracking-wide text-slate-400">
                                            {Array.isArray(pkg.enabled_modules)
                                                ? `${moduleTitles.length} modules included`
                                                : `All ${moduleTitles.length} modules included`}
                                        </p>
                                        <p className="mt-2.5 text-[12px] text-slate-500 leading-relaxed">
                                            {moduleTitles.join(' · ')}
                                        </p>
                                    </div>
                                    <button
                                        onClick={onRegister}
                                        className={`mt-8 font-semibold rounded-full transition ${
                                            featured
                                                ? 'w-full text-white py-3 shadow-lg hover:opacity-90'
                                                : 'w-full sm:w-auto sm:self-start py-3 sm:py-0 border-2 border-[#14b8cf]/40 sm:border-0 text-[#0795ad] text-center sm:text-left hover:underline'
                                        }`}
                                        style={featured ? { background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' } : undefined}
                                    >
                                        Start Free Trial →
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>
        </section>
    );
}
