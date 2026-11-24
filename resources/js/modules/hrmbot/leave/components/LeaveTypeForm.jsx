import React, { useState, useEffect } from 'react';
import { FormLabel, FormSection, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function LeaveTypeForm({ leaveType, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        name: '',
        code: '',
        description: '',
        default_days: '',
        is_paid: true,
        is_carry_forward: false,
        status: 'active',
    });

    useEffect(() => {
        if (leaveType) {
            setForm({
                name: leaveType.name || '',
                code: leaveType.code || '',
                description: leaveType.description || '',
                default_days: leaveType.default_days ?? '',
                is_paid: leaveType.is_paid ?? true,
                is_carry_forward: leaveType.is_carry_forward ?? false,
                status: leaveType.status || 'active',
            });
        }
    }, [leaveType]);

    const handleChange = (e) => {
        const { name, value, type, checked } = e.target;
        setForm((prev) => ({ ...prev, [name]: type === 'checkbox' ? checked : value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.(form);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Basic Information')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Name')}</FormLabel>
                    <input name="name" type="text" value={form.name} onChange={handleChange} required className={inputClass} placeholder={t('e.g. Annual Leave')} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Code')}</FormLabel>
                    <input name="code" type="text" value={form.code} onChange={handleChange} required className={inputClass} placeholder={t('e.g. ANNUAL')} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                    <textarea name="description" value={form.description} onChange={handleChange} rows={2} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Configuration')} columns={3}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Default Days')}</FormLabel>
                    <input name="default_days" type="number" step="0.5" min="0" value={form.default_days} onChange={handleChange} className={inputClass} placeholder="0" />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Status')}</FormLabel>
                    <select name="status" value={form.status} onChange={handleChange} className={inputClass}>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </div>
                <div className="flex flex-col justify-end gap-3 pb-1">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" name="is_paid" checked={form.is_paid} onChange={handleChange} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Paid Leave')}
                    </label>
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" name="is_carry_forward" checked={form.is_carry_forward} onChange={handleChange} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Carry Forward')}
                    </label>
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : leaveType ? t('Update Leave Type') : t('Create Leave Type')}
                </button>
            </div>
        </form>
    );
}
