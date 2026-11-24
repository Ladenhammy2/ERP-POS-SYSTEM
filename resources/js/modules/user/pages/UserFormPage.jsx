import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, Building2, Check, ChevronDown, ChevronRight, GitBranch, ShieldCheck, UserCog, UserPlus } from 'lucide-react';
import {
    AsyncSelect, Button, FormLabel, FormSection, useToast, useT,
} from '../../../components/shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none text-sm';

export default function UserFormPage({ user = null, onBack, onSaved }) {
    const toast = useToast();
    const t = useT();
    const [saving, setSaving] = useState(false);
    const [companies, setCompanies] = useState([]);
    const [branches, setBranches] = useState([]);
    const [collapsed, setCollapsed] = useState({});

    const [roleCode, setRoleCode] = useState('');

    const [form, setForm] = useState({
        name: '',
        email: '',
        password: '',
        phone: '',
        role: '',
        role_expires_at: '',
        status: 'active',
        department_id: '',
        company_ids: [],
        branch_ids: [],
        employee_id: '',
    });

    useEffect(() => {
        if (user) {
            // users.role stores the role CODE; the select is id-keyed, so the
            // eager-loaded role_model provides the id to pre-fill it with.
            setRoleCode(user.role || '');
            setForm({
                name: user.name || '',
                email: user.email || '',
                password: '',
                phone: user.phone || '',
                role: user.role_model?.id ? String(user.role_model.id) : '',
                role_expires_at: user.role_expires_at ? String(user.role_expires_at).slice(0, 16) : '',
                status: user.status || 'active',
                department_id: user.department_id ? String(user.department_id) : '',
                company_ids: (user.companies || []).map((c) => String(c.id)),
                branch_ids: (user.branches || []).map((b) => String(b.id)),
                employee_id: user.employee_id ? String(user.employee_id) : '',
            });
        }
    }, [user]);

    useEffect(() => {
        // Open picker endpoints — the admin list endpoints (api/companies,
        // api/branches) need companies.view/branches.view, which user
        // managers typically don't hold. Both return only what the actor
        // can access, which is also all assertIdsAssignable allows.
        axios.get('api/companies/search', { params: { limit: 100 } })
            .then((res) => setCompanies(res.data.data || []))
            .catch(() => toast.error(t('Failed to load companies')));
        axios.get('api/branches/accessible', { params: { company_id: 'all' } })
            .then((res) => setBranches(res.data.data || []))
            .catch(() => toast.error(t('Failed to load branches')));
    }, []);

    // Company → branches tree. Branches whose company isn't in the loaded
    // companies list (e.g. the actor only has branch-level access to it)
    // are grouped under a synthetic node built from the eager-loaded company.
    const tree = useMemo(() => {
        const byCompany = new Map();
        branches.forEach((b) => {
            const key = String(b.company_id);
            if (!byCompany.has(key)) byCompany.set(key, []);
            byCompany.get(key).push(b);
        });

        const nodes = companies.map((c) => ({
            id: String(c.id),
            name: c.name,
            isCompany: true,
            branches: byCompany.get(String(c.id)) || [],
        }));

        const known = new Set(companies.map((c) => String(c.id)));
        byCompany.forEach((list, companyId) => {
            if (!known.has(companyId) && list.length > 0) {
                nodes.push({
                    id: companyId,
                    name: list[0].company?.name || `Company #${companyId}`,
                    isCompany: false,
                    branches: list,
                });
            }
        });

        return nodes;
    }, [companies, branches]);

    const toggleInList = (key, id) => {
        setForm((prev) => {
            const ids = prev[key].map(String);
            const next = ids.includes(String(id))
                ? ids.filter((x) => x !== String(id))
                : [...ids, String(id)];
            return { ...prev, [key]: next };
        });
    };

    const toggleCollapsed = (id) => {
        setCollapsed((prev) => ({ ...prev, [id]: !prev[id] }));
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        const payload = { ...form };
        if (!payload.password) delete payload.password;
        // Blank role on a pending-grant user = keep the queue as-is.
        if (!payload.role) delete payload.role;
        if (!payload.role_expires_at) payload.role_expires_at = null;
        payload.company_ids = payload.company_ids.map(Number);
        payload.branch_ids = payload.branch_ids.map(Number);
        if (payload.employee_id) payload.employee_id = Number(payload.employee_id);

        setSaving(true);
        try {
            // Elevated role grants may land in maker-checker approval — the
            // server message explains which happened.
            const res = user
                ? await axios.put(`api/users/${user.id}`, payload)
                : await axios.post('api/users', payload);
            toast.success(res.data?.message || t('User saved successfully'));
            onSaved?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save user'));
        } finally {
            setSaving(false);
        }
    };

    const checkboxCls = (selected, tone) => `w-4 h-4 flex items-center justify-center rounded border flex-shrink-0 ${
        selected
            ? tone === 'indigo'
                ? 'bg-indigo-600 border-indigo-600 text-white'
                : 'bg-teal-600 border-teal-600 text-white'
            : 'border-gray-400 dark:border-slate-500'
    }`;

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            <div className="flex items-center justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1 flex items-center gap-2">
                        {user ? <UserCog className="w-6 h-6 text-indigo-500" /> : <UserPlus className="w-6 h-6 text-indigo-500" />}
                        {user ? t('Edit User — {name}', { name: user.name }) : t('New User')}
                    </h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        {user ? t('Update account details and company/branch access') : t('Create an account and assign company & branch access')}
                    </p>
                </div>
                <Button type="button" variant="secondary" icon={ArrowLeft} onClick={onBack}>{t('Back')}</Button>
            </div>

            <FormSection title={t('Account Details')} icon={UserPlus} columns={2}>
                <div>
                    <FormLabel required>{t('Name')}</FormLabel>
                    <input name="name" type="text" value={form.name} onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))} required className={`${inputCls} mt-1`} />
                </div>
                <div>
                    <FormLabel required>{t('Email')}</FormLabel>
                    <input name="email" type="email" value={form.email} onChange={(e) => setForm((p) => ({ ...p, email: e.target.value }))} required className={`${inputCls} mt-1`} />
                </div>
                <div>
                    <FormLabel required={!user}>{t('Password')} {user && <span className="text-xs font-normal text-slate-400">{t('(leave blank to keep unchanged)')}</span>}</FormLabel>
                    <input name="password" type="password" value={form.password} onChange={(e) => setForm((p) => ({ ...p, password: e.target.value }))} required={!user} minLength={6} className={`${inputCls} mt-1`} autoComplete="new-password" />
                </div>
                <div>
                    <FormLabel>{t('Phone')}</FormLabel>
                    <input name="phone" type="text" value={form.phone} onChange={(e) => setForm((p) => ({ ...p, phone: e.target.value }))} className={`${inputCls} mt-1`} />
                </div>
            </FormSection>

            <FormSection title={t('Role & Status')} icon={ShieldCheck} columns={3}>
                <div>
                    <FormLabel>{t('Role')}</FormLabel>
                    <div className="mt-1">
                        <AsyncSelect
                            endpoint="api/roles/search"
                            resolveEndpoint={(id) => `api/roles/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(r) => r.name || `#${r.id}`}
                            itemSublabel={(r) => r.description || r.code || null}
                            placeholder={t('Select role')}
                            value={form.role}
                            onChange={(val, item) => {
                                setForm((prev) => ({ ...prev, role: val }));
                                setRoleCode(item?.code || '');
                            }}
                        />
                    </div>
                </div>
                <div>
                    <FormLabel>{t('Role expires at')}</FormLabel>
                    <input
                        name="role_expires_at"
                        type="datetime-local"
                        value={form.role_expires_at}
                        onChange={(e) => setForm((p) => ({ ...p, role_expires_at: e.target.value }))}
                        className={`${inputCls} mt-1`}
                    />
                    <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">{t('Optional — the role stops granting access after this time.')}</p>
                </div>
                <div>
                    <FormLabel>{t('Status')}</FormLabel>
                    <select name="status" value={form.status} onChange={(e) => setForm((p) => ({ ...p, status: e.target.value }))} className={`${inputCls} mt-1`}>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Inactive')}</option>
                    </select>
                </div>
                <div>
                    <FormLabel>{t('Department')}</FormLabel>
                    <div className="mt-1">
                        <AsyncSelect
                            value={form.department_id}
                            onChange={(val) => setForm((prev) => ({ ...prev, department_id: val }))}
                            endpoint="api/departments/search"
                            resolveEndpoint={(id) => `api/departments/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(d) => d.name || `#${d.id}`}
                            itemSublabel={(d) => d.code || null}
                            icon={Building2}
                            placeholder={t('No department')}
                        />
                    </div>
                </div>
            </FormSection>

            <FormSection title={t('Company & Branch Access')} icon={GitBranch} columns={1}>
                <p className="text-xs text-gray-500 dark:text-slate-400 -mt-1">
                    {t('Check a company to grant access to all its branches ("access all locations"), or leave the company unchecked and pick individual branches for location-restricted access.')}
                </p>
                {tree.length === 0 ? (
                    <p className="text-sm text-gray-400 dark:text-slate-500">{t('No companies available.')}</p>
                ) : (
                    <div className="space-y-2">
                        {tree.map((node) => {
                            const companySelected = node.isCompany && form.company_ids.map(String).includes(node.id);
                            const isCollapsed = collapsed[node.id];
                            return (
                                <div key={node.id} className="border border-slate-200 dark:border-slate-700 rounded-lg overflow-hidden">
                                    <div className={`flex items-center gap-2 px-3 py-2 ${companySelected ? 'bg-indigo-50 dark:bg-indigo-900/20' : 'bg-slate-50 dark:bg-slate-800/50'}`}>
                                        {node.branches.length > 0 && (
                                            <button type="button" onClick={() => toggleCollapsed(node.id)} className="p-0.5 text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                                                {isCollapsed ? <ChevronRight className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
                                            </button>
                                        )}
                                        {node.isCompany ? (
                                            <button type="button" onClick={() => toggleInList('company_ids', node.id)} className="flex items-center gap-2 flex-1 text-left">
                                                <span className={checkboxCls(companySelected, 'indigo')}>{companySelected && <Check className="w-3 h-3" />}</span>
                                                <Building2 className="w-4 h-4 text-indigo-500 flex-shrink-0" />
                                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{node.name}</span>
                                                {companySelected && <span className="text-[10px] px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300">{t('All branches')}</span>}
                                            </button>
                                        ) : (
                                            <span className="flex items-center gap-2 flex-1">
                                                <Building2 className="w-4 h-4 text-slate-400 flex-shrink-0" />
                                                <span className="text-sm font-medium text-slate-500 dark:text-slate-400">{node.name}</span>
                                                <span className="text-[10px] px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">{t('branch access only')}</span>
                                            </span>
                                        )}
                                    </div>
                                    {!isCollapsed && node.branches.length > 0 && (
                                        <div className="divide-y divide-slate-100 dark:divide-slate-800">
                                            {node.branches.map((branch) => {
                                                const direct = form.branch_ids.map(String).includes(String(branch.id));
                                                const inherited = companySelected;
                                                const selected = direct || inherited;
                                                return (
                                                    <button
                                                        type="button"
                                                        key={branch.id}
                                                        onClick={() => !inherited && toggleInList('branch_ids', branch.id)}
                                                        disabled={inherited}
                                                        className={`w-full flex items-center gap-2 pl-9 pr-3 py-2 text-sm transition text-left ${
                                                            selected
                                                                ? 'bg-teal-50 dark:bg-teal-900/10 text-teal-700 dark:text-teal-300'
                                                                : 'text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800'
                                                        } ${inherited ? 'cursor-default opacity-80' : ''}`}
                                                    >
                                                        <span className={checkboxCls(selected, 'teal')}>{selected && <Check className="w-3 h-3" />}</span>
                                                        <GitBranch className="w-4 h-4 flex-shrink-0" />
                                                        <span className="truncate">{branch.name}</span>
                                                        {branch.code && <span className="text-xs text-slate-400">{branch.code}</span>}
                                                        {branch.is_head_office ? (
                                                            <span className="ml-auto text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-600 dark:bg-amber-900/30 dark:text-amber-400">{t('HQ')}</span>
                                                        ) : null}
                                                        {inherited && <span className="ml-auto text-[10px] text-teal-500">{t('via company')}</span>}
                                                        {!branch.is_active && <span className="ml-auto text-[10px] px-1.5 py-0.5 rounded-full bg-red-100 text-red-500">{t('Inactive')}</span>}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    )}
                                    {!isCollapsed && node.branches.length === 0 && (
                                        <p className="pl-9 pr-3 py-2 text-xs text-slate-400 dark:text-slate-500">{t('No branches in this company.')}</p>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </FormSection>

            {user?.pending_role && (
                <div className="rounded-lg border border-amber-300 bg-amber-50 dark:border-amber-700 dark:bg-amber-900/20 px-4 py-3 text-sm text-amber-800 dark:text-amber-300">
                    {t('A role change to "{role}" is pending approval by another manager. It takes effect only after approval from the user list. Leave Role blank to keep this pending grant — choosing one replaces it.', { role: user.pending_role })}
                </div>
            )}

            {roleCode === 'employee' && (
                <FormSection title={t('Employee Link')} columns={1}>
                    <div>
                        <FormLabel>{t('Link to Employee')}</FormLabel>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">{t('Select the employee record this user account belongs to.')}</p>
                        <AsyncSelect
                            value={form.employee_id}
                            onChange={(val) => setForm((prev) => ({ ...prev, employee_id: val }))}
                            endpoint="api/employees/search"
                            resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                            itemSublabel={(emp) => emp.employee_code || emp.email || null}
                            placeholder={t('No employee linked')}
                            searchParams={{ unlinked_only: true, current_user_id: user?.id }}
                        />
                    </div>
                </FormSection>
            )}

            <div className="flex justify-end gap-3 pt-2">
                <Button type="button" variant="secondary" onClick={onBack}>{t('Cancel')}</Button>
                <Button type="submit" variant="primary" loading={saving}>
                    {user ? t('Update User') : t('Create User')}
                </Button>
            </div>
        </form>
    );
}
