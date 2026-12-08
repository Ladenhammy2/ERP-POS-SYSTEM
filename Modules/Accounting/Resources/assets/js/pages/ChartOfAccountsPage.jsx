import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Landmark, Plus, Pencil, Trash2, Ban, CheckCircle2, Scale, ScrollText } from 'lucide-react';
import { canImplied } from '../permissions';
import {
    DataTable, FilterDropdown, Modal, Button, FormLabel,
    AsyncSelect, DeleteConfirmation, DateChooser,
    useCurrencyFormatter, useCompanySettings, useToast,
    BRANCH_FILTER, useLiveRefresh, useIdempotentSubmit, useT,
} from '@shared';

const TYPE_BADGE = {
    asset: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    liability: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    equity: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
    income: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    expense: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

const EMPTY_FORM = { account_number: '', name: '', account_type: '', account_sub_type: '', parent_id: '', description: '', is_payment_account: false, bank_account_number: '' };

export default function ChartOfAccountsPage({ permissions = [], onOpenLedger, editRequest, onEditRequestHandled }) {
    const toast = useToast();
    const t = useT();
    const TYPE_OPTIONS = [
        { value: 'asset', label: t('Asset') },
        { value: 'liability', label: t('Liability') },
        { value: 'equity', label: t('Equity') },
        { value: 'income', label: t('Income') },
        { value: 'expense', label: t('Expense') },
    ];
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';
    const canManage = canImplied(permissions, 'accounts.manage');

    const [accounts, setAccounts] = useState([]);
    const [subTypes, setSubTypes] = useState([]);
    const [loading, setLoading] = useState(false);
    const [typeFilter, setTypeFilter] = useState('');
    const [activeFilter, setActiveFilter] = useState('');

    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const [openingOpen, setOpeningOpen] = useState(false);
    const [openingDate, setOpeningDate] = useState('');
    const [openingAmounts, setOpeningAmounts] = useState({});
    const [openingSaving, setOpeningSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const fetchAccounts = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        Promise.all([
            axios.get('accounting/api/accounts'),
            axios.get('accounting/api/account-sub-types'),
        ])
            .then(([accRes, stRes]) => {
                setAccounts(accRes.data.data || []);
                setSubTypes(stRes.data.data || []);
            })
            .catch(() => { if (!silent) toast.error(t('Failed to load accounts')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { fetchAccounts(); }, [fetchAccounts]);
    useLiveRefresh(() => fetchAccounts({ silent: true }));

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'account_type', label: t('Type'), options: TYPE_OPTIONS },
        { key: 'is_active', label: t('Status'), options: [{ value: '1', label: t('Active') }, { value: '0', label: t('Inactive') }] },
    ], []);

    const filterValues = useMemo(() => ({ account_type: typeFilter, is_active: activeFilter }), [typeFilter, activeFilter]);

    const handleFilterChange = useCallback((values) => {
        setTypeFilter(values.account_type || '');
        setActiveFilter(values.is_active ?? '');
    }, []);

    // Order the flat list as a tree: parents before children, indented.
    const rows = useMemo(() => {
        const filtered = accounts.filter((a) =>
            (!typeFilter || a.account_type === typeFilter) &&
            (activeFilter === '' || String(a.is_active ? 1 : 0) === activeFilter)
        );
        const byParent = new Map();
        filtered.forEach((a) => {
            const pid = a.parent_id || 0;
            if (!byParent.has(pid)) byParent.set(pid, []);
            byParent.get(pid).push(a);
        });
        const ordered = [];
        const walk = (parentId, depth) => {
            (byParent.get(parentId) || [])
                .sort((x, y) => String(x.account_number).localeCompare(String(y.account_number)))
                .forEach((a) => {
                    ordered.push({ ...a, _depth: depth });
                    walk(a.id, depth + 1);
                });
        };
        walk(0, 0);
        // Orphans (parent filtered out or missing) still need to appear.
        filtered.forEach((a) => {
            if (!ordered.some((o) => o.id === a.id)) ordered.push({ ...a, _depth: 0 });
        });
        return ordered;
    }, [accounts, typeFilter, activeFilter]);

    // Sub-type dropdown options for the account form — filtered by the
    // selected account type; legacy codes not in the table are kept as an
    // option so editing an old account doesn't blank the field.
    const subTypeOptions = useMemo(() => {
        const opts = subTypes
            .filter((st) => st.account_type === form.account_type && st.is_active !== false)
            .map((st) => ({ value: st.code, label: st.name }));
        if (form.account_sub_type && !opts.some((o) => o.value === form.account_sub_type)) {
            opts.push({ value: form.account_sub_type, label: form.account_sub_type.replace(/_/g, ' ') });
        }
        return opts;
    }, [subTypes, form.account_type, form.account_sub_type]);

    const subTypeName = useCallback((account) => {
        const code = account.account_sub_type;
        if (!code) return null;
        const match = subTypes.find((st) => st.code === code && st.account_type === account.account_type);
        return match?.name || code.replace(/_/g, ' ');
    }, [subTypes]);

    const openCreate = () => { setEditing(null); setForm(EMPTY_FORM); setModalOpen(true); };
    const openEdit = (account) => {
        setEditing(account);
        setForm({
            account_number: account.account_number,
            name: account.name,
            account_type: account.account_type,
            account_sub_type: account.account_sub_type || '',
            parent_id: account.parent_id || '',
            description: account.description || '',
            is_active: account.is_active,
            is_payment_account: !!account.is_payment_account,
            bank_account_number: account.bank_account_number || '',
        });
        setModalOpen(true);
    };

    // Deep-link from the Payment Accounts tab's Edit action.
    useEffect(() => {
        if (editRequest) {
            openEdit(editRequest);
            onEditRequestHandled?.();
        }
    }, [editRequest]);

    const save = () => {
        setSaving(true);
        const payload = { ...form, parent_id: form.parent_id || null };
        const req = editing
            ? axios.put(`accounting/api/accounts/${editing.id}`, payload)
            : axios.post('accounting/api/accounts', payload);
        req.then((res) => {
            toast.success(res.data.message || t('Account saved'));
            setModalOpen(false);
            fetchAccounts();
        })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to save account')))
            .finally(() => setSaving(false));
    };

    const leafAccounts = useMemo(
        () => accounts.filter((a) => a.is_active && !String(a.account_sub_type || '').endsWith('_group')),
        [accounts],
    );

    const saveOpeningBalances = () => guard(async () => {
        const balances = leafAccounts
            .map((a) => ({ account_id: a.id, amount: parseFloat(openingAmounts[a.id]) || 0 }))
            .filter((b) => b.amount > 0);
        if (!balances.length) {
            toast.error(t('Enter at least one opening balance'));
            return;
        }
        setOpeningSaving(true);
        axios.post('accounting/api/journals/opening-balances', { entry_date: openingDate, balances, client_request_id: requestId() })
            .then((res) => {
                toast.success(res.data.message || t('Opening balances posted'));
                rotateRequestId();
                setOpeningOpen(false);
                setOpeningAmounts({});
                fetchAccounts();
            })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to post opening balances')))
            .finally(() => setOpeningSaving(false));
    });

    const toggleActive = (account) => {
        axios.put(`accounting/api/accounts/${account.id}`, {
            account_number: account.account_number,
            name: account.name,
            account_type: account.account_type,
            account_sub_type: account.account_sub_type,
            parent_id: account.parent_id,
            description: account.description,
            is_active: !account.is_active,
            is_payment_account: account.is_payment_account,
            bank_account_number: account.bank_account_number,
        })
            .then(() => { toast.success(account.is_active ? t('Account deactivated') : t('Account activated')); fetchAccounts(); })
            .catch((err) => toast.error(err.response?.data?.message || t('Failed to update account')));
    };

    const columns = useMemo(() => [
        { key: 'account_number', label: t('Code'), sortable: true, render: (r) => <span className="font-mono font-medium whitespace-nowrap">{r.account_number}</span> },
        { key: 'name', label: t('Account'), sortable: true, render: (r) => (
            <span className="whitespace-nowrap" style={{ paddingLeft: `${(r._depth || 0) * 20}px` }}>
                {r._depth > 0 && <span className="text-slate-300 dark:text-slate-600 mr-1">└</span>}
                <span className={r._depth === 0 ? 'font-semibold' : ''}>{r.name}</span>
            </span>
        ) },
        { key: 'account_type', label: t('Type'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${TYPE_BADGE[r.account_type] || ''}`}>{t(r.account_type)}</span>
        ) },
        { key: 'account_sub_type', label: t('Sub Type'), render: (r) => <span className="text-xs text-slate-500 whitespace-nowrap">{subTypeName(r) || '—'}</span> },
        { key: 'current_balance', label: t('Balance'), sortable: true, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.current_balance ?? 0, currencyCode)}</span> },
        { key: 'is_system', label: t('System'), className: 'text-center', render: (r) => r.is_system ? <span className="text-xs text-indigo-500 font-medium">{t('System')}</span> : <span className="text-slate-300 dark:text-slate-600">—</span> },
        { key: 'is_active', label: t('Status'), sortable: true, className: 'text-center', render: (r) => r.is_active
            ? <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">{t('Active')}</span>
            : <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300">{t('Inactive')}</span> },
    ], [formatCurrency, currencyCode, subTypeName, t]);

    const rowActions = (row) => {
        const actions = [
            { label: t('Ledger'), icon: ScrollText, onClick: () => onOpenLedger?.(row.id), show: !String(row.account_sub_type || '').endsWith('_group') },
        ];
        if (!canManage) return actions;
        actions.push(
            { label: t('Edit'), icon: Pencil, onClick: () => openEdit(row) },
            { label: row.is_active ? t('Deactivate') : t('Activate'), icon: row.is_active ? Ban : CheckCircle2, onClick: () => toggleActive(row) },
            { label: t('Delete'), icon: Trash2, danger: true, onClick: () => setDeleting(row) },
        );
        return actions;
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Chart of Accounts')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Hierarchical ledger accounts — system accounts power automatic POS postings')}</p>
                </div>
                {canManage && (
                    <div className="flex gap-2">
                        <Button variant="secondary" icon={Scale} onClick={() => { setOpeningDate(new Date().toISOString().slice(0, 10)); setOpeningOpen(true); }}>{t('Opening Balances')}</Button>
                        <Button icon={Plus} onClick={openCreate}>{t('New Account')}</Button>
                    </div>
                )}
            </div>

            <FilterDropdown variant="section" storageKey="accounting:coa-filters" filters={filterConfig} values={filterValues} onChange={handleFilterChange} onClear={() => handleFilterChange({})} />

            <DataTable
                title={t('Accounts')}
                columns={columns}
                data={rows}
                loading={loading}
                searchable
                exportable
                permissions={permissions}
                exportFilename="chart-of-accounts"
                emptyMessage={t('No accounts yet — run the accounting seeder to create the default chart.')}
                rowActions={rowActions}
                showAddedOn={false}
            />

            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit {number}', { number: editing.account_number }) : t('New Account')}
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setModalOpen(false)}>{t('Cancel')}</Button>
                        <Button onClick={save} loading={saving} disabled={!form.account_number || !form.name || !form.account_type}>{editing ? t('Save Changes') : t('Create Account')}</Button>
                    </div>
                }
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('Account Number')}</FormLabel>
                        <input
                            value={form.account_number}
                            onChange={(e) => setForm({ ...form, account_number: e.target.value })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono"
                            placeholder={t('e.g. 1010')}
                        />
                    </div>
                    <div>
                        <FormLabel required>{t('Name')}</FormLabel>
                        <input
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                            placeholder={t('e.g. Cash on Hand')}
                        />
                    </div>
                    <div>
                        <FormLabel required>{t('Type')}</FormLabel>
                        <select
                            value={form.account_type}
                            onChange={(e) => setForm({ ...form, account_type: e.target.value, account_sub_type: '' })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        >
                            <option value="">{t('Select type…')}</option>
                            {TYPE_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Sub Type')}</FormLabel>
                        <select
                            value={form.account_sub_type}
                            onChange={(e) => setForm({ ...form, account_sub_type: e.target.value })}
                            disabled={!form.account_type}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm disabled:opacity-50"
                        >
                            <option value="">{form.account_type ? t('Select sub type…') : t('Select a type first')}</option>
                            {subTypeOptions.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Parent Account')}</FormLabel>
                        <AsyncSelect
                            value={form.parent_id}
                            onChange={(v) => setForm({ ...form, parent_id: v })}
                            options={accounts.filter((a) => a.id !== editing?.id)}
                            valueKey="id"
                            itemLabel={(a) => `${a.account_number} — ${a.name}`}
                            placeholder={t('None (top-level)')}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Bank Account #')}</FormLabel>
                        <input
                            value={form.bank_account_number}
                            onChange={(e) => setForm({ ...form, bank_account_number: e.target.value })}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono"
                            placeholder={t('Optional')}
                        />
                    </div>
                    <div className="flex items-end pb-1">
                        <label className="inline-flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={!!form.is_payment_account}
                                onChange={(e) => setForm({ ...form, is_payment_account: e.target.checked })}
                                disabled={form.account_type !== 'asset'}
                                className="rounded border-slate-300 dark:border-slate-600 disabled:opacity-50"
                            />
                            {t('Payment account')}
                            <span className="text-xs text-slate-400">{t('(selectable on payment forms)')}</span>
                        </label>
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Description')}</FormLabel>
                        <textarea
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            rows={2}
                            className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                        />
                    </div>
                </div>
            </Modal>

            <Modal
                isOpen={openingOpen}
                onClose={() => setOpeningOpen(false)}
                title={t('Opening Balances')}
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setOpeningOpen(false)}>{t('Cancel')}</Button>
                        <Button onClick={saveOpeningBalances} loading={openingSaving} disabled={!openingDate}>{t('Post Opening Balances')}</Button>
                    </div>
                }
            >
                <p className="text-sm text-slate-500 dark:text-slate-400 mb-4">
                    {t("Enter each account's balance on its normal side as of the go-live date. The net difference is offset against Opening Balance Equity. Each save posts a new journal — an account can only be opened once; adjust a posted balance with a manual journal.")}
                </p>
                <div className="mb-4">
                    <FormLabel required>{t('As of Date')}</FormLabel>
                    <DateChooser
                        value={openingDate}
                        onChange={setOpeningDate}
                        buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm"
                    />
                </div>
                <div className="max-h-80 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-700 border border-slate-200 dark:border-slate-700 rounded-lg">
                    {leafAccounts.map((a) => (
                        <div key={a.id} className="flex items-center justify-between gap-3 px-3 py-2">
                            <div className="min-w-0">
                                <span className="font-mono text-xs text-slate-500 mr-2">{a.account_number}</span>
                                <span className="text-sm truncate">{a.name}</span>
                                <span className={`ml-2 inline-flex px-1.5 py-0.5 rounded text-[10px] font-medium capitalize ${TYPE_BADGE[a.account_type] || ''}`}>{a.account_type}</span>
                            </div>
                            <input
                                type="number"
                                min="0"
                                step="0.0001"
                                value={openingAmounts[a.id] ?? ''}
                                onChange={(e) => setOpeningAmounts({ ...openingAmounts, [a.id]: e.target.value })}
                                className="w-36 px-2 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-right font-mono"
                                placeholder="0.00"
                            />
                        </div>
                    ))}
                    {!leafAccounts.length && <div className="px-3 py-6 text-center text-sm text-slate-400">{t('No active posting accounts found.')}</div>}
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={() => {
                    axios.delete(`accounting/api/accounts/${deleting.id}`)
                        .then(() => { toast.success(t('Account deleted')); setDeleting(null); fetchAccounts(); })
                        .catch((err) => toast.error(err.response?.data?.message || t('Failed to delete account')));
                }}
                title={t('Delete Account')}
                message={t('Delete {number} {name}? Only accounts with no journal entries or children can be deleted.', { number: deleting?.account_number, name: deleting?.name })}
            />
        </div>
    );
}
