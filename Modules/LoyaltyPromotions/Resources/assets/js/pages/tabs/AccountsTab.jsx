import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Eye, PlusCircle } from 'lucide-react';
import {
    useToast, DataTable, Button, Modal, FormLabel,
    useServerTable, useCurrencyFormatter, useDateFormatter, useT,
} from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';

export default function AccountsTab({ canManage, canAdjust }) {
    const toast = useToast();
    const t = useT();
    const REASON_LABELS = {
        EARN: t('Earn'), REDEEM: t('Redeem'), MANUAL_ADJUSTMENT: t('Manual adjustment'),
        REFUND_EARN_REVERSAL: t('Refund earn reversal'), REFUND_REDEEM_RESTORAL: t('Refund redeem restoral'),
        VOID_EARN: t('Void earn'), VOID_REDEEM: t('Void redeem'), EXPIRE: t('Expire'),
    };
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { formatDateTime } = useDateFormatter();
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [showAdjust, setShowAdjust] = useState(false);
    const [adjustForm, setAdjustForm] = useState({ delta: '', reason: '' });
    const [adjusting, setAdjusting] = useState(false);
    const [tiers, setTiers] = useState([]);

    const table = useServerTable('loyalty/api/accounts', {
        defaultSort: 'current_balance',
        defaultDir: 'desc',
    });

    useEffect(() => {
        axios.get('loyalty/api/program').then((res) => {
            setTiers((res.data?.tiers || []).map((tier) => ({ value: tier.id, label: tier.name })));
        }).catch(() => {});
    }, []);

    const openDetail = async (row) => {
        setDetailLoading(true);
        setDetail({ customer: row.customer });
        try {
            const res = await axios.get(`loyalty/api/accounts/${row.customer_id}`);
            setDetail(res.data?.data || null);
        } catch (err) {
            toastLoadError(toast, err, t('Failed to load account'));
            setDetail(null);
        } finally {
            setDetailLoading(false);
        }
    };

    const openAdjust = (row) => {
        setDetail({ customer: row.customer, customer_id: row.customer_id });
        setAdjustForm({ delta: '', reason: '' });
        setShowAdjust(true);
    };

    const handleAdjust = async () => {
        const delta = parseInt(adjustForm.delta, 10);
        if (!delta) { toast.error(t('Enter a non-zero point delta')); return; }
        if ((adjustForm.reason || '').trim().length < 3) { toast.error(t('Reason is required (min 3 chars)')); return; }
        const customerId = detail?.customer?.id || detail?.customer_id;
        setAdjusting(true);
        try {
            const res = await axios.post(`loyalty/api/accounts/${customerId}/adjust`, {
                delta, reason: adjustForm.reason.trim(),
            });
            toast.success(res.data?.message || t('Points adjusted'));
            setShowAdjust(false);
            if (detail && detail.account) setDetail(res.data?.summary || detail);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to adjust points'));
        } finally {
            setAdjusting(false);
        }
    };

    const columns = [
        { key: 'customer', label: t('Customer'), render: (r) => (
            <div>
                <div className="font-medium text-slate-700 dark:text-slate-200">{r.customer?.name || `#${r.customer_id}`}</div>
                <div className="text-xs text-slate-400">{r.customer?.phone || r.customer?.code || ''}</div>
            </div>
        ) },
        { key: 'current_balance', label: t('Balance'), sortable: true, render: (r) => (
            <div>
                <div className="font-semibold text-slate-700 dark:text-slate-200">{formatAmount(r.current_balance)} {t('pts')}</div>
            </div>
        ) },
        { key: 'lifetime_points', label: t('Lifetime pts'), sortable: true, render: (r) => <span className="text-slate-500">{formatAmount(r.lifetime_points)}</span> },
        { key: 'lifetime_spent', label: t('Lifetime spend'), sortable: true, render: (r) => <span className="text-slate-500">{formatCurrency(r.lifetime_spent)}</span> },
        { key: 'tier_id', label: t('Tier'), render: (r) => (
            r.tier ? (
                <span className="px-2 py-0.5 rounded-full text-xs font-medium text-white" style={{ backgroundColor: r.tier.color || '#6366f1' }}>{r.tier.name}</span>
            ) : <span className="text-xs text-slate-400">{t('None')}</span>
        ) },
        { key: 'last_activity_at', label: t('Last activity'), sortable: true, render: (r) => (
            <span className="text-xs text-slate-500">{r.last_activity_at ? formatDateTime(r.last_activity_at) : '—'}</span>
        ) },
    ];

    const rowActions = [
        { label: t('View ledger'), icon: Eye, show: () => true, onClick: openDetail },
        { label: t('Adjust points'), icon: PlusCircle, show: () => canAdjust, onClick: openAdjust },
    ];

    return (
        <div className="space-y-4">
            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder={t('Search customers...')}
                exportFilename="loyalty-accounts"
                filters={[
                    { key: 'tier_id', label: t('Tier'), options: tiers },
                ]}
            />

            {/* Ledger drawer */}
            <Modal isOpen={!!detail && !showAdjust} onClose={() => setDetail(null)} title={t('Loyalty — {name}', { name: detail?.customer?.name || '' })} size="lg">
                <div className="p-6 max-h-[70vh] overflow-y-auto">
                    {detailLoading ? (
                        <div className="py-12 text-center text-slate-400">{t('Loading…')}</div>
                    ) : detail?.account ? (
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                <div className="rounded-xl bg-fuchsia-50 dark:bg-fuchsia-900/20 p-3">
                                    <div className="text-xs text-slate-500">{t('Balance')}</div>
                                    <div className="text-lg font-bold text-fuchsia-700 dark:text-fuchsia-300">{formatAmount(detail.account.current_balance)}</div>
                                    <div className="text-xs text-slate-400">{formatCurrency(detail.account.cash_value)}</div>
                                </div>
                                <div className="rounded-xl bg-slate-50 dark:bg-slate-800 p-3">
                                    <div className="text-xs text-slate-500">{t('Lifetime points')}</div>
                                    <div className="text-lg font-bold text-slate-700 dark:text-slate-200">{formatAmount(detail.account.lifetime_points)}</div>
                                </div>
                                <div className="rounded-xl bg-slate-50 dark:bg-slate-800 p-3">
                                    <div className="text-xs text-slate-500">{t('Lifetime spend')}</div>
                                    <div className="text-lg font-bold text-slate-700 dark:text-slate-200">{formatCurrency(detail.account.lifetime_spent)}</div>
                                </div>
                                <div className="rounded-xl bg-slate-50 dark:bg-slate-800 p-3">
                                    <div className="text-xs text-slate-500">{t('Tier')}</div>
                                    <div className="text-lg font-bold" style={{ color: detail.account.tier?.color || '#64748b' }}>
                                        {detail.account.tier?.name || t('None')}
                                    </div>
                                    {detail.account.tier && <div className="text-xs text-slate-400">×{detail.account.tier.earn_multiplier} {t('earn')}</div>}
                                </div>
                            </div>

                            {canAdjust && (
                                <div className="flex justify-end">
                                    <Button variant="secondary" size="sm" icon={PlusCircle} onClick={() => { setAdjustForm({ delta: '', reason: '' }); setShowAdjust(true); }}>
                                        {t('Adjust points')}
                                    </Button>
                                </div>
                            )}

                            <div>
                                <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">{t('Recent ledger entries')}</h4>
                                <div className="divide-y divide-slate-100 dark:divide-slate-800">
                                    {(detail.recent_transactions || []).map((txn) => (
                                        <div key={txn.id} className="py-2 flex items-center justify-between text-sm">
                                            <div>
                                                <span className="font-medium text-slate-700 dark:text-slate-200">{REASON_LABELS[txn.reason] || (txn.reason || '').replace(/_/g, ' ')}</span>
                                                {txn.notes && <div className="text-xs text-slate-400">{txn.notes}</div>}
                                                <div className="text-xs text-slate-400">{txn.created_at ? formatDateTime(txn.created_at) : ''}{txn.expires_at ? ` · ${t('expires')} ${formatDateTime(txn.expires_at)}` : ''}</div>
                                            </div>
                                            <span className={`font-semibold ${txn.delta >= 0 ? 'text-emerald-600' : 'text-rose-500'}`}>
                                                {txn.delta >= 0 ? '+' : ''}{formatAmount(txn.delta)}
                                            </span>
                                        </div>
                                    ))}
                                    {(detail.recent_transactions || []).length === 0 && (
                                        <div className="py-6 text-center text-slate-400 text-sm">{t('No ledger entries yet.')}</div>
                                    )}
                                </div>
                            </div>
                        </div>
                    ) : (
                        <div className="py-12 text-center text-slate-400">{t('Account data unavailable.')}</div>
                    )}
                </div>
            </Modal>

            {/* Adjust modal */}
            <Modal isOpen={showAdjust} onClose={() => setShowAdjust(false)} title={t('Adjust points — {name}', { name: detail?.customer?.name || '' })} size="md"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" onClick={() => setShowAdjust(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={handleAdjust} loading={adjusting}>{t('Apply')}</Button>
                    </div>
                }>
                <div className="p-6 space-y-4">
                    <div>
                        <FormLabel required>{t('Point delta (+ earn / − deduct)')}</FormLabel>
                        <input type="number" className={inputCls} value={adjustForm.delta} onChange={(e) => setAdjustForm((p) => ({ ...p, delta: e.target.value }))} placeholder={t('e.g. 500 or -200')} />
                    </div>
                    <div>
                        <FormLabel required>{t('Reason')}</FormLabel>
                        <input className={inputCls} value={adjustForm.reason} onChange={(e) => setAdjustForm((p) => ({ ...p, reason: e.target.value }))} placeholder={t('e.g. Goodwill credit for complaint #123')} />
                    </div>
                </div>
            </Modal>
        </div>
    );
}
