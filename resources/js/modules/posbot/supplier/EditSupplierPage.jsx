import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, useT, Button, FormContainer, FormSection, FormLabel } from '../../../components/shared';
import { User, Building2, Save } from 'lucide-react';

const emptyForm = {
    name: '',
    code: '',
    type: 'business',
    contact_person: '',
    email: '',
    phone: '',
    alt_phone: '',
    website: '',
    tax_number: '',
    registration_number: '',
    address: '',
    city: '',
    state: '',
    postal_code: '',
    country: '',
    opening_balance: 0,
    bank_name: '',
    bank_account: '',
    lead_time_days: '',
    payment_terms: '',
    notes: '',
    is_active: true,
};

export default function EditSupplierPage({ supplierId, onCancel }) {
    const [form, setForm] = useState(emptyForm);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    useEffect(() => {
        if (!supplierId) return;
        axios
            .get(`api/suppliers/${supplierId}`)
            .then((res) => {
                const s = res.data.data;
                setForm({
                    name: s.name || '',
                    code: s.code || '',
                    type: s.type || 'business',
                    contact_person: s.contact_person || '',
                    email: s.email || '',
                    phone: s.phone || '',
                    alt_phone: s.alt_phone || '',
                    website: s.website || '',
                    tax_number: s.tax_number || '',
                    registration_number: s.registration_number || '',
                    address: s.address || '',
                    city: s.city || '',
                    state: s.state || '',
                    postal_code: s.postal_code || '',
                    country: s.country || '',
                    opening_balance: s.opening_balance ?? 0,
                    bank_name: s.bank_name || '',
                    bank_account: s.bank_account || '',
                    lead_time_days: s.lead_time_days ?? '',
                    payment_terms: s.payment_terms || '',
                    notes: s.notes || '',
                    is_active: s.is_active ?? true,
                });
            })
            .catch(() => toast.error(t('Failed to load supplier')))
            .finally(() => setLoading(false));
    }, [supplierId]);

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Supplier name is required'));
            return;
        }
        setSaving(true);
        try {
            await axios.put(`api/suppliers/${supplierId}`, form);
            toast.success(t('Supplier updated successfully'));
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update supplier'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('Edit Supplier')}
            description={t('Update supplier information.')}
            onBack={onCancel}
            backLabel={t('Back to Suppliers')}
            loading={loading}
        >
            <form onSubmit={handleSave} className="space-y-6">
                <FormSection title={t('Supplier Information')}>
                    <div>
                        <FormLabel>Supplier Name *</FormLabel>
                        <input type="text" required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. ABC Distributors')} />
                    </div>
                    <div>
                        <FormLabel>{t('Code')}</FormLabel>
                        <input type="text" value={form.code || '—'} readOnly
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Supplier Type')}</FormLabel>
                        <div className="grid grid-cols-2 gap-3 mt-2">
                            {[{ value: 'individual', label: t('Individual'), icon: User }, { value: 'business', label: t('Business'), icon: Building2 }].map((opt) => {
                                const Icon = opt.icon;
                                const selected = form.type === opt.value;
                                return (
                                    <button key={opt.value} type="button" onClick={() => setForm({ ...form, type: opt.value })}
                                        className={`flex items-center justify-center gap-2 px-3 py-2.5 rounded-lg border-2 transition-all text-sm ${selected ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400 hover:border-slate-300'}`}>
                                        <Icon className="w-4 h-4" />
                                        {t(opt.label)}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                    <div>
                        <FormLabel>{t('Contact Person')}</FormLabel>
                        <input type="text" value={form.contact_person} onChange={(e) => setForm({ ...form, contact_person: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. Jane Smith')} />
                    </div>
                    <div>
                        <FormLabel>{t('Website')}</FormLabel>
                        <input type="text" value={form.website} onChange={(e) => setForm({ ...form, website: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. https://example.com')} />
                    </div>
                    <div>
                        <FormLabel>{t('Tax Number')}</FormLabel>
                        <input type="text" value={form.tax_number} onChange={(e) => setForm({ ...form, tax_number: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. TAX123456')} />
                    </div>
                    <div>
                        <FormLabel>{t('Registration Number')}</FormLabel>
                        <input type="text" value={form.registration_number} onChange={(e) => setForm({ ...form, registration_number: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. REG789')} />
                    </div>
                </FormSection>

                <FormSection title={t('Contact Details')}>
                    <div>
                        <FormLabel>{t('Email')}</FormLabel>
                        <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. sales@example.com')} />
                    </div>
                    <div>
                        <FormLabel>{t('Phone')}</FormLabel>
                        <input type="text" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. +1 555-0100')} />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Address')}</FormLabel>
                        <textarea rows="2" value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('Street address...')} />
                    </div>
                    <div>
                        <FormLabel>{t('City')}</FormLabel>
                        <input type="text" value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>{t('State')}</FormLabel>
                        <input type="text" value={form.state} onChange={(e) => setForm({ ...form, state: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>{t('Postal Code')}</FormLabel>
                        <input type="text" value={form.postal_code} onChange={(e) => setForm({ ...form, postal_code: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>{t('Country')}</FormLabel>
                        <input type="text" value={form.country} onChange={(e) => setForm({ ...form, country: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                </FormSection>

                <FormSection title={t('Financial & Operations')}>
                    <div>
                        <FormLabel>{t('Opening Balance')}</FormLabel>
                        <input type="number" step="any" value={form.opening_balance} onChange={(e) => setForm({ ...form, opening_balance: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>{t('Bank Name')}</FormLabel>
                        <input type="text" value={form.bank_name} onChange={(e) => setForm({ ...form, bank_name: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. Chase Bank')} />
                    </div>
                    <div>
                        <FormLabel>{t('Bank Account')}</FormLabel>
                        <input type="text" value={form.bank_account} onChange={(e) => setForm({ ...form, bank_account: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. 1234567890')} />
                    </div>
                    <div>
                        <FormLabel>{t('Lead Time (Days)')}</FormLabel>
                        <input type="number" min="0" value={form.lead_time_days} onChange={(e) => setForm({ ...form, lead_time_days: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. 7')} />
                    </div>
                    <div>
                        <FormLabel>{t('Payment Terms')}</FormLabel>
                        <input type="text" value={form.payment_terms} onChange={(e) => setForm({ ...form, payment_terms: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('e.g. Net 30')} />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Notes')}</FormLabel>
                        <textarea rows="2" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder={t('Internal notes...')} />
                    </div>
                    <div className="sm:col-span-2">
                        <div className="flex items-center gap-3">
                            <input type="checkbox" id="sup_active_edit" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                            <label htmlFor="sup_active_edit" className="text-sm text-slate-700 dark:text-slate-300">{t('Active')}</label>
                        </div>
                    </div>
                </FormSection>

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                    <Button type="button" variant="danger_outline" onClick={onCancel}>{t('Cancel')}</Button>
                    <Button type="submit" variant="primary" disabled={saving}>
                        <Save className="w-4 h-4 mr-1" />
                        {saving ? t('Saving...') : t('Update Supplier')}
                    </Button>
                </div>
            </form>
        </FormContainer>
    );
}
