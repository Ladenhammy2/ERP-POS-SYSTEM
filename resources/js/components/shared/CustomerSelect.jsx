import React, { useState, useRef, useEffect } from 'react';
import axios from 'axios';
import { User, UserPlus, X } from 'lucide-react';
import { useToast } from './ToastProvider';
import { useT } from './LocaleProvider';
import AsyncSelect, { invalidateCache } from './AsyncSelect';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const CUSTOMER_ENDPOINT = 'api/customers/search';

// ─── Quick Add Customer Modal ─────────────────────────────────────────
function QuickAddCustomerModal({ isOpen, onClose, initialName, onCreated }) {
    const toast = useToast();
    const t = useT();
    const [form, setForm] = useState({ name: '', phone: '', email: '' });
    const [saving, setSaving] = useState(false);
    const nameRef = useRef(null);

    useEffect(() => {
        if (isOpen) {
            setForm({ name: initialName || '', phone: '', email: '' });
            setTimeout(() => nameRef.current?.focus(), 50);
        }
    }, [isOpen, initialName]);

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Customer name is required'));
            return;
        }
        setSaving(true);
        try {
            const res = await axios.post('api/customers', {
                name: form.name.trim(),
                phone: form.phone.trim() || null,
                email: form.email.trim() || null,
                type: 'individual',
                is_active: true,
            });
            toast.success(t('Customer created successfully'));
            invalidateCache(CUSTOMER_ENDPOINT);
            onCreated?.(res.data.data);
            onClose?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to create customer'));
        } finally {
            setSaving(false);
        }
    };

    if (!isOpen) return null;

    return (
        <div
            className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
            onClick={(e) => { if (e.target === e.currentTarget) onClose?.(); }}
        >
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                <div className="flex items-center gap-3 px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <UserPlus className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div className="flex-1">
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-white">{t('Add New Customer')}</h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400">{t('A customer code will be generated automatically.')}</p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="p-1.5 rounded-lg text-slate-400 dark:text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                <form onSubmit={handleSubmit} className="px-6 py-5 space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                            {t('Customer Name')} <span className="text-red-500">*</span>
                        </label>
                        <input
                            ref={nameRef}
                            type="text"
                            value={form.name}
                            onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))}
                            className={inputClass}
                            placeholder={t('Enter customer name')}
                            required
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Phone')}</label>
                        <input
                            type="tel"
                            value={form.phone}
                            onChange={(e) => setForm((p) => ({ ...p, phone: e.target.value }))}
                            className={inputClass}
                            placeholder={t('Enter phone number')}
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Email')}</label>
                        <input
                            type="email"
                            value={form.email}
                            onChange={(e) => setForm((p) => ({ ...p, email: e.target.value }))}
                            className={inputClass}
                            placeholder={t('Enter email address')}
                        />
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            type="submit"
                            disabled={saving}
                            className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition inline-flex items-center gap-2"
                        >
                            {saving ? (
                                <>
                                    <div className="w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin" />
                                    {t('Saving...')}
                                </>
                            ) : (
                                <>
                                    <UserPlus className="w-4 h-4" /> {t('Add Customer')}
                                </>
                            )}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

// ─── Main component (thin wrapper around AsyncSelect) ─────────────────
export default function CustomerSelect({
    value,
    onChange,
    placeholder = 'Search customer...',
    className = '',
    disabled = false,
    valueKey = 'name',
    allowAdd = true,
    endpoint = CUSTOMER_ENDPOINT,
    resolveEndpoint,
}) {
    const [showAddModal, setShowAddModal] = useState(false);
    const [pendingSearch, setPendingSearch] = useState('');

    const handleAdd = (searchTerm) => {
        setPendingSearch(searchTerm);
        setShowAddModal(true);
    };

    const handleCustomerCreated = (customer) => {
        const val = valueKey === 'id' ? String(customer.id) : customer.name;
        onChange?.(val, customer);
    };

    return (
        <>
            <AsyncSelect
                value={value}
                onChange={onChange}
                endpoint={endpoint}
                resolveEndpoint={resolveEndpoint || ((id) => `api/customers/${id}`)}
                valueKey={valueKey}
                itemLabel={(c) => c.name || c.label || `#${c.id}`}
                itemSublabel={(c) => [c.code, c.phone].filter(Boolean).join(' · ') || null}
                icon={User}
                placeholder={placeholder}
                className={className}
                disabled={disabled}
                allowAdd={allowAdd}
                addLabel="Add new customer"
                onAdd={handleAdd}
            />
            <QuickAddCustomerModal
                isOpen={showAddModal}
                onClose={() => setShowAddModal(false)}
                initialName={pendingSearch}
                onCreated={handleCustomerCreated}
            />
        </>
    );
}
