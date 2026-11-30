import React, { useState, useEffect, Suspense, lazy } from 'react';
import axios from 'axios';
import { Layout, KpiCard, Button, LeaveCalendar, LineChart, DateRangePicker, useCurrencyFormatter, useCompanySettings, useDateFormatter, DataTable, WorldClock, useT } from './shared';
import { modulePages } from '../moduleRegistry';
import { useEnabledModules } from '../navigation/enabledModules';
import { isHrmKey } from '../navigation/adminNavigation';
import { DollarSign, CreditCard, Users, TrendingUp, Building2, Receipt, UserCheck, Gift, MinusCircle, Wallet, Activity, Video, Bell, Package, ChevronRight } from 'lucide-react';
import { TypeBadge } from '../modules/hrmbot/meetings/components/meetingStatus.jsx';

const namedLazy = (loader, name) => lazy(() => loader().then((m) => ({ default: m[name] })));

const DepartmentPage = namedLazy(() => import('../modules/hrmbot/department'), 'DepartmentPage');
const UserPage = namedLazy(() => import('../modules/user'), 'UserPage');
const RolePage = namedLazy(() => import('../modules/role'), 'RolePage');
const PermissionsTabbedPage = namedLazy(() => import('../modules/permission'), 'PermissionsTabbedPage');
const EmployeePage = namedLazy(() => import('../modules/hrmbot/employee'), 'EmployeePage');
const EmployeeAddPage = namedLazy(() => import('../modules/hrmbot/employee'), 'EmployeeAddPage');
const EmployeeEditPage = namedLazy(() => import('../modules/hrmbot/employee'), 'EmployeeEditPage');
const CurrencyPage = namedLazy(() => import('../modules/currency'), 'CurrencyPage');
const SettingsTabbedPage = namedLazy(() => import('../modules/settings'), 'SettingsTabbedPage');
const CompanyPage = namedLazy(() => import('../modules/company'), 'CompanyPage');
const CompanyFormPage = namedLazy(() => import('../modules/company'), 'CompanyFormPage');
const BranchesPage = namedLazy(() => import('../modules/branches'), 'BranchesPage');
const BranchFormPage = namedLazy(() => import('../modules/branches'), 'BranchFormPage');
const PayrollPeriodPage = namedLazy(() => import('../modules/hrmbot/payroll_period'), 'PayrollPeriodPage');
const AllowancePage = namedLazy(() => import('../modules/hrmbot/allowance'), 'AllowancePage');
const DeductionPage = namedLazy(() => import('../modules/hrmbot/deduction'), 'DeductionPage');
const LeavePage = namedLazy(() => import('../modules/hrmbot/leave'), 'LeavePage');
const WeeklyPlanPage = namedLazy(() => import('../modules/hrmbot/weekly_plan'), 'WeeklyPlanPage');
const WeeklyPlanFormPage = namedLazy(() => import('../modules/hrmbot/weekly_plan'), 'WeeklyPlanFormPage');
const WeeklyPlanViewPage = namedLazy(() => import('../modules/hrmbot/weekly_plan'), 'WeeklyPlanViewPage');
const WeeklyPlanChangesPage = namedLazy(() => import('../modules/hrmbot/weekly_plan'), 'WeeklyPlanChangesPage');
const DeliveryPage = namedLazy(() => import('../modules/hrmbot/delivery'), 'DeliveryPage');
const DeliveryFormPage = namedLazy(() => import('../modules/hrmbot/delivery'), 'DeliveryFormPage');
const DeliveryViewPage = namedLazy(() => import('../modules/hrmbot/delivery'), 'DeliveryViewPage');
const DocumentsTabbedPage = namedLazy(() => import('../modules/hrmbot/document'), 'DocumentsTabbedPage');
const DocumentReviewPage = namedLazy(() => import('../modules/hrmbot/document'), 'DocumentReviewPage');
const DocumentViewPage = namedLazy(() => import('../modules/hrmbot/document'), 'DocumentViewPage');
const MarketingTeamPage = namedLazy(() => import('../modules/hrmbot/marketing_team'), 'MarketingTeamPage');
const PayslipPage = namedLazy(() => import('../modules/hrmbot/payslip'), 'PayslipPage');
const PayslipFormPage = namedLazy(() => import('../modules/hrmbot/payslip'), 'PayslipFormPage');
const PayslipViewPage = namedLazy(() => import('../modules/hrmbot/payslip'), 'PayslipViewPage');
const AttendancePage = namedLazy(() => import('../modules/hrmbot/attendance'), 'AttendancePage');
const ReportsTabbedPage = namedLazy(() => import('../modules/hrmbot/reports'), 'ReportsTabbedPage');
const AuditTrailPage = namedLazy(() => import('../modules/hrmbot/reports'), 'AuditTrailPage');
const ActivitiesTabbedPage = namedLazy(() => import('../modules/hrmbot/activities'), 'ActivitiesTabbedPage');
const ActivityFormPage = namedLazy(() => import('../modules/hrmbot/activities'), 'ActivityFormPage');
const ActivityViewPage = namedLazy(() => import('../modules/hrmbot/activities'), 'ActivityViewPage');
const MeetingPage = namedLazy(() => import('../modules/hrmbot/meetings'), 'MeetingPage');
const MeetingFormPage = namedLazy(() => import('../modules/hrmbot/meetings'), 'MeetingFormPage');
const MeetingViewPage = namedLazy(() => import('../modules/hrmbot/meetings'), 'MeetingViewPage');
const NotificationsPage = namedLazy(() => import('./shared'), 'NotificationsPage');
const AdvanceSalaryPage = namedLazy(() => import('../modules/hrmbot/advance_salary'), 'AdvanceSalaryPage');
const PosHomePage = namedLazy(() => import('../modules/posbot/home'), 'PosHomePage');
const ChatPage = namedLazy(() => import('../modules/chat'), 'ChatPage');
const PosTerminalPage = namedLazy(() => import('../modules/posbot/pos'), 'PosTerminalPage');
const ProductsPage = namedLazy(() => import('../modules/posbot/products'), 'ProductsPage');
const CreateProductPage = namedLazy(() => import('../modules/posbot/products'), 'CreateProductPage');
const EditProductPage = namedLazy(() => import('../modules/posbot/products'), 'EditProductPage');
const ViewProductPage = namedLazy(() => import('../modules/posbot/products'), 'ViewProductPage');
const OpeningStockPage = namedLazy(() => import('../modules/posbot/products'), 'OpeningStockPage');
const SalesPage = namedLazy(() => import('../modules/posbot/sales'), 'SalesPage');
const CreateSalePage = namedLazy(() => import('../modules/posbot/sales'), 'CreateSalePage');
const ViewSalePage = namedLazy(() => import('../modules/posbot/sales'), 'ViewSalePage');
const CreateSalesReturnPage = namedLazy(() => import('../modules/posbot/sales_returns'), 'CreateSalesReturnPage');
const ViewSalesReturnPage = namedLazy(() => import('../modules/posbot/sales_returns'), 'ViewSalesReturnPage');
const QuotationsPage = namedLazy(() => import('../modules/posbot/quotations'), 'QuotationsPage');
const CreateQuotationPage = namedLazy(() => import('../modules/posbot/quotations'), 'CreateQuotationPage');
const ViewQuotationPage = namedLazy(() => import('../modules/posbot/quotations'), 'ViewQuotationPage');
const ProformasPage = namedLazy(() => import('../modules/posbot/proformas'), 'ProformasPage');
const CreateProformaPage = namedLazy(() => import('../modules/posbot/proformas'), 'CreateProformaPage');
const ViewProformaPage = namedLazy(() => import('../modules/posbot/proformas'), 'ViewProformaPage');
const PurchasesPage = namedLazy(() => import('../modules/posbot/purchases'), 'PurchasesPage');
const CreatePurchaseOrderPage = namedLazy(() => import('../modules/posbot/purchases'), 'CreatePurchaseOrderPage');
const ViewPurchaseOrderPage = namedLazy(() => import('../modules/posbot/purchases'), 'ViewPurchaseOrderPage');
const ViewCompletedPurchasePage = namedLazy(() => import('../modules/posbot/purchases'), 'ViewCompletedPurchasePage');
const ReceivePurchaseOrderPage = namedLazy(() => import('../modules/posbot/purchases'), 'ReceivePurchaseOrderPage');
const GoodsReceivedNotesPage = namedLazy(() => import('../modules/posbot/purchases'), 'GoodsReceivedNotesPage');
const ViewGrnPage = namedLazy(() => import('../modules/posbot/purchases'), 'ViewGrnPage');
const StockTransfersPage = namedLazy(() => import('../modules/posbot/stock_transfer'), 'StockTransfersPage');
const CreateStockTransferPage = namedLazy(() => import('../modules/posbot/stock_transfer'), 'CreateStockTransferPage');
const ViewStockTransferPage = namedLazy(() => import('../modules/posbot/stock_transfer'), 'ViewStockTransferPage');
const StockAdjustmentsPage = namedLazy(() => import('../modules/posbot/stock_adjustment'), 'StockAdjustmentsPage');
const StockAdjustmentPage = namedLazy(() => import('../modules/posbot/stock_adjustment'), 'StockAdjustmentPage');
const ViewStockAdjustmentPage = namedLazy(() => import('../modules/posbot/stock_adjustment'), 'ViewStockAdjustmentPage');
const ExpensesPage = namedLazy(() => import('../modules/posbot/expenses'), 'ExpensesPage');
const ExpenseFormPage = namedLazy(() => import('../modules/posbot/expenses'), 'ExpenseFormPage');
const ViewExpensePage = namedLazy(() => import('../modules/posbot/expenses'), 'ViewExpensePage');
const StockMovementPage = namedLazy(() => import('../modules/posbot/stock_movement'), 'StockMovementPage');
const SupplierPage = namedLazy(() => import('../modules/posbot/supplier'), 'SupplierPage');
const CreateSupplierPage = namedLazy(() => import('../modules/posbot/supplier'), 'CreateSupplierPage');
const EditSupplierPage = namedLazy(() => import('../modules/posbot/supplier'), 'EditSupplierPage');
const CustomersPage = namedLazy(() => import('../modules/posbot/customers'), 'CustomersPage');
const CreateCustomerPage = namedLazy(() => import('../modules/posbot/customers'), 'CreateCustomerPage');
const EditCustomerPage = namedLazy(() => import('../modules/posbot/customers'), 'EditCustomerPage');
const PosReportsTabbedPage = namedLazy(() => import('../modules/posbot/reports'), 'PosReportsTabbedPage');
// Accounting is a plug-and-play module — its page loader comes from the
// module registry, so removing Modules/Accounting unmounts it cleanly.
const AccountingTabbedPage = modulePages.accounting
    ? namedLazy(modulePages.accounting, 'AccountingTabbedPage')
    : null;
// CRM is a plug-and-play module — same registry mount as Accounting.
const CrmTabbedPage = modulePages.crm
    ? namedLazy(modulePages.crm, 'CrmTabbedPage')
    : null;
// Loyalty & Promotions module — same registry mount pattern.
const LoyaltyPromotionsTabbedPage = modulePages['loyalty.promotions']
    ? namedLazy(modulePages['loyalty.promotions'], 'LoyaltyPromotionsTabbedPage')
    : null;
// Backup is a plug-and-play module — same registry mount as Accounting/CRM.
const BackupPage = modulePages.backup
    ? namedLazy(modulePages.backup, 'BackupPage')
    : null;
// Assets module — same registry mount pattern.
const AssetsTabbedPage = modulePages.assets
    ? namedLazy(modulePages.assets, 'AssetsTabbedPage')
    : null;
// Labels module — same registry mount pattern.
const LabelsTabbedPage = modulePages['pos.labels']
    ? namedLazy(modulePages['pos.labels'], 'LabelsTabbedPage')
    : null;
// Notifications module — same registry mount pattern. Key is namespaced
// ('notifications.center') because core 'notifications' is the bell page.
const NotificationsTabbedPage = modulePages['notifications.center']
    ? namedLazy(modulePages['notifications.center'], 'NotificationsTabbedPage')
    : null;
// Repair module — same registry mount pattern.
const RepairTabbedPage = modulePages['repair.center']
    ? namedLazy(modulePages['repair.center'], 'RepairTabbedPage')
    : null;
// System Monitor module — same registry mount pattern.
const SystemMonitorPage = modulePages['system.monitor']
    ? namedLazy(modulePages['system.monitor'], 'SystemMonitorPage')
    : null;
// Superadmin module — same registry mount pattern.
const SuperadminTabbedPage = modulePages.superadmin
    ? namedLazy(modulePages.superadmin, 'SuperadminTabbedPage')
    : null;
const MySubscriptionPage = modulePages['my.subscription']
    ? namedLazy(modulePages['my.subscription'], 'MySubscriptionPage')
    : null;
// Assistant module — same registry mount pattern.
const AssistantPage = modulePages.assistant
    ? namedLazy(modulePages.assistant, 'AssistantPage')
    : null;
const CustomerDetailPage = namedLazy(() => import('../modules/posbot/reports'), 'CustomerDetailPage');
const SupplierDetailPage = namedLazy(() => import('../modules/posbot/reports'), 'SupplierDetailPage');
const RecycleBinPage = namedLazy(() => import('../modules/posbot/trash'), 'RecycleBinPage');
const AdminProfile = namedLazy(() => import('../modules/admin/AdminProfile'), 'default');
const PlaceholderPage = namedLazy(() => import('../modules/admin/PlaceholderPage'), 'default');
const DocumentationPage = namedLazy(() => import('../modules/admin/DocumentationPage'), 'default');
const SystemUpdatesPage = namedLazy(() => import('../modules/admin/SystemUpdatesPage'), 'default');

function PageLoader() {
    const t = useT();
    return (
        <div className="flex items-center justify-center py-24">
            <div className="text-gray-400 text-sm">{t('Loading...')}</div>
        </div>
    );
}

const navKeyFromUrl = () => {
    const segment = window.location.pathname.slice(window.location.pathname.lastIndexOf('/') + 1);
    return segment || window.location.hash.replace('#', '');
};

const ModuleUnavailable = () => {
    const t = useT();
    return (
        <div className="flex flex-col items-center justify-center py-24 text-center">
            <Package className="h-10 w-10 text-slate-300 dark:text-slate-600 mb-3" />
            <p className="text-sm text-slate-500 dark:text-slate-400">{t("This module isn't installed or enabled.")}</p>
        </div>
    );
};

export default function Dashboard({ user, onLogout }) {
    const t = useT();
    const [activeKey, setActiveKey] = useState(() => {
        return navKeyFromUrl() || 'home';
    });
    const [editingEmployeeId, setEditingEmployeeId] = useState(null);
    const [editingCompany, setEditingCompany] = useState(null);
    const [editingBranch, setEditingBranch] = useState(null);
    const [editingPayslipId, setEditingPayslipId] = useState(null);
    const [viewingPayslipId, setViewingPayslipId] = useState(null);
    const [editingWeeklyPlanId, setEditingWeeklyPlanId] = useState(null);
    const [viewingWeeklyPlanId, setViewingWeeklyPlanId] = useState(null);
    const [changesWeeklyPlanId, setChangesWeeklyPlanId] = useState(null);
    const [editingDeliveryId, setEditingDeliveryId] = useState(null);
    const [viewingDeliveryId, setViewingDeliveryId] = useState(null);
    const [reviewingDocumentId, setReviewingDocumentId] = useState(null);
    const [viewingDocumentId, setViewingDocumentId] = useState(null);
    const [editingMeetingId, setEditingMeetingId] = useState(null);
    const [viewingMeetingId, setViewingMeetingId] = useState(null);
    const [upcomingMeetings, setUpcomingMeetings] = useState([]);
    const [editingActivityId, setEditingActivityId] = useState(null);
    const [viewingActivityId, setViewingActivityId] = useState(null);
    const [editingSupplierId, setEditingSupplierId] = useState(null);
    const [editingCustomerId, setEditingCustomerId] = useState(null);
    const [editingProductId, setEditingProductId] = useState(null);
    const [viewingProductId, setViewingProductId] = useState(null);
    const [openingStockProduct, setOpeningStockProduct] = useState(null);
    const [stockMovementProductId, setStockMovementProductId] = useState(null);
    const [editingPurchaseOrderId, setEditingPurchaseOrderId] = useState(null);
    const [viewingPurchaseOrderId, setViewingPurchaseOrderId] = useState(null);
    const [viewingCompletedPurchaseId, setViewingCompletedPurchaseId] = useState(null);
    const [purchasesInitialTab, setPurchasesInitialTab] = useState('orders');
    const [productsInitialTab, setProductsInitialTab] = useState('all');
    const [attendanceInitialTab, setAttendanceInitialTab] = useState('dashboard');
    const [documentsInitialTab, setDocumentsInitialTab] = useState('documents');
    const [activitiesInitialTab, setActivitiesInitialTab] = useState('activities');
    const [reportsInitialTab, setReportsInitialTab] = useState('payslips');
    const [permissionsInitialTab, setPermissionsInitialTab] = useState('list');
    const [settingsInitialTab, setSettingsInitialTab] = useState('company');
    const [receivingPurchaseOrderId, setReceivingPurchaseOrderId] = useState(null);
    const [viewingGrnId, setViewingGrnId] = useState(null);
    const [editingSaleId, setEditingSaleId] = useState(null);
    const [editingSaleIsDraft, setEditingSaleIsDraft] = useState(false);
    const [viewingSaleId, setViewingSaleId] = useState(null);
    const [returnSaleId, setReturnSaleId] = useState(null);
    const [viewingReturnId, setViewingReturnId] = useState(null);
    const [viewingCustomerId, setViewingCustomerId] = useState(null);
    const [viewingSupplierId, setViewingSupplierId] = useState(null);
    const [editingQuotationId, setEditingQuotationId] = useState(null);
    const [viewingQuotationId, setViewingQuotationId] = useState(null);
    const [editingProformaId, setEditingProformaId] = useState(null);
    const [viewingProformaId, setViewingProformaId] = useState(null);
    const [editingTransferId, setEditingTransferId] = useState(null);
    const [viewingTransferId, setViewingTransferId] = useState(null);
    const [editingAdjustmentId, setEditingAdjustmentId] = useState(null);
    const [viewingAdjustmentId, setViewingAdjustmentId] = useState(null);
    const [editingExpenseId, setEditingExpenseId] = useState(null);
    const [viewingExpenseId, setViewingExpenseId] = useState(null);
    const [currentCompanyId, setCurrentCompanyId] = useState(user?.current_company_id || null);
    const enabledModules = useEnabledModules();
    const [currentBranchId, setCurrentBranchId] = useState(null);
    const [branches, setBranches] = useState([]);
    const [hasCompanyAccess, setHasCompanyAccess] = useState(true);
    const companies = user?.companies || [];
    const [dashboardStats, setDashboardStats] = useState(null);
    const [payrollChart, setPayrollChart] = useState([]);
    const [trendsChart, setTrendsChart] = useState([]);
    const [chartLabel, setChartLabel] = useState('');
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const { formatAmount } = useCurrencyFormatter();
    const { formatDate, formatWallTime } = useDateFormatter();
    const { refresh: refreshCompanySettings } = useCompanySettings();

    const renderMoneyValue = (primaryAmount, primaryCode, secondaryAmount, secondaryCode) => {
        const hasPrimary = primaryAmount != null && primaryCode;
        const hasSecondary = secondaryAmount != null && Number(secondaryAmount) > 0 && secondaryCode;

        if (!hasPrimary && !hasSecondary) {
            return '—';
        }

        return (
            <div className="flex flex-col">
                {hasPrimary && (
                    <span>{formatAmount(primaryAmount)} {primaryCode}</span>
                )}
                {hasSecondary && (
                    <span className="text-sm font-semibold text-gray-500 dark:text-slate-400">
                        {formatAmount(secondaryAmount)} {secondaryCode}
                    </span>
                )}
            </div>
        );
    };

    // "Total Deductions" already bundles tax_amount, so Gross − Deductions
    // = Net reconciles on the cards; surface the tax portion explicitly.
    const taxSubtitleParts = [];
    if (dashboardStats?.total_tax > 0 && dashboardStats?.currency_code) {
        taxSubtitleParts.push(`${formatAmount(dashboardStats.total_tax)} ${dashboardStats.currency_code}`);
    }
    if (dashboardStats?.total_tax_2 > 0 && dashboardStats?.currency_code_2) {
        taxSubtitleParts.push(`${formatAmount(dashboardStats.total_tax_2)} ${dashboardStats.currency_code_2}`);
    }
    const taxSubtitle = taxSubtitleParts.length
        ? t('Includes {amount} tax', { amount: taxSubtitleParts.join(' + ') })
        : null;

    // KPI deltas — the default window is the current month (→ "vs last
    // month"); an explicit range compares to the equal window before it.
    // Headcount/department cards get none: they're snapshot totals, not
    // period flows, so a % on them would be invented, not measured.
    const deltas = dashboardStats?.deltas ?? {};
    const deltaLabel = (dateRange.start && dateRange.end) ? t('vs prior period') : t('vs last month');

    useEffect(() => {
        const fetchWidgets = () => {
            const params = {};
            if (dateRange.start && dateRange.end) {
                params.start_date = dateRange.start;
                params.end_date = dateRange.end;
            }
            axios.get('api/dashboard/stats', { params }).then((res) => {
                setDashboardStats(res.data.data);
            }).catch((err) => { console.error('Dashboard stats error:', err?.response?.data); });
            axios.get('api/dashboard/payroll-overview', { params }).then((res) => {
                setPayrollChart(res.data.data || []);
                setTrendsChart(res.data.trends || []);
                setChartLabel(res.data.label || '');
            }).catch((err) => { console.error('Payroll overview error:', err?.response?.data); });
            axios.get('api/meetings', { params: { view: 'upcoming', sort: 'meeting_date', dir: 'asc', per_page: 5 } }).then((res) => {
                setUpcomingMeetings(res.data.data || []);
            }).catch(() => setUpcomingMeetings([]));
        };
        fetchWidgets();
        // Live refresh — window event keeps this component unsubscribed
        // from the tick context, so the page tree isn't re-rendered.
        window.addEventListener('app:live-refresh', fetchWidgets);
        return () => window.removeEventListener('app:live-refresh', fetchWidgets);
    }, [currentCompanyId, dateRange.start, dateRange.end]);

    useEffect(() => {
        if (currentCompanyId) {
            localStorage.setItem('current_company_id', String(currentCompanyId));
        }
    }, [currentCompanyId]);

    // Sync activeKey -> URL path (e.g. /pay/pos.sales)
    useEffect(() => {
        if (navKeyFromUrl() !== activeKey) {
            window.history.pushState(null, '', encodeURIComponent(activeKey));
        }
    }, [activeKey]);

    // Listen for popstate (back/forward, manual URL, new tab)
    useEffect(() => {
        const onPopState = () => {
            setActiveKey(navKeyFromUrl() || 'home');
        };
        window.addEventListener('popstate', onPopState);
        return () => window.removeEventListener('popstate', onPopState);
    }, []);

    // System Monitor presence heartbeat — reports the active page on every
    // navigation and refreshes the presence row each minute while the tab is
    // open. No-op when the module isn't enabled; the endpoint is
    // permission-free by design (it feeds the page admins watch).
    useEffect(() => {
        if (!(enabledModules || []).includes('SystemMonitor')) return undefined;
        const pulse = () => {
            if (document.hidden) return;
            axios.post('system-monitor/api/pulse', { page: activeKey }).catch(() => {});
        };
        pulse();
        const id = setInterval(pulse, 60000);
        return () => clearInterval(id);
    }, [activeKey, enabledModules]);

    const navigate = (key) => {
        setActiveKey(key);
    };

    const handleSwitchCompany = async (companyId) => {
        try {
            await axios.post(`api/company/switch/${companyId}`);
            // Re-pull the company context — currency, precision, timezone,
            // date format etc. are per-company and the provider only fetched
            // once at mount. Without this the UI keeps the OLD company's
            // settings until a reload (which the mobile shell can't do).
            await refreshCompanySettings();
            setCurrentCompanyId(companyId);
            // Keep the shared user object in step (app.jsx boot-restore
            // mutates it the same way) — a remount re-derives the switched
            // company rather than the stale boot-time session value.
            if (user) user.current_company_id = companyId;
            setCurrentBranchId(null);
            setBranches([]);
            setActiveKey('home');
        } catch (err) {
            console.error('Failed to switch company', err);
        }
    };

    const handleSwitchBranch = async (branchId) => {
        if (!branchId) {
            try {
                await axios.post('api/branch/clear');
                setCurrentBranchId(null);
            } catch (err) {
                console.error('Failed to clear branch filter', err);
            }
            return;
        }
        try {
            await axios.post(`api/branch/switch/${branchId}`);
            setCurrentBranchId(branchId);
        } catch (err) {
            console.error('Failed to switch branch', err);
        }
    };

    useEffect(() => {
        if (!currentCompanyId) return;
        axios.get('api/branches/accessible')
            .then((res) => {
                const list = res.data.data || [];
                setBranches(list);
                setHasCompanyAccess(res.data.has_company_access !== false);
                axios.get('api/branch/current').then((r) => {
                    const current = r.data.data;
                    setCurrentBranchId(current ? current.id : null);
                }).catch(() => setCurrentBranchId(null));
            })
            .catch(() => {
                setBranches([]);
                setHasCompanyAccess(true);
            });
    }, [currentCompanyId]);

    const pageTitle =
        activeKey === 'chat'
            ? 'Chat'
            : activeKey === 'department'
            ? 'Departments'
            : activeKey === 'users'
            ? 'Users'
            : activeKey === 'roles'
            ? 'Roles'
            : activeKey === 'permissions'
            ? 'Permission List'
            : activeKey === 'permissions.assign'
            ? 'Assign Permissions'
            : activeKey === 'employee'
            ? 'Employees'
            : activeKey === 'employee.add'
            ? 'Add Employee'
            : activeKey === 'employee.edit'
            ? 'Edit Employee'
            : activeKey === 'currency'
            ? 'Currencies'
            : activeKey === 'settings'
            ? 'Settings'
            : activeKey === 'settings.general'
            ? 'General Settings'
            : activeKey === 'companies'
            ? 'Companies'
            : activeKey === 'companies.add'
            ? 'Add Company'
            : activeKey === 'companies.edit'
            ? 'Edit Company'
            : activeKey === 'branches'
            ? 'Branches'
            : activeKey === 'branches.add'
            ? 'Add Branch'
            : activeKey === 'branches.edit'
            ? 'Edit Branch'
            : activeKey === 'payroll_period'
            ? 'Payroll Period'
            : activeKey === 'allowance'
            ? 'Allowance'
            : activeKey === 'deduction'
            ? 'Deduction'
            : activeKey === 'leave'
            ? 'Leave Management'
            : activeKey === 'weekly_plan'
            ? 'Weekly Plan'
            : activeKey === 'weekly_plan.add'
            ? 'New Weekly Plan'
            : activeKey === 'weekly_plan.edit'
            ? 'Edit Weekly Plan'
            : activeKey === 'weekly_plan.view'
            ? 'View Weekly Plan'
            : activeKey === 'weekly_plan.changes'
            ? 'Tracked Changes'
            : activeKey === 'delivery'
            ? 'Delivery Management'
            : activeKey === 'delivery.add'
            ? 'New Delivery'
            : activeKey === 'delivery.edit'
            ? 'Edit Delivery'
            : activeKey === 'delivery.view'
            ? 'View Delivery'
            : activeKey === 'documents'
            ? 'Document Management'
            : activeKey === 'document_types'
            ? 'Document Types'
            : activeKey === 'documents.review'
            ? 'Review Document'
            : activeKey === 'documents.view'
            ? 'View Document'
            : activeKey === 'marketing_team'
            ? 'Marketing Team'
            : activeKey === 'payslip'
            ? 'Payslip'
            : activeKey === 'payslip.add'
            ? 'Add Payslip'
            : activeKey === 'payslip.edit'
            ? 'Edit Payslip'
            : activeKey === 'payslip.view'
            ? 'View Payslip'
            : activeKey === 'calendar'
            ? 'Leave Calendar'
            : activeKey === 'attendance'
            ? 'Attendance'
            : activeKey === 'attendance.events'
            ? 'Events Log'
            : activeKey === 'attendance.daily'
            ? 'Daily Summary'
            : activeKey === 'attendance.shifts'
            ? 'Shift Definitions'
            : activeKey === 'attendance.assignments'
            ? 'Shift Assignments'
            : activeKey === 'attendance.holidays'
            ? 'Holidays'
            : activeKey === 'attendance.exceptions'
            ? 'Attendance Exceptions'
            : activeKey === 'attendance.corrections'
            ? 'Attendance Corrections'
            : activeKey === 'attendance.locations'
            ? 'Attendance Locations'
            : activeKey === 'attendance.devices'
            ? 'Attendance Devices'
            : activeKey === 'attendance.timesheets'
            ? 'Timesheets'
            : activeKey === 'reports.payslips'
            ? 'Payslip Reports'
            : activeKey === 'reports.leave'
            ? 'Leave Reports'
            : activeKey === 'reports.weekly_plan'
            ? 'Weekly Plan Reports'
            : activeKey === 'reports.allowance'
            ? 'Allowance Reports'
            : activeKey === 'reports.deduction'
            ? 'Deduction Reports'
            : activeKey === 'reports.salary_distribution'
            ? 'Salary Distribution Reports'
            : activeKey === 'reports.audit_trail'
            ? 'Audit Trail'
            : activeKey === 'activities'
            ? 'Activities'
            : activeKey === 'activities.add'
            ? 'New Activity'
            : activeKey === 'activities.edit'
            ? 'Edit Activity'
            : activeKey === 'activities.view'
            ? 'View Activity'
            : activeKey === 'activities.badges'
            ? 'Activity Badges'
            : activeKey === 'meetings'
            ? 'Meetings'
            : activeKey === 'meetings.add'
            ? 'New Meeting'
            : activeKey === 'meetings.edit'
            ? 'Edit Meeting'
            : activeKey === 'meetings.view'
            ? 'View Meeting'
            : activeKey === 'notifications'
            ? 'Notifications'
            : activeKey === 'pos.products.create'
            ? 'Create Product'
            : activeKey === 'pos.products.all'
            ? 'All Products'
            : activeKey === 'pos.products.category'
            ? 'Product Categories'
            : activeKey === 'pos.products.brand'
            ? 'Product Brands'
            : activeKey === 'pos.products.variation'
            ? 'Product Variations'
            : activeKey === 'pos.products.units'
            ? 'Product Units'
            : activeKey === 'pos.products.warranty'
            ? 'Product Warranties'
            : activeKey === 'pos.products.tax'
            ? 'Tax Rates'
            : activeKey === 'pos.products.import'
            ? 'Import Products'
            : activeKey === 'pos.products.import_stock'
            ? 'Import Opening Stock'
            : activeKey === 'pos.products'
            ? 'Products'
            : activeKey === 'pos.sales'
            ? 'Sales'
            : activeKey === 'pos.sales.create'
            ? 'New Sale'
            : activeKey === 'pos.sales.create_draft'
            ? 'New Draft Sale'
            : activeKey === 'pos.sales.view'
            ? 'View Sale'
            : activeKey === 'pos.purchases'
            ? 'Purchase Orders'
            : activeKey === 'pos.purchases.create'
            ? 'Create Purchase Order'
            : activeKey === 'pos.purchases.view'
            ? 'View Purchase Order'
            : activeKey === 'pos.purchases.edit'
            ? 'Edit Purchase Order'
            : activeKey === 'pos.purchases.receive'
            ? 'Goods Receiving Entry (GRN)'
            : activeKey === 'pos.grns'
            ? 'Goods Received Notes'
            : activeKey === 'pos.grns.view'
            ? 'View GRN'
            : activeKey === 'pos.stock_transfer'
            ? 'Stock Transfer'
            : activeKey === 'pos.stock_transfer.create'
            ? 'New Stock Transfer'
            : activeKey === 'pos.stock_transfer.view'
            ? 'View Stock Transfer'
            : activeKey === 'pos.stock_transfer.edit'
            ? 'Edit Stock Transfer'
            : activeKey === 'pos.stock_adjustments'
            ? 'Stock Adjustments'
            : activeKey === 'pos.stock_adjustment.create'
            ? 'New Stock Adjustment'
            : activeKey === 'pos.stock_adjustment.edit'
            ? 'Edit Stock Adjustment'
            : activeKey === 'pos.stock_adjustment.view'
            ? 'View Stock Adjustment'
            : activeKey === 'pos.expenses'
            ? 'Expenses'
            : activeKey === 'pos.expenses.create'
            ? 'New Expense'
            : activeKey === 'pos.expenses.edit'
            ? 'Edit Expense'
            : activeKey === 'pos.expenses.view'
            ? 'View Expense'
            : activeKey === 'pos.proformas'
            ? 'Proforma Invoices'
            : activeKey === 'pos.proformas.create'
            ? 'New Proforma'
            : activeKey === 'pos.proformas.edit'
            ? 'Edit Proforma'
            : activeKey === 'pos.proformas.view'
            ? 'View Proforma'
            : activeKey === 'pos.stock_movement'
            ? 'Stock Movement'
            : activeKey === 'pos.suppliers'
            ? 'Suppliers'
            : activeKey === 'pos.customers'
            ? 'Customers'
            : activeKey === 'pos.reports'
            ? 'POS Reports'
            : activeKey === 'pos.labels'
            ? 'Print Labels'
            : activeKey === 'pos.trash'
            ? 'Recycle Bin'
            : activeKey === 'pos.reports.customer.detail'
            ? 'Customer Detail'
            : activeKey === 'pos.reports.supplier.detail'
            ? 'Supplier Detail'
            : activeKey === 'pos.terminal'
            ? 'POS Terminal'
            : activeKey === 'pos.home'
            ? 'POS Dashboard'
            : activeKey === 'home'
            ? 'Home'
            : activeKey === 'advance_salary'
            ? 'Advance Salary Requests'
            : activeKey === 'admin_profile'
            ? 'My Profile'
            : activeKey === 'superadmin'
            ? 'Superadmin'
            : activeKey === 'my.subscription'
            ? 'My Subscription'
            : activeKey === 'system.monitor'
            ? 'System Monitor'
            : activeKey === 'assistant'
            ? 'AI Assistant'
            : activeKey === 'system.updates'
            ? 'System Updates'
            : activeKey === 'documentation'
            ? 'Documentation'
            : 'Dashboard';

    const renderContent = () => {
        // Core HRM feature gated like a plug-in module — nav hides the
        // items, this stops stale keys/direct URLs reaching HR pages.
        if (isHrmKey(activeKey) && !(enabledModules?.includes('HRM'))) {
            return <ModuleUnavailable />;
        }

        if (activeKey === 'admin_profile') {
            return <AdminProfile user={user} />;
        }

        if (activeKey === 'chat') {
            return <ChatPage onBack={() => setActiveKey('home')} />;
        }

        if (activeKey === 'home' || activeKey === 'pos.home') {
            const canViewDashboard = (user?.permissions || []).includes('pos_dashboard.view');
            return canViewDashboard ? <PosHomePage /> : <WorldClock />;
        }

        if (activeKey === 'pos.terminal') {
            return <PosTerminalPage onBack={() => setActiveKey('pos.home')} onViewSale={(saleId) => { setViewingSaleId(saleId); setActiveKey('pos.sales.view'); }} user={user} />;
        }

        if (activeKey === 'pos.products' || activeKey === 'pos.products.all' || activeKey === 'pos.products.category' || activeKey === 'pos.products.brand' || activeKey === 'pos.products.variation' || activeKey === 'pos.products.units' || activeKey === 'pos.products.warranty' || activeKey === 'pos.products.tax' || activeKey === 'pos.products.import' || activeKey === 'pos.products.import_stock') {
            const tabMap = {
                'pos.products': productsInitialTab,
                'pos.products.all': 'all',
                'pos.products.category': 'category',
                'pos.products.brand': 'brand',
                'pos.products.variation': 'variation',
                'pos.products.units': 'units',
                'pos.products.warranty': 'warranty',
                'pos.products.tax': 'tax',
                'pos.products.import': 'import',
                'pos.products.import_stock': 'import_stock',
            };
            const tab = tabMap[activeKey] || 'all';
            return <ProductsPage
                initialTab={tab}
                onAdd={() => {
                    setProductsInitialTab('all');
                    setActiveKey('pos.products.create');
                }}
                onEdit={(product) => {
                    setEditingProductId(product.id);
                    setProductsInitialTab('all');
                    setActiveKey('pos.products.edit');
                }}
                onView={(product) => {
                    setViewingProductId(product.id);
                    setProductsInitialTab('all');
                    setActiveKey('pos.products.view');
                }}
                onOpeningStock={(product) => {
                    setOpeningStockProduct(product);
                    setProductsInitialTab('all');
                    setActiveKey('pos.products.opening-stock');
                }}
                onStockMovement={(product) => {
                    setStockMovementProductId(product.id);
                    setActiveKey('pos.stock_movement');
                }}
                permissions={user?.permissions || []}
            />;
        }

        if (activeKey === 'pos.products.create') {
            return <CreateProductPage onCancel={() => {
                setProductsInitialTab('all');
                setActiveKey('pos.products');
            }} />;
        }

        if (activeKey === 'pos.products.edit') {
            return <EditProductPage
                productId={editingProductId}
                onCancel={() => {
                    setProductsInitialTab('all');
                    setActiveKey('pos.products');
                }}
            />;
        }

        if (activeKey === 'pos.products.view') {
            return <ViewProductPage
                productId={viewingProductId}
                onCancel={() => {
                    setProductsInitialTab('all');
                    setActiveKey('pos.products');
                }}
                onEdit={(product) => {
                    setEditingProductId(product.id);
                    setActiveKey('pos.products.edit');
                }}
            />;
        }

        if (activeKey === 'pos.products.opening-stock') {
            return <OpeningStockPage
                product={openingStockProduct}
                onCancel={() => {
                    setProductsInitialTab('all');
                    setActiveKey('pos.products');
                }}
            />;
        }


        if (activeKey === 'pos.sales') {
            return <SalesPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.sales.create')}
                onAddDraft={() => setActiveKey('pos.sales.create_draft')}
                onView={(sale) => {
                    setViewingSaleId(sale.id);
                    setActiveKey('pos.sales.view');
                }}
                onEdit={(sale) => {
                    setEditingSaleId(sale.id);
                    setEditingSaleIsDraft(sale.status === 'DRAFT');
                    setActiveKey('pos.sales.edit');
                }}
                onConvertToQuotation={(quotationId) => {
                    setViewingQuotationId(quotationId);
                    setActiveKey('pos.quotations.view');
                }}
                onMakeProforma={(proformaId) => {
                    setViewingProformaId(proformaId);
                    setActiveKey('pos.proformas.view');
                }}
                onReturn={(sale) => {
                    setReturnSaleId(sale.id);
                    setActiveKey('pos.sales_returns.create');
                }}
                onReturnView={(ret) => {
                    setViewingReturnId(ret.id);
                    setActiveKey('pos.sales_returns.view');
                }}
                onReturnCreate={() => {
                    setReturnSaleId(null);
                    setActiveKey('pos.sales_returns.create');
                }}
                onProformaAdd={() => setActiveKey('pos.proformas.create')}
                onProformaView={(p) => {
                    setViewingProformaId(p.id);
                    setActiveKey('pos.proformas.view');
                }}
                onProformaEdit={(p) => {
                    setEditingProformaId(p.id);
                    setActiveKey('pos.proformas.edit');
                }}
                onProformaConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.sales.create') {
            return <CreateSalePage
                onCancel={() => setActiveKey('pos.sales')}
                permissions={user?.permissions || []}
            />;
        }

        if (activeKey === 'pos.sales.create_draft') {
            return <CreateSalePage
                draftOnly
                onCancel={() => setActiveKey('pos.sales')}
                permissions={user?.permissions || []}
            />;
        }

        if (activeKey === 'pos.sales.edit') {
            return <CreateSalePage
                saleId={editingSaleId}
                draftOnly={editingSaleIsDraft}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setEditingSaleId(null);
                    setEditingSaleIsDraft(false);
                    setActiveKey('pos.sales');
                }}
            />;
        }

        if (activeKey === 'pos.sales.view') {
            return <ViewSalePage
                saleId={viewingSaleId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingSaleId(null);
                    setActiveKey('pos.sales');
                }}
                onEdit={() => {
                    setEditingSaleId(viewingSaleId);
                    setViewingSaleId(null);
                    setActiveKey('pos.sales.edit');
                }}
            />;
        }

        if (activeKey === 'pos.sales_returns') {
            return <SalesPage
                permissions={user?.permissions || []}
                initialTab="returns"
                onAdd={() => setActiveKey('pos.sales.create')}
                onAddDraft={() => setActiveKey('pos.sales.create_draft')}
                onView={(sale) => {
                    setViewingSaleId(sale.id);
                    setActiveKey('pos.sales.view');
                }}
                onEdit={(sale) => {
                    setEditingSaleId(sale.id);
                    setEditingSaleIsDraft(sale.status === 'DRAFT');
                    setActiveKey('pos.sales.edit');
                }}
                onConvertToQuotation={(quotationId) => {
                    setViewingQuotationId(quotationId);
                    setActiveKey('pos.quotations.view');
                }}
                onMakeProforma={(proformaId) => {
                    setViewingProformaId(proformaId);
                    setActiveKey('pos.proformas.view');
                }}
                onReturn={(sale) => {
                    setReturnSaleId(sale.id);
                    setActiveKey('pos.sales_returns.create');
                }}
                onReturnView={(ret) => {
                    setViewingReturnId(ret.id);
                    setActiveKey('pos.sales_returns.view');
                }}
                onReturnCreate={() => {
                    setReturnSaleId(null);
                    setActiveKey('pos.sales_returns.create');
                }}
                onProformaAdd={() => setActiveKey('pos.proformas.create')}
                onProformaView={(p) => {
                    setViewingProformaId(p.id);
                    setActiveKey('pos.proformas.view');
                }}
                onProformaEdit={(p) => {
                    setEditingProformaId(p.id);
                    setActiveKey('pos.proformas.edit');
                }}
                onProformaConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.sales_returns.create') {
            return <CreateSalesReturnPage
                saleId={returnSaleId}
                onCancel={() => {
                    setReturnSaleId(null);
                    setActiveKey('pos.sales_returns');
                }}
            />;
        }

        if (activeKey === 'pos.sales_returns.view') {
            return <ViewSalesReturnPage
                returnId={viewingReturnId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingReturnId(null);
                    setActiveKey('pos.sales_returns');
                }}
            />;
        }

        if (activeKey === 'pos.quotations') {
            return <QuotationsPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.quotations.create')}
                onView={(q) => {
                    setViewingQuotationId(q.id);
                    setActiveKey('pos.quotations.view');
                }}
                onEdit={(q) => {
                    setEditingQuotationId(q.id);
                    setActiveKey('pos.quotations.edit');
                }}
                onConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.quotations.create') {
            return <CreateQuotationPage
                permissions={user?.permissions || []}
                onCancel={() => setActiveKey('pos.quotations')}
            />;
        }

        if (activeKey === 'pos.quotations.edit') {
            return <CreateQuotationPage
                quotationId={editingQuotationId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setEditingQuotationId(null);
                    setActiveKey('pos.quotations');
                }}
            />;
        }

        if (activeKey === 'pos.quotations.view') {
            return <ViewQuotationPage
                quotationId={viewingQuotationId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingQuotationId(null);
                    setActiveKey('pos.quotations');
                }}
                onEdit={() => {
                    setEditingQuotationId(viewingQuotationId);
                    setViewingQuotationId(null);
                    setActiveKey('pos.quotations.edit');
                }}
                onConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.proformas') {
            return <ProformasPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.proformas.create')}
                onView={(p) => {
                    setViewingProformaId(p.id);
                    setActiveKey('pos.proformas.view');
                }}
                onEdit={(p) => {
                    setEditingProformaId(p.id);
                    setActiveKey('pos.proformas.edit');
                }}
                onConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.proformas.create') {
            return <CreateProformaPage
                permissions={user?.permissions || []}
                onCancel={() => setActiveKey('pos.proformas')}
            />;
        }

        if (activeKey === 'pos.proformas.edit') {
            return <CreateProformaPage
                proformaId={editingProformaId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setEditingProformaId(null);
                    setActiveKey('pos.proformas');
                }}
            />;
        }

        if (activeKey === 'pos.proformas.view') {
            return <ViewProformaPage
                proformaId={viewingProformaId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingProformaId(null);
                    setActiveKey('pos.proformas');
                }}
                onEdit={() => {
                    setEditingProformaId(viewingProformaId);
                    setViewingProformaId(null);
                    setActiveKey('pos.proformas.edit');
                }}
                onConvert={(saleId) => {
                    setViewingSaleId(saleId);
                    setActiveKey('pos.sales.view');
                }}
            />;
        }

        if (activeKey === 'pos.purchases') {
            return <PurchasesPage
                permissions={user?.permissions || []}
                initialTab={purchasesInitialTab}
                onAdd={() => setActiveKey('pos.purchases.create')}
                onView={(po) => {
                    setViewingPurchaseOrderId(po.id);
                    setPurchasesInitialTab('orders');
                    setActiveKey('pos.purchases.view');
                }}
                onViewCompleted={(po) => {
                    setViewingCompletedPurchaseId(po.id);
                    setPurchasesInitialTab('completed');
                    setActiveKey('pos.purchases.completed_view');
                }}
                onEdit={(po) => {
                    setEditingPurchaseOrderId(po.id);
                    setActiveKey('pos.purchases.edit');
                }}
            />;
        }

        if (activeKey === 'pos.purchases.create') {
            return <CreatePurchaseOrderPage
                onCancel={() => setActiveKey('pos.purchases')}
            />;
        }

        if (activeKey === 'pos.purchases.view') {
            return <ViewPurchaseOrderPage
                purchaseOrderId={viewingPurchaseOrderId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingPurchaseOrderId(null);
                    setActiveKey('pos.purchases');
                }}
                onEdit={() => {
                    setEditingPurchaseOrderId(viewingPurchaseOrderId);
                    setActiveKey('pos.purchases.edit');
                }}
                onReceive={() => {
                    setReceivingPurchaseOrderId(viewingPurchaseOrderId);
                    setActiveKey('pos.purchases.receive');
                }}
            />;
        }

        if (activeKey === 'pos.purchases.completed_view') {
            return <ViewCompletedPurchasePage
                purchaseOrderId={viewingCompletedPurchaseId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingCompletedPurchaseId(null);
                    setPurchasesInitialTab('completed');
                    setActiveKey('pos.purchases');
                }}
                onEdit={() => {
                    setEditingPurchaseOrderId(viewingCompletedPurchaseId);
                    setActiveKey('pos.purchases.edit');
                }}
                onReceive={() => {
                    setReceivingPurchaseOrderId(viewingCompletedPurchaseId);
                    setActiveKey('pos.purchases.receive');
                }}
            />;
        }

        if (activeKey === 'pos.purchases.edit') {
            return <CreatePurchaseOrderPage
                purchaseOrderId={editingPurchaseOrderId}
                onCancel={() => {
                    setEditingPurchaseOrderId(null);
                    setActiveKey('pos.purchases');
                }}
            />;
        }

        if (activeKey === 'pos.purchases.receive') {
            return <ReceivePurchaseOrderPage
                purchaseOrderId={receivingPurchaseOrderId}
                onCancel={() => {
                    setReceivingPurchaseOrderId(null);
                    setActiveKey('pos.purchases');
                }}
                onEdit={(po) => {
                    setEditingPurchaseOrderId(po?.id || receivingPurchaseOrderId);
                    setReceivingPurchaseOrderId(null);
                    setActiveKey('pos.purchases.edit');
                }}
            />;
        }

        if (activeKey === 'pos.grns') {
            return <GoodsReceivedNotesPage
                permissions={user?.permissions || []}
                onView={(grn) => {
                    setViewingGrnId(grn.id);
                    setActiveKey('pos.grns.view');
                }}
            />;
        }

        if (activeKey === 'pos.grns.view') {
            return <ViewGrnPage
                grnId={viewingGrnId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingGrnId(null);
                    setActiveKey('pos.grns');
                }}
            />;
        }

        if (activeKey === 'pos.stock_transfer') {
            return <StockTransfersPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.stock_transfer.create')}
                onView={(transfer) => {
                    setViewingTransferId(transfer.id);
                    setActiveKey('pos.stock_transfer.view');
                }}
                onEdit={(transfer) => {
                    setEditingTransferId(transfer.id);
                    setActiveKey('pos.stock_transfer.edit');
                }}
            />;
        }

        if (activeKey === 'pos.stock_transfer.create') {
            return <CreateStockTransferPage
                onCancel={() => setActiveKey('pos.stock_transfer')}
            />;
        }

        if (activeKey === 'pos.stock_transfer.edit') {
            return <CreateStockTransferPage
                transferId={editingTransferId}
                onCancel={() => {
                    setEditingTransferId(null);
                    setActiveKey('pos.stock_transfer');
                }}
            />;
        }

        if (activeKey === 'pos.stock_transfer.view') {
            return <ViewStockTransferPage
                transferId={viewingTransferId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingTransferId(null);
                    setActiveKey('pos.stock_transfer');
                }}
                onEdit={(transfer) => {
                    setEditingTransferId(transfer.id);
                    setViewingTransferId(null);
                    setActiveKey('pos.stock_transfer.edit');
                }}
            />;
        }

        if (activeKey === 'pos.stock_adjustments') {
            return <StockAdjustmentsPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.stock_adjustment.create')}
                onView={(adjustment) => {
                    setViewingAdjustmentId(adjustment.id);
                    setActiveKey('pos.stock_adjustment.view');
                }}
                onEdit={(adjustment) => {
                    setEditingAdjustmentId(adjustment.id);
                    setActiveKey('pos.stock_adjustment.edit');
                }}
            />;
        }

        if (activeKey === 'pos.stock_adjustment.create') {
            return <StockAdjustmentPage
                onBack={() => setActiveKey('pos.stock_adjustments')}
            />;
        }

        if (activeKey === 'pos.stock_adjustment.edit') {
            return <StockAdjustmentPage
                adjustmentId={editingAdjustmentId}
                onBack={() => {
                    setEditingAdjustmentId(null);
                    setActiveKey('pos.stock_adjustments');
                }}
            />;
        }

        if (activeKey === 'pos.stock_adjustment.view') {
            return <ViewStockAdjustmentPage
                adjustmentId={viewingAdjustmentId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingAdjustmentId(null);
                    setActiveKey('pos.stock_adjustments');
                }}
                onEdit={(adjustment) => {
                    setEditingAdjustmentId(adjustment.id);
                    setViewingAdjustmentId(null);
                    setActiveKey('pos.stock_adjustment.edit');
                }}
            />;
        }

        if (activeKey === 'pos.expenses') {
            return <ExpensesPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.expenses.create')}
                onEdit={(expense) => {
                    setEditingExpenseId(expense.id);
                    setActiveKey('pos.expenses.edit');
                }}
                onView={(expense) => {
                    setViewingExpenseId(expense.id);
                    setActiveKey('pos.expenses.view');
                }}
            />;
        }

        if (activeKey === 'pos.expenses.create') {
            return <ExpenseFormPage
                onBack={() => setActiveKey('pos.expenses')}
            />;
        }

        if (activeKey === 'pos.expenses.edit') {
            return <ExpenseFormPage
                expenseId={editingExpenseId}
                onBack={() => {
                    setEditingExpenseId(null);
                    setActiveKey('pos.expenses');
                }}
            />;
        }

        if (activeKey === 'pos.expenses.view') {
            return <ViewExpensePage
                expenseId={viewingExpenseId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setViewingExpenseId(null);
                    setActiveKey('pos.expenses');
                }}
                onEdit={(expense) => {
                    setEditingExpenseId(expense.id);
                    setViewingExpenseId(null);
                    setActiveKey('pos.expenses.edit');
                }}
            />;
        }

        if (activeKey === 'pos.stock_movement') {
            return <StockMovementPage
                productId={stockMovementProductId}
                onCancel={() => {
                    setStockMovementProductId(null);
                    setActiveKey('pos.products');
                }}
            />;
        }

        if (activeKey === 'pos.suppliers') {
            return <SupplierPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.suppliers.create')}
                onEdit={(sup) => {
                    setEditingSupplierId(sup.id);
                    setActiveKey('pos.suppliers.edit');
                }}
            />;
        }

        if (activeKey === 'pos.suppliers.create') {
            return <CreateSupplierPage onCancel={() => setActiveKey('pos.suppliers')} />;
        }

        if (activeKey === 'pos.suppliers.edit' && editingSupplierId) {
            return <EditSupplierPage
                supplierId={editingSupplierId}
                onCancel={() => {
                    setActiveKey('pos.suppliers');
                    setEditingSupplierId(null);
                }}
            />;
        }

        if (activeKey === 'pos.customers') {
            return <CustomersPage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('pos.customers.create')}
                onEdit={(cust) => {
                    setEditingCustomerId(cust.id);
                    setActiveKey('pos.customers.edit');
                }}
            />;
        }

        if (activeKey === 'pos.customers.create') {
            return <CreateCustomerPage onCancel={() => setActiveKey('pos.customers')} />;
        }

        if (activeKey === 'pos.customers.edit' && editingCustomerId) {
            return <EditCustomerPage
                customerId={editingCustomerId}
                onCancel={() => {
                    setActiveKey('pos.customers');
                    setEditingCustomerId(null);
                }}
            />;
        }

        if (activeKey === 'accounting') {
            // Module absent or disabled → show an unavailable notice.
            if (!AccountingTabbedPage || !(enabledModules?.includes('Accounting'))) {
                return <ModuleUnavailable />;
            }
            return <AccountingTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'crm') {
            if (!CrmTabbedPage || !(enabledModules?.includes('Crm'))) {
                return <ModuleUnavailable />;
            }
            return <CrmTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'loyalty.promotions') {
            if (!LoyaltyPromotionsTabbedPage || !(enabledModules?.includes('LoyaltyPromotions'))) {
                return <ModuleUnavailable />;
            }
            return <LoyaltyPromotionsTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'backup') {
            if (!BackupPage || !(enabledModules?.includes('Backup'))) {
                return <ModuleUnavailable />;
            }
            return <BackupPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'assets') {
            if (!AssetsTabbedPage || !(enabledModules?.includes('Assets'))) {
                return <ModuleUnavailable />;
            }
            return <AssetsTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'pos.labels') {
            if (!LabelsTabbedPage || !(enabledModules?.includes('Labels'))) {
                return <ModuleUnavailable />;
            }
            return <LabelsTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'notifications.center') {
            if (!NotificationsTabbedPage || !(enabledModules?.includes('Notifications'))) {
                return <ModuleUnavailable />;
            }
            return <NotificationsTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'repair.center') {
            if (!RepairTabbedPage || !(enabledModules?.includes('Repair'))) {
                return <ModuleUnavailable />;
            }
            return <RepairTabbedPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'system.monitor') {
            if (!SystemMonitorPage || !(enabledModules?.includes('SystemMonitor'))) {
                return <ModuleUnavailable />;
            }
            return <SystemMonitorPage permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'superadmin') {
            // Platform-owner console — hard-gated on the flag, not just the
            // module being present.
            if (!SuperadminTabbedPage || !(enabledModules?.includes('Superadmin')) || !user?.is_superadmin) {
                return <ModuleUnavailable />;
            }
            return <SuperadminTabbedPage permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'my.subscription') {
            if (!MySubscriptionPage || !(enabledModules?.includes('Superadmin'))) {
                return <ModuleUnavailable />;
            }
            return <MySubscriptionPage permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'assistant') {
            if (!AssistantPage || !(enabledModules?.includes('Assistant'))) {
                return <ModuleUnavailable />;
            }
            return <AssistantPage permissions={user?.permissions || []} user={user} onNavigate={setActiveKey} />;
        }

        if (activeKey === 'system.updates') {
            return <SystemUpdatesPage />;
        }

        if (activeKey === 'documentation') {
            return <DocumentationPage />;
        }

        if (activeKey === 'pos.reports') {
            return <PosReportsTabbedPage
                permissions={user?.permissions || []}
                onViewCustomer={(id) => {
                    setViewingCustomerId(id);
                    setActiveKey('pos.reports.customer.detail');
                }}
                onViewSupplier={(id) => {
                    setViewingSupplierId(id);
                    setActiveKey('pos.reports.supplier.detail');
                }}
            />;
        }

        if (activeKey === 'pos.reports.customer.detail' && viewingCustomerId) {
            return <CustomerDetailPage
                customerId={viewingCustomerId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingCustomerId(null);
                    setActiveKey('pos.reports');
                }}
            />;
        }

        if (activeKey === 'pos.reports.supplier.detail' && viewingSupplierId) {
            return <SupplierDetailPage
                supplierId={viewingSupplierId}
                permissions={user?.permissions || []}
                onCancel={() => {
                    setViewingSupplierId(null);
                    setActiveKey('pos.reports');
                }}
            />;
        }

        if (activeKey === 'pos.trash') {
            return <RecycleBinPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'department') {
            return <DepartmentPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'users') {
            return <UserPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'roles') {
            return <RolePage permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'permissions' || activeKey === 'permissions.assign') {
            const permTab = activeKey === 'permissions.assign' ? 'assign' : permissionsInitialTab;
            return <PermissionsTabbedPage initialTab={permTab} permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'employee') {
            return <EmployeePage
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('employee.add')}
                onEdit={(emp) => {
                    setEditingEmployeeId(emp.id);
                    setActiveKey('employee.edit');
                }}
            />;
        }

        if (activeKey === 'employee.edit' && editingEmployeeId) {
            return <EmployeeEditPage
                employeeId={editingEmployeeId}
                onCancel={() => {
                    setActiveKey('employee');
                    setEditingEmployeeId(null);
                }}
            />;
        }

        if (activeKey === 'employee.add') {
            return <EmployeeAddPage onCancel={() => setActiveKey('employee')} />;
        }

        if (activeKey === 'currency') {
            return <CurrencyPage permissions={user?.permissions || []} user={user} />;
        }

        if (activeKey === 'settings' || activeKey === 'settings.general') {
            const settingsTab = activeKey === 'settings.general' ? 'general' : settingsInitialTab;
            return <SettingsTabbedPage initialTab={settingsTab} user={user} permissions={user?.permissions || []} />;
        }

        if (activeKey === 'companies') {
            return <CompanyPage
                user={user}
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('companies.add')}
                onEdit={(company) => {
                    setEditingCompany(company);
                    setActiveKey('companies.edit');
                }}
            />;
        }

        if (activeKey === 'companies.add') {
            // `companies.create` is platform-reserved — only the platform
            // owner creates businesses (API 403s everyone else anyway).
            if (!user?.is_superadmin) {
                return <CompanyPage
                    user={user}
                    permissions={user?.permissions || []}
                    onEdit={(company) => {
                        setEditingCompany(company);
                        setActiveKey('companies.edit');
                    }}
                />;
            }
            return <CompanyFormPage user={user} onBack={() => setActiveKey('companies')} />;
        }

        if (activeKey === 'companies.edit' && editingCompany) {
            return <CompanyFormPage
                user={user}
                editing={editingCompany}
                onBack={() => {
                    setActiveKey('companies');
                    setEditingCompany(null);
                }}
            />;
        }

        if (activeKey === 'branches') {
            return <BranchesPage
                user={user}
                permissions={user?.permissions || []}
                onAdd={() => setActiveKey('branches.add')}
                onEdit={(branch) => {
                    setEditingBranch(branch);
                    setActiveKey('branches.edit');
                }}
            />;
        }

        if (activeKey === 'branches.add') {
            // Same gate as the Add button — a deep-linked 'branches.add'
            // shouldn't offer a form the API will 403.
            const perms = user?.permissions || [];
            if (!user?.is_superadmin && !perms.includes('branches.create') && !perms.includes('branches.manage')) {
                return <BranchesPage
                    user={user}
                    permissions={perms}
                    onEdit={(branch) => {
                        setEditingBranch(branch);
                        setActiveKey('branches.edit');
                    }}
                />;
            }
            return <BranchFormPage onBack={() => setActiveKey('branches')} />;
        }

        if (activeKey === 'branches.edit' && editingBranch) {
            return <BranchFormPage
                editing={editingBranch}
                onBack={() => {
                    setActiveKey('branches');
                    setEditingBranch(null);
                }}
            />;
        }

        if (activeKey === 'payroll_period') {
            return <PayrollPeriodPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'allowance') {
            return <AllowancePage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'deduction') {
            return <DeductionPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'leave') {
            return <LeavePage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'weekly_plan') {
            return <WeeklyPlanPage
                permissions={user?.permissions || []}
                currentUserId={user?.id}
                onAdd={() => {
                    setEditingWeeklyPlanId(null);
                    setActiveKey('weekly_plan.add');
                }}
                onEdit={(plan) => {
                    setEditingWeeklyPlanId(plan.id);
                    setActiveKey('weekly_plan.edit');
                }}
                onView={(plan) => {
                    setViewingWeeklyPlanId(plan.id);
                    setActiveKey('weekly_plan.view');
                }}
                onChanges={(plan) => {
                    setChangesWeeklyPlanId(plan.id);
                    setActiveKey('weekly_plan.changes');
                }}
            />;
        }

        if (activeKey === 'weekly_plan.add') {
            return <WeeklyPlanFormPage onCancel={() => setActiveKey('weekly_plan')} />;
        }

        if (activeKey === 'weekly_plan.edit' && editingWeeklyPlanId) {
            return <WeeklyPlanFormPage
                planId={editingWeeklyPlanId}
                onCancel={() => {
                    setActiveKey('weekly_plan');
                    setEditingWeeklyPlanId(null);
                }}
            />;
        }

        if (activeKey === 'weekly_plan.view' && viewingWeeklyPlanId) {
            return <WeeklyPlanViewPage
                planId={viewingWeeklyPlanId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setActiveKey('weekly_plan');
                    setViewingWeeklyPlanId(null);
                }}
            />;
        }

        if (activeKey === 'weekly_plan.changes' && changesWeeklyPlanId) {
            return <WeeklyPlanChangesPage
                planId={changesWeeklyPlanId}
                onBack={() => {
                    setActiveKey('weekly_plan');
                    setChangesWeeklyPlanId(null);
                }}
            />;
        }

        if (activeKey === 'delivery') {
            return <DeliveryPage
                permissions={user?.permissions || []}
                onAdd={() => {
                    setEditingDeliveryId(null);
                    setActiveKey('delivery.add');
                }}
                onEdit={(delivery) => {
                    setEditingDeliveryId(delivery.id);
                    setActiveKey('delivery.edit');
                }}
                onView={(delivery) => {
                    setViewingDeliveryId(delivery.id);
                    setActiveKey('delivery.view');
                }}
            />;
        }

        if (activeKey === 'delivery.add') {
            return <DeliveryFormPage onCancel={() => setActiveKey('delivery')} currentUser={user?.name} />;
        }

        if (activeKey === 'delivery.edit' && editingDeliveryId) {
            return <DeliveryFormPage
                deliveryId={editingDeliveryId}
                currentUser={user?.name}
                onCancel={() => {
                    setActiveKey('delivery');
                    setEditingDeliveryId(null);
                }}
            />;
        }

        if (activeKey === 'delivery.view' && viewingDeliveryId) {
            return <DeliveryViewPage
                deliveryId={viewingDeliveryId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setActiveKey('delivery');
                    setViewingDeliveryId(null);
                }}
            />;
        }

        if (activeKey === 'documents' || activeKey === 'document_types') {
            const docTab = activeKey === 'document_types' ? 'document_types' : documentsInitialTab;
            return <DocumentsTabbedPage
                permissions={user?.permissions || []}
                initialTab={docTab}
                onReview={(doc) => {
                    setReviewingDocumentId(doc.id);
                    setDocumentsInitialTab('documents');
                    setActiveKey('documents.review');
                }}
                onView={(doc) => {
                    setViewingDocumentId(doc.id);
                    setDocumentsInitialTab('documents');
                    setActiveKey('documents.view');
                }}
            />;
        }

        if (activeKey === 'documents.review' && reviewingDocumentId) {
            return <DocumentReviewPage
                documentId={reviewingDocumentId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setDocumentsInitialTab('documents');
                    setActiveKey('documents');
                    setReviewingDocumentId(null);
                }}
            />;
        }

        if (activeKey === 'documents.view' && viewingDocumentId) {
            return <DocumentViewPage
                documentId={viewingDocumentId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setDocumentsInitialTab('documents');
                    setActiveKey('documents');
                    setViewingDocumentId(null);
                }}
            />;
        }

        if (activeKey === 'marketing_team') {
            return <MarketingTeamPage />;
        }

        if (activeKey === 'payslip') {
            return <PayslipPage
                permissions={user?.permissions || []}
                onAdd={() => {
                    setEditingPayslipId(null);
                    setActiveKey('payslip.add');
                }}
                onEdit={(payslip) => {
                    setEditingPayslipId(payslip.id);
                    setActiveKey('payslip.edit');
                }}
                onView={(payslip) => {
                    setViewingPayslipId(payslip.id);
                    setActiveKey('payslip.view');
                }}
            />;
        }

        if (activeKey === 'payslip.add') {
            return <PayslipFormPage onCancel={() => setActiveKey('payslip')} />;
        }

        if (activeKey === 'payslip.edit' && editingPayslipId) {
            return <PayslipFormPage
                payslipId={editingPayslipId}
                onCancel={() => {
                    setActiveKey('payslip');
                    setEditingPayslipId(null);
                }}
            />;
        }

        if (activeKey === 'payslip.view' && viewingPayslipId) {
            return <PayslipViewPage
                payslipId={viewingPayslipId}
                onBack={() => {
                    setActiveKey('payslip');
                    setViewingPayslipId(null);
                }}
            />;
        }

        if (activeKey === 'calendar') {
            return (
                <LeaveCalendar
                    fetchUrl="api/leave-requests"
                    meetingFetchUrl="api/meetings"
                    showEmployee={true}
                    title={t('Leave & Meeting Calendar')}
                    subtitle="View all employee leave days and scheduled meetings on the calendar."
                />
            );
        }

        if (activeKey === 'attendance' || activeKey === 'attendance.events' || activeKey === 'attendance.daily' || activeKey === 'attendance.shifts' || activeKey === 'attendance.assignments' || activeKey === 'attendance.holidays' || activeKey === 'attendance.exceptions' || activeKey === 'attendance.corrections' || activeKey === 'attendance.locations' || activeKey === 'attendance.devices' || activeKey === 'attendance.timesheets') {
            const attendanceTabMap = {
                'attendance': attendanceInitialTab,
                'attendance.events': 'events',
                'attendance.daily': 'daily',
                'attendance.shifts': 'shifts',
                'attendance.assignments': 'assignments',
                'attendance.holidays': 'holidays',
                'attendance.exceptions': 'exceptions',
                'attendance.corrections': 'corrections',
                'attendance.locations': 'locations',
                'attendance.devices': 'devices',
                'attendance.timesheets': 'timesheets',
            };
            const attendanceTab = attendanceTabMap[activeKey] || 'dashboard';
            return <AttendancePage
                permissions={user?.permissions || []}
                initialTab={attendanceTab}
            />;
        }

        if (activeKey === 'reports.audit_trail') {
            return <AuditTrailPage permissions={user?.permissions || []} />;
        }

        if (activeKey === 'reports' || activeKey === 'reports.payslips' || activeKey === 'reports.leave' || activeKey === 'reports.weekly_plan' || activeKey === 'reports.allowance' || activeKey === 'reports.deduction' || activeKey === 'reports.salary_distribution') {
            const reportsTabMap = {
                'reports': reportsInitialTab,
                'reports.payslips': 'payslips',
                'reports.leave': 'leave',
                'reports.weekly_plan': 'weekly_plan',
                'reports.allowance': 'allowance',
                'reports.deduction': 'deduction',
                'reports.salary_distribution': 'salary_distribution',
            };
            const reportTab = reportsTabMap[activeKey] || 'payslips';
            return <ReportsTabbedPage
                permissions={user?.permissions || []}
                initialTab={reportTab}
            />;
        }

        if (activeKey === 'activities' || activeKey === 'activities.badges') {
            const actTab = activeKey === 'activities.badges' ? 'badges' : activitiesInitialTab;
            return <ActivitiesTabbedPage
                initialTab={actTab}
                permissions={user?.permissions || []}
                onAdd={() => {
                    setActivitiesInitialTab('activities');
                    setEditingActivityId(null);
                    setActiveKey('activities.add');
                }}
                onEdit={(activity) => {
                    setActivitiesInitialTab('activities');
                    setEditingActivityId(activity.id);
                    setActiveKey('activities.edit');
                }}
                onView={(activity) => {
                    setActivitiesInitialTab('activities');
                    setViewingActivityId(activity.id);
                    setActiveKey('activities.view');
                }}
            />;
        }

        if (activeKey === 'activities.add') {
            return <ActivityFormPage onBack={() => {
                setActivitiesInitialTab('activities');
                setActiveKey('activities');
            }} />;
        }

        if (activeKey === 'activities.edit' && editingActivityId) {
            return <ActivityFormPage
                activity={{ id: editingActivityId }}
                onBack={() => {
                    setActivitiesInitialTab('activities');
                    setActiveKey('activities');
                    setEditingActivityId(null);
                }}
            />;
        }

        if (activeKey === 'activities.view' && viewingActivityId) {
            return <ActivityViewPage
                activityId={viewingActivityId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setActivitiesInitialTab('activities');
                    setActiveKey('activities');
                    setViewingActivityId(null);
                }}
            />;
        }

        if (activeKey === 'meetings') {
            return <MeetingPage
                permissions={user?.permissions || []}
                onAdd={() => {
                    setEditingMeetingId(null);
                    setActiveKey('meetings.add');
                }}
                onEdit={(meeting) => {
                    setEditingMeetingId(meeting.id);
                    setActiveKey('meetings.edit');
                }}
                onView={(meeting) => {
                    setViewingMeetingId(meeting.id);
                    setActiveKey('meetings.view');
                }}
            />;
        }

        if (activeKey === 'meetings.add') {
            return <MeetingFormPage onCancel={() => setActiveKey('meetings')} />;
        }

        if (activeKey === 'meetings.edit' && editingMeetingId) {
            return <MeetingFormPage
                meetingId={editingMeetingId}
                onCancel={() => {
                    setActiveKey('meetings');
                    setEditingMeetingId(null);
                }}
            />;
        }

        if (activeKey === 'meetings.view' && viewingMeetingId) {
            return <MeetingViewPage
                meetingId={viewingMeetingId}
                permissions={user?.permissions || []}
                onBack={() => {
                    setActiveKey('meetings');
                    setViewingMeetingId(null);
                }}
                onEdit={(meeting) => {
                    setEditingMeetingId(meeting.id);
                    setViewingMeetingId(null);
                    setActiveKey('meetings.edit');
                }}
            />;
        }

        if (activeKey === 'notifications') {
            return <NotificationsPage
                onNavigateToMeeting={(n) => {
                    if (n.data?.meeting_id) {
                        setViewingMeetingId(n.data.meeting_id);
                        setActiveKey('meetings.view');
                    }
                }}
            />;
        }

        if (activeKey === 'advance_salary') {
            return <AdvanceSalaryPage permissions={user?.permissions || []} />;
        }

        return (
            <div className="space-y-6">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Welcome back, {name}!', { name: user.name })}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t("Here's your system overview.")}</p>
                </div>

                <div className="flex items-center justify-between mb-4">
                    <div></div>
                    <DateRangePicker
                        startDate={dateRange.start}
                        endDate={dateRange.end}
                        onChange={(start, end) => setDateRange({ start, end })}
                    />
                </div>

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                    <KpiCard
                        title={t('Total Employees')}
                        value={dashboardStats?.total_employees ?? '—'}
                        icon={Users}
                        color="indigo"
                    />
                    <KpiCard
                        title={t('Active Employees')}
                        value={dashboardStats?.active_employees ?? '—'}
                        icon={UserCheck}
                        color="green"
                    />
                    <KpiCard
                        title={t('Total Departments')}
                        value={dashboardStats?.total_departments ?? '—'}
                        icon={Building2}
                        color="amber"
                    />
                    <KpiCard
                        title={t('Active Departments')}
                        value={dashboardStats?.active_departments ?? '—'}
                        icon={Building2}
                        color="purple"
                    />
                    <KpiCard
                        title={t('Payslips Paid')}
                        value={dashboardStats?.payslips_paid ?? '—'}
                        subtitle={
                            (dashboardStats?.payslips_count ?? 0) > (dashboardStats?.payslips_paid ?? 0)
                                ? t('{n} incl. approved', { n: dashboardStats.payslips_count })
                                : null
                        }
                        icon={Receipt}
                        color="green"
                        trend={deltas.payslips_paid}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={t('Total Payroll (Month)')}
                        value={renderMoneyValue(dashboardStats?.total_payroll, dashboardStats?.currency_code, dashboardStats?.total_payroll_2, dashboardStats?.currency_code_2)}
                        subtitle={t('Basic salary + allowances')}
                        icon={Wallet}
                        color="indigo"
                        trend={deltas.total_payroll}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                    <KpiCard
                        title={t('Total Allowances')}
                        value={renderMoneyValue(dashboardStats?.total_allowances, dashboardStats?.currency_code, dashboardStats?.total_allowances_2, dashboardStats?.currency_code_2)}
                        icon={Gift}
                        color="amber"
                        trend={deltas.total_allowances}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                    <KpiCard
                        title={t('Total Deductions')}
                        value={renderMoneyValue(dashboardStats?.total_deductions, dashboardStats?.currency_code, dashboardStats?.total_deductions_2, dashboardStats?.currency_code_2)}
                        subtitle={taxSubtitle}
                        icon={MinusCircle}
                        color="purple"
                        trend={deltas.total_deductions}
                        trendLabel={deltaLabel}
                    />
                    <KpiCard
                        title={t('Net Payroll')}
                        value={renderMoneyValue(dashboardStats?.net_payroll, dashboardStats?.currency_code, dashboardStats?.net_payroll_2, dashboardStats?.currency_code_2)}
                        subtitle={t('Gross minus deductions & tax')}
                        icon={DollarSign}
                        color="green"
                        trend={deltas.net_payroll}
                        trendLabel={deltaLabel}
                        goodWhenDown
                    />
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Payroll Overview')} ({t(chartLabel || String(new Date().getFullYear()))})</h3>
                    <LineChart data={payrollChart} height={300} />
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Allowances & Deductions Trends')} ({t(chartLabel || String(new Date().getFullYear()))})</h3>
                    <LineChart data={trendsChart} height={300} />
                </div>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Recent Payroll Runs')}</h3>
                        <DataTable
                            columns={[
                                { key: 'payslip_number', label: t('Payslip #'), sortable: true, render: (row) => <span className="font-mono text-xs">{row.payslip_number}</span> },
                                { key: 'employee_name', label: t('Employee'), sortable: true },
                                { key: 'period_name', label: t('Period'), sortable: true },
                                { key: 'pay_date', label: t('Pay Date'), sortable: true, render: (row) => row.pay_date || '—' },
                                { key: 'net_pay', label: t('Net Pay'), sortable: true, render: (row) => renderMoneyValue(row.net_pay, row.currency_code, row.net_pay_2, row.currency_code_2) },
                                { key: 'status', label: t('Status'), sortable: true, render: (row) => (
                                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${
                                        row.status === 'paid'
                                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                                            : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'
                                    }`}>
                                        {t(row.status)}
                                    </span>
                                ) },
                            ]}
                            data={dashboardStats?.recent_payrolls || []}
                            searchable={false}
                            exportable={false}
                            emptyMessage={t('No recent payroll runs.')}
                        />
                    </div>

                    <div className="space-y-6">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <div className="flex items-center justify-between mb-4">
                                <h3 className="text-base font-semibold text-gray-800 dark:text-white">{t('Leave Summary')}</h3>
                                <button
                                    onClick={() => setActiveKey('leave')}
                                    className="text-xs font-medium text-[#00b4a0] hover:underline"
                                >
                                    {t('View all')}
                                </button>
                            </div>
                            <div className="grid grid-cols-3 gap-3">
                                {[
                                    { label: t('Pending'), key: 'pending', textClass: 'text-amber-600 dark:text-amber-400' },
                                    { label: t('Approved'), key: 'approved', textClass: 'text-green-600 dark:text-green-400' },
                                    { label: t('Rejected'), key: 'rejected', textClass: 'text-red-600 dark:text-red-400' },
                                ].map((row) => {
                                    const item = dashboardStats?.leave_summary?.[row.key];
                                    return (
                                        <div key={row.key} className="rounded-lg bg-gray-50 dark:bg-slate-800/50 p-3 text-center">
                                            <p className={`text-xl font-bold ${row.textClass}`}>{item?.count ?? 0}</p>
                                            <p className="text-xs font-medium text-gray-600 dark:text-slate-300 mt-1">{row.label}</p>
                                            <p className="text-[11px] text-gray-400 dark:text-slate-500">{item?.days ?? 0} {t('days')}</p>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>

                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <div className="flex items-center justify-between mb-4">
                                <h3 className="text-base font-semibold text-gray-800 dark:text-white">{t('Upcoming Meetings')}</h3>
                                <button
                                    onClick={() => setActiveKey('meetings')}
                                    className="text-xs font-medium text-[#00b4a0] hover:underline"
                                >
                                    {t('View all')}
                                </button>
                            </div>
                            {upcomingMeetings.length === 0 ? (
                                <p className="text-sm text-gray-400 dark:text-slate-500">{t('No upcoming meetings.')}</p>
                            ) : (
                                <ul className="divide-y divide-gray-100 dark:divide-slate-800">
                                    {upcomingMeetings.map((m) => (
                                        <li key={m.id}>
                                            <button
                                                onClick={() => {
                                                    setViewingMeetingId(m.id);
                                                    setActiveKey('meetings.view');
                                                }}
                                                className="w-full flex items-center gap-3 py-3 px-2 -mx-2 rounded-lg text-start hover:bg-gray-50 dark:hover:bg-slate-800/50 transition"
                                            >
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-sm font-medium text-gray-800 dark:text-white truncate">{m.title}</p>
                                                    <p className="text-xs text-gray-500 dark:text-slate-400 mt-0.5">
                                                        {formatDate(m.meeting_date)} · {formatWallTime(m.start_time)}–{formatWallTime(m.end_time)}
                                                        {m.organizer?.name ? ` · ${m.organizer.name}` : ''}
                                                    </p>
                                                </div>
                                                <TypeBadge type={m.type} />
                                                <ChevronRight className="w-4 h-4 text-gray-300 dark:text-slate-600 flex-shrink-0" />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Quick Actions')}</h3>
                    <div className="flex flex-wrap gap-3">
                        <Button variant="primary" icon={CreditCard}>{t('New Transaction')}</Button>
                        <Button variant="secondary" icon={Users}>{t('Add User')}</Button>
                        <Button variant="outline" icon={TrendingUp}>{t('View Reports')}</Button>
                    </div>
                </div>
            </div>
        );
    };

    return (
        <Layout
            activeKey={activeKey}
            onNavigate={setActiveKey}
            onLogout={onLogout}
            user={user}
            title={t(pageTitle)}
            companies={companies}
            currentCompanyId={currentCompanyId}
            onSwitchCompany={handleSwitchCompany}
            branches={branches}
            currentBranchId={currentBranchId}
            onSwitchBranch={handleSwitchBranch}
            hasCompanyAccess={hasCompanyAccess}
            posButtonKey="pos.terminal"
            hideSidebar={activeKey === 'pos.terminal'}
            hideHeader={activeKey === 'pos.terminal'}
            onBack={activeKey === 'home' || activeKey === 'pos.home' || activeKey === 'pos.terminal' ? null : () => window.history.back()}
            onNotificationClick={(n) => {
                if (n.data?.meeting_id) {
                    setViewingMeetingId(n.data.meeting_id);
                    setActiveKey('meetings.view');
                }
            }}
        >
            <Suspense fallback={<PageLoader />}>
                {renderContent()}
            </Suspense>
        </Layout>
    );
}
