import React from 'react';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { RefreshCw } from 'lucide-react';

export default function EventLogTable({ table }) {
    const { formatDateTime } = useDateFormatter();

    const columns = [
        {
            key: 'employee',
            label: 'Employee',
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'event_type',
            label: 'Event Type',
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.event_type === 'CLOCK_IN' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                    row.event_type === 'CLOCK_OUT' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                    row.event_type === 'BREAK_START' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' :
                    'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                }`}>
                    {row.event_type?.replace('_', ' ')}
                </span>
            ),
        },
        {
            key: 'event_time',
            label: 'Time',
            render: (row) => row.event_time ? formatDateTime(row.event_time) : '—',
        },
        { key: 'source', label: 'Source', hideOnMobile: true },
        { key: 'timezone', label: 'Timezone', hideOnMobile: true },
        {
            key: 'verification_method',
            label: 'Verification',
            hideOnMobile: true,
            render: (row) => row.verification_method || '—',
        },
    ];

    const filterConfig = [
        BRANCH_FILTER,
        EMPLOYEE_FILTER,
        {
            key: 'event_type',
            label: 'Event Type',
            options: [
                { label: 'Clock In', value: 'CLOCK_IN' },
                { label: 'Clock Out', value: 'CLOCK_OUT' },
                { label: 'Break Start', value: 'BREAK_START' },
                { label: 'Break End', value: 'BREAK_END' },
            ],
        },
        {
            key: 'source',
            label: 'Source',
            options: [
                { label: 'Web', value: 'WEB' },
                { label: 'Mobile', value: 'MOBILE_APP' },
                { label: 'Kiosk', value: 'KIOSK' },
                { label: 'Biometric', value: 'BIOMETRIC' },
                { label: 'Manual', value: 'MANUAL' },
            ],
        },
    ];

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm text-gray-500 dark:text-slate-400">{table.meta.total} events logged</p>
                <button
                    onClick={table.refresh}
                    className="flex items-center gap-2 px-3 py-1.5 text-sm text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200 transition"
                >
                    <RefreshCw className={`w-4 h-4 ${table.loading ? 'animate-spin' : ''}`} />
                    Refresh
                </button>
            </div>
            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search events..."
                exportable={true}
                exportFilename="attendance_events"
                filters={filterConfig}
            />
        </div>
    );
}
