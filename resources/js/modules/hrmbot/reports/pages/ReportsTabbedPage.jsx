import React, { useState } from 'react';
import { BarChart, Receipt, CalendarDays, ClipboardList, Gift, MinusCircle, Wallet } from 'lucide-react';
import PayslipReportPage from './PayslipReportPage';
import LeaveReportPage from './LeaveReportPage';
import WeeklyPlanReportPage from './WeeklyPlanReportPage';
import AllowanceReportPage from './AllowanceReportPage';
import DeductionReportPage from './DeductionReportPage';
import SalaryDistributionReportPage from './SalaryDistributionReportPage';
import { useT } from '../../../../components/shared';

const TABS = [
    { key: 'payslips', label: t('Payslip Reports'), icon: Receipt, permission: 'reports.payslips' },
    { key: 'leave', label: t('Leave Reports'), icon: CalendarDays, permission: 'reports.leave' },
    { key: 'weekly_plan', label: t('Weekly Plan Reports'), icon: ClipboardList, permission: 'reports.weekly_plan' },
    { key: 'allowance', label: t('Allowance Reports'), icon: Gift, permission: 'reports.allowance' },
    { key: 'deduction', label: t('Deduction Reports'), icon: MinusCircle, permission: 'reports.deduction' },
    { key: 'salary_distribution', label: t('Salary Distribution'), icon: Wallet, permission: 'reports.salary_distribution' },
];

export default function ReportsTabbedPage({ permissions = [], initialTab = 'payslips' }) {
    const t = useT();
    // Each tab's endpoints are gated by their own reports.* code server-
    // side — hide tabs the user can't load (reports.manage implies all).
    const canSee = (code) => permissions.includes(code) || permissions.includes('reports.manage');
    const visibleTabs = TABS.filter((t) => canSee(t.permission));
    const [activeTab, setActiveTab] = useState(() => {
        if (visibleTabs.some((t) => t.key === initialTab)) return initialTab;
        return visibleTabs[0]?.key;
    });

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <BarChart className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Reports')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View and export various reports.')}</p>
                </div>
            </div>

            {visibleTabs.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-8 text-center text-sm text-slate-500 dark:text-slate-400">
                    {t('You don\'t have permission to view any reports. Ask an administrator to grant one of the')} <span className="font-mono">reports.*</span> {t('codes.')}
                </div>
            ) : (
                <>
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
                                                ? 'border-blue-600 text-blue-600 dark:text-blue-400'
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

                    {activeTab === 'payslips' && <PayslipReportPage permissions={permissions} />}
                    {activeTab === 'leave' && <LeaveReportPage permissions={permissions} />}
                    {activeTab === 'weekly_plan' && <WeeklyPlanReportPage permissions={permissions} />}
                    {activeTab === 'allowance' && <AllowanceReportPage permissions={permissions} />}
                    {activeTab === 'deduction' && <DeductionReportPage permissions={permissions} />}
                    {activeTab === 'salary_distribution' && <SalaryDistributionReportPage permissions={permissions} />}
                </>
            )}
        </div>
    );
}
