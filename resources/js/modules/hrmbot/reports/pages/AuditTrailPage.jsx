import React, { useState } from 'react';
import { DataTable, DateRangePicker, Modal, useServerTable, useT } from '../../../../components/shared';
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

const MODULE_LABELS = {
    employee: 'Employee', department: 'Department', payslip: 'Payslip', payroll_period: 'Payroll Period',
    allowance: 'Allowance', deduction: 'Deduction', document: 'Document', document_type: 'Document Type',
    advance_salary: 'Advance Salary', leave_type: 'Leave Type', leave_balance: 'Leave Balance',
    leave_request: 'Leave Request', attendance_event: 'Attendance Event', attendance_correction: 'Attendance Correction',
    weekly_plan: 'Weekly Plan', shift: 'Shift', holiday: 'Holiday', meeting: 'Meeting', delivery: 'Delivery',
    activity: 'Activity', user: 'User', role: 'Role', permission: 'Permission', currency: 'Currency',
    settings: 'Settings', auth: 'Authentication',
};

const ACTION_LABELS = {
    created: 'Created', updated: 'Updated', deleted: 'Deleted', viewed: 'Viewed', approved: 'Approved',
    rejected: 'Rejected', downloaded: 'Downloaded', submitted: 'Submitted', login: 'Login', logout: 'Logout',
};

export default function AuditTrailPage({ permissions = [] }) {
    const t = useT();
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
            label: t('User'),
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium">{row.user?.name || t('System')}</div>
                    {row.user?.email && (
                        <div className="text-xs text-slate-400">{row.user.email}</div>
                    )}
                    {row.impersonator && (
                        <div className="text-xs font-medium text-amber-600 dark:text-amber-400">
                            {t('via impersonation: {name}', { name: row.impersonator.name })}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'module',
            label: t('Module'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${moduleColors[row.module] || 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300'}`}>
                    {t(MODULE_LABELS[row.module] || row.module)}
                </span>
            ),
        },
        {
            key: 'action',
            label: t('Action'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${actionColors[row.action] || actionColors.viewed}`}>
                    {t(ACTION_LABELS[row.action] || row.action)}
                </span>
            ),
        },
        {
            key: 'subject_name',
            label: t('Subject'),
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
            label: t('Description'),
            sortable: false,
            render: (row) => (
                <span className="text-sm text-slate-600 dark:text-slate-400">{row.description || row.action}</span>
            ),
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            className: 'text-right',
            render: (row) => (
                <DataTable.ActionMenu
                    row={row}
                    actions={[
                        {
                            label: t('View Details'),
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
            label: t('Module'),
            options: [
                { value: 'employee', label: t('Employee') },
                { value: 'department', label: t('Department') },
                { value: 'payslip', label: t('Payslip') },
                { value: 'payroll_period', label: t('Payroll Period') },
                { value: 'allowance', label: t('Allowance') },
                { value: 'deduction', label: t('Deduction') },
                { value: 'document', label: t('Document') },
                { value: 'document_type', label: t('Document Type') },
                { value: 'advance_salary', label: t('Advance Salary') },
                { value: 'leave_type', label: t('Leave Type') },
                { value: 'leave_balance', label: t('Leave Balance') },
                { value: 'leave_request', label: t('Leave Request') },
                { value: 'attendance_event', label: t('Attendance Event') },
                { value: 'attendance_correction', label: t('Attendance Correction') },
                { value: 'weekly_plan', label: t('Weekly Plan') },
                { value: 'shift', label: t('Shift') },
                { value: 'holiday', label: t('Holiday') },
                { value: 'meeting', label: t('Meeting') },
                { value: 'delivery', label: t('Delivery') },
                { value: 'activity', label: t('Activity') },
                { value: 'user', label: t('User') },
                { value: 'role', label: t('Role') },
                { value: 'permission', label: t('Permission') },
                { value: 'currency', label: t('Currency') },
                { value: 'settings', label: t('Settings') },
                { value: 'auth', label: t('Authentication') },
            ],
        },
        {
            key: 'action',
            label: t('Action'),
            options: [
                { value: 'created', label: t('Created') },
                { value: 'updated', label: t('Updated') },
                { value: 'deleted', label: t('Deleted') },
                { value: 'viewed', label: t('Viewed') },
                { value: 'approved', label: t('Approved') },
                { value: 'rejected', label: t('Rejected') },
                { value: 'downloaded', label: t('Downloaded') },
                { value: 'submitted', label: t('Submitted') },
                { value: 'login', label: t('Login') },
                { value: 'logout', label: t('Logout') },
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
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Audit Trail')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Track all activities and changes across the system.')}</p>
            </div>

            <DataTable
                title={t('Audit Logs')}
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportable={true}
                exportFilename="audit-trail"
                permissions={permissions}
                emptyMessage={t('No audit logs found.')}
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
                title={t('Audit Log Details')}
                size="lg"
            >
                {viewingLog && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <div className="text-xs text-gray-400">{t('User')}</div>
                                <div className="text-sm font-medium">{viewingLog.user?.name || t('System')}</div>
                                {viewingLog.impersonator && (
                                    <div className="text-xs font-medium text-amber-600 dark:text-amber-400">
                                        {t('via impersonation: {name}', { name: viewingLog.impersonator.name })}
                                    </div>
                                )}
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Module')}</div>
                                <div className="text-sm font-medium capitalize">{t(MODULE_LABELS[viewingLog.module] || viewingLog.module)}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Action')}</div>
                                <div>
                                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${actionColors[viewingLog.action] || actionColors.viewed}`}>
                                        {t(ACTION_LABELS[viewingLog.action] || viewingLog.action)}
                                    </span>
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Subject')}</div>
                                <div className="text-sm font-medium">{viewingLog.subject_name || '—'}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('IP Address')}</div>
                                <div className="text-sm">{viewingLog.ip_address || '—'}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Date & Time')}</div>
                                <div className="text-sm">{viewingLog.created_at || '—'}</div>
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">{t('Description')}</div>
                            <div className="text-sm text-gray-700 dark:text-slate-300">{viewingLog.description}</div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">{t('Old Values')}</div>
                            {renderValues(viewingLog.old_values)}
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 mb-1">{t('New Values')}</div>
                            {renderValues(viewingLog.new_values)}
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
