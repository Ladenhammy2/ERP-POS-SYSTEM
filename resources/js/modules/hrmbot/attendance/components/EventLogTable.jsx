import React from 'react';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { RefreshCw } from 'lucide-react';

export default function EventLogTable({ table }) {
    const t = useT();
    const { formatDateTime } = useDateFormatter();

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'event_type',
            label: t('Event Type'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.event_type === 'CLOCK_IN' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                    row.event_type === 'CLOCK_OUT' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                    row.event_type === 'BREAK_START' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' :
                    'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                }`}>
                    {t(row.event_type?.replace('_', ' '))}
                </span>
            ),
        },
        {
            key: 'event_time',
            label: t('Time'),
            render: (row) => row.event_time ? formatDateTime(row.event_time) : '—',
        },
        { key: 'source', label: t('Source'), hideOnMobile: true },
        { key: 'timezone', label: t('Timezone'), hideOnMobile: true },
        {
            key: 'verification_method',
            label: t('Verification'),
            hideOnMobile: true,
            render: (row) => row.verification_method || '—',
        },
    ];

    const filterConfig = [
        BRANCH_FILTER,
        EMPLOYEE_FILTER,
        {
            key: 'event_type',
            label: t('Event Type'),
            options: [
                { label: t('Clock In'), value: 'CLOCK_IN' },
                { label: t('Clock Out'), value: 'CLOCK_OUT' },
                { label: t('Break Start'), value: 'BREAK_START' },
                { label: t('Break End'), value: 'BREAK_END' },
            ],
        },
        {
            key: 'source',
            label: t('Source'),
            options: [
                { label: t('Web'), value: 'WEB' },
                { label: t('Mobile'), value: 'MOBILE_APP' },
                { label: t('Kiosk'), value: 'KIOSK' },
                { label: t('Biometric'), value: 'BIOMETRIC' },
                { label: t('Manual'), value: 'MANUAL' },
            ],
        },
    ];

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm text-gray-500 dark:text-slate-400">{t('{n} events logged', { n: table.meta.total })}</p>
                <button
                    onClick={table.refresh}
                    className="flex items-center gap-2 px-3 py-1.5 text-sm text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200 transition"
                >
                    <RefreshCw className={`w-4 h-4 ${table.loading ? 'animate-spin' : ''}`} />
                    {t('Refresh')}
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
