import React, { useState } from 'react';
import { Clock, LayoutDashboard, ListChecks, CalendarDays, Timer, UserCog, PartyPopper, AlertTriangle, Edit3, MapPin, HardDrive, FileSpreadsheet, Inbox } from 'lucide-react';
import AttendanceDashboard from './AttendanceDashboard';
import EventLogTable from '../components/EventLogTable';
import DailySummaryTable from '../components/DailySummaryTable';
import ShiftDefinitionPage from './ShiftDefinitionPage';
import ShiftAssignmentPage from './ShiftAssignmentPage';
import HolidayPage from './HolidayPage';
import AttendanceExceptionsPage from './AttendanceExceptionsPage';
import AttendanceCorrectionsPage from './AttendanceCorrectionsPage';
import AttendanceLocationPage from './AttendanceLocationPage';
import AttendanceDevicePage from './AttendanceDevicePage';
import AttendanceTimesheetPage from './AttendanceTimesheetPage';
import AttendanceSyncQueuePage from './AttendanceSyncQueuePage';
import useServerTable from '../../../../components/shared/useServerTable';
import { useT } from '../../../../components/shared';

// Each tab lists every code that can read its primary API (the page renders
// read-only when a manage code is absent — Add/Edit/Delete stay gated inside).
const TABS = [
    { key: 'dashboard', label: t('Dashboard'), icon: LayoutDashboard, permissions: ['attendance.view', 'attendance.manage'] },
    { key: 'events', label: t('Events Log'), icon: ListChecks, permissions: ['attendance.view', 'attendance.manage'] },
    { key: 'daily', label: t('Daily Summary'), icon: CalendarDays, permissions: ['attendance.view', 'attendance.manage'] },
    { key: 'shifts', label: t('Shift Definitions'), icon: Timer, permissions: ['attendance.view', 'attendance.manage', 'attendance.shift.manage', 'attendance.assignment.manage'] },
    { key: 'assignments', label: t('Shift Assignments'), icon: UserCog, permissions: ['attendance.view', 'attendance.manage', 'attendance.assignment.manage'] },
    { key: 'holidays', label: t('Holidays'), icon: PartyPopper, permissions: ['attendance.view', 'attendance.manage', 'attendance.holiday.manage'] },
    { key: 'exceptions', label: t('Exceptions'), icon: AlertTriangle, permissions: ['attendance.exception.view', 'attendance.manage'] },
    { key: 'corrections', label: t('Corrections'), icon: Edit3, permissions: ['attendance.correction.view', 'attendance.manage'] },
    { key: 'locations', label: t('Locations'), icon: MapPin, permissions: ['attendance.view', 'attendance.manage', 'attendance.location.manage'] },
    { key: 'devices', label: t('Devices'), icon: HardDrive, permissions: ['attendance.view', 'attendance.manage', 'attendance.device.manage'] },
    { key: 'timesheets', label: t('Timesheets'), icon: FileSpreadsheet, permissions: ['attendance.timesheet.view', 'attendance.manage'] },
    { key: 'queue', label: t('Sync Queue'), icon: Inbox, permissions: ['attendance.sync', 'attendance.manage'] },
];

function AttendanceEventsTab() {
    const table = useServerTable('api/attendance/events', {
        defaultSort: 'event_time',
        defaultDir: 'desc',
    });

    return <EventLogTable table={table} />;
}

function AttendanceDailyTab({ permissions }) {
    const table = useServerTable('api/attendance/daily', {
        defaultSort: 'work_date',
        defaultDir: 'desc',
    });

    return <DailySummaryTable table={table} permissions={permissions} />;
}

export default function AttendancePage({ permissions = [], initialTab = 'dashboard' }) {
    const t = useT();
    const canSee = (codes) => codes.some((p) => permissions.includes(p));
    const visibleTabs = TABS.filter((t) => canSee(t.permissions));
    const [activeTab, setActiveTab] = useState(
        visibleTabs.some((t) => t.key === initialTab) ? initialTab : (visibleTabs[0]?.key ?? 'dashboard')
    );
    // A permission change (or a deep-link to a gated tab) can leave activeTab
    // pointing at a hidden tab — snap back to the first visible one.
    const current = visibleTabs.some((t) => t.key === activeTab) ? activeTab : (visibleTabs[0]?.key ?? activeTab);

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Clock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Attendance')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Track time, manage shifts, and monitor attendance.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = current === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-teal-600 text-teal-600 dark:text-teal-400'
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

            {current === 'dashboard' && <AttendanceDashboard />}
            {current === 'events' && <AttendanceEventsTab />}
            {current === 'daily' && <AttendanceDailyTab permissions={permissions} />}
            {current === 'shifts' && <ShiftDefinitionPage permissions={permissions} />}
            {current === 'assignments' && <ShiftAssignmentPage permissions={permissions} />}
            {current === 'holidays' && <HolidayPage permissions={permissions} />}
            {current === 'exceptions' && <AttendanceExceptionsPage permissions={permissions} />}
            {current === 'corrections' && <AttendanceCorrectionsPage permissions={permissions} />}
            {current === 'locations' && <AttendanceLocationPage permissions={permissions} />}
            {current === 'devices' && <AttendanceDevicePage permissions={permissions} />}
            {current === 'timesheets' && <AttendanceTimesheetPage permissions={permissions} />}
            {current === 'queue' && <AttendanceSyncQueuePage permissions={permissions} />}
        </div>
    );
}
