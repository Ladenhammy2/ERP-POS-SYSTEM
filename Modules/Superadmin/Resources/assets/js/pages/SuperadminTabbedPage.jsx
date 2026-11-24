import React, { useState, useEffect, useMemo } from 'react';
import {
    Shield, LayoutDashboard, Building2, CreditCard, Package,
    Ticket, Handshake, Megaphone, Receipt, Settings,
} from 'lucide-react';
import DashboardTab from './DashboardTab';
import BusinessesTab from './BusinessesTab';
import SubscriptionsTab from './SubscriptionsTab';
import PaymentsTab from './PaymentsTab';
import PackagesTab from './PackagesTab';
import CouponsTab from './CouponsTab';
import AffiliatesTab from './AffiliatesTab';
import CommunicatorTab from './CommunicatorTab';
import SettingsTab from './SettingsTab';
import { useT } from '@shared';

/**
 * Platform-owner console — rendered only for is_superadmin users (the
 * backend `superadmin` middleware enforces the same gate).
 */
export default function SuperadminTabbedPage({ permissions = [], user = null }) {
    const t = useT();
    const TABS = [
        { key: 'dashboard', label: t('Dashboard'), icon: LayoutDashboard },
        { key: 'businesses', label: t('Businesses'), icon: Building2 },
        { key: 'subscriptions', label: t('Subscriptions'), icon: Receipt },
        { key: 'payments', label: t('Payments'), icon: CreditCard },
        { key: 'packages', label: t('Packages'), icon: Package },
        { key: 'coupons', label: t('Coupons'), icon: Ticket },
        { key: 'affiliates', label: t('Affiliates'), icon: Handshake },
        { key: 'communicator', label: t('Communicator'), icon: Megaphone },
        { key: 'settings', label: t('Settings'), icon: Settings },
    ];
    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('superadmin_active_tab');
            if (saved && TABS.some((t) => t.key === saved)) return saved;
        } catch (e) {}
        return 'dashboard';
    });

    useEffect(() => {
        try { localStorage.setItem('superadmin_active_tab', activeTab); } catch (e) {}
    }, [activeTab]);

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                    <Shield className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Superadmin')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Platform management — businesses, subscriptions, packages and billing.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {TABS.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {tab.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'dashboard' && <DashboardTab />}
            {activeTab === 'businesses' && <BusinessesTab />}
            {activeTab === 'subscriptions' && <SubscriptionsTab />}
            {activeTab === 'payments' && <PaymentsTab />}
            {activeTab === 'packages' && <PackagesTab />}
            {activeTab === 'coupons' && <CouponsTab />}
            {activeTab === 'affiliates' && <AffiliatesTab />}
            {activeTab === 'communicator' && <CommunicatorTab />}
            {activeTab === 'settings' && <SettingsTab />}
        </div>
    );
}
