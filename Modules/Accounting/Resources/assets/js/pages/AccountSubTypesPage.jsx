import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Tags, Plus, Pencil, Trash2, Ban, CheckCircle2, ScrollText } from 'lucide-react';
import { canImplied } from '../permissions';
import {
    DataTable, FilterDropdown, Modal, Button, FormLabel,
    DeleteConfirmation, useToast, useLiveRefresh, useT,
} from '@shared';

const TYPE_BADGE = {
    asset: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    liability: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    equity: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
    income: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    expense: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

const EMPTY_FORM = { name: '', account_type: '', description: '' };

export default function AccountSubTypesPage({ permissions = [], onOpenLedgerSubType }) {
    const toast = useToast();
    const t = useT();
    const TYPE_OPTIONS = [
        { value: 'asset', label: t('Asset') },
        { value: 'liability', label: t('Liability') },
        { value: 'equity', label: t('Equity') },
        { value: 'income', label: t('Income') },
        { value: 'expense', label: t('Expense') },
    ];
    const canManage = canImplied(permissions, 'accounts.manage');

    const [subTypes, setSubTypes] = useState([]);
    const [loading, setLoading] = useState(false);
    const [typeFilter, setTypeFilter] = useState('');

    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);

    const fetchSubTypes = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get('accounting/api/account-sub-types')
            .then((res) => setSubTypes(res.data.data || []))
            .catch(() => { if (!silent) toast.error(t('Failed to load account sub-types')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { fetchSubTypes(); }, [fetchSubTypes]);
    useLiveRefresh(() => fetchSubTypes({ silent: true }));

    const rows = useMemo(
        () => subTypes.filter((st) => !typeFilter || st.account_type === typeFilter),
        [subTypes, typeFilter],
    );

    const filterConfig = useMemo(() => [
        { key: 'account_type', label: t('Type'), options: TYPE_OPTIONS },
    ], []);

    const openCreate = () => { setEditing(null); setForm(EMPTY_FORM); setModalOpen(true); };
    const openEdit = (st) => {
        setEditing(st);
        setForm({ name: st.name, account_type: st.account_type, description: st.description || '' });
        setModalOpen(true);
    };

    const save = () => {
        setSaving(true);
        const req = editing
            ? axios.put(`accounting/api/account-sub-types/${editing.id}`, form)
            : axios.post('accounting/api/account-sub-types', form);
        req.then((res) => {
            toast.success(res.data.message || t('Sub-type saved'));
            setModalOpen(false);
            fetchSubTypes();
        })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to save sub-type')))
            .finally(() => setSaving(false));
    };

    const toggleActive = (st) => {
        axios.put(`accounting/api/account-sub-types/${st.id}`, {
            name: st.name,
            account_type: st.account_type,
            description: st.description,
            is_active: !st.is_active,
        })
            .then(() => { toast.success(st.is_active ? t('Sub-type deactivated') : t('Sub-type activated')); fetchSubTypes(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to update sub-type')));
    };

    const columns = useMemo(() => [
        { key: 'name', label: t('Account Sub Type'), sortable: true, render: (r) => <span className="font-medium whitespace-nowrap">{r.name}</span> },
        { key: 'code', label: t('Code'), render: (r) => <span className="font-mono text-xs text-slate-500 whitespace-nowrap">{r.code}</span> },
        { key: 'account_type', label: t('Account Type'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${TYPE_BADGE[r.account_type] || ''}`}>{t(r.account_type)}</span>
        ) },
        { key: 'accounts_count', label: t('Accounts'), className: 'text-center', render: (r) => <span className="text-xs text-slate-500">{r.accounts_count ?? 0}</span> },
        { key: 'is_system', label: t('System'), className: 'text-center', render: (r) => r.is_system ? <span className="text-xs text-indigo-500 font-medium">{t('System')}</span> : <span className="text-slate-300 dark:text-slate-600">—</span> },
        { key: 'is_active', label: t('Status'), sortable: true, className: 'text-center', render: (r) => r.is_active
            ? <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">{t('Active')}</span>
            : <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300">{t('Inactive')}</span> },
        { key: 'description', label: t('Description'), render: (r) => <span className="text-xs text-slate-500">{r.description || '—'}</span> },
    ], []);

    const rowActions = (row) => {
        const actions = [
            { label: t('Ledger'), icon: ScrollText, onClick: () => onOpenLedgerSubType?.(row), show: !String(row.code || '').endsWith('_group') },
        ];
        if (!canManage) return actions;
        actions.push(
            { label: t('Edit'), icon: Pencil, onClick: () => openEdit(row) },
            { label: row.is_active ? t('Deactivate') : t('Activate'), icon: row.is_active ? Ban : CheckCircle2, onClick: () => toggleActive(row) },
            { label: t('Delete'), icon: Trash2, danger: true, onClick: () => setDeleting(row), show: !row.is_system },
        );
        return actions;
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Account Sub Types')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Custom categories under each account type — they appear in the Chart of Accounts form dropdown')}</p>
                </div>
                {canManage && <Button icon={Plus} onClick={openCreate}>{t('Add')}</Button>}
            </div>

            <FilterDropdown variant="section" storageKey="accounting:subtype-filters" filters={filterConfig} values={{ account_type: typeFilter }} onChange={(v) => setTypeFilter(v.account_type || '')} onClear={() => setTypeFilter('')} />

            <DataTable
                title={t('Account Sub Types')}
                columns={columns}
                data={rows}
                loading={loading}
                searchable
                exportable
                permissions={permissions}
                exportFilename="account-sub-types"
                emptyMessage={t('No sub-types yet — use Add to create one.')}
                rowActions={rowActions}
                showAddedOn={false}
            />

            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit {name}', { name: editing.name }) : t('Add Account Sub Type')}
                size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setModalOpen(false)}>{t('Cancel')}</Button>
                        <Button onClick={save} loading={saving} disabled={!form.name || !form.account_type}>{editing ? t('Save Changes') : t('Save')}</Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div>
                        <FormLabel required>{t('Account Sub Type Name')}</FormLabel>
                        <input
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('e.g. Current Assets')}
                        />
                    </div>
                    <div>
                        <FormLabel required>{t('Account Type')}</FormLabel>
                        <select
                            value={form.account_type}
                            onChange={(e) => setForm({ ...form, account_type: e.target.value })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        >
                            <option value="">{t('Select type…')}</option>
                            {TYPE_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Description')}</FormLabel>
                        <textarea
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            rows={3}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        />
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={() => {
                    axios.delete(`accounting/api/account-sub-types/${deleting.id}`)
                        .then(() => { toast.success(t('Sub-type deleted')); setDeleting(null); fetchSubTypes(); })
                        .catch((err) => toast.error(err.response?.data?.message || t('Failed to delete sub-type')));
                }}
                title={t('Delete Account Sub Type')}
                message={t('Delete {name}? Only sub-types not assigned to any account can be deleted.', { name: deleting?.name })}
            />
        </div>
    );
}
