import React, { useMemo } from 'react';
import { KpiCard, LineChart, PieChart, useT } from '../../../../components/shared';
import { MinusCircle, Users, DollarSign, Percent, Repeat, CheckCircle } from 'lucide-react';

export default function DeductionAnalytics({ analytics, loading }) {
    const t = useT();
    const stats = useMemo(() => {
        const data = analytics || {};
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
            pretax: data.pretax || 0,
            totalAssignments: data.total_assignments || 0,
            monthlyTrend: currencies.map((currency, index) => ({
                name: currency,
                color: palette[index % palette.length],
                data: months.map((month) => ({
                    key: month,
                    label: month,
                    value: Number(monthlyRows.find((row) => row.month === month && (row.currency || 'USD') === currency)?.amount || 0),
                })),
            })),
            deductionTypeDistribution: data.type_distribution || [],
            currencyDistribution: data.currency_distribution || [],
        };
    }, [analytics]);

    if (loading && !analytics) {
        return <div className="py-12 text-center text-sm text-gray-400 dark:text-slate-500">{t('Loading analytics...')}</div>;
    }

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title={t('Total Types')} value={stats.total} icon={MinusCircle} color="red" />
                <KpiCard title={t('Active')} value={stats.active} icon={CheckCircle} color="green" />
                <KpiCard title={t('Assignments')} value={stats.totalAssignments} icon={Users} color="blue" />
                <KpiCard title={t('Fixed')} value={stats.fixed} icon={DollarSign} color="amber" />
                <KpiCard title={t('Percentage')} value={stats.percentage} icon={Percent} color="purple" />
                <KpiCard title={t('Pre-tax')} value={stats.pretax} icon={Repeat} color="indigo" />
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Monthly Deduction Trend')}</h3>
                <LineChart data={stats.monthlyTrend} height={250} />
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Deduction Types Distribution')}</h3>
                    <PieChart data={stats.deductionTypeDistribution} height={300} />
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Currency Distribution')}</h3>
                    <PieChart data={stats.currencyDistribution} height={300} />
                </div>
            </div>
        </div>
    );
}
