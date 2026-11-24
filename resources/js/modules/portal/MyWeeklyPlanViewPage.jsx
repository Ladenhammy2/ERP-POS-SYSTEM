import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../components/shared';
import Button from '../../components/shared/Button';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { sanitizeHtml } from '../../components/shared/sanitizeHtml';
import { ArrowLeft, CalendarClock } from 'lucide-react';

const statusLabels = {
    draft: 'Draft',
    plan_pending: 'Pending Review',
    plan_approved: 'Plan Approved — Execute',
    executing: 'Executing',
    execution_pending: 'Execution Submitted',
    completed: 'Completed',
    rejected: 'Rejected',
};

function groupDaysByDate(days) {
    const groups = {};
    const sorted = [...days].sort((a, b) => {
        if (a.plan_date !== b.plan_date) return a.plan_date > b.plan_date ? 1 : -1;
        return (a.sort_order ?? 0) - (b.sort_order ?? 0);
    });
    for (const d of sorted) {
        const key = d.plan_date;
        if (!groups[key]) {
            groups[key] = { plan_date: key, entries: [] };
        }
        groups[key].entries.push(d);
    }
    return Object.values(groups);
}

export default function MyWeeklyPlanViewPage({ planId, onBack }) {
    const { formatDateWithDay } = useDateFormatter();
    const [plan, setPlan] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();

    const fetchPlan = useCallback(({ silent = false } = {}) => {
        if (!planId) return;
        if (!silent) setLoading(true);
        axios.get(`api/self/weekly-plans/${planId}`)
            .then((res) => setPlan(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load plan')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [planId, toast]);

    useEffect(() => { fetchPlan(); }, [fetchPlan]);
    useLiveRefresh(() => fetchPlan({ silent: true }));

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to My Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading plan...')}</p>
            </div>
        );
    }

    if (!plan) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to My Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Plan not found.')}</p>
            </div>
        );
    }

    const dayGroups = groupDaysByDate(plan.days || []);
    const hasActuals = (plan.days || []).some((d) => d.actual_location || d.actual_area || d.actual_description);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{plan.title || t('Untitled plan')}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                            {formatDateWithDay(plan.week_start_date)} → {formatDateWithDay(plan.week_end_date)} · {t(statusLabels[plan.status] || plan.status)}
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to My Weekly Plans')}</Button>
            </div>

            {(plan.plan_rejection_reason || plan.execution_rejection_reason) && (
                <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-3 text-sm text-red-700 dark:text-red-300 space-y-1">
                    {plan.plan_rejection_reason && <div><strong>{t('Plan rejected:')}</strong> {plan.plan_rejection_reason}</div>}
                    {plan.execution_rejection_reason && <div><strong>{t('Execution rejected:')}</strong> {plan.execution_rejection_reason}</div>}
                </div>
            )}

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                {plan.notes && (
                    <div className="mb-4">
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Notes')}</div>
                        <div className="font-medium text-gray-700 dark:text-slate-300 break-words">{plan.notes}</div>
                    </div>
                )}

                <div className="space-y-3">
                    {dayGroups.map((group) => {
                        return (
                            <div key={group.plan_date} className="border border-gray-200 dark:border-slate-800 rounded-lg p-4 bg-white dark:bg-slate-900">
                                <div className="flex items-center justify-between mb-3">
                                    <h5 className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">{formatDateWithDay(group.plan_date)}</h5>
                                    <span className="text-xs text-gray-400 dark:text-slate-500">{group.entries.length} {group.entries.length === 1 ? t('visit') : t('visits')}</span>
                                </div>
                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
                                    {group.entries.map((day, idx) => (
                                        <div key={day.id || idx} className="border border-gray-100 dark:border-slate-700 rounded-lg p-3 bg-slate-50/50 dark:bg-slate-800/30">
                                            <div className="text-xs font-medium text-gray-400 dark:text-slate-500 mb-2">{t('Visit {n}', { n: idx + 1 })}</div>
                                            <div className="space-y-1 text-sm">
                                                <div><span className="text-gray-500 dark:text-slate-400">{t('Customer Name:')}</span> <span className="text-gray-700 dark:text-slate-300">{day.planned_customer?.name || day.planned_location || '—'}</span></div>
                                                <div><span className="text-gray-500 dark:text-slate-400">{t('Planned area:')}</span> <span className="text-gray-700 dark:text-slate-300">{day.planned_area || '—'}</span></div>
                                                <div><span className="text-gray-500 dark:text-slate-400">{t('Planned priority:')}</span> <span className="text-gray-700 dark:text-slate-300 capitalize">{t(day.planned_priority)}</span></div>
                                                <div><span className="text-gray-500 dark:text-slate-400">{t('Planned description:')}</span> <span className="text-gray-700 dark:text-slate-300 whitespace-pre-wrap break-words">{day.planned_description || '—'}</span></div>
                                                {hasActuals && (
                                                    <>
                                                        <div className="pt-2 mt-2 border-t border-gray-100 dark:border-slate-800">
                                                            <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500 mb-1">{t('Actual')}</div>
                                                        </div>
                                                        <div><span className="text-gray-500 dark:text-slate-400">{t('Customer Name:')}</span> <span className="text-gray-700 dark:text-slate-300">{day.actual_customer?.name || day.actual_location || '—'}</span></div>
                                                        <div><span className="text-gray-500 dark:text-slate-400">{t('Area:')}</span> <span className="text-gray-700 dark:text-slate-300">{day.actual_area || '—'}</span></div>
                                                        <div><span className="text-gray-500 dark:text-slate-400">{t('Priority:')}</span> <span className="text-gray-700 dark:text-slate-300 capitalize">{t(day.actual_priority)}</span></div>
                                                        <div className="mt-1">
                                                            <div className="text-gray-500 dark:text-slate-400 text-xs mb-0.5">{t('Description:')}</div>
                                                            <div
                                                                className="text-gray-700 dark:text-slate-300 prose prose-sm dark:prose-invert max-w-none break-words"
                                                                dangerouslySetInnerHTML={{ __html: day.actual_description ? sanitizeHtml(day.actual_description) : '<p>—</p>' }}
                                                            />
                                                        </div>
                                                        {day.execution_notes && (
                                                            <div className="mt-1">
                                                                <div className="text-gray-500 dark:text-slate-400 text-xs mb-0.5">{t('Notes:')}</div>
                                                                <div
                                                                    className="text-gray-700 dark:text-slate-300 prose prose-sm dark:prose-invert max-w-none break-words"
                                                                    dangerouslySetInnerHTML={{ __html: sanitizeHtml(day.execution_notes) }}
                                                                />
                                                            </div>
                                                        )}
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
