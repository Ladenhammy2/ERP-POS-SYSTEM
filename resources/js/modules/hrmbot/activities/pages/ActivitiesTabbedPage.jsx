import React, { useState } from 'react';
import { Activity as ActivityIcon, Award } from 'lucide-react';
import ActivityPage from './ActivityPage';
import ActivityBadgesPage from './ActivityBadgesPage';
import { useT } from '../../../../components/shared';

const TABS = [
    { key: 'activities', label: t('All Activities'), icon: ActivityIcon },
    // Read-only for view holders — Add/Edit/Delete stay gated inside the
    // badges page; the GET catalog is open to activities.view.
    { key: 'badges', label: t('Badge Management'), icon: Award, permissions: ['activities.view', 'activities.badges.manage'] },
];

export default function ActivitiesTabbedPage({ initialTab = 'activities', permissions = [], onAdd, onEdit, onView }) {
    const t = useT();
    const visibleTabs = TABS.filter((tab) => !tab.permissions || tab.permissions.some((p) => permissions.includes(p)));
    const [activeTab, setActiveTab] = useState(
        visibleTabs.some((t) => t.key === initialTab) ? initialTab : visibleTabs[0]?.key
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <ActivityIcon className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Activities')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Track activities and manage badges.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-purple-600 text-purple-600 dark:text-purple-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'activities' && (
                <ActivityPage onAdd={onAdd} onEdit={onEdit} onView={onView} />
            )}
            {activeTab === 'badges' && <ActivityBadgesPage permissions={permissions} />}
        </div>
    );
}
