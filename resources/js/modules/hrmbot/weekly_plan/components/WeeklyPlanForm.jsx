import React, { useState, useEffect, useMemo } from 'react';
import { FormLabel, FormSection, CustomerSelect, ExpandableTextarea, AsyncSelect, DateChooser, useT } from '../../../../components/shared';
import { useDateFormatter, parseDateOnlyValue } from '../../../../components/shared/useDateFormatter';
import { Plus, Trash2 } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

function mondayOf(dateStr) {
    if (!dateStr) return null;
    const d = parseDateOnlyValue(dateStr);
    if (!d) return null;
    const monday = new Date(d);
    const day = monday.getDay(); // 0 Sun .. 6 Sat
    const diff = day === 0 ? -6 : 1 - day;
    monday.setDate(monday.getDate() + diff);
    return monday;
}

function isoDate(d) {
    if (!d) return '';
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

// Build 7 days (Monday to Sunday), each with one empty entry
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

// Convert flat days array from API to grouped structure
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

export default function WeeklyPlanForm({ plan, employees, onSubmit, onCancel, loading }) {
    const t = useT();
    const { formatDateWithDay } = useDateFormatter();
    const [form, setForm] = useState({
        employee_id: '',
        week_start_date: '',
        title: '',
        notes: '',
    });
    const [dayGroups, setDayGroups] = useState([]);

    useEffect(() => {
        if (plan) {
            setForm({
                employee_id: String(plan.employee_id || ''),
                week_start_date: plan.week_start_date || '',
                title: plan.title || '',
                notes: plan.notes || '',
            });
            setDayGroups(groupDaysByDate(plan.days || []));
        } else {
            setForm({ employee_id: '', week_start_date: '', title: '', notes: '' });
            setDayGroups([]);
        }
    }, [plan]);

    const weekEnd = useMemo(() => {
        if (!form.week_start_date) return '';
        const d = parseDateOnlyValue(form.week_start_date);
        if (!d) return '';
        const weekEndDate = new Date(d);
        weekEndDate.setDate(weekEndDate.getDate() + 6);
        return isoDate(weekEndDate);
    }, [form.week_start_date]);

    const handleWeekChange = (value) => {
        const monday = mondayOf(value);
        const mondayStr = monday ? isoDate(monday) : '';
        setForm((prev) => ({ ...prev, week_start_date: mondayStr }));
        if (!plan) {
            setDayGroups(buildDayGroups(monday));
        }
    };

    // Update a specific entry within a day group
    const handleEntryChange = (groupIdx, entryIdx, field, value) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: g.entries.map((e, ei) => (ei === entryIdx ? { ...e, [field]: value } : e)),
            };
        }));
    };

    // Add a new entry to a day group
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

    // Remove an entry from a day group
    const handleRemoveEntry = (groupIdx, entryIdx) => {
        setDayGroups((prev) => prev.map((g, gi) => {
            if (gi !== groupIdx) return g;
            return {
                ...g,
                entries: g.entries.filter((_, ei) => ei !== entryIdx),
            };
        }).filter((g) => g.entries.length > 0)); // Remove empty day groups
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        // Flatten day groups back to a flat array for the API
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
        const payload = {
            ...form,
            week_end_date: weekEnd,
            days: flatDays,
        };
        onSubmit?.(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Plan Details')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Employee')}</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => setForm((p) => ({ ...p, employee_id: val }))}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.employee_number || emp.email || null}
                        placeholder={t('Select employee')}
                        disabled={!!plan}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Week (any date in the week)')}</FormLabel>
                    <DateChooser
                        name="week_start_date"
                        value={form.week_start_date}
                        onChange={handleWeekChange}
                        required
                        disabled={!!plan}
                        buttonClassName={inputClass}
                    />
                    {weekEnd && (
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Week:')} {formatDateWithDay(form.week_start_date)} → {formatDateWithDay(weekEnd)}
                        </p>
                    )}
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Title (optional)')}</FormLabel>
                    <input type="text" value={form.title} onChange={(e) => setForm((p) => ({ ...p, title: e.target.value }))} className={inputClass} placeholder={t('e.g. Field visits week of Aug 11')} />
                </div>
            </FormSection>

            {dayGroups.length > 0 && (
                <div className="space-y-3">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300">{t('Daily Plan')}</h4>
                    {dayGroups.map((group, groupIdx) => {
                        return (
                            <div key={group.plan_date} className="border border-gray-200 dark:border-slate-700 rounded-lg p-4 bg-slate-50/50 dark:bg-slate-800/30">
                                <div className="flex items-center justify-between mb-3">
                                    <h5 className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">
                                        {formatDateWithDay(group.plan_date)}
                                    </h5>
                                    <button
                                        type="button"
                                        onClick={() => handleAddEntry(groupIdx)}
                                        className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 rounded-lg hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition"
                                    >
                                        <Plus className="w-3.5 h-3.5"  /> {t('Add Entry')}
                                    </button>
                                </div>
                                <div className="space-y-3">
                                    {group.entries.map((entry, entryIdx) => (
                                        <div key={entryIdx} className="relative border border-gray-200 dark:border-slate-600 rounded-lg p-3 bg-white dark:bg-slate-900">
                                            <div className="flex items-center justify-between mb-2">
                                                <span className="text-xs font-medium text-gray-400 dark:text-slate-500">{t('Entry {n}', { n: entryIdx + 1 })}</span>
                                                {group.entries.length > 1 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => handleRemoveEntry(groupIdx, entryIdx)}
                                                        className="p-1 rounded hover:bg-red-100 dark:hover:bg-red-900/30 transition"
                                                        title={t('Remove entry')}
                                                    >
                                                        <Trash2 className="w-3.5 h-3.5 text-red-500" />
                                                    </button>
                                                )}
                                            </div>
                                            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                                                <div>
                                                    <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Customer Name')}</label>
                                                    <CustomerSelect
                                                        value={entry.planned_customer_id || ''}
                                                        onChange={(id, customer) => {
                                                            handleEntryChange(groupIdx, entryIdx, 'planned_customer_id', id || null);
                                                            handleEntryChange(groupIdx, entryIdx, 'planned_location', customer?.name || '');
                                                        }}
                                                        valueKey="id"
                                                        placeholder={t('Search customer...')}
                                                        endpoint="api/self/customers/search"
                                                        resolveEndpoint={(key) => `api/self/customers/${encodeURIComponent(key)}`}
                                                        allowAdd={false}
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Area')}</label>
                                                    <input type="text" value={entry.planned_area} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'planned_area', e.target.value)} className={inputClass} placeholder={t('Area / region')} />
                                                </div>
                                                <div>
                                                    <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Priority')}</label>
                                                    <select value={entry.planned_priority} onChange={(e) => handleEntryChange(groupIdx, entryIdx, 'planned_priority', e.target.value)} className={inputClass}>
                                                        <option value="low">{t('Low')}</option>
                                                        <option value="medium">{t('Medium')}</option>
                                                        <option value="high">{t('High')}</option>
                                                    </select>
                                                </div>
                                                <div className="lg:col-span-1 sm:col-span-2">
                                                    <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Description')}</label>
                                                    <ExpandableTextarea
                                                        value={entry.planned_description}
                                                        onChange={(val) => handleEntryChange(groupIdx, entryIdx, 'planned_description', val)}
                                                        placeholder={t('Visit description')}
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            <FormSection title={t('Notes')} columns={1}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Notes (optional)')}</FormLabel>
                    <textarea value={form.notes} onChange={(e) => setForm((p) => ({ ...p, notes: e.target.value }))} rows={2} className={inputClass} placeholder={t('Any general notes about this weekly plan...')} />
                </div>
            </FormSection>

            <div className="flex items-center gap-3 pt-2">
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : plan ? t('Update Weekly Plan') : t('Create Weekly Plan')}
                </button>
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
            </div>
        </form>
    );
}
