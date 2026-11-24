import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, Star, ArrowLeft, Save, Settings2 } from 'lucide-react';
import { Button, DataTable, DeleteConfirmation, FormLabel, FormSection, useToast, useT } from '@shared';
import { BARCODE_TYPES } from '../lib/barcodes';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const EMPTY_FORM = {
    name: '',
    description: '',
    is_continuous: false,
    width: '',
    height: '',
    paper_width: '',
    paper_height: '',
    top_margin: 0,
    left_margin: 0,
    row_distance: 0,
    col_distance: 0,
    stickers_in_one_row: 1,
    barcode_type: 'CODE128',
    is_default: false,
};

export default function LabelSettingsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const [settings, setSettings] = useState([]);
    const [loading, setLoading] = useState(true);
    const [view, setView] = useState('list'); // list | form
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);

    const canManage = permissions.includes('label.manage');

    const load = useCallback(async () => {
        try {
            const res = await axios.get('labels/api/settings');
            setSettings(res.data.data || []);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to load label settings'));
        } finally {
            setLoading(false);
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);

    const set = (key, value) => setForm((f) => ({ ...f, [key]: value }));

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setView('form');
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            name: row.name ?? '',
            description: row.description ?? '',
            is_continuous: !!row.is_continuous,
            width: row.width ?? '',
            height: row.height ?? '',
            paper_width: row.paper_width ?? '',
            paper_height: row.paper_height ?? '',
            top_margin: row.top_margin ?? 0,
            left_margin: row.left_margin ?? 0,
            row_distance: row.row_distance ?? 0,
            col_distance: row.col_distance ?? 0,
            stickers_in_one_row: row.stickers_in_one_row ?? 1,
            barcode_type: row.barcode_type ?? 'CODE128',
            is_default: !!row.is_default,
        });
        setView('form');
    };

    const save = async () => {
        setSaving(true);
        try {
            const payload = { ...form };
            if (payload.is_continuous) {
                payload.paper_width = null;
                payload.paper_height = null;
            }
            if (editing) {
                await axios.put(`labels/api/settings/${editing.id}`, payload);
                toast.success(t('Label setting updated.'));
            } else {
                await axios.post('labels/api/settings', payload);
                toast.success(t('Label setting created.'));
            }
            setView('list');
            setEditing(null);
            await load();
        } catch (e) {
            const msg = e.response?.data?.message || t('Failed to save label setting');
            const errs = e.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' ') : '';
            toast.error(errs ? `${msg} ${errs}` : msg);
        } finally {
            setSaving(false);
        }
    };

    const setDefault = async (row) => {
        try {
            await axios.post(`labels/api/settings/${row.id}/default`);
            toast.success(t('"{name}" is now the default.', { name: row.name }));
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to set default'));
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`labels/api/settings/${deleting.id}`);
            toast.success(t('Label setting deleted.'));
            setDeleting(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to delete label setting'));
        }
    };

    if (view === 'form') {
        const num = (key, label, step = '0.01') => (
            <div>
                <FormLabel>{label}</FormLabel>
                <input type="number" step={step} min="0" value={form[key]} onChange={(e) => set(key, e.target.value)} className={`${inputCls} mt-1.5`} />
            </div>
        );

        return (
            <div className="space-y-6">
                <div className="flex items-center justify-between">
                    <h3 className="text-lg font-semibold text-gray-800 dark:text-white">{editing ? t('Edit — {name}', { name: editing.name }) : t('New Barcode Setting')}</h3>
                    <Button variant="secondary" size="sm" onClick={() => setView('list')}>
                        <ArrowLeft className="w-4 h-4 mr-1 rtl:rotate-180" /> {t('Back')}
                    </Button>
                </div>

                <FormSection title={t('Preset')} icon={Settings2} columns={2}>
                    <div>
                        <FormLabel>{t('Setting name')}</FormLabel>
                        <input type="text" value={form.name} onChange={(e) => set('name', e.target.value)} placeholder={t('e.g. 20 Labels per Sheet')} className={`${inputCls} mt-1.5`} />
                    </div>
                    <div>
                        <FormLabel>{t('Description')}</FormLabel>
                        <input type="text" value={form.description} onChange={(e) => set('description', e.target.value)} className={`${inputCls} mt-1.5`} />
                    </div>
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input type="checkbox" checked={form.is_continuous} onChange={(e) => set('is_continuous', e.target.checked)} className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Continuous feed / thermal roll (no fixed sheet size)')}
                    </label>
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input type="checkbox" checked={form.is_default} onChange={(e) => set('is_default', e.target.checked)} className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                        {t('Default preset')}
                    </label>
                    <div>
                        <FormLabel>{t('Barcode type')}</FormLabel>
                        <select value={form.barcode_type} onChange={(e) => set('barcode_type', e.target.value)} className={`${inputCls} mt-1.5`}>
                            {BARCODE_TYPES.map((bt) => <option key={bt.value} value={bt.value}>{t(bt.label)}</option>)}
                        </select>
                    </div>
                </FormSection>

                <FormSection title={t('Sticker & paper (inches)')} icon={Settings2} columns={4}>
                    {num('width', t('Sticker width *'))}
                    {num('height', t('Sticker height *'))}
                    {!form.is_continuous && num('paper_width', t('Paper width *'))}
                    {!form.is_continuous && num('paper_height', t('Paper height *'))}
                    {!form.is_continuous && num('stickers_in_one_row', t('Stickers per row'), '1')}
                    {!form.is_continuous && num('top_margin', t('Top margin'))}
                    {!form.is_continuous && num('left_margin', t('Left margin'))}
                    {!form.is_continuous && num('row_distance', t('Row gap'))}
                    {!form.is_continuous && num('col_distance', t('Column gap'))}
                </FormSection>

                <div className="flex justify-end">
                    <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                        <Save className="w-4 h-4 mr-1" /> {saving ? t('Saving…') : t('Save')}
                    </Button>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Paper presets matching your sticker sheets or thermal rolls.')}</p>
                {canManage && (
                    <Button variant="primary" size="sm" onClick={openCreate}>
                        <Plus className="w-4 h-4 mr-1" /> {t('New Setting')}
                    </Button>
                )}
            </div>

            <DataTable
                columns={[
                    {
                        key: 'name', label: t('Name'), sortable: true,
                        render: (row) => (
                            <span className="inline-flex items-center gap-2 text-slate-700 dark:text-slate-200">
                                {row.name}
                                {row.is_default && <Star className="w-3.5 h-3.5 text-amber-500 fill-amber-500" />}
                            </span>
                        ),
                    },
                    {
                        key: 'is_continuous', label: t('Type'),
                        render: (row) => (
                            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${row.is_continuous ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' : 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'}`}>
                                {row.is_continuous ? t('Continuous roll') : t('Sheet')}
                            </span>
                        ),
                    },
                    {
                        key: 'width', label: t('Sticker'),
                        render: (row) => <span className="text-slate-600 dark:text-slate-300">{row.width}" × {row.height}"</span>,
                    },
                    {
                        key: 'paper_width', label: t('Paper'),
                        render: (row) => <span className="text-slate-600 dark:text-slate-300">{row.is_continuous ? '—' : `${row.paper_width}" × ${row.paper_height}"`}</span>,
                    },
                    {
                        key: 'stickers_in_one_row', label: t('Per row'),
                        render: (row) => <span className="text-slate-600 dark:text-slate-300">{row.is_continuous ? '—' : row.stickers_in_one_row}</span>,
                    },
                    { key: 'barcode_type', label: t('Barcode'), render: (row) => <span className="font-mono text-xs text-slate-500">{row.barcode_type}</span> },
                ]}
                data={settings}
                loading={loading}
                searchable
                emptyMessage={t('No label presets yet — create one to match your sticker paper.')}
                rowActions={canManage ? [
                    { label: t('Edit'), icon: Pencil, onClick: openEdit },
                    { label: t('Set Default'), icon: Star, onClick: setDefault, show: (row) => !row.is_default },
                    { label: t('Delete'), icon: Trash2, danger: true, onClick: (row) => setDeleting(row) },
                ] : []}
            />

            <DeleteConfirmation
                isOpen={!!deleting}
                onCancel={() => setDeleting(null)}
                onConfirm={destroy}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: deleting?.name })}
            />
        </div>
    );
}
