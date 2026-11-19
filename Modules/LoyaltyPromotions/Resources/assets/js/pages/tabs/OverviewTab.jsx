import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Coins, Wallet, TrendingUp, TrendingDown, Clock, Tag, AlertTriangle, Users } from 'lucide-react';
import { KpiCard, useToast, useCurrencyFormatter } from '@shared';
import { toastLoadError } from '@app/lib/loadError';

export default function OverviewTab() {
    const toast = useToast();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        let cancelled = false;
        axios.get('loyalty/api/reports/overview')
            .then((res) => { if (!cancelled) setData(res.data?.data || null); })
            .catch((err) => toastLoadError(toast, err, 'Failed to load loyalty overview'))
            .finally(() => { if (!cancelled) setLoading(false); });
        return () => { cancelled = true; };
    }, []);

    if (loading) {
        return <div className="py-12 text-center text-slate-400">Loading overview…</div>;
    }
    if (!data) {
        return <div className="py-12 text-center text-slate-400">No data available.</div>;
    }

    return (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <KpiCard title="Outstanding Points" value={formatAmount(data.total_outstanding_points)} subtitle={`Worth ${formatCurrency(data.total_financial_liability)}`} icon={Coins} color="indigo" />
            <KpiCard title="Financial Liability" value={formatCurrency(data.total_financial_liability)} subtitle={`1 pt = ${formatCurrency(data.point_value)}`} icon={Wallet} color="emerald" />
            <KpiCard title="Points Earned" value={formatAmount(data.total_points_earned)} subtitle="All time" icon={TrendingUp} color="blue" />
            <KpiCard title="Points Redeemed" value={formatAmount(data.total_points_redeemed)} subtitle="All time" icon={TrendingDown} color="amber" />
            <KpiCard title="Points Expired" value={formatAmount(data.total_points_expired)} subtitle="All time" icon={Clock} color="rose" />
            <KpiCard title="Promo Discounts Granted" value={formatCurrency(data.total_promo_discounts_granted)} subtitle="All promotions" icon={Tag} color="violet" />
            <KpiCard title="Flagged Sync Audits" value={formatAmount(data.flagged_audits_count)} subtitle="Need review" icon={AlertTriangle} color="orange" />
            <KpiCard title="Redemption Rate" value={data.total_points_earned > 0 ? `${((data.total_points_redeemed / data.total_points_earned) * 100).toFixed(1)}%` : '—'} subtitle="Redeemed / earned" icon={Users} color="cyan" />
        </div>
    );
}
