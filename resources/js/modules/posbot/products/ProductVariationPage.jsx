import React, { useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, BRANCH_FILTER, useServerTable, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, Layers, Copy, Palette, ChevronDown, CircleDot, List } from 'lucide-react';

const emptyForm = {
    name: '',
    label: '',
    display_type: 'buttons',
    category_filter: [],
    is_active: true,
    sort_order: 0,
    values: [],
};

const displayTypeOptions = [
    { value: 'buttons', label: t('Buttons / Chips'), icon: CircleDot, desc: 'Best for short lists (e.g. S, M, L)' },
    { value: 'swatches', label: t('Color Swatches'), icon: Palette, desc: 'Shows color hex circles' },
    { value: 'dropdown', label: t('Dropdown List'), icon: ChevronDown, desc: 'Best for long option lists' },
    { value: 'radio', label: t('Radio List'), icon: List, desc: 'Single-select radio buttons' },
];

const displayTypeBadge = {
    buttons: { label: t('Buttons'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    swatches: { label: t('Swatches'), cls: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' },
    dropdown: { label: t('Dropdown'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    radio: { label: t('Radio'), cls: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400' },
};

export default function ProductVariationPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [deleteName, setDeleteName] = useState('');
    const toast = useToast();
    const t = useT();

    const canCreate = permissions.includes('product_variations.create');
    const canEdit = permissions.includes('product_variations.edit');
    const canDelete = permissions.includes('product_variations.delete');

    const table = useServerTable('api/product-attributes', {
        defaultSort: 'sort_order',
        defaultDir: 'asc',
    });

    const openCreate = () => {
        setEditing(null);
        setForm({ ...emptyForm, values: [{ value: '', code: '', color_hex: '', sort_order: 0, is_active: true }] });
        setModalOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name || '',
            label: row.label || '',
            display_type: row.display_type || 'buttons',
            category_filter: row.category_filter || [],
            is_active: row.is_active ?? true,
            sort_order: row.sort_order ?? 0,
            values: (row.values || []).map((v) => ({
                id: v.id,
                value: v.value || '',
                code: v.code || '',
                color_hex: v.color_hex || '',
                sort_order: v.sort_order ?? 0,
                is_active: v.is_active ?? true,
            })),
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Attribute name is required'));
            return;
        }
        const cleanValues = form.values.filter((v) => v.value.trim());
        if (cleanValues.length === 0) {
            toast.error(t('At least one value is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = { ...form, values: cleanValues };
            if (editing) {
                await axios.put(`api/product-attributes/${editing.id}`, payload);
                toast.success(t('Attribute updated successfully'));
            } else {
                await axios.post('api/product-attributes', payload);
                toast.success(t('Attribute created successfully'));
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save attribute'));
        } finally {
            setSaving(false);
        }
    };

    const handleDuplicate = async (row) => {
        try {
            await axios.post(`api/product-attributes/${row.id}/duplicate`);
            toast.success(t('Attribute duplicated successfully'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to duplicate attribute'));
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        if (deleteName.trim() !== itemToDelete.name) {
            toast.error(t('Name does not match. Please type the exact attribute name.'));
            return;
        }
        try {
            await axios.delete(`api/product-attributes/${itemToDelete.id}`);
            toast.success(t('Attribute deleted successfully'));
            setItemToDelete(null);
            setDeleteName('');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete attribute'));
        }
    };

    // Value matrix helpers
    const addValue = () => {
        setForm((f) => ({
            ...f,
            values: [...f.values, { value: '', code: '', color_hex: '', sort_order: f.values.length, is_active: true }],
        }));
    };

    const updateValue = (idx, field, val) => {
        setForm((f) => ({
            ...f,
            values: f.values.map((v, i) => (i === idx ? { ...v, [field]: val } : v)),
        }));
    };

    const removeValue = (idx) => {
        setForm((f) => ({
            ...f,
            values: f.values.filter((_, i) => i !== idx),
        }));
    };

    const columns = [
        {
            key: 'name',
            label: t('Attribute Name'),
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                        <Layers className="w-4 h-4 text-slate-500" />
                    </div>
                    <div>
                        <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                        {row.label && row.label !== row.name && (
                            <span className="block text-xs text-slate-400 dark:text-slate-500">{row.label}</span>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'display_type',
            label: t('Display Type'),
            sortable: true,
            render: (row) => {
                const badge = displayTypeBadge[row.display_type] || displayTypeBadge.buttons;
                return (
                    <span className={`px-2.5 py-1 rounded-full text-xs font-medium ${badge.cls}`}>
                        {t(badge.label)}
                    </span>
                );
            },
        },
        {
            key: 'values',
            label: t('Values / Options'),
            render: (row) => {
                const vals = row.values || [];
                const maxShow = 5;
                const shown = vals.slice(0, maxShow);
                const remaining = vals.length - maxShow;
                return (
                    <div className="flex flex-wrap items-center gap-1.5">
                        {shown.map((v, i) => (
                            <span
                                key={i}
                                className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-xs bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300"
                            >
                                {row.display_type === 'swatches' && v.color_hex && (
                                    <span
                                        className="w-3 h-3 rounded-full border border-slate-300 dark:border-slate-600 flex-shrink-0"
                                        style={{ backgroundColor: v.color_hex }}
                                    />
                                )}
                                {v.value}
                            </span>
                        ))}
                        {remaining > 0 && (
                            <span className="px-2 py-0.5 rounded-md text-xs bg-slate-200 dark:bg-slate-700 text-slate-500 dark:text-slate-400 font-medium">
                                +{t('{n} more', { n: remaining })}
                            </span>
                        )}
                        {vals.length === 0 && <span className="text-xs text-slate-400">{t('No values')}</span>}
                    </div>
                );
            },
        },
        {
            key: 'values_count',
            label: t('Usage'),
            sortable: true,
            render: (row) => (
                <span className="text-sm text-slate-500 dark:text-slate-400">
                    {t('{count} options', { count: row.values_count ?? row.values?.length ?? 0 })}
                </span>
            ),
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
        ...(canEdit ? [{ icon: Copy, label: t('Duplicate'), onClick: handleDuplicate }] : []),
        ...(canDelete ? [{ icon: Trash2, label: t('Delete'), onClick: (row) => { setItemToDelete(row); setDeleteName(''); }, danger: true }] : []),
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Layers className="w-5 h-5" />
                        {t('Product Variations & Attributes')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Define master options and values for your POS catalog.')}
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Create Attribute')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={actions}
                searchPlaceholder="Search variations..."
                exportFilename="product-variations"
                permissions={permissions}
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'display_type',
                        label: t('Display Type'),
                        options: displayTypeOptions.map((opt) => ({ value: opt.value, label: opt.label })),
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
                title={editing ? t('Edit Attribute') : t('Create Attribute')}
                size="2xl"
            >
                <form onSubmit={handleSave} className="space-y-6">
                    {/* General Settings */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('General Settings')}
                        </h4>
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>Attribute Title *</FormLabel>
                                    <input
                                        type="text"
                                        required
                                        value={form.name}
                                        onChange={(e) => setForm({ ...form, name: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. Shirt Size')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>{t('Public Label')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.label}
                                        onChange={(e) => setForm({ ...form, label: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. Size (shown on receipt)')}
                                    />
                                </div>
                            </div>

                            {/* POS Control Style */}
                            <div>
                                <FormLabel>{t('POS Control Style')}</FormLabel>
                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-2">
                                    {displayTypeOptions.map((opt) => {
                                        const Icon = opt.icon;
                                        const selected = form.display_type === opt.value;
                                        return (
                                            <button
                                                key={opt.value}
                                                type="button"
                                                onClick={() => setForm({ ...form, display_type: opt.value })}
                                                className={`flex flex-col items-center gap-2 p-3 rounded-lg border-2 transition-all text-center ${
                                                    selected
                                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20'
                                                        : 'border-slate-200 dark:border-slate-700 hover:border-slate-300 dark:hover:border-slate-600'
                                                }`}
                                            >
                                                <Icon className={`w-5 h-5 ${selected ? 'text-indigo-500' : 'text-slate-400'}`} />
                                                <span className={`text-xs font-medium ${selected ? 'text-indigo-600 dark:text-indigo-400' : 'text-slate-600 dark:text-slate-400'}`}>
                                                    {t(opt.label)}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                                <p className="text-xs text-slate-400 dark:text-slate-500 mt-2">
                                    {t(displayTypeOptions.find((o) => o.value === form.display_type)?.desc || '')}
                                </p>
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
                                        id="attr_active"
                                        checked={form.is_active}
                                        onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <label htmlFor="attr_active" className="text-sm text-slate-700 dark:text-slate-300">
                                        {t('Active')}
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Values Management Matrix */}
                    <div>
                        <div className="flex items-center justify-between mb-4">
                            <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500">
                                {t('Values Management')}
                            </h4>
                            <Button type="button" variant="ghost" size="sm" onClick={addValue}>
                                <Plus className="w-4 h-4 mr-1" />
                                {t('Add Value')}
                            </Button>
                        </div>

                        {/* Header row */}
                        <div className={`grid gap-3 px-3 py-2 text-xs font-medium text-slate-400 dark:text-slate-500 ${form.display_type === 'swatches' ? 'grid-cols-[1fr_56px_80px_36px]' : 'grid-cols-[1fr_80px_36px]'}`}>
                            <span>{t('Value Name')}</span>
                            {form.display_type === 'swatches' && <span>{t('Color')}</span>}
                            <span>{t('Code')}</span>
                            <span></span>
                        </div>

                        {/* Value rows */}
                        <div className="space-y-2">
                            {form.values.map((val, idx) => (
                                <div
                                    key={idx}
                                    className={`grid gap-3 items-center px-3 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 ${form.display_type === 'swatches' ? 'grid-cols-[1fr_56px_80px_36px]' : 'grid-cols-[1fr_80px_36px]'}`}
                                >
                                    <input
                                        type="text"
                                        value={val.value}
                                        onChange={(e) => updateValue(idx, 'value', e.target.value)}
                                        className="w-full px-3 py-2 rounded-md border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. Small')}
                                    />
                                    {form.display_type === 'swatches' && (
                                        <input
                                            type="color"
                                            value={val.color_hex || '#6366f1'}
                                            onChange={(e) => updateValue(idx, 'color_hex', e.target.value)}
                                            className="w-10 h-9 rounded-md border border-slate-200 dark:border-slate-700 cursor-pointer"
                                        />
                                    )}
                                    <input
                                        type="text"
                                        value={val.code}
                                        onChange={(e) => updateValue(idx, 'code', e.target.value)}
                                        className="w-full px-3 py-2 rounded-md border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder="S"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => removeValue(idx)}
                                        className="w-9 h-9 flex items-center justify-center rounded-md text-slate-400 hover:text-red-500 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors"
                                    >
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            ))}
                            {form.values.length === 0 && (
                                <div className="text-center py-6 text-sm text-slate-400 dark:text-slate-500">
                                    {t('No values yet. Click "Add Value" to start.')}
                                </div>
                            )}
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="button" variant="danger_outline" onClick={() => setModalOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update Variation') : t('Create Variation')}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Delete Confirmation with name typing */}
            <Modal
                isOpen={!!itemToDelete}
                onClose={() => { setItemToDelete(null); setDeleteName(''); }}
                title={t('Delete Attribute')}
                size="md"
            >
                <div className="space-y-4">
                    <p className="text-sm text-slate-600 dark:text-slate-300">
                        {t('Are you sure you want to delete {name}? This will permanently remove the attribute and all its values. This action cannot be undone.', { name: itemToDelete?.name })}
                    </p>
                    <div>
                        <FormLabel>{t('Type the attribute name to confirm')}</FormLabel>
                        <input
                            type="text"
                            value={deleteName}
                            onChange={(e) => setDeleteName(e.target.value)}
                            className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-red-500"
                            placeholder={itemToDelete?.name}
                        />
                    </div>
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-2">
                        <Button type="button" variant="secondary" onClick={() => { setItemToDelete(null); setDeleteName(''); }}>
                            {t('Cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="primary"
                            disabled={deleteName.trim() !== itemToDelete?.name}
                            onClick={handleConfirmDelete}
                            className="!bg-red-600 hover:!bg-red-700 disabled:!bg-slate-300 dark:disabled:!bg-slate-700"
                        >
                            <Trash2 className="w-4 h-4 mr-1" />
                            {t('Delete')}
                        </Button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
