import React, { useState, useEffect, useMemo } from 'react';
import { Bell, FileText, Settings, ScrollText } from 'lucide-react';
import TemplatesPage from './TemplatesPage';
import SettingsPage from './SettingsPage';
import LogsPage from './LogsPage';
import { canImplied } from '../permissions';
import { useT } from '@shared';

export default function NotificationsTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'templates', label: t('Templates'), icon: FileText, permission: 'notifications.center' },
        { key: 'settings', label: t('Settings'), icon: Settings, permission: 'notifications.center' },
        { key: 'logs', label: t('Delivery Logs'), icon: ScrollText, permission: 'notifications.logs' },
    ];
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || canImplied(permissions, tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('notifications_active_tab');
            const validKeys = visibleTabs.map((t) => t.key);
            if (saved && validKeys.includes(saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'templates';
    });

    useEffect(() => {
        try {
            localStorage.setItem('notifications_active_tab', activeTab);
        } catch (e) {}
    }, [activeTab]);

    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                    <Bell className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Notification Center')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Templates, gateway settings and delivery logs for automated messaging.')}</p>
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

            {activeTab === 'templates' && <TemplatesPage permissions={permissions} />}
            {activeTab === 'settings' && <SettingsPage permissions={permissions} />}
            {activeTab === 'logs' && <LogsPage permissions={permissions} />}
        </div>
    );
}
