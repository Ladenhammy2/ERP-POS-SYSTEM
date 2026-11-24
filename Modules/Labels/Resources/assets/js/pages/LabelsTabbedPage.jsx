import React, { useMemo, useState } from 'react';
import { Printer, Settings2 } from 'lucide-react';
import { useT } from '@shared';
import PrintLabelsPage from './PrintLabelsPage';
import LabelSettingsPage from './LabelSettingsPage';

export default function LabelsTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'print', label: t('Print Labels'), icon: Printer, permission: 'label.view' },
        { key: 'settings', label: t('Barcode Settings'), icon: Settings2, permission: 'label.view' },
    ];
    const [activeTab, setActiveTab] = useState('print');

    const tabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Print Labels')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Print product barcode labels on sticker sheets or thermal rolls.')}</p>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {tabs.map((tab) => {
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

            {activeTab === 'print' && <PrintLabelsPage permissions={permissions} />}
            {activeTab === 'settings' && <LabelSettingsPage permissions={permissions} />}
        </div>
    );
}
