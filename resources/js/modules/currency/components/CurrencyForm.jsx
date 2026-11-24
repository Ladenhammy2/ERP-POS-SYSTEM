import React, { useEffect, useState } from 'react';
import { FormLabel, useT } from '../../../components/shared';
import Button from '../../../components/shared/Button';

export default function CurrencyForm({ currency, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        code: '',
        name: '',
        symbol: '',
        country: '',
        is_active: true,
    });

    useEffect(() => {
        if (currency) {
            setForm({
                code: currency.code || '',
                name: currency.name || '',
                symbol: currency.symbol || '',
                country: currency.country || '',
                is_active: currency.is_active ?? true,
            });
        }
    }, [currency]);

    const handleChange = (e) => {
        const { name, value, type, checked } = e.target;
        setForm((prev) => ({
            ...prev,
            [name]: type === 'checkbox' ? checked : value,
        }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.(form);
    };

    const inputClass = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none';
    const labelClass = 'block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1';

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div>
                <FormLabel className={labelClass}>{t('Currency Code')}</FormLabel>
                <input
                    name="code"
                    maxLength={3}
                    required
                    value={form.code}
                    onChange={handleChange}
                    disabled={!!currency}
                    className={inputClass}
                    placeholder={t('e.g. USD')}
                />
                {currency && (
                    <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        {t('Code is fixed after creation — it is stored as the reference key on companies and payroll records.')}
                    </p>
                )}
            </div>
            <div>
                <FormLabel className={labelClass}>{t('Currency Name')}</FormLabel>
                <input
                    name="name"
                    required
                    value={form.name}
                    onChange={handleChange}
                    className={inputClass}
                    placeholder={t('e.g. United States Dollar')}
                />
            </div>
            <div>
                <FormLabel className={labelClass}>{t('Symbol')}</FormLabel>
                <input
                    name="symbol"
                    value={form.symbol}
                    onChange={handleChange}
                    className={inputClass}
                    placeholder={t('e.g. $')}
                />
            </div>
            <div>
                <FormLabel className={labelClass}>{t('Country / Region')}</FormLabel>
                <input
                    name="country"
                    value={form.country}
                    onChange={handleChange}
                    className={inputClass}
                    placeholder={t('e.g. United States')}
                />
            </div>
            <div className="flex items-center gap-2">
                <input
                    name="is_active"
                    type="checkbox"
                    checked={form.is_active}
                    onChange={handleChange}
                    className="rounded border-slate-300 dark:border-slate-700 text-indigo-600 focus:ring-indigo-500"
                />
                <FormLabel className="text-sm text-slate-700 dark:text-slate-300">{t('Active')}</FormLabel>
            </div>

            <div className="flex justify-end gap-3 pt-2">
                <Button type="button" variant="danger_outline" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
                <Button type="submit" variant="primary" disabled={loading}>
                    {loading ? t('Saving...') : currency ? t('Update Currency') : t('Create Currency')}
                </Button>
            </div>
        </form>
    );
}
