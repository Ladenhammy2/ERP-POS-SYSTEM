import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter, useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus } from 'lucide-react';

const STATUS_STYLES = {
    active: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    inactive: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    terminated: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
};
const STATUS_LABELS = { active: 'Active', inactive: 'Inactive', terminated: 'Terminated' };

export default function EmployeeTable({ tableProps, onEdit, onDelete, onAdd, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const { toFixed } = useCurrencyFormatter();
    const t = useT();


    const columns = [
        { label: t('Employee #'), key: 'employee_number' },
        { label: t('Name'), key: 'name' },
        { label: t('Email'), key: 'email' },
        { label: t('Department'), key: 'department' },
        { label: t('Job Title'), key: 'job_title' },
        { label: t('Status'), key: 'status', render: (row) => (
            <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ${STATUS_STYLES[row.status] || STATUS_STYLES.inactive}`}>
                {t(STATUS_LABELS[row.status] || row.status)}
            </span>
        ) },
        { label: t('Salary 1'), key: 'salary_1' },
        { label: t('Salary 2'), key: 'salary_2' },
        { label: t('Actions'), key: 'actions', sortable: false, render: (row) => (
            <DataTable.ActionMenu
                actions={[
                    permissions.includes('employee.edit') && { label: t('Edit'), icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                    permissions.includes('employee.delete') && { label: t('Delete'), icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                ]}
            />
        ) },
    ];

    const data = (tableProps?.data || []).map((emp) => ({
        ...emp,
        name: `${emp.first_name} ${emp.middle_name || ''} ${emp.last_name}`.replace(/\s+/g, ' ').trim(),
        department: emp.department?.name || '-',
        salary_1: emp.salary_1 ? `${toFixed(emp.salary_1)} ${emp.currency_1}` : '-',
        salary_2: emp.salary_2 ? `${toFixed(emp.salary_2)} ${emp.currency_2}` : '-',
    }));

    const requestDelete = (item) => {
        setItemToDelete(item);
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => {
        setItemToDelete(null);
    };

    return (
        <>
            <DataTable
                title={t('Employees')}
                columns={columns}
                {...tableProps}
                data={data}
                searchable
                exportable
                exportFilename="employees"
                filters={[
                    {
                        key: 'department_id',
                        label: t('Department'),
                        asyncOptions: {
                            endpoint: 'api/departments/search',
                            valueKey: 'id',
                            labelKey: 'name',
                            serverSearch: true,
                            resolveEndpoint: (id) => `api/departments/${id}/lookup`,
                        },
                    },
                    {
                        key: 'employment_type',
                        label: t('Type'),
                        options: [
                            { value: 'full_time', label: t('Full Time') },
                            { value: 'part_time', label: t('Part Time') },
                            { value: 'contract', label: t('Contract') },
                            { value: 'intern', label: t('Intern') },
                        ],
                    },
                    {
                        key: 'status',
                        label: t('Status'),
                        options: [
                            { value: 'active', label: t('Active') },
                            { value: 'inactive', label: t('Inactive') },
                            { value: 'terminated', label: t('Terminated') },
                        ],
                    },
                ]}
                actions={
                    permissions.includes('employee.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Add Employee')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: `${itemToDelete.first_name} ${itemToDelete.last_name}` })}
                    message={t('Are you sure you want to delete this employee? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
