import React, { useState } from 'react';
import axios from 'axios';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { useToast } from '../../../../components/shared/ToastProvider';
import AdminPunchModal from './AdminPunchModal';
import { RefreshCw, UserCheck, Check, X } from 'lucide-react';

export default function DailySummaryTable({ table, permissions = [] }) {
    const { formatDate, formatTime } = useDateFormatter();
    const [punchModalOpen, setPunchModalOpen] = useState(false);
    const toast = useToast();

    const canManage = permissions.includes('attendance.manage');

    const setApproval = async (row, status) => {
        try {
            await axios.put(`api/attendance/daily/${row.id}`, { approval_status: status });
            toast.success(`Marked ${status.toLowerCase()}`);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to update approval');
        }
    };

    const columns = [
        {
            key: 'employee',
            label: 'Employee',
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'work_date',
            label: 'Date',
            render: (row) => formatDate(row.work_date) || row.work_date || '—',
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.status === 'PRESENT' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                    row.status === 'LATE' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' :
                    row.status === 'ABSENT' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                    row.status === 'ON_LEAVE' ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' :
                    row.status === 'HOLIDAY' ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' :
                    'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400'
                }`}>
                    {row.status?.replace('_', ' ')}
                </span>
            ),
        },
        {
            key: 'first_in',
            label: 'First In',
            render: (row) => row.first_in ? formatTime(row.first_in) : '—',
        },
        {
            key: 'last_out',
            label: 'Last Out',
            render: (row) => row.last_out ? formatTime(row.last_out) : '—',
        },
        {
            key: 'worked_minutes',
            label: 'Worked',
            render: (row) => {
                const h = Math.floor((row.worked_minutes || 0) / 60);
                const m = (row.worked_minutes || 0) % 60;
                return `${h}h ${m}m`;
            },
        },
        {
            key: 'late_minutes',
            label: 'Late',
            hideOnMobile: true,
            render: (row) => {
                if (!row.late_minutes) return '—';
                const h = Math.floor(row.late_minutes / 60);
                const m = row.late_minutes % 60;
                return h > 0 ? `${h}h ${m}m` : `${m}m`;
            },
        },
        {
            key: 'overtime_minutes',
            label: 'Overtime',
            hideOnMobile: true,
            render: (row) => {
                if (!row.overtime_minutes) return '—';
                const h = Math.floor(row.overtime_minutes / 60);
                const m = row.overtime_minutes % 60;
                return h > 0 ? `${h}h ${m}m` : `${m}m`;
            },
        },
        {
            key: 'approval_status',
            label: 'Approval',
            hideOnMobile: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.approval_status === 'APPROVED' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                    row.approval_status === 'REJECTED' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                    'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                }`}>
                    {row.approval_status}
                </span>
            ),
        },
    ];

    const filterConfig = [
        BRANCH_FILTER,
        EMPLOYEE_FILTER,
        {
            key: 'status',
            label: 'Status',
            options: [
                { label: 'Present', value: 'PRESENT' },
                { label: 'Late', value: 'LATE' },
                { label: 'Absent', value: 'ABSENT' },
                { label: 'On Leave', value: 'ON_LEAVE' },
                { label: 'Holiday', value: 'HOLIDAY' },
                { label: 'Incomplete', value: 'INCOMPLETE' },
                { label: 'Missed Punch', value: 'MISSED_PUNCH' },
            ],
        },
        {
            key: 'approval_status',
            label: 'Approval',
            options: [
                { label: 'Pending', value: 'PENDING' },
                { label: 'Approved', value: 'APPROVED' },
                { label: 'Rejected', value: 'REJECTED' },
            ],
        },
    ];

    const rowActions = canManage ? [
        { icon: Check, label: 'Approve', onClick: (row) => setApproval(row, 'APPROVED'), show: (row) => row.approval_status === 'PENDING' },
        { icon: X, label: 'Reject', onClick: (row) => setApproval(row, 'REJECTED'), show: (row) => row.approval_status === 'PENDING' },
        { icon: RefreshCw, label: 'Reset to Pending', onClick: (row) => setApproval(row, 'PENDING'), show: (row) => row.approval_status !== 'PENDING' },
    ] : [];

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm text-gray-500 dark:text-slate-400">{table.meta.total} records</p>
                <div className="flex items-center gap-3">
                    {canManage && (
                        <button
                            onClick={() => setPunchModalOpen(true)}
                            className="flex items-center gap-2 px-3 py-1.5 text-sm font-medium text-teal-600 dark:text-teal-400 hover:text-teal-700 dark:hover:text-teal-300 border border-teal-200 dark:border-teal-800 rounded-lg hover:bg-teal-50 dark:hover:bg-teal-900/20 transition"
                        >
                            <UserCheck className="w-4 h-4" />
                            Punch for Employee
                        </button>
                    )}
                    <button
                        onClick={table.refresh}
                        className="flex items-center gap-2 px-3 py-1.5 text-sm text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200 transition"
                    >
                        <RefreshCw className={`w-4 h-4 ${table.loading ? 'animate-spin' : ''}`} />
                        Refresh
                    </button>
                </div>
            </div>
            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search summaries..."
                exportable={true}
                exportFilename="attendance_daily"
                filters={filterConfig}
                rowActions={rowActions}
            />

            {punchModalOpen && (
                <AdminPunchModal
                    isOpen={true}
                    onClose={() => setPunchModalOpen(false)}
                    onPunched={table.refresh}
                />
            )}
        </div>
    );
}
