import React, { useState } from 'react';
import { FormContainer, FormLabel, Button, AsyncSelect, DateChooser, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';

const WEEKDAYS = [
    { value: 1, label: t('Mon') },
    { value: 2, label: t('Tue') },
    { value: 3, label: t('Wed') },
    { value: 4, label: t('Thu') },
    { value: 5, label: t('Fri') },
    { value: 6, label: t('Sat') },
    { value: 0, label: t('Sun') },
];

export default function ShiftAssignmentForm({ assignment = null, employees = [], onSubmit, onCancel, loading = false }) {
    const t = useT();
    const { toDateInputValue, formatWallTime } = useDateFormatter();
    const [form, setForm] = useState({
        employee_id: assignment?.employee_id || '',
        shift_definition_id: assignment?.shift_definition_id || '',
        effective_from: assignment?.effective_from || toDateInputValue(new Date()),
        effective_to: assignment?.effective_to || '',
        days_of_week: Array.isArray(assignment?.days_of_week)
            ? assignment.days_of_week
            : (assignment?.day_of_week != null ? [assignment.day_of_week] : []),
        recording_method: assignment?.recording_method || 'POSITIVE',
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value || null }));
    };

    const toggleDay = (day) => {
        setForm((prev) => ({
            ...prev,
            days_of_week: prev.days_of_week.includes(day)
                ? prev.days_of_week.filter((d) => d !== day)
                : [...prev.days_of_week, day],
        }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit({
            ...form,
            days_of_week: form.days_of_week.length ? form.days_of_week : null,
            effective_to: form.effective_to || null,
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormContainer>
                <div>
                    <FormLabel required>{t('Employee')}</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => handleChange('employee_id', val)}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.email || null}
                        placeholder={t('Select employee...')}
                    />
                </div>

                <div>
                    <FormLabel required>{t('Shift')}</FormLabel>
                    <AsyncSelect
                        value={form.shift_definition_id}
                        onChange={(val) => handleChange('shift_definition_id', val)}
                        endpoint="api/shift-definitions/search"
                        resolveEndpoint={(id) => `api/shift-definitions/${id}`}
                        valueKey="id"
                        itemLabel={(s) => s.name || `#${s.id}`}
                        itemSublabel={(s) => [formatWallTime(s.start_time), formatWallTime(s.end_time)].filter(Boolean).join(' - ') || null}
                        placeholder={t('Select shift')}
                    />
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('Effective From')}</FormLabel>
                        <DateChooser
                            name="effective_from"
                            value={form.effective_from || ''}
                            onChange={(value) => handleChange('effective_from', value)}
                            required
                            buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Effective To')}</FormLabel>
                        <DateChooser
                            name="effective_to"
                            value={form.effective_to || ''}
                            onChange={(value) => handleChange('effective_to', value)}
                            minDate={form.effective_from || ''}
                            buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Days of Week')}</FormLabel>
                        <div className="flex flex-wrap gap-1.5">
                            {WEEKDAYS.map((day) => {
                                const active = form.days_of_week.includes(day.value);
                                return (
                                    <button
                                        key={day.value}
                                        type="button"
                                        onClick={() => toggleDay(day.value)}
                                        className={`px-2.5 py-1.5 rounded-lg border text-xs font-medium transition ${
                                            active
                                                ? 'bg-teal-600 border-teal-600 text-white'
                                                : 'border-gray-200 dark:border-slate-700 text-gray-600 dark:text-slate-300 hover:border-teal-400'
                                        }`}
                                    >
                                        {t(day.label)}
                                    </button>
                                );
                            })}
                        </div>
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('None selected = applies every day.')}</p>
                    </div>
                    <div>
                        <FormLabel>{t('Recording Method')}</FormLabel>
                        <select
                            value={form.recording_method}
                            onChange={(e) => handleChange('recording_method', e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        >
                            <option value="POSITIVE">{t('Positive (all punches)')}</option>
                            <option value="NEGATIVE">{t('Negative (exceptions only)')}</option>
                            <option value="OVERTIME_ONLY">{t('Overtime Only')}</option>
                        </select>
                    </div>
                </div>
            </FormContainer>

            <div className="flex justify-end gap-3 pt-2">
                <Button variant="danger_outline" onClick={onCancel} type="button">{t('Cancel')}</Button>
                <Button variant="primary" type="submit" disabled={loading}>{loading ? t('Saving...') : assignment ? t('Update Shift Assignment') : t('Create Shift Assignment')}</Button>
            </div>
        </form>
    );
}
