import {
    LayoutDashboard,
    Home,
    User,
    Calendar,
    Clock,
    MessageCircle,
    Settings,
    LogOut,
    Building2,
    Users,
    Receipt,
    CreditCard,
    Shield,
    Key,
    Coins,
    Gift,
    MinusCircle,
    CalendarClock,
    Megaphone,
    CalendarX,
    Truck,
    FileText,
    BarChart,
    Wallet,
    Activity,
    Video,
    Bell,
    ShoppingCart,
    Package,
    ArrowLeftRight,
    SlidersHorizontal,
    Truck as SupplierTruck,
    Users as CustomersIcon,
    GitBranch,
    Trash2,
    BookOpen,
    Handshake,
    DatabaseBackup,
    Barcode,
    Wrench,
    Crown,
    ListChecks,
    Monitor,
    Rocket,
    ScrollText,
    Bot,
} from 'lucide-react';
import { isModuleItemVisible } from './enabledModules';

export const homeNavItem = {
    label: 'Home',
    icon: Home,
    key: 'home',
};

export const overviewItems = [
    { label: 'HRM Dashboard', icon: LayoutDashboard, key: 'dashboard', permission: 'dashboard.view' },
];

export const peopleItems = [
    { label: 'Employee', icon: Users, key: 'employee', permission: 'employee.manage' },
    { label: 'Department', icon: Building2, key: 'department', permission: 'departments.manage' },
    { label: 'Marketing Team', icon: Megaphone, key: 'marketing_team', permission: 'marketing_team.manage' },
];

export const payrollCompItems = [
    { label: 'Payslip', icon: Receipt, key: 'payslip', permission: 'payslip.manage' },
    { label: 'Payroll Period', icon: Clock, key: 'payroll_period', permission: 'payroll_period.view' },
    { label: 'Allowance', icon: Gift, key: 'allowance', permission: 'allowance.view' },
    { label: 'Deduction', icon: MinusCircle, key: 'deduction', permission: 'deduction.view' },
    { label: 'Advance Salary', icon: Wallet, key: 'advance_salary', permission: 'advance_salary.manage' },
];

export const attendanceLeaveItems = [
    { label: 'Attendance', icon: Clock, key: 'attendance', permission: ['attendance.view', 'attendance.manage', 'attendance.exception.view', 'attendance.correction.view', 'attendance.timesheet.view', 'attendance.sync', 'attendance.holiday.manage', 'attendance.location.manage', 'attendance.device.manage', 'attendance.shift.manage', 'attendance.assignment.manage'] },
    { label: 'Leave', icon: CalendarX, key: 'leave', permission: 'leave.view' },
];

export const documentsItems = [
    { label: 'Documents', icon: FileText, key: 'documents', permission: ['document.view', 'document.manage'] },
];

export const planningItems = [
    { label: 'Calendar', icon: Calendar, key: 'calendar', permission: 'calendar.view' },
    { label: 'Weekly Plan', icon: CalendarClock, key: 'weekly_plan', permission: 'weekly_plan.manage' },
    { label: 'Delivery', icon: Truck, key: 'delivery', permission: 'delivery.manage' },
    { label: 'Meetings', icon: Video, key: 'meetings', permission: 'meetings.manage' },
];

export const engagementItems = [
    { label: 'Activities', icon: Activity, key: 'activities', permission: 'activities.manage' },
];

export const reportsItems = [
    { label: 'Reports', icon: BarChart, key: 'reports', permission: 'reports.view' },
];

// HRM is a core feature, not a Modules/ plug-in — but it participates in
// package module gating like one. Stamping `module: 'HRM'` here makes the
// sidebar hide every HR item the moment the company's package excludes it.
const hrm = (items) => items.map((item) => ({ ...item, module: 'HRM' }));

export const hrmSections = [
    { label: 'Overview', items: hrm(overviewItems) },
    { label: 'People', items: hrm(peopleItems) },
    { label: 'Payroll & Compensation', items: hrm(payrollCompItems) },
    { label: 'Attendance & Leave', items: hrm(attendanceLeaveItems) },
    { label: 'Documents', items: hrm(documentsItems) },
    { label: 'Planning & Tasks', items: hrm(planningItems) },
    { label: 'Activities', items: hrm(engagementItems) },
    { label: 'Reports', items: hrm(reportsItems) },
];

export const hrmAllItems = hrmSections.flatMap((section) => section.items);

// Render-level gating: sub-page keys (employee.add, payslip.view,
// attendance.daily, ...) aren't nav items, so they resolve by nav-key
// prefix. Platform keys that share a prefix are excluded explicitly —
// 'reports.audit_trail' is the audit trail, not an HRM report.
const HRM_NAV_KEYS = new Set(hrmAllItems.map((item) => item.key));
const NON_HRM_KEYS = new Set(['reports.audit_trail']);

export function isHrmKey(key) {
    if (!key || NON_HRM_KEYS.has(key)) return false;
    if (key.startsWith('document_types')) return true;
    if (HRM_NAV_KEYS.has(key)) return true;
    for (const navKey of HRM_NAV_KEYS) {
        if (key.startsWith(`${navKey}.`)) return true;
    }
    return false;
}

/**
 * Page-key prefixes that belong to another sidebar entry's tab set.
 * `navOwnerKey(activeKey)` maps them to the entry that should light up.
 */
export const NAV_KEY_ALIASES = {
    'pos.sales_returns': 'pos.sales',
    'pos.proformas': 'pos.sales',
};

export function navOwnerKey(activeKey) {
    if (!activeKey) return activeKey;
    for (const [prefix, owner] of Object.entries(NAV_KEY_ALIASES)) {
        if (activeKey === prefix || activeKey.startsWith(prefix + '.')) return owner;
    }
    return activeKey;
}

export const posItems = [
    { label: 'POS Dashboard', icon: LayoutDashboard, key: 'pos.home', permission: 'pos_dashboard.view' },
    { label: 'POS Terminal', icon: ShoppingCart, key: 'pos.terminal', permission: 'pos_terminal.view' },
    { label: 'Products', icon: Package, key: 'pos.products', permission: 'products.manage' },
    { label: 'Print Labels', icon: Barcode, key: 'pos.labels', permission: 'label.view', module: 'Labels' },
    // Sales Returns and Proforma Invoices live as tabs inside the Sales
    // page (and under its nav key for highlight resolution) — not as
    // separate sidebar entries.
    { label: 'Sales', icon: ShoppingCart, key: 'pos.sales', permission: 'sales.manage' },
    { label: 'Quotations', icon: FileText, key: 'pos.quotations', permission: 'quotations.manage' },
    { label: 'Purchases', icon: CreditCard, key: 'pos.purchases', permission: 'purchases.manage' },
    { label: 'Stock Transfer', icon: ArrowLeftRight, key: 'pos.stock_transfer', permission: 'stock_transfer.manage' },
    { label: 'Stock Adjustment', icon: SlidersHorizontal, key: 'pos.stock_adjustments', permission: 'stock_adjustment.manage' },
    { label: 'Expenses', icon: Wallet, key: 'pos.expenses', permission: 'expense.manage' },
    { label: 'Suppliers', icon: SupplierTruck, key: 'pos.suppliers', permission: 'suppliers.manage' },
    { label: 'Customers', icon: CustomersIcon, key: 'pos.customers', permission: 'customers.manage' },
    { label: 'POS Reports', icon: BarChart, key: 'pos.reports', permission: 'pos_reports.view' },
    { label: 'Recycle Bin', icon: Trash2, key: 'pos.trash', permission: 'recycle_bin.manage' },
];

// Standalone module entries — rendered as their own sidebar section,
// not nested under the POS dropdown, so they read as separate modules.
export const moduleItems = [
    { label: 'AI Assistant', icon: Bot, key: 'assistant', permission: ['assistant.view', 'assistant.manage'], module: 'Assistant' },
    { label: 'Accounting', icon: BookOpen, key: 'accounting', permission: ['accounting.view', 'journals.view', 'accounts.manage', 'payments.manage', 'journals.create', 'journals.approve', 'journals.void', 'accounting.mappings', 'accounting.reports', 'accounting.manage'], module: 'Accounting' },
    { label: 'CRM', icon: Handshake, key: 'crm', permission: ['crm.view', 'crm.manage'], module: 'Crm' },
    { label: 'Loyalty & Promos', icon: Gift, key: 'loyalty.promotions', permission: ['loyalty.view', 'loyalty.manage'], module: 'LoyaltyPromotions' },
    { label: 'Repairs', icon: Wrench, key: 'repair.center', permission: ['repair.job_sheets.view', 'repair.job_sheets.manage', 'repair.manage'], module: 'Repair' },
    { label: 'Backups', icon: DatabaseBackup, key: 'backup', permission: 'backup.view', module: 'Backup' },
    { label: 'Assets', icon: Package, key: 'assets', permission: 'asset.view', module: 'Assets' },
    { label: 'Notification Center', icon: Bell, key: 'notifications.center', permission: ['notifications.center', 'notifications.manage', 'notifications.logs'], module: 'Notifications' },
    { label: 'System Monitor', icon: Monitor, key: 'system.monitor', permission: 'system_monitor.view', module: 'SystemMonitor' },
    { label: 'Superadmin', icon: Shield, key: 'superadmin', superadmin: true, module: 'Superadmin' },
];



export const accountItems = [
    { label: 'Notifications', icon: Bell, key: 'notifications', permission: 'notifications.view' },
    { label: 'Users', icon: User, key: 'users', permission: 'users.manage' },
    { label: 'Roles', icon: Shield, key: 'roles', permission: 'roles.manage' },
    { label: 'Permissions', icon: Key, key: 'permissions', permission: ['permissions.manage', 'permissions.assign', 'permissions.list'] },
    { label: 'Currency', icon: Coins, key: 'currency', permission: ['currencies.view', 'currencies.manage'] },
    { label: 'Expenses', icon: CreditCard, key: 'pos.expenses', permission: 'expense.manage' },
    { label: 'Chat', icon: MessageCircle, key: 'chat', permission: 'chat.view' },
    { label: 'Settings', icon: Settings, key: 'settings', permission: ['settings.view', 'companies.view', 'companies.edit', 'companies.manage'] },
    { label: 'Companies', icon: Building2, key: 'companies', permission: ['companies.manage', 'companies.view'] },
    { label: 'Branches', icon: GitBranch, key: 'branches', permission: ['branches.manage', 'branches.view', 'branches.create', 'branches.edit'] },
    { label: 'Subscription', icon: Crown, key: 'my.subscription', permission: 'subscription.view', module: 'Superadmin' },
    { label: 'Audit Trail', icon: ListChecks, key: 'reports.audit_trail', permission: 'reports.audit_trail' },
    { label: 'System Updates', icon: Rocket, key: 'system.updates', permission: 'system_updates.view' },
    { label: 'Documentation', icon: ScrollText, key: 'documentation', permission: 'documentation.view' },
    { label: 'Log out', icon: LogOut, key: 'logout' },
];

export function hasAccess(item, permissions = [], user = null) {
    if (!isModuleItemVisible(item)) return false;
    // Platform-owner-only entries (Superadmin console) — gated on the flag,
    // not a permission code, since tenant admins hold every code.
    if (item.superadmin && !user?.is_superadmin) return false;
    if (!item?.permission) return true;
    // Fail closed: an empty permission list means no access, not unrestricted.
    if (!permissions || permissions.length === 0) return false;
    const required = Array.isArray(item.permission) ? item.permission : [item.permission];
    return required.some((code) => permissions.includes(code));
}

export function filterAccessibleItems(items = [], permissions = [], user = null) {
    return items.filter((item) => hasAccess(item, permissions, user));
}

export function hasAnyAccessibleItem(items = [], permissions = [], user = null) {
    return filterAccessibleItems(items, permissions, user).length > 0;
}

// Every nav item, flattened (children included) — used to resolve the icon
// shown beside the page title in the header.
const allNavItems = [
    homeNavItem,
    ...hrmAllItems,
    ...posItems,
    ...moduleItems,
    ...accountItems,
];

/**
 * Icon component for a page key — exact match first, then child items,
 * then the nearest parent key (`pos.sales.create` → `pos.sales`).
 * Returns null when nothing matches (header just shows the title).
 */
export function navIconFor(activeKey, menuSections = null) {
    if (!activeKey) return null;
    const pools = menuSections
        ? menuSections.flatMap((s) => s.items ?? [])
        : allNavItems;
    const flat = pools.flatMap((i) => [i, ...(i.children ?? [])]);

    let key = navOwnerKey(activeKey);
    while (key) {
        const hit = flat.find((i) => i.key === key);
        if (hit?.icon) return hit.icon;
        key = key.includes('.') ? key.slice(0, key.lastIndexOf('.')) : null;
    }
    return null;
}
