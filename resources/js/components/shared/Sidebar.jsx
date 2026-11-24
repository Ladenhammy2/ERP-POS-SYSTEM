import React, { useState } from 'react';
import { useTheme } from './ThemeProvider';
import {
    ChevronDown,
    Sun,
    Moon,
    X,
    Building2,
    List,
    Search,
    ShoppingCart,
    Bot,
    Briefcase,
    GitBranch,
} from 'lucide-react';
import { homeNavItem, hrmSections, hrmAllItems, posItems, moduleItems, accountItems, navOwnerKey } from '../../navigation/adminNavigation';
import { useEnabledModules, isModuleItemVisible } from '../../navigation/enabledModules';
import useMediaQuery from './useMediaQuery';
import { registerBackInterceptor } from '../../native/backButton';
import { getAppVersion } from '../../native/appVersion';
import { useLocale } from './LocaleProvider';

export default function Sidebar({ activeKey: rawActiveKey = 'dashboard', onNavigate, onLogout, collapsed: collapsedProp = false, mobileOpen = false, onMobileClose, permissions = [], companies = [], currentCompanyId = null, onSwitchCompany, branches = [], currentBranchId = null, onSwitchBranch, hasCompanyAccess = true, menuSections = null, user = null }) {
    // Tab-set pages (sales returns, proformas) highlight their owning entry.
    const activeKey = navOwnerKey(rawActiveKey);
    const { theme, toggleTheme } = useTheme();
    const { t, isRtl } = useLocale();
    const isDesktop = useMediaQuery('(min-width: 1024px)');
    // The collapsed icon rail is a desktop-only mode — the mobile drawer is
    // always full-width so labels never disappear on phones.
    const collapsed = collapsedProp && isDesktop;
    useEnabledModules(); // re-render when the enabled-modules list resolves
    const [expandedKey, setExpandedKey] = useState(null);
    const [companyDropdownOpen, setCompanyDropdownOpen] = useState(false);
    const [branchDropdownOpen, setBranchDropdownOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');
    const [hrmExpanded, setHrmExpanded] = useState(false);
    const [posExpanded, setPosExpanded] = useState(false);
    const [appVersion, setAppVersion] = useState('');

    React.useEffect(() => {
        getAppVersion().then(setAppVersion);
    }, []);

    const handleClick = (key, e) => {
        if (e && (e.ctrlKey || e.metaKey || e.button === 1)) {
            return;
        }
        if (e) e.preventDefault();
        if (key === 'logout') {
            onLogout?.();
        } else {
            onNavigate?.(key);
        }
        onMobileClose?.();
    };

    const checkPermission = (perm) => {
        if (!perm) return true;
        // Fail closed: an empty permission list means no access.
        if (!permissions || permissions.length === 0) return false;
        // An array means "any of these grants access" (e.g. view OR manage).
        if (Array.isArray(perm)) return perm.some((p) => permissions.includes(p));
        if (permissions.includes(perm)) return true;
        return false;
    };

    const filterItems = (items) =>
        items.filter((item) => checkPermission(item.permission));

    const matchesSearch = (item, query) => {
        if (!query) return false;
        const q = query.toLowerCase();
        const hit = (label) => label.toLowerCase().includes(q) || t(label).toLowerCase().includes(q);
        if (hit(item.label)) return true;
        if (item.children?.some(child => hit(child.label))) return true;
        return false;
    };

    const filterItemsWithSearch = (items, query) =>
        items.filter((item) => {
            if (!isModuleItemVisible(item)) return false;
            if (item.superadmin && !user?.is_superadmin) return false;
            const hasPermission = checkPermission(item.permission);
            if (!hasPermission) return false;
            if (!query) return true;
            return matchesSearch(item, query);
        });

    const hrmFilteredSections = hrmSections
        .map(s => ({ ...s, items: filterItemsWithSearch(s.items, searchQuery) }))
        .filter(s => s.items.length > 0);

    const hrmHasVisibleItems = hrmFilteredSections.length > 0;

    const isHrmActive = hrmAllItems.some(item =>
        item.key === activeKey
        || (item.children?.some(child => child.key === activeKey) ?? false)
        || (!item.children?.length && activeKey.startsWith(item.key + '.'))
    );

    const posFilteredItems = filterItemsWithSearch(posItems, searchQuery);
    const posHasVisibleItems = posFilteredItems.length > 0;
    const isPosActive = posItems.some(item => item.key === activeKey || activeKey.startsWith(item.key + '.'));

    const moduleFilteredItems = filterItemsWithSearch(moduleItems, searchQuery);

    // Use provided menuSections or default admin sections
    const sections = menuSections || [
        { label: 'Account', items: filterItemsWithSearch(accountItems, searchQuery) },
    ];

    // For portal mode, pre-filter sections by search so the empty-state check works
    const portalFilteredSections = menuSections
        ? menuSections.map((s) => ({ ...s, items: filterItemsWithSearch(s.items, searchQuery) })).filter((s) => s.items.length > 0)
        : [];
    const portalHasVisibleItems = portalFilteredSections.length > 0;

    const menuItem = (item) => {
        const Icon = item.icon;
        const hasChildren = !!item.children?.length;
        const isActive = activeKey === item.key || (item.children?.some(child => child.key === activeKey) ?? false) || (!hasChildren && activeKey.startsWith(item.key + '.'));

        if (!hasChildren) {
            return (
                <a
                    key={item.key}
                    href={item.key}
                    onClick={(e) => handleClick(item.key, e)}
                    title={collapsed ? t(item.label) : undefined}
                    className={`group w-full flex items-center justify-between px-3 py-3 lg:py-2.5 rounded-xl text-sm transition ${
                        isActive
                            ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] font-medium relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]'
                            : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-800'
                    }`}
                >
                    <span className="flex items-center gap-3">
                        <Icon className="w-5 h-5 flex-shrink-0" />
                        {!collapsed && <span className="text-[15px]">{t(item.label)}</span>}
                    </span>
                    {!collapsed && item.badge && (
                        <span className="flex items-center gap-2">
                            <span className="inline-flex items-center justify-center w-6 h-6 text-[12px] font-semibold text-white bg-[#00b4a0] rounded-full">
                                {item.badge}
                            </span>
                        </span>
                    )}
                </a>
            );
        }

        const isExpanded = expandedKey === item.key || (!!searchQuery && hasChildren);

        return (
            <div key={item.key} className="space-y-1">
                <button
                    onClick={() => setExpandedKey(isExpanded ? null : item.key)}
                    title={collapsed ? t(item.label) : undefined}
                    className={`group w-full flex items-center justify-between px-3 py-3 lg:py-2.5 rounded-xl text-sm transition ${
                        isActive
                            ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] font-medium relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]'
                            : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-800'
                    }`}
                >
                    <span className="flex items-center gap-3">
                        <Icon className="w-5 h-5 flex-shrink-0" />
                        {!collapsed && <span className="text-[15px]">{t(item.label)}</span>}
                    </span>
                    {!collapsed && (
                        <ChevronDown className={`w-3.5 h-3.5 opacity-50 transition-transform ${isExpanded ? 'rotate-180' : ''}`} />
                    )}
                </button>
                {!collapsed && isExpanded && (
                    <div className="ps-10 space-y-1">
                        {item.children
                            .filter((child) => isModuleItemVisible(child) && (!child.superadmin || user?.is_superadmin) && checkPermission(child.permission))
                            .map((child) => {
                            const ChildIcon = child.icon || List;
                            return (
                            <a
                                key={child.key}
                                href={child.key}
                                onClick={(e) => handleClick(child.key, e)}
                                className={`w-full flex items-center gap-3 px-3 py-2.5 lg:py-2 rounded-xl text-sm transition ${
                                    activeKey === child.key
                                        ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] font-medium relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]'
                                        : 'text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-100 hover:bg-slate-50 dark:hover:bg-slate-800'
                                }`}
                            >
                                <ChildIcon className="w-4 h-4 flex-shrink-0" />
                                <span className="text-[15px]">{t(child.label)}</span>
                            </a>
                            );
                            })}
                    </div>
                )}
            </div>
        );
    };

    React.useEffect(() => {
        const allItems = [homeNavItem, ...posItems, ...moduleItems, ...hrmAllItems, ...accountItems];
        const parent = allItems.find((item) => item.children?.some((child) => child.key === activeKey));
        if (parent) {
            setExpandedKey(parent.key);
        }
        if (isHrmActive) {
            setHrmExpanded(true);
        }
        if (isPosActive) {
            setPosExpanded(true);
        }
    }, [activeKey]);

    // Hardware back closes the drawer before falling through to history
    // navigation. Registration is a no-op outside native platforms.
    React.useEffect(() => {
        if (!mobileOpen) return undefined;
        return registerBackInterceptor(() => {
            onMobileClose?.();
            return true;
        });
    }, [mobileOpen]);

    // Swipe toward the screen edge to dismiss — leftward in LTR (drawer on
    // the left), rightward in RTL (drawer docks on the right).
    const touchStartX = React.useRef(null);
    const handleTouchStart = (e) => {
        touchStartX.current = e.touches[0].clientX;
    };
    const handleTouchEnd = (e) => {
        if (touchStartX.current == null) return;
        const dx = e.changedTouches[0].clientX - touchStartX.current;
        touchStartX.current = null;
        if (isRtl ? dx > 70 : dx < -70) onMobileClose?.();
    };

    // The server lets superadmins switch too — mirror companies/search
    // (can_switch) rather than the narrower is_admin flag.
    const canSwitchCompany = !!(user?.is_admin || user?.is_superadmin);
    // current_company_id can arrive as a string (session route param /
    // localStorage / boot:user cache) while companies[].id is numeric —
    // compare loosely or the label falls back to companies[0], showing a
    // plausible-but-wrong company after every reload.
    const activeCompany = companies.find((c) => String(c.id) === String(currentCompanyId)) || null;

    return (
        <>
            {mobileOpen && (
                <div className="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-30 lg:hidden" onClick={onMobileClose} />
            )}
            <aside
                onTouchStart={mobileOpen ? handleTouchStart : undefined}
                onTouchEnd={mobileOpen ? handleTouchEnd : undefined}
                className={`fixed lg:static inset-y-0 start-0 z-40 bg-white dark:bg-slate-900 border-e border-slate-100 dark:border-slate-800 flex flex-col transition-transform duration-300 ease-out will-change-transform shadow-2xl lg:shadow-none rounded-e-3xl lg:rounded-none ${
                    mobileOpen ? 'translate-x-0' : `${isRtl ? 'translate-x-full' : '-translate-x-full'} lg:translate-x-0`
                } ${collapsed ? 'lg:w-[88px]' : 'lg:w-[300px]'} w-[84vw] max-w-[320px] lg:max-w-none`}
            >
                <div className="h-16 flex items-center justify-between px-4 border-b border-slate-50 dark:border-slate-800">
                    <div className="flex items-center gap-3 min-w-0">
                        {(() => {
                            const currentCompany = activeCompany || companies[0];
                            if (currentCompany && currentCompany.logo_path) {
                                return (
                                    <img
                                        src={currentCompany.logo_path}
                                        alt={currentCompany.name}
                                        className="w-8 h-8 rounded-lg object-cover flex-shrink-0"
                                    />
                                );
                            }
                            return (
                                <div className="w-8 h-8 rounded-lg bg-[#00b4a0] flex items-center justify-center flex-shrink-0">
                                    <Building2 className="w-5 h-5 text-white" />
                                </div>
                            );
                        })()}
                        {!collapsed && (
                            <div className="flex flex-col leading-tight min-w-0">
                                <span className="font-bold text-slate-800 dark:text-white text-[15px] truncate">
                                    {activeCompany?.name || companies[0]?.name || 'Pay System'}
                                </span>
                                <span className="text-[12px] text-slate-400 dark:text-slate-500 truncate">{t('HRMbot')}</span>
                            </div>
                        )}
                    </div>
                    <button
                        onClick={onMobileClose}
                        className="lg:hidden p-1.5 text-slate-400 dark:text-slate-500 hover:text-slate-700 dark:hover:text-slate-300"
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                {/* Signed-in user header — mobile drawer only (like a native app) */}
                {user && (
                    <div className="lg:hidden flex items-center gap-3 px-4 py-3.5 border-b border-slate-50 dark:border-slate-800 bg-slate-50/60 dark:bg-slate-800/30">
                        <div className="w-10 h-10 rounded-full bg-[#00b4a0]/15 dark:bg-[#00b4a0]/25 flex items-center justify-center flex-shrink-0">
                            <span className="text-sm font-bold text-[#00b4a0]">
                                {(user.name || '?').split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase()}
                            </span>
                        </div>
                        <div className="flex-1 min-w-0">
                            <p className="text-[15px] font-semibold text-slate-800 dark:text-white truncate">{user.name || 'User'}</p>
                            <p className="text-[12px] text-slate-400 dark:text-slate-500 truncate">{user.email || ''}</p>
                        </div>
                    </div>
                )}

                {!collapsed && (
                    <div className="px-3 py-2 border-b border-slate-50 dark:border-slate-800">
                        <div className="relative">
                            <Search className="absolute start-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400 dark:text-slate-500" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder={t('Search menu...')}
                                className="w-full ps-9 pe-8 py-2 text-sm bg-slate-50 dark:bg-slate-800 text-slate-900 dark:text-slate-100 border border-slate-200 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-[#00b4a0] focus:border-[#00b4a0] outline-none placeholder:text-slate-400 dark:placeholder:text-slate-500"
                            />
                            {searchQuery && (
                                <button
                                    onClick={() => setSearchQuery('')}
                                    className="absolute end-2 top-1/2 -translate-y-1/2 p-0.5 text-slate-400 hover:text-slate-600 dark:hover:text-slate-300"
                                >
                                    <X className="w-3.5 h-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                )}

                <nav className="flex-1 py-4 px-3 overflow-y-auto overscroll-contain">
                    {searchQuery && !portalHasVisibleItems && sections.every(s => s.items.length === 0) && !hrmHasVisibleItems ? (
                        <p className="text-sm text-slate-400 dark:text-slate-500 text-center px-3 py-8">{t('No matching items found.')}</p>
                    ) : (
                        <>
                            <div className="space-y-1 mb-4">
                                {menuItem(homeNavItem)}
                            </div>

                            {menuSections ? (
                                /* Portal mode: render all provided sections (Self Service, Account, etc.) */
                                portalFilteredSections.map((section, idx) => {
                                    return (
                                        <React.Fragment key={idx}>
                                            {!collapsed && section.label && (
                                                <p className="text-[12px] font-bold text-slate-400 dark:text-slate-500 uppercase tracking-wider mb-3 px-3 mt-3">
                                                    {t(section.label)}
                                                </p>
                                            )}
                                            <div className="space-y-1 mb-6">
                                                {section.items.map(menuItem)}
                                            </div>
                                        </React.Fragment>
                                    );
                                })
                            ) : (
                                /* Admin mode: hardcoded POS + HRM + Account layout */
                                <>
                                    {/* POS collapsible category */}
                                    {posHasVisibleItems && (
                                        <div className="mb-6">
                                            {!collapsed && (
                                                <button
                                                    onClick={() => setPosExpanded(!posExpanded)}
                                                    className={`w-full flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-semibold transition mb-2 ${
                                                        isPosActive
                                                            ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]'
                                                            : 'text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800'
                                                    }`}
                                                >
                                                    <span className="flex items-center gap-3">
                                                        <ShoppingCart className="w-5 h-5 flex-shrink-0" />
                                                        <span className="text-[15px]">{t('POS')}</span>
                                                    </span>
                                                    <ChevronDown className={`w-4 h-4 opacity-50 transition-transform ${posExpanded ? 'rotate-180' : ''}`} />
                                                </button>
                                            )}
                                            {collapsed && (
                                                <div className="flex justify-center mb-2">
                                                    <div className={`w-10 h-10 rounded-xl flex items-center justify-center ${isPosActive ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]' : 'text-slate-400'}`}>
                                                        <ShoppingCart className="w-5 h-5" />
                                                    </div>
                                                </div>
                                            )}
                                            {(!collapsed ? posExpanded : true) && (
                                                <div className="space-y-1">
                                                    {posFilteredItems.map(menuItem)}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {/* HRM collapsible category */}
                                    {hrmHasVisibleItems && (
                                        <div className="mb-6">
                                            {!collapsed && (
                                                <button
                                                    onClick={() => setHrmExpanded(!hrmExpanded)}
                                                    className={`w-full flex items-center justify-between px-3 py-2.5 rounded-xl text-sm font-semibold transition mb-2 ${
                                                        isHrmActive
                                                            ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]'
                                                            : 'text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800'
                                                    }`}
                                                >
                                                    <span className="flex items-center gap-3">
                                                        <Bot className="w-5 h-5 flex-shrink-0" />
                                                        <span className="text-[15px]">{t('HRM')}</span>
                                                    </span>
                                                    <ChevronDown className={`w-4 h-4 opacity-50 transition-transform ${hrmExpanded ? 'rotate-180' : ''}`} />
                                                </button>
                                            )}
                                            {collapsed && (
                                                <div className="flex justify-center mb-2">
                                                    <div className={`w-10 h-10 rounded-xl flex items-center justify-center ${isHrmActive ? 'bg-[#e6fffb] dark:bg-[#00b4a0]/20 text-[#00b4a0] relative before:absolute before:start-1.5 before:top-2 before:bottom-2 before:w-1 before:rounded-full before:bg-[#00b4a0]' : 'text-slate-400'}`}>
                                                        <Bot className="w-5 h-5" />
                                                    </div>
                                                </div>
                                            )}
                                            {(!collapsed ? hrmExpanded : true) && hrmFilteredSections.map((section, idx) => (
                                                <React.Fragment key={idx}>
                                                    {!collapsed && section.label && (
                                                        <p className="text-[11px] font-medium text-slate-400 dark:text-slate-500 uppercase tracking-wider mb-2 px-3 mt-3">
                                                            {t(section.label)}
                                                        </p>
                                                    )}
                                                    <div className="space-y-1">
                                                        {section.items.map(menuItem)}
                                                    </div>
                                                </React.Fragment>
                                            ))}
                                        </div>
                                    )}

                                    {/* Standalone modules (Accounting, CRM, Repairs) */}
                                    {moduleFilteredItems.length > 0 && (
                                        <div className="mb-6">
                                            {!collapsed && (
                                                <p className="text-[12px] font-bold text-slate-400 dark:text-slate-500 uppercase tracking-wider mb-3 px-3 mt-3">
                                                    {t('Modules')}
                                                </p>
                                            )}
                                            <div className="space-y-1">
                                                {moduleFilteredItems.map(menuItem)}
                                            </div>
                                        </div>
                                    )}

                                    {/* Account section */}
                                    {sections.filter(s => s.label === 'Account').map((section, idx) => (
                                        <React.Fragment key={idx}>
                                            {(!collapsed && section.label && section.items.length > 0) && (
                                                <p className="text-[12px] font-bold text-slate-400 dark:text-slate-500 uppercase tracking-wider mb-3 px-3">
                                                    {t(section.label)}
                                                </p>
                                            )}
                                            {section.items.length > 0 && (
                                                <div className="space-y-1 mb-6">
                                                    {section.items.map(menuItem)}
                                                </div>
                                            )}
                                        </React.Fragment>
                                    ))}
                                </>
                            )}
                        </>
                    )}
                </nav>

                {!collapsed && companies.length > 0 && (
                    <div className="mx-3 mb-3 relative">
                        {/* Company switching is admin-only — non-admins get a
                            read-only label of their assigned company. */}
                        <button
                            onClick={() => { if (canSwitchCompany) setCompanyDropdownOpen(!companyDropdownOpen); }}
                            className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl border border-slate-100 dark:border-slate-800 bg-white dark:bg-slate-900 transition ${
                                canSwitchCompany ? 'hover:bg-slate-50 dark:hover:bg-slate-800' : 'cursor-default'
                            }`}
                        >
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                                <Briefcase className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <div className="flex-1 min-w-0 text-start">
                                <p className="text-[11px] text-slate-400 dark:text-slate-500">{t('Current Business')}</p>
                                <p className="text-sm font-semibold text-slate-800 dark:text-white truncate">
                                    {activeCompany?.name || companies[0]?.name || t('Select')}
                                </p>
                            </div>
                            {canSwitchCompany && (
                                <ChevronDown className={`w-4 h-4 text-slate-400 transition-transform ${companyDropdownOpen ? 'rotate-180' : ''}`} />
                            )}
                        </button>
                        {companyDropdownOpen && canSwitchCompany && (
                            <div className="absolute bottom-full left-0 right-0 mb-1 rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-lg max-h-60 overflow-y-auto z-10">
                                {companies.map((company) => (
                                    <button
                                        key={company.id}
                                        onClick={() => {
                                            onSwitchCompany?.(company.id);
                                            setCompanyDropdownOpen(false);
                                        }}
                                        className={`w-full flex items-center gap-2 px-3 py-2 text-sm transition ${
                                            String(company.id) === String(currentCompanyId)
                                                ? 'bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400 font-medium'
                                                : 'text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800'
                                        }`}
                                    >
                                        <Building2 className="w-4 h-4 flex-shrink-0" />
                                        <span className="truncate">{company.name}</span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {!collapsed && branches.length > 0 && (
                    <div className="mx-3 mb-3 relative">
                        <button
                            onClick={() => setBranchDropdownOpen(!branchDropdownOpen)}
                            className="w-full flex items-center gap-3 px-3 py-2.5 rounded-xl border border-slate-100 dark:border-slate-800 bg-white dark:bg-slate-900 hover:bg-slate-50 dark:hover:bg-slate-800 transition"
                        >
                            <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                                <GitBranch className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                            </div>
                            <div className="flex-1 min-w-0 text-start">
                                <p className="text-[11px] text-slate-400 dark:text-slate-500">{t('Current Branch')}</p>
                                <p className="text-sm font-semibold text-slate-800 dark:text-white truncate">
                                    {currentBranchId ? (branches.find((b) => b.id === currentBranchId)?.name || t('Select')) : (hasCompanyAccess ? t('All Branches') : (branches.length > 1 ? t('All Assigned Branches') : t('Select Branch')))}
                                </p>
                            </div>
                            <ChevronDown className={`w-4 h-4 text-slate-400 transition-transform ${branchDropdownOpen ? 'rotate-180' : ''}`} />
                        </button>
                        {branchDropdownOpen && (
                            <div className="absolute bottom-full left-0 right-0 mb-1 rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-lg max-h-60 overflow-y-auto z-10">
                                {(hasCompanyAccess || branches.length > 1) && (
                                <button
                                    onClick={() => {
                                        onSwitchBranch?.(null);
                                        setBranchDropdownOpen(false);
                                    }}
                                    className={`w-full flex items-center gap-2 px-3 py-2 text-sm transition ${
                                        !currentBranchId
                                            ? 'bg-teal-50 dark:bg-teal-900/20 text-teal-600 dark:text-teal-400 font-medium'
                                            : 'text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800'
                                    }`}
                                >
                                    <Building2 className="w-4 h-4 flex-shrink-0" />
                                    <span className="truncate">{hasCompanyAccess ? t('All Branches') : t('All Assigned Branches')}</span>
                                </button>
                                )}
                                {branches.map((branch) => (
                                    <button
                                        key={branch.id}
                                        onClick={() => {
                                            onSwitchBranch?.(branch.id);
                                            setBranchDropdownOpen(false);
                                        }}
                                        className={`w-full flex items-center gap-2 px-3 py-2 text-sm transition ${
                                            branch.id === currentBranchId
                                                ? 'bg-teal-50 dark:bg-teal-900/20 text-teal-600 dark:text-teal-400 font-medium'
                                                : 'text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800'
                                        }`}
                                    >
                                        <GitBranch className="w-4 h-4 flex-shrink-0" />
                                        <span className="truncate">{branch.name}</span>
                                        {branch.is_head_office && (
                                            <span className="ms-auto text-[10px] px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-600 dark:bg-amber-900/30 dark:text-amber-400">{t('HQ')}</span>
                                        )}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                )}

                {!collapsed && menuSections && (
                    <div className="mx-3 mb-3 hidden lg:block p-3 rounded-2xl border border-slate-100 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm">
                        <div className="flex items-center gap-3">
                            <div className="w-10 h-10 rounded-full bg-slate-200 dark:bg-slate-700 overflow-hidden flex items-center justify-center">
                                <svg className="w-6 h-6 text-slate-400 dark:text-slate-500" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z" />
                                </svg>
                            </div>
                            <div className="flex-1 min-w-0">
                                <p className="text-[16px] font-semibold text-slate-800 dark:text-white truncate">{user?.name || 'John Wilson'}</p>
                                <p className="text-[13px] text-slate-400 dark:text-slate-500 truncate">{user?.email || 'wilson@gmail.com'}</p>
                            </div>
                        </div>
                    </div>
                )}

                <div className={`px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:pb-3 border-t border-slate-50 dark:border-slate-800 ${collapsed ? 'flex justify-center' : 'flex items-center justify-between'}`}>
                    {!collapsed && (
                        <span className="text-[13px] text-slate-400 dark:text-slate-500">v{appVersion || '—'} · {t('Terms & Conditions')}</span>
                    )}
                    <button
                        onClick={toggleTheme}
                        className="flex items-center gap-1.5 p-1 bg-slate-100 dark:bg-slate-700 rounded-full"
                        title={theme === 'dark' ? t('Light mode') : t('Dark mode')}
                    >
                        <span className={`w-6 h-6 rounded-full flex items-center justify-center transition ${theme === 'light' ? 'bg-white shadow text-slate-600' : 'text-slate-400'}`}>
                            <Sun className="w-3.5 h-3.5" />
                        </span>
                        <span className={`w-6 h-6 rounded-full flex items-center justify-center transition ${theme === 'dark' ? 'bg-slate-700 text-white shadow' : 'text-slate-400'}`}>
                            <Moon className="w-3.5 h-3.5" />
                        </span>
                    </button>
                </div>
            </aside>
        </>
    );
}
