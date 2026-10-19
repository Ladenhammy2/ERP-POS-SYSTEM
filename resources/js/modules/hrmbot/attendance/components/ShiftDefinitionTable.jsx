import React from 'react';
import { DataTable } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Edit2, Trash2 } from 'lucide-react';

export default function ShiftDefinitionTable({ table, onEdit, onDelete, permissions = [] }) {
    const canManage = permissions.includes('attendance.shift.manage');
    const { formatWallTime } = useDateFormatter();

    const columns = [
        { key: 'name', label: 'Name' },
        {
            key: 'start_time',
            label: 'Start',
            render: (row) => formatWallTime(row.start_time) || '—',
        },
        {
            key: 'end_time',
            label: 'End',
            render: (row) => formatWallTime(row.end_time) || '—',
        },
        {
            key: 'crosses_midnight',
            label: 'Overnight',
            render: (row) => row.crosses_midnight ? 'Yes' : 'No',
        },
        {
            key: 'grace_minutes',
            label: 'Grace',
            render: (row) => `${row.grace_minutes}m`,
        },
        {
            key: 'break_duration_minutes',
            label: 'Break',
            render: (row) => `${row.break_duration_minutes}m`,
        },
        {
            key: 'is_active',
            label: 'Status',
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.is_active
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                        : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                }`}>
                    {row.is_active ? 'Active' : 'Inactive'}
                </span>
            ),
        },
    ];

    const rowActions = canManage ? [
        { icon: Edit2, label: 'Edit', onClick: onEdit },
        { icon: Trash2, label: 'Delete', onClick: onDelete, danger: true },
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
                    label: 'Status',
                    options: [
                        { label: 'Active', value: '1' },
                        { label: 'Inactive', value: '0' },
                    ],
                },
                {
                    key: 'crosses_midnight',
                    label: 'Overnight',
                    options: [
                        { label: 'Yes', value: '1' },
                        { label: 'No', value: '0' },
                    ],
                },
            ]}
            rowActions={rowActions}
        />
    );
}
