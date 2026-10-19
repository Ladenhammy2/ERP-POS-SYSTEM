import React, { useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import ReactApexChart from 'react-apexcharts';
import { LineChart, DataTable, PieChart, DateRangePicker, useCurrencyFormatter, useServerTable } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Users, Wallet, TrendingUp, ArrowDownToLine, ArrowUpToLine, Coins } from 'lucide-react';

function StatCard({ title, value, icon: Icon, color }) {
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
                <span className="text-sm font-medium">{title}</span>
                <Icon className="w-4 h-4 opacity-70" />
            </div>
            <p className="text-xl font-bold">{value}</p>
        </div>
    );
}

function GroupedBarChart({ labels, series, height = 300, currency = false }) {
    const { formatAmount } = useCurrencyFormatter();
    const apexSeries = series.map((s) => ({ name: s.name, data: s.data }));
    const colors = series.map((s) => s.color);

    const options = {
        chart: { type: 'bar', toolbar: { show: false }, fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', parentHeightOffset: 0 },
        colors,
        plotOptions: { bar: { borderRadius: 4, columnWidth: '60%' } },
        dataLabels: { enabled: false },
        stroke: { show: true, width: 2, colors: ['transparent'] },
        xaxis: { categories: labels, labels: { style: { colors: '#64748b', fontSize: '11px' } } },
        yaxis: { labels: { style: { colors: '#64748b', fontSize: '10px' }, formatter: (val) => currency ? formatAmount(val) : val } },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '11px', markers: { radius: 6, width: 6, height: 6 } },
        tooltip: { y: { formatter: (val) => currency ? formatAmount(val) : val }, theme: 'dark' },
        theme: { mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
    };

    if (!series.length || series.every((s) => s.data.every((v) => v === 0))) {
        return <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${height}px` }}>No data available.</div>;
    }

    return (
        <div style={{ height: `${height}px`, width: '100%' }}>
            <ReactApexChart options={options} series={apexSeries} type="bar" height={height} />
        </div>
    );
}

export default function SalaryDistributionReportPage({ permissions = [] }) {
    const { formatAmount } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [byDept, setByDept] = useState([]);
    const [byJobTitle, setByJobTitle] = useState([]);
    const [byEmpType, setByEmpType] = useState([]);
    const [topEarners, setTopEarners] = useState([]);
    const [loadError, setLoadError] = useState(false);
    const [allEmployeesDateRange, setAllEmployeesDateRange] = useState({ start: '', end: '' });
    const [topEarnersDateRange, setTopEarnersDateRange] = useState({ start: '', end: '' });
    const [topEarnersLoading, setTopEarnersLoading] = useState(false);
    const allEmployeesTable = useServerTable('api/salary-distribution-reports/all-employees', {
        baseParams: { start_date: allEmployeesDateRange.start, end_date: allEmployeesDateRange.end },
        defaultSort: 'salary_1',
        defaultDir: 'desc',
    });

    useEffect(() => {
        const fail = (e) => { console.error(e); setLoadError(true); };
        axios.get('api/salary-distribution-reports/summary').then((r) => setSummary(r.data.data)).catch(fail);
        axios.get('api/salary-distribution-reports/charts').then((r) => setCharts(r.data.data)).catch(fail);
        axios.get('api/salary-distribution-reports/by-department').then((r) => setByDept(r.data.data)).catch(fail);
        axios.get('api/salary-distribution-reports/by-job-title').then((r) => setByJobTitle(r.data.data)).catch(fail);
        axios.get('api/salary-distribution-reports/by-employment-type').then((r) => setByEmpType(r.data.data)).catch(fail);
    }, []);

    useEffect(() => {
        const params = {};
        if (topEarnersDateRange.start && topEarnersDateRange.end) {
            params.start_date = topEarnersDateRange.start;
            params.end_date = topEarnersDateRange.end;
        }
        setTopEarnersLoading(true);
        axios.get('api/salary-distribution-reports/top-earners', { params })
            .then((r) => setTopEarners(r.data.data))
            .catch((e) => { console.error(e); setLoadError(true); })
            .finally(() => setTopEarnersLoading(false));
    }, [topEarnersDateRange.start, topEarnersDateRange.end]);

    const deptColumns = [
        { key: 'department', label: 'Department', sortable: true },
        { key: 'currency', label: 'Currency', sortable: true, className: 'text-center', render: (row) => <span className="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-700">{row.currency}</span> },
        { key: 'employee_count', label: 'Employees', sortable: true, className: 'text-center' },
        { key: 'min_salary', label: 'Min Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.min_salary) },
        { key: 'max_salary', label: 'Max Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.max_salary) },
        { key: 'avg_salary', label: 'Average', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.avg_salary)}</span> },
        { key: 'total_payroll', label: 'Total Payroll', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold text-indigo-600 dark:text-indigo-400">{formatAmount(row.total_payroll)}</span> },
    ];

    const jobTitleColumns = [
        { key: 'job_title', label: 'Job Title', sortable: true },
        { key: 'currency', label: 'Currency', sortable: true, className: 'text-center', render: (row) => <span className="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-700">{row.currency}</span> },
        { key: 'employee_count', label: 'Employees', sortable: true, className: 'text-center' },
        { key: 'min_salary', label: 'Min Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.min_salary) },
        { key: 'max_salary', label: 'Max Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.max_salary) },
        { key: 'avg_salary', label: 'Average', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.avg_salary)}</span> },
        { key: 'total_payroll', label: 'Total Payroll', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold text-indigo-600 dark:text-indigo-400">{formatAmount(row.total_payroll)}</span> },
    ];

    const empTypeColumns = [
        { key: 'employment_type', label: 'Employment Type', sortable: true },
        { key: 'currency', label: 'Currency', sortable: true, className: 'text-center', render: (row) => <span className="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-700">{row.currency}</span> },
        { key: 'employee_count', label: 'Headcount', sortable: true, className: 'text-center' },
        { key: 'min_salary', label: 'Min Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.min_salary) },
        { key: 'max_salary', label: 'Max Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.max_salary) },
        { key: 'avg_salary', label: 'Average', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.avg_salary)}</span> },
        { key: 'total_payroll', label: 'Total Payroll', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold text-indigo-600 dark:text-indigo-400">{formatAmount(row.total_payroll)}</span> },
    ];

    const allEmployeeColumns = [
        { key: 'employee_name', label: 'Employee', sortable: true, render: (row) => <div><div className="font-medium">{row.employee_name}</div><div className="text-xs text-slate-400">{row.employee_number}</div></div> },
        { key: 'department', label: 'Department', sortable: true },
        { key: 'job_title', label: 'Job Title', sortable: true },
        { key: 'employment_type', label: 'Type', sortable: true },
        { key: 'salary_1', label: 'Salary (C1)', sortable: true, className: 'text-right', render: (row) => <span className="font-semibold">{formatAmount(row.salary_1)}</span> },
        { key: 'currency_1', label: 'Cur', sortable: true, className: 'text-center', render: (row) => <span className="font-mono text-xs">{row.currency_1}</span> },
        { key: 'salary_2', label: 'Salary (C2)', sortable: true, className: 'text-right', render: (row) => row.salary_2 > 0 ? formatAmount(row.salary_2) : '—' },
        { key: 'currency_2', label: 'Cur', sortable: true, className: 'text-center', render: (row) => row.currency_2 !== '—' ? <span className="font-mono text-xs">{row.currency_2}</span> : '—' },
        { key: 'gender', label: 'Gender', sortable: true },
        { key: 'date_of_hire', label: 'Hired', sortable: true, render: (row) => <span className="text-xs">{row.date_of_hire ? formatDate(row.date_of_hire) : '—'}</span> },
        { key: 'status', label: 'Status', sortable: true, render: (row) => <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${row.status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300'}`}>{row.status}</span> },
    ];

    const topEarnerColumns = [
        { key: 'rank', label: '#', sortable: false, render: (row) => <span className="text-slate-400 font-medium">{row.rank}</span> },
        { key: 'name', label: 'Employee', sortable: true, render: (row) => <div><div className="font-medium">{row.name}</div><div className="text-xs text-slate-400">{row.position}</div></div> },
        { key: 'department', label: 'Department', sortable: true },
        { key: 'base_salary', label: 'Base Salary', sortable: true, className: 'text-right', render: (row) => formatAmount(row.base_salary) },
        { key: 'total_allowances', label: 'Allowances', sortable: true, className: 'text-right', render: (row) => formatAmount(row.total_allowances) },
        { key: 'total_compensation', label: 'Total Compensation', sortable: true, className: 'text-right', render: (row) => <span className="font-bold text-indigo-600 dark:text-indigo-400">{formatAmount(row.total_compensation)}</span> },
        { key: 'currency', label: 'Currency', sortable: true, className: 'text-center', render: (row) => <span className="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-700">{row.currency}</span> },
    ];

    // rank comes from the API — it is per currency, not a global order.
    const topEarnerData = useMemo(() => topEarners.map((e) => ({ ...e, id: `${e.id}-${e.currency}` })), [topEarners]);

    // Build KPI cards from multi-currency summary
    const kpiCards = useMemo(() => {
        if (!summary) return [];
        const cards = [{ title: 'Total Employees', value: summary.total_employees, icon: Users, color: 'indigo' }];
        for (const c of summary.currencies_1 || []) {
            cards.push({ title: `Payroll (${c.currency})`, value: formatAmount(c.total_payroll), icon: Wallet, color: 'green' });
            cards.push({ title: `Avg (${c.currency})`, value: formatAmount(c.avg_salary), icon: TrendingUp, color: 'blue' });
        }
        for (const c of summary.currencies_2 || []) {
            cards.push({ title: `Payroll C2 (${c.currency})`, value: formatAmount(c.total_payroll), icon: Coins, color: 'teal' });
        }
        return cards;
    }, [summary, formatAmount]);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Salary Distribution Reports</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">Salary analysis by department, job title, employment type, and payroll cost trends (multi-currency)</p>
            </div>

            {loadError && (
                <div className="rounded-xl border border-red-200 dark:border-red-500/30 bg-red-50 dark:bg-red-500/10 px-4 py-3 text-sm text-red-700 dark:text-red-300">
                    Some report data failed to load — check your permissions or try again later.
                </div>
            )}

            {/* KPI Cards - per currency */}
            {!summary ? (
                <div className="text-sm text-slate-400">Loading...</div>
            ) : (
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
                    {kpiCards.map((card, i) => (
                        <StatCard key={i} title={card.title} value={card.value} icon={card.icon} color={card.color} />
                    ))}
                </div>
            )}

            {/* Line Chart: Monthly Payroll Trend (multi-currency) */}
            {charts && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Monthly Payroll Cost Trend ({new Date().getFullYear()})</h3>
                    <LineChart data={charts.monthly} height={350} />
                </div>
            )}

            {/* Avg Salary by Dept (grouped bar) & Salary Range Distribution (grouped bar) */}
            {charts && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Average Salary by Department</h3>
                        <GroupedBarChart labels={charts.avg_dept_labels} series={charts.avg_dept_series} height={300} currency />
                    </div>
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Salary Range Distribution</h3>
                        <GroupedBarChart labels={charts.range_labels} series={charts.range_series} height={300} />
                    </div>
                </div>
            )}

            {/* Payroll by Department pies (one per currency) + Employment Type + Gender */}
            {charts && (
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    {(charts.currencies || []).map((curr) => (
                        <div key={curr} className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Payroll by Department ({curr})</h3>
                            <PieChart data={charts.dept_payroll_pies?.[curr] || []} height={280} />
                        </div>
                    ))}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Employment Type Distribution</h3>
                        <PieChart data={charts.emp_type_pie} height={280} />
                    </div>
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">Gender Distribution</h3>
                        <PieChart data={charts.gender_pie} height={280} />
                    </div>
                </div>
            )}

            {/* Statistics by Department & Job Title side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <DataTable title="Salary Statistics by Department" columns={deptColumns} data={byDept} searchable={true} exportable={true} exportFilename="salary-by-department" emptyMessage="No department data available." />
                <DataTable title="Salary Statistics by Job Title" columns={jobTitleColumns} data={byJobTitle} searchable={true} exportable={true} exportFilename="salary-by-job-title" emptyMessage="No job title data available." />
            </div>

            {/* Statistics by Employment Type */}
            <DataTable title="Salary Statistics by Employment Type" columns={empTypeColumns} data={byEmpType} searchable={true} exportable={true} exportFilename="salary-by-employment-type" emptyMessage="No employment type data available." />

            {/* Top Earners */}
            <DataTable
                title="Top 10 Earners per Currency (Base + Allowances)"
                columns={topEarnerColumns}
                data={topEarnerData}
                loading={topEarnersLoading}
                searchable={true}
                exportable={true}
                exportFilename="top-earners"
                emptyMessage="No data available."
                actions={
                    <div className="flex items-center gap-2">
                        <span className="text-xs text-slate-500 dark:text-slate-400 whitespace-nowrap">Hired between:</span>
                        <DateRangePicker
                            startDate={topEarnersDateRange.start}
                            endDate={topEarnersDateRange.end}
                            onChange={(start, end) => setTopEarnersDateRange({ start, end })}
                        />
                    </div>
                }
            />

            {/* All Employee Salaries */}
            <DataTable
                title="All Employee Salaries"
                columns={allEmployeeColumns}
                {...allEmployeesTable.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="all-employee-salaries"
                emptyMessage="No employee data available."
                actions={
                    <div className="flex items-center gap-2">
                        <span className="text-xs text-slate-500 dark:text-slate-400 whitespace-nowrap">Hired between:</span>
                        <DateRangePicker
                            startDate={allEmployeesDateRange.start}
                            endDate={allEmployeesDateRange.end}
                            onChange={(start, end) => setAllEmployeesDateRange({ start, end })}
                        />
                    </div>
                }
            />
        </div>
    );
}
