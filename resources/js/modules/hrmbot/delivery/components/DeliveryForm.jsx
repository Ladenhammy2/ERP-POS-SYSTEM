import React, { useState, useEffect } from 'react';
import Button from '../../../../components/shared/Button';
import SignaturePad from '../../../../components/shared/SignaturePad';
import { FormSection, FormLabel, AsyncSelect, DateChooser, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Save } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function DeliveryForm({ delivery, employees, onSubmit, onCancel, loading, currentUser }) {
    const t = useT();
    const { toDateInputValue } = useDateFormatter();
    const [form, setForm] = useState({
        employee_id: '',
        title: '',
        description: '',
        pickup_location: '',
        pickup_contact_name: '',
        pickup_contact_phone: '',
        delivery_location: '',
        delivery_contact_name: '',
        delivery_contact_phone: '',
        priority: 'medium',
        requested_date: toDateInputValue(new Date()),
        cost: '',
        cost_currency: '',
        invoice_number: '',
        invoice_total: '',
        requested_by: currentUser || '',
        signature: '',
        notes: '',
    });

    useEffect(() => {
        if (delivery) {
            setForm({
                employee_id: delivery.employee_id || '',
                title: delivery.title || '',
                description: delivery.description || '',
                pickup_location: delivery.pickup_location || '',
                pickup_contact_name: delivery.pickup_contact_name || '',
                pickup_contact_phone: delivery.pickup_contact_phone || '',
                delivery_location: delivery.delivery_location || '',
                delivery_contact_name: delivery.delivery_contact_name || '',
                delivery_contact_phone: delivery.delivery_contact_phone || '',
                priority: delivery.priority || 'medium',
                requested_date: delivery.requested_date ? toDateInputValue(delivery.requested_date) : '',
                cost: delivery.cost !== null && delivery.cost !== undefined ? delivery.cost : '',
                cost_currency: delivery.cost_currency || '',
                invoice_number: delivery.invoice_number || '',
                invoice_total: delivery.invoice_total !== null && delivery.invoice_total !== undefined ? delivery.invoice_total : '',
                requested_by: delivery.requested_by || currentUser || '',
                signature: delivery.signature || '',
                notes: delivery.notes || '',
            });
        }
    }, [delivery, currentUser, toDateInputValue]);

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const payload = { ...form };
        if (payload.cost === '' || payload.cost === null) {
            payload.cost = null;
        }
        if (payload.invoice_total === '' || payload.invoice_total === null) {
            payload.invoice_total = null;
        }
        onSubmit(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('General Information')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Employee *</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => handleChange('employee_id', val)}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.employee_number || emp.email || null}
                        placeholder={t('Select employee')}
                        disabled={!!delivery}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Title')}</FormLabel>
                    <input
                        type="text"
                        value={form.title}
                        onChange={(e) => handleChange('title', e.target.value)}
                        className={inputClass}
                        placeholder={t('e.g. Document delivery to client')}
                    />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                    <textarea
                        value={form.description}
                        onChange={(e) => handleChange('description', e.target.value)}
                        rows={2}
                        className={inputClass}
                        placeholder={t('What is being delivered?')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Pickup Details')} columns={2}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Pickup Location *</FormLabel>
                    <input
                        type="text"
                        value={form.pickup_location}
                        onChange={(e) => handleChange('pickup_location', e.target.value)}
                        required
                        className={inputClass}
                        placeholder={t('Pickup address')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Pickup Contact Name')}</FormLabel>
                    <input
                        type="text"
                        value={form.pickup_contact_name}
                        onChange={(e) => handleChange('pickup_contact_name', e.target.value)}
                        className={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Pickup Contact Phone')}</FormLabel>
                    <input
                        type="text"
                        value={form.pickup_contact_phone}
                        onChange={(e) => handleChange('pickup_contact_phone', e.target.value)}
                        className={inputClass}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Delivery Details')} columns={2}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Delivery Location *</FormLabel>
                    <input
                        type="text"
                        value={form.delivery_location}
                        onChange={(e) => handleChange('delivery_location', e.target.value)}
                        required
                        className={inputClass}
                        placeholder={t('Delivery address')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Delivery Contact Name')}</FormLabel>
                    <input
                        type="text"
                        value={form.delivery_contact_name}
                        onChange={(e) => handleChange('delivery_contact_name', e.target.value)}
                        className={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Delivery Contact Phone')}</FormLabel>
                    <input
                        type="text"
                        value={form.delivery_contact_phone}
                        onChange={(e) => handleChange('delivery_contact_phone', e.target.value)}
                        className={inputClass}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Schedule & Cost')} columns={3}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Priority')}</FormLabel>
                    <select
                        value={form.priority}
                        onChange={(e) => handleChange('priority', e.target.value)}
                        className={inputClass}
                    >
                        <option value="low">{t('Low')}</option>
                        <option value="medium">{t('Medium')}</option>
                        <option value="high">{t('High')}</option>
                    </select>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Requested Date *</FormLabel>
                    <DateChooser
                        name="requested_date"
                        value={form.requested_date}
                        onChange={(value) => handleChange('requested_date', value)}
                        required
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Cost (optional)')}</FormLabel>
                    <input
                        type="number"
                        step="any"
                        min="0"
                        value={form.cost}
                        onChange={(e) => handleChange('cost', e.target.value)}
                        className={inputClass}
                        placeholder="0.00"
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Cost Currency (optional)')}</FormLabel>
                    <AsyncSelect
                        value={form.cost_currency}
                        onChange={(val) => handleChange('cost_currency', val)}
                        endpoint="api/currencies/search"
                        resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                        valueKey="code"
                        itemLabel={(c) => c.code || `#${c.id}`}
                        itemSublabel={(c) => c.name || null}
                        placeholder={t('Select currency')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Invoice & Requester')} columns={3}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Invoice Number')}</FormLabel>
                    <input
                        type="text"
                        value={form.invoice_number}
                        onChange={(e) => handleChange('invoice_number', e.target.value)}
                        className={inputClass}
                        placeholder={t('e.g. INV-2026-001')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Invoice Total')}</FormLabel>
                    <input
                        type="number"
                        step="any"
                        min="0"
                        value={form.invoice_total}
                        onChange={(e) => handleChange('invoice_total', e.target.value)}
                        className={inputClass}
                        placeholder="0.00"
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Requested By')}</FormLabel>
                    <input
                        type="text"
                        value={form.requested_by}
                        onChange={(e) => handleChange('requested_by', e.target.value)}
                        className={`${inputClass} bg-gray-50 dark:bg-slate-800/50`}
                        placeholder={t('Auto-filled from logged in user')}
                        readOnly
                    />
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Automatically set to the logged-in user.')}</p>
                </div>
            </FormSection>

            <FormSection title={t('E-Signature')} columns={1}>
                <div className="sm:col-span-2">
                    <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">{t('The requester\'s signature confirming this delivery request.')}</p>
                    <SignaturePad
                        value={form.signature}
                        onChange={(dataUrl) => handleChange('signature', dataUrl)}
                        label=""
                        height={180}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Additional Notes')} columns={1}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Notes')}</FormLabel>
                    <textarea
                        value={form.notes}
                        onChange={(e) => handleChange('notes', e.target.value)}
                        rows={2}
                        className={inputClass}
                        placeholder={t('Additional notes...')}
                    />
                </div>
            </FormSection>

            <div className="flex items-center gap-3 pt-2">
                <Button type="submit" variant="primary" icon={Save} loading={loading}>
                    {delivery ? t('Update Delivery') : t('Create Delivery')}
                </Button>
                <Button type="button" variant="danger_outline" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
            </div>
        </form>
    );
}
