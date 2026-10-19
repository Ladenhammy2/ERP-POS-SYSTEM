import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, AsyncSelect, useServerTable } from '../../../components/shared';
import { useCurrencyFormatter, useCompanySettings } from '../../../components/shared';
import { Plus, Pencil, Trash2, Eye, PackageOpen, Package, Boxes, Wrench, PackageCheck, History, Barcode } from 'lucide-react';
import { useEnabledModules } from '../../../navigation/enabledModules';
import { navigateTo } from '../../../navigation/navigate';

const productTypeMeta = {
    physical: { label: 'Physical', icon: Package, cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    service: { label: 'Service', icon: Wrench, cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    assembly: { label: 'Assembly', icon: Boxes, cls: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' },
    digital: { label: 'Digital', icon: PackageCheck, cls: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400' },
};

export default function AllProductsPage({ onAdd, onEdit, onView, onOpeningStock, onStockMovement, permissions = [] }) {
    const [itemToDelete, setItemToDelete] = useState(null);
    const [selectedLocationId, setSelectedLocationId] = useState('');
    const toast = useToast();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';


    const canViewProducts = permissions.includes('products.view');
    const canCreateProducts = permissions.includes('products.create');
    const canEditProducts = permissions.includes('products.edit');
    const canDeleteProducts = permissions.includes('products.delete');
    const canViewOpeningStock = permissions.includes('products.opening_stock');
    const canViewStockMovement = permissions.includes('products.stock_movement');

    // Labels module integration — the action only exists while the module
    // is enabled; removing Modules/Labels hides it again with no edits here.
    const enabledModules = useEnabledModules();
    const labelsEnabled = enabledModules?.includes('Labels') ?? false;
    const canPrintLabels = labelsEnabled && (permissions.includes('label.view'));

    const baseParams = useMemo(() => (
        selectedLocationId === '' ? {} : { branch_id: selectedLocationId }
    ), [selectedLocationId]);

    const table = useServerTable('api/products', {
        baseParams,
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/products/${itemToDelete.id}`);
            toast.success('Product deleted successfully');
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete product');
            setItemToDelete(null);
        }
    };

    const columns = [
        {
            key: 'name',
            label: 'Product',
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    {row.image ? (
                        <img src={row.image} alt={row.name} className="w-9 h-9 rounded-lg object-cover border border-slate-200 dark:border-slate-700" />
                    ) : (
                        <div className="w-9 h-9 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Package className="w-4 h-4 text-slate-400" />
                        </div>
                    )}
                    <div>
                        <div className="font-medium text-slate-800 dark:text-slate-200">{row.name}</div>
                        <div className="text-xs text-slate-400">{row.sku}</div>
                    </div>
                </div>
            ),
        },
        {
            key: 'type',
            label: 'Type',
            sortable: true,
            render: (row) => {
                const meta = productTypeMeta[row.type] || productTypeMeta.physical;
                const Icon = meta.icon;
                return (
                    <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        <Icon className="w-3 h-3" />
                        {meta.label}
                    </span>
                );
            },
        },
        {
            key: 'category',
            label: 'Category',
            sortable: true,
            render: (row) => row.category?.name || <span className="text-slate-400">—</span>,
        },
        {
            key: 'brand',
            label: 'Brand',
            sortable: true,
            render: (row) => row.brand?.name || <span className="text-slate-400">—</span>,
        },
        {
            key: 'cost_price',
            label: 'Cost',
            sortable: true,
            className: 'text-right whitespace-nowrap',
            render: (row) => row.cost_price ? formatCurrency(row.cost_price, currencyCode) : <span className="text-slate-400">—</span>,
        },
        {
            key: 'selling_price',
            label: 'Retail Price',
            sortable: true,
            className: 'text-right whitespace-nowrap',
            render: (row) => row.selling_price ? formatCurrency(row.selling_price, currencyCode) : <span className="text-slate-400">—</span>,
        },
        {
            key: 'wholesale_price',
            label: 'Wholesale',
            sortable: true,
            className: 'text-right whitespace-nowrap',
            render: (row) => row.wholesale_price ? formatCurrency(row.wholesale_price, currencyCode) : <span className="text-slate-400">—</span>,
        },
        {
            key: 'track_stock',
            label: `Stock${selectedLocationId !== '' ? ' (Filtered)' : ' (All Locations)'}`,
            sortable: false,
            render: (row) => row.track_stock ? (
                <span className="text-xs text-slate-600 dark:text-slate-400">
                    {row.master_product_stock ? formatAmount(row.master_product_stock.quantity) : '0'}
                </span>
            ) : (
                <span className="text-xs text-slate-400">Not tracked</span>
            ),
        },
        {
            key: 'stock_branch_names',
            label: 'Branches',
            sortable: false,
            hideOnMobile: true,
            exportValue: (row) => row.stock_branch_names || '',
            render: (row) => row.track_stock ? (
                row.stock_branch_names
                    ? <span className="text-xs text-slate-600 dark:text-slate-400">{row.stock_branch_names}</span>
                    : <span className="text-xs text-slate-400">No stock</span>
            ) : (
                <span className="text-xs text-slate-400">Not tracked</span>
            ),
        },
        {
            key: 'is_active',
            label: 'Status',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-500'}`}>
                    {row.is_active ? 'Active' : 'Inactive'}
                </span>
            ),
        },
    ];

    const rowActions = useMemo(() => {
        const actions = [];
        if (canViewProducts) {
            actions.push({ icon: Eye, label: 'View', onClick: (row) => onView?.(row) });
        }
        if (canViewOpeningStock) {
            actions.push({ icon: PackageOpen, label: 'Opening Stock', onClick: (row) => onOpeningStock?.(row) });
        }
        if (canViewStockMovement) {
            actions.push({ icon: History, label: 'Stock Movement', onClick: (row) => onStockMovement?.(row) });
        }
        if (canPrintLabels) {
            actions.push({
                icon: Barcode, label: 'Print Labels',
                onClick: (row) => {
                    sessionStorage.setItem('labels:queue', JSON.stringify({ product_ids: [row.id] }));
                    navigateTo('pos.labels');
                },
            });
        }
        if (canEditProducts) {
            actions.push({ icon: Pencil, label: 'Edit', onClick: (row) => onEdit?.(row) });
        }
        if (canDeleteProducts) {
            actions.push({ icon: Trash2, label: 'Delete', danger: true, onClick: (row) => setItemToDelete(row) });
        }
        return actions;
    }, [canViewProducts, canViewOpeningStock, canViewStockMovement, canEditProducts, canDeleteProducts, canPrintLabels, onView, onOpeningStock, onStockMovement, onEdit]);

    const dataTableActions = useMemo(() => (
        <AsyncSelect
            endpoint="api/branches/search"
            resolveEndpoint={(id) => `api/branches/${id}`}
            valueKey="id"
            itemLabel={(b) => b.name || `#${b.id}`}
            itemSublabel={(b) => b.code || null}
            placeholder="All Locations"
            value={selectedLocationId}
            onChange={(val) => setSelectedLocationId(val || '')}
            className="min-w-[180px]"
        />
    ), [selectedLocationId]);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">All Products</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">View and manage all products in your inventory.</p>
                </div>
                {canCreateProducts && (
                    <Button onClick={onAdd} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        Add Product
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder="Search products by name, SKU, barcode, category, brand, or supplier..."
                exportFilename="all-products"
                permissions={permissions}
                actions={dataTableActions}
                filters={[
                    {
                        key: 'type',
                        label: 'Type',
                        options: [
                            { value: 'physical', label: 'Physical' },
                            { value: 'service', label: 'Service' },
                            { value: 'assembly', label: 'Assembly' },
                            { value: 'digital', label: 'Digital' },
                        ],
                    },
                    {
                        key: 'is_active',
                        label: 'Status',
                        options: [
                            { value: '1', label: 'Active' },
                            { value: '0', label: 'Inactive' },
                        ],
                        accessor: (row) => String(row.is_active ? 1 : 0),
                    },
                ]}
            />

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onCancel={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title="Delete Product"
                message={`Are you sure you want to delete "${itemToDelete?.name}"? This action cannot be undone.`}
                confirmText="Delete"
            />
        </div>
    );
}
