import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter, useDateFormatter, EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { StatusBadge, PriorityBadge } from './deliveryStatus';
import { Pencil, Trash2, Plus, Check, X, Eye, Truck, PackageCheck, MapPin, Ban, Send } from 'lucide-react';

export default function DeliveryTable({ table, onEdit, onDelete, onAdd, onView, onSubmit, onApprove, onReject, onDispatch, onMarkDelivered, onComplete, onCancel, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const { formatCurrency } = useCurrencyFormatter();
    const t = useT();
    const { formatDate } = useDateFormatter();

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
            label: t('View'),
            icon: Eye,
            onClick: () => onView?.(row),
        },
        {
            label: t('Submit for Approval'),
            icon: Send,
            variant: 'indigo',
            show: ['draft', 'rejected'].includes(row.status) && permissions.includes('delivery.edit'),
            onClick: () => onSubmit?.(row),
        },
        {
            label: t('Approve'),
            icon: Check,
            variant: 'success',
            show: row.status === 'pending_approval' && permissions.includes('delivery.approve'),
            onClick: () => onApprove?.(row),
        },
        {
            label: t('Reject'),
            icon: X,
            variant: 'danger',
            show: row.status === 'pending_approval' && permissions.includes('delivery.approve'),
            onClick: () => onReject?.(row),
        },
        {
            label: t('Dispatch'),
            icon: Truck,
            variant: 'purple',
            show: row.status === 'approved' && permissions.includes('delivery.fulfill'),
            onClick: () => onDispatch?.(row),
        },
        {
            label: t('Mark Delivered'),
            icon: PackageCheck,
            variant: 'indigo',
            show: row.status === 'out_for_delivery' && permissions.includes('delivery.fulfill'),
            onClick: () => onMarkDelivered?.(row),
        },
        {
            label: t('Complete'),
            icon: Check,
            variant: 'success',
            show: row.status === 'delivered' && permissions.includes('delivery.fulfill'),
            onClick: () => onComplete?.(row),
        },
        {
            label: t('Cancel'),
            icon: Ban,
            variant: 'danger',
            show: !['delivered', 'completed', 'cancelled'].includes(row.status) && permissions.includes('delivery.cancel'),
            onClick: () => onCancel?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: ['draft', 'rejected'].includes(row.status) && permissions.includes('delivery.edit'),
            onClick: () => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            variant: 'danger',
            show: ['draft', 'rejected', 'cancelled'].includes(row.status) && permissions.includes('delivery.delete'),
            disabled: deleting === row.id,
            onClick: () => requestDelete(row),
        },
    ];

    const columns = [
        {
            key: 'delivery_number',
            label: t('Delivery #'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <div className="font-mono text-xs text-gray-700 dark:text-slate-300">{row.delivery_number}</div>
            ),
        },
        {
            key: 'employee',
            label: t('Employee'),
            sortable: true,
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
            key: 'title',
            label: t('Title'),
            sortable: true,
            render: (row) => row.title || <span className="text-gray-400">—</span>,
        },
        {
            key: 'delivery_contact_name',
            label: t('Customer'),
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-800 dark:text-slate-200">
                        {row.delivery_contact_name || <span className="text-gray-400">—</span>}
                    </div>
                    {row.delivery_contact_phone && (
                        <div className="text-xs text-gray-500 dark:text-slate-400">
                            {row.delivery_contact_phone}
                        </div>
                    )}
                </div>
            ),
            exportValue: (row) => row.delivery_contact_name || '',
        },
        {
            key: 'route',
            label: t('Route'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => (
                <div className="text-xs text-gray-600 dark:text-slate-400 max-w-xs">
                    <div className="flex items-center gap-1">
                        <MapPin className="w-3 h-3 text-gray-400" />
                        <span className="truncate">{row.pickup_location}</span>
                    </div>
                    <div className="text-gray-300 dark:text-slate-600">↓</div>
                    <div className="flex items-center gap-1">
                        <MapPin className="w-3 h-3 text-indigo-400" />
                        <span className="truncate">{row.delivery_location}</span>
                    </div>
                </div>
            ),
        },
        {
            key: 'priority',
            label: t('Priority'),
            sortable: true,
            render: (row) => <PriorityBadge value={row.priority} />,
        },
        {
            key: 'cost',
            label: t('Cost'),
            sortable: true,
            render: (row) => row.cost ? formatCurrency(row.cost, row.cost_currency) : <span className="text-gray-400">—</span>,
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'requested_date',
            label: t('Requested'),
            sortable: true,
            render: (row) => formatDate(row.requested_date) || <span className="text-gray-400">—</span>,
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
                title={t('Deliveries')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportable
                exportFilename="deliveries"
                filters={[EMPLOYEE_FILTER]}
                actions={
                    permissions.includes('delivery.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">{t('New Delivery')}</Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete delivery?')}
                    message={t('Are you sure you want to delete delivery {num}?', { num: itemToDelete.delivery_number })}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
