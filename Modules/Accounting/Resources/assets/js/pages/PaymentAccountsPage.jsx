import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Wallet, Plus, ArrowDownToLine, ArrowUpFromLine, ArrowLeftRight, ScrollText, Pencil, Link2, AlertTriangle } from 'lucide-react';
import { canImplied } from '../permissions';
import {
    DataTable, Modal, Button, FormLabel,
    AsyncSelect, DateChooser,
    useCurrencyFormatter, useCompanySettings, useToast, useIdempotentSubmit, useLiveRefresh,
} from '@shared';

const EMPTY_ACCOUNT_FORM = { account_number: '', name: '', account_sub_type: '', bank_account_number: '', description: '' };
const EMPTY_MOVEMENT = { account_id: '', contra_account_id: '', amount: '', entry_date: new Date().toISOString().slice(0, 10), memo: '' };
const EMPTY_TRANSFER = { from_account_id: '', to_account_id: '', amount: '', entry_date: new Date().toISOString().slice(0, 10), memo: '' };

const accountLabel = (a) => (a ? `${a.account_number} — ${a.name}` : '—');

export default function PaymentAccountsPage({ permissions = [], onOpenLedger, onEditAccount }) {
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';
    const canManage = canImplied(permissions, 'accounts.manage');
    const canMoveMoney = canImplied(permissions, 'payments.manage');
    const canTransfer = canImplied(permissions, 'journals.create');

    const [accounts, setAccounts] = useState([]);
    const [allAccounts, setAllAccounts] = useState([]);
    const [subTypes, setSubTypes] = useState([]);
    const [totalLiquidity, setTotalLiquidity] = useState(0);
    const [unlinked, setUnlinked] = useState([]);
    const [linkTarget, setLinkTarget] = useState(null); // unlinked row being assigned
    const [linkAccountId, setLinkAccountId] = useState('');
    const [loading, setLoading] = useState(false);

    const [accountForm, setAccountForm] = useState(EMPTY_ACCOUNT_FORM);
    const [accountOpen, setAccountOpen] = useState(false);
    const [movement, setMovement] = useState(EMPTY_MOVEMENT);
    const [movementKind, setMovementKind] = useState(null); // 'deposit' | 'withdraw'
    const [transfer, setTransfer] = useState(EMPTY_TRANSFER);
    const [transferOpen, setTransferOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const fetchAll = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        Promise.all([
            axios.get('accounting/api/payment-accounts'),
            axios.get('accounting/api/accounts'),
            axios.get('accounting/api/account-sub-types'),
            axios.get('accounting/api/payment-accounts/unlinked'),
        ])
            .then(([paRes, accRes, stRes, ulRes]) => {
                setAccounts(paRes.data.data || []);
                setTotalLiquidity(parseFloat(paRes.data.total_liquidity) || 0);
                setAllAccounts(accRes.data.data || []);
                setSubTypes(stRes.data.data || []);
                setUnlinked(ulRes.data.data || []);
            })
            .catch(() => { if (!silent) toast.error('Failed to load payment accounts'); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { fetchAll(); }, [fetchAll]);
    useLiveRefresh(() => fetchAll({ silent: true }));

    const accountById = useMemo(() => {
        const map = new Map();
        allAccounts.forEach((a) => map.set(String(a.id), a));
        return map;
    }, [allAccounts]);

    const subTypeName = useCallback((account) => {
        const match = subTypes.find((st) => st.code === account.account_sub_type && st.account_type === account.account_type);
        return match?.name || (account.account_sub_type ? account.account_sub_type.replace(/_/g, ' ') : null);
    }, [subTypes]);

    const assetSubTypeOptions = useMemo(() =>
        subTypes
            .filter((st) => st.account_type === 'asset' && st.is_active !== false && !st.code.endsWith('_group'))
            .map((st) => ({ value: st.code, label: st.name })),
    [subTypes]);

    // Contra accounts for deposit/withdraw — mirrors the backend rules:
    // deposits credit equity/liability only (income would fabricate
    // revenue); withdrawals debit asset/expense/equity/liability.
    const contraOptions = useMemo(() => {
        const exclude = String(movement.account_id || '');
        const allowedTypes = movementKind === 'deposit'
            ? ['equity', 'liability']
            : ['asset', 'expense', 'equity', 'liability'];
        return allAccounts.filter((a) =>
            a.is_active
            && String(a.id) !== exclude
            && allowedTypes.includes(a.account_type)
            && !(a.account_sub_type || '').endsWith('_group'));
    }, [allAccounts, movement.account_id, movementKind]);

    const movementAmount = parseFloat(movement.amount) || 0;
    const movementAccount = accountById.get(String(movement.account_id));
    const withdrawInsufficient = movementKind === 'withdraw' && !!movementAccount
        && movementAmount > parseFloat(movementAccount.current_balance || 0) + 0.0001;

    const transferAmount = parseFloat(transfer.amount) || 0;
    const transferFrom = accountById.get(String(transfer.from_account_id));
    const transferInsufficient = !!transferFrom && transferAmount > parseFloat(transferFrom.current_balance || 0) + 0.0001;

    const openMovement = (kind, account = null) => {
        setMovementKind(kind);
        setMovement({ ...EMPTY_MOVEMENT, account_id: account?.id || '' });
    };

    const openTransfer = (account = null) => {
        setTransfer({ ...EMPTY_TRANSFER, from_account_id: account?.id || '' });
        setTransferOpen(true);
    };

    const saveAccount = () => {
        setSaving(true);
        axios.post('accounting/api/accounts', {
            ...accountForm,
            account_type: 'asset',
            is_payment_account: true,
        })
            .then((res) => {
                toast.success(res.data.message || 'Payment account created');
                setAccountOpen(false);
                setAccountForm(EMPTY_ACCOUNT_FORM);
                fetchAll();
            })
            .catch((err) => toast.error(err.response?.data?.message || 'Failed to create payment account'))
            .finally(() => setSaving(false));
    };

    const saveMovement = () => guard(async () => {
        setSaving(true);
        const payload = {
            account_id: movement.account_id,
            amount: movementAmount,
            entry_date: movement.entry_date,
            memo: movement.memo,
            client_request_id: requestId(),
            ...(movementKind === 'deposit'
                ? { credit_account_id: movement.contra_account_id }
                : { debit_account_id: movement.contra_account_id }),
        };
        try {
            const res = await axios.post(`accounting/api/payment-accounts/${movementKind}`, payload);
            toast.success(res.data.message || 'Saved as draft');
            rotateRequestId();
            setMovementKind(null);
            setMovement(EMPTY_MOVEMENT);
            fetchAll();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save');
        } finally {
            setSaving(false);
        }
    });

    const saveTransfer = () => guard(async () => {
        setSaving(true);
        try {
            const res = await axios.post('accounting/api/account-transfers', { ...transfer, amount: transferAmount, client_request_id: requestId() });
            toast.success(res.data.message || 'Transfer saved as draft');
            rotateRequestId();
            setTransferOpen(false);
            setTransfer(EMPTY_TRANSFER);
            fetchAll();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save transfer');
        } finally {
            setSaving(false);
        }
    });

    const columns = useMemo(() => [
        { key: 'account_number', label: 'Code', sortable: true, render: (r) => <span className="font-mono font-medium whitespace-nowrap">{r.account_number}</span> },
        { key: 'name', label: 'Account', sortable: true, render: (r) => <span className="font-medium whitespace-nowrap">{r.name}</span> },
        { key: 'account_sub_type', label: 'Sub Type', render: (r) => <span className="text-xs text-slate-500 whitespace-nowrap capitalize">{subTypeName(r) || '—'}</span> },
        { key: 'bank_account_number', label: 'Account #', render: (r) => <span className="font-mono text-xs whitespace-nowrap">{r.bank_account_number || '—'}</span> },
        { key: 'branch', label: 'Branch', render: (r) => <span className="text-xs text-slate-500 whitespace-nowrap">{r.branch?.name || 'All branches'}</span> },
        { key: 'current_balance', label: 'Balance', sortable: true, className: 'text-right', render: (r) => <span className="font-semibold whitespace-nowrap">{formatCurrency(r.current_balance ?? 0, currencyCode)}</span> },
        { key: 'is_system', label: 'System', className: 'text-center', render: (r) => r.is_system ? <span className="text-xs text-indigo-500 font-medium">System</span> : <span className="text-slate-300 dark:text-slate-600">—</span> },
    ], [formatCurrency, currencyCode, subTypeName]);

    const rowActions = useCallback((row) => {
        const actions = [
            { label: 'Account Book', icon: ScrollText, onClick: () => onOpenLedger?.(row.id) },
        ];
        if (canMoveMoney) {
            actions.push(
                { label: 'Deposit', icon: ArrowDownToLine, onClick: () => openMovement('deposit', row) },
                { label: 'Withdraw', icon: ArrowUpFromLine, onClick: () => openMovement('withdraw', row) },
            );
        }
        if (canTransfer) {
            actions.push({ label: 'Transfer', icon: ArrowLeftRight, onClick: () => openTransfer(row) });
        }
        if (canManage) {
            actions.push({ label: 'Edit', icon: Pencil, onClick: () => onEditAccount?.(row) });
        }
        return actions;
    }, [canMoveMoney, canTransfer, canManage, onOpenLedger, onEditAccount]);

    const saveLink = () => {
        if (!linkTarget || !linkAccountId) return;
        setSaving(true);
        const isSuspense = linkTarget.kind === 'suspense';
        const payload = isSuspense
            ? { journal_id: linkTarget.journal_id, account_id: linkAccountId, client_request_id: requestId() }
            : { source_type: linkTarget.source_type, source_id: linkTarget.source_id, account_id: linkAccountId };
        const promise = isSuspense
            ? axios.post('accounting/api/payment-accounts/link-suspense', payload)
            : axios.patch('accounting/api/payment-accounts/link', payload);
        promise
            .then((res) => {
                toast.success(res.data.message || (isSuspense ? 'Suspense reclassified' : 'Payment account linked'));
                setLinkTarget(null);
                setLinkAccountId('');
                if (isSuspense) rotateRequestId();
                fetchAll();
            })
            .catch((err) => toast.error(err.response?.data?.message || 'Failed to link account'))
            .finally(() => setSaving(false));
    };

    const unlinkedColumns = useMemo(() => [
        { key: 'type', label: 'Type', render: (r) => <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300 whitespace-nowrap">{r.type}</span> },
        { key: 'payment_no', label: 'Payment #', sortable: true, render: (r) => <span className="font-mono text-xs whitespace-nowrap">{r.payment_no}</span> },
        { key: 'document_no', label: 'Document', render: (r) => <span className="font-mono text-xs whitespace-nowrap">{r.document_no || '—'}</span> },
        { key: 'party', label: 'Party', render: (r) => <span className="text-xs whitespace-nowrap">{r.party || '—'}</span> },
        { key: 'payment_method', label: 'Method', render: (r) => <span className="text-xs capitalize whitespace-nowrap">{(r.payment_method || '').replace(/_/g, ' ').toLowerCase() || '—'}</span> },
        { key: 'current_account', label: 'Posts To', render: (r) => <span className="text-xs whitespace-nowrap text-slate-500">{r.current_account || '—'}</span> },
        { key: 'payment_date', label: 'Date', sortable: true, format: 'date' },
        { key: 'amount', label: 'Amount', sortable: true, className: 'text-right', render: (r) => <span className="font-medium whitespace-nowrap">{formatCurrency(r.amount, currencyCode)}</span> },
    ], [formatCurrency, currencyCode]);

    const unlinkedRowActions = useCallback((row) => (
        canMoveMoney ? [{ label: row.kind === 'suspense' ? 'Reclass' : 'Link Account', icon: Link2, onClick: () => { setLinkTarget(row); setLinkAccountId(''); } }] : []
    ), [canMoveMoney]);

    const totals = useMemo(() => ({
        current_balance: (rows) => formatCurrency(rows.reduce((s, r) => s + (parseFloat(r.current_balance) || 0), 0), currencyCode),
    }), [formatCurrency, currencyCode]);

    const balanceHint = (account, bad) => account ? (
        <div className={`mt-1 text-xs ${bad ? 'text-red-500 font-medium' : 'text-slate-400'}`}>
            Available: {formatCurrency(account.current_balance ?? 0, currencyCode)}
            {bad && ' — insufficient balance'}
        </div>
    ) : null;

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Payment Accounts</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">Cash drawers, bank accounts and gateways — balances are maintained by the ledger</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {canMoveMoney && (
                        <>
                            <Button variant="secondary" icon={ArrowDownToLine} onClick={() => openMovement('deposit')}>Deposit</Button>
                            <Button variant="secondary" icon={ArrowUpFromLine} onClick={() => openMovement('withdraw')}>Withdraw</Button>
                        </>
                    )}
                    {canTransfer && (
                        <Button variant="secondary" icon={ArrowLeftRight} onClick={() => openTransfer()}>Transfer</Button>
                    )}
                    {canManage && <Button icon={Plus} onClick={() => { setAccountForm(EMPTY_ACCOUNT_FORM); setAccountOpen(true); }}>New Payment Account</Button>}
                </div>
            </div>

            <div className="rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800/50 px-5 py-4 flex items-center gap-4 w-fit">
                <div className="w-10 h-10 rounded-lg bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center">
                    <Wallet className="w-5 h-5 text-emerald-600 dark:text-emerald-400" />
                </div>
                <div>
                    <div className="text-xs font-medium uppercase tracking-wide text-slate-400">Total Liquidity</div>
                    <div className="text-xl font-bold text-gray-800 dark:text-white">{formatCurrency(totalLiquidity, currencyCode)}</div>
                    <div className="text-xs text-slate-400">{accounts.length} active payment account{accounts.length === 1 ? '' : 's'}</div>
                </div>
            </div>

            <DataTable
                title="Payment Accounts"
                columns={columns}
                data={accounts}
                loading={loading}
                searchable
                exportable
                permissions={permissions}
                exportFilename="payment-accounts"
                emptyMessage="No payment accounts — create one or flag an existing asset account as a payment account."
                rowActions={rowActions}
                totals={totals}
                showAddedOn={false}
                onRowClick={(r) => onOpenLedger?.(r.id)}
            />

            {/* Unlinked payments — UltimatePOS-style "link later" flag */}
            {unlinked.length > 0 && (
                <div className="space-y-3">
                    <div className="flex items-center gap-2.5 rounded-xl border border-amber-200 dark:border-amber-800/50 bg-amber-50 dark:bg-amber-900/20 px-4 py-3">
                        <AlertTriangle className="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" />
                        <p className="text-sm text-amber-700 dark:text-amber-300">
                            <span className="font-semibold">{unlinked.length} payment{unlinked.length === 1 ? '' : 's'}</span>
                            {' '}recorded without a payment account. They currently post to the account shown under "Posts To" — link them to a specific account to repost.
                        </p>
                    </div>
                    <DataTable
                        title="Unlinked Payments"
                        columns={unlinkedColumns}
                        data={unlinked}
                        searchable
                        exportable
                        permissions={permissions}
                        exportFilename="unlinked-payments"
                        rowActions={unlinkedRowActions}
                        showAddedOn={false}
                    />
                </div>
            )}

            {/* New payment account */}
            <Modal
                isOpen={accountOpen}
                onClose={() => setAccountOpen(false)}
                title="New Payment Account"
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setAccountOpen(false)}>Cancel</Button>
                        <Button onClick={saveAccount} loading={saving} disabled={!accountForm.account_number || !accountForm.name}>Create Account</Button>
                    </div>
                }
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>Account Number</FormLabel>
                        <input value={accountForm.account_number} onChange={(e) => setAccountForm({ ...accountForm, account_number: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono" placeholder="e.g. 1070" />
                    </div>
                    <div>
                        <FormLabel required>Name</FormLabel>
                        <input value={accountForm.name} onChange={(e) => setAccountForm({ ...accountForm, name: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder="e.g. Petty Cash" />
                    </div>
                    <div>
                        <FormLabel>Sub Type</FormLabel>
                        <select value={accountForm.account_sub_type} onChange={(e) => setAccountForm({ ...accountForm, account_sub_type: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm">
                            <option value="">Select sub type…</option>
                            {assetSubTypeOptions.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>Bank Account #</FormLabel>
                        <input value={accountForm.bank_account_number} onChange={(e) => setAccountForm({ ...accountForm, bank_account_number: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm font-mono" placeholder="Optional" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Description</FormLabel>
                        <textarea value={accountForm.description} onChange={(e) => setAccountForm({ ...accountForm, description: e.target.value })} rows={2} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                </div>
            </Modal>

            {/* Deposit / Withdraw */}
            <Modal
                isOpen={!!movementKind}
                onClose={() => setMovementKind(null)}
                title={movementKind === 'deposit' ? 'Deposit Funds' : 'Withdraw Funds'}
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setMovementKind(null)}>Cancel</Button>
                        <Button onClick={saveMovement} loading={saving} disabled={withdrawInsufficient || !movement.account_id || !movement.contra_account_id || !(movementAmount > 0)}>
                            {movementKind === 'deposit' ? 'Post Deposit' : 'Post Withdrawal'}
                        </Button>
                    </div>
                }
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{movementKind === 'deposit' ? 'Deposit To' : 'Withdraw From'}</FormLabel>
                        <AsyncSelect value={movement.account_id} onChange={(v) => setMovement({ ...movement, account_id: v, contra_account_id: '' })} options={accounts} valueKey="id" itemLabel={accountLabel} placeholder="Payment account" />
                        {movementKind === 'withdraw' && balanceHint(movementAccount, withdrawInsufficient)}
                    </div>
                    <div>
                        <FormLabel required>{movementKind === 'deposit' ? 'Credit Account (source of funds)' : 'Debit Account (use of funds)'}</FormLabel>
                        <AsyncSelect value={movement.contra_account_id} onChange={(v) => setMovement({ ...movement, contra_account_id: v })} options={contraOptions} valueKey="id" itemLabel={accountLabel} placeholder="e.g. Owner's Equity, Expense…" />
                    </div>
                    <div>
                        <FormLabel required>Amount</FormLabel>
                        <input type="number" min="0" step="0.01" value={movement.amount} onChange={(e) => setMovement({ ...movement, amount: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div>
                        <FormLabel required>Date</FormLabel>
                        <DateChooser value={movement.entry_date} onChange={(v) => setMovement({ ...movement, entry_date: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Memo</FormLabel>
                        <input value={movement.memo} onChange={(e) => setMovement({ ...movement, memo: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder="Optional" />
                    </div>
                </div>
            </Modal>

            {/* Transfer between payment accounts */}
            <Modal
                isOpen={transferOpen}
                onClose={() => setTransferOpen(false)}
                title="Transfer Between Payment Accounts"
                size="lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setTransferOpen(false)}>Cancel</Button>
                        <Button onClick={saveTransfer} loading={saving} disabled={transferInsufficient || !transfer.from_account_id || !transfer.to_account_id || !(transferAmount > 0)}>Post Transfer</Button>
                    </div>
                }
            >
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>From Account (credit)</FormLabel>
                        <AsyncSelect value={transfer.from_account_id} onChange={(v) => setTransfer({ ...transfer, from_account_id: v })} options={accounts} valueKey="id" itemLabel={accountLabel} placeholder="Source" />
                        {balanceHint(transferFrom, transferInsufficient)}
                    </div>
                    <div>
                        <FormLabel required>To Account (debit)</FormLabel>
                        <AsyncSelect value={transfer.to_account_id} onChange={(v) => setTransfer({ ...transfer, to_account_id: v })} options={accounts} valueKey="id" itemLabel={accountLabel} placeholder="Destination" />
                    </div>
                    <div>
                        <FormLabel required>Amount</FormLabel>
                        <input type="number" min="0" step="0.01" value={transfer.amount} onChange={(e) => setTransfer({ ...transfer, amount: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div>
                        <FormLabel required>Date</FormLabel>
                        <DateChooser value={transfer.entry_date} onChange={(v) => setTransfer({ ...transfer, entry_date: v })} buttonClassName="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>Memo</FormLabel>
                        <input value={transfer.memo} onChange={(e) => setTransfer({ ...transfer, memo: e.target.value })} className="mt-1 w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm" placeholder="Optional" />
                    </div>
                </div>
            </Modal>

            {/* Link an unlinked payment or reclassify a suspense journal */}
            <Modal
                isOpen={!!linkTarget}
                onClose={() => setLinkTarget(null)}
                title={linkTarget?.kind === 'suspense' ? 'Reclassify Suspense' : 'Link Payment Account'}
                size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setLinkTarget(null)}>Cancel</Button>
                        <Button onClick={saveLink} loading={saving} disabled={!linkAccountId}>
                            {linkTarget?.kind === 'suspense' ? 'Reclass &amp; Post' : 'Link &amp; Repost'}
                        </Button>
                    </div>
                }
            >
                {linkTarget && (
                    <div className="space-y-4">
                        <div className="rounded-lg bg-slate-50 dark:bg-slate-800 px-4 py-3 text-sm space-y-1">
                            <div className="flex justify-between"><span className="text-slate-400">{linkTarget.kind === 'suspense' ? 'Journal' : 'Payment'}</span><span className="font-mono font-medium text-slate-700 dark:text-slate-200">{linkTarget.payment_no}</span></div>
                            <div className="flex justify-between"><span className="text-slate-400">Type</span><span className="text-slate-700 dark:text-slate-200">{linkTarget.type}</span></div>
                            <div className="flex justify-between"><span className="text-slate-400">Amount</span><span className="font-semibold text-slate-700 dark:text-slate-200">{formatCurrency(linkTarget.amount, currencyCode)}</span></div>
                            <div className="flex justify-between"><span className="text-slate-400">Currently posts to</span><span className="text-slate-500">{linkTarget.current_account || '—'}</span></div>
                        </div>
                        <div>
                            <FormLabel required>Payment Account</FormLabel>
                            <AsyncSelect value={linkAccountId} onChange={setLinkAccountId} options={accounts} valueKey="id" itemLabel={accountLabel} placeholder="Choose a payment account" />
                            <p className="mt-1.5 text-xs text-slate-400">
                                {linkTarget.kind === 'suspense'
                                    ? 'A correction journal moves the suspense balance to this account.'
                                    : "The payment's journal is reposted so the tender line moves to this account."}
                            </p>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
