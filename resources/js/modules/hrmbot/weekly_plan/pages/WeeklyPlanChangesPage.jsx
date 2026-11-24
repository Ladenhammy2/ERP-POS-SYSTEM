import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Button from '../../../../components/shared/Button';
import { useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { sanitizeHtml } from '../../../../components/shared/sanitizeHtml';
import { ArrowLeft, GitCompare, CalendarClock } from 'lucide-react';

const fieldLabels = {
    location: 'Customer Name',
    area: 'Area',
    priority: 'Priority',
    description: 'Description',
};

function formatValue(v, isHtml = false) {
    if (v === null || v === undefined || v === '') return <span className="text-gray-400">—</span>;
    if (isHtml) {
        return (
            <div
                className="prose prose-sm dark:prose-invert max-w-none break-words"
                dangerouslySetInnerHTML={{ __html: sanitizeHtml(v) }}
            />
        );
    }
    return String(v);
}

export default function WeeklyPlanChangesPage({ planId, onBack }) {
    const { formatDateWithDay, formatDateTime } = useDateFormatter();
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();

    useEffect(() => {
        if (!planId) return;
        setLoading(true);
        axios.get(`api/weekly-plans/${planId}/changes`)
            .then((res) => setData(res.data.data))
            .catch(() => toast.error(t('Failed to load changes')))
            .finally(() => setLoading(false));
    }, [planId]);

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading changes...')}</p>
            </div>
        );
    }

    if (!data) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('No data.')}</p>
            </div>
        );
    }

    const daysWithChanges = (data.diff || []).filter((d) => d.changes.length > 0);
    const logsByDay = (data.logs || []).reduce((acc, log) => {
        const key = log.weekly_plan_day_id;
        (acc[key] = acc[key] || []).push(log);
        return acc;
    }, {});
    const plan = data.plan;

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <GitCompare className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{t('Tracked Changes')}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                            {plan?.employee ? `${plan.employee.first_name} ${plan.employee.last_name} · ` : ''}
                            {formatDateWithDay(plan?.week_start_date)} → {formatDateWithDay(plan?.week_end_date)}
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <div className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400 mb-4">
                    <GitCompare className="w-4 h-4 text-purple-600" />
                    {t('Comparing approved plan vs submitted execution')}
                </div>

                {daysWithChanges.length === 0 ? (
                    <div className="py-8 text-center text-gray-400 dark:text-slate-500">
                        <CalendarClock className="w-10 h-10 mx-auto text-gray-300 dark:text-slate-700 mb-2" />
                        {t('No changes were made between the approved plan and the executed submission.')}
                    </div>
                ) : (
                    <div className="space-y-4">
                        {daysWithChanges.map((day) => {
                            const logs = logsByDay[day.day_id] || [];
                            return (
                                <div key={day.day_id} className="border border-gray-200 dark:border-slate-800 rounded-lg p-4 bg-white dark:bg-slate-900">
                                    <div className="flex items-center justify-between mb-3">
                                        <h5 className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">
                                            {formatDateWithDay(day.plan_date)}
                                        </h5>
                                        <span className="text-xs text-gray-400">{t('{n} field(s) changed', { n: day.changes.length })}</span>
                                    </div>

                                    <div className="space-y-2">
                                        {day.changes.map((c, i) => {
                                            const isHtml = c.field === 'description';
                                            return (
                                            <div key={i} className="grid grid-cols-1 sm:grid-cols-[140px_1fr_auto_1fr] gap-2 items-center py-1.5 border-b border-gray-100 dark:border-slate-800 last:border-0">
                                                <div className="text-xs font-medium text-gray-600 dark:text-slate-400">{t(fieldLabels[c.field] || c.field)}</div>
                                                <div className="text-sm text-gray-500 line-through dark:text-slate-500 break-words">{formatValue(c.planned, isHtml)}</div>
                                                <span className="text-purple-500">→</span>
                                                <div className="text-sm font-semibold text-purple-700 dark:text-purple-300 break-words">{formatValue(c.actual, isHtml)}</div>
                                            </div>
                                            );
                                        })}
                                    </div>

                                    {logs.length > 0 && (
                                        <div className="mt-3 pt-3 border-t border-dashed border-gray-200 dark:border-slate-700">
                                            <div className="text-xs font-semibold text-gray-500 dark:text-slate-400 mb-2">{t('Edit history')}</div>
                                            <div className="space-y-1.5">
                                                {logs.map((log) => {
                                                    const isHtml = log.field === 'description';
                                                    return (
                                                    <div key={log.id} className="text-xs text-gray-600 dark:text-slate-400 flex flex-wrap items-center gap-2">
                                                        <span className="inline-flex px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-gray-600 dark:text-slate-300 font-medium">
                                                            {t(fieldLabels[log.field] || log.field)}
                                                        </span>
                                                        <span className="text-gray-500 dark:text-slate-500">{formatValue(log.old_value, isHtml)}</span>
                                                        <span className="text-purple-500">→</span>
                                                        <span className="text-purple-700 dark:text-purple-300 font-medium">{formatValue(log.new_value, isHtml)}</span>
                                                        <span className="ml-auto text-gray-400 dark:text-slate-500">
                                                            {log.changer?.name || t('Employee')} · {formatDateTime(log.changed_at)}
                                                        </span>
                                                    </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>
        </div>
    );
}
