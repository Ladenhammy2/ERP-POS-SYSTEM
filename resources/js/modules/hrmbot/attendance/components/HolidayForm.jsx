import React, { useState } from 'react';
import { FormContainer, FormLabel, Button, DateChooser, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';

export default function HolidayForm({ holiday = null, onSubmit, onCancel, loading = false }) {
    const t = useT();
    const { toDateInputValue } = useDateFormatter();
    const [form, setForm] = useState({
        name: holiday?.name || '',
        holiday_date: holiday?.holiday_date || toDateInputValue(new Date()),
        is_recurring: holiday?.is_recurring || false,
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit(form);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormContainer>
                <div>
                    <FormLabel required>{t('Holiday Name')}</FormLabel>
                    <input
                        type="text"
                        value={form.name}
                        onChange={(e) => handleChange('name', e.target.value)}
                        required
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        placeholder={t('e.g. New Year\'s Day')}
                    />
                </div>

                <div>
                    <FormLabel required>{t('Date')}</FormLabel>
                    <DateChooser
                        name="holiday_date"
                        value={form.holiday_date}
                        onChange={(value) => handleChange('holiday_date', value)}
                        required
                        buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                    />
                </div>

                <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400">
                    <input
                        type="checkbox"
                        checked={form.is_recurring}
                        onChange={(e) => handleChange('is_recurring', e.target.checked)}
                        className="w-4 h-4 rounded text-teal-600 focus:ring-teal-500"
                    />
                    {t('Recurring annually')}
                </label>
            </FormContainer>

            <div className="flex justify-end gap-3 pt-2">
                <Button variant="danger_outline" onClick={onCancel} type="button">{t('Cancel')}</Button>
                <Button variant="primary" type="submit" disabled={loading}>{loading ? t('Saving...') : holiday ? t('Update Holiday') : t('Create Holiday')}</Button>
            </div>
        </form>
    );
}
