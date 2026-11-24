import React from 'react';
import { DataTable, EMPLOYEE_FILTER, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { ShieldCheck, ShieldX } from 'lucide-react';

const statusColors = {
    PENDING: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    SYNCED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    REJECTED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

export default function AttendanceSyncQueuePage({ permissions = [] }) {
    const t = useT();
    const { formatDateTime } = useDateFormatter();
    const table = useServerTable('api/attendance/offline-queue', { defaultSort: 'created_at', defaultDir: 'desc' });

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'event_type',
            label: t('Event'),
            render: (row) => row.payload?.event_type ? t(row.payload.event_type.replace(/_/g, ' ')) : '—',
        },
        {
            key: 'client_timestamp',
            label: t('Client Time'),
            render: (row) => row.client_timestamp ? formatDateTime(row.client_timestamp) : '—',
        },
        {
            key: 'signature_verified',
            label: t('Signature'),
            render: (row) => (
                <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.signature_verified
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                        : 'bg-gray-100 text-gray-500 dark:bg-slate-800 dark:text-slate-400'
                }`}>
                    {row.signature_verified ? <ShieldCheck className="w-3 h-3" /> : <ShieldX className="w-3 h-3" />}
                    {row.signature_verified ? t('Verified') : t('Unverified')}
                </span>
            ),
        },
        {
            key: 'sync_status',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${statusColors[row.sync_status] || ''}`}>
                    {t(row.sync_status)}
                </span>
            ),
        },
        {
            key: 'rejection_reason',
            label: t('Rejection Reason'),
            hideOnMobile: true,
            render: (row) => row.rejection_reason?.length > 60
                ? <span title={row.rejection_reason}>{row.rejection_reason.substring(0, 60)}…</span>
                : row.rejection_reason || '—',
        },
        {
            key: 'created_at',
            label: t('Received'),
            render: (row) => row.created_at ? formatDateTime(row.created_at) : '—',
        },
    ];

    const filterConfig = [
        EMPLOYEE_FILTER,
        {
            key: 'sync_status',
            label: t('Status'),
            options: [
                { label: t('Pending'), value: 'PENDING' },
                { label: t('Synced'), value: 'SYNCED' },
                { label: t('Rejected'), value: 'REJECTED' },
            ],
        },
        {
            key: 'signature_verified',
            label: t('Signature'),
            options: [
                { label: t('Verified'), value: '1' },
                { label: t('Unverified'), value: '0' },
            ],
        },
    ];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Sync Queue')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Mobile offline punches — every synced event lands here before writing to the event log.')}</p>
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search queue..."
                exportable={true}
                exportFilename="attendance_offline_queue"
                filters={filterConfig}
            />
        </div>
    );
}
