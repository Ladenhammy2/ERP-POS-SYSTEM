import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { LineChart, DataTable, PieChart, useCurrencyFormatter, useLiveRefresh, useT } from '../../../../components/shared';
import { CalendarDays, CheckCircle, Clock, XCircle, Calendar, Ban } from 'lucide-react';

function StatCard({ title, value, icon: Icon, color }) {
    const t = useT();
    const colorClasses = {
        indigo: 'border-indigo-200 dark:border-indigo-500/20 bg-indigo-50 dark:bg-indigo-500/5 text-indigo-600 dark:text-indigo-400',
        green: 'border-green-200 dark:border-green-500/20 bg-green-50 dark:bg-green-500/5 text-green-600 dark:text-green-400',
        red: 'border-red-200 dark:border-red-500/20 bg-red-50 dark:bg-red-500/5 text-red-600 dark:text-red-400',
        amber: 'border-amber-200 dark:border-amber-500/20 bg-amber-50 dark:bg-amber-500/5 text-amber-600 dark:text-amber-400',
        teal: 'border-teal-200 dark:border-teal-500/20 bg-teal-50 dark:bg-teal-500/5 text-teal-600 dark:text-teal-400',
    };
    return (
        <div className={`rounded-xl border p-4 ${colorClasses[color] || colorClasses.indigo}`}>
            <div className="flex items-center justify-between mb-2">
                <span className="text-sm font-medium">{t(title)}</span>
                <Icon className="w-4 h-4 opacity-70" />
            </div>
            <p className="text-xl font-bold">{value}</p>
        </div>
    );
}

export default function LeaveReportPage({ permissions = [] }) {
    const t = useT();
    const [charts, setCharts] = useState(null);
    const [balanceSummary, setBalanceSummary] = useState([]);
    const [requestStats, setRequestStats] = useState(null);
    const [topUsers, setTopUsers] = useState([]);
    const [loadError, setLoadError] = useState(false);

    const fetchReports = useCallback(() => {
        const fail = (err) => { console.error(err?.response?.data); setLoadError(true); };
        axios.get('api/leave-reports/charts').then((res) => setCharts(res.data.data)).catch(fail);
        axios.get('api/leave-reports/balance-summary').then((res) => setBalanceSummary(res.data.data)).catch(fail);
        axios.get('api/leave-reports/request-statistics').then((res) => setRequestStats(res.data.data)).catch(fail);
        axios.get('api/leave-reports/top-leave-users').then((res) => setTopUsers(res.data.data)).catch(fail);
    }, []);

    useEffect(() => { fetchReports(); }, [fetchReports]);
    useLiveRefresh(fetchReports);

    const balanceColumns = [
        { key: 'leave_type', label: t('Leave Type'), sortable: true, render: (row) => (
            <div>
                <div className="font-medium">{row.leave_type}</div>
                <div className="text-xs text-slate-400">{row.leave_code}</div>
            </div>
        )},
        { key: 'employee_count', label: t('Employees'), sortable: true, className: 'text-center' },
        { key: 'total_allocated', label: t('Allocated'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.total_allocated.toFixed(1)}</span> },
        { key: 'total_used', label: t('Used'), sortable: true, className: 'text-right', render: (row) => <span className="text-amber-600 dark:text-amber-400 whitespace-nowrap">{row.total_used.toFixed(1)}</span> },
        { key: 'total_carried_forward', label: t('Carried Forward'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{row.total_carried_forward.toFixed(1)}</span> },
        { key: 'total_remaining', label: t('Remaining'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{row.total_remaining.toFixed(1)}</span> },
    ];

    const leaveTypeColumns = [
        { key: 'leave_type', label: t('Leave Type'), sortable: true, render: (row) => (
            <div>
                <div className="font-medium">{row.leave_type}</div>
                <div className="text-xs text-slate-400">{row.leave_code}</div>
            </div>
        )},
        { key: 'count', label: t('Requests'), sortable: true, className: 'text-center' },
        { key: 'total_days', label: t('Total Days'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{row.total_days.toFixed(1)}</span> },
    ];

    const topUserColumns = [
        { key: 'rank', label: '#', sortable: false, render: (row) => <span className="text-slate-400 font-medium">{row.rank}</span> },
        { key: 'name', label: t('Employee'), sortable: true, render: (row) => (
            <div>
                <div className="font-medium">{row.name}</div>
                <div className="text-xs text-slate-400">{row.position}</div>
            </div>
        )},
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'request_count', label: t('Requests'), sortable: true, className: 'text-center' },
        { key: 'total_days', label: t('Total Days'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{row.total_days.toFixed(1)}</span> },
    ];

    const topUserData = useMemo(() => topUsers.map((e, i) => ({ ...e, id: e.id, rank: i + 1 })), [topUsers]);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Leave Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Overview of leave requests, balances, and usage for {year}', { year: new Date().getFullYear() })}</p>
            </div>

            {loadError && (
                <div className="rounded-xl border border-red-200 dark:border-red-500/30 bg-red-50 dark:bg-red-500/10 px-4 py-3 text-sm text-red-700 dark:text-red-300">
                    {t('Some report data failed to load — check your permissions or try again later.')}
                </div>
            )}

            {/* KPI Cards */}
            {requestStats && (
                <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
                    <StatCard title={t('Total Requests')} value={requestStats.summary.total} icon={CalendarDays} color="indigo" />
                    <StatCard title={t('Approved')} value={requestStats.summary.approved} icon={CheckCircle} color="green" />
                    <StatCard title={t('Pending')} value={requestStats.summary.pending} icon={Clock} color="amber" />
                    <StatCard title={t('Rejected')} value={requestStats.summary.rejected} icon={XCircle} color="red" />
                    <StatCard title={t('Cancelled')} value={requestStats.summary.cancelled} icon={Ban} color="teal" />
                </div>
            )}

            {/* Line Charts */}
            {!charts ? (
                <div className="text-sm text-slate-400">{t('Loading charts...')}</div>
            ) : (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                            {t('Monthly Leave Requests ({year})', { year: new Date().getFullYear() })}
                        </h3>
                        <LineChart data={charts.monthly} height={350} />
                    </div>
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                            {t('Yearly Leave Requests')} ({new Date().getFullYear() - 4} — {new Date().getFullYear()})
                        </h3>
                        <LineChart data={charts.yearly} height={350} />
                    </div>
                </div>
            )}

            {/* Pie Chart: Leave Usage by Type */}
            {requestStats && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                        {t('Leave Usage by Type ({year})', { year: new Date().getFullYear() })}
                    </h3>
                    <PieChart
                        data={(requestStats.by_leave_type || []).map((item) => ({
                            label: item.leave_type,
                            value: item.total_days,
                        }))}
                        height={350}
                    />
                </div>
            )}

            {/* Leave Balance Summary & Request Statistics side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <DataTable
                    title={t('Leave Balance Summary')}
                    columns={balanceColumns}
                    data={balanceSummary}
                    searchable={true}
                    exportable={true}
                    exportFilename="leave-balance-summary"
                    emptyMessage={t('No leave balance data available.')}
                />
                <DataTable
                    title={t('Leave Request Statistics by Type')}
                    columns={leaveTypeColumns}
                    data={requestStats?.by_leave_type || []}
                    searchable={true}
                    exportable={true}
                    exportFilename="leave-request-statistics"
                    emptyMessage={t('No leave request data available.')}
                />
            </div>

            {/* Top Leave Users */}
            <DataTable
                title={`${t('Top Leave Users')} (${new Date().getFullYear()})`}
                columns={topUserColumns}
                data={topUserData}
                searchable={true}
                exportable={true}
                exportFilename="top-leave-users"
                emptyMessage={t('No approved leave data available.')}
            />
        </div>
    );
}
