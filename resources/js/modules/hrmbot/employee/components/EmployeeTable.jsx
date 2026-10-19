import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter } from '../../../../components/shared';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function EmployeeTable({ tableProps, onEdit, onDelete, onAdd, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const { toFixed } = useCurrencyFormatter();


    const columns = [
        { label: 'Employee #', key: 'employee_number' },
        { label: 'Name', key: 'name' },
        { label: 'Email', key: 'email' },
        { label: 'Department', key: 'department' },
        { label: 'Job Title', key: 'job_title' },
        { label: 'Status', key: 'status' },
        { label: 'Salary 1', key: 'salary_1' },
        { label: 'Salary 2', key: 'salary_2' },
        { label: 'Actions', key: 'actions', sortable: false, render: (row) => (
            <DataTable.ActionMenu
                actions={[
                    permissions.includes('employee.edit') && { label: 'Edit', icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                    permissions.includes('employee.delete') && { label: 'Delete', icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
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
                title="Employees"
                columns={columns}
                {...tableProps}
                data={data}
                searchable
                exportable
                exportFilename="employees"
                filters={[
                    {
                        key: 'department_id',
                        label: 'Department',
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
                        label: 'Type',
                        options: [
                            { value: 'full_time', label: 'Full Time' },
                            { value: 'part_time', label: 'Part Time' },
                            { value: 'contract', label: 'Contract' },
                            { value: 'intern', label: 'Intern' },
                        ],
                    },
                    {
                        key: 'status',
                        label: 'Status',
                        options: [
                            { value: 'active', label: 'Active' },
                            { value: 'inactive', label: 'Inactive' },
                        ],
                    },
                ]}
                actions={
                    permissions.includes('employee.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            Add Employee
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.first_name} ${itemToDelete.last_name}?`}
                    message="Are you sure you want to delete this employee? This action cannot be undone."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
