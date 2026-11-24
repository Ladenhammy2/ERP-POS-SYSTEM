import React, { useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import ReactApexChart from 'react-apexcharts';
import { LineChart, DataTable, PieChart, DateRangePicker, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { CalendarClock, CheckCircle, Clock, XCircle, ClipboardList, TrendingUp } from 'lucide-react';

const statusLabels = {
    draft: 'Draft',
    plan_pending: 'Plan Pending',
    plan_approved: 'Plan Approved',
    execution_pending: 'Execution Pending',
    completed: 'Completed',
    rejected: 'Rejected',
};

const statusColors = {
    draft: '#94a3b8',
    plan_pending: '#f59e0b',
    plan_approved: '#3b82f6',
    execution_pending: '#a855f7',
    completed: '#22c55e',
    rejected: '#ef4444',
};

function StatCard({ title, value, icon: Icon, color }) {
    const t = useT();
    const colorClasses = {
        indigo: 'border-indigo-200 dark:border-indigo-500/20 bg-indigo-50 dark:bg-indigo-500/5 text-indigo-600 dark:text-indigo-400',
        green: 'border-green-200 dark:border-green-500/20 bg-green-50 dark:bg-green-500/5 text-green-600 dark:text-green-400',
        red: 'border-red-200 dark:border-red-500/20 bg-red-50 dark:bg-red-500/5 text-red-600 dark:text-red-400',
        amber: 'border-amber-200 dark:border-amber-500/20 bg-amber-50 dark:bg-amber-500/5 text-amber-600 dark:text-amber-400',
        purple: 'border-purple-200 dark:border-purple-500/20 bg-purple-50 dark:bg-purple-500/5 text-purple-600 dark:text-purple-400',
        slate: 'border-slate-200 dark:border-slate-500/20 bg-slate-50 dark:bg-slate-500/5 text-slate-600 dark:text-slate-400',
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

function GroupedBarChart({ labels, series, height = 300 }) {
    const t = useT();
    const apexSeries = series.map((s) => ({ name: s.name, data: s.data }));
    const colors = series.map((s) => s.color);

    const options = {
        chart: { type: 'bar', toolbar: { show: false }, fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', parentHeightOffset: 0 },
        colors,
        plotOptions: { bar: { borderRadius: 4, columnWidth: '60%' } },
        dataLabels: { enabled: false },
        stroke: { show: true, width: 2, colors: ['transparent'] },
        xaxis: { categories: labels, labels: { style: { colors: '#64748b', fontSize: '11px' } } },
        yaxis: { labels: { style: { colors: '#64748b', fontSize: '10px' } } },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '11px', markers: { radius: 6, width: 6, height: 6 } },
        tooltip: { theme: 'dark' },
        theme: { mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };

    if (!series.length || series.every((s) => s.data.every((v) => v === 0))) {
        return <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${height}px` }}>{t('No data available.')}</div>;
    }

    return (
        <div style={{ height: `${height}px`, width: '100%' }}>
            <ReactApexChart options={options} series={apexSeries} type="bar" height={height} />
        </div>
    );
}

function ChangeBarChart({ labels, values, height = 280 }) {
    const t = useT();
    const options = {
        chart: { type: 'bar', toolbar: { show: false }, fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', parentHeightOffset: 0 },
        colors: ['#6366f1'],
        plotOptions: { bar: { borderRadius: 4, columnWidth: '50%', distributed: true } },
        dataLabels: { enabled: false },
        xaxis: { categories: labels, labels: { style: { colors: '#64748b', fontSize: '11px' } } },
        yaxis: { labels: { style: { colors: '#64748b', fontSize: '10px' } } },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        tooltip: { theme: 'dark' },
        theme: { mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };

    if (!labels.length) {
        return <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${height}px` }}>{t('No change data available.')}</div>;
    }

    return (
        <div style={{ height: `${height}px`, width: '100%' }}>
            <ReactApexChart options={options} series={[{ name: t('Changes'), data: values }]} type="bar" height={height} />
        </div>
    );
}

function StatusBadge({ status }) {
    const t = useT();
    const styles = {
        draft: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
        plan_pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
        plan_approved: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
        execution_pending: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
        completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
        rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    };
    return <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${styles[status] || styles.draft}`}>{t(statusLabels[status] || status)}</span>;
}

export default function WeeklyPlanReportPage({ permissions = [] }) {
    const t = useT();
    const { formatDateTime } = useDateFormatter();
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [byEmployee, setByEmployee] = useState([]);
    const [byDepartment, setByDepartment] = useState([]);
    const [changeLogs, setChangeLogs] = useState([]);
    const [topCompleters, setTopCompleters] = useState([]);
    const [loadError, setLoadError] = useState(false);
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const allPlansTable = useServerTable('api/weekly-plan-reports/all-plans', {
        baseParams: { start_date: dateRange.start, end_date: dateRange.end },
        defaultSort: 'week_start',
        defaultDir: 'desc',
    });

    useEffect(() => {
        const fail = (err) => { console.error(err?.response?.data); setLoadError(true); };
        axios.get('api/weekly-plan-reports/summary').then((res) => setSummary(res.data.data)).catch(fail);
        axios.get('api/weekly-plan-reports/charts').then((res) => setCharts(res.data.data)).catch(fail);
        axios.get('api/weekly-plan-reports/by-employee').then((res) => setByEmployee(res.data.data)).catch(fail);
        axios.get('api/weekly-plan-reports/by-department').then((res) => setByDepartment(res.data.data)).catch(fail);
        axios.get('api/weekly-plan-reports/change-logs').then((res) => setChangeLogs(res.data.data)).catch(fail);
        axios.get('api/weekly-plan-reports/top-completers').then((res) => setTopCompleters(res.data.data)).catch(fail);
    }, []);

    // Pie chart data for status breakdown
    const pieData = useMemo(() => {
        if (!summary) return [];
        return [
            { label: t('Draft'), value: summary.draft },
            { label: t('Plan Pending'), value: summary.plan_pending },
            { label: t('Plan Approved'), value: summary.plan_approved },
            { label: t('Execution Pending'), value: summary.execution_pending },
            { label: t('Completed'), value: summary.completed },
            { label: t('Rejected'), value: summary.rejected },
        ].filter((d) => d.value > 0);
    }, [summary]);

    const employeeColumns = [
        { key: 'name', label: t('Employee'), sortable: true, render: (row) => (
            <div><div className="font-medium">{row.name}</div><div className="text-xs text-slate-400">{row.position}</div></div>
        )},
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'total_plans', label: t('Total Plans'), sortable: true, className: 'text-center' },
        { key: 'completed', label: t('Completed'), sortable: true, className: 'text-center', render: (row) => <span className="text-green-600 dark:text-green-400">{row.completed}</span> },
        { key: 'pending', label: t('Pending'), sortable: true, className: 'text-center', render: (row) => <span className="text-amber-600 dark:text-amber-400">{row.pending}</span> },
        { key: 'rejected', label: t('Rejected'), sortable: true, className: 'text-center', render: (row) => <span className="text-red-600 dark:text-red-400">{row.rejected}</span> },
        { key: 'completion_rate', label: t('Completion %'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{row.completion_rate}%</span> },
    ];

    const deptColumns = [
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'total_plans', label: t('Total Plans'), sortable: true, className: 'text-center' },
        { key: 'completed', label: t('Completed'), sortable: true, className: 'text-center', render: (row) => <span className="text-green-600 dark:text-green-400">{row.completed}</span> },
        { key: 'pending', label: t('Pending'), sortable: true, className: 'text-center', render: (row) => <span className="text-amber-600 dark:text-amber-400">{row.pending}</span> },
        { key: 'rejected', label: t('Rejected'), sortable: true, className: 'text-center', render: (row) => <span className="text-red-600 dark:text-red-400">{row.rejected}</span> },
        { key: 'completion_rate', label: t('Completion %'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{row.completion_rate}%</span> },
    ];

    const changeLogColumns = [
        { key: 'employee', label: t('Employee'), sortable: true },
        { key: 'plan_title', label: t('Plan'), sortable: true, render: (row) => <span className="text-sm">{row.plan_title}</span> },
        { key: 'field', label: t('Field Changed'), sortable: true, render: (row) => <span className="font-mono text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-700">{row.field}</span> },
        { key: 'old_value', label: t('Old Value'), sortable: false, render: (row) => <span className="text-xs text-slate-500">{row.old_value || '—'}</span> },
        { key: 'new_value', label: t('New Value'), sortable: false, render: (row) => <span className="text-xs text-purple-600 dark:text-purple-400 font-medium">{row.new_value || '—'}</span> },
        { key: 'changed_by', label: t('Changed By'), sortable: true },
        { key: 'changed_at', label: t('When'), sortable: true, render: (row) => <span className="text-xs text-slate-400">{row.changed_at ? formatDateTime(row.changed_at) : '—'}</span> },
    ];

    const topCompleterColumns = [
        { key: 'rank', label: '#', sortable: false, render: (row) => <span className="text-slate-400 font-medium">{row.rank}</span> },
        { key: 'name', label: t('Employee'), sortable: true, render: (row) => (
            <div><div className="font-medium">{row.name}</div><div className="text-xs text-slate-400">{row.position}</div></div>
        )},
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'completed', label: t('Completed'), sortable: true, className: 'text-center', render: (row) => <span className="text-green-600 dark:text-green-400 font-semibold">{row.completed}</span> },
        { key: 'total_plans', label: t('Total Plans'), sortable: true, className: 'text-center' },
        { key: 'rejected', label: t('Rejected'), sortable: true, className: 'text-center', render: (row) => <span className="text-red-600 dark:text-red-400">{row.rejected}</span> },
        { key: 'completion_rate', label: t('Completion %'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{row.completion_rate}%</span> },
    ];

    const allPlanColumns = [
        { key: 'employee_name', label: t('Employee'), sortable: true, render: (row) => <span className="font-medium">{row.employee_name}</span> },
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'week_start', label: t('Week Start'), sortable: true, render: (row) => <span className="text-xs">{row.week_start}</span> },
        { key: 'week_end', label: t('Week End'), sortable: true, render: (row) => <span className="text-xs">{row.week_end}</span> },
        { key: 'title', label: t('Title'), sortable: true, render: (row) => <span className="text-sm">{row.title}</span> },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <StatusBadge status={row.status} /> },
        { key: 'plan_approved_by', label: t('Plan Approved By'), sortable: false, render: (row) => <span className="text-xs">{row.plan_approved_by}</span> },
        { key: 'execution_approved_by', label: t('Execution Approved By'), sortable: false, render: (row) => <span className="text-xs">{row.execution_approved_by}</span> },
        { key: 'day_count', label: t('Days'), sortable: true, className: 'text-center' },
        { key: 'change_count', label: t('Changes'), sortable: true, className: 'text-center', render: (row) => <span className={row.change_count > 0 ? 'text-purple-600 dark:text-purple-400 font-medium' : ''}>{row.change_count}</span> },
    ];

    const topCompleterData = useMemo(() => topCompleters.map((e, i) => ({ ...e, id: e.id, rank: i + 1 })), [topCompleters]);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Weekly Plan Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Overview of weekly plan submissions, approvals, executions, and changes for {year}', { year: new Date().getFullYear() })}</p>
            </div>

            {loadError && (
                <div className="rounded-xl border border-red-200 dark:border-red-500/30 bg-red-50 dark:bg-red-500/10 px-4 py-3 text-sm text-red-700 dark:text-red-300">
                    {t('Some report data failed to load — check your permissions or try again later.')}
                </div>
            )}

            {/* KPI Cards */}
            {!summary ? (
                <div className="text-sm text-slate-400">{t('Loading...')}</div>
            ) : (
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
                    <StatCard title={t('Total Plans')} value={summary.total} icon={ClipboardList} color="indigo" />
                    <StatCard title={t('Plan Pending')} value={summary.plan_pending} icon={Clock} color="amber" />
                    <StatCard title={t('Execution Pending')} value={summary.execution_pending} icon={Clock} color="purple" />
                    <StatCard title={t('Completed')} value={summary.completed} icon={CheckCircle} color="green" />
                    <StatCard title={t('Rejected')} value={summary.rejected} icon={XCircle} color="red" />
                    <StatCard title={t('Completion Rate')} value={`${summary.completion_rate}%`} icon={TrendingUp} color="slate" />
                </div>
            )}

            {/* Line Chart: Monthly Trends */}
            {!charts ? (
                <div className="text-sm text-slate-400">{t('Loading charts...')}</div>
            ) : (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                        {t('Monthly Weekly Plan Trends ({year})', { year: new Date().getFullYear() })}
                    </h3>
                    <LineChart data={charts.monthly} height={350} />
                </div>
            )}

            {/* Department Status Distribution & Pie Chart side by side */}
            {charts && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                            {t('Plan Status Distribution by Department')}
                        </h3>
                        <GroupedBarChart labels={charts.dept_labels} series={charts.dept_series} height={350} />
                    </div>
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                            {t('Plan Status Breakdown')}
                        </h3>
                        <PieChart data={pieData} height={350} />
                    </div>
                </div>
            )}

            {/* Plan vs Execution Changes Bar Chart */}
            {charts && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                        {t('Plan vs Execution Changes by Field')}
                    </h3>
                    <ChangeBarChart labels={charts.change_fields} values={charts.change_counts} height={280} />
                </div>
            )}

            {/* Statistics by Employee & Department side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <DataTable
                    title={t('Weekly Plan Statistics by Employee')}
                    columns={employeeColumns}
                    data={byEmployee}
                    searchable={true}
                    exportable={true}
                    exportFilename="weekly-plan-by-employee"
                    emptyMessage={t('No employee plan data available.')}
                />
                <DataTable
                    title={t('Weekly Plan Statistics by Department')}
                    columns={deptColumns}
                    data={byDepartment}
                    searchable={true}
                    exportable={true}
                    exportFilename="weekly-plan-by-department"
                    emptyMessage={t('No department plan data available.')}
                />
            </div>

            {/* Change Log Summary */}
            <DataTable
                title={t('Change Log Summary (Recent 50)')}
                columns={changeLogColumns}
                data={changeLogs}
                searchable={true}
                exportable={true}
                exportFilename="weekly-plan-change-logs"
                emptyMessage={t('No change logs available.')}
            />

            {/* Top Employees by Plan Completion */}
            <DataTable
                title={`${t('Top Employees by Plan Completion')} (${new Date().getFullYear()})`}
                columns={topCompleterColumns}
                data={topCompleterData}
                searchable={true}
                exportable={true}
                exportFilename="top-plan-completers"
                emptyMessage={t('No completed plans available.')}
            />

            {/* All Weekly Plans Details */}
            <DataTable
                title={t('All Weekly Plans Details')}
                columns={allPlanColumns}
                {...allPlansTable.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="weekly-plan-details"
                emptyMessage={t('No weekly plan data available.')}
                actions={
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                }
            />
        </div>
    );
}
