import React, { useState, useEffect } from 'react';
import { FormLabel, FormSection, AsyncSelect, DateChooser, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function EmployeeDeductionForm({ assignment, employees, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        employee_id: '',
        deduction_id: '',
        amount: '',
        currency_code: '',
        start_date: '',
        end_date: '',
        notes: '',
    });

    useEffect(() => {
        if (assignment) {
            setForm({
                employee_id: assignment.employee_id || '',
                deduction_id: assignment.deduction_id || '',
                amount: assignment.amount ?? '',
                currency_code: assignment.currency_code || '',
                start_date: assignment.start_date || '',
                end_date: assignment.end_date || '',
                notes: assignment.notes || '',
            });
        }
    }, [assignment]);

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
            <FormSection title={t('Assignment')} columns={2}>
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
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Deduction')}</FormLabel>
                    <AsyncSelect
                        value={form.deduction_id}
                        onChange={(val, item) => {
                            setForm((prev) => ({
                                ...prev,
                                deduction_id: val,
                                currency_code: item ? item.currency_code : prev.currency_code,
                                amount: item && prev.amount === '' ? (item.type === 'fixed' ? item.amount : '') : prev.amount,
                            }));
                        }}
                        endpoint="api/deductions/search"
                        resolveEndpoint={(id) => `api/deductions/${id}`}
                        valueKey="id"
                        itemLabel={(d) => d.name || `#${d.id}`}
                        itemSublabel={(d) => [d.code, d.type, d.amount != null ? `${d.amount} ${d.currency_code || ''}`.trim() : null].filter(Boolean).join(' · ') || null}
                        placeholder={t('Select deduction')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Details')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Currency')}</FormLabel>
                    <input
                        type="text"
                        value={form.currency_code || ''}
                        readOnly
                        placeholder={t('Auto from deduction')}
                        className={`${inputClass} bg-gray-100 dark:bg-slate-700/50 cursor-not-allowed text-gray-500 dark:text-slate-400`}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Amount Override')}</FormLabel>
                    <input name="amount" type="number" step="0.01" min="0" value={form.amount} onChange={handleChange} className={inputClass} placeholder={t('Leave blank to use deduction default')} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Start Date')}</FormLabel>
                    <DateChooser
                        name="start_date"
                        value={form.start_date}
                        onChange={(value) => handleChange({ target: { name: 'start_date', value } })}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('End Date')}</FormLabel>
                    <DateChooser
                        name="end_date"
                        value={form.end_date}
                        onChange={(value) => handleChange({ target: { name: 'end_date', value } })}
                        minDate={form.start_date || ''}
                        buttonClassName={inputClass}
                    />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Notes')}</FormLabel>
                    <textarea name="notes" value={form.notes} onChange={handleChange} rows={2} className={inputClass} />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : assignment ? t('Update Deduction Assignment') : t('Create Deduction Assignment')}
                </button>
            </div>
        </form>
    );
}
