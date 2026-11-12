import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { useToast, Button, FormContainer, FormSection } from '../../../components/shared';
import { Save, CheckCheck, X, AlertTriangle } from 'lucide-react';

export default function AssignPermissionPage({ isSuperadmin = false }) {
    const [permissions, setPermissions] = useState([]);
    const [roles, setRoles] = useState([]);
    const [sodPairs, setSodPairs] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [selectedRoleId, setSelectedRoleId] = useState('');
    const [selectedPermissionIds, setSelectedPermissionIds] = useState(new Set());
    const toast = useToast();

    const groupedPermissions = useMemo(() => {
        const groups = {};
        permissions.forEach((permission) => {
            const module = permission.code.split('.')[0];
            if (!groups[module]) groups[module] = [];
            groups[module].push(permission);
        });
        return Object.fromEntries(Object.entries(groups).sort(([a], [b]) => a.localeCompare(b)));
    }, [permissions]);

    const formatModuleName = (module) => module.charAt(0).toUpperCase() + module.slice(1);

    const fetchPermissions = async () => {
        try {
            const res = await axios.get('api/permissions');
            setPermissions(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load permissions');
        }
    };

    const fetchRoles = async () => {
        try {
            const res = await axios.get('api/roles');
            setRoles(res.data.data);
            if (res.data.data.length > 0 && !selectedRoleId) {
                const firstWritable = res.data.data.find((r) => r.is_writable !== false);
                setSelectedRoleId(String((firstWritable ?? res.data.data[0]).id));
            }
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load roles');
        }
    };

    const fetchSodConflicts = async () => {
        try {
            const res = await axios.get('api/permissions/sod-conflicts');
            setSodPairs(res.data.data || []);
        } catch {
            // Non-fatal — the server still enforces on save; markers
            // just don't render.
        }
    };

    const loadData = async () => {
        setLoading(true);
        await Promise.all([fetchPermissions(), fetchRoles(), fetchSodConflicts()]);
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, []);

    useEffect(() => {
        const role = roles.find((r) => String(r.id) === selectedRoleId);
        if (role) {
            setSelectedPermissionIds(new Set((role.permissions || []).map((p) => String(p.id))));
        } else {
            setSelectedPermissionIds(new Set());
        }
    }, [selectedRoleId, roles]);

    const togglePermission = (id) => {
        const next = new Set(selectedPermissionIds);
        if (next.has(String(id))) {
            next.delete(String(id));
        } else {
            next.add(String(id));
        }
        setSelectedPermissionIds(next);
    };

    const selectAllPermissions = () => {
        setSelectedPermissionIds(new Set(permissions.map((p) => String(p.id))));
    };

    const clearAllPermissions = () => {
        setSelectedPermissionIds(new Set());
    };

    const selectModulePermissions = (modulePerms) => {
        const next = new Set(selectedPermissionIds);
        modulePerms.forEach((p) => next.add(String(p.id)));
        setSelectedPermissionIds(next);
    };

    const clearModulePermissions = (modulePerms) => {
        const next = new Set(selectedPermissionIds);
        modulePerms.forEach((p) => next.delete(String(p.id)));
        setSelectedPermissionIds(next);
    };

    const isModuleFullySelected = (modulePerms) =>
        modulePerms.length > 0 && modulePerms.every((p) => selectedPermissionIds.has(String(p.id)));

    const isAllSelected = permissions.length > 0 && permissions.every((p) => selectedPermissionIds.has(String(p.id)));

    const selectedRole = roles.find((r) => String(r.id) === selectedRoleId);
    const roleWritable = !selectedRole || selectedRole.is_writable !== false;

    // SoD preview — the submitted permission_ids ARE the synced set, so
    // conflicts evaluate against the current checkbox selection. Codes
    // not in the visible catalog (e.g. a reserved grant veiled for this
    // actor) can't be submitted anyway.
    const codeById = useMemo(
        () => new Map(permissions.map((p) => [String(p.id), p.code])),
        [permissions],
    );
    const selectedCodes = useMemo(
        () => new Set([...selectedPermissionIds].map((id) => codeById.get(id)).filter(Boolean)),
        [selectedPermissionIds, codeById],
    );
    const activeConflicts = useMemo(
        () => sodPairs.filter(([a, b]) => selectedCodes.has(a) && selectedCodes.has(b)),
        [sodPairs, selectedCodes],
    );
    // code → codes that would conflict with it if both checked
    const conflictPartners = useMemo(() => {
        const map = new Map();
        sodPairs.forEach(([a, b]) => {
            map.set(a, [...(map.get(a) || []), b]);
            map.set(b, [...(map.get(b) || []), a]);
        });
        return map;
    }, [sodPairs]);
    // The admin role's grants are symbolic — isAdmin() bypasses
    // hasPermission for every tenant code, so both sides of an SoD pair
    // being "selected" there describes nothing real. Warn quietly instead
    // of listing 13 conflicts as if they were enforceable on that seat.
    const roleGrantsSymbolic = selectedRole?.code === 'admin';
    const saveBlocked = activeConflicts.length > 0 && !isSuperadmin && !roleGrantsSymbolic;

    const uncheckCode = (code) => {
        const perm = permissions.find((p) => p.code === code);
        if (!perm) return;
        const next = new Set(selectedPermissionIds);
        next.delete(String(perm.id));
        setSelectedPermissionIds(next);
    };

    const handleAssign = async () => {
        if (!selectedRoleId) {
            toast.error('Select a role first');
            return;
        }
        if (!roleWritable) {
            toast.error('This role is read-only for your account');
            return;
        }
        setSaving(true);
        try {
            await axios.post('api/permissions/assign', {
                role_id: Number(selectedRoleId),
                permission_ids: Array.from(selectedPermissionIds).map(Number),
            });
            toast.success('Permissions assigned successfully');
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to assign permissions');
        } finally {
            setSaving(false);
        }
    };

    const selectAllBtn = (onClick, isAll, small = true) => (
        <button
            type="button"
            onClick={onClick}
            className={`inline-flex items-center gap-1 ${small ? 'text-[11px] px-1.5 py-0.5' : 'text-xs px-2 py-1'} rounded font-medium transition ${
                isAll
                    ? 'text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-900/20'
                    : 'text-indigo-600 dark:text-indigo-400 hover:bg-indigo-50 dark:hover:bg-indigo-900/20'
            }`}
        >
            {isAll ? (
                <>
                    <X className={small ? 'w-3 h-3' : 'w-3.5 h-3.5'} />
                    {small ? 'Deselect All' : 'Deselect All'}
                </>
            ) : (
                <>
                    <CheckCheck className={small ? 'w-3 h-3' : 'w-3.5 h-3.5'} />
                    {small ? 'Select All' : 'Select All'}
                </>
            )}
        </button>
    );

    return (
        <FormContainer
            title="Assign Permissions"
            description="Select a role and assign permissions to it."
            loading={loading}
        >
            <div className="space-y-6">
                <FormSection title="Role" columns={1}>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Select role</label>
                        <select
                            value={selectedRoleId}
                            onChange={(e) => setSelectedRoleId(e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        >
                            {roles.map((role) => (
                                <option key={role.id} value={role.id}>
                                    {role.name}
                                    {role.is_writable === false
                                        ? ` — read-only (${role.is_system ? 'system' : role.company ? 'owned by ' + role.company.name : 'platform'})`
                                        : ''}
                                </option>
                            ))}
                        </select>
                    </div>

                    {selectedRole && !roleWritable && (
                        <p className="mt-2 text-xs text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg px-3 py-2">
                            {`"${selectedRole.name}" is ${selectedRole.company ? `owned by ${selectedRole.company.name}` : 'platform-owned'} — you can view its grants but only its owner can change them.`}
                        </p>
                    )}
                </FormSection>

                {permissions.length === 0 ? (
                    <p className="text-slate-500 dark:text-slate-400 text-sm">No permissions to assign.</p>
                ) : (
                    <>
                        <div className="flex items-center justify-between flex-wrap gap-2">
                            <p className="text-sm text-slate-500 dark:text-slate-400">
                                {selectedPermissionIds.size} of {permissions.length} permissions selected
                            </p>
                            <div className="flex items-center gap-2">
                                {selectAllBtn(isAllSelected ? clearAllPermissions : selectAllPermissions, isAllSelected, false)}
                            </div>
                        </div>

                        {activeConflicts.length > 0 && roleGrantsSymbolic && (
                            <div className="flex items-start gap-2 text-xs text-slate-600 dark:text-slate-300 bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700 rounded-lg px-3 py-2">
                                <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" />
                                <p>
                                    {activeConflicts.length} segregation-of-duties pair
                                    {activeConflicts.length === 1 ? '' : 's'} selected — harmless here:
                                    <span className="font-medium"> admin</span> holders bypass permission
                                    checks entirely, so this role&apos;s grants are symbolic and no
                                    separation-of-duties risk exists. Resolve conflicts on real roles below.
                                </p>
                            </div>
                        )}

                        {activeConflicts.length > 0 && !roleGrantsSymbolic && (
                            <div className="flex items-start gap-2 text-xs text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg px-3 py-2">
                                <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" />
                                <div className="flex-1 min-w-0">
                                    <p className="font-medium">
                                        {isSuperadmin
                                            ? 'Segregation-of-duties conflicts — superadmin override applies'
                                            : 'Segregation-of-duties conflicts — remove one code from each pair to save'}
                                    </p>
                                    <ul className="mt-1 list-disc list-inside space-y-0.5">
                                        {activeConflicts.map(([a, b]) => (
                                            <li key={`${a}+${b}`} className="flex flex-wrap items-center gap-x-2">
                                                <span className="font-mono">{a} + {b}</span>
                                                {roleWritable && (
                                                    <span className="not-italic">
                                                        <button type="button" onClick={() => uncheckCode(a)}
                                                            className="underline hover:text-amber-900 dark:hover:text-amber-200">
                                                            uncheck {a}
                                                        </button>
                                                        {' / '}
                                                        <button type="button" onClick={() => uncheckCode(b)}
                                                            className="underline hover:text-amber-900 dark:hover:text-amber-200">
                                                            uncheck {b}
                                                        </button>
                                                    </span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        )}

                        {Object.entries(groupedPermissions).map(([module, perms]) => {
                            const allSelected = isModuleFullySelected(perms);
                            return (
                                <FormSection
                                    key={module}
                                    title={formatModuleName(module)}
                                    actions={selectAllBtn(
                                        () => (allSelected ? clearModulePermissions(perms) : selectModulePermissions(perms)),
                                        allSelected,
                                    )}
                                >
                                    {perms.map((permission) => (
                                        <div key={permission.id} className="flex items-start">
                                            <label className="flex items-start gap-3 p-2 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800/50 cursor-pointer w-full">
                                                <input
                                                    type="checkbox"
                                                    className="w-4 h-4 mt-0.5 text-indigo-600 rounded border-slate-300 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                                    checked={selectedPermissionIds.has(String(permission.id))}
                                                    onChange={() => togglePermission(permission.id)}
                                                    disabled={!roleWritable}
                                                />
                                                <div className="flex-1 min-w-0">
                                                    <p className="text-sm font-medium text-slate-800 dark:text-slate-200">
                                                        {permission.name}
                                                    </p>
                                                    <p className="text-xs text-slate-500 dark:text-slate-400">
                                                        {permission.code}
                                                    </p>
                                                    {!roleGrantsSymbolic && (conflictPartners.get(permission.code) || [])
                                                        .filter((partner) => selectedCodes.has(partner))
                                                        .map((partner) => (
                                                            <p key={partner} className="text-[11px] text-amber-600 dark:text-amber-400 flex items-center gap-1 mt-0.5">
                                                                <AlertTriangle className="w-3 h-3" />
                                                                SoD conflict with {partner}
                                                            </p>
                                                        ))}
                                                </div>
                                            </label>
                                        </div>
                                    ))}
                                </FormSection>
                            );
                        })}
                    </>
                )}

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-200 dark:border-slate-800">
                    <Button type="button" variant="danger_outline" onClick={() => setSelectedPermissionIds(new Set())} disabled={saving}>
                        Reset
                    </Button>
                    <Button onClick={handleAssign} icon={Save} variant="primary" disabled={saving || !roleWritable || saveBlocked}>
                        {saving ? 'Saving...' : 'Save Assignments'}
                    </Button>
                </div>
            </div>
        </FormContainer>
    );
}
