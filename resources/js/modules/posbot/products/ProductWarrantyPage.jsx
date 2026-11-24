import React, { useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, BRANCH_FILTER, useServerTable, useCurrencyFormatter, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, ShieldCheck, Building2, Store, Sparkles } from 'lucide-react';

const emptyForm = {
    name: '',
    display_name: '',
    type: 'store',
    duration_value: 12,
    duration_unit: 'months',
    coverage_scope: [],
    terms: '',
    pricing_type: 'none',
    pricing_value: '',
    requires_serial: false,
    is_active: true,
    sort_order: 0,
};

const typeOptions = [
    { value: 'manufacturer', label: t('Manufacturer'), icon: Building2, desc: 'Handled directly by vendor' },
    { value: 'store', label: t('Store'), icon: Store, desc: 'Serviced by your business' },
    { value: 'extended', label: t('Extended Protection'), icon: Sparkles, desc: 'Paid add-on at checkout' },
];

const typeBadge = {
    manufacturer: { label: t('Manufacturer'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    store: { label: t('Store'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    extended: { label: t('Extended'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
};

const coverageOptions = [
    { value: 'parts_only', label: t('Parts Only') },
    { value: 'labor_only', label: t('Labor Only') },
    { value: 'full_replacement', label: t('Full Replacement') },
    { value: 'accidental_damage', label: t('Accidental Damage') },
];

const coverageLabels = {
    parts_only: 'Parts',
    labor_only: 'Labor',
    full_replacement: 'Replacement',
    accidental_damage: 'Accidental',
};

function formatDuration(value, unit, t) {
    if (!value) return '—';
    const plural = value !== 1;
    const unitKey = unit === 'days' ? (plural ? 'Days' : 'Day') : unit === 'months' ? (plural ? 'Months' : 'Month') : (plural ? 'Years' : 'Year');
    return t('{n} {unit}', { n: value, unit: t(unitKey) });
}

export default function ProductWarrantyPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();

    const canCreate = permissions.includes('product_warranties.create');
    const canEdit = permissions.includes('product_warranties.edit');
    const canDelete = permissions.includes('product_warranties.delete');

    const table = useServerTable('api/warranty-policies', {
        defaultSort: 'sort_order',
        defaultDir: 'asc',
    });

    const openCreate = () => {
        setEditing(null);
        setForm({ ...emptyForm });
        setModalOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name || '',
            display_name: row.display_name || '',
            type: row.type || 'store',
            duration_value: row.duration_value ?? 12,
            duration_unit: row.duration_unit || 'months',
            coverage_scope: row.coverage_scope || [],
            terms: row.terms || '',
            pricing_type: row.pricing_type || 'none',
            pricing_value: row.pricing_value || '',
            requires_serial: row.requires_serial ?? false,
            is_active: row.is_active ?? true,
            sort_order: row.sort_order ?? 0,
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Policy name is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = { ...form };
            if (payload.pricing_type === 'none') payload.pricing_value = null;
            if (editing) {
                await axios.put(`api/warranty-policies/${editing.id}`, payload);
                toast.success(t('Warranty policy updated successfully'));
            } else {
                await axios.post('api/warranty-policies', payload);
                toast.success(t('Warranty policy created successfully'));
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save warranty policy'));
        } finally {
            setSaving(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/warranty-policies/${itemToDelete.id}`);
            toast.success(t('Warranty policy deleted successfully'));
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete warranty policy'));
        }
    };

    const toggleCoverage = (val) => {
        setForm((f) => {
            const scope = f.coverage_scope || [];
            return {
                ...f,
                coverage_scope: scope.includes(val)
                    ? scope.filter((s) => s !== val)
                    : [...scope, val],
            };
        });
    };

    const columns = [
        {
            key: 'name',
            label: t('Policy Name'),
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                        <ShieldCheck className="w-4 h-4 text-slate-500" />
                    </div>
                    <div>
                        <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                        {row.display_name && row.display_name !== row.name && (
                            <span className="block text-xs text-slate-400 dark:text-slate-500">{row.display_name}</span>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'type',
            label: t('Type'),
            sortable: true,
            render: (row) => {
                const badge = typeBadge[row.type] || typeBadge.store;
                return (
                    <span className={`px-2.5 py-1 rounded-full text-xs font-medium ${badge.cls}`}>
                        {t(badge.label)}
                    </span>
                );
            },
        },
        {
            key: 'duration',
            label: t('Duration'),
            sortable: true,
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-300">
                    {formatDuration(row.duration_value, row.duration_unit, t)}
                </span>
            ),
        },
        {
            key: 'coverage_scope',
            label: t('Coverage'),
            render: (row) => {
                const scope = row.coverage_scope || [];
                if (scope.length === 0) return <span className="text-xs text-slate-400">—</span>;
                return (
                    <div className="flex flex-wrap gap-1">
                        {scope.map((s) => (
                            <span
                                key={s}
                                className="px-2 py-0.5 rounded-md text-xs bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300"
                            >
                                {t(coverageLabels[s] || s)}
                            </span>
                        ))}
                    </div>
                );
            },
        },
        {
            key: 'pricing',
            label: t('Pricing'),
            sortable: true,
            render: (row) => {
                if (!row.pricing_type || row.pricing_type === 'none') {
                    return <span className="text-xs text-slate-400">{t('Free')}</span>;
                }
                if (row.pricing_type === 'fixed') {
                    return <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{formatCurrency(row.pricing_value)}</span>;
                }
                return <span className="text-sm font-medium text-slate-600 dark:text-slate-300">+{row.pricing_value}%</span>;
            },
        },
        {
            key: 'is_active',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span
                    className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                        row.is_active
                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                    }`}
                >
                    {row.is_active ? t('Active') : t('Inactive')}
                </span>
            ),
        },
    ];

    const actions = [
        ...(canEdit ? [{ icon: Pencil, label: t('Edit'), onClick: openEdit }] : []),
        ...(canDelete ? [{ icon: Trash2, label: t('Delete'), onClick: (row) => setItemToDelete(row), danger: true }] : []),
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <ShieldCheck className="w-5 h-5" />
                        {t('Warranty Profiles')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Define warranty periods, terms, and coverage rules for products.')}
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Create Policy')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={actions}
                searchPlaceholder="Search policies..."
                exportFilename="warranty-policies"
                permissions={permissions}
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'type',
                        label: t('Type'),
                        options: typeOptions.map((opt) => ({ value: opt.value, label: opt.label })),
                    },
                    {
                        key: 'is_active',
                        label: t('Status'),
                        options: [
                            { value: '1', label: t('Active') },
                            { value: '0', label: t('Inactive') },
                        ],
                        accessor: (row) => String(row.is_active ? 1 : 0),
                    },
                ]}
            />

            {/* Create / Edit Modal */}
            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit Warranty Policy') : t('Create Warranty Policy')}
                size="2xl"
            >
                <form onSubmit={handleSave} className="space-y-6">
                    {/* Policy Information */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Policy Information')}
                        </h4>
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>Policy Name *</FormLabel>
                                    <input
                                        type="text"
                                        required
                                        value={form.name}
                                        onChange={(e) => setForm({ ...form, name: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. Standard 1-Year Hardware')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>{t('Display Name on Receipt')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.display_name}
                                        onChange={(e) => setForm({ ...form, display_name: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. 12-Month Limited Warranty')}
                                    />
                                </div>
                            </div>

                            {/* Warranty Type */}
                            <div>
                                <FormLabel>{t('Warranty Type')}</FormLabel>
                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 mt-2">
                                    {typeOptions.map((opt) => {
                                        const Icon = opt.icon;
                                        const selected = form.type === opt.value;
                                        return (
                                            <button
                                                key={opt.value}
                                                type="button"
                                                onClick={() => setForm({ ...form, type: opt.value })}
                                                className={`flex flex-col items-center gap-2 p-4 rounded-lg border-2 transition-all text-center ${
                                                    selected
                                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20'
                                                        : 'border-slate-200 dark:border-slate-700 hover:border-slate-300 dark:hover:border-slate-600'
                                                }`}
                                            >
                                                <Icon className={`w-5 h-5 ${selected ? 'text-indigo-500' : 'text-slate-400'}`} />
                                                <span className={`text-xs font-medium ${selected ? 'text-indigo-600 dark:text-indigo-400' : 'text-slate-600 dark:text-slate-400'}`}>
                                                    {t(opt.label)}
                                                </span>
                                                <span className="text-[10px] text-slate-400 dark:text-slate-500 text-center">
                                                    {t(opt.desc)}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>{t('Sort Order')}</FormLabel>
                                    <input
                                        type="number"
                                        min="0"
                                        value={form.sort_order}
                                        onChange={(e) => setForm({ ...form, sort_order: parseInt(e.target.value) || 0 })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                </div>
                                <div className="flex items-center gap-3 pt-6">
                                    <input
                                        type="checkbox"
                                        id="warranty_active"
                                        checked={form.is_active}
                                        onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <label htmlFor="warranty_active" className="text-sm text-slate-700 dark:text-slate-300">
                                        {t('Active')}
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Duration & Coverage */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Duration & Coverage')}
                        </h4>
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>Duration Value *</FormLabel>
                                    <input
                                        type="number"
                                        min="1"
                                        value={form.duration_value}
                                        onChange={(e) => setForm({ ...form, duration_value: parseInt(e.target.value) || 1 })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. 12')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>Duration Unit *</FormLabel>
                                    <select
                                        value={form.duration_unit}
                                        onChange={(e) => setForm({ ...form, duration_unit: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="days">{t('Days')}</option>
                                        <option value="months">{t('Months')}</option>
                                        <option value="years">{t('Years')}</option>
                                    </select>
                                </div>
                            </div>

                            <div>
                                <FormLabel>{t('Coverage Scope')}</FormLabel>
                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-2">
                                    {coverageOptions.map((opt) => {
                                        const checked = (form.coverage_scope || []).includes(opt.value);
                                        return (
                                            <button
                                                key={opt.value}
                                                type="button"
                                                onClick={() => toggleCoverage(opt.value)}
                                                className={`flex items-center justify-center gap-2 px-3 py-2.5 rounded-lg border-2 transition-all text-sm ${
                                                    checked
                                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400'
                                                        : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400 hover:border-slate-300'
                                                }`}
                                            >
                                                {checked && <ShieldCheck className="w-3.5 h-3.5" />}
                                                {t(opt.label)}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Terms & Pricing */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Terms & Pricing')}
                        </h4>
                        <div className="space-y-5">
                            <div>
                                <FormLabel>{t('Terms & Conditions')}</FormLabel>
                                <textarea
                                    rows="4"
                                    value={form.terms}
                                    onChange={(e) => setForm({ ...form, terms: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder={t('Terms printed on receipts or sent via email...')}
                                />
                            </div>

                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>{t('Pricing Type')}</FormLabel>
                                    <select
                                        value={form.pricing_type}
                                        onChange={(e) => setForm({ ...form, pricing_type: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="none">{t('None (Free)')}</option>
                                        <option value="fixed">{t('Fixed Price')}</option>
                                        <option value="percentage">{t('Percentage of Item Price')}</option>
                                    </select>
                                </div>
                                {form.pricing_type !== 'none' && (
                                    <div>
                                        <FormLabel>
                                            {form.pricing_type === 'fixed' ? t('Price Amount') : t('Percentage (%)')}
                                        </FormLabel>
                                        <input
                                            type="number"
                                            step="any"
                                            min="0"
                                            value={form.pricing_value}
                                            onChange={(e) => setForm({ ...form, pricing_value: e.target.value })}
                                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                            placeholder={form.pricing_type === 'fixed' ? t('e.g. 29.99') : t('e.g. 10')}
                                        />
                                    </div>
                                )}
                            </div>

                            <div className="flex items-center gap-3 pt-1">
                                <input
                                    type="checkbox"
                                    id="requires_serial"
                                    checked={form.requires_serial}
                                    onChange={(e) => setForm({ ...form, requires_serial: e.target.checked })}
                                    className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                <label htmlFor="requires_serial" className="text-sm text-slate-700 dark:text-slate-300">
                                    {t('Requires serial number scanning at checkout')}
                                </label>
                            </div>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="button" variant="danger_outline" onClick={() => setModalOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update Warranty') : t('Create Warranty')}
                        </Button>
                    </div>
                </form>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                title={t('Delete Warranty Policy')}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: itemToDelete?.name })}
                onConfirm={handleConfirmDelete}
                onCancel={() => setItemToDelete(null)}
            />
        </div>
    );
}
