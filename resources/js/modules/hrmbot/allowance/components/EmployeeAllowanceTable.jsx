import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter, BRANCH_FILTER, EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function EmployeeAllowanceTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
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

    const rowActions = (row) => [
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: permissions.includes('allowance.assign'),
            onClick: () => onEdit?.(row),
        },
        {
            label: t('Remove'),
            icon: Trash2,
            variant: 'danger',
            show: permissions.includes('allowance.assign'),
            disabled: deleting === row.id,
            onClick: () => requestDelete(row),
        },
    ];

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-800 dark:text-slate-200">
                        {row.employee ? `${row.employee.first_name} ${row.employee.last_name}` : '-'}
                    </div>
                    <div className="text-xs text-gray-500 dark:text-slate-400">
                        {row.employee?.employee_number}
                    </div>
                </div>
            ),
        },
        {
            key: 'allowance',
            label: t('Allowance'),
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-800 dark:text-slate-200">
                        {row.allowance?.name ?? '-'}
                    </div>
                    <div className="text-xs text-gray-500 dark:text-slate-400">
                        {row.allowance?.code}
                    </div>
                </div>
            ),
        },
        {
            key: 'amount',
            label: t('Amount'),
            sortable: true,
            render: (row) => {
                const amount = row.amount ?? row.allowance?.amount;
                const currency = row.currency_code || row.allowance?.currency_code;
                return (
                    <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                        {amount ? `${toFixed(amount)} ${currency || ''}` : '-'}
                    </span>
                );
            },
        },
        {
            key: 'start_date',
            label: t('Start Date'),
            sortable: true,
            render: (row) => row.start_date || '-',
        },
        {
            key: 'end_date',
            label: t('End Date'),
            sortable: true,
            render: (row) => row.end_date || '-',
        },
        {
            key: 'notes',
            label: t('Notes'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => (
                <span className="text-sm text-gray-500 dark:text-slate-400 truncate">
                    {row.notes || '-'}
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

    return (
        <>
            <DataTable
                title={t('Employee Assignments')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportFilename="employee-allowances"
                filters={[
                    BRANCH_FILTER,
                    EMPLOYEE_FILTER,
                    {
                        key: 'allowance_id',
                        label: t('Allowance'),
                        asyncOptions: {
                            endpoint: 'api/allowances/search',
                            valueKey: 'id',
                            labelKey: 'name',
                            subLabelKey: 'code',
                            serverSearch: true,
                            resolveEndpoint: (id) => `api/allowances/${id}`,
                        },
                    },
                ]}
                actions={
                    permissions.includes('allowance.assign') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Assign Allowance')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Remove {name}?', { name: itemToDelete.employee ? itemToDelete.employee.first_name + ' ' + itemToDelete.employee.last_name : t('assignment') })}
                    message="Are you sure you want to remove this allowance assignment?"
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
