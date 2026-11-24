import React, { useState, useEffect, useMemo } from 'react';
import { Package, UserCheck, Undo2, Wrench, Tags, Settings } from 'lucide-react';
import { useT } from '@shared';
import AssetsPage from './AssetsPage';
import AllocationsPage from './AllocationsPage';
import RevokedPage from './RevokedPage';
import MaintenancePage from './MaintenancePage';
import CategoriesPage from './CategoriesPage';
import AssetSettingsPage from './AssetSettingsPage';

export default function AssetsTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'assets', label: t('All Assets'), icon: Package, permission: 'asset.view' },
        { key: 'allocated', label: t('Allocated'), icon: UserCheck, permission: 'asset.view' },
        { key: 'revoked', label: t('Revoked'), icon: Undo2, permission: 'asset.view' },
        { key: 'maintenance', label: t('Maintenance'), icon: Wrench, permission: 'asset.view' },
        { key: 'categories', label: t('Categories'), icon: Tags, permission: 'asset.view' },
        { key: 'settings', label: t('Settings'), icon: Settings, permission: 'asset.manage' },
    ];
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('assets_active_tab');
            const validKeys = visibleTabs.map((t) => t.key);
            if (saved && validKeys.includes(saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'assets';
    });

    useEffect(() => {
        try {
            localStorage.setItem('assets_active_tab', activeTab);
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
                    <Package className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Asset Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Track company assets, allocations, revocations and maintenance.')}</p>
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

            {activeTab === 'assets' && <AssetsPage permissions={permissions} />}
            {activeTab === 'allocated' && <AllocationsPage permissions={permissions} />}
            {activeTab === 'revoked' && <RevokedPage permissions={permissions} />}
            {activeTab === 'maintenance' && <MaintenancePage permissions={permissions} />}
            {activeTab === 'categories' && <CategoriesPage permissions={permissions} />}
            {activeTab === 'settings' && <AssetSettingsPage permissions={permissions} />}
        </div>
    );
}
