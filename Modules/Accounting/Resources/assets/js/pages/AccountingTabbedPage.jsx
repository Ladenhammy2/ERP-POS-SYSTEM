import React, { useState, useEffect, useMemo, useCallback } from 'react';
import axios from 'axios';
import { BookOpen, Landmark, FileText, ArrowLeftRight, BarChart, Settings, Wallet, AlertTriangle, RefreshCw, Loader2 } from 'lucide-react';
import { Modal, useToast, useCurrencyFormatter, useDateFormatter, useT } from '@shared';
import ChartOfAccountsPage from './ChartOfAccountsPage';
import JournalsPage from './JournalsPage';
import TransfersPage from './TransfersPage';
import PaymentAccountsPage from './PaymentAccountsPage';
import ReconciliationPage from './ReconciliationPage';
import AccountingSettingsPage from './AccountingSettingsPage';
import AccountingReportsPage from './AccountingReportsPage';
import { canImplied } from '../permissions';

const SETTINGS_PERMISSIONS = ['accounts.manage', 'accounting.mappings', 'accounting.manage'];

export default function AccountingTabbedPage({ permissions = [] }) {
    const t = useT();
    const TABS = [
        { key: 'accounts', label: t('Chart of Accounts'), icon: Landmark, permission: 'accounting.view' },
        { key: 'journals', label: t('Journal Entries'), icon: FileText, permission: 'journals.view' },
        { key: 'transfers', label: t('Fund Transfers'), icon: ArrowLeftRight, permission: 'journals.view' },
        { key: 'payment-accounts', label: t('Payment Accounts'), icon: Wallet, permission: 'accounting.view' },
        { key: 'reconciliation', label: t('Reconciliation'), icon: RefreshCw, permission: 'journals.view' },
        { key: 'settings', label: t('Settings'), icon: Settings, anyPermission: SETTINGS_PERMISSIONS },
        { key: 'reports', label: t('Financial Reports'), icon: BarChart, permission: 'accounting.reports' },
    ];
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => tab.anyPermission
            ? tab.anyPermission.some((p) => canImplied(permissions, p))
            : !tab.permission || canImplied(permissions, tab.permission));
    }, [permissions, t]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('accounting_active_tab');
            const validKeys = visibleTabs.map((t) => t.key);
            if (saved && validKeys.includes(saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || 'accounts';
    });

    useEffect(() => {
        try {
            localStorage.setItem('accounting_active_tab', activeTab);
        } catch (e) {}
    }, [activeTab]);

    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    // "Ledger" row actions → jump to the reports tab's General Ledger.
    // CoA passes an account id; sub-types pass {subType: {code, account_type, name}}.
    const [ledgerRequest, setLedgerRequest] = useState(null);
    const openLedgerAccount = useCallback((accountId) => {
        setLedgerRequest({ accountId });
        setActiveTab('reports');
    }, []);
    const openLedgerSubType = useCallback((subType) => {
        setLedgerRequest({ subType });
        setActiveTab('reports');
    }, []);

    // "Edit" from the Payment Accounts tab → open the CoA account modal.
    const [editAccountRequest, setEditAccountRequest] = useState(null);
    const openEditAccount = useCallback((account) => {
        setEditAccountRequest(account);
        setActiveTab('accounts');
    }, []);

    // ── Financial integrity alert (unposted / suspense-routed postings) ──
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const [integrity, setIntegrity] = useState(null);
    const [showIntegrity, setShowIntegrity] = useState(false);
    const [reposting, setReposting] = useState(null);
    const canViewIntegrity = canImplied(permissions, 'accounting.reports');

    const fetchIntegrity = useCallback(() => {
        axios.get('accounting/api/accounting/integrity/unposted')
            .then((res) => setIntegrity(res.data.data || null))
            .catch(() => setIntegrity(null));
    }, []);

    useEffect(() => {
        if (canViewIntegrity) fetchIntegrity();
    }, [canViewIntegrity, fetchIntegrity]);

    const issueCount = (integrity?.unposted_count || 0) + (integrity?.suspense_count || 0) + (integrity?.balance_drift_count || 0);

    const handleRepost = async (issue) => {
        setReposting(`${issue.source_type}:${issue.source_id}`);
        try {
            await axios.post('accounting/api/accounting/integrity/repost', {
                source_type: issue.source_type,
                source_id: issue.source_id,
            });
            toast.success(t('Journal posted for {label} {ref}', { label: issue.label, ref: issue.reference || '' }));
            fetchIntegrity();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Repost failed'));
        } finally {
            setReposting(null);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                    <BookOpen className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Accounting')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Double-entry ledger — chart of accounts, journals, mappings and financial statements.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {tab.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {canViewIntegrity && issueCount > 0 && (
                <button
                    onClick={() => setShowIntegrity(true)}
                    className="w-full flex items-center gap-3 px-4 py-3 rounded-xl border border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 text-left hover:bg-amber-100 dark:hover:bg-amber-900/30 transition"
                >
                    <AlertTriangle className="w-5 h-5 text-amber-500 shrink-0" />
                    <div className="flex-1 text-sm">
                        <span className="font-semibold text-amber-800 dark:text-amber-300">
                            {[
                                integrity.unposted_count > 0 && t('{n} transaction(s) not posted to the ledger', { n: integrity.unposted_count }),
                                integrity.suspense_count > 0 && t('{n} journal(s) routed to Suspense', { n: integrity.suspense_count }),
                                integrity.balance_drift_count > 0 && t('{n} account(s) out of balance', { n: integrity.balance_drift_count }),
                            ].filter(Boolean).join(' · ')}
                        </span>
                        <span className="text-amber-700 dark:text-amber-400"> — {t('click to review and repost.')}</span>
                    </div>
                </button>
            )}

            {activeTab === 'accounts' && <ChartOfAccountsPage permissions={permissions} onOpenLedger={openLedgerAccount} editRequest={editAccountRequest} onEditRequestHandled={() => setEditAccountRequest(null)} />}
            {activeTab === 'journals' && <JournalsPage permissions={permissions} />}
            {activeTab === 'transfers' && <TransfersPage permissions={permissions} />}
            {activeTab === 'payment-accounts' && <PaymentAccountsPage permissions={permissions} onOpenLedger={openLedgerAccount} onEditAccount={openEditAccount} />}
            {activeTab === 'reconciliation' && <ReconciliationPage permissions={permissions} />}
            {activeTab === 'settings' && <AccountingSettingsPage permissions={permissions} onOpenLedgerSubType={openLedgerSubType} />}
            {activeTab === 'reports' && <AccountingReportsPage permissions={permissions} ledgerRequest={ledgerRequest} onLedgerRequestHandled={() => setLedgerRequest(null)} />}

            <Modal
                isOpen={showIntegrity}
                onClose={() => setShowIntegrity(false)}
                title={t('Financial Integrity — Unposted & Suspense Transactions')}
                size="xl"
            >
                <div className="space-y-6">
                    {integrity?.unposted?.length > 0 && (
                        <div>
                            <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-2">
                                {t('Not posted to the ledger ({n})', { n: integrity.unposted_count })}
                            </h4>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mb-3">
                                {t('These records never produced a journal — usually a closed accounting period or a posting error. Reposting is idempotent.')}
                            </p>
                            <div className="border border-slate-200 dark:border-slate-700 rounded-lg overflow-hidden">
                                <table className="w-full text-sm">
                                    <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                                        <tr>
                                            <th className="px-3 py-2 text-left">{t('Type')}</th>
                                            <th className="px-3 py-2 text-left">{t('Reference')}</th>
                                            <th className="px-3 py-2 text-left">{t('Date')}</th>
                                            <th className="px-3 py-2 text-right">{t('Amount')}</th>
                                            <th className="px-3 py-2 text-right">{t('Action')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {integrity.unposted.map((i) => (
                                            <tr key={`${i.source_type}-${i.source_id}`}>
                                                <td className="px-3 py-2 text-slate-700 dark:text-slate-200">{i.label}</td>
                                                <td className="px-3 py-2 text-slate-500 dark:text-slate-400">
                                                    {i.reference || '—'}
                                                    {i.posting_error && (
                                                        <div className="text-xs text-red-500 dark:text-red-400 mt-0.5 max-w-xs">{i.posting_error}</div>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-slate-500 dark:text-slate-400">{i.date ? formatDate(i.date) : '—'}</td>
                                                <td className="px-3 py-2 text-right text-slate-700 dark:text-slate-200">{i.amount != null ? formatCurrency(i.amount) : '—'}</td>
                                                <td className="px-3 py-2 text-right">
                                                    <button
                                                        onClick={() => handleRepost(i)}
                                                        disabled={reposting === `${i.source_type}:${i.source_id}`}
                                                        className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800 rounded-lg hover:bg-indigo-50 dark:hover:bg-indigo-900/30 disabled:opacity-50"
                                                    >
                                                        {reposting === `${i.source_type}:${i.source_id}`
                                                            ? <Loader2 className="w-3 h-3 animate-spin" />
                                                            : <RefreshCw className="w-3 h-3" />}
                                                        {t('Repost')}
                                                    </button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {integrity?.suspense?.length > 0 && (
                        <div>
                            <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-2">
                                {t('Posted to Suspense ({n})', { n: integrity.suspense_count })}
                            </h4>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mb-3">
                                {t('These journals contain lines routed to the Suspense account because an account mapping was missing. Fix the mapping in Settings → Account Mappings, then repost the source document.')}
                            </p>
                            <div className="border border-slate-200 dark:border-slate-700 rounded-lg overflow-hidden">
                                <table className="w-full text-sm">
                                    <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                                        <tr>
                                            <th className="px-3 py-2 text-left">{t('Journal')}</th>
                                            <th className="px-3 py-2 text-left">{t('Type')}</th>
                                            <th className="px-3 py-2 text-left">{t('Reference')}</th>
                                            <th className="px-3 py-2 text-left">{t('Date')}</th>
                                            <th className="px-3 py-2 text-right">{t('Suspense Amount')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {integrity.suspense.map((j) => (
                                            <tr key={j.journal_id}>
                                                <td className="px-3 py-2 text-slate-700 dark:text-slate-200 font-medium">{j.journal_no}</td>
                                                <td className="px-3 py-2 text-slate-500 dark:text-slate-400">{j.label}</td>
                                                <td className="px-3 py-2 text-slate-500 dark:text-slate-400">{j.reference || '—'}</td>
                                                <td className="px-3 py-2 text-slate-500 dark:text-slate-400">{j.date ? formatDate(j.date) : '—'}</td>
                                                <td className="px-3 py-2 text-right text-amber-600 dark:text-amber-400">{formatCurrency(j.amount)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {integrity?.balance_drift?.length > 0 && (
                        <div>
                            <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-2">
                                {t('Balance drift ({n})', { n: integrity.balance_drift_count })}
                            </h4>
                            <p className="text-xs text-slate-500 dark:text-slate-400 mb-3">
                                {t("These accounts' stored balances don't match the sum of their posted journal lines — reports built on them are wrong by the drift amount. Correct with")} <code>php artisan accounting:verify --fix</code>.
                            </p>
                            <div className="border border-slate-200 dark:border-slate-700 rounded-lg overflow-hidden">
                                <table className="w-full text-sm">
                                    <thead className="bg-slate-50 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400">
                                        <tr>
                                            <th className="px-3 py-2 text-left">{t('Account')}</th>
                                            <th className="px-3 py-2 text-right">{t('Expected')}</th>
                                            <th className="px-3 py-2 text-right">{t('Stored')}</th>
                                            <th className="px-3 py-2 text-right">{t('Drift')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {integrity.balance_drift.map((a) => (
                                            <tr key={a.account_id}>
                                                <td className="px-3 py-2 text-slate-700 dark:text-slate-200">{a.account_number} {a.name}</td>
                                                <td className="px-3 py-2 text-right text-slate-700 dark:text-slate-200">{formatCurrency(a.expected)}</td>
                                                <td className="px-3 py-2 text-right text-slate-500 dark:text-slate-400">{formatCurrency(a.actual)}</td>
                                                <td className="px-3 py-2 text-right font-medium text-red-600 dark:text-red-400">{formatCurrency(a.drift)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {issueCount === 0 && (
                        <p className="text-sm text-slate-500 dark:text-slate-400 py-6 text-center">
                            {t('All operational transactions have posted journals — nothing to review.')}
                        </p>
                    )}
                </div>
            </Modal>
        </div>
    );
}
