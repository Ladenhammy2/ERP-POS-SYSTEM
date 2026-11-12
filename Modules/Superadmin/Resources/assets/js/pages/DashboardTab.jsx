import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { Building2, CreditCard, Receipt, Handshake, Clock, TrendingUp } from 'lucide-react';
import { useToast, useLiveRefresh } from '@shared';
import useBillingFormatter from '../useBillingFormatter';

function KpiCard({ icon: Icon, label, value, sub, tone = 'indigo' }) {
    const tones = {
        indigo: 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400',
        green: 'bg-green-100 text-green-600 dark:bg-green-900/30 dark:text-green-400',
        amber: 'bg-amber-100 text-amber-600 dark:bg-amber-900/30 dark:text-amber-400',
        red: 'bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-400',
    };
    return (
        <div className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
            <div className="flex items-center gap-3">
                <div className={`flex h-9 w-9 items-center justify-center rounded-lg ${tones[tone]}`}>
                    <Icon className="h-4 w-4" />
                </div>
                <div className="min-w-0">
                    <p className="text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">{label}</p>
                    <p className="truncate text-lg font-semibold text-slate-800 dark:text-white">{value}</p>
                </div>
            </div>
            {sub && <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">{sub}</p>}
        </div>
    );
}

export default function DashboardTab() {
    const toast = useToast();
    const { bill } = useBillingFormatter();
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);

    const load = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get('superadmin/api/dashboard')
            .then((res) => setData(res.data.data))
            .catch(() => { if (!silent) toast.error('Failed to load dashboard'); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const trend = useMemo(() => {
        const entries = Object.entries(data?.revenue_trend || {});
        const max = Math.max(1, ...entries.map(([, v]) => Number(v) || 0));
        return entries.map(([month, total]) => ({ month, total: Number(total) || 0, pct: (Number(total) || 0) / max * 100 }));
    }, [data]);

    if (loading) return <div className="py-16 text-center text-sm text-slate-400">Loading…</div>;
    if (!data) return null;

    const subs = data.subscriptions || {};

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <KpiCard icon={Building2} label="Businesses" value={data.businesses_total}
                    sub={`${data.businesses_active} active · ${data.businesses_suspended} suspended`} />
                <KpiCard icon={Receipt} label="Subscriptions" value={(subs.active || 0) + (subs.trial || 0)}
                    sub={`${subs.trial || 0} trial · ${subs.expired || 0} expired · ${subs.pending || 0} pending`} />
                <KpiCard icon={TrendingUp} label="Revenue (month)" value={bill(data.revenue_this_month)}
                    sub={`${bill(data.revenue_total)} all time`} tone="green" />
                <KpiCard icon={CreditCard} label="Pending Payments" value={data.payments_pending}
                    sub={`${data.expiring_in_7_days} subscription(s) expire in 7 days`} tone="amber" />
            </div>

            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <KpiCard icon={Clock} label="New This Month" value={data.registrations_this_month} sub="registrations" />
                <KpiCard icon={Handshake} label="Affiliates" value={data.affiliates}
                    sub={`${bill(data.commissions_pending)} commissions pending`} />
            </div>

            {trend.length > 0 && (
                <div className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900">
                    <h3 className="mb-4 text-sm font-semibold text-slate-700 dark:text-slate-200">Revenue — last 12 months</h3>
                    <div className="flex h-32 items-end gap-2">
                        {trend.map((t) => (
                            <div key={t.month} className="flex flex-1 flex-col items-center gap-1">
                                <div className="w-full rounded-t bg-indigo-500/80 dark:bg-indigo-400/70"
                                    style={{ height: `${Math.max(t.pct, 2)}%` }}
                                    title={`${t.month}: ${bill(t.total)}`} />
                                <span className="text-[10px] text-slate-400">{t.month.slice(5)}</span>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
