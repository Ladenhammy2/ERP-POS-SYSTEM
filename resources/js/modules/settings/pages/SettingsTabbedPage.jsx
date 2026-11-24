import React, { useState } from 'react';
import { Settings as SettingsIcon, SlidersHorizontal, Plug } from 'lucide-react';
import { useT } from '../../../components/shared';
import SettingsPage from './SettingsPage';
import GeneralSettingsPage from './GeneralSettingsPage';
import GatewaysSettingsPage from './GatewaysSettingsPage';

const TABS = [
    { key: 'company', label: t('Company Details'), icon: SettingsIcon },
    { key: 'general', label: t('General Settings'), icon: SlidersHorizontal },
    { key: 'gateways', label: t('Gateways'), icon: Plug },
];

export default function SettingsTabbedPage({ initialTab = 'company', user, permissions = [] }) {
    const t = useT();
    const [activeTab, setActiveTab] = useState(initialTab);

    // Nav lets settings.view/companies.* holders in — writes on all three
    // tabs need companies.edit (PUT api/companies/{id}). View-only holders
    // get a read-only surface instead of forms that 403 on save.
    const canWrite = user?.is_superadmin
        || permissions.includes('companies.edit')
        || permissions.includes('companies.manage');
    const readOnly = !canWrite;

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <SettingsIcon className="w-5 h-5 text-slate-600 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Settings')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage your company profile and preferences.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {TABS.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-slate-600 text-slate-600 dark:text-slate-300'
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

            {readOnly && (
                <div className="px-4 py-3 text-sm rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300">
                    {t('You have view-only access — saving changes here requires the {code} permission.', { code: 'companies.edit' })}
                </div>
            )}

            {activeTab === 'company' && <SettingsPage user={user} readOnly={readOnly} />}
            {activeTab === 'general' && <GeneralSettingsPage readOnly={readOnly} />}
            {activeTab === 'gateways' && <GatewaysSettingsPage readOnly={readOnly} />}
        </div>
    );
}
