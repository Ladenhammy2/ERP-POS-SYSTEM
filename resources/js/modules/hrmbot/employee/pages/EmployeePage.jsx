import React from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import useServerTable from '../../../../components/shared/useServerTable';
import { useT } from '../../../../components/shared';
import EmployeeTable from '../components/EmployeeTable';

export default function EmployeePage({ onAdd, onEdit, permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/employees', { defaultSort: 'name', defaultDir: 'asc' });

    const handleAdd = () => {
        onAdd?.();
    };

    const handleEdit = (employee) => {
        onEdit?.(employee);
    };

    const handleDelete = async (employee) => {
        try {
            await axios.delete(`api/employees/${employee.id}`);
            toast.success(t('Employee deleted successfully'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete employee'));
        }
    };

    return (
        <div className="space-y-6">
            <EmployeeTable
                tableProps={table.tableProps}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />
        </div>
    );
}
