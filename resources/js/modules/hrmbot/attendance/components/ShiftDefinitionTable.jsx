import React from 'react';
import { DataTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Edit2, Trash2 } from 'lucide-react';

export default function ShiftDefinitionTable({ table, onEdit, onDelete, permissions = [] }) {
    const canManage = permissions.includes('attendance.shift.manage');
    const t = useT();
    const { formatWallTime } = useDateFormatter();

    const columns = [
        { key: 'name', label: t('Name') },
        {
            key: 'start_time',
            label: t('Start'),
            render: (row) => formatWallTime(row.start_time) || '—',
        },
        {
            key: 'end_time',
            label: t('End'),
            render: (row) => formatWallTime(row.end_time) || '—',
        },
        {
            key: 'crosses_midnight',
            label: t('Overnight'),
            render: (row) => row.crosses_midnight ? t('Yes') : t('No'),
        },
        {
            key: 'grace_minutes',
            label: t('Grace'),
            render: (row) => `${row.grace_minutes}m`,
        },
        {
            key: 'break_duration_minutes',
            label: t('Break'),
            render: (row) => `${row.break_duration_minutes}m`,
        },
        {
            key: 'is_active',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.is_active
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                        : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                }`}>
                    {row.is_active ? t('Active') : t('Inactive')}
                </span>
            ),
        },
    ];

    const rowActions = canManage ? [
        { icon: Edit2, label: t('Edit'), onClick: onEdit },
        { icon: Trash2, label: t('Delete'), onClick: onDelete, danger: true },
    ] : [];

    return (
        <DataTable
            columns={columns}
            {...table.tableProps}
            searchable={true}
            searchPlaceholder="Search shifts..."
            exportable={true}
            exportFilename="shift_definitions"
            filters={[
                {
                    key: 'is_active',
                    label: t('Status'),
                    options: [
                        { label: t('Active'), value: '1' },
                        { label: t('Inactive'), value: '0' },
                    ],
                },
                {
                    key: 'crosses_midnight',
                    label: t('Overnight'),
                    options: [
                        { label: t('Yes'), value: '1' },
                        { label: 'No', value: '0' },
                    ],
                },
            ]}
            rowActions={rowActions}
        />
    );
}
