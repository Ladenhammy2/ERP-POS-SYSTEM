import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import Button from '../../components/shared/Button';
import { CustomerSelect, ExpandableTextarea, DateChooser } from '../../components/shared';
import { useDateFormatter, parseDateOnlyValue } from '../../components/shared/useDateFormatter';
import { ArrowLeft, CalendarClock, Send, Plus, Trash2, Save, CheckCircle, AlertCircle, ChevronDown, ChevronRight, Undo2 } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

function isoDate(d) {
    if (!d) return '';
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function mondayOf(dateStr) {
    if (!dateStr) return null;
    const d = parseDateOnlyValue(dateStr);
    if (!d) return null;
    const monday = new Date(d);
    const day = monday.getDay();
    const diff = day === 0 ? -6 : 1 - day;
    monday.setDate(monday.getDate() + diff);
    return monday;
}

function buildDayGroups(weekStart) {
    if (!weekStart) return [];
    return Array.from({ length: 7 }, (_, i) => {
        const d = new Date(weekStart);
        d.setDate(d.getDate() + i);
        const dateStr = isoDate(d);
        return {
            plan_date: dateStr,
            entries: [
                {
                    id: null,
                    plan_date: dateStr,
                    planned_location: '',
                    planned_customer_id: null,
                    planned_area: '',
                    planned_priority: 'medium',
                    planned_description: '',
                },
            ],
        };
    });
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
                day_submitted_at: d.day_submitted_at || null,
                day_approved_at: d.day_approved_at || null,
                day_rejection_reason: d.day_rejection_reason || null,
                entries: [],
            };
        }
        groups[key].entries.push({
            id: d.id,
            plan_date: key,
            planned_location: d.planned_location || '',
            planned_customer_id: d.planned_customer_id || null,
            planned_area: d.planned_area || '',
            planned_priority: d.planned_priority || 'medium',
            planned_description: d.planned_description || '',
        });
    }
    return Object.values(groups);
}

// An entry is "complete" if at least the customer name is filled
function isEntryComplete(entry) {
    return !!(entry.planned_location);
}

function isGroupComplete(group) {
    return group.entries.length > 0 && group.entries.every(isEntryComplete);
}

export default function MyWeeklyPlanFormPage({ planId: initialPlanId, onBack }) {
    const { formatDateWithDay } = useDateFormatter();
    const [planId, setPlanId] = useState(initialPlanId);
    const [plan, setPlan] = useState(null);
    const [form, setForm] = useState({ week_start_date: '', title: '', notes: '' });
    const [dayGroups, setDayGroups] = useState([]);
    const [loading, setLoading] = useState(!!initialPlanId);
    const [savingDay, setSavingDay] = useState(null);
    const [submitLoading, setSubmitLoading] = useState(false);
    const [expandedDays, setExpandedDays] = useState({});
    const toast = useToast();

    const weekEnd = useMemo(() => {
        if (!form.week_start_date) return '';
        const d = parseDateOnlyValue(form.week_start_date);
        if (!d) return '';
        const weekEndDate = new Date(d);
        weekEndDate.setDate(weekEndDate.getDate() + 6);
        return isoDate(weekEndDate);
    }, [form.week_start_date]);

    useEffect(() => {
        if (!initialPlanId) {
            setForm({ week_start_date: '', title: '', notes: '' });
            setDayGroups([]);
            setLoading(false);
            return;
        }
        setLoading(true);
        axios.get(`api/self/weekly-plans/${initialPlanId}`)
            .then((res) => {
                const p = res.data.data;
                setPlan(p);
                setPlanId(p.id);
                setForm({ week_start_date: p.week_start_date || '', title: p.title || '', notes: p.notes || '' });
                const groups = groupDaysByDate(p.days || []);
                setDayGroups(groups);
                // Auto-expand first incomplete day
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
    }, [initialPlanId]);

    const handleWeekChange = (value) => {
        const monday = mondayOf(value);
        const mondayStr = monday ? isoDate(monday) : '';
        setForm((prev) => ({ ...prev, week_start_date: mondayStr }));
        if (!planId) {
            const groups = buildDayGroups(monday);
            setDayGroups(groups);
            // Auto-expand first day
            const initialExpanded = {};
            if (groups.length > 0) {
                initialExpanded[groups[0].plan_date] = true;
            }
            setExpandedDays(initialExpanded);
        }
    };

    const handleEntryChange = (groupIdx, entryIdx, field, value) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: g.entries.map((e, ei) => (ei === entryIdx ? { ...e, [field]: value } : e)),
            };
        }));
    };

    const handleAddEntry = (groupIdx) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: [
                    ...g.entries,
                    {
                        id: null,
                        plan_date: g.plan_date,
                        planned_location: '',
                        planned_customer_id: null,
                        planned_area: '',
                        planned_priority: 'medium',
                        planned_description: '',
                    },
                ],
            };
        }));
    };

    const handleRemoveEntry = (groupIdx, entryIdx) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: g.entries.filter((_, ei) => ei !== entryIdx),
            };
        }).filter((g) => g.entries.length > 0));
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

    const buildFullPayload = () => {
        const flatDays = [];
        for (const group of dayGroups) {
            group.entries.forEach((entry, idx) => {
                flatDays.push({
                    ...entry,
                    plan_date: group.plan_date,
                    sort_order: idx,
                });
            });
        }
        return { ...form, week_end_date: weekEnd, days: flatDays };
    };

    // Save a single day. If no plan exists yet, create the plan first with all days,
    // then update just that day.
    const handleSaveDay = useCallback(async (groupIdx) => {
        const group = dayGroups[groupIdx];
        if (!group) return;
        if (!form.week_start_date) {
            toast.error('Please pick a week first');
            return;
        }
        setSavingDay(group.plan_date);
        try {
            if (!planId) {
                // Create the plan with all current day data
                const payload = buildFullPayload();
                const res = await axios.post('api/self/weekly-plans', payload);
                const created = res.data.data;
                setPlanId(created.id);
                setPlan(created);
                const groups = groupDaysByDate(created.days || []);
                setDayGroups(groups);
                toast.success(`${formatDateWithDay(group.plan_date)} saved`);

                // Auto-expand next incomplete day
                const nextIncomplete = groups.find((g) => !isGroupComplete(g) && g.plan_date !== group.plan_date);
                if (nextIncomplete) {
                    setExpandedDays((prev) => ({ ...prev, [nextIncomplete.plan_date]: true }));
                }
            } else {
                // Save just this day's entries
                const flatDays = group.entries.map((entry, idx) => ({
                    ...entry,
                    plan_date: group.plan_date,
                    sort_order: idx,
                }));
                await axios.post(`api/self/weekly-plans/${planId}/save-day-plan`, { days: flatDays });

                // Refresh plan data
                const res = await axios.get(`api/self/weekly-plans/${planId}`);
                const p = res.data.data;
                setPlan(p);
                const groups = groupDaysByDate(p.days || []);
                setDayGroups(groups);
                toast.success(`${formatDateWithDay(group.plan_date)} saved`);

                // Auto-expand next incomplete day
                const nextIncomplete = groups.find((g) => !isGroupComplete(g) && g.plan_date !== group.plan_date);
                if (nextIncomplete) {
                    setExpandedDays((prev) => ({ ...prev, [nextIncomplete.plan_date]: true }));
                }
            }
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save day');
        } finally {
            setSavingDay(null);
        }
    }, [dayGroups, planId, form, weekEnd, toast, formatDateWithDay]);

    // Submit a single day for approval
    const handleSubmitDay = useCallback(async (groupIdx) => {
        const group = dayGroups[groupIdx];
        if (!group || !planId) return;
        setSavingDay(`submit-${group.plan_date}`);
        try {
            const res = await axios.post(`api/self/weekly-plans/${planId}/submit-day`, { plan_date: group.plan_date });
            const p = res.data.data;
            setPlan(p);
            setDayGroups(groupDaysByDate(p.days || []));
            toast.success(`${formatDateWithDay(group.plan_date)} submitted for approval`);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit day');
        } finally {
            setSavingDay(null);
        }
    }, [dayGroups, planId, toast, formatDateWithDay]);

    // Withdraw a single day's submission
    const handleWithdrawDay = useCallback(async (groupIdx) => {
        const group = dayGroups[groupIdx];
        if (!group || !planId) return;
        setSavingDay(`withdraw-${group.plan_date}`);
        try {
            const res = await axios.post(`api/self/weekly-plans/${planId}/withdraw-day`, { plan_date: group.plan_date });
            const p = res.data.data;
            setPlan(p);
            setDayGroups(groupDaysByDate(p.days || []));
            toast.success(`${formatDateWithDay(group.plan_date)} submission withdrawn`);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to withdraw day');
        } finally {
            setSavingDay(null);
        }
    }, [dayGroups, planId, toast, formatDateWithDay]);

    const handleSaveDraft = async () => {
        if (!form.week_start_date) {
            toast.error('Please pick a week');
            return;
        }
        setSavingDay('draft');
        try {
            const payload = buildFullPayload();
            if (planId) {
                await axios.put(`api/self/weekly-plans/${planId}`, payload);
                toast.success('Plan updated');
            } else {
                const res = await axios.post('api/self/weekly-plans', payload);
                const created = res.data.data;
                setPlanId(created.id);
                setPlan(created);
                setDayGroups(groupDaysByDate(created.days || []));
                toast.success('Plan saved as draft');
            }
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save');
        } finally {
            setSavingDay(null);
        }
    };

    const handleSubmitReview = async () => {
        if (!form.week_start_date) {
            toast.error('Please pick a week');
            return;
        }
        if (!canSubmit) {
            toast.error('Please complete all days (fill in customer name for each visit) before submitting.');
            return;
        }
        setSubmitLoading(true);
        try {
            // Save first (create if new, update if existing), then submit for review
            const payload = buildFullPayload();
            let savedId = planId;
            if (planId) {
                await axios.put(`api/self/weekly-plans/${planId}`, payload);
            } else {
                const res = await axios.post('api/self/weekly-plans', payload);
                savedId = res.data.data.id;
            }
            await axios.post(`api/self/weekly-plans/${savedId}/submit-review`);
            toast.success('Plan saved and submitted for approval');
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit');
        } finally {
            setSubmitLoading(false);
        }
    };

    const [withdrawLoading, setWithdrawLoading] = useState(false);
    const handleWithdrawSubmission = async () => {
        if (!planId) return;
        setWithdrawLoading(true);
        try {
            await axios.post(`api/self/weekly-plans/${planId}/withdraw-submission`);
            toast.success('Submission withdrawn. You can edit and resubmit.');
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

    const progressPct = stats.totalDays > 0 ? Math.round((stats.completedDays / stats.totalDays) * 100) : 0;
    const isAssigned = !!plan?.is_assigned;

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{planId ? 'Edit Weekly Plan' : 'New Weekly Plan'}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">Plan your daily visits for the week. You can add multiple visits per day.</p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Weekly Plans</Button>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5 space-y-4">
                {/* Week & Title */}
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Week (any date in the week)</label>
                        <DateChooser
                            name="week_start_date"
                            value={form.week_start_date}
                            onChange={handleWeekChange}
                            required
                            disabled={!!planId}
                            buttonClassName={inputClass}
                        />
                        {weekEnd && <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">Week: {formatDateWithDay(form.week_start_date)} → {formatDateWithDay(weekEnd)}</p>}
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Title (optional)</label>
                        <input type="text" value={form.title} onChange={(e) => setForm((p) => ({ ...p, title: e.target.value }))} className={inputClass} placeholder="e.g. Field visits week of Aug 11" />
                    </div>
                </div>

                {/* Progress Summary */}
                {dayGroups.length > 0 && (
                    <div className="rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-gray-200 dark:border-slate-700 p-4">
                        <div className="flex items-center justify-between mb-3">
                            <div className="flex items-center gap-2">
                                <CheckCircle className={`w-5 h-5 ${canSubmit ? 'text-emerald-500' : 'text-amber-500'}`} />
                                <h3 className="text-sm font-semibold text-gray-800 dark:text-white">Plan Progress</h3>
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
                )}

                {dayGroups.length > 0 && (
                    <div className="rounded-lg bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-900/40 p-3 text-sm text-blue-700 dark:text-blue-300">
                        Fill in the <strong>Customer Name</strong> for each visit and click <strong>Save Day</strong> to save your progress. You can complete the remaining days later. Once all days have at least one visit with a customer name, the <strong>Submit for Approval</strong> button will be enabled.
                    </div>
                )}

                {/* Day Groups (collapsible) */}
                {dayGroups.length > 0 && (
                    <div className="space-y-3">
                        {dayGroups.map((group, groupIdx) => {
                            const complete = isGroupComplete(group);
                            const expanded = expandedDays[group.plan_date];
                            const isSaving = savingDay === group.plan_date;
                            const dayStatus = group.day_status || 'draft';
                            const isDaySaving = savingDay === `submit-${group.plan_date}` || savingDay === `withdraw-${group.plan_date}`;
                            const canEditDay = plan?.status === 'draft' || plan?.status === 'rejected' || !plan;
                            const dayStatusDisabled = dayStatus === 'pending' || dayStatus === 'approved';

                            const dayStatusBadge = {
                                draft: complete
                                    ? <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle className="w-3 h-3" /> Complete</span>
                                    : <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300"><AlertCircle className="w-3 h-3" /> Pending</span>,
                                pending: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300"><Send className="w-3 h-3" /> Awaiting Approval</span>,
                                approved: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle className="w-3 h-3" /> Approved</span>,
                                rejected: <span className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"><AlertCircle className="w-3 h-3" /> Rejected</span>,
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
                                                    <div key={entry.id || entryIdx} className={`relative border rounded-lg p-3 ${entryComplete ? 'border-emerald-200 dark:border-emerald-800 bg-emerald-50/30 dark:bg-emerald-900/10' : 'border-gray-200 dark:border-slate-600 bg-white dark:bg-slate-900'}`}>
                                                        <div className="flex items-center justify-between mb-2">
                                                            <span className="text-xs font-medium text-gray-400 dark:text-slate-500">Entry {entryIdx + 1}</span>
                                                            <div className="flex items-center gap-2">
                                                                {entryComplete && (
                                                                    <span className="inline-flex items-center gap-1 text-xs text-emerald-600 dark:text-emerald-400">
                                                                        <CheckCircle className="w-3 h-3" /> Done
                                                                    </span>
                                                                )}
                                                                {group.entries.length > 1 && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleRemoveEntry(groupIdx, entryIdx)}
                                                                        className="p-1 rounded hover:bg-red-100 dark:hover:bg-red-900/30 transition"
                                                                        title="Remove entry"
                                                                    >
                                                                        <Trash2 className="w-3.5 h-3.5 text-red-500" />
                                                                    </button>
                                                                )}
                                                            </div>
                                                        </div>
                                                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Customer Name</label>
                                                                <CustomerSelect
                                                                    value={entry.planned_customer_id || ''}
                                                                    onChange={(id, customer) => {
                                                                        handleEntryChange(groupIdx, entryIdx, 'planned_customer_id', id || null);
                                                                        handleEntryChange(groupIdx, entryIdx, 'planned_location', customer?.name || '');
                                                                    }}
                                                                    valueKey="id"
                                                                    placeholder="Search customer..."
                                                                    endpoint="api/self/customers/search"
                                                                    resolveEndpoint={(key) => `api/self/customers/${encodeURIComponent(key)}`}
                                                                    allowAdd={false}
                                                                />
                                                            </div>
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Area</label>
                                                                <input type="text" value={entry.planned_area} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'planned_area', e.target.value)} className={inputClass} placeholder="Area / region" />
                                                            </div>
                                                            <div>
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Priority</label>
                                                                <select value={entry.planned_priority} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'planned_priority', e.target.value)} className={inputClass}>
                                                                    <option value="low">Low</option>
                                                                    <option value="medium">Medium</option>
                                                                    <option value="high">High</option>
                                                                </select>
                                                            </div>
                                                            <div className="lg:col-span-1 sm:col-span-2">
                                                                <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Description</label>
                                                                <ExpandableTextarea
                                                                    value={entry.planned_description}
                                                                    onChange={(val) => handleEntryChange(groupIdx, entryIdx, 'planned_description', val)}
                                                                    placeholder="Visit description"
                                                                />
                                                            </div>
                                                        </div>
                                                    </div>
                                                );
                                            })}

                                            {/* Rejection reason */}
                                            {dayStatus === 'rejected' && group.day_rejection_reason && (
                                                <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-2 text-xs text-red-700 dark:text-red-300">
                                                    <strong>Rejected:</strong> {group.day_rejection_reason}
                                                </div>
                                            )}

                                            {/* Add Entry + Save Day + Submit Day buttons */}
                                            <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100 dark:border-slate-800">
                                                <button
                                                    type="button"
                                                    onClick={() => handleAddEntry(groupIdx)}
                                                    disabled={dayStatusDisabled}
                                                    className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 rounded-lg hover:bg-indigo-100 dark:hover:bg-indigo-900/50 disabled:opacity-50 transition"
                                                >
                                                    <Plus className="w-3.5 h-3.5" /> Add Visit
                                                </button>
                                                <div className="flex items-center gap-2">
                                                    {canEditDay && !dayStatusDisabled && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleSaveDay(groupIdx)}
                                                            disabled={isSaving || isAssigned}
                                                            className="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                                                        >
                                                            <Save className="w-4 h-4" />
                                                            {isSaving ? 'Saving...' : 'Save Day'}
                                                        </button>
                                                    )}
                                                    {dayStatus === 'draft' && complete && planId && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleSubmitDay(groupIdx)}
                                                            disabled={isDaySaving || isAssigned}
                                                            className="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium text-white bg-blue-600 rounded-lg hover:bg-blue-700 disabled:opacity-50 transition"
                                                        >
                                                            <Send className="w-4 h-4" />
                                                            {isDaySaving ? 'Submitting...' : 'Submit Day'}
                                                        </button>
                                                    )}
                                                    {dayStatus === 'pending' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleWithdrawDay(groupIdx)}
                                                            disabled={isDaySaving}
                                                            className="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium text-slate-700 dark:text-slate-200 bg-white dark:bg-slate-800 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-700 disabled:opacity-50 transition"
                                                        >
                                                            <Undo2 className="w-4 h-4" />
                                                            {isDaySaving ? 'Withdrawing...' : 'Withdraw'}
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}

                {/* Notes */}
                <div>
                    <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Notes (optional)</label>
                    <textarea value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} rows={2} className={inputClass} />
                </div>

                {/* Bottom Action Bar */}
                <div className="flex flex-wrap justify-end gap-3 pt-2 border-t border-gray-100 dark:border-slate-800">
                    <button type="button" onClick={onBack} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                        Cancel
                    </button>
                    {plan?.status === 'plan_pending' && (
                        <button
                            type="button"
                            onClick={handleWithdrawSubmission}
                            disabled={withdrawLoading}
                            className="px-4 py-2 text-sm font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800/40 rounded-lg hover:bg-amber-100 dark:hover:bg-amber-900/30 disabled:opacity-50 transition inline-flex items-center gap-2"
                        >
                            <Undo2 className="w-4 h-4" /> {withdrawLoading ? 'Withdrawing...' : 'Withdraw Submission'}
                        </button>
                    )}
                    <button type="button" onClick={handleSaveDraft} disabled={savingDay !== null || submitLoading || isAssigned || plan?.status === 'plan_pending'} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                        {savingDay === 'draft' ? 'Saving...' : planId ? 'Update Draft Weekly Plan' : 'Create Draft Weekly Plan'}
                    </button>
                    <button
                        type="button"
                        onClick={handleSubmitReview}
                        disabled={savingDay !== null || submitLoading || isAssigned || !canSubmit || plan?.status === 'plan_pending'}
                        className="px-4 py-2 text-sm font-medium text-white bg-emerald-600 rounded-lg hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed transition inline-flex items-center gap-2"
                        title={!canSubmit ? 'Complete all days (fill customer name for each visit) before submitting' : 'Submit plan for approval'}
                    >
                        <Send className="w-4 h-4" /> {submitLoading ? 'Submitting...' : planId ? 'Update Weekly Plan' : 'Create Weekly Plan'}
                    </button>
                </div>
            </div>
        </div>
    );
}
