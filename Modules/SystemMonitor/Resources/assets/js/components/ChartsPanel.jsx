import React from 'react';
import { Activity } from 'lucide-react';
import { LineChart, useT } from '@shared';

/**
 * Trend charts from sm_system_metrics. Server chart shows host metrics;
 * the activity chart merges per-company business counters (the collector
 * writes all company rows for the same minute, so labels align).
 */
export default function ChartsPanel({ metrics }) {
    const t = useT();
    const series = metrics?.series;
    const labels = series?.labels || [];

    const zip = (name, color, values) => ({
        name, color,
        data: (values || []).map((v, i) => ({ label: labels[i] ?? '', value: v ?? 0 })),
    });

    // Sum same-index business counters across companies for a combined line.
    const business = series?.business ? Object.values(series.business) : [];
    const combinedSales = labels.map((_, i) =>
        business.reduce((sum, co) => sum + (co.sales_last_min?.[i] ?? 0), 0));
    const combinedUsers = labels.map((_, i) =>
        business.reduce((sum, co) => sum + (co.active_users?.[i] ?? 0), 0));

    const serverData = [
        zip(t('CPU load 1m'), '#6366f1', series?.server?.cpu),
        zip(t('RAM %'), '#f59e0b', series?.server?.mem),
        zip(t('Disk %'), '#94a3b8', series?.server?.disk),
    ];
    const activityData = [
        zip(t('Active sessions'), '#0ea5e9', series?.server?.active_sessions),
        zip(t('Online users'), '#8b5cf6', combinedUsers),
        zip(t('Sales/min ×10'), '#10b981', combinedSales.map((v) => v * 10)),
    ];

    const empty = !labels.length;

    return (
        <div className="bg-white dark:bg-slate-800 rounded-xl border border-slate-200 dark:border-slate-700 p-5">
            <div className="flex items-center gap-2 mb-4">
                <Activity className="w-4 h-4 text-slate-400" />
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Trends — last {n} min', { n: metrics?.minutes ?? 60 })}</h3>
            </div>
            {empty ? (
                <div className="h-56 flex items-center justify-center text-sm text-slate-400">
                    {t('No samples yet — the collector writes one row per minute (system-monitor:collect).')}
                </div>
            ) : (
                <div className="space-y-4">
                    <LineChart data={serverData} height={140} />
                    <LineChart data={activityData} height={120} />
                </div>
            )}
        </div>
    );
}
