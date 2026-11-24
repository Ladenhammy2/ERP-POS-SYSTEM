import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, useServerTable, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, Percent, Layers } from 'lucide-react';

const emptyForm = {
    name: '',
    rate: '',
    is_group: false,
    sub_tax_ids: [],
    is_active: true,
};

const inputCls = 'w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

export default function TaxRatesPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [componentOptions, setComponentOptions] = useState([]);
    const toast = useToast();
    const t = useT();

    const canCreate = permissions.includes('tax_rates.create');
    const canEdit = permissions.includes('tax_rates.edit');
    const canDelete = permissions.includes('tax_rates.delete');

    const table = useServerTable('api/tax-rates', {
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    // Component-rate options for the group builder — regular active rates only.
    const loadComponentOptions = async (excludeId = null) => {
        try {
            const res = await axios.get('api/tax-rates', {
                params: { is_group: 0, is_active: 1, per_page: 200 },
            });
            const rows = res.data.data || [];
            setComponentOptions(rows.filter((r) => r.id !== excludeId));
        } catch {
            setComponentOptions([]);
        }
    };

    const openCreate = () => {
        setEditing(null);
        setForm({ ...emptyForm });
        loadComponentOptions(null);
        setModalOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name || '',
            rate: String(row.rate ?? ''),
            is_group: !!row.is_group,
            sub_tax_ids: (row.sub_taxes || []).map((s) => s.id),
            is_active: row.is_active ?? true,
        });
        loadComponentOptions(row.id);
        setModalOpen(true);
    };

    useEffect(() => {
        // Groups derive their headline rate from components — keep the
        // read-only field in sync as the picker changes.
        if (form.is_group && componentOptions.length > 0) {
            const total = componentOptions
                .filter((r) => form.sub_tax_ids.includes(r.id))
                .reduce((sum, r) => sum + (parseFloat(r.rate) || 0), 0);
            setForm((f) => ({ ...f, rate: String(Math.round(total * 100) / 100) }));
        }
    }, [form.sub_tax_ids]); // eslint-disable-line react-hooks/exhaustive-deps

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Name is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = {
                name: form.name.trim(),
                rate: parseFloat(form.rate) || 0,
                is_group: form.is_group,
                is_active: form.is_active,
                sub_tax_ids: form.is_group ? form.sub_tax_ids : [],
            };
            if (editing) {
                await axios.put(`api/tax-rates/${editing.id}`, payload);
                toast.success(t('Tax rate updated successfully'));
            } else {
                await axios.post('api/tax-rates', payload);
                toast.success(t('Tax rate created successfully'));
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            const errors = err.response?.data?.errors;
            const firstError = errors ? Object.values(errors)[0]?.[0] : null;
            toast.error(firstError || err.response?.data?.message || t('Failed to save tax rate'));
        } finally {
            setSaving(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/tax-rates/${itemToDelete.id}`);
            toast.success(t('Tax rate deleted successfully'));
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete tax rate'));
        }
    };

    const toggleSubTax = (id) => {
        setForm((f) => ({
            ...f,
            sub_tax_ids: f.sub_tax_ids.includes(id)
                ? f.sub_tax_ids.filter((v) => v !== id)
                : [...f.sub_tax_ids, id],
        }));
    };

    const columns = [
        {
            key: 'name',
            label: t('Name'),
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    <div className={`w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 ${
                        row.is_group
                            ? 'bg-purple-100 dark:bg-purple-900/30'
                            : 'bg-indigo-100 dark:bg-indigo-900/30'
                    }`}>
                        {row.is_group
                            ? <Layers className="w-4 h-4 text-purple-500" />
                            : <Percent className="w-4 h-4 text-indigo-500" />}
                    </div>
                    <div>
                        <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                        {row.is_group && (
                            <span className="block text-xs text-slate-400 dark:text-slate-500">
                                {(row.sub_taxes || []).map((s) => s.name).join(' + ')}
                            </span>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'rate',
            label: t('Rate'),
            sortable: true,
            render: (row) => (
                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">
                    {row.effective_rate}%
                    {row.is_group && row.effective_rate !== row.rate && (
                        <span className="text-xs text-slate-400 ml-1">({t('{rate}% stored', { rate: row.rate })})</span>
                    )}
                </span>
            ),
        },
        {
            key: 'is_group',
            label: t('Type'),
            sortable: true,
            render: (row) => (
                <span className={`px-2.5 py-1 rounded-full text-xs font-medium ${
                    row.is_group
                        ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400'
                        : 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                }`}>
                    {row.is_group ? t('Group') : t('Rate')}
                </span>
            ),
        },
        {
            key: 'products_count',
            label: t('Products'),
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-300">{row.products_count}</span>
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
        ...(canDelete ? [{ icon: Trash2, label: t('Delete'), onClick: (row) => setItemToDelete(row), danger: true }] : []),
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Percent className="w-5 h-5" />
                        {t('Tax Rates')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Configure tax rates and composite tax groups applied to products and orders.')}
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Create Tax Rate')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={actions}
                searchPlaceholder="Search tax rates..."
                exportFilename="tax-rates"
                permissions={permissions}
                filters={[
                    {
                        key: 'is_group',
                        label: t('Type'),
                        options: [
                            { value: '0', label: t('Rates') },
                            { value: '1', label: t('Groups') },
                        ],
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

            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit Tax Rate') : t('Create Tax Rate')}
                size="lg"
            >
                <form onSubmit={handleSave} className="space-y-6">
                    <div className="grid grid-cols-2 gap-5">
                        <div>
                            <FormLabel>Name *</FormLabel>
                            <input
                                type="text"
                                required
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className={inputCls}
                                placeholder={t('e.g. VAT@10%')}
                            />
                        </div>
                        <div>
                            <FormLabel>Rate (%) *</FormLabel>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                max="100"
                                required
                                disabled={form.is_group}
                                value={form.rate}
                                onChange={(e) => setForm({ ...form, rate: e.target.value })}
                                className={inputCls + (form.is_group ? ' bg-slate-100 dark:bg-slate-900 text-slate-500' : '')}
                                placeholder={t('e.g. 10.00')}
                            />
                            {form.is_group && (
                                <p className="text-xs text-slate-400 mt-1">{t('Derived automatically from component rates.')}</p>
                            )}
                        </div>
                    </div>

                    <div className="flex items-center gap-3">
                        <input
                            type="checkbox"
                            id="tax_is_group"
                            checked={form.is_group}
                            onChange={(e) => setForm({ ...form, is_group: e.target.checked, sub_tax_ids: [] })}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <label htmlFor="tax_is_group" className="text-sm text-slate-700 dark:text-slate-300">
                            {t('This is a tax group (sum of component rates)')}
                        </label>
                    </div>

                    {form.is_group && (
                        <div>
                            <FormLabel>Component Rates *</FormLabel>
                            <div className="mt-2 max-h-48 overflow-y-auto rounded-lg border border-slate-200 dark:border-slate-700 divide-y divide-slate-100 dark:divide-slate-700/50">
                                {componentOptions.length === 0 && (
                                    <p className="px-4 py-3 text-xs text-slate-400">{t('No active regular rates available — create one first.')}</p>
                                )}
                                {componentOptions.map((opt) => (
                                    <label
                                        key={opt.id}
                                        className="flex items-center gap-3 px-4 py-2.5 cursor-pointer hover:bg-slate-50 dark:hover:bg-slate-800/50"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={form.sub_tax_ids.includes(opt.id)}
                                            onChange={() => toggleSubTax(opt.id)}
                                            className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                        />
                                        <span className="text-sm text-slate-700 dark:text-slate-300">{opt.name}</span>
                                        <span className="ml-auto text-xs text-slate-400">{opt.rate}%</span>
                                    </label>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="flex items-center gap-3">
                        <input
                            type="checkbox"
                            id="tax_is_active"
                            checked={form.is_active}
                            onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <label htmlFor="tax_is_active" className="text-sm text-slate-700 dark:text-slate-300">
                            {t('Active')}
                        </label>
                    </div>

                    <div className="flex justify-end gap-3 pt-2">
                        <Button type="button" variant="secondary" onClick={() => setModalOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update') : t('Create')}
                        </Button>
                    </div>
                </form>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onCancel={() => setItemToDelete(null)}
                onConfirm={handleConfirmDelete}
                title={t('Delete Tax Rate')}
                message={t('Are you sure you want to delete "{name}"? Products and transactions referencing it will fall back to no tax.', { name: itemToDelete?.name })}
            />
        </div>
    );
}
