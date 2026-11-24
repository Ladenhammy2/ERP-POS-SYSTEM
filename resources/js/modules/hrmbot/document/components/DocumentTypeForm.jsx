import React, { useState, useEffect } from 'react';
import Button from '../../../../components/shared/Button';
import { FormSection, FormLabel, useT } from '../../../../components/shared';
import { Save } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const categories = ['identity', 'employment', 'education', 'tax', 'payroll', 'compliance', 'medical', 'performance', 'disciplinary', 'training', 'other'];
const employmentTypes = ['full_time', 'part_time', 'contract', 'intern'];
const commonExtensions = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'docx', 'doc', 'xlsx'];

export default function DocumentTypeForm({ type, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        name: '',
        category: 'other',
        description: '',
        is_required: false,
        applicable_employment_types: [],
        allowed_extensions: ['pdf', 'jpg', 'jpeg', 'png'],
        max_file_size_kb: 5120,
        requires_expiry: false,
        expiry_warning_days: 90,
        requires_approval: true,
        allow_replacement: true,
        allow_multiple: false,
        retention_years: '',
        is_active: true,
    });

    useEffect(() => {
        if (type) {
            setForm({
                name: type.name || '',
                category: type.category || 'other',
                description: type.description || '',
                is_required: type.is_required ?? false,
                applicable_employment_types: type.applicable_employment_types || [],
                allowed_extensions: type.allowed_extensions || ['pdf', 'jpg', 'jpeg', 'png'],
                max_file_size_kb: type.max_file_size_kb ?? 5120,
                requires_expiry: type.requires_expiry ?? false,
                expiry_warning_days: type.expiry_warning_days ?? 90,
                requires_approval: type.requires_approval ?? true,
                allow_replacement: type.allow_replacement ?? true,
                allow_multiple: type.allow_multiple ?? false,
                retention_years: type.retention_years ?? '',
                is_active: type.is_active ?? true,
            });
        }
    }, [type]);

    const handleChange = (field, value) => setForm((p) => ({ ...p, [field]: value }));

    const toggleArrayValue = (field, value) => {
        setForm((p) => {
            const arr = p[field] || [];
            return { ...p, [field]: arr.includes(value) ? arr.filter((v) => v !== value) : [...arr, value] };
        });
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const payload = { ...form };
        if (payload.retention_years === '' || payload.retention_years === null) {
            payload.retention_years = null;
        } else {
            payload.retention_years = parseInt(payload.retention_years, 10);
        }
        payload.max_file_size_kb = parseInt(payload.max_file_size_kb, 10) || 5120;
        payload.expiry_warning_days = parseInt(payload.expiry_warning_days, 10) || 90;
        onSubmit(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Basic Information')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Name *</FormLabel>
                    <input type="text" value={form.name} onChange={(e) => handleChange('name', e.target.value)} required className={inputClass} placeholder={t('e.g. Passport')} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Category *</FormLabel>
                    <select value={form.category} onChange={(e) => handleChange('category', e.target.value)} className={inputClass}>
                        {categories.map((c) => <option key={c} value={c}>{t(c.charAt(0).toUpperCase() + c.slice(1))}</option>)}
                    </select>
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                    <textarea value={form.description} onChange={(e) => handleChange('description', e.target.value)} rows={2} className={inputClass} placeholder={t('What is this document type for?')} />
                </div>
            </FormSection>

            <FormSection title={t('File Settings')} columns={2}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Allowed Extensions')}</FormLabel>
                    <div className="flex flex-wrap gap-2">
                        {commonExtensions.map((ext) => (
                            <label key={ext} className="flex items-center gap-1.5 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={(form.allowed_extensions || []).includes(ext)}
                                    onChange={() => toggleArrayValue('allowed_extensions', ext)}
                                    className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                <span className="uppercase">.{ext}</span>
                            </label>
                        ))}
                    </div>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Max File Size (KB)')}</FormLabel>
                    <input type="number" min="1" value={form.max_file_size_kb} onChange={(e) => handleChange('max_file_size_kb', e.target.value)} className={inputClass} />
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{(form.max_file_size_kb / 1024).toFixed(1)} MB</p>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Retention Period (years)')}</FormLabel>
                    <input type="number" min="1" value={form.retention_years} onChange={(e) => handleChange('retention_years', e.target.value)} className={inputClass} placeholder={t('Indefinite')} />
                </div>
            </FormSection>

            <FormSection title={t('Expiration & Approval')} columns={2}>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.requires_expiry} onChange={(e) => handleChange('requires_expiry', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Requires Expiration Date')}
                    </label>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Expiry Warning (days)')}</FormLabel>
                    <input type="number" min="1" value={form.expiry_warning_days} onChange={(e) => handleChange('expiry_warning_days', e.target.value)} className={inputClass} disabled={!form.requires_expiry} />
                </div>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.requires_approval} onChange={(e) => handleChange('requires_approval', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Requires HR Approval')}
                    </label>
                </div>
            </FormSection>

            <FormSection title={t('Applicability & Behavior')} columns={2}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Applicable Employment Types')}</FormLabel>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mb-2">{t('Leave all unchecked to apply to all employee types.')}</p>
                    <div className="flex flex-wrap gap-4">
                        {employmentTypes.map((et) => (
                            <label key={t} className="flex items-center gap-1.5 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={(form.applicable_employment_types || []).includes(et)}
                                    onChange={() => toggleArrayValue('applicable_employment_types', et)}
                                    className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                <span className="capitalize">{t(et.replace('_', ' '))}</span>
                            </label>
                        ))}
                    </div>
                </div>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.is_required} onChange={(e) => handleChange('is_required', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Required Document')}
                    </label>
                </div>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.allow_replacement} onChange={(e) => handleChange('allow_replacement', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Allow Replacement')}
                    </label>
                </div>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.allow_multiple} onChange={(e) => handleChange('allow_multiple', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Allow Multiple Files')}
                    </label>
                </div>
                <div className="flex items-center pt-6">
                    <label className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 cursor-pointer">
                        <input type="checkbox" checked={form.is_active} onChange={(e) => handleChange('is_active', e.target.checked)} className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Active')}
                    </label>
                </div>
            </FormSection>

            <div className="flex items-center gap-3 pt-2">
                <Button type="submit" variant="primary" icon={Save} loading={loading}>
                    {type ? t('Update Document Type') : t('Create Document Type')}
                </Button>
                <Button type="button" variant="danger_outline" onClick={onCancel}>{t('Cancel')}</Button>
            </div>
        </form>
    );
}
