import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { DataTable, DateChooser, BRANCH_FILTER, EMPLOYEE_FILTER, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Lock, Unlock, Download, FileSpreadsheet } from 'lucide-react';

const lockStatusColors = {
    OPEN: 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400',
    LOCKED: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    EXPORTED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
};

export default function AttendanceTimesheetPage({ permissions = [] }) {
    const { formatDate, toDateInputValue } = useDateFormatter();
    const today = toDateInputValue(new Date());
    const [showGenerate, setShowGenerate] = useState(false);
    const [showExport, setShowExport] = useState(false);
    const [genForm, setGenForm] = useState({
        from_date: today,
        to_date: today,
    });
    const [exportForm, setExportForm] = useState({
        from_date: today,
        to_date: today,
    });
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/attendance/timesheets', {
        defaultSort: 'period_start',
        defaultDir: 'desc',
    });

    const handleGenerate = async () => {
        setActionLoading(true);
        try {
            await axios.post('api/attendance/timesheets/generate', genForm);
            toast.success(t('Timesheets generated successfully'));
            setShowGenerate(false);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to generate'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleLock = async (item) => {
        try {
            await axios.post(`api/attendance/timesheets/${item.id}/lock`);
            toast.success(t('Timesheet locked'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to lock'));
        }
    };

    const handleUnlock = async (item) => {
        try {
            await axios.post(`api/attendance/timesheets/${item.id}/unlock`);
            toast.success(t('Timesheet unlocked'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to unlock'));
        }
    };

    const handleExport = async () => {
        setActionLoading(true);
        try {
            const res = await axios.post('api/attendance/timesheets/export', exportForm, { responseType: 'blob' });
            const url = window.URL.createObjectURL(new Blob([res.data], { type: 'text/csv' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = `attendance-timesheets-${exportForm.from_date}-to-${exportForm.to_date}.csv`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.URL.revokeObjectURL(url);

            const exported = res.headers['x-exported-count'];
            const marked = res.headers['x-marked-exported'];
            toast.success(t('Exported {n} timesheet(s)', { n: exported ?? '' }) + (marked ? t(' — {m} marked EXPORTED', { m: marked }) : ''));
            setShowExport(false);
            table.refresh();
        } catch (err) {
            let message = t('Failed to export');
            if (err.response?.data instanceof Blob) {
                try { message = JSON.parse(await err.response.data.text()).message || message; } catch {}
            } else {
                message = err.response?.data?.message || message;
            }
            toast.error(message);
        } finally {
            setActionLoading(false);
        }
    };

    const canManage = permissions.includes('attendance.timesheet.generate');

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'period_start',
            label: t('Period'),
            render: (row) => `${formatDate(row.period_start) || row.period_start} → ${formatDate(row.period_end) || row.period_end}`,
        },
        {
            key: 'total_worked_minutes',
            label: t('Worked'),
            render: (row) => {
                const h = Math.floor((row.total_worked_minutes || 0) / 60);
                const m = (row.total_worked_minutes || 0) % 60;
                return `${h}h ${m}m`;
            },
        },
        {
            key: 'total_overtime_minutes',
            label: t('Overtime'),
            hideOnMobile: true,
            render: (row) => {
                if (!row.total_overtime_minutes) return '—';
                const h = Math.floor(row.total_overtime_minutes / 60);
                const m = row.total_overtime_minutes % 60;
                return h > 0 ? `${h}h ${m}m` : `${m}m`;
            },
        },
        {
            key: 'days_present',
            label: t('Present'),
            render: (row) => row.days_present,
        },
        {
            key: 'days_absent',
            label: t('Absent'),
            render: (row) => row.days_absent,
        },
        {
            key: 'days_on_leave',
            label: t('On Leave'),
            render: (row) => row.days_on_leave,
        },
        {
            key: 'lock_status',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${lockStatusColors[row.lock_status] || ''}`}>
                    {t(row.lock_status)}
                </span>
            ),
        },
    ];

    const rowActions = canManage ? [
        { icon: Lock, label: t('Lock'), onClick: handleLock, show: (row) => row.lock_status === 'OPEN' },
        { icon: Unlock, label: t('Unlock'), onClick: handleUnlock, show: (row) => row.lock_status === 'LOCKED' },
    ] : [];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Timesheets')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Generate, lock, and export attendance timesheets for payroll.')}</p>
                </div>
                {canManage && (
                    <div className="flex gap-2">
                        <button
                            onClick={() => setShowExport(true)}
                            className="flex items-center gap-2 px-4 py-2 border border-gray-200 dark:border-slate-700 text-gray-600 dark:text-slate-400 rounded-lg text-sm font-medium hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                        >
                            <Download className="w-4 h-4" />
                            {t('Export')}
                        </button>
                        <button
                            onClick={() => setShowGenerate(true)}
                            className="flex items-center gap-2 px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                        >
                            <FileSpreadsheet className="w-4 h-4" />
                            {t('Generate')}
                        </button>
                    </div>
                )}
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search timesheets..."
                exportable={true}
                exportFilename="attendance_timesheets"
                filters={[
                    BRANCH_FILTER,
                    EMPLOYEE_FILTER,
                    {
                        key: 'lock_status',
                        label: t('Status'),
                        options: [
                            { label: t('Open'), value: 'OPEN' },
                            { label: t('Locked'), value: 'LOCKED' },
                            { label: t('Exported'), value: 'EXPORTED' },
                        ],
                    },
                ]}
                permissions={permissions}
                rowActions={rowActions}
            />

            {showGenerate && (
                <Modal isOpen={showGenerate} onClose={() => setShowGenerate(false)} title={t('Generate Timesheets')} size="sm">
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('From Date')}</label>
                            <DateChooser
                                value={genForm.from_date}
                                onChange={(value) => setGenForm({ ...genForm, from_date: value })}
                                maxDate={genForm.to_date}
                                buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            />
                        </div>
                        <div>
                            <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('To Date')}</label>
                            <DateChooser
                                value={genForm.to_date}
                                onChange={(value) => setGenForm({ ...genForm, to_date: value })}
                                minDate={genForm.from_date}
                                buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            />
                        </div>
                        <div className="flex justify-end gap-3 pt-2">
                            <button onClick={() => setShowGenerate(false)} className="px-4 py-2 border border-red-300 dark:border-red-700 text-red-600 dark:text-red-400 rounded-lg text-sm font-medium hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button onClick={handleGenerate} disabled={actionLoading} className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition disabled:opacity-50">
                                {actionLoading ? t('Generating...') : t('Generate')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {showExport && (
                <Modal isOpen={showExport} onClose={() => setShowExport(false)} title={t('Export Timesheets')} size="sm">
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('From Date')}</label>
                            <DateChooser
                                value={exportForm.from_date}
                                onChange={(value) => setExportForm({ ...exportForm, from_date: value })}
                                maxDate={exportForm.to_date}
                                buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            />
                        </div>
                        <div>
                            <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('To Date')}</label>
                            <DateChooser
                                value={exportForm.to_date}
                                onChange={(value) => setExportForm({ ...exportForm, to_date: value })}
                                minDate={exportForm.from_date}
                                buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            />
                        </div>
                        <div className="flex justify-end gap-3 pt-2">
                            <button onClick={() => setShowExport(false)} className="px-4 py-2 border border-red-300 dark:border-red-700 text-red-600 dark:text-red-400 rounded-lg text-sm font-medium hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button onClick={handleExport} disabled={actionLoading} className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition disabled:opacity-50">
                                {actionLoading ? t('Exporting...') : t('Export')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
