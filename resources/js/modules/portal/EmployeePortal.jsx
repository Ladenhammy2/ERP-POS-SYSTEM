import React, { useState, useEffect } from 'react';
import { Layout } from '../../components/shared';
import PortalDashboard from './PortalDashboard';
import MyProfile from './MyProfile';
import MyPayslips from './MyPayslips';
import MyLeave from './MyLeave';
import MyAllowancesDeductions from './MyAllowancesDeductions';
import MyCalendar from './MyCalendar';
import MyWeeklyPlans from './MyWeeklyPlans';
import MyWeeklyPlanFormPage from './MyWeeklyPlanFormPage';
import MyWeeklyPlanExecutePage from './MyWeeklyPlanExecutePage';
import MyWeeklyPlanViewPage from './MyWeeklyPlanViewPage';
import MyDeliveries from './MyDeliveries';
import MyDeliveryFormPage from './MyDeliveryFormPage';
import MyDeliveryViewPage from './MyDeliveryViewPage';
import MySales from './MySales';
import MySaleViewPage from './MySaleViewPage';
import MyDocuments from './MyDocuments';
import MyDocumentUploadPage from './MyDocumentUploadPage';
import MyDocumentViewPage from './MyDocumentViewPage';
import MyAttendance from './MyAttendance';
import MyCorrections from './MyCorrections';
import MyMeetings from './MyMeetings';
import MyMeetingViewPage from './MyMeetingViewPage';
import MyAdvanceSalary from './MyAdvanceSalary';
import MyActivities from './MyActivities';
import MyActivityViewPage from './MyActivityViewPage';
import MyActivityBadges from './MyActivityBadges';
import { NotificationsPage } from '../../components/shared';
import { useEnabledModules } from '../../navigation/enabledModules';
import {
    LayoutDashboard,
    User,
    Receipt,
    CalendarX,
    Gift,
    Calendar,
    CalendarClock,
    Truck,
    ShoppingCart,
    FileText,
    Clock,
    Edit3,
    Video,
    Bell,
    Wallet,
    Activity,
    Award,
    LogOut,
    Package,
} from 'lucide-react';
import { t } from '@app/lib/translate';

const portalMenuSections = [
    {
        label: t('Self Service'),
        items: [
            { label: t('Dashboard'), icon: LayoutDashboard, key: 'portal_dashboard', module: 'HRM' },
            { label: t('My Profile'), icon: User, key: 'portal_profile' },
            { label: t('My Payslips'), icon: Receipt, key: 'portal_payslips', module: 'HRM' },
            { label: t('My Leave'), icon: CalendarX, key: 'portal_leave', module: 'HRM' },
            { label: t('My Calendar'), icon: Calendar, key: 'portal_calendar', module: 'HRM' },
            { label: t('My Meetings'), icon: Video, key: 'portal_meetings', module: 'HRM' },
            { label: t('My Activities'), icon: Activity, key: 'portal_activities', module: 'HRM' },
            { label: t('My Badges'), icon: Award, key: 'portal_activity_badges', module: 'HRM' },
            { label: t('My Notifications'), icon: Bell, key: 'portal_notifications' },
            { label: t('My Advance Salary'), icon: Wallet, key: 'portal_advance_salary', module: 'HRM' },
            { label: t('My Weekly Plans'), icon: CalendarClock, key: 'portal_weekly_plans', module: 'HRM' },
            { label: t('My Deliveries'), icon: Truck, key: 'portal_deliveries', module: 'HRM' },
            { label: t('My Sales'), icon: ShoppingCart, key: 'portal_sales' },
            { label: t('My Documents'), icon: FileText, key: 'portal_documents', module: 'HRM' },
            { label: t('My Attendance'), icon: Clock, key: 'portal_attendance', module: 'HRM' },
            { label: t('My Corrections'), icon: Edit3, key: 'portal_corrections', module: 'HRM' },
            { label: t('My Allowances & Deductions'), icon: Gift, key: 'portal_allowances', module: 'HRM' },
        ],
    },
    {
        label: t('Account'),
        items: [
            { label: t('Log out'), icon: LogOut, key: 'logout' },
        ],
    },
];

// Render-level gate — sub-page keys resolve by nav-key prefix
// (portal_weekly_plans.new, portal_deliveries.view, ...).
const PORTAL_HRM_KEYS = new Set(
    portalMenuSections
        .flatMap((section) => section.items)
        .filter((item) => item.module === 'HRM')
        .map((item) => item.key)
);

const isPortalHrmKey = (key) =>
    PORTAL_HRM_KEYS.has(key) || [...PORTAL_HRM_KEYS].some((navKey) => key.startsWith(`${navKey}.`));

const ModuleUnavailable = () => (
    <div className="flex flex-col items-center justify-center py-24 text-center">
        <Package className="h-10 w-10 text-slate-300 dark:text-slate-600 mb-3" />
        <p className="text-sm text-slate-500 dark:text-slate-400">{t('This module isn\'t installed or enabled.')}</p>
    </div>
);

const navKeyFromUrl = () => {
    const segment = window.location.pathname.slice(window.location.pathname.lastIndexOf('/') + 1);
    return segment || window.location.hash.replace('#', '');
};

export default function EmployeePortal({ user, onLogout }) {
    const enabledModules = useEnabledModules();
    const [activeKey, setActiveKey] = useState(() => {
        return navKeyFromUrl() || 'portal_dashboard';
    });
    const [editingWeeklyPlanId, setEditingWeeklyPlanId] = useState(null);
    const [executingWeeklyPlanId, setExecutingWeeklyPlanId] = useState(null);
    const [viewingWeeklyPlanId, setViewingWeeklyPlanId] = useState(null);
    const [editingDeliveryId, setEditingDeliveryId] = useState(null);
    const [viewingDeliveryId, setViewingDeliveryId] = useState(null);
    const [viewingSaleId, setViewingSaleId] = useState(null);
    const [viewingDocumentId, setViewingDocumentId] = useState(null);
    const [viewingMeetingId, setViewingMeetingId] = useState(null);
    const [viewingActivityId, setViewingActivityId] = useState(null);
    const [preselectedTypeId, setPreselectedTypeId] = useState(null);

    useEffect(() => {
        if (navKeyFromUrl() !== activeKey) {
            window.history.pushState(null, '', encodeURIComponent(activeKey));
        }
    }, [activeKey]);

    useEffect(() => {
        const onPopState = () => {
            setActiveKey(navKeyFromUrl() || 'portal_dashboard');
        };
        window.addEventListener('popstate', onPopState);
        return () => window.removeEventListener('popstate', onPopState);
    }, []);

    const navigate = (key) => setActiveKey(key);

    // HRM gated off for this company → parked on a gated page? Send the
    // employee to their profile (the only always-open landing).
    useEffect(() => {
        if (enabledModules && isPortalHrmKey(activeKey) && !enabledModules.includes('HRM')) {
            setActiveKey('portal_profile');
        }
    }, [enabledModules, activeKey]);

    const pageTitle =
        activeKey === 'portal_profile' ? 'My Profile'
        : activeKey === 'portal_payslips' ? 'My Payslips'
        : activeKey === 'portal_leave' ? 'My Leave'
        : activeKey === 'portal_calendar' ? 'My Calendar'
        : activeKey === 'portal_meetings' ? 'My Meetings'
        : activeKey === 'portal_meetings.view' ? 'View Meeting'
        : activeKey === 'portal_activities' ? 'My Activities'
        : activeKey === 'portal_activities.view' ? 'View Activity'
        : activeKey === 'portal_activity_badges' ? 'My Badges'
        : activeKey === 'portal_notifications' ? 'My Notifications'
        : activeKey === 'portal_advance_salary' ? 'My Advance Salary'
        : activeKey === 'portal_weekly_plans' ? 'My Weekly Plans'
        : activeKey === 'portal_weekly_plans.new' ? 'New Weekly Plan'
        : activeKey === 'portal_weekly_plans.edit' ? 'Edit Weekly Plan'
        : activeKey === 'portal_weekly_plans.execute' ? 'Execute Weekly Plan'
        : activeKey === 'portal_weekly_plans.view' ? 'View Weekly Plan'
        : activeKey === 'portal_deliveries' ? 'My Deliveries'
        : activeKey === 'portal_deliveries.new' ? 'New Delivery Request'
        : activeKey === 'portal_deliveries.edit' ? 'Edit Delivery Request'
        : activeKey === 'portal_deliveries.view' ? 'View Delivery'
        : activeKey === 'portal_sales' ? 'My Sales'
        : activeKey === 'portal_sales.view' ? 'View Sale'
        : activeKey === 'portal_documents' ? 'My Documents'
        : activeKey === 'portal_documents.upload' ? 'Upload Document'
        : activeKey === 'portal_documents.view' ? 'View Document'
        : activeKey === 'portal_allowances' ? 'My Allowances & Deductions'
        : activeKey === 'portal_attendance' ? 'My Attendance'
        : activeKey === 'portal_corrections' ? 'My Corrections'
        : 'Dashboard';

    const renderContent = () => {
        // HRM pages 403 server-side too — this covers the brief window
        // before the redirect effect and direct URL landings.
        if (isPortalHrmKey(activeKey) && !(enabledModules?.includes('HRM'))) {
            return <ModuleUnavailable />;
        }
        if (activeKey === 'portal_profile') return <MyProfile />;
        if (activeKey === 'portal_payslips') return <MyPayslips />;
        if (activeKey === 'portal_leave') return <MyLeave />;
        if (activeKey === 'portal_calendar') return <MyCalendar />;
        if (activeKey === 'portal_meetings') return (
            <MyMeetings
                onView={(m) => {
                    setViewingMeetingId(m.id);
                    setActiveKey('portal_meetings.view');
                }}
            />
        );
        if (activeKey === 'portal_meetings.view' && viewingMeetingId) return (
            <MyMeetingViewPage
                meetingId={viewingMeetingId}
                onBack={() => {
                    setActiveKey('portal_meetings');
                    setViewingMeetingId(null);
                }}
            />
        );
        if (activeKey === 'portal_notifications') return (
            <NotificationsPage
                onNavigateToMeeting={(n) => {
                    if (n.data?.meeting_id) {
                        setViewingMeetingId(n.data.meeting_id);
                        setActiveKey('portal_meetings.view');
                    }
                }}
            />
        );
        if (activeKey === 'portal_activities') return (
            <MyActivities
                onView={(a) => {
                    setViewingActivityId(a.id);
                    setActiveKey('portal_activities.view');
                }}
            />
        );
        if (activeKey === 'portal_activities.view' && viewingActivityId) return (
            <MyActivityViewPage
                activityId={viewingActivityId}
                onBack={() => {
                    setActiveKey('portal_activities');
                    setViewingActivityId(null);
                }}
            />
        );
        if (activeKey === 'portal_activity_badges') return <MyActivityBadges />;
        if (activeKey === 'portal_advance_salary') return <MyAdvanceSalary />;
        if (activeKey === 'portal_weekly_plans') return (
            <MyWeeklyPlans
                onNew={() => {
                    setEditingWeeklyPlanId(null);
                    setActiveKey('portal_weekly_plans.new');
                }}
                onEdit={(plan) => {
                    setEditingWeeklyPlanId(plan.id);
                    setActiveKey('portal_weekly_plans.edit');
                }}
                onExecute={(plan) => {
                    setExecutingWeeklyPlanId(plan.id);
                    setActiveKey('portal_weekly_plans.execute');
                }}
                onView={(plan) => {
                    setViewingWeeklyPlanId(plan.id);
                    setActiveKey('portal_weekly_plans.view');
                }}
            />
        );
        if (activeKey === 'portal_weekly_plans.new') return <MyWeeklyPlanFormPage onBack={() => setActiveKey('portal_weekly_plans')} />;
        if (activeKey === 'portal_weekly_plans.edit' && editingWeeklyPlanId) return (
            <MyWeeklyPlanFormPage
                planId={editingWeeklyPlanId}
                onBack={() => {
                    setActiveKey('portal_weekly_plans');
                    setEditingWeeklyPlanId(null);
                }}
            />
        );
        if (activeKey === 'portal_weekly_plans.execute' && executingWeeklyPlanId) return (
            <MyWeeklyPlanExecutePage
                planId={executingWeeklyPlanId}
                onBack={() => {
                    setActiveKey('portal_weekly_plans');
                    setExecutingWeeklyPlanId(null);
                }}
            />
        );
        if (activeKey === 'portal_weekly_plans.view' && viewingWeeklyPlanId) return (
            <MyWeeklyPlanViewPage
                planId={viewingWeeklyPlanId}
                onBack={() => {
                    setActiveKey('portal_weekly_plans');
                    setViewingWeeklyPlanId(null);
                }}
            />
        );
        if (activeKey === 'portal_deliveries') return (
            <MyDeliveries
                onNew={() => {
                    setEditingDeliveryId(null);
                    setActiveKey('portal_deliveries.new');
                }}
                onEdit={(delivery) => {
                    setEditingDeliveryId(delivery.id);
                    setActiveKey('portal_deliveries.edit');
                }}
                onView={(delivery) => {
                    setViewingDeliveryId(delivery.id);
                    setActiveKey('portal_deliveries.view');
                }}
            />
        );
        if (activeKey === 'portal_deliveries.new') return <MyDeliveryFormPage onBack={() => setActiveKey('portal_deliveries')} currentUser={user?.name} />;
        if (activeKey === 'portal_deliveries.edit' && editingDeliveryId) return (
            <MyDeliveryFormPage
                deliveryId={editingDeliveryId}
                currentUser={user?.name}
                onBack={() => {
                    setActiveKey('portal_deliveries');
                    setEditingDeliveryId(null);
                }}
            />
        );
        if (activeKey === 'portal_deliveries.view' && viewingDeliveryId) return (
            <MyDeliveryViewPage
                deliveryId={viewingDeliveryId}
                onBack={() => {
                    setActiveKey('portal_deliveries');
                    setViewingDeliveryId(null);
                }}
            />
        );
        if (activeKey === 'portal_sales') return (
            <MySales
                onView={(sale) => {
                    setViewingSaleId(sale.id);
                    setActiveKey('portal_sales.view');
                }}
            />
        );
        if (activeKey === 'portal_sales.view' && viewingSaleId) return (
            <MySaleViewPage
                saleId={viewingSaleId}
                onBack={() => {
                    setActiveKey('portal_sales');
                    setViewingSaleId(null);
                }}
            />
        );
        if (activeKey === 'portal_allowances') return <MyAllowancesDeductions />;
        if (activeKey === 'portal_attendance') return <MyAttendance />;
        if (activeKey === 'portal_corrections') return <MyCorrections />;
        if (activeKey === 'portal_documents') return (
            <MyDocuments
                onNew={(type) => {
                    setPreselectedTypeId(type?.id || null);
                    setActiveKey('portal_documents.upload');
                }}
                onView={(doc) => {
                    setViewingDocumentId(doc.id);
                    setActiveKey('portal_documents.view');
                }}
            />
        );
        if (activeKey === 'portal_documents.upload') return (
            <MyDocumentUploadPage
                preselectedTypeId={preselectedTypeId}
                onBack={() => {
                    setActiveKey('portal_documents');
                    setPreselectedTypeId(null);
                }}
            />
        );
        if (activeKey === 'portal_documents.view' && viewingDocumentId) return (
            <MyDocumentViewPage
                documentId={viewingDocumentId}
                onBack={() => {
                    setActiveKey('portal_documents');
                    setViewingDocumentId(null);
                }}
                onReplace={(doc) => {
                    setPreselectedTypeId(doc.document_type?.id || null);
                    setActiveKey('portal_documents.upload');
                }}
            />
        );
        return <PortalDashboard user={user} onNavigate={navigate} />;
    };

    return (
        <Layout
            activeKey={activeKey}
            onNavigate={navigate}
            onLogout={onLogout}
            user={user}
            title={pageTitle}
            menuSections={portalMenuSections}
            onBack={activeKey === 'portal_dashboard' ? null : () => window.history.back()}
            onNotificationClick={(n) => {
                if (n.data?.meeting_id) {
                    setViewingMeetingId(n.data.meeting_id);
                    setActiveKey('portal_meetings.view');
                } else if (n.data?.activity_id) {
                    setViewingActivityId(n.data.activity_id);
                    setActiveKey('portal_activities.view');
                }
            }}
        >
            {renderContent()}
        </Layout>
    );
}
