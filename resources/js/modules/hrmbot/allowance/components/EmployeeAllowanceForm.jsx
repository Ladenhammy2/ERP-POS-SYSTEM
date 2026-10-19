import React, { useState, useEffect } from 'react';
import { FormLabel, FormSection, AsyncSelect, DateChooser } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function EmployeeAllowanceForm({ assignment, employees, onSubmit, onCancel, loading }) {
    const { toDateInputValue } = useDateFormatter();
    const [form, setForm] = useState({
        employee_id: '',
        allowance_id: '',
        amount: '',
        currency_code: '',
        start_date: '',
        end_date: '',
        recurrence_type: 'forever',
        recurrence_months: '',
        notes: '',
    });

    useEffect(() => {
        if (assignment) {
            setForm({
                employee_id: assignment.employee_id || '',
                allowance_id: assignment.allowance_id || '',
                amount: assignment.amount ?? '',
                currency_code: assignment.currency_code || '',
                start_date: assignment.start_date || '',
                end_date: assignment.end_date || '',
                recurrence_type: assignment.recurrence_type || 'forever',
                recurrence_months: assignment.recurrence_months ?? '',
                notes: assignment.notes || '',
            });
        }
    }, [assignment]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => {
            const next = { ...prev, [name]: value };
            if (name === 'recurrence_type' && value === 'forever') {
                next.end_date = '';
                next.recurrence_months = '';
            }
            if ((name === 'start_date' || name === 'recurrence_months') && next.recurrence_type === 'fixed_period' && next.start_date && next.recurrence_months) {
                const d = new Date(next.start_date);
                d.setMonth(d.getMonth() + parseInt(next.recurrence_months, 10));
                next.end_date = toDateInputValue(d);
            }
            return next;
        });
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const payload = { ...form };
        if (form.recurrence_type === 'forever') {
            payload.recurrence_months = null;
            payload.end_date = null;
        }
        onSubmit?.(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title="Assignment" columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Employee</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => setForm((p) => ({ ...p, employee_id: val }))}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.employee_number || emp.email || null}
                        placeholder="Select employee"
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Allowance</FormLabel>
                    <AsyncSelect
                        value={form.allowance_id}
                        onChange={(val, item) => {
                            setForm((prev) => ({
                                ...prev,
                                allowance_id: val,
                                currency_code: item ? item.currency_code : prev.currency_code,
                                amount: item && prev.amount === '' ? (item.type === 'fixed' ? item.amount : '') : prev.amount,
                                recurrence_type: item ? (item.recurrence_type || 'forever') : prev.recurrence_type,
                                recurrence_months: item ? (item.recurrence_months ?? '') : prev.recurrence_months,
                            }));
                        }}
                        endpoint="api/allowances/search"
                        resolveEndpoint={(id) => `api/allowances/${id}`}
                        valueKey="id"
                        itemLabel={(a) => a.name || `#${a.id}`}
                        itemSublabel={(a) => [a.code, a.type, a.amount != null ? `${a.amount} ${a.currency_code || ''}`.trim() : null].filter(Boolean).join(' · ') || null}
                        placeholder="Select allowance"
                    />
                </div>
            </FormSection>

            <FormSection title="Details" columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Currency</FormLabel>
                    <input
                        type="text"
                        value={form.currency_code || ''}
                        readOnly
                        placeholder="Auto from allowance"
                        className={`${inputClass} bg-gray-100 dark:bg-slate-700/50 cursor-not-allowed text-gray-500 dark:text-slate-400`}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Amount Override</FormLabel>
                    <input name="amount" type="number" step="0.01" min="0" value={form.amount} onChange={handleChange} className={inputClass} placeholder="Leave blank to use allowance default" />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Start Date</FormLabel>
                    <DateChooser
                        name="start_date"
                        value={form.start_date}
                        onChange={(value) => handleChange({ target: { name: 'start_date', value } })}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">End Date</FormLabel>
                    <DateChooser
                        name="end_date"
                        value={form.end_date}
                        onChange={(value) => handleChange({ target: { name: 'end_date', value } })}
                        disabled={form.recurrence_type === 'fixed_period'}
                        minDate={form.start_date || ''}
                        buttonClassName={`${inputClass} ${form.recurrence_type === 'fixed_period' ? 'bg-gray-100 dark:bg-slate-700/50 cursor-not-allowed' : ''}`}
                        placeholder={form.recurrence_type === 'fixed_period' ? 'Auto-calculated' : 'Leave blank for no end'}
                    />
                </div>
            </FormSection>

            <FormSection title="Recurrence" columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Recurrence Type</FormLabel>
                    <select name="recurrence_type" value={form.recurrence_type} onChange={handleChange} className={inputClass}>
                        <option value="forever">Forever (No End)</option>
                        <option value="fixed_period">Fixed Period (Months)</option>
                    </select>
                </div>
                {form.recurrence_type === 'fixed_period' && (
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Duration (months)</FormLabel>
                        <input name="recurrence_months" type="number" min="1" value={form.recurrence_months} onChange={handleChange} required={form.recurrence_type === 'fixed_period'} className={inputClass} placeholder="e.g. 12" />
                    </div>
                )}
            </FormSection>

            <FormSection title="Notes" columns={1}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Notes</FormLabel>
                    <textarea name="notes" value={form.notes} onChange={handleChange} rows={2} className={inputClass} />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    Cancel
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? 'Saving...' : assignment ? 'Update Allowance Assignment' : 'Create Allowance Assignment'}
                </button>
            </div>
        </form>
    );
}
