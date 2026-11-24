import React, { useState, useEffect, useMemo } from 'react';
import { Wrench, Receipt, Tags, Smartphone, Settings, PlusCircle } from 'lucide-react';
import JobSheetsPage from './JobSheetsPage';
import JobSheetFormPage from './JobSheetFormPage';
import RepairInvoicesPage from './RepairInvoicesPage';
import RepairBillingPage from './RepairBillingPage';
import BrandsPage from './BrandsPage';
import ModelsPage from './ModelsPage';
import RepairSettingsPage from './RepairSettingsPage';
import { canImplied } from '../permissions';
import { useT } from '@shared';

export default function RepairTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'jobs', label: t('Job Sheets'), icon: Wrench, permission: 'repair.job_sheets.view' },
        { key: 'invoices', label: t('Invoices'), icon: Receipt, permission: 'repair.invoices.view' },
        { key: 'brands', label: t('Brands'), icon: Tags, permission: 'repair.brands.manage' },
        { key: 'models', label: t('Models'), icon: Smartphone, permission: 'repair.brands.manage' },
        { key: 'settings', label: t('Settings'), icon: Settings, permission: 'repair.settings.manage' },
    ];
    const visibleTabs = useMemo(() => {
        // {ns}.manage implication — a repair.manage holder sees every tab.
        return TABS.filter((tab) => !tab.permission || canImplied(permissions, tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('repair_active_tab');
            if (saved && visibleTabs.some((t) => t.key === saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'jobs';
    });

    // Sub-view inside the jobs tab: list | form | billing
    const [jobView, setJobView] = useState('list');
    const [editingJob, setEditingJob] = useState(null);
    const [billingJob, setBillingJob] = useState(null);

    useEffect(() => {
        try { localStorage.setItem('repair_active_tab', activeTab); } catch (e) {}
    }, [activeTab]);

    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    const openForm = (job = null) => { setEditingJob(job); setJobView('form'); };
    const openBilling = (job) => { setBillingJob(job); setJobView('billing'); };
    const backToList = () => { setJobView('list'); setEditingJob(null); setBillingJob(null); };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                    <Wrench className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Repair & Service')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Device repair job sheets, technician tracking, and billing.')}</p>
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
                                onClick={() => { setActiveTab(tab.key); backToList(); }}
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

            {activeTab === 'jobs' && jobView === 'list' && (
                <JobSheetsPage
                    permissions={permissions}
                    onCreate={() => openForm()}
                    onEdit={(job) => openForm(job)}
                    onBill={(job) => openBilling(job)}
                />
            )}
            {activeTab === 'jobs' && jobView === 'form' && (
                <JobSheetFormPage
                    permissions={permissions}
                    job={editingJob}
                    onBack={backToList}
                    onSaved={backToList}
                />
            )}
            {activeTab === 'jobs' && jobView === 'billing' && billingJob && (
                <RepairBillingPage
                    permissions={permissions}
                    job={billingJob}
                    onBack={backToList}
                />
            )}
            {activeTab === 'invoices' && <RepairInvoicesPage permissions={permissions} />}
            {activeTab === 'brands' && <BrandsPage permissions={permissions} />}
            {activeTab === 'models' && <ModelsPage permissions={permissions} />}
            {activeTab === 'settings' && <RepairSettingsPage permissions={permissions} />}
        </div>
    );
}
