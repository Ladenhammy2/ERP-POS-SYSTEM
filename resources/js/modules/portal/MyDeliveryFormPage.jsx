import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import Button from '../../components/shared/Button';
import SignaturePad from '../../components/shared/SignaturePad';
import { FormContainer, FormSection, FormLabel, DateChooser, useCurrencyFormatter, useCompanySettings, useDateFormatter } from '../../components/shared';
import { Save, Send } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function MyDeliveryFormPage({ deliveryId, onBack, currentUser }) {
    const { settings } = useCompanySettings();
    const { formatCurrency, precision } = useCurrencyFormatter();
    const { toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const [form, setForm] = useState({
        title: 'Custom Customer Delivery',
        description: '',
        pickup_location: 'KonyoKonyo, Opposite Mahad Mosque',
        pickup_contact_name: 'Hayat Pharma',
        pickup_contact_phone: '+211926004655',
        delivery_location: '',
        delivery_contact_name: '',
        delivery_contact_phone: '',
        priority: 'medium',
        requested_date: toDateInputValue(new Date()),
        cost: '',
        cost_currency: currencyCode,
        invoice_number: '',
        invoice_total: '',
        requested_by: currentUser || '',
        signature: '',
        notes: '',
    });
    const [loading, setLoading] = useState(!!deliveryId);
    const [saving, setSaving] = useState(false);
    const [submitLoading, setSubmitLoading] = useState(false);
    const toast = useToast();

    useEffect(() => {
        if (!deliveryId) {
            setLoading(false);
            return;
        }
        setLoading(true);
        axios.get(`api/self/deliveries/${deliveryId}`)
            .then((res) => {
                const d = res.data.data;
                setForm({
                    title: d.title || '',
                    description: d.description || '',
                    pickup_location: d.pickup_location || '',
                    pickup_contact_name: d.pickup_contact_name || '',
                    pickup_contact_phone: d.pickup_contact_phone || '',
                    delivery_location: d.delivery_location || '',
                    delivery_contact_name: d.delivery_contact_name || '',
                    delivery_contact_phone: d.delivery_contact_phone || '',
                    priority: d.priority || 'medium',
                    requested_date: d.requested_date ? toDateInputValue(d.requested_date) : '',
                    cost: d.cost !== null && d.cost !== undefined ? d.cost : '',
                    cost_currency: d.cost_currency || currencyCode,
                    invoice_number: d.invoice_number || '',
                    invoice_total: d.invoice_total !== null && d.invoice_total !== undefined ? d.invoice_total : '',
                    requested_by: d.requested_by || currentUser || '',
                    signature: d.signature || '',
                    notes: d.notes || '',
                });
            })
            .catch(() => toast.error('Failed to load delivery'))
            .finally(() => setLoading(false));
    }, [deliveryId]);

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const buildPayload = () => {
        const payload = { ...form };
        // Always use the company default currency.
        payload.cost_currency = currencyCode || payload.cost_currency;
        if (payload.cost === '' || payload.cost === null) {
            payload.cost = null;
        }
        if (payload.invoice_total === '' || payload.invoice_total === null) {
            payload.invoice_total = null;
        }
        return payload;
    };

    const handleSaveDraft = async () => {
        if (!form.pickup_location || !form.delivery_location || !form.requested_date) {
            toast.error('Please fill in all required fields');
            return;
        }
        setSaving(true);
        try {
            const payload = buildPayload();
            if (deliveryId) {
                await axios.put(`api/self/deliveries/${deliveryId}`, payload);
                toast.success('Delivery updated');
            } else {
                await axios.post('api/self/deliveries', payload);
                toast.success('Delivery request created');
            }
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save');
        } finally {
            setSaving(false);
        }
    };

    const handleSubmitApproval = async () => {
        if (!deliveryId) return;
        setSubmitLoading(true);
        try {
            await axios.post(`api/self/deliveries/${deliveryId}/submit-approval`);
            toast.success('Delivery submitted for approval');
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit');
        } finally {
            setSubmitLoading(false);
        }
    };

    const handleSaveAndSubmit = async () => {
        if (!form.pickup_location || !form.delivery_location || !form.requested_date) {
            toast.error('Please fill in all required fields');
            return;
        }
        setSubmitLoading(true);
        try {
            const payload = buildPayload();
            let savedId = deliveryId;
            if (deliveryId) {
                const res = await axios.put(`api/self/deliveries/${deliveryId}`, payload);
                savedId = res.data.data.id;
            } else {
                const res = await axios.post('api/self/deliveries', payload);
                savedId = res.data.data.id;
            }
            await axios.post(`api/self/deliveries/${savedId}/submit-approval`);
            toast.success('Delivery saved and submitted for approval');
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save and submit');
        } finally {
            setSubmitLoading(false);
        }
    };

    return (
        <FormContainer
            title={deliveryId ? 'Edit Delivery Request' : 'New Delivery Request'}
            description="Fill in the delivery details below."
            onBack={onBack}
            backLabel="Back to My Deliveries"
            loading={loading}
        >
            <div className="space-y-4">
                <FormSection title="General Information" columns={2}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Title</FormLabel>
                        <input type="text" value={form.title} onChange={(e) => handleChange('title', e.target.value)} className={inputClass} placeholder="e.g. Document delivery to client" />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Priority</FormLabel>
                        <select value={form.priority} onChange={(e) => handleChange('priority', e.target.value)} className={inputClass}>
                            <option value="low">Low</option>
                            <option value="medium">Medium</option>
                            <option value="high">High</option>
                        </select>
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Description</FormLabel>
                        <textarea value={form.description} onChange={(e) => handleChange('description', e.target.value)} rows={2} className={inputClass} placeholder="What is being delivered?" />
                    </div>
                </FormSection>

                <FormSection title="Pickup Details" columns={2}>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Pickup Location *</FormLabel>
                        <input type="text" value={form.pickup_location} onChange={(e) => handleChange('pickup_location', e.target.value)} className={inputClass} placeholder="Pickup address" />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Pickup Contact Name</FormLabel>
                        <input type="text" value={form.pickup_contact_name} onChange={(e) => handleChange('pickup_contact_name', e.target.value)} className={inputClass} />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Pickup Contact Phone</FormLabel>
                        <input type="text" value={form.pickup_contact_phone} onChange={(e) => handleChange('pickup_contact_phone', e.target.value)} className={inputClass} />
                    </div>
                </FormSection>

                <FormSection title="Delivery Details" columns={2}>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Delivery Location *</FormLabel>
                        <input type="text" value={form.delivery_location} onChange={(e) => handleChange('delivery_location', e.target.value)} className={inputClass} placeholder="Delivery address" />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Delivery Contact Name</FormLabel>
                        <input type="text" value={form.delivery_contact_name} onChange={(e) => handleChange('delivery_contact_name', e.target.value)} className={inputClass} />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Delivery Contact Phone</FormLabel>
                        <input type="text" value={form.delivery_contact_phone} onChange={(e) => handleChange('delivery_contact_phone', e.target.value)} className={inputClass} />
                    </div>
                </FormSection>

                <FormSection title="Schedule & Cost" columns={3}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Requested Date *</FormLabel>
                        <DateChooser
                            name="requested_date"
                            value={form.requested_date}
                            onChange={(val) => handleChange('requested_date', val)}
                            buttonClassName={inputClass}
                        />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Cost (optional)</FormLabel>
                        <div className="relative">
                            {currencyCode && (
                                <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-medium text-gray-400 dark:text-slate-500 pointer-events-none">{currencyCode}</span>
                            )}
                            <input type="number" step={precision ? `0.${'0'.repeat(precision - 1)}1` : 'any'} min="0" value={form.cost} onChange={(e) => handleChange('cost', e.target.value)} className={`${inputClass} ${currencyCode ? 'pl-16' : ''}`} placeholder="0.00" />
                        </div>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Cost Currency</FormLabel>
                        <input type="text" value={currencyCode} readOnly className={`${inputClass} bg-gray-50 dark:bg-slate-800/50 cursor-not-allowed`} />
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Uses the company default currency.</p>
                    </div>
                </FormSection>

                <FormSection title="Invoice & Requester" columns={3}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Invoice Number</FormLabel>
                        <input type="text" value={form.invoice_number} onChange={(e) => handleChange('invoice_number', e.target.value)} className={inputClass} placeholder="e.g. INV-2026-001" />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Invoice Total</FormLabel>
                        <div className="relative">
                            {currencyCode && (
                                <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-medium text-gray-400 dark:text-slate-500 pointer-events-none">{currencyCode}</span>
                            )}
                            <input type="number" step={precision ? `0.${'0'.repeat(precision - 1)}1` : 'any'} min="0" value={form.invoice_total} onChange={(e) => handleChange('invoice_total', e.target.value)} className={`${inputClass} ${currencyCode ? 'pl-16' : ''}`} placeholder="0.00" />
                        </div>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Requested By</FormLabel>
                        <input type="text" value={form.requested_by} onChange={(e) => handleChange('requested_by', e.target.value)} className={`${inputClass} bg-gray-50 dark:bg-slate-800/50`} placeholder="Auto-filled" readOnly />
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Automatically set to your name.</p>
                    </div>
                </FormSection>

                <FormSection title="E-Signature" columns={1}>
                    <div className="sm:col-span-2">
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">Your signature confirming this delivery request.</p>
                        <SignaturePad
                            value={form.signature}
                            onChange={(dataUrl) => handleChange('signature', dataUrl)}
                            label=""
                            height={180}
                        />
                    </div>
                </FormSection>

                <FormSection title="Additional Notes" columns={1}>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Notes</FormLabel>
                        <textarea value={form.notes} onChange={(e) => handleChange('notes', e.target.value)} rows={2} className={inputClass} placeholder="Additional notes..." />
                    </div>
                </FormSection>

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-2">
                    <Button variant="danger_outline" onClick={onBack}>Cancel</Button>
                    <Button variant="secondary" icon={Save} loading={saving} onClick={handleSaveDraft}>
                        {deliveryId ? 'Update Draft Delivery' : 'Create Draft Delivery'}
                    </Button>
                    <Button variant="primary" icon={Send} loading={submitLoading} onClick={handleSaveAndSubmit}>
                        {deliveryId ? 'Update Delivery' : 'Create Delivery'}
                    </Button>
                </div>
            </div>
        </FormContainer>
    );
}
