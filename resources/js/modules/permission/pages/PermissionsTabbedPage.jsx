import React, { useState } from 'react';
import { Key, List } from 'lucide-react';
import { useT } from '../../../components/shared';
import PermissionListPage from './PermissionListPage';
import AssignPermissionPage from './AssignPermissionPage';

const TABS = [
    { key: 'list', label: t('Permission List'), icon: List },
    { key: 'assign', label: t('Assign Permissions'), icon: Key },
];

export default function PermissionsTabbedPage({ initialTab = 'list', permissions = [], user = null }) {
    const t = useT();
    // permissions.list / permissions.assign are exact-match codes —
    // .manage never implies them server-side, and manage itself is
    // platform-reserved (superadmin only). The Assign tab needs all of:
    // checkbox catalog via GET api/permissions (list), the role feed
    // via GET api/roles (roles.view — roles.manage implies it), and
    // POST api/permissions/assign (assign).
    const canList = permissions.includes('permissions.list');
    const canReadRoles =
        permissions.includes('roles.view') || permissions.includes('roles.manage');
    const canAssign =
        permissions.includes('permissions.assign') && canList && canReadRoles;

    const visibleTabs = TABS.filter((tab) =>
        tab.key === 'list' ? canList : canAssign
    );

    const [activeTab, setActiveTab] = useState(() =>
        visibleTabs.some((tab) => tab.key === initialTab)
            ? initialTab
            : visibleTabs[0]?.key
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Key className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Permissions')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage permissions and assign them to roles.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-amber-600 text-amber-600 dark:text-amber-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'list' && canList && (
                <PermissionListPage canManage={permissions.includes('permissions.manage')} />
            )}
            {activeTab === 'assign' && canAssign && (
                <AssignPermissionPage isSuperadmin={user?.is_superadmin === true} />
            )}
            {visibleTabs.length === 0 && (
                <p className="text-sm text-slate-500 dark:text-slate-400">
                    {t("You don't have access to the permission tools — ask an administrator for {codes}.", { codes: 'permissions.list / permissions.assign' })}
                </p>
            )}
        </div>
    );
}
