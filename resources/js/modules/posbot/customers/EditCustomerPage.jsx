import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Button, FormContainer, FormSection, FormLabel } from '../../../components/shared';
import { User, Building2, Save } from 'lucide-react';

const emptyForm = {
    name: '',
    code: '',
    type: 'individual',
    email: '',
    phone: '',
    alt_phone: '',
    tax_number: '',
    registration_number: '',
    address: '',
    city: '',
    state: '',
    postal_code: '',
    country: '',
    opening_balance: 0,
    credit_limit: '',
    payment_terms: '',
    notes: '',
    is_active: true,
};

export default function EditCustomerPage({ customerId, onCancel }) {
    const [form, setForm] = useState(emptyForm);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();

    useEffect(() => {
        if (!customerId) return;
        axios
            .get(`api/customers/${customerId}`)
            .then((res) => {
                const c = res.data.data;
                setForm({
                    name: c.name || '',
                    code: c.code || '',
                    type: c.type || 'individual',
                    email: c.email || '',
                    phone: c.phone || '',
                    alt_phone: c.alt_phone || '',
                    tax_number: c.tax_number || '',
                    registration_number: c.registration_number || '',
                    address: c.address || '',
                    city: c.city || '',
                    state: c.state || '',
                    postal_code: c.postal_code || '',
                    country: c.country || '',
                    opening_balance: c.opening_balance ?? 0,
                    credit_limit: c.credit_limit ?? '',
                    payment_terms: c.payment_terms || '',
                    notes: c.notes || '',
                    is_active: c.is_active ?? true,
                });
            })
            .catch(() => toast.error('Failed to load customer'))
            .finally(() => setLoading(false));
    }, [customerId]);

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error('Customer name is required');
            return;
        }
        setSaving(true);
        try {
            await axios.put(`api/customers/${customerId}`, form);
            toast.success('Customer updated successfully');
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to update customer');
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title="Edit Customer"
            description="Update customer information."
            onBack={onCancel}
            backLabel="Back to Customers"
            loading={loading}
        >
            <form onSubmit={handleSave} className="space-y-6">
                <FormSection title="Customer Information">
                    <div>
                        <FormLabel>Customer Name *</FormLabel>
                        <input type="text" required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. John Doe" />
                    </div>
                    <div>
                        <FormLabel>Code</FormLabel>
                        <input type="text" value={form.code || '—'} readOnly
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Customer Type</FormLabel>
                        <div className="grid grid-cols-2 gap-3 mt-2">
                            {[{ value: 'individual', label: 'Individual', icon: User }, { value: 'business', label: 'Business', icon: Building2 }].map((opt) => {
                                const Icon = opt.icon;
                                const selected = form.type === opt.value;
                                return (
                                    <button key={opt.value} type="button" onClick={() => setForm({ ...form, type: opt.value })}
                                        className={`flex items-center justify-center gap-2 px-3 py-2.5 rounded-lg border-2 transition-all text-sm ${selected ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400 hover:border-slate-300'}`}>
                                        <Icon className="w-4 h-4" />
                                        {opt.label}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                    <div>
                        <FormLabel>Tax Number</FormLabel>
                        <input type="text" value={form.tax_number} onChange={(e) => setForm({ ...form, tax_number: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. TAX123456" />
                    </div>
                    <div>
                        <FormLabel>Registration Number</FormLabel>
                        <input type="text" value={form.registration_number} onChange={(e) => setForm({ ...form, registration_number: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. REG789" />
                    </div>
                </FormSection>

                <FormSection title="Contact Details">
                    <div>
                        <FormLabel>Email</FormLabel>
                        <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. john@example.com" />
                    </div>
                    <div>
                        <FormLabel>Phone</FormLabel>
                        <input type="text" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. +1 555-0100" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Address</FormLabel>
                        <textarea rows="2" value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="Street address..." />
                    </div>
                    <div>
                        <FormLabel>City</FormLabel>
                        <input type="text" value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>State</FormLabel>
                        <input type="text" value={form.state} onChange={(e) => setForm({ ...form, state: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>Postal Code</FormLabel>
                        <input type="text" value={form.postal_code} onChange={(e) => setForm({ ...form, postal_code: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>Country</FormLabel>
                        <input type="text" value={form.country} onChange={(e) => setForm({ ...form, country: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                </FormSection>

                <FormSection title="Financial">
                    <div>
                        <FormLabel>Opening Balance</FormLabel>
                        <input type="number" step="any" value={form.opening_balance} onChange={(e) => setForm({ ...form, opening_balance: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <FormLabel>Credit Limit</FormLabel>
                        <input type="number" step="any" value={form.credit_limit} onChange={(e) => setForm({ ...form, credit_limit: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="0.00" />
                    </div>
                    <div>
                        <FormLabel>Payment Terms</FormLabel>
                        <input type="text" value={form.payment_terms} onChange={(e) => setForm({ ...form, payment_terms: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="e.g. Net 30" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Notes</FormLabel>
                        <textarea rows="2" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="Internal notes..." />
                    </div>
                    <div className="sm:col-span-2">
                        <div className="flex items-center gap-3">
                            <input type="checkbox" id="cust_active_edit" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                            <label htmlFor="cust_active_edit" className="text-sm text-slate-700 dark:text-slate-300">Active</label>
                        </div>
                    </div>
                </FormSection>

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                    <Button type="button" variant="danger_outline" onClick={onCancel}>Cancel</Button>
                    <Button type="submit" variant="primary" disabled={saving}>
                        <Save className="w-4 h-4 mr-1" />
                        {saving ? 'Saving...' : 'Update Customer'}
                    </Button>
                </div>
            </form>
        </FormContainer>
    );
}
