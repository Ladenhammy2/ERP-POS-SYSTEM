import React, { useState, useEffect } from 'react';
import { FormLabel, FormSection, AsyncSelect, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function AllowanceForm({ allowance, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        name: '',
        code: '',
        description: '',
        type: 'fixed',
        amount: '',
        percentage: '',
        currency_code: 'USD',
        calculation_base: 'basic_salary',
        status: 'active',
    });

    useEffect(() => {
        if (allowance) {
            setForm({
                name: allowance.name || '',
                code: allowance.code || '',
                description: allowance.description || '',
                type: allowance.type || 'fixed',
                amount: allowance.amount ?? '',
                percentage: allowance.percentage ?? '',
                currency_code: allowance.currency_code || 'USD',
                calculation_base: allowance.calculation_base || 'basic_salary',
                status: allowance.status || 'active',
            });
        }
    }, [allowance]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const payload = { ...form };
        if (form.type === 'fixed') {
            payload.percentage = 0;
        } else {
            payload.amount = 0;
        }
        onSubmit?.(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Basic Information')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Name')}</FormLabel>
                    <input name="name" type="text" value={form.name} onChange={handleChange} required className={inputClass} placeholder={t('e.g. Housing Allowance')} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Code')}</FormLabel>
                    <input name="code" type="text" value={form.code} onChange={handleChange} required className={inputClass} placeholder={t('e.g. HOUSING')} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                    <textarea name="description" value={form.description} onChange={handleChange} rows={2} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Calculation')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Type')}</FormLabel>
                    <select name="type" value={form.type} onChange={handleChange} className={inputClass}>
                        <option value="fixed">{t('Fixed Amount')}</option>
                        <option value="percentage">{t('Percentage')}</option>
                    </select>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Currency')}</FormLabel>
                    <AsyncSelect
                        value={form.currency_code}
                        onChange={(val) => setForm((prev) => ({ ...prev, currency_code: val }))}
                        endpoint="api/currencies/search"
                        resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                        valueKey="code"
                        itemLabel={(c) => c.code || `#${c.id}`}
                        itemSublabel={(c) => c.name || null}
                        placeholder={t('Select currency')}
                    />
                </div>
                {form.type === 'fixed' ? (
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Amount')}</FormLabel>
                        <input name="amount" type="number" step="0.01" min="0" value={form.amount} onChange={handleChange} className={inputClass} placeholder="0.00" />
                    </div>
                ) : (
                    <>
                        <div>
                            <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Percentage (%)')}</FormLabel>
                            <input name="percentage" type="number" step="0.01" min="0" max="100" value={form.percentage} onChange={handleChange} className={inputClass} placeholder="0.00" />
                        </div>
                        <div>
                            <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Calculation Base')}</FormLabel>
                            <select name="calculation_base" value={form.calculation_base} onChange={handleChange} className={inputClass}>
                                <option value="basic_salary">{t('Basic Salary')}</option>
                                <option value="gross_salary">{t('Gross Salary')}</option>
                            </select>
                        </div>
                    </>
                )}
            </FormSection>

            <FormSection title={t('Settings')} columns={1}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Status')}</FormLabel>
                    <select name="status" value={form.status} onChange={handleChange} className={inputClass}>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : allowance ? t('Update Allowance') : t('Create Allowance')}
                </button>
            </div>
        </form>
    );
}
