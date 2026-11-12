import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import Button from '../../components/shared/Button';
import { CustomerSelect, ExpandableTextarea } from '../../components/shared';
import RichTextEditor from '../../components/shared/RichTextEditor';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { ArrowLeft, CalendarClock, CheckCircle, Save, AlertCircle, ChevronDown, ChevronRight, Undo2, Send } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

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
        groups[key].entries.push({
            id: d.id,
            plan_date: key,
            planned_location: d.planned_location || '',
            planned_area: d.planned_area || '',
            planned_priority: d.planned_priority || 'medium',
            planned_description: d.planned_description || '',
            actual_location: d.actual_location || '',
            actual_customer_id: d.actual_customer_id || null,
            actual_area: d.actual_area || '',
            actual_priority: d.actual_priority || '',
            actual_description: d.actual_description || '',
            execution_notes: d.execution_notes || '',
        });
    }
    return Object.values(groups);
}

function stripHtml(html) {
    if (!html) return '';
    const tmp = document.createElement('div');
    tmp.innerHTML = html;
    return (tmp.textContent || tmp.innerText || '').trim();
}

function isEntryComplete(entry) {
    return !!(entry.actual_location && entry.actual_area && entry.actual_priority && stripHtml(entry.actual_description));
}

function isGroupComplete(group) {
    return group.entries.length > 0 && group.entries.every(isEntryComplete);
}

// Best-effort GPS evidence — resolves null when denied/unavailable/slow so a
// blocked permission never prevents saving execution details.
function getCurrentPosition() {
    return new Promise((resolve) => {
        if (!navigator.geolocation) return resolve(null);
        navigator.geolocation.getCurrentPosition(
            (pos) => resolve({ lat: pos.coords.latitude, lng: pos.coords.longitude }),
            () => resolve(null),
            { timeout: 8000, maximumAge: 60000 }
        );
    });
}

export default function MyWeeklyPlanExecutePage({ planId, onBack }) {
    const { formatDateWithDay } = useDateFormatter();
    const [plan, setPlan] = useState(null);
    const [dayGroups, setDayGroups] = useState([]);
    const [loading, setLoading] = useState(true);
    const [savingDay, setSavingDay] = useState(null); // plan_date of the day being saved
    const [submitLoading, setSubmitLoading] = useState(false);
    const [withdrawLoading, setWithdrawLoading] = useState(false);
    const [expandedDays, setExpandedDays] = useState({});
    const toast = useToast();

    useEffect(() => {
        if (!planId) return;
        setLoading(true);
        axios.get(`api/self/weekly-plans/${planId}`)
            .then((res) => {
                const p = res.data.data;
                setPlan(p);
                const groups = groupDaysByDate(p.days || []);
                setDayGroups(groups);
                // Auto-expand the first incomplete day
                const firstIncomplete = groups.find((g) => !isGroupComplete(g));
                const initialExpanded = {};
                if (firstIncomplete) {
                    initialExpanded[firstIncomplete.plan_date] = true;
                } else if (groups.length > 0) {
                    initialExpanded[groups[0].plan_date] = true;
                }
                setExpandedDays(initialExpanded);
            })
            .catch(() => toast.error('Failed to load plan'))
            .finally(() => setLoading(false));
    }, [planId]);

    const handleEntryChange = (groupIdx, entryIdx, field, value) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: g.entries.map((e, ei) => (ei === entryIdx ? { ...e, [field]: value } : e)),
            };
        }));
    };

    const toggleDay = (planDate) => {
        setExpandedDays((prev) => ({ ...prev, [planDate]: !prev[planDate] }));
    };

    // Progress stats
    const stats = useMemo(() => {
        const totalDays = dayGroups.length;
        const completedDays = dayGroups.filter(isGroupComplete).length;
        const totalEntries = dayGroups.reduce((sum, g) => sum + g.entries.length, 0);
        const completedEntries = dayGroups.reduce((sum, g) => sum + g.entries.filter(isEntryComplete).length, 0);
        return { totalDays, completedDays, totalEntries, completedEntries };
    }, [dayGroups]);

    const canSubmit = stats.completedDays === stats.totalDays && stats.totalDays > 0;

    const handleSaveDay = useCallback(async (groupIdx) => {
        const group = dayGroups[groupIdx];
        if (!group) return;
        setSavingDay(group.plan_date);
        try {
            const position = await getCurrentPosition();
            const flatDays = group.entries.map((entry) => ({
                id: entry.id,
                actual_location: entry.actual_location,
                actual_customer_id: entry.actual_customer_id,
                actual_area: entry.actual_area,
                actual_priority: entry.actual_priority,
                actual_description: entry.actual_description,
                execution_notes: entry.execution_notes,
                execution_latitude: position?.lat ?? null,
                execution_longitude: position?.lng ?? null,
            }));
            await axios.post(`api/self/weekly-plans/${planId}/save-day-execution`, { days: flatDays });
            toast.success(`${formatDateWithDay(group.plan_date)} execution saved`);

            // Refresh plan data from server to get updated state
            const res = await axios.get(`api/self/weekly-plans/${planId}`);
            const p = res.data.data;
            setPlan(p);
            setDayGroups(groupDaysByDate(p.days || []));

            // Auto-expand next incomplete day
            const groups = groupDaysByDate(p.days || []);
            const nextIncomplete = groups.find((g) => !isGroupComplete(g) && g.plan_date !== group.plan_date);
            if (nextIncomplete) {
                setExpandedDays((prev) => ({ ...prev, [nextIncomplete.plan_date]: true }));
            }
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save day');
        } finally {
            setSavingDay(null);
        }
    }, [dayGroups, planId, toast, formatDateWithDay]);

    const handleSubmitExecution = async () => {
        if (!planId) return;
        if (!canSubmit) {
            toast.error('Please complete execution details for all days before submitting.');
            return;
        }
        setSubmitLoading(true);
        try {
            await axios.post(`api/self/weekly-plans/${planId}/submit-execution`);
            toast.success('Execution submitted for final review');
            onBack?.();
        } catch (err) {
            const msg = err.response?.data?.message || 'Failed to submit';
            const missingDates = err.response?.data?.missing_dates;
            if (missingDates && Array.isArray(missingDates) && missingDates.length > 0) {
                toast.error(`${msg} Missing: ${missingDates.join(', ')}`);
            } else {
                toast.error(msg);
            }
        } finally {
            setSubmitLoading(false);
        }
    };

    const handleWithdrawExecution = async () => {
        if (!planId) return;
        setWithdrawLoading(true);
        try {
            await axios.post(`api/self/weekly-plans/${planId}/withdraw-execution`);
            toast.success('Execution withdrawn. You can edit and resubmit.');
            // Reload the plan to reflect the new status
            const res = await axios.get(`api/self/weekly-plans/${planId}`);
            setPlan(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to withdraw');
        } finally {
            setWithdrawLoading(false);
        }
    };

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Weekly Plans</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">Loading plan...</p>
            </div>
        );
    }

    if (!plan) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Weekly Plans</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">Plan not found.</p>
            </div>
        );
    }

    const progressPct = stats.totalDays > 0 ? Math.round((stats.completedDays / stats.totalDays) * 100) : 0;

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">Execute Plan</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                            {formatDateWithDay(plan.week_start_date)} → {formatDateWithDay(plan.week_end_date)}
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Weekly Plans</Button>
            </div>

            {/* Progress Summary */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4">
                <div className="flex items-center justify-between mb-3">
                    <div className="flex items-center gap-2">
                        <CheckCircle className={`w-5 h-5 ${canSubmit ? 'text-emerald-500' : 'text-amber-500'}`} />
                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Execution Progress</h3>
                    </div>
                    <span className="text-sm font-medium text-gray-600 dark:text-slate-300">
                        {stats.completedDays} / {stats.totalDays} days complete
                    </span>
                </div>
                <div className="w-full bg-gray-200 dark:bg-slate-700 rounded-full h-2.5 overflow-hidden">
                    <div
                        className={`h-full rounded-full transition-all duration-300 ${canSubmit ? 'bg-emerald-500' : 'bg-indigo-500'}`}
                        style={{ width: `${progressPct}%` }}
                    />
                </div>
                <div className="flex items-center justify-between mt-2 text-xs text-gray-500 dark:text-slate-400">
                    <span>{stats.completedEntries} of {stats.totalEntries} visits completed</span>
                    <span>{progressPct}%</span>
                </div>
            </div>

            <div className="rounded-lg bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-900/40 p-3 text-sm text-blue-700 dark:text-blue-300">
                Fill in the <strong>Actual</strong> fields for each day and click <strong>Save Day</strong> to save your progress. You can complete the remaining days later. Once all days are complete, the <strong>Submit Execution</strong> button will be enabled.
            </div>

            {/* Day Groups */}
            <div className="space-y-3">
                {dayGroups.map((group, groupIdx) => {
                    const complete = isGroupComplete(group);
                    const expanded = expandedDays[group.plan_date];
                    const isSaving = savingDay === group.plan_date;
                    const dayStatus = group.day_status || 'draft';

                    const dayStatusBadge = {
                        draft: complete
                            ? <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle className="w-3 h-3" /> Complete</span>
                            : <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300"><AlertCircle className="w-3 h-3" /> Pending</span>,
                        pending: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300"><Send className="w-3 h-3" /> Awaiting Approval</span>,
                        approved: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle className="w-3 h-3" /> Day Approved</span>,
                        rejected: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"><AlertCircle className="w-3 h-3" /> Day Rejected</span>,
                    };

                    return (
                        <div key={group.plan_date} className={`border rounded-lg overflow-hidden transition ${
                            dayStatus === 'approved' ? 'border-emerald-300 dark:border-emerald-700' :
                            dayStatus === 'pending' ? 'border-blue-300 dark:border-blue-700' :
                            dayStatus === 'rejected' ? 'border-red-300 dark:border-red-700' :
                            complete ? 'border-emerald-200 dark:border-emerald-800' : 'border-gray-200 dark:border-slate-700'
                        }`}>
                            {/* Day Header (clickable) */}
                            <button
                                type="button"
                                onClick={() => toggleDay(group.plan_date)}
                                className={`w-full flex items-center justify-between px-4 py-3 transition ${
                                    dayStatus === 'approved' ? 'bg-emerald-50 dark:bg-emerald-900/20' :
                                    dayStatus === 'pending' ? 'bg-blue-50 dark:bg-blue-900/20' :
                                    dayStatus === 'rejected' ? 'bg-red-50 dark:bg-red-900/20' :
                                    complete ? 'bg-emerald-50 dark:bg-emerald-900/20' : 'bg-slate-50 dark:bg-slate-800/50'
                                }`}
                            >
                                <div className="flex items-center gap-2">
                                    {expanded ? <ChevronDown className="w-4 h-4 text-gray-400" /> : <ChevronRight className="w-4 h-4 text-gray-400" />}
                                    <span className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">
                                        {formatDateWithDay(group.plan_date)}
                                    </span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="text-xs text-gray-400 dark:text-slate-500">{group.entries.length} {group.entries.length === 1 ? 'visit' : 'visits'}</span>
                                    {dayStatusBadge[dayStatus] || dayStatusBadge.draft}
                                </div>
                            </button>

                            {/* Day Content (collapsible) */}
                            {expanded && (
                                <div className="p-4 bg-white dark:bg-slate-900 space-y-3">
                                    {group.entries.map((entry, entryIdx) => {
                                        const entryComplete = isEntryComplete(entry);
                                        return (
                                            <div key={entry.id || entryIdx} className={`border rounded-lg p-3 ${entryComplete ? 'border-emerald-200 dark:border-emerald-800 bg-emerald-50/30 dark:bg-emerald-900/10' : 'border-gray-200 dark:border-slate-600 bg-white dark:bg-slate-900'}`}>
                                                <div className="flex items-center justify-between mb-2">
                                                    <span className="text-xs font-medium text-gray-400 dark:text-slate-500">Visit {entryIdx + 1}</span>
                                                    {entryComplete && (
                                                        <span className="inline-flex items-center gap-1 text-xs text-emerald-600 dark:text-emerald-400">
                                                            <CheckCircle className="w-3 h-3" /> Done
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-3">
                                                    {/* Planned (read-only) */}
                                                    <div className="rounded-md bg-gray-50 dark:bg-slate-800 border border-gray-200 dark:border-slate-700 p-3">
                                                        <div className="text-[11px] uppercase tracking-wide text-gray-400 dark:text-slate-500 mb-2">Planned (read-only)</div>
                                                        <div className="space-y-1.5 text-sm">
                                                            <div><span className="text-gray-500 dark:text-slate-400">Customer Name:</span> <span className="text-gray-700 dark:text-slate-300">{entry.planned_location || '—'}</span></div>
                                                            <div><span className="text-gray-500 dark:text-slate-400">Area:</span> <span className="text-gray-700 dark:text-slate-300">{entry.planned_area || '—'}</span></div>
                                                            <div><span className="text-gray-500 dark:text-slate-400">Priority:</span> <span className="text-gray-700 dark:text-slate-300 capitalize">{entry.planned_priority}</span></div>
                                                            <div><span className="text-gray-500 dark:text-slate-400">Description:</span> <span className="text-gray-700 dark:text-slate-300 whitespace-pre-wrap break-words">{entry.planned_description || '—'}</span></div>
                                                        </div>
                                                    </div>
                                                    {/* Actual (editable) */}
                                                    <div className="space-y-2">
                                                        <div className="grid grid-cols-2 gap-2">
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Actual Customer Name</label>
                                                                <CustomerSelect
                                                                    value={entry.actual_customer_id || ''}
                                                                    onChange={(id, customer) => {
                                                                        handleEntryChange(groupIdx, entryIdx, 'actual_customer_id', id || null);
                                                                        handleEntryChange(groupIdx, entryIdx, 'actual_location', customer?.name || '');
                                                                    }}
                                                                    valueKey="id"
                                                                    placeholder="Search actual customer..."
                                                                    endpoint="api/self/customers/search"
                                                                    resolveEndpoint={(key) => `api/self/customers/${encodeURIComponent(key)}`}
                                                                    allowAdd={false}
                                                                />
                                                            </div>
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Actual Area</label>
                                                                <input type="text" value={entry.actual_area} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'actual_area', e.target.value)} className={inputClass} placeholder="Actual area" />
                                                            </div>
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Actual Priority</label>
                                                                <select value={entry.actual_priority} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'actual_priority', e.target.value)} className={inputClass}>
                                                                    <option value="">— select —</option>
                                                                    <option value="low">Low</option>
                                                                    <option value="medium">Medium</option>
                                                                    <option value="high">High</option>
                                                                </select>
                                                            </div>
                                                        </div>
                                                        <div>
                                                            <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Actual Description</label>
                                                            <RichTextEditor
                                                                value={entry.actual_description}
                                                                onChange={(html) => handleEntryChange(groupIdx, entryIdx, 'actual_description', html)}
                                                                placeholder="Describe what was actually done during this visit..."
                                                                minHeight="150px"
                                                            />
                                                        </div>
                                                        <div>
                                                            <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Execution Notes</label>
                                                            <RichTextEditor
                                                                value={entry.execution_notes}
                                                                onChange={(html) => handleEntryChange(groupIdx, entryIdx, 'execution_notes', html)}
                                                                placeholder="Write detailed execution notes..."
                                                                minHeight="150px"
                                                            />
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}

                                    {/* Per-day Save Button */}
                                    <div className="flex justify-end pt-2 border-t border-gray-100 dark:border-slate-800">
                                        <button
                                            type="button"
                                            onClick={() => handleSaveDay(groupIdx)}
                                            disabled={isSaving}
                                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                                        >
                                            <Save className="w-4 h-4" />
                                            {isSaving ? 'Saving...' : `Save ${formatDateWithDay(group.plan_date)}`}
                                        </button>
                                    </div>
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>

            {/* Bottom Action Bar */}
            <div className="flex flex-wrap justify-end gap-3 pt-2 border-t border-gray-100 dark:border-slate-800">
                <button type="button" onClick={onBack} className="px-4 py-2 text-sm font-medium text-gray-700 dark:text-slate-200 bg-white dark:bg-slate-800 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-700 transition">
                    Cancel
                </button>
                {plan?.status === 'execution_pending' && (
                    <button
                        type="button"
                        onClick={handleWithdrawExecution}
                        disabled={withdrawLoading}
                        className="px-4 py-2 text-sm font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800/40 rounded-lg hover:bg-amber-100 dark:hover:bg-amber-900/30 disabled:opacity-50 transition inline-flex items-center gap-2"
                    >
                        <Undo2 className="w-4 h-4" /> {withdrawLoading ? 'Withdrawing...' : 'Withdraw Submission'}
                    </button>
                )}
                <button
                    type="button"
                    onClick={handleSubmitExecution}
                    disabled={submitLoading || !canSubmit || plan?.status === 'execution_pending'}
                    className="px-4 py-2 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed transition inline-flex items-center gap-2"
                    title={!canSubmit ? 'Complete all days before submitting' : 'Submit execution for review'}
                >
                    <CheckCircle className="w-4 h-4" /> {submitLoading ? 'Submitting...' : 'Submit Execution'}
                </button>
            </div>
        </div>
    );
}
