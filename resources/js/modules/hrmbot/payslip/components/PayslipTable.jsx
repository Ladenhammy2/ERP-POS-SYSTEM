import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter, EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Eye, Check, DollarSign, Printer, Ban, Undo2 } from 'lucide-react';

const statusColors = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
    approved: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    paid: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    cancelled: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
};

export default function PayslipTable({ table, onEdit, onDelete, onAdd, onView, onApprove, onMarkPaid, onCancelPayslip, onReturnToDraft, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [itemToCancel, setItemToCancel] = useState(null);
    const [cancelling, setCancelling] = useState(null);
    const [itemToReturn, setItemToReturn] = useState(null);
    const [returning, setReturning] = useState(null);
    const t = useT();
    const { toFixed } = useCurrencyFormatter();

    const requestDelete = (item) => setItemToDelete(item);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => setItemToDelete(null);

    const handleConfirmCancel = async () => {
        if (!itemToCancel) return;
        setCancelling(itemToCancel.id);
        await onCancelPayslip?.(itemToCancel);
        setCancelling(null);
        setItemToCancel(null);
    };

    const handleConfirmReturn = async () => {
        if (!itemToReturn) return;
        setReturning(itemToReturn.id);
        await onReturnToDraft?.(itemToReturn);
        setReturning(null);
        setItemToReturn(null);
    };

    const cancelMessage = (row) => {
        if (row.status === 'paid') return t('Cancelling a paid payslip voids the payment and accrual journals. Continue?');
        if (row.status === 'approved') return t('Cancelling an approved payslip voids the accrual journal. Continue?');
        return t('Cancel this draft payslip?');
    };

    const handlePrint = (row) => {
        window.open(`api/payslips/${row.id}/pdf`, '_blank');
    };

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Print'),
            icon: Printer,
            variant: 'info',
            show: (row) => permissions.includes('payslip.print') && ['approved', 'paid'].includes(row.status),
            onClick: (row) => handlePrint(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            show: (row) => permissions.includes('payslip.edit') && row.status === 'draft',
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Approve'),
            icon: Check,
            variant: 'info',
            show: (row) => permissions.includes('payslip.approve') && row.status === 'draft',
            onClick: (row) => onApprove?.(row),
        },
        {
            label: t('Mark Paid'),
            icon: DollarSign,
            variant: 'success',
            show: (row) => permissions.includes('payslip.pay') && row.status === 'approved',
            onClick: (row) => onMarkPaid?.(row),
        },
        {
            label: t('Return to Draft'),
            icon: Undo2,
            variant: 'info',
            show: (row) => permissions.includes('payslip.approve') && row.status === 'approved',
            onClick: (row) => setItemToReturn(row),
        },
        {
            label: t('Cancel'),
            icon: Ban,
            danger: true,
            show: (row) => permissions.includes('payslip.cancel') && row.status !== 'cancelled',
            onClick: (row) => setItemToCancel(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => permissions.includes('payslip.delete') && row.status !== 'paid',
            disabled: (row) => deleting === row.id,
            onClick: (row) => requestDelete(row),
        },
    ];

    const columns = [
        { key: 'payslip_number', label: t('Payslip #'), sortable: true, isTitle: true },
        {
            key: 'employee',
            label: t('Employee'),
            sortable: true,
            render: (row) => row.employee ? `${row.employee.first_name} ${row.employee.last_name}` : '-',
        },
        {
            key: 'payroll_period',
            label: t('Period'),
            sortable: false,
            render: (row) => row.payroll_period?.name || '-',
        },
        {
            key: 'gross_pay',
            label: t('Gross'),
            sortable: true,
            render: (row) => {
                const cur1 = row.currency_code;
                const cur2 = row.currency_code_2;
                const hasCur2 = !!cur2;
                return (
                    <div className="text-sm">
                        <div>{toFixed(row.gross_pay)} {cur1}</div>
                        {hasCur2 && (
                            <div className="text-xs text-gray-500 dark:text-slate-400">{toFixed(row.gross_pay_2)} {cur2}</div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'total_allowances',
            label: t('Allowances'),
            sortable: false,
            render: (row) => {
                const cur1 = row.currency_code;
                const cur2 = row.currency_code_2;
                const hasCur2 = !!cur2;
                return (
                    <div className="text-sm">
                        <div className="text-green-600 dark:text-green-400">{toFixed(row.total_allowances)} {cur1}</div>
                        {hasCur2 && (
                            <div className="text-xs text-gray-500 dark:text-slate-400">{toFixed(row.total_allowances_2)} {cur2}</div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'total_deductions',
            label: t('Deductions'),
            sortable: false,
            render: (row) => {
                const cur1 = row.currency_code;
                const cur2 = row.currency_code_2;
                const hasCur2 = !!cur2;
                return (
                    <div className="text-sm">
                        <div>{toFixed(row.total_deductions)} {cur1}</div>
                        {hasCur2 && (
                            <div className="text-xs text-gray-500 dark:text-slate-400">{toFixed(row.total_deductions_2)} {cur2}</div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'net_pay',
            label: t('Net Pay'),
            sortable: true,
            render: (row) => {
                const cur1 = row.currency_code;
                const cur2 = row.currency_code_2;
                const hasCur2 = !!cur2;
                return (
                    <div className="text-sm">
                        <div className="font-semibold text-indigo-600 dark:text-indigo-400">
                            {toFixed(row.net_pay)} {cur1}
                        </div>
                        {hasCur2 && (
                            <div className="text-xs font-medium text-indigo-500 dark:text-indigo-500">
                                {toFixed(row.net_pay_2)} {cur2}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${statusColors[row.status] || statusColors.draft}`}>
                    {t(row.status)}
                </span>
            ),
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    const filterConfig = [
        EMPLOYEE_FILTER,
        {
            key: 'status',
            label: t('Status'),
            options: [
                { value: 'draft', label: t('Draft') },
                { value: 'approved', label: t('Approved') },
                { value: 'paid', label: t('Paid') },
                { value: 'cancelled', label: t('Cancelled') },
            ],
        },
        {
            key: 'payroll_period_id',
            label: t('Payroll Period'),
            asyncOptions: {
                endpoint: 'api/payroll-periods/search',
                valueKey: 'id',
                labelKey: 'name',
                serverSearch: true,
                // Filters report on history too — inactive periods stay
                // selectable (the search endpoint defaults to active-only).
                params: { include_inactive: 1 },
                resolveEndpoint: (id) => `api/payroll-periods/${id}/lookup`,
            },
        },
        {
            key: 'currency_code',
            label: t('Currency'),
            options: ['USD', 'EUR', 'GBP', 'KES', 'UGX', 'TZS', 'ZMW'].map((c) => ({ value: c, label: c })),
        },
    ];

    return (
        <>
            <DataTable
                title={t('Payslips')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportable
                exportFilename="payslips"
                filters={filterConfig}
                actions={
                    permissions.includes('payslip.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Add Payslip')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.payslip_number })}
                    message={t('Are you sure you want to delete this payslip? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
            {!!itemToCancel && (
                <DeleteConfirmation
                    isOpen={!!itemToCancel}
                    title={t('Cancel {name}?', { name: itemToCancel.payslip_number })}
                    message={cancelMessage(itemToCancel)}
                    onConfirm={handleConfirmCancel}
                    onCancel={() => setItemToCancel(null)}
                    loading={cancelling === itemToCancel?.id}
                />
            )}
            {!!itemToReturn && (
                <DeleteConfirmation
                    isOpen={!!itemToReturn}
                    title={t('Return {name} to draft?', { name: itemToReturn.payslip_number })}
                    message={t('The accrual journal posted at approval is voided via a reversal entry and the payslip becomes editable again. Continue?')}
                    onConfirm={handleConfirmReturn}
                    onCancel={() => setItemToReturn(null)}
                    loading={returning === itemToReturn?.id}
                />
            )}
        </>
    );
}
