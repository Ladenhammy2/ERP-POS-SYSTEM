import React, { useMemo } from 'react';
import { KpiCard, LineChart, PieChart, useCurrencyFormatter, useT } from '../../../../components/shared';
import { Gift, Users, DollarSign, Percent, Repeat, CheckCircle, Wallet, UserCheck, FileText } from 'lucide-react';

export default function AllowanceAnalytics({ analytics, loading }) {
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();

    const stats = useMemo(() => {
        const data = analytics || {};
        const byCurrency = data.by_currency || {};
        const assignmentTotals = data.assignment_totals || {};
        const recordsByCurrency = data.records_by_currency || {};
        const monthlyRows = data.monthly_trend || [];
        const months = [...new Set(monthlyRows.map((row) => row.month))].sort();
        const currencies = [...new Set(monthlyRows.map((row) => row.currency || 'USD'))].sort();
        const palette = ['#ef4444', '#22c55e', '#3b82f6', '#f59e0b', '#8b5cf6'];

        return {
            total: data.total || 0,
            active: data.active || 0,
            fixed: data.fixed || 0,
            percentage: data.percentage || 0,
            recurring: data.recurring || 0,
            totalAssignments: data.total_assignments || 0,
            employeesWithAllowances: data.employees_with_allowances || 0,
            byCurrency,
            byEmployeeCount: data.top_allowances || [],
            assignmentTotals,
            totalAmountSummary: Object.values(assignmentTotals).reduce((sum, value) => sum + Number(value || 0), 0),
            recordsByCurrency,
            monthlyTrend: currencies.map((currency, index) => ({
                name: currency,
                color: palette[index % palette.length],
                data: months.map((month) => ({
                    key: month,
                    label: month,
                    value: Number(monthlyRows.find((row) => row.month === month && (row.currency || 'USD') === currency)?.amount || 0),
                })),
            })),
            allowanceTypeDistribution: data.type_distribution || [],
            currencyDistribution: Object.entries(recordsByCurrency).map(([label, value]) => ({ label, value: Number(value) })),
        };
    }, [analytics]);

    if (loading && !analytics) {
        return <div className="py-12 text-center text-sm text-gray-400 dark:text-slate-500">{t('Loading analytics...')}</div>;
    }

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Total Types')} value={stats.total} icon={Gift} color="indigo" />
                <KpiCard title={t('Active')} value={stats.active} icon={CheckCircle} color="green" />
                <KpiCard title={t('Assignments')} value={stats.totalAssignments} icon={Users} color="blue" />
                <KpiCard title={t('Fixed')} value={stats.fixed} icon={DollarSign} color="amber" />
                <KpiCard title={t('Percentage')} value={stats.percentage} icon={Percent} color="purple" />
                <KpiCard title={t('Recurring')} value={stats.recurring} icon={Repeat} color="red" />
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-3 gap-4">
                <KpiCard title={t('Total Amount Summary')} value={formatAmount(stats.totalAmountSummary)} icon={Wallet} color="green" />
                <KpiCard title={t('Employees with Allowances')} value={stats.employeesWithAllowances} icon={UserCheck} color="blue" />
                <KpiCard title={t('Total Allowance Records')} value={stats.totalAssignments} icon={FileText} color="indigo" />
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Total Allowance Records by Currency')}</h3>
                {Object.keys(stats.recordsByCurrency).length === 0 ? (
                    <p className="text-sm text-gray-400 dark:text-slate-500">{t('No records yet.')}</p>
                ) : (
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
                        {Object.entries(stats.recordsByCurrency).map(([currency, count]) => (
                            <div key={currency} className="bg-indigo-50 dark:bg-indigo-900/20 rounded-lg p-4 text-center">
                                <p className="text-xs text-gray-500 dark:text-slate-400 mb-1">{currency}</p>
                                <p className="text-2xl font-bold text-indigo-600 dark:text-indigo-400">{count}</p>
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('records')}</p>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Monthly Allowance Trend')}</h3>
                <LineChart data={stats.monthlyTrend} height={250} />
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Allowance Types Distribution')}</h3>
                    <PieChart data={stats.allowanceTypeDistribution} height={300} />
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Currency Distribution')}</h3>
                    <PieChart data={stats.currencyDistribution} height={300} />
                </div>
            </div>
        </div>
    );
}
