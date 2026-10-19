import React, { useState } from 'react';
import { DataTable, DateRangePicker, Modal, useServerTable } from '../../../../components/shared';
import { ClipboardList } from 'lucide-react';

const actionColors = {
    created: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    updated: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    deleted: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    viewed: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
    approved: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
    rejected: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    downloaded: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300',
    submitted: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
    login: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    logout: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300',
};

const moduleColors = {
    employee: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300',
    department: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-300',
    payslip: 'bg-violet-100 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300',
    payroll_period: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300',
    allowance: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
    deduction: 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300',
    document: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300',
    document_type: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    advance_salary: 'bg-fuchsia-100 text-fuchsia-700 dark:bg-fuchsia-900/30 dark:text-fuchsia-300',
    leave_type: 'bg-lime-100 text-lime-700 dark:bg-lime-900/30 dark:text-lime-300',
    leave_balance: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    leave_request: 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-300',
    attendance_event: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-300',
    attendance_correction: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    weekly_plan: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
    shift: 'bg-pink-100 text-pink-700 dark:bg-pink-900/30 dark:text-pink-300',
    holiday: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    meeting: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-300',
    delivery: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    activity: 'bg-fuchsia-100 text-fuchsia-700 dark:bg-fuchsia-900/30 dark:text-fuchsia-300',
    user: 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-300',
    role: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300',
    permission: 'bg-violet-100 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300',
    currency: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300',
    settings: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    auth: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
};

export default function AuditTrailPage({ permissions = [] }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [viewingLog, setViewingLog] = useState(null);
    const table = useServerTable('api/audit-logs', {
        baseParams: {
            ...(dateRange.start && dateRange.end ? { from: dateRange.start, to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });

    const columns = [
        {
            key: 'user',
            label: 'User',
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium">{row.user?.name || 'System'}</div>
                    {row.user?.email && (
                        <div className="text-xs text-slate-400">{row.user.email}</div>
                    )}
                    {row.impersonator && (
                        <div className="text-xs font-medium text-amber-600 dark:text-amber-400">
                            via impersonation: {row.impersonator.name}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'module',
            label: 'Module',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${moduleColors[row.module] || 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300'}`}>
                    {row.module}
                </span>
            ),
        },
        {
            key: 'action',
            label: 'Action',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${actionColors[row.action] || actionColors.viewed}`}>
                    {row.action}
                </span>
            ),
        },
        {
            key: 'subject_name',
            label: 'Subject',
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium">{row.subject_name || '—'}</div>
                    {row.subject_type && (
                        <div className="text-xs text-slate-400">{row.subject_type}</div>
                    )}
                </div>
            ),
        },
        {
            key: 'description',
            label: 'Description',
            sortable: false,
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-400">{row.description || row.action}</span>
            ),
        },
        {
            key: 'actions',
            label: 'Actions',
            sortable: false,
            className: 'text-right',
            render: (row) => (
                <DataTable.ActionMenu
                    row={row}
                    actions={[
                        {
                            label: 'View Details',
                            variant: 'indigo',
                            onClick: () => setViewingLog(row),
                        },
                    ]}
                />
            ),
        },
    ];

    const filters = [
        {
            key: 'module',
            label: 'Module',
            options: [
                { value: 'employee', label: 'Employee' },
                { value: 'department', label: 'Department' },
                { value: 'payslip', label: 'Payslip' },
                { value: 'payroll_period', label: 'Payroll Period' },
                { value: 'allowance', label: 'Allowance' },
                { value: 'deduction', label: 'Deduction' },
                { value: 'document', label: 'Document' },
                { value: 'document_type', label: 'Document Type' },
                { value: 'advance_salary', label: 'Advance Salary' },
                { value: 'leave_type', label: 'Leave Type' },
                { value: 'leave_balance', label: 'Leave Balance' },
                { value: 'leave_request', label: 'Leave Request' },
                { value: 'attendance_event', label: 'Attendance Event' },
                { value: 'attendance_correction', label: 'Attendance Correction' },
                { value: 'weekly_plan', label: 'Weekly Plan' },
                { value: 'shift', label: 'Shift' },
                { value: 'holiday', label: 'Holiday' },
                { value: 'meeting', label: 'Meeting' },
                { value: 'delivery', label: 'Delivery' },
                { value: 'activity', label: 'Activity' },
                { value: 'user', label: 'User' },
                { value: 'role', label: 'Role' },
                { value: 'permission', label: 'Permission' },
                { value: 'currency', label: 'Currency' },
                { value: 'settings', label: 'Settings' },
                { value: 'auth', label: 'Authentication' },
            ],
        },
        {
            key: 'action',
            label: 'Action',
            options: [
                { value: 'created', label: 'Created' },
                { value: 'updated', label: 'Updated' },
                { value: 'deleted', label: 'Deleted' },
                { value: 'viewed', label: 'Viewed' },
                { value: 'approved', label: 'Approved' },
                { value: 'rejected', label: 'Rejected' },
                { value: 'downloaded', label: 'Downloaded' },
                { value: 'submitted', label: 'Submitted' },
                { value: 'login', label: 'Login' },
                { value: 'logout', label: 'Logout' },
            ],
        },
    ];

    const renderValues = (values) => {
        if (!values) return <span className="text-slate-400">—</span>;
        try {
            const parsed = typeof values === 'string' ? JSON.parse(values) : values;
            return (
                <pre className="text-xs bg-slate-50 dark:bg-slate-800 p-3 rounded-lg overflow-x-auto max-h-60">
                    {JSON.stringify(parsed, null, 2)}
                </pre>
            );
        } catch {
            return <span className="text-xs text-slate-500">{String(values)}</span>;
        }
    };

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Audit Trail</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">Track all activities and changes across the system.</p>
            </div>

            <DataTable
                title="Audit Logs"
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="audit-trail"
                permissions={permissions}
                emptyMessage="No audit logs found."
                showAddedOn={false}
                filters={filters}
                actions={
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                }
            />

            <Modal
                isOpen={!!viewingLog}
                onClose={() => setViewingLog(null)}
                title="Audit Log Details"
                size="lg"
            >
                {viewingLog && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <div className="text-xs text-gray-400">User</div>
                                <div className="text-sm font-medium">{viewingLog.user?.name || 'System'}</div>
                                {viewingLog.impersonator && (
                                    <div className="text-xs font-medium text-amber-600 dark:text-amber-400">
                                        via impersonation: {viewingLog.impersonator.name}
                                    </div>
                                )}
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Module</div>
                                <div className="text-sm font-medium capitalize">{viewingLog.module}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Action</div>
                                <div>
                                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${actionColors[viewingLog.action] || actionColors.viewed}`}>
                                        {viewingLog.action}
                                    </span>
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Subject</div>
                                <div className="text-sm font-medium">{viewingLog.subject_name || '—'}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">IP Address</div>
                                <div className="text-sm">{viewingLog.ip_address || '—'}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Date & Time</div>
                                <div className="text-sm">{viewingLog.created_at || '—'}</div>
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">Description</div>
                            <div className="text-sm text-gray-700 dark:text-slate-300">{viewingLog.description}</div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">Old Values</div>
                            {renderValues(viewingLog.old_values)}
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">New Values</div>
                            {renderValues(viewingLog.new_values)}
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
