import React from 'react';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Edit2, Trash2 } from 'lucide-react';

const dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

export default function ShiftAssignmentTable({ table, onEdit, onDelete, permissions = [] }) {
    const canManage = permissions.includes('attendance.assignment.manage');
    const { formatDate } = useDateFormatter();

    const columns = [
        {
            key: 'employee',
            label: 'Employee',
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'shift',
            label: 'Shift',
            render: (row) => row.shiftDefinition?.name || '—',
        },
        {
            key: 'effective_from',
            label: 'From',
            render: (row) => formatDate(row.effective_from) || '—',
        },
        {
            key: 'effective_to',
            label: 'To',
            render: (row) => formatDate(row.effective_to) || 'Ongoing',
        },
        {
            key: 'days_of_week',
            label: 'Days',
            render: (row) => {
                const days = Array.isArray(row.days_of_week)
                    ? row.days_of_week
                    : (row.day_of_week != null ? [row.day_of_week] : []);
                return days.length ? days.map((d) => dayNames[d] ?? d).join(', ') : 'Every day';
            },
        },
        {
            key: 'recording_method',
            label: 'Recording',
            hideOnMobile: true,
            render: (row) => (
                <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400">
                    {row.recording_method?.replace('_', ' ')}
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
            searchPlaceholder="Search assignments..."
            exportable={true}
            exportFilename="shift_assignments"
            filters={[
                BRANCH_FILTER,
                EMPLOYEE_FILTER,
                {
                    key: 'shift_definition_id',
                    label: 'Shift',
                    asyncOptions: {
                        endpoint: 'api/shift-definitions/search',
                        valueKey: 'id',
                        labelKey: 'name',
                        serverSearch: true,
                        // The filter must reach inactive shifts too — old
                        // assignments still reference them.
                        params: { include_inactive: 1 },
                        resolveEndpoint: (id) => `api/shift-definitions/${id}`,
                    },
                },
                {
                    key: 'active',
                    label: 'Current',
                    options: [
                        { label: 'Active', value: '1' },
                    ],
                },
                {
                    key: 'recording_method',
                    label: 'Recording',
                    options: [
                        { label: 'Positive', value: 'POSITIVE' },
                        { label: 'Negative', value: 'NEGATIVE' },
                        { label: 'Overtime Only', value: 'OVERTIME_ONLY' },
                    ],
                },
            ]}
            rowActions={rowActions}
        />
    );
}
