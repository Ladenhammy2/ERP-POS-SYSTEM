import React, { useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import ReactApexChart from 'react-apexcharts';
import { LineChart, DataTable, PieChart, DateRangePicker, useCurrencyFormatter, useServerTable, useT } from '../../../../components/shared';
import { Gift, Layers, Users, TrendingUp, CheckCircle, XCircle } from 'lucide-react';

function StatCard({ title, value, icon: Icon, color }) {
    const t = useT();
    const colorClasses = {
        indigo: 'border-indigo-200 dark:border-indigo-500/20 bg-indigo-50 dark:bg-indigo-500/5 text-indigo-600 dark:text-indigo-400',
        green: 'border-green-200 dark:border-green-500/20 bg-green-50 dark:bg-green-500/5 text-green-600 dark:text-green-400',
        red: 'border-red-200 dark:border-red-500/20 bg-red-50 dark:bg-red-500/5 text-red-600 dark:text-red-400',
        amber: 'border-amber-200 dark:border-amber-500/20 bg-amber-50 dark:bg-amber-500/5 text-amber-600 dark:text-amber-400',
        teal: 'border-teal-200 dark:border-teal-500/20 bg-teal-50 dark:bg-teal-500/5 text-teal-600 dark:text-teal-400',
        blue: 'border-blue-200 dark:border-blue-500/20 bg-blue-50 dark:bg-blue-500/5 text-blue-600 dark:text-blue-400',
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

function SimpleBarChart({ labels, values, height = 280, color = '#6366f1', formatAmount }) {
    const t = useT();
    const options = {
        chart: { type: 'bar', toolbar: { show: false }, fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', parentHeightOffset: 0 },
        colors: [color],
        plotOptions: { bar: { borderRadius: 4, columnWidth: '50%', distributed: true } },
        dataLabels: { enabled: false },
        xaxis: { categories: labels, labels: { style: { colors: '#64748b', fontSize: '11px' } } },
        yaxis: { labels: { style: { colors: '#64748b', fontSize: '10px' } } },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        tooltip: { y: { formatter: (val) => formatAmount(val) }, theme: 'dark' },
        theme: { mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };
    if (!labels.length) return <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${height}px` }}>{t('No data available.')}</div>;
    return <div style={{ height: `${height}px`, width: '100%' }}><ReactApexChart options={options} series={[{ name: t('Amount'), data: values }]} type="bar" height={height} /></div>;
}

export default function AllowanceReportPage({ permissions = [] }) {
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [byType, setByType] = useState([]);
    const [byDept, setByDept] = useState([]);
    const [topEmployees, setTopEmployees] = useState([]);
    const [loadError, setLoadError] = useState(false);
    const [assignmentsDateRange, setAssignmentsDateRange] = useState({ start: '', end: '' });
    const [payslipExecDateRange, setPayslipExecDateRange] = useState({ start: '', end: '' });
    const assignmentsTable = useServerTable('api/allowance-reports/all-assignments', {
        baseParams: { start_date: assignmentsDateRange.start, end_date: assignmentsDateRange.end },
        defaultSort: 'start_date',
        defaultDir: 'desc',
    });
    const payslipExecTable = useServerTable('api/allowance-reports/payslip-execution', {
        baseParams: { start_date: payslipExecDateRange.start, end_date: payslipExecDateRange.end },
        defaultSort: 'pay_date',
        defaultDir: 'desc',
    });

    useEffect(() => {
        const fail = (e) => { console.error(e); setLoadError(true); };
        axios.get('api/allowance-reports/summary').then((r) => setSummary(r.data.data)).catch(fail);
        axios.get('api/allowance-reports/charts').then((r) => setCharts(r.data.data)).catch(fail);
        axios.get('api/allowance-reports/by-type').then((r) => setByType(r.data.data)).catch(fail);
        axios.get('api/allowance-reports/by-department').then((r) => setByDept(r.data.data)).catch(fail);
        axios.get('api/allowance-reports/top-employees').then((r) => setTopEmployees(r.data.data)).catch(fail);
    }, []);

    const typeColumns = [
        { key: 'name', label: t('Allowance'), sortable: true, render: (row) => <div><div className="font-medium">{row.name}</div><div className="text-xs text-slate-400">{row.code}</div></div> },
        { key: 'type', label: t('Type'), sortable: true },
        { key: 'amount', label: t('Amount'), sortable: true, className: 'text-right', render: (row) => <span>{row.type === 'percentage' ? `${row.percentage}%` : formatAmount(row.amount)}</span> },
        { key: 'currency_code', label: t('Currency'), sortable: true },
        { key: 'is_recurring', label: t('Recurring'), sortable: true, className: 'text-center', render: (row) => row.is_recurring ? <CheckCircle className="w-4 h-4 text-green-500 inline" /> : <XCircle className="w-4 h-4 text-slate-300 inline" /> },
        { key: 'is_taxable', label: t('Taxable'), sortable: true, className: 'text-center', render: (row) => row.is_taxable ? <CheckCircle className="w-4 h-4 text-green-500 inline" /> : <XCircle className="w-4 h-4 text-slate-300 inline" /> },
        { key: 'employee_count', label: t('Employees'), sortable: true, className: 'text-center' },
        { key: 'total_assigned', label: t('Total Assigned'), sortable: false, className: 'text-right', render: (row) => (
            row.assigned_by_currency?.length
                ? <div className="space-y-0.5">{row.assigned_by_currency.map((c) => <div key={c.currency_code} className="font-semibold whitespace-nowrap">{formatAmount(c.total)} <span className="text-xs font-normal text-slate-400">{c.currency_code}</span></div>)}</div>
                : <span className="font-semibold">—</span>
        ) },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${row.status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300'}`}>{t(row.status)}</span> },
    ];

    const deptColumns = [
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'currency_code', label: t('Currency'), sortable: true },
        { key: 'employee_count', label: t('Employees'), sortable: true, className: 'text-center' },
        { key: 'allowance_count', label: t('Assignments'), sortable: true, className: 'text-center' },
        { key: 'total_amount', label: t('Total Amount'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.total_amount)}</span> },
    ];

    const assignmentColumns = [
        { key: 'employee_name', label: t('Employee'), sortable: true, render: (row) => <div><div className="font-medium">{row.employee_name}</div><div className="text-xs text-slate-400">{row.position}</div></div> },
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'allowance_name', label: t('Allowance'), sortable: true, render: (row) => <div><div className="font-medium">{row.allowance_name}</div><div className="text-xs text-slate-400">{row.allowance_code}</div></div> },
        { key: 'allowance_type', label: t('Type'), sortable: true },
        { key: 'amount', label: t('Amount'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.amount)}</span> },
        { key: 'currency_code', label: t('Currency'), sortable: true },
        { key: 'start_date', label: t('Start'), sortable: true, render: (row) => <span className="text-xs">{row.start_date || '—'}</span> },
        { key: 'end_date', label: t('End'), sortable: true, render: (row) => <span className="text-xs">{row.end_date || '—'}</span> },
        { key: 'notes', label: t('Notes'), sortable: false, render: (row) => row.notes ? <span className="block max-w-[220px] truncate text-xs text-slate-500 dark:text-slate-400" title={row.notes}>{row.notes}</span> : '—' },
        { key: 'status', label: t('Status'), sortable: true, render: (row) => <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${row.status === 'Active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}>{t(row.status)}</span> },
    ];

    const payslipColumns = [
        { key: 'employee_name', label: t('Employee'), sortable: true },
        { key: 'payslip_number', label: t('Payslip #'), sortable: true, render: (row) => <span className="font-mono text-xs">{row.payslip_number}</span> },
        { key: 'period_name', label: t('Payroll Period'), sortable: true },
        { key: 'allowance_name', label: t('Allowance'), sortable: true },
        { key: 'amount', label: t('Amount'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.amount)}</span> },
        { key: 'currency_code', label: t('Currency'), sortable: true },
        { key: 'pay_date', label: t('Pay Date'), sortable: true, render: (row) => <span className="text-xs">{row.pay_date}</span> },
    ];

    const topColumns = [
        { key: 'rank', label: '#', sortable: false, render: (row) => <span className="text-slate-400 font-medium">{row.rank}</span> },
        { key: 'name', label: t('Employee'), sortable: true, render: (row) => <div><div className="font-medium">{row.name}</div><div className="text-xs text-slate-400">{row.position}</div></div> },
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'currency_code', label: t('Currency'), sortable: true },
        { key: 'allowance_count', label: t('Allowances'), sortable: true, className: 'text-center' },
        { key: 'total_amount', label: t('Total Amount'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.total_amount)}</span> },
    ];

    // rank comes from the API — it is per currency, not a global order.
    const topData = useMemo(() => topEmployees.map((e) => ({ ...e, id: `${e.id}-${e.currency_code}` })), [topEmployees]);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Allowance Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Overview of allowance types, assignments, and payslip execution for {year}', { year: new Date().getFullYear() })}</p>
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
                    <StatCard title={t('Total Types')} value={summary.total_types} icon={Layers} color="indigo" />
                    <StatCard title={t('Active Types')} value={summary.active_types} icon={CheckCircle} color="green" />
                    <StatCard title={t('Assignments')} value={summary.active_assignments} icon={Users} color="blue" />
                    {summary.total_amounts?.map((c) => (
                        <StatCard key={c.currency_code} title={`${t('Total')} (${c.currency_code})`} value={formatAmount(c.total)} icon={Gift} color="teal" />
                    ))}
                    <StatCard title={t('Taxable')} value={summary.taxable_count} icon={CheckCircle} color="amber" />
                    <StatCard title={t('Non-Taxable')} value={summary.non_taxable_count} icon={XCircle} color="red" />
                </div>
            )}

            {/* Line Chart: Monthly Trends */}
            {charts && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Monthly Allowance Trends ({year})', { year: new Date().getFullYear() })}</h3>
                    <LineChart data={charts.monthly} height={350} />
                </div>
            )}

            {/* Amount by Type & Department — one chart per currency */}
            {charts && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    {charts.by_type?.map((c) => (
                        <div key={`type-${c.currency_code}`} className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Allowance Amount by Type')} ({c.currency_code})</h3>
                            <SimpleBarChart labels={c.labels} values={c.values} height={300} color="#6366f1" formatAmount={formatAmount} />
                        </div>
                    ))}
                    {charts.by_dept?.map((c) => (
                        <div key={`dept-${c.currency_code}`} className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Allowance Amount by Department')} ({c.currency_code})</h3>
                            <SimpleBarChart labels={c.labels} values={c.values} height={300} color="#22c55e" formatAmount={formatAmount} />
                        </div>
                    ))}
                </div>
            )}

            {/* Pie Chart: Taxable vs Non-Taxable */}
            {charts && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Taxable vs Non-Taxable Allowances')}</h3>
                    <PieChart data={charts.taxable_pie} height={300} />
                </div>
            )}

            {/* Statistics by Type & Department side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <DataTable title={t('Allowance Statistics by Type')} columns={typeColumns} data={byType} searchable={true} exportable={true} exportFilename="allowance-by-type" emptyMessage={t('No allowance type data available.')} />
                <DataTable title={t('Allowance Statistics by Department')} columns={deptColumns} data={byDept} searchable={true} exportable={true} exportFilename="allowance-by-department" emptyMessage={t('No department data available.')} />
            </div>

            {/* All Employee Assignments */}
            <DataTable
                title={t('All Employee Allowance Assignments')}
                columns={assignmentColumns}
                {...assignmentsTable.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="allowance-assignments"
                emptyMessage={t('No allowance assignments available.')}
                actions={
                    <DateRangePicker
                        startDate={assignmentsDateRange.start}
                        endDate={assignmentsDateRange.end}
                        onChange={(start, end) => setAssignmentsDateRange({ start, end })}
                    />
                }
            />

            {/* Payslip Execution */}
            <DataTable
                title={t('Allowance Payslip Execution (Current Year)')}
                columns={payslipColumns}
                {...payslipExecTable.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="allowance-payslip-execution"
                emptyMessage={t('No payslip execution data available.')}
                actions={
                    <DateRangePicker
                        startDate={payslipExecDateRange.start}
                        endDate={payslipExecDateRange.end}
                        onChange={(start, end) => setPayslipExecDateRange({ start, end })}
                    />
                }
            />

            {/* Top Employees by Allowance Amount — top 10 per currency */}
            <DataTable title={t('Top Employees by Allowance Amount (per currency)')} columns={topColumns} data={topData} searchable={true} exportable={true} exportFilename="top-allowance-employees" emptyMessage={t('No data available.')} />
        </div>
    );
}
