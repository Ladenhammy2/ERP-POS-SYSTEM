import React from 'react';
import { FormLabel, DateChooser, useT } from '../../../../components/shared';

export default function PayrollPeriodForm({ period, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = React.useState({
        name: '',
        start_date: '',
        end_date: '',
        status: 'active',
    });

    React.useEffect(() => {
        if (period) {
            setForm({
                name: period.name || '',
                start_date: period.start_date || '',
                end_date: period.end_date || '',
                status: period.status || 'active',
            });
        } else {
            setForm({ name: '', start_date: '', end_date: '', status: 'active' });
        }
    }, [period]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.(form);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Name')}</FormLabel>
                <input
                    name="name"
                    type="text"
                    value={form.name}
                    onChange={handleChange}
                    required
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                />
            </div>

            <div className="grid grid-cols-2 gap-4">
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Start Date')}</FormLabel>
                    <DateChooser
                        name="start_date"
                        value={form.start_date}
                        onChange={(value) => handleChange({ target: { name: 'start_date', value } })}
                        required
                        buttonClassName="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    />
                </div>

                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('End Date')}</FormLabel>
                    <DateChooser
                        name="end_date"
                        value={form.end_date}
                        onChange={(value) => handleChange({ target: { name: 'end_date', value } })}
                        required
                        minDate={form.start_date || ''}
                        buttonClassName="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    />
                </div>
            </div>

            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Status')}</FormLabel>
                <select
                    name="status"
                    value={form.status}
                    onChange={handleChange}
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                >
                    <option value="active">{t('Active')}</option>
                    <option value="inactive">{t('Inactive')}</option>
                </select>
            </div>

            <div className="flex justify-end gap-3 pt-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                >
                    {t('Cancel')}
                </button>
                <button
                    type="submit"
                    disabled={loading}
                    className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                >
                    {loading ? t('Saving...') : period ? t('Update Payroll Period') : t('Create Payroll Period')}
                </button>
            </div>
        </form>
    );
}
