import React, { useState, useEffect, useMemo } from 'react';
import { Gift, LayoutDashboard, Tag, Ticket, Settings, Layers, Users, AlertTriangle } from 'lucide-react';
import OverviewTab from './tabs/OverviewTab';
import PromotionsTab from './tabs/PromotionsTab';
import PromoCodesTab from './tabs/PromoCodesTab';
import ProgramTab from './tabs/ProgramTab';
import TiersTab from './tabs/TiersTab';
import AccountsTab from './tabs/AccountsTab';
import AuditsTab from './tabs/AuditsTab';
import { canImplied } from '../permissions';
import { useT } from '@shared';

export default function LoyaltyPromotionsTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'overview', label: t('Overview'), icon: LayoutDashboard, permission: 'loyalty.view' },
        { key: 'promotions', label: t('Promotions'), icon: Tag, permission: 'loyalty.view' },
        { key: 'codes', label: t('Promo Codes'), icon: Ticket, permission: 'loyalty.view' },
        { key: 'program', label: t('Program'), icon: Settings, permission: 'loyalty.view' },
        { key: 'tiers', label: t('Tiers'), icon: Layers, permission: 'loyalty.view' },
        { key: 'accounts', label: t('Accounts'), icon: Users, permission: 'loyalty.view' },
        { key: 'audits', label: t('Sync Audits'), icon: AlertTriangle, permission: 'loyalty.view' },
    ];
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || canImplied(permissions, tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('loyalty_active_tab');
            if (saved && visibleTabs.some((t) => t.key === saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'overview';
    });

    useEffect(() => {
        try { localStorage.setItem('loyalty_active_tab', activeTab); } catch (e) {}
    }, [activeTab]);

    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    const canManage = canImplied(permissions, 'loyalty.manage');
    const canAdjust = canImplied(permissions, 'loyalty.adjust');

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-fuchsia-100 dark:bg-fuchsia-900/30 flex items-center justify-center">
                    <Gift className="w-5 h-5 text-fuchsia-600 dark:text-fuchsia-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Loyalty & Promotions')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Customer loyalty points, tiers, promotions, promo codes and offline sync audits.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-fuchsia-600 text-fuchsia-600 dark:text-fuchsia-400'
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

            <div>
                {activeTab === 'overview' && <OverviewTab />}
                {activeTab === 'promotions' && <PromotionsTab canManage={canManage} />}
                {activeTab === 'codes' && <PromoCodesTab canManage={canManage} />}
                {activeTab === 'program' && <ProgramTab canManage={canManage} />}
                {activeTab === 'tiers' && <TiersTab canManage={canManage} />}
                {activeTab === 'accounts' && <AccountsTab canManage={canManage} canAdjust={canAdjust} />}
                {activeTab === 'audits' && <AuditsTab canManage={canManage} />}
            </div>
        </div>
    );
}
