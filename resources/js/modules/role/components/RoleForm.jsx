import React from 'react';
import axios from 'axios';
import { FormLabel, useT } from '../../../components/shared';

export default function RoleForm({ role, onSubmit, onCancel, loading, isSuperadmin = false }) {
    const t = useT();
    const [companies, setCompanies] = React.useState([]);
    const [form, setForm] = React.useState({
        name: '',
        code: '',
        description: '',
        status: 'active',
        company_id: '',
    });

    React.useEffect(() => {
        if (!isSuperadmin) return;
        axios.get('api/companies/search', { params: { limit: 100 } })
            .then((res) => setCompanies(res.data.data || []))
            .catch(() => {});
    }, [isSuperadmin]);

    React.useEffect(() => {
        if (role) {
            setForm({
                name: role.name || '',
                code: role.code || '',
                description: role.description || '',
                status: role.status || 'active',
                company_id: role.company_id ? String(role.company_id) : '',
            });
        } else {
            setForm({ name: '', code: '', description: '', status: 'active', company_id: '' });
        }
    }, [role]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const payload = {
            name: form.name,
            code: form.code,
            description: form.description,
            status: form.status,
        };
        // Tenant actors never send company_id — the server resolves the
        // owner (session company on create, immutable on update).
        if (isSuperadmin) {
            payload.company_id = form.company_id === '' ? null : Number(form.company_id);
        }
        onSubmit?.(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Name')}</FormLabel>
                <input
                    name="name"
                    type="text"
                    value={form.name}
                    onChange={handleChange}
                    required
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                />
            </div>

            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Code')}</FormLabel>
                <input
                    name="code"
                    type="text"
                    value={form.code}
                    onChange={handleChange}
                    required
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                />
            </div>

            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                <textarea
                    name="description"
                    value={form.description}
                    onChange={handleChange}
                    rows={3}
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                />
            </div>

            <div>
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Status')}</FormLabel>
                <select
                    name="status"
                    value={form.status}
                    onChange={handleChange}
                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                >
                    <option value="active">{t('Active')}</option>
                    <option value="inactive">{t('Inactive')}</option>
                </select>
            </div>

            {isSuperadmin && (
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Owner')}</FormLabel>
                    <select
                        name="company_id"
                        value={form.company_id}
                        onChange={handleChange}
                        className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    >
                        <option value="">{t('Platform (shared across tenants)')}</option>
                        {companies.map((c) => (
                            <option key={c.id} value={String(c.id)}>{c.name}</option>
                        ))}
                        {role?.company_id && !companies.some((c) => c.id === role.company_id) && (
                            <option value={String(role.company_id)}>
                                {role.company?.name || t('Company #{id}', { id: role.company_id })}
                            </option>
                        )}
                    </select>
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        {t('Company-owned roles belong to and are managed by that tenant; platform roles are shared and superadmin-managed.')}
                    </p>
                </div>
            )}

            <div className="flex justify-end gap-3 pt-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                >
                    {t('Cancel')}
                </button>
                <button
                    type="submit"
                    disabled={loading}
                    className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                >
                    {loading ? t('Saving...') : role ? t('Update Role') : t('Create Role')}
                </button>
            </div>
        </form>
    );
}
