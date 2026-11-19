import React, { useState } from 'react';
import Sidebar from './Sidebar';
import Header from './Header';
import Footer from './Footer';
import MobileTabBar from './MobileTabBar';
import ImpersonationBanner from './ImpersonationBanner';
import { navIconFor } from '../../navigation/adminNavigation';

export default function Layout({ children, activeKey, onNavigate, onLogout, user, title = 'Dashboard', companies = [], currentCompanyId = null, onSwitchCompany, branches = [], hasCompanyAccess = true, currentBranchId = null, onSwitchBranch, menuSections = null, onNotificationClick = null, posButtonKey = null, hideSidebar = false, hideHeader = false, onBack = null }) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const titleIcon = navIconFor(activeKey, menuSections);

    return (
        <div className="flex h-screen bg-gray-50 dark:bg-slate-950 overflow-hidden">
            {!hideSidebar && (
                <Sidebar
                    activeKey={activeKey}
                    onNavigate={(key) => {
                        onNavigate?.(key);
                        setMobileOpen(false);
                    }}
                    onLogout={onLogout}
                    collapsed={collapsed}
                    mobileOpen={mobileOpen}
                    onMobileClose={() => setMobileOpen(false)}
                    permissions={user?.permissions || []}
                    companies={companies}
                    currentCompanyId={currentCompanyId}
                    onSwitchCompany={onSwitchCompany}
                    branches={branches}
                    hasCompanyAccess={hasCompanyAccess}
                    currentBranchId={currentBranchId}
                    onSwitchBranch={onSwitchBranch}
                    menuSections={menuSections}
                    user={user}
                />
            )}
            <div className="flex-1 flex flex-col overflow-hidden">
                {!hideHeader && (
                <Header
                    title={title}
                    titleIcon={titleIcon}
                    user={user}
                    onToggleSidebar={() => setCollapsed(!collapsed)}
                    onToggleMobileSidebar={() => setMobileOpen(true)}
                    onNavigate={onNavigate}
                    onLogout={onLogout}
                    onNotificationClick={onNotificationClick}
                    posButtonKey={posButtonKey}
                    onBack={onBack}
                />
                )}
                <ImpersonationBanner user={user} />
                <main className={`flex-1 overflow-y-auto ${hideSidebar ? 'p-0' : 'p-4 pb-24 lg:p-6'}`}>
                    {children}
                </main>
                <Footer activeKey={activeKey} />
            </div>
            {!hideSidebar && !mobileOpen && (
                <MobileTabBar
                    activeKey={activeKey}
                    onNavigate={(key) => {
                        onNavigate?.(key);
                        setMobileOpen(false);
                    }}
                    onToggleMobileSidebar={() => setMobileOpen(true)}
                    permissions={user?.permissions || []}
                    posButtonKey={posButtonKey}
                />
            )}
        </div>
    );
}
