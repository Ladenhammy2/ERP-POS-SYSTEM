import React from 'react';
import {
    Barcode, Bell, Truck, Users, Calculator, Smartphone,
    Boxes, UserCheck, Wrench, Landmark, Trash2,
    Bot, Gift, WifiOff, Send, DatabaseBackup, Activity, ArrowRight,
} from 'lucide-react';

const FEATURES = [
    {
        icon: Bot,
        title: 'AI assistant',
        body: 'Ask about sales, stock, HR or settings in plain language — answers respect each user\u2019s permissions.',
        feature: 'assistant',
        featureLabel: 'Explore the assistant',
    },
    {
        icon: Barcode,
        title: 'Barcode & label printing',
        body: 'Scan at the counter, print price labels per product or batch — weighted-average or FIFO costing.',
        feature: 'labels',
        featureLabel: 'Explore labels',
    },
    {
        icon: Boxes,
        title: 'Inventory & stock tracking',
        body: 'Live quantities per branch — batches, transfers, opening stock and adjustments, all audit-trailed.',
        feature: 'inventory',
        featureLabel: 'Explore inventory',
    },
    {
        icon: Gift,
        title: 'Loyalty & promotions',
        body: 'Points, tiers, promo codes, BOGO and bundle deals — priced identically at the till, online or offline.',
        feature: 'loyalty',
        featureLabel: 'Explore loyalty',
    },
    {
        icon: Bell,
        title: 'Expiry & reorder alerts',
        body: 'Short-expiry warnings at checkout, reorder alerts per branch, and FEFO batch drawdown built in.',
        feature: 'expiry',
        featureLabel: 'Explore alerts',
    },
    {
        icon: Truck,
        title: 'Purchases & suppliers',
        body: 'Purchase orders, receiving, supplier ledgers and returns — tied straight into stock and accounting.',
        feature: 'purchases',
        featureLabel: 'Explore purchasing',
    },
    {
        icon: UserCheck,
        title: 'CRM & customer tracking',
        body: 'Leads, pipeline, follow-ups, proposals and a client portal — every relationship in one place.',
        feature: 'crm',
        featureLabel: 'Explore CRM',
    },
    {
        icon: Send,
        title: 'Notification center',
        body: 'Email, SMS, WhatsApp and in-app alerts — per-company templates, queued dispatch and delivery logs.',
        feature: 'notifications',
        featureLabel: 'Explore notifications',
    },
    {
        icon: Wrench,
        title: 'Repairs & service jobs',
        body: 'Job-sheet intake, technician assignment and status tracking — with automated customer updates.',
        feature: 'repairs',
        featureLabel: 'Explore repairs',
    },
    {
        icon: Landmark,
        title: 'Assets management',
        body: 'A fixed-asset register with allocations, revocations and maintenance tracking across branches.',
        feature: 'assets',
        featureLabel: 'Explore assets',
    },
    {
        icon: Users,
        title: 'HRM & payroll',
        body: 'Employees, attendance, leaves and payroll — staff management lives beside your sales data.',
        feature: 'hrm',
        featureLabel: 'Explore HRM',
    },
    {
        icon: Calculator,
        title: 'Accounting & reconciliation',
        body: 'Every sale and purchase posts to the ledger — journals, trial balance and account reconciliation.',
        feature: 'accounting',
        featureLabel: 'Explore accounting',
    },
    {
        icon: WifiOff,
        title: 'Offline-first POS',
        body: 'Keep selling through outages — sales queue on the device and sync back with full server revalidation.',
        feature: 'offline-pos',
        featureLabel: 'Explore offline POS',
    },
    {
        icon: Smartphone,
        title: 'Web, PWA & Android app',
        body: 'Install as an app on any device — the same workspace on the counter, in the warehouse or on the road.',
        feature: 'platform',
        featureLabel: 'Explore platforms',
    },
    {
        icon: Trash2,
        title: 'Recycle bin',
        body: 'Deleted sales, purchases and documents restore in one click — mistakes are never permanent.',
        feature: 'recycle-bin',
        featureLabel: 'Explore the bin',
    },
    {
        icon: DatabaseBackup,
        title: 'Scheduled backups',
        body: 'Automated database snapshots with retention policies and one-click downloads when you need them.',
        feature: 'backups',
        featureLabel: 'Explore backups',
    },
    {
        icon: Activity,
        title: 'System monitor',
        body: 'A live operations dashboard — online users, register status, server metrics and security alerts.',
        feature: 'monitor',
        featureLabel: 'Explore the monitor',
    },
];

export default function FeatureGrid({ onFeature }) {
    return (
        <section id="features" className="relative py-14 sm:py-20 lg:py-28 bg-[#faf7fd]">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div className="text-center max-w-2xl mx-auto reveal">
                    <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                        Available features
                    </span>
                    <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
                        One platform, every tool
                    </h2>
                    <p className="mt-5 text-slate-500">
                        Skip the patchwork of apps — Sehacore ships the tools your business already needs.
                    </p>
                </div>

                {/* mobile: full-width tappable rows · sm+: quiet text grid */}
                <div className="mt-10 sm:mt-14 grid sm:grid-cols-2 lg:grid-cols-3 sm:gap-x-10 sm:gap-y-10 border-t border-slate-200/80 sm:border-0">
                    {FEATURES.map((f, i) => (
                        <div
                            key={f.title}
                            className="reveal border-b border-slate-200/80 last:border-0 sm:border-0"
                            style={{ '--reveal-delay': `${(i % 3) * 90}ms` }}
                        >
                            <button
                                type="button"
                                onClick={() => f.feature && onFeature?.(f.feature)}
                                disabled={!f.feature}
                                className="w-full flex items-start gap-3.5 py-5 text-left sm:py-0 active:bg-slate-100/60 -mx-2 px-2 sm:mx-0 sm:px-0 rounded-xl sm:rounded-none transition-colors"
                            >
                                <f.icon size={19} className="mt-0.5 shrink-0 text-[#00b4a0] sm:hidden" />
                                <span className="flex-1 min-w-0 sm:block">
                                    <span className="flex items-center gap-2.5">
                                        <f.icon size={18} className="hidden sm:block shrink-0 text-[#00b4a0]" />
                                        <h3 className="flex-1 text-[15px] sm:text-base font-bold text-slate-900">{f.title}</h3>
                                        <ArrowRight size={15} className="sm:hidden shrink-0 text-slate-300" />
                                    </span>
                                    <span className="mt-1.5 block text-[13px] sm:text-sm text-slate-500 leading-relaxed">
                                        {f.body}
                                    </span>
                                    {f.feature && (
                                        <span className="hidden sm:inline-flex mt-3 items-center gap-1.5 text-[13px] font-semibold text-[#0795ad] hover:gap-2.5 transition-all">
                                            {f.featureLabel || 'Explore'} <ArrowRight size={14} />
                                        </span>
                                    )}
                                </span>
                            </button>
                        </div>
                    ))}
                </div>

                <p className="reveal mt-10 sm:mt-12 text-center text-[13px] sm:text-sm text-slate-400">
                    …and more inside — roles &amp; permissions, multi-currency, quotations,
                    proformas, deliveries and the employee portal. One login covers it all.
                </p>
            </div>
        </section>
    );
}
