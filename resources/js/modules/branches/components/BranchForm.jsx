import React, { useState } from 'react';
import Button from '../../../components/shared/Button';
import { FormSection, FormLabel, useT } from '../../../components/shared';

export default function BranchForm({ branch, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        name: branch?.name || '',
        code: branch?.code || '',
        email: branch?.email || '',
        phone: branch?.phone || '',
        address: branch?.address || '',
        city: branch?.city || '',
        state: branch?.state || '',
        postal_code: branch?.postal_code || '',
        country: branch?.country || '',
        is_head_office: branch?.is_head_office || false,
        is_active: branch?.is_active ?? true,
        description: branch?.description || '',
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit(form);
    };

    const inputClass = 'w-full px-3 py-2 text-sm bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 border border-gray-300 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-[#00b4a0] focus:border-[#00b4a0] outline-none';
    const labelClass = 'block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1';

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            <FormSection title={t('Branch Information')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('Name')}</FormLabel>
                        <input
                            type="text"
                            value={form.name}
                            onChange={(e) => handleChange('name', e.target.value)}
                            className={inputClass}
                            placeholder={t('e.g. Downtown Store')}
                            required
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Branch Code')}</FormLabel>
                        <input
                            type="text"
                            value={form.code}
                            onChange={(e) => handleChange('code', e.target.value)}
                            className={inputClass}
                            placeholder={t('e.g. BR-001')}
                        />
                    </div>
                </div>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Email')}</FormLabel>
                        <input
                            type="email"
                            value={form.email}
                            onChange={(e) => handleChange('email', e.target.value)}
                            className={inputClass}
                            placeholder={t('branch@example.com')}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Phone')}</FormLabel>
                        <input
                            type="text"
                            value={form.phone}
                            onChange={(e) => handleChange('phone', e.target.value)}
                            className={inputClass}
                            placeholder={t('+1234567890')}
                        />
                    </div>
                </div>
            </FormSection>

            <FormSection title={t('Address')}>
                <div>
                    <FormLabel>{t('Street Address')}</FormLabel>
                    <textarea
                        value={form.address}
                        onChange={(e) => handleChange('address', e.target.value)}
                        className={inputClass}
                        rows={2}
                        placeholder={t('123 Main Street')}
                    />
                </div>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <FormLabel>{t('City')}</FormLabel>
                        <input
                            type="text"
                            value={form.city}
                            onChange={(e) => handleChange('city', e.target.value)}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('State / Province')}</FormLabel>
                        <input
                            type="text"
                            value={form.state}
                            onChange={(e) => handleChange('state', e.target.value)}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Postal Code')}</FormLabel>
                        <input
                            type="text"
                            value={form.postal_code}
                            onChange={(e) => handleChange('postal_code', e.target.value)}
                            className={inputClass}
                        />
                    </div>
                </div>
                <div>
                    <FormLabel>{t('Country')}</FormLabel>
                    <input
                        type="text"
                        value={form.country}
                        onChange={(e) => handleChange('country', e.target.value)}
                        className={inputClass}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Settings')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div className="flex items-center gap-3">
                        <input
                            type="checkbox"
                            id="is_head_office"
                            checked={form.is_head_office}
                            onChange={(e) => handleChange('is_head_office', e.target.checked)}
                            className="w-4 h-4 rounded border-gray-300 dark:border-slate-600 text-[#00b4a0] focus:ring-[#00b4a0]"
                        />
                        <label htmlFor="is_head_office" className={labelClass}>
                            {t('Head Office')}
                        </label>
                    </div>
                    <div className="flex items-center gap-3">
                        <input
                            type="checkbox"
                            id="is_active"
                            checked={form.is_active}
                            onChange={(e) => handleChange('is_active', e.target.checked)}
                            className="w-4 h-4 rounded border-gray-300 dark:border-slate-600 text-[#00b4a0] focus:ring-[#00b4a0]"
                        />
                        <label htmlFor="is_active" className={labelClass}>
                            {t('Active')}
                        </label>
                    </div>
                </div>
                <div>
                    <FormLabel>{t('Description')}</FormLabel>
                    <textarea
                        value={form.description}
                        onChange={(e) => handleChange('description', e.target.value)}
                        className={inputClass}
                        rows={3}
                        placeholder={t('Optional notes about this branch')}
                    />
                </div>
            </FormSection>

            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-gray-200 dark:border-slate-700">
                <Button type="button" variant="danger_outline" onClick={onCancel} disabled={loading}>
                    {t('Cancel')}
                </Button>
                <Button type="submit" variant="primary" disabled={loading}>
                    {loading ? t('Saving...') : branch ? t('Update Branch') : t('Create Branch')}
                </Button>
            </div>
        </form>
    );
}
