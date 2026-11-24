import React from 'react';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Edit2, Trash2 } from 'lucide-react';

const dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

export default function ShiftAssignmentTable({ table, onEdit, onDelete, permissions = [] }) {
    const canManage = permissions.includes('attendance.assignment.manage');
    const t = useT();
    const { formatDate } = useDateFormatter();

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'shift',
            label: t('Shift'),
            render: (row) => row.shiftDefinition?.name || '—',
        },
        {
            key: 'effective_from',
            label: t('From'),
            render: (row) => formatDate(row.effective_from) || '—',
        },
        {
            key: 'effective_to',
            label: 'To',
            render: (row) => formatDate(row.effective_to) || t('Ongoing'),
        },
        {
            key: 'days_of_week',
            label: t('Days'),
            render: (row) => {
                const days = Array.isArray(row.days_of_week)
                    ? row.days_of_week
                    : (row.day_of_week != null ? [row.day_of_week] : []);
                return days.length ? days.map((d) => t(dayNames[d] ?? String(d))).join(', ') : t('Every day');
            },
        },
        {
            key: 'recording_method',
            label: t('Recording'),
            hideOnMobile: true,
            render: (row) => (
                <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400">
                    {t(row.recording_method?.replace('_', ' '))}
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
            searchPlaceholder="Search assignments..."
            exportable={true}
            exportFilename="shift_assignments"
            filters={[
                BRANCH_FILTER,
                EMPLOYEE_FILTER,
                {
                    key: 'shift_definition_id',
                    label: t('Shift'),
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
                    label: t('Current'),
                    options: [
                        { label: t('Active'), value: '1' },
                    ],
                },
                {
                    key: 'recording_method',
                    label: t('Recording'),
                    options: [
                        { label: t('Positive'), value: 'POSITIVE' },
                        { label: t('Negative'), value: 'NEGATIVE' },
                        { label: t('Overtime Only'), value: 'OVERTIME_ONLY' },
                    ],
                },
            ]}
            rowActions={rowActions}
        />
    );
}
