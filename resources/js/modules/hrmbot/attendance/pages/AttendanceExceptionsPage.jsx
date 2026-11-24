import React from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { DataTable, useServerTable, useT } from '../../../../components/shared';
import { Check, X } from 'lucide-react';

const severityColors = {
    LOW: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    MEDIUM: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    HIGH: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const statusColors = {
    OPEN: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    RESOLVED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    IGNORED: 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400',
};

export default function AttendanceExceptionsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/attendance/exceptions', { defaultSort: 'exception_date' });

    const handleResolve = async (item) => {
        try {
            await axios.post(`api/attendance/exceptions/${item.id}/resolve`);
            toast.success(t('Exception resolved'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to resolve'));
        }
    };

    const handleIgnore = async (item) => {
        try {
            await axios.post(`api/attendance/exceptions/${item.id}/ignore`);
            toast.success(t('Exception ignored'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to ignore'));
        }
    };

    const canManage = permissions.includes('attendance.exception.resolve');

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'exception_type',
            label: t('Type'),
            render: (row) => t(row.exception_type?.replace(/_/g, ' ')),
        },
        {
            key: 'exception_date',
            label: t('Date'),
            render: (row) => row.exception_date || '—',
        },
        {
            key: 'severity',
            label: t('Severity'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${severityColors[row.severity] || ''}`}>
                    {t(row.severity)}
                </span>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${statusColors[row.status] || ''}`}>
                    {t(row.status)}
                </span>
            ),
        },
    ];

    const filterConfig = [
        {
            key: 'status',
            label: t('Status'),
            options: [
                { label: t('Open'), value: 'OPEN' },
                { label: t('Resolved'), value: 'RESOLVED' },
                { label: t('Ignored'), value: 'IGNORED' },
            ],
        },
        {
            key: 'severity',
            label: t('Severity'),
            options: [
                { label: t('Low'), value: 'LOW' },
                { label: t('Medium'), value: 'MEDIUM' },
                { label: t('High'), value: 'HIGH' },
            ],
        },
    ];

    const rowActions = canManage ? [
        { icon: Check, label: t('Resolve'), onClick: handleResolve, show: (row) => row.status === 'OPEN' },
        { icon: X, label: t('Ignore'), onClick: handleIgnore, show: (row) => row.status === 'OPEN' },
    ] : [];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Attendance Exceptions')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Actionable queue of attendance anomalies requiring attention.')}</p>
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search exceptions..."
                exportable={true}
                exportFilename="attendance_exceptions"
                filters={filterConfig}
                rowActions={rowActions}
            />
        </div>
    );
}
