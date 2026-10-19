import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Building2, Pencil, Plus, Trash2, Truck, Upload, User } from 'lucide-react';
import ImportSupplierPage from './ImportSupplierPage';
import { useToast, DeleteConfirmation, Button, DataTable, useCurrencyFormatter, useCompanySettings, BRANCH_FILTER, useServerTable } from '../../../components/shared';

const TABS = [
    { key: 'all', label: 'All Suppliers', icon: Truck, permission: 'suppliers.view' },
    { key: 'import', label: 'Import Suppliers', icon: Upload, permission: 'suppliers.import' },
];

export default function SupplierPage({ initialTab = 'all', onAdd, onEdit, permissions = [] }) {
    const [activeTab, setActiveTab] = useState(initialTab);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const canCreate = permissions.includes('suppliers.create');
    const canEdit = permissions.includes('suppliers.edit');
    const canDelete = permissions.includes('suppliers.delete');

    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);
    const tabs = useMemo(() => visibleTabs, [visibleTabs]);

    const table = useServerTable('api/suppliers', {
        defaultSort: 'name',
        defaultDir: 'asc',
        exportFilename: 'suppliers',
    });

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/suppliers/${itemToDelete.id}`);
            toast.success('Supplier deleted successfully');
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete supplier');
        }
    };

    const columns = [
        {
            key: 'name',
            label: 'Supplier Name',
            render: (row) => (
                <div className="flex items-center gap-3">
                    <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                        {row.type === 'business' ? <Building2 className="w-4 h-4 text-slate-500" /> : <User className="w-4 h-4 text-slate-500" />}
                    </div>
                    <div>
                        <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                        {row.code && <span className="ml-2 text-xs text-slate-400 dark:text-slate-500">#{row.code}</span>}
                        {row.contact_person && <span className="block text-xs text-slate-400 dark:text-slate-500">{row.contact_person}</span>}
                    </div>
                </div>
            ),
        },
        {
            key: 'type',
            label: 'Type',
            render: (row) => (
                <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${row.type === 'business' ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400'}`}>
                    {row.type === 'business' ? 'Business' : 'Individual'}
                </span>
            ),
        },
        { key: 'phone', label: 'Phone', render: (row) => row.phone || '—' },
        { key: 'email', label: 'Email', render: (row) => row.email || '—' },
        { key: 'city', label: 'City', render: (row) => row.city || '—' },
        {
            key: 'lead_time_days',
            label: 'Lead Time',
            render: (row) => row.lead_time_days ? `${row.lead_time_days} days` : '—',
        },
        {
            key: 'opening_balance',
            label: 'Balance',
            render: (row) => (
                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">
                    {formatCurrency(row.opening_balance, currencyCode)}
                </span>
            ),
        },
        {
            key: 'is_active',
            label: 'Status',
            render: (row) => (
                <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'}`}>
                    {row.is_active ? 'Active' : 'Inactive'}
                </span>
            ),
        },
    ];

    const actions = [
        { icon: Pencil, label: 'Edit', show: () => canEdit, onClick: (row) => onEdit?.(row) },
        { icon: Trash2, label: 'Delete', show: () => canDelete, onClick: (row) => setItemToDelete(row), danger: true },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Truck className="w-5 h-5" />
                        Suppliers
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        Manage your supplier database and track payable balances.
                    </p>
                </div>
                {activeTab === 'all' && canCreate && (
                    <Button onClick={() => onAdd?.()} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        Add Supplier
                    </Button>
                )}
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {tabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {tab.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'all' && (
                <>
                    <DataTable
                        {...table.tableProps}
                        columns={columns}
                        rowActions={actions}
                        searchPlaceholder="Search by name, code, contact..."
                        permissions={permissions}
                        filters={[
                            BRANCH_FILTER,
                            {
                                key: 'type',
                                label: 'Type',
                                options: [
                                    { value: 'individual', label: 'Individual' },
                                    { value: 'business', label: 'Business' },
                                ],
                            },
                            {
                                key: 'is_active',
                                label: 'Status',
                                options: [
                                    { value: '1', label: 'Active' },
                                    { value: '0', label: 'Inactive' },
                                ],
                            },
                        ]}
                    />

                    <DeleteConfirmation
                        isOpen={!!itemToDelete}
                        title="Delete Supplier"
                        message={`Are you sure you want to delete "${itemToDelete?.name}"? This action cannot be undone.`}
                        onConfirm={handleConfirmDelete}
                        onCancel={() => setItemToDelete(null)}
                    />
                </>
            )}

            {activeTab === 'import' && <ImportSupplierPage />}
        </div>
    );
}
