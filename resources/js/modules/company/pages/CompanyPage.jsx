import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Button, DataTable, useLiveRefresh } from '../../../components/shared';
import { Plus, Pencil, Trash2, Building2, AlertTriangle } from 'lucide-react';

export default function CompanyPage({ onAdd, onEdit, user, permissions = [] }) {
    const [companies, setCompanies] = useState([]);
    const [loading, setLoading] = useState(true);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [confirmName, setConfirmName] = useState('');
    const [deleting, setDeleting] = useState(false);
    const toast = useToast();

    // Creating/deleting businesses is platform-owner territory —
    // `companies.create`/`companies.delete` are platform-reserved codes,
    // so the middleware 403s every non-superadmin unconditionally. The
    // affordance keys on the real rule, not on the Superadmin module.
    const canManage = user?.is_superadmin === true;
    // Editing needs `companies.edit` (a `companies.manage` holder gets it
    // via the namespace implication, superadmin via the bypass). A
    // `companies.view`-only holder reaches this page through the nav and
    // gets a read-only list.
    const canEdit = canManage
        || permissions.includes('companies.edit')
        || permissions.includes('companies.manage');

    const fetchCompanies = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/companies');
            setCompanies(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || 'Failed to load companies');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchCompanies(); }, [fetchCompanies]);
    useLiveRefresh(() => fetchCompanies({ silent: true }));

    const openDelete = (row) => {
        setItemToDelete(row);
        setConfirmName('');
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete || confirmName !== itemToDelete.name) return;
        setDeleting(true);
        try {
            await axios.delete(`api/companies/${itemToDelete.id}`);
            toast.success('Company deleted successfully');
            setItemToDelete(null);
            await fetchCompanies();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete company');
        } finally {
            setDeleting(false);
        }
    };

    const columns = [
        { key: 'name', label: 'Name' },
        { key: 'email', label: 'Email' },
        { key: 'phone', label: 'Phone' },
        { key: 'country', label: 'Country' },
        { key: 'is_active', label: 'Status', render: (row) => (
            <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'}`}>
                {row.is_active ? 'Active' : 'Suspended'}
            </span>
        )},
    ];

    const actions = [
        { icon: Pencil, label: 'Edit', onClick: (row) => onEdit?.(row), show: canEdit },
        ...(canManage ? [{
            icon: Trash2,
            label: (row) => (row.is_current ? 'Current company' : 'Delete'),
            onClick: (row) => openDelete(row),
            danger: true,
            // You can't raze the building you're standing in — the server
            // 422s the session company too.
            disabled: (row) => row.is_current,
        }] : []),
    ];

    const refs = itemToDelete?.references || {};
    const refEntries = [
        ['users', 'member user grants'],
        ['branches', 'branches'],
        ['employees', 'employees'],
        ['sales', 'sales'],
        ['purchases', 'purchase orders'],
        ['payslips', 'payslips'],
    ].filter(([key]) => refs[key] > 0);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Building2 className="w-5 h-5" />
                        Companies
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">Manage your tenant businesses.</p>
                </div>
                {canManage && (
                    <Button onClick={() => onAdd?.()} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        Add Company
                    </Button>
                )}
            </div>

            <DataTable columns={columns} data={companies} rowActions={actions} loading={loading} />

            {itemToDelete && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
                    <div className="bg-white dark:bg-slate-900 rounded-xl shadow-xl w-full max-w-md p-6 border border-gray-200 dark:border-slate-800">
                        <div className="flex items-start gap-4">
                            <div className="p-2 bg-red-100 dark:bg-red-900/30 rounded-full text-red-600 dark:text-red-400">
                                <AlertTriangle className="w-6 h-6" />
                            </div>
                            <div className="flex-1">
                                <h3 className="text-lg font-semibold text-gray-900 dark:text-white">Delete Company</h3>
                                <p className="text-sm text-gray-500 dark:text-slate-400 mt-2">
                                    Deleting <span className="font-semibold">"{itemToDelete.name}"</span> removes the
                                    <span className="font-semibold"> entire business</span> — every branch, employee,
                                    sale, purchase and record under it. This cannot be undone.
                                </p>
                                {refEntries.length > 0 && (
                                    <p className="text-xs text-red-600 dark:text-red-400 mt-2">
                                        This will permanently delete:{' '}
                                        {refEntries.map(([key, label]) => `${refs[key]} ${label}`).join(', ')}.
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="mt-4">
                            <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">
                                Type <span className="font-mono font-semibold">{itemToDelete.name}</span> to confirm
                            </label>
                            <input
                                type="text"
                                value={confirmName}
                                onChange={(e) => setConfirmName(e.target.value)}
                                className="w-full px-3 py-2 text-sm bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 border border-gray-300 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-red-500 focus:border-red-500 outline-none"
                                placeholder={itemToDelete.name}
                                autoFocus
                            />
                        </div>

                        <div className="flex justify-end gap-3 mt-6">
                            <button
                                type="button"
                                onClick={() => setItemToDelete(null)}
                                disabled={deleting}
                                className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 disabled:opacity-50 transition"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={handleConfirmDelete}
                                disabled={deleting || confirmName !== itemToDelete.name}
                                className="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition"
                            >
                                {deleting ? 'Deleting...' : 'Delete Company'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
