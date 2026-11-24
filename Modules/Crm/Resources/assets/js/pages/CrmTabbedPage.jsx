import React, { useState, useEffect, useMemo } from 'react';
import { Handshake, LayoutDashboard, Users, CalendarClock, FileText, Megaphone, BarChart, Settings } from 'lucide-react';
import CrmDashboardPage from './CrmDashboardPage';
import ContactsPage from './ContactsPage';
import FollowupsPage from './FollowupsPage';
import ProposalsPage from './ProposalsPage';
import CampaignsPage from './CampaignsPage';
import CrmReportsPage from './CrmReportsPage';
import CrmSettingsPage from './CrmSettingsPage';
import { canImplied } from '../permissions';
import { useT } from '@shared';

export default function CrmTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'dashboard', label: t('Dashboard'), icon: LayoutDashboard, permission: 'crm.view' },
        { key: 'contacts', label: t('Leads & Customers'), icon: Users, permission: 'crm.view' },
        { key: 'followups', label: t('Follow-ups'), icon: CalendarClock, permission: 'crm.view' },
        { key: 'proposals', label: t('Proposals'), icon: FileText, permission: 'crm.view' },
        { key: 'campaigns', label: t('Campaigns'), icon: Megaphone, permission: 'crm.view' },
        { key: 'reports', label: t('Reports'), icon: BarChart, permission: 'crm.reports.view' },
        { key: 'settings', label: t('Settings'), icon: Settings, permission: 'crm.settings.manage' },
    ];
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || canImplied(permissions, tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('crm_active_tab');
            if (saved && visibleTabs.some((t) => t.key === saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'dashboard';
    });

    useEffect(() => {
        try { localStorage.setItem('crm_active_tab', activeTab); } catch (e) {}
    }, [activeTab]);

    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    const [viewingContactId, setViewingContactId] = useState(null);
    const openContact = (id) => { setViewingContactId(id); setActiveTab('contacts'); };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center">
                    <Handshake className="w-5 h-5 text-emerald-600 dark:text-emerald-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('CRM')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Leads, pipeline, follow-ups, proposals, campaigns and client portal.')}</p>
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
                                        ? 'border-emerald-600 text-emerald-600 dark:text-emerald-400'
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

            {activeTab === 'dashboard' && <CrmDashboardPage permissions={permissions} onOpenContact={openContact} />}
            {activeTab === 'contacts' && <ContactsPage permissions={permissions} focusContactId={viewingContactId} onClearFocus={() => setViewingContactId(null)} />}
            {activeTab === 'followups' && <FollowupsPage permissions={permissions} />}
            {activeTab === 'proposals' && <ProposalsPage permissions={permissions} />}
            {activeTab === 'campaigns' && <CampaignsPage permissions={permissions} />}
            {activeTab === 'reports' && <CrmReportsPage permissions={permissions} />}
            {activeTab === 'settings' && <CrmSettingsPage />}
        </div>
    );
}
