import React, { useEffect, useMemo, useState } from 'react';
import { Tags, Settings2, Lock } from 'lucide-react';
import AccountSubTypesPage from './AccountSubTypesPage';
import AccountMappingsPage from './AccountMappingsPage';
import PeriodsPage from './PeriodsPage';
import { canImplied } from '../permissions';
import { useT } from '@shared';

export default function AccountingSettingsPage({ permissions = [], onOpenLedgerSubType }) {
    const t = useT();
    const SECTIONS = [
        { key: 'sub-types', label: t('Account Sub Types'), icon: Tags, permission: 'accounts.manage' },
        { key: 'mappings', label: t('Account Mappings'), icon: Settings2, permission: 'accounting.mappings' },
        { key: 'periods', label: t('Periods'), icon: Lock, permission: 'accounting.manage' },
    ];
    const visibleSections = useMemo(() => {
        return SECTIONS.filter((s) => !s.permission || canImplied(permissions, s.permission));
    }, [permissions]);

    const [section, setSection] = useState(() => {
        try {
            const saved = localStorage.getItem('accounting_settings_section');
            if (saved && SECTIONS.some((s) => s.key === saved)) return saved;
        } catch (e) {}
        return 'sub-types';
    });

    useEffect(() => {
        try { localStorage.setItem('accounting_settings_section', section); } catch (e) {}
    }, [section]);

    useEffect(() => {
        if (visibleSections.length > 0 && !visibleSections.some((s) => s.key === section)) {
            setSection(visibleSections[0].key);
        }
    }, [visibleSections, section]);

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap gap-2">
                {visibleSections.map((s) => {
                    const Icon = s.icon;
                    const isActive = section === s.key;
                    return (
                        <button
                            key={s.key}
                            onClick={() => setSection(s.key)}
                            className={`inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium border transition-colors ${
                                isActive
                                    ? 'bg-indigo-50 border-indigo-200 text-indigo-700 dark:bg-indigo-900/30 dark:border-indigo-800 dark:text-indigo-300'
                                    : 'border-slate-200 text-slate-500 hover:text-slate-700 dark:border-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                            }`}
                        >
                            <Icon className="w-4 h-4" />
                            {s.label}
                        </button>
                    );
                })}
            </div>

            {section === 'sub-types' && <AccountSubTypesPage permissions={permissions} onOpenLedgerSubType={onOpenLedgerSubType} />}
            {section === 'mappings' && <AccountMappingsPage permissions={permissions} />}
            {section === 'periods' && <PeriodsPage permissions={permissions} />}
        </div>
    );
}
