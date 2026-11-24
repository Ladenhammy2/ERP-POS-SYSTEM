import React, { useState } from 'react';
import DataTable from '../../components/shared/DataTable';
import DeleteConfirmation from '../../components/shared/DeleteConfirmation';
import Button from '../../components/shared/Button';
import { useCurrencyFormatter, useDateFormatter, useT } from '../../components/shared';
import { StatusBadge, PriorityBadge } from '../hrmbot/delivery/components/deliveryStatus';
import { Pencil, Trash2, Plus, Eye, Send, Ban, MapPin } from 'lucide-react';

export default function MyDeliveryTable({ deliveries, onNew, onEdit, onView, onDelete, onSubmitApproval, onCancel, loading }) {
    const t = useT();
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const { formatCurrency } = useCurrencyFormatter();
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
            variant: 'warning',
            show: ['draft', 'rejected'].includes(row.status),
            onClick: () => onSubmitApproval?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: ['draft', 'rejected'].includes(row.status),
            onClick: () => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            variant: 'danger',
            show: ['draft', 'rejected', 'cancelled'].includes(row.status),
            disabled: deleting === row.id,
            onClick: () => requestDelete(row),
        },
        {
            label: t('Cancel'),
            icon: Ban,
            variant: 'danger',
            show: !['delivered', 'completed', 'cancelled'].includes(row.status) && !['draft', 'rejected'].includes(row.status),
            onClick: () => onCancel?.(row),
        },
    ];

    const columns = [
        {
            key: 'delivery_number',
            label: t('Delivery #'),
            sortable: true,
            render: (row) => (
                <div className="font-mono text-xs text-gray-700 dark:text-slate-300">{row.delivery_number}</div>
            ),
        },
        {
            key: 'title',
            label: t('Title'),
            sortable: true,
            render: (row) => row.title || <span className="text-gray-400">—</span>,
        },
        {
            key: 'route',
            label: t('Route'),
            sortable: false,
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
                title={t('My Deliveries')}
                columns={columns}
                data={deliveries}
                loading={loading}
                exportFilename="my-deliveries"
                actions={
                    <Button onClick={onNew} icon={Plus} variant="primary">{t('New Delivery Request')}</Button>
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete delivery?')}
                    message={t('Are you sure you want to delete delivery {number}?', { number: itemToDelete.delivery_number })}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
