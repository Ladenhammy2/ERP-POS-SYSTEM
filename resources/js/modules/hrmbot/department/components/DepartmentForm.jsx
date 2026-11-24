import React from 'react';
import axios from 'axios';
import { FormLabel, AsyncSelect, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function DepartmentForm({ department, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = React.useState({
        name: '',
        code: '',
        description: '',
        head_of_department_id: '',
        branch_id: '',
        status: 'active',
    });

    const [branches, setBranches] = React.useState([]);

    React.useEffect(() => {
        if (department) {
            setForm({
                name: department.name || '',
                code: department.code || '',
                description: department.description || '',
                head_of_department_id: department.head_of_department_id || '',
                branch_id: department.branch_id || '',
                status: department.status || 'active',
            });
        } else {
            setForm({ name: '', code: '', description: '', head_of_department_id: '', branch_id: '', status: 'active' });
        }
    }, [department]);

    React.useEffect(() => {
        axios.get('api/branches/search')
            .then((res) => {
                const list = res.data.data || [];
                setBranches(list);
                if (list.length) {
                    setForm((prev) => prev.branch_id ? prev : {
                        ...prev,
                        branch_id: res.data.current_id
                            ? String(res.data.current_id)
                            : (list.length === 1 ? String(list[0].id) : ''),
                    });
                }
            })
            .catch(() => {});
    }, []);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.(form);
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
                <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Head of Department')}</FormLabel>
                <AsyncSelect
                    value={form.head_of_department_id}
                    onChange={(val) => setForm((prev) => ({ ...prev, head_of_department_id: val }))}
                    endpoint="api/employees/search"
                    resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                    valueKey="id"
                    itemLabel={(e) => e.name || `#${e.id}`}
                    itemSublabel={(e) => e.employee_number || null}
                    placeholder={t('Select an employee')}
                />
            </div>

            {branches.length > 0 && (
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Branch')}</FormLabel>
                    <AsyncSelect
                        value={form.branch_id}
                        onChange={(val) => setForm((prev) => ({ ...prev, branch_id: val }))}
                        endpoint="api/branches/search"
                        resolveEndpoint={(id) => `api/branches/${id}`}
                        valueKey="id"
                        itemLabel={(b) => b.name || `#${b.id}`}
                        itemSublabel={(b) => b.code || null}
                        placeholder={t('Select branch')}
                    />
                </div>
            )}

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
                    {loading ? t('Saving...') : department ? t('Update Department') : t('Create Department')}
                </button>
            </div>
        </form>
    );
}
