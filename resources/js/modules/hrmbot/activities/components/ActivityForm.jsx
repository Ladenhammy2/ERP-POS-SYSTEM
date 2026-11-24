import React, { useEffect, useState } from 'react';
import axios from 'axios';
import Button from '../../../../components/shared/Button';
import { FormSection, FormLabel, AsyncSelect } from '../../../../components/shared';
import { CATEGORIES, LOCATION_TYPES } from './activityConstants';
import { useT } from '../../../../components/shared';

export default function ActivityForm({ activity, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        title: '',
        category: 'TeamBuilding',
        description: '',
        location_type: 'InPerson',
        venue_address_or_link: '',
        start_datetime: '',
        end_datetime: '',
        max_capacity: '',
        rsvp_deadline: '',
        budget: '',
        budget_2: '',
        actual_cost: '',
        actual_cost_2: '',
        organizer_user_id: '',
    });
    const [targetDepartments, setTargetDepartments] = useState([]);
    const [targetLocations, setTargetLocations] = useState('');
    const [departments, setDepartments] = useState([]);
    const [departmentOptions, setDepartmentOptions] = useState({});
    const [departmentSearch, setDepartmentSearch] = useState('');

    useEffect(() => {
        const timer = setTimeout(() => {
            axios.get('api/departments/search', {
                params: { search: departmentSearch || undefined, limit: 30 },
            }).then((res) => {
                const items = res.data.data || [];
                setDepartments(items);
                setDepartmentOptions((prev) => ({
                    ...prev,
                    ...Object.fromEntries(items.map((dept) => [String(dept.id), dept])),
                }));
            }).catch(() => {});
        }, 250);

        return () => clearTimeout(timer);
    }, [departmentSearch]);

    useEffect(() => {
        if (activity) {
            const toLocalInput = (dt) => {
                if (!dt) return '';
                const d = new Date(dt);
                const off = d.getTimezoneOffset();
                return new Date(d.getTime() - off * 60000).toISOString().slice(0, 16);
            };

            setForm({
                title: activity.title || '',
                category: activity.category || 'TeamBuilding',
                description: activity.description || '',
                location_type: activity.location_type || 'InPerson',
                venue_address_or_link: activity.venue_address_or_link || '',
                start_datetime: toLocalInput(activity.start_datetime),
                end_datetime: toLocalInput(activity.end_datetime),
                max_capacity: activity.max_capacity || '',
                rsvp_deadline: activity.rsvp_deadline ? toLocalInput(activity.rsvp_deadline) : '',
                budget: activity.budget || '',
                budget_2: activity.budget_2 || '',
                actual_cost: activity.actual_cost || '',
                actual_cost_2: activity.actual_cost_2 || '',
                organizer_user_id: activity.organizer_user_id || '',
            });
            const ta = activity.target_audience || {};
            const selectedDepartments = (ta.departments || []).map(String);
            setTargetDepartments(selectedDepartments);
            setTargetLocations((ta.locations || []).join(', '));

            selectedDepartments.forEach((id) => {
                axios.get(`api/departments/${id}/lookup`)
                    .then((res) => {
                        const dept = res.data.data;
                        if (dept) {
                            setDepartmentOptions((prev) => ({ ...prev, [String(dept.id)]: dept }));
                        }
                    })
                    .catch(() => {});
            });
        }
    }, [activity]);

    const handleChange = (e) => {
        const { name, value, type } = e.target;
        setForm((prev) => ({ ...prev, [name]: type === 'number' ? (value === '' ? '' : Number(value)) : value }));
    };

    const handleDeptToggle = (deptId) => {
        const id = String(deptId);
        setTargetDepartments((prev) =>
            prev.includes(id) ? prev.filter((dept) => dept !== id) : [...prev, id]
        );
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const data = { ...form };
        if (data.max_capacity === '') data.max_capacity = null;
        if (data.rsvp_deadline === '') data.rsvp_deadline = null;
        if (data.budget === '') data.budget = null;
        if (data.budget_2 === '') data.budget_2 = null;
        if (data.actual_cost === '') data.actual_cost = null;
        if (data.actual_cost_2 === '') data.actual_cost_2 = null;
        if (data.organizer_user_id === '') data.organizer_user_id = null;

        data.target_audience = {
            departments: targetDepartments.length > 0 ? targetDepartments : undefined,
            locations: targetLocations.trim() ? targetLocations.split(',').map((l) => l.trim()).filter(Boolean) : undefined,
        };

        onSubmit?.(data);
    };

    const inputClass = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none';
    const labelClass = 'block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1';

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            <FormSection title={t('Basic Information')}>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>Activity Title *</FormLabel>
                    <input name="title" required value={form.title} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>Category *</FormLabel>
                    <select name="category" value={form.category} onChange={handleChange} className={inputClass}>
                        {CATEGORIES.map((c) => (
                            <option key={c.value} value={c.value}>{t(c.label)}</option>
                        ))}
                    </select>
                </div>
                {activity && (
                    <div>
                        <FormLabel className={labelClass}>{t('Status')}</FormLabel>
                        <div className={`${inputClass} bg-slate-50 dark:bg-slate-800/50 text-slate-500 dark:text-slate-400`}>
                            {t(activity.status)} — {t('managed via Publish/Cancel')}
                        </div>
                    </div>
                )}
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Description')}</FormLabel>
                    <textarea name="description" rows={3} value={form.description} onChange={handleChange} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Date, Time & Location')}>
                <div>
                    <FormLabel className={labelClass}>Start Date & Time *</FormLabel>
                    <input name="start_datetime" type="datetime-local" required value={form.start_datetime} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>End Date & Time *</FormLabel>
                    <input name="end_datetime" type="datetime-local" required value={form.end_datetime} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Location Type')}</FormLabel>
                    <select name="location_type" value={form.location_type} onChange={handleChange} className={inputClass}>
                        {LOCATION_TYPES.map((l) => (
                            <option key={l.value} value={l.value}>{t(l.label)}</option>
                        ))}
                    </select>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('RSVP Deadline')}</FormLabel>
                    <input name="rsvp_deadline" type="datetime-local" value={form.rsvp_deadline} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Venue Address / Meeting Link')}</FormLabel>
                    <input name="venue_address_or_link" value={form.venue_address_or_link} onChange={handleChange} className={inputClass} placeholder={t('Physical address or virtual meeting link')} />
                </div>
            </FormSection>

            <FormSection title={t('Capacity & Budget')}>
                <div>
                    <FormLabel className={labelClass}>{t('Max Capacity')}</FormLabel>
                    <input name="max_capacity" type="number" min="1" value={form.max_capacity} onChange={handleChange} className={inputClass} placeholder={t('Leave empty for unlimited')} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Organizer')}</FormLabel>
                    <AsyncSelect
                        value={form.organizer_user_id}
                        onChange={(val) => setForm((prev) => ({ ...prev, organizer_user_id: val }))}
                        endpoint="api/users/search"
                        resolveEndpoint={(id) => `api/users/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(u) => u.name || `#${u.id}`}
                        itemSublabel={(u) => u.email || null}
                        placeholder={t('Select organizer')}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Budget (Primary)')}</FormLabel>
                    <input name="budget" type="number" step="0.01" min="0" value={form.budget} onChange={handleChange} className={inputClass} placeholder="0.00" />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Budget (Secondary)')}</FormLabel>
                    <input name="budget_2" type="number" step="0.01" min="0" value={form.budget_2} onChange={handleChange} className={inputClass} placeholder="0.00" />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Actual Cost (Primary)')}</FormLabel>
                    <input name="actual_cost" type="number" step="0.01" min="0" value={form.actual_cost} onChange={handleChange} className={inputClass} placeholder="0.00" />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Actual Cost (Secondary)')}</FormLabel>
                    <input name="actual_cost_2" type="number" step="0.01" min="0" value={form.actual_cost_2} onChange={handleChange} className={inputClass} placeholder="0.00" />
                </div>
            </FormSection>

            <FormSection title={t('Target Audience')}>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Target Departments')}</FormLabel>
                    {targetDepartments.length > 0 && (
                        <div className="flex flex-wrap gap-2 mt-1 mb-2">
                            {targetDepartments.map((id) => (
                                <button
                                    key={id}
                                    type="button"
                                    onClick={() => handleDeptToggle(id)}
                                    className="px-3 py-1.5 rounded-lg text-sm font-medium bg-indigo-600 text-white"
                                >
                                    {departmentOptions[id]?.name || t('Department #{id}', { id })}
                                </button>
                            ))}
                        </div>
                    )}
                    <input
                        value={departmentSearch}
                        onChange={(e) => setDepartmentSearch(e.target.value)}
                        className={`${inputClass} mb-2`}
                        placeholder={t('Search departments...')}
                    />
                    <div className="flex flex-wrap gap-2">
                        {departments.map((dept) => {
                            const id = String(dept.id);
                            return (
                                <button
                                    key={dept.id}
                                    type="button"
                                    onClick={() => handleDeptToggle(id)}
                                    className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${
                                        targetDepartments.includes(id)
                                            ? 'bg-indigo-600 text-white'
                                            : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700'
                                    }`}
                                >
                                    {dept.name}
                                </button>
                            );
                        })}
                        {departments.length === 0 && (
                            <span className="text-sm text-slate-400">{t('No departments found')}</span>
                        )}
                    </div>
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Target Locations (comma-separated)')}</FormLabel>
                    <input value={targetLocations} onChange={(e) => setTargetLocations(e.target.value)} className={inputClass} placeholder={t('e.g. Headquarters, Branch Office')} />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <Button type="button" variant="danger_outline" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
                <Button type="submit" variant="primary" disabled={loading}>
                    {loading ? t('Saving...') : activity ? t('Update Activity') : t('Create Activity')}
                </Button>
            </div>
        </form>
    );
}
