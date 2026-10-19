import React, { useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, BRANCH_FILTER, useServerTable } from '../../../components/shared';
import { Plus, Pencil, Trash2, Ruler } from 'lucide-react';

const emptyForm = {
    name: '',
    short_name: '',
    code: '',
    base_unit: '',
    conversion_factor: 1,
    description: '',
    is_active: true,
    sort_order: 0,
};

export default function ProductUnitsPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();

    const canCreate = permissions.includes('product_units.create');
    const canEdit = permissions.includes('product_units.edit');
    const canDelete = permissions.includes('product_units.delete');

    const table = useServerTable('api/product-units', {
        defaultSort: 'sort_order',
        defaultDir: 'asc',
    });

    const openCreate = () => {
        setEditing(null);
        setForm(emptyForm);
        setModalOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name || '',
            short_name: row.short_name || '',
            code: row.code || '',
            base_unit: row.base_unit || '',
            conversion_factor: row.conversion_factor ?? 1,
            description: row.description || '',
            is_active: row.is_active ?? true,
            sort_order: row.sort_order ?? 0,
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error('Name is required');
            return;
        }
        if (!form.short_name.trim()) {
            toast.error('Short name is required');
            return;
        }
        setSaving(true);
        try {
            const payload = { ...form, conversion_factor: parseFloat(form.conversion_factor) || 1 };
            if (editing) {
                await axios.put(`api/product-units/${editing.id}`, payload);
                toast.success('Unit updated successfully');
            } else {
                await axios.post('api/product-units', payload);
                toast.success('Unit created successfully');
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save unit');
        } finally {
            setSaving(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/product-units/${itemToDelete.id}`);
            toast.success('Unit deleted successfully');
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete unit');
        }
    };

    const columns = [
        {
            key: 'name',
            label: 'Unit Name',
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                        <Ruler className="w-4 h-4 text-slate-500" />
                    </div>
                    <div>
                        <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                        {row.short_name && (
                            <span className="ml-2 text-xs text-slate-400 dark:text-slate-500">({row.short_name})</span>
                        )}
                    </div>
                </div>
            ),
        },
        { key: 'code', label: 'Code', sortable: true, render: (row) => row.code || '—' },
        { key: 'base_unit', label: 'Base Unit', sortable: true, render: (row) => row.base_unit || '—' },
        {
            key: 'conversion_factor',
            label: 'Conversion',
            sortable: true,
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-300">
                    1 {row.short_name} = {Number(row.conversion_factor)} {row.base_unit || '—'}
                </span>
            ),
        },
        { key: 'sort_order', label: 'Order', sortable: true, render: (row) => row.sort_order ?? 0 },
        {
            key: 'is_active',
            label: 'Status',
            sortable: true,
            render: (row) => (
                <span
                    className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                        row.is_active
                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                    }`}
                >
                    {row.is_active ? 'Active' : 'Inactive'}
                </span>
            ),
        },
    ];

    const actions = [
        ...(canEdit ? [{ icon: Pencil, label: 'Edit', onClick: openEdit }] : []),
        ...(canDelete ? [{ icon: Trash2, label: 'Delete', onClick: (row) => setItemToDelete(row), danger: true }] : []),
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Ruler className="w-5 h-5" />
                        Product Units
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        Manage units of measurement for your products.
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        Add Unit
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={actions}
                permissions={permissions}
                searchPlaceholder="Search units..."
                exportFilename="product-units"
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'is_active',
                        label: 'Status',
                        options: [
                            { value: '1', label: 'Active' },
                            { value: '0', label: 'Inactive' },
                        ],
                        accessor: (row) => String(row.is_active ? 1 : 0),
                    },
                ]}
            />

            {/* Create / Edit Modal */}
            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? 'Edit Unit' : 'Add Product Unit'}
                size="2xl"
            >
                <form onSubmit={handleSave} className="space-y-6">
                    {/* Basic Info */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            Basic Information
                        </h4>
                        <div className="space-y-5">
                            <div>
                                <FormLabel>Unit Name *</FormLabel>
                                <input
                                    type="text"
                                    required
                                    value={form.name}
                                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder="e.g. Kilogram"
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>Short Name *</FormLabel>
                                    <input
                                        type="text"
                                        required
                                        value={form.short_name}
                                        onChange={(e) => setForm({ ...form, short_name: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder="e.g. kg"
                                    />
                                </div>
                                <div>
                                    <FormLabel>Code</FormLabel>
                                    <input
                                        type="text"
                                        value={form.code}
                                        onChange={(e) => setForm({ ...form, code: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder="e.g. KG"
                                    />
                                </div>
                            </div>
                            <div>
                                <FormLabel>Description</FormLabel>
                                <textarea
                                    rows="3"
                                    value={form.description}
                                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder="Optional description for this unit"
                                />
                            </div>
                        </div>
                    </div>

                    {/* Conversion */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            Conversion Settings
                        </h4>
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>Base Unit</FormLabel>
                                    <input
                                        type="text"
                                        value={form.base_unit}
                                        onChange={(e) => setForm({ ...form, base_unit: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder="e.g. gram"
                                    />
                                </div>
                                <div>
                                    <FormLabel>Conversion Factor</FormLabel>
                                    <input
                                        type="number"
                                        step="any"
                                        min="0"
                                        value={form.conversion_factor}
                                        onChange={(e) => setForm({ ...form, conversion_factor: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder="e.g. 1000"
                                    />
                                </div>
                            </div>
                            <p className="text-xs text-slate-400 dark:text-slate-500">
                                1 {form.short_name || 'unit'} = {form.conversion_factor || 0} {form.base_unit || 'base unit'}
                            </p>
                        </div>
                    </div>

                    {/* Status & Order */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            Status & Ordering
                        </h4>
                        <div className="space-y-5">
                            <div>
                                <FormLabel>Sort Order</FormLabel>
                                <input
                                    type="number"
                                    min="0"
                                    value={form.sort_order}
                                    onChange={(e) => setForm({ ...form, sort_order: parseInt(e.target.value) || 0 })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            <div className="flex items-center gap-3 pt-1">
                                <input
                                    type="checkbox"
                                    id="unit_active"
                                    checked={form.is_active}
                                    onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                                    className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                <label htmlFor="unit_active" className="text-sm text-slate-700 dark:text-slate-300">
                                    Active
                                </label>
                            </div>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="button" variant="danger_outline" onClick={() => setModalOpen(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? 'Saving...' : editing ? 'Update Unit' : 'Create Unit'}
                        </Button>
                    </div>
                </form>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                title="Delete Product Unit"
                message={`Are you sure you want to delete "${itemToDelete?.name}"? This action cannot be undone.`}
                onConfirm={handleConfirmDelete}
                onCancel={() => setItemToDelete(null)}
            />
        </div>
    );
}
