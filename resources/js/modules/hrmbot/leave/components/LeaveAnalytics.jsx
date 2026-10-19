import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { KpiCard, LineChart, PieChart } from '../../../../components/shared';
import { CalendarX, CheckCircle, XCircle, Clock, FileText, CalendarDays } from 'lucide-react';

export default function LeaveAnalytics() {
    const [analytics, setAnalytics] = useState(null);

    useEffect(() => {
        let alive = true;
        axios.get('api/leave-requests/analytics')
            .then((res) => {
                if (alive) setAnalytics(res.data.data || {});
            })
            .catch(() => {
                if (alive) setAnalytics({});
            });
        return () => { alive = false; };
    }, []);

    const stats = {
        totalTypes: analytics?.total_types || 0,
        totalRequests: analytics?.total_requests || 0,
        pending: analytics?.pending || 0,
        approved: analytics?.approved || 0,
        rejected: analytics?.rejected || 0,
        totalDays: Number(analytics?.total_days || 0),
        typeDistribution: analytics?.type_distribution || [],
        statusDistribution: (analytics?.status_distribution || []).filter((d) => d.value > 0),
        monthlyTrend: analytics?.monthly_trend || [],
    };

    return (
        <div className="space-y-6">
            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
                <KpiCard title="Leave Types" value={stats.totalTypes} icon={CalendarX} color="indigo" />
                <KpiCard title="Total Requests" value={stats.totalRequests} icon={FileText} color="blue" />
                <KpiCard title="Pending" value={stats.pending} icon={Clock} color="amber" />
                <KpiCard title="Approved" value={stats.approved} icon={CheckCircle} color="green" />
                <KpiCard title="Rejected" value={stats.rejected} icon={XCircle} color="red" />
                <KpiCard title="Total Days" value={stats.totalDays.toFixed(1)} icon={CalendarDays} color="purple" />
            </div>

            {/* Monthly Leave Trend */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Monthly Leave Trend</h3>
                <LineChart data={stats.monthlyTrend} height={250} />
            </div>

            {/* Pie Charts */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Leave Types Distribution</h3>
                    <PieChart data={stats.typeDistribution} height={300} />
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Status Distribution</h3>
                    <PieChart data={stats.statusDistribution} height={300} />
                </div>
            </div>
        </div>
    );
}
