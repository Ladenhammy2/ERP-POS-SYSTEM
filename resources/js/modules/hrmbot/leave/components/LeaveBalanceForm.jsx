import React, { useState, useEffect } from 'react';
import { FormLabel, FormSection, AsyncSelect, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function LeaveBalanceForm({ balance, employees, onSubmit, onCancel, loading }) {
    const t = useT();
    const currentYear = new Date().getFullYear();
    const [form, setForm] = useState({
        employee_id: '',
        leave_type_id: '',
        year: String(currentYear),
        allocated_days: '',
        carried_forward_days: '',
    });

    useEffect(() => {
        if (balance) {
            setForm({
                employee_id: String(balance.employee_id || ''),
                leave_type_id: String(balance.leave_type_id || ''),
                year: String(balance.year || currentYear),
                allocated_days: balance.allocated_days ?? '',
                carried_forward_days: balance.carried_forward_days ?? '',
            });
        }
    }, [balance]);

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
            <FormSection title={t('Allocation')} columns={2}>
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
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Leave Type')}</FormLabel>
                    <AsyncSelect
                        value={form.leave_type_id}
                        onChange={(val, item) => { setForm((prev) => ({ ...prev, leave_type_id: val, allocated_days: item && item.default_days != null ? String(item.default_days) : prev.allocated_days })); }}
                        endpoint="api/leave-types/search"
                        resolveEndpoint={(id) => `api/leave-types/${id}`}
                        valueKey="id"
                        itemLabel={(lt) => lt.name || `#${lt.id}`}
                        itemSublabel={(lt) => [lt.code, lt.default_days != null ? t('{d} days', { d: parseFloat(lt.default_days).toFixed(1) }) : null].filter(Boolean).join(' · ') || null}
                        placeholder={t('Select leave type')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Balance Details')} columns={3}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Year')}</FormLabel>
                    <input name="year" type="number" min="2000" max="2100" value={form.year} onChange={handleChange} required className={inputClass} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Allocated Days')}</FormLabel>
                    <input name="allocated_days" type="number" step="0.5" min="0" value={form.allocated_days} onChange={handleChange} required className={inputClass} placeholder="0" />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Carried Forward')}</FormLabel>
                    <input name="carried_forward_days" type="number" step="0.5" min="0" value={form.carried_forward_days} onChange={handleChange} className={inputClass} placeholder="0" />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : balance ? t('Update Leave Balance') : t('Create Leave Balance')}
                </button>
            </div>
        </form>
    );
}
