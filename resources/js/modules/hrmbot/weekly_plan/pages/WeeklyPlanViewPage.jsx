import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Button from '../../../../components/shared/Button';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { sanitizeHtml } from '../../../../components/shared/sanitizeHtml';
import { useLiveRefresh } from '../../../../components/shared';
import { ArrowLeft, CalendarClock, CheckCircle, XCircle, Clock } from 'lucide-react';
import { useT } from '../../../../components/shared';

const priorityStyles = {
    low: 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-300',
    medium: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    high: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
};

const statusLabels = {
    draft: 'Draft',
    plan_pending: 'Plan Pending',
    plan_approved: 'Plan Approved',
    executing: 'Executing',
    execution_pending: 'Execution Pending',
    completed: 'Completed',
    rejected: 'Rejected',
};

function PriorityBadge({ value }) {
    const t = useT();
    if (!value) return <span className="text-gray-400">—</span>;
    return (
        <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${priorityStyles[value] || priorityStyles.medium}`}>
            {t(value)}
        </span>
    );
}

function Cell({ label, planned, actual, html = false }) {
    const t = useT();
    const changed = (planned || '') !== (actual || '') && (actual !== undefined && actual !== null && actual !== '');
    const renderContent = (content) => {
        if (!content) return <span className="text-gray-400">—</span>;
        if (html) {
            return (
                <div
                    className="prose prose-sm dark:prose-invert max-w-none break-words"
                    dangerouslySetInnerHTML={{ __html: sanitizeHtml(content) }}
                />
            );
        }
        return content;
    };
    return (
        <div className="grid grid-cols-2 gap-2 py-1.5 border-b border-gray-100 dark:border-slate-800 last:border-0">
            <div>
                <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500">{t(label)}</div>
                <div className="text-sm text-gray-700 dark:text-slate-300 break-words whitespace-pre-wrap">{renderContent(planned)}</div>
            </div>
            <div>
                <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500">{t('Actual')}</div>
                <div className={`text-sm break-words whitespace-pre-wrap ${changed ? 'font-semibold text-purple-700 dark:text-purple-300' : 'text-gray-700 dark:text-slate-300'}`}>
                    {renderContent(actual)}
                </div>
            </div>
        </div>
    );
}

function groupDaysByDate(days) {
    const groups = {};
    const sorted = [...days].sort((a, b) => {
        if (a.plan_date !== b.plan_date) return a.plan_date > b.plan_date ? 1 : -1;
        return (a.sort_order ?? 0) - (b.sort_order ?? 0);
    });
    for (const d of sorted) {
        const key = d.plan_date;
        if (!groups[key]) {
            groups[key] = {
                plan_date: key,
                day_status: d.day_status || 'draft',
                day_rejection_reason: d.day_rejection_reason || null,
                entries: [],
            };
        }
        groups[key].entries.push(d);
    }
    return Object.values(groups);
}

const dayStatusBadge = (t) => ({
    draft: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300">{t('Draft')}</span>,
    pending: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300"><Clock className="w-3 h-3" /> {t('Awaiting Approval')}</span>,
    approved: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle className="w-3 h-3" /> {t('Approved')}</span>,
    rejected: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"><XCircle className="w-3 h-3" /> {t('Rejected')}</span>,
});

export default function WeeklyPlanViewPage({ planId, permissions = [], onBack }) {
    const canApproveDays = permissions.includes('weekly_plan.approve');
    const { formatDateWithDay } = useDateFormatter();
    const [plan, setPlan] = useState(null);
    const [loading, setLoading] = useState(true);
    const [dayActionLoading, setDayActionLoading] = useState(null);
    const toast = useToast();
    const t = useT();

    const fetchPlan = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get(`api/weekly-plans/${planId}`)
            .then((res) => setPlan(res.data.data))
            .catch((err) => { if (!silent) toast.error(err.response?.data?.message || t('Failed to load plan')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [planId, toast]);

    useEffect(() => {
        if (!planId) return;
        fetchPlan();
    }, [planId, fetchPlan]);
    useLiveRefresh(() => fetchPlan({ silent: true }));

    const handleApproveDay = async (planDate) => {
        setDayActionLoading(`approve-${planDate}`);
        try {
            const res = await axios.post(`api/weekly-plans/${planId}/approve-day`, { plan_date: planDate });
            setPlan(res.data.data);
            toast.success(t('{date} approved', { date: formatDateWithDay(planDate) }));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve day'));
        } finally {
            setDayActionLoading(null);
        }
    };

    const handleRejectDay = async (planDate) => {
        setDayActionLoading(`reject-${planDate}`);
        try {
            const res = await axios.post(`api/weekly-plans/${planId}/reject-day`, { plan_date: planDate });
            setPlan(res.data.data);
            toast.success(t('{date} rejected', { date: formatDateWithDay(planDate) }));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject day'));
        } finally {
            setDayActionLoading(null);
        }
    };

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading weekly plan...')}</p>
            </div>
        );
    }

    if (!plan) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Weekly plan not found.')}</p>
            </div>
        );
    }

    const dayGroups = groupDaysByDate(plan.days || []);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">
                            {plan.employee ? `${plan.employee.first_name} ${plan.employee.last_name}` : t('Weekly Plan')}
                        </h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                            {formatDateWithDay(plan.week_start_date)} → {formatDateWithDay(plan.week_end_date)} · {t(statusLabels[plan.status] || plan.status)}
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Weekly Plans')}</Button>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm mb-4">
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Title')}</div>
                        <div className="font-medium text-gray-700 dark:text-slate-300">{plan.title || '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Status')}</div>
                        <div className="font-medium text-gray-700 dark:text-slate-300">{t(statusLabels[plan.status] || plan.status)}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Plan Approver')}</div>
                        <div className="font-medium text-gray-700 dark:text-slate-300">{plan.plan_approver?.name || (plan.plan_approved_at ? t('Approved') : '—')}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Execution Approver')}</div>
                        <div className="font-medium text-gray-700 dark:text-slate-300">{plan.execution_approver?.name || (plan.execution_approved_at ? t('Approved') : '—')}</div>
                    </div>
                    {plan.notes && (
                        <div className="sm:col-span-4">
                            <div className="text-xs text-gray-400 dark:text-slate-500">{t('Notes')}</div>
                            <div className="font-medium text-gray-700 dark:text-slate-300 break-words">{plan.notes}</div>
                        </div>
                    )}
                </div>

                <div className="space-y-3">
                    {dayGroups.map((group) => {
                        const dayStatus = group.day_status || 'draft';
                        const isDayActionLoading = dayActionLoading === `approve-${group.plan_date}` || dayActionLoading === `reject-${group.plan_date}`;
                        return (
                            <div key={group.plan_date} className={`border rounded-lg p-4 bg-white dark:bg-slate-900 ${
                                dayStatus === 'approved' ? 'border-emerald-200 dark:border-emerald-800' :
                                dayStatus === 'pending' ? 'border-blue-200 dark:border-blue-800' :
                                dayStatus === 'rejected' ? 'border-red-200 dark:border-red-800' :
                                'border-gray-200 dark:border-slate-800'
                            }`}>
                                <div className="flex items-center justify-between mb-3">
                                    <div className="flex items-center gap-2">
                                        <h5 className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">{formatDateWithDay(group.plan_date)}</h5>
                                        {dayStatusBadge(t)[dayStatus] || dayStatusBadge(t).draft}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <span className="text-xs text-gray-400 dark:text-slate-500">{group.entries.length} {group.entries.length === 1 ? t('visit') : t('visits')}</span>
                                        {dayStatus === 'pending' && canApproveDays && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => handleApproveDay(group.plan_date)}
                                                    disabled={isDayActionLoading}
                                                    className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition"
                                                >
                                                    <CheckCircle className="w-3.5 h-3.5"  /> {t('Approve Day')}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => handleRejectDay(group.plan_date)}
                                                    disabled={isDayActionLoading}
                                                    className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition"
                                                >
                                                    <XCircle className="w-3.5 h-3.5"  /> {t('Reject Day')}
                                                </button>
                                            </>
                                        )}
                                    </div>
                                </div>
                                {dayStatus === 'rejected' && group.day_rejection_reason && (
                                    <div className="mb-3 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-2 text-xs text-red-700 dark:text-red-300">
                                        <strong>{t('Rejection reason:')}</strong> {group.day_rejection_reason}
                                    </div>
                                )}
                                <div className="space-y-3">
                                    {group.entries.map((day, idx) => (
                                        <div key={day.id || idx} className="border border-gray-100 dark:border-slate-700 rounded-lg p-3 bg-slate-50/50 dark:bg-slate-800/30">
                                            <div className="text-xs font-medium text-gray-400 dark:text-slate-500 mb-2">{t('Visit {n}', { n: idx + 1 })}</div>
                                            <Cell label="Customer Name" planned={day.planned_customer?.name || day.planned_location} actual={day.actual_customer?.name || day.actual_location} />
                                            <Cell label="Area" planned={day.planned_area} actual={day.actual_area} />
                                            <div className="grid grid-cols-2 gap-2 py-1.5 border-b border-gray-100 dark:border-slate-800 last:border-0">
                                                <div>
                                                    <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500">{t('Priority')}</div>
                                                    <PriorityBadge value={day.planned_priority} />
                                                </div>
                                                <div>
                                                    <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500">{t('Actual Priority')}</div>
                                                    <PriorityBadge value={day.actual_priority} />
                                                </div>
                                            </div>
                                            <Cell label="Description" planned={day.planned_description} actual={day.actual_description} html />
                                            {day.execution_notes && (
                                                <div className="pt-2">
                                                    <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500">{t('Execution Notes')}</div>
                                                    <div
                                                        className="text-sm text-gray-700 dark:text-slate-300 prose prose-sm dark:prose-invert max-w-none break-words"
                                                        dangerouslySetInnerHTML={{ __html: sanitizeHtml(day.execution_notes) }}
                                                    />
                                                </div>
                                            )}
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
