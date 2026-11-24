import React, { useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import ReactApexChart from 'react-apexcharts';
import { LineChart, DataTable, DateRangePicker, useCurrencyFormatter, useServerTable, useT } from '../../../../components/shared';
import { Receipt, Gift, MinusCircle, Users, Wallet } from 'lucide-react';

function ReportKpiCard({ title, value, currency, icon: Icon, color, formatAmount }) {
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
            <p className="text-xl font-bold">{formatAmount(value)} {currency || ''}</p>
        </div>
    );
}

function GroupedBarChart({ labels, series, height = 300, formatAmount }) {
    const t = useT();
    const apexSeries = series.map((s) => ({
        name: s.name,
        data: s.data,
    }));
    const colors = series.map((s) => s.color);

    const options = {
        chart: { type: 'bar', toolbar: { show: false }, fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif', parentHeightOffset: 0 },
        colors,
        plotOptions: { bar: { borderRadius: 4, columnWidth: '60%' } },
        dataLabels: { enabled: false },
        stroke: { show: true, width: 2, colors: ['transparent'] },
        xaxis: {
            categories: labels,
            labels: { style: { colors: '#64748b', fontSize: '11px' } },
        },
        yaxis: { labels: { style: { colors: '#64748b', fontSize: '10px' } } },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '11px', markers: { radius: 6, width: 6, height: 6 } },
        tooltip: { y: { formatter: (val) => formatAmount(val) }, theme: 'dark' },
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

function TotalsBanner({ totals, formatAmount }) {
    const t = useT();
    const groups = [...(totals?.c1 || []), ...(totals?.c2 || [])];
    if (!groups.length) return null;

    return (
        <div className="grid grid-cols-2 gap-4">
            {groups.map((g) => (
                <div key={g.currency} className="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/30 p-4">
                    <p className="text-xs font-semibold text-slate-500 dark:text-slate-400 mb-2">{t('Total')} ({g.currency})</p>
                    <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <span className="text-slate-700 dark:text-slate-200"><strong>{t('Basic')}:</strong> {formatAmount(g.basic)}</span>
                        <span className="text-green-600 dark:text-green-400"><strong>{t('Allowances')}:</strong> {formatAmount(g.allowances)}</span>
                        <span className="text-red-600 dark:text-red-400"><strong>{t('Deductions')}:</strong> {formatAmount(g.deductions)}</span>
                        <span className="text-slate-800 dark:text-white font-bold"><strong>{t('Net')}:</strong> {formatAmount(g.net)}</span>
                    </div>
                </div>
            ))}
        </div>
    );
}

export default function PayslipReportPage({ permissions = [] }) {
    const t = useT();
    const { formatAmount } = useCurrencyFormatter();
    const [summary, setSummary] = useState(null);
    const [charts, setCharts] = useState(null);
    const [deptCost, setDeptCost] = useState(null);
    const [topEarners, setTopEarners] = useState(null);
    const [loadError, setLoadError] = useState(false);
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const employeeDetailsTable = useServerTable('api/payslip-reports/employee-details', {
        baseParams: { start_date: dateRange.start, end_date: dateRange.end },
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    useEffect(() => {
        const fail = (err) => { console.error(err?.response?.data); setLoadError(true); };
        axios.get('api/payslip-reports/summary').then((res) => setSummary(res.data.data)).catch(fail);
        axios.get('api/payslip-reports/charts').then((res) => setCharts(res.data.data)).catch(fail);
        axios.get('api/payslip-reports/department-cost').then((res) => setDeptCost(res.data.data)).catch(fail);
        axios.get('api/payslip-reports/top-earners').then((res) => setTopEarners(res.data.data)).catch(fail);
    }, []);

    const flatEmployeeData = useMemo(() => {
        const rows = [];
        employeeDetailsTable.rows.forEach((emp) => {
            rows.push({
                id: `${emp.id}-c1`,
                name: emp.name,
                employee_number: emp.employee_number,
                position: emp.position,
                department: emp.department,
                currency: emp.currency1 || '—',
                basic_salary: emp.basic_salary,
                allowances: emp.allowances,
                deductions: emp.deductions,
                net_pay: emp.net_pay,
                payslip_count: emp.payslip_count,
                payroll_periods: emp.payroll_periods,
            });
            if (emp.currency2) {
                rows.push({
                    id: `${emp.id}-c2`,
                    name: `${emp.name} (2)`,
                    employee_number: emp.employee_number,
                    position: emp.position,
                    department: emp.department,
                    currency: emp.currency2,
                    basic_salary: emp.basic_salary_2,
                    allowances: emp.allowances_2,
                    deductions: emp.deductions_2,
                    net_pay: emp.net_pay_2,
                    payslip_count: emp.payslip_count,
                    payroll_periods: emp.payroll_periods,
                });
            }
        });
        return rows;
    }, [employeeDetailsTable.rows]);

    const employeeColumns = [
        { key: 'name', label: t('Employee Name'), sortable: true, render: (row) => <span className="font-medium whitespace-nowrap">{row.name}</span> },
        { key: 'employee_number', label: t('Employee ID'), sortable: true, render: (row) => <span className="font-mono text-xs whitespace-nowrap">{row.employee_number || '—'}</span> },
        { key: 'position', label: t('Position'), sortable: true, render: (row) => <span className="whitespace-nowrap">{row.position}</span> },
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'currency', label: t('Currency'), sortable: true },
        { key: 'basic_salary', label: t('Basic Salary'), sortable: true, className: 'text-right', render: (row) => <span className="whitespace-nowrap">{formatAmount(row.basic_salary)}</span> },
        { key: 'allowances', label: t('Allowances'), sortable: true, className: 'text-right', render: (row) => <span className="text-green-600 dark:text-green-400 whitespace-nowrap">{formatAmount(row.allowances)}</span> },
        { key: 'deductions', label: t('Deductions'), sortable: true, className: 'text-right', render: (row) => <span className="text-red-600 dark:text-red-400 whitespace-nowrap">{formatAmount(row.deductions)}</span> },
        { key: 'net_pay', label: t('Net Salary'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{formatAmount(row.net_pay)}</span> },
        { key: 'payslip_count', label: t('Payslips'), sortable: true, className: 'text-center' },
        { key: 'payroll_periods', label: t('Payroll Periods'), sortable: false, render: (row) => <span className="text-xs text-slate-500 dark:text-slate-400 max-w-xs truncate block">{row.payroll_periods}</span> },
    ];

    const topEarnerColumns = [
        { key: 'rank', label: '#', sortable: false, render: (row) => <span className="text-slate-400 font-medium">{row.rank}</span> },
        { key: 'name', label: t('Employee'), sortable: true, render: (row) => (
            <div>
                <div className="font-medium">{row.name}</div>
                <div className="text-xs text-slate-400">{row.position}</div>
            </div>
        )},
        { key: 'department', label: t('Department'), sortable: true },
        { key: 'net_pay', label: t('Net Pay'), sortable: true, className: 'text-right', render: (row) => <span className="font-semibold whitespace-nowrap">{formatAmount(row.net_pay)}</span> },
    ];

    const topC1Data = useMemo(() => (topEarners?.top_c1 || []).map((e, i) => ({ ...e, id: e.id, rank: i + 1, net_pay: e.net_pay })), [topEarners]);
    const topC2Data = useMemo(() => (topEarners?.top_c2 || []).map((e, i) => ({ ...e, id: e.id, rank: i + 1, net_pay: e.net_pay_2 })), [topEarners]);

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Payslip Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Overview of payroll, allowances, deductions, and employee processing')}</p>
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
                <>
                    <div>
                        <h2 className="text-sm font-semibold text-slate-500 dark:text-slate-400 mb-3">
                            {summary.currency1 || t('Currency 1')}
                        </h2>
                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                            <ReportKpiCard title={t('Total Net Payroll')} value={summary.c1?.net_pay} currency={summary.currency1} icon={Wallet} color="teal" formatAmount={formatAmount} />
                            <ReportKpiCard title={t('Total Allowances')} value={summary.c1?.allowances} currency={summary.currency1} icon={Gift} color="green" formatAmount={formatAmount} />
                            <ReportKpiCard title={t('Total Deductions')} value={summary.c1?.deductions} currency={summary.currency1} icon={MinusCircle} color="red" formatAmount={formatAmount} />
                            <ReportKpiCard title={t('Employees Processed')} value={summary.employees_processed} icon={Users} color="blue" formatAmount={formatAmount} />
                        </div>
                    </div>

                    {summary.currency2 && summary.c2 && (
                        <div>
                            <h2 className="text-sm font-semibold text-slate-500 dark:text-slate-400 mb-3">
                                {summary.currency2}
                            </h2>
                            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                                <ReportKpiCard title={t('Total Net Payroll')} value={summary.c2?.net_pay} currency={summary.currency2} icon={Wallet} color="teal" formatAmount={formatAmount} />
                                <ReportKpiCard title={t('Total Allowances')} value={summary.c2?.allowances} currency={summary.currency2} icon={Gift} color="green" formatAmount={formatAmount} />
                                <ReportKpiCard title={t('Total Deductions')} value={summary.c2?.deductions} currency={summary.currency2} icon={MinusCircle} color="red" formatAmount={formatAmount} />
                                <ReportKpiCard title={t('Payslips Count')} value={summary.payslip_count} icon={Receipt} color="amber" formatAmount={formatAmount} />
                            </div>
                        </div>
                    )}
                </>
            )}

            {/* Charts */}
            {!charts ? (
                <div className="text-sm text-slate-400">{t('Loading charts...')}</div>
            ) : (
                <>
                    {/* Bar Charts: Allowances vs Deductions */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                                {t('Allowances vs Deductions')} {charts.currency1 ? `(${charts.currency1})` : ''}
                            </h3>
                            <GroupedBarChart labels={charts.bar_labels} series={charts.bar_c1} height={300} formatAmount={formatAmount} />
                        </div>
                        {charts.currency2 && charts.bar_c2 && (
                            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                                    {t('Allowances vs Deductions')} ({charts.currency2})
                                </h3>
                                <GroupedBarChart labels={charts.bar_labels} series={charts.bar_c2} height={300} formatAmount={formatAmount} />
                            </div>
                        )}
                    </div>

                    {/* Line Charts: Monthly Payroll Trends */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                                {t('Monthly Payroll Trends ({year})', { year: new Date().getFullYear() })} {charts.currency1 ? `— ${charts.currency1}` : ''}
                            </h3>
                            <LineChart data={charts.line_c1} height={350} />
                        </div>

                        {charts.currency2 && charts.line_c2 && (
                            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                                    {t('Monthly Payroll Trends ({year})', { year: new Date().getFullYear() })} — {charts.currency2}
                                </h3>
                                <LineChart data={charts.line_c2} height={350} />
                            </div>
                        )}
                    </div>
                </>
            )}

            {/* Department Cost Analysis */}
            {deptCost && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                            {t('Department Cost Analysis')} {deptCost.currency1 ? `(${deptCost.currency1})` : ''}
                        </h3>
                        <GroupedBarChart labels={deptCost.labels} series={deptCost.dept_c1} height={350} formatAmount={formatAmount} />
                    </div>
                    {deptCost.currency2 && deptCost.dept_c2 && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">
                                {t('Department Cost Analysis')} ({deptCost.currency2})
                            </h3>
                            <GroupedBarChart labels={deptCost.labels} series={deptCost.dept_c2} height={350} formatAmount={formatAmount} />
                        </div>
                    )}
                </div>
            )}

            {/* Top Earners */}
            {topEarners && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <DataTable
                        title={`${t('Top Earners')} ${topEarners.currency1 ? `(${topEarners.currency1})` : ''}`}
                        columns={topEarnerColumns}
                        data={topC1Data}
                        searchable={false}
                        exportable={false}
                        emptyMessage={t('No data available.')}
                    />
                    {topEarners.currency2 && topEarners.top_c2.length > 0 && (
                        <DataTable
                            title={`${t('Top Earners')} (${topEarners.currency2})`}
                            columns={topEarnerColumns}
                            data={topC2Data}
                            searchable={false}
                            exportable={false}
                            emptyMessage={t('No data available.')}
                        />
                    )}
                </div>
            )}

            {/* Employee Payslip Details */}
            <DataTable
                title={t('All Employees Payslip Details')}
                columns={employeeColumns}
                {...employeeDetailsTable.tableProps}
                data={flatEmployeeData}
                searchable={true}
                exportable={true}
                exportFilename="payslip-details"
                emptyMessage={t('No employee payslip data available.')}
                actions={
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                }
            />
            <TotalsBanner totals={employeeDetailsTable.extra?.totals} formatAmount={formatAmount} />
        </div>
    );
}
