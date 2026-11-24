import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import FullCalendar from '@fullcalendar/react';
import dayGridPlugin from '@fullcalendar/daygrid';
import timeGridPlugin from '@fullcalendar/timegrid';
import interactionPlugin from '@fullcalendar/interaction';
import { CalendarX, Video, AlertTriangle } from 'lucide-react';
import { useDateFormatter } from './useDateFormatter';
import { useT } from './LocaleProvider';
import { fetchAllPages } from './fetchAllPages';

// Color palette for leave statuses
const statusColors = {
    approved: { background: '#8b5cf6', border: '#7c3aed', text: '#ffffff' }, // purple
    pending: { background: '#f59e0b', border: '#d97706', text: '#ffffff' },   // amber
    rejected: { background: '#ef4444', border: '#dc2626', text: '#ffffff' },  // red
    cancelled: { background: '#64748b', border: '#475569', text: '#ffffff' }, // slate
};

// Color palette for meeting statuses
const meetingStatusColors = {
    scheduled: { background: '#3b82f6', border: '#2563eb', text: '#ffffff' },  // blue
    started: { background: '#06b6d4', border: '#0891b2', text: '#ffffff' },     // cyan
    completed: { background: '#22c55e', border: '#16a34a', text: '#ffffff' },   // green
    cancelled: { background: '#ef4444', border: '#dc2626', text: '#ffffff' },   // red
    postponed: { background: '#f59e0b', border: '#d97706', text: '#ffffff' },   // amber
};

function mergeById(prev, rows) {
    const map = new Map(prev.map((r) => [r.id, r]));
    rows.forEach((r) => map.set(r.id, r));
    return [...map.values()];
}

export default function LeaveCalendar({
    fetchUrl = 'api/self/leave-requests',
    meetingFetchUrl = null,
    showEmployee = false,
    title = 'My Calendar',
    subtitle = 'View your leave days on the calendar.',
}) {
    const { toDateInputValue, formatDate, formatWallTime } = useDateFormatter();
    const t = useT();
    const [requests, setRequests] = useState([]);
    const [meetings, setMeetings] = useState([]);
    const [loading, setLoading] = useState(true);
    const [leaveError, setLeaveError] = useState(null);
    const [meetingError, setMeetingError] = useState(null);
    const [viewRange, setViewRange] = useState(null);

    const todayStr = toDateInputValue(new Date());

    const errorMessage = (err) =>
        err?.response?.status === 403
            ? 'You don\'t have permission to view this data.'
            : 'Couldn\'t be loaded — check your connection and refresh.';

    // Upcoming feed — everything ending on/after today, fetched once per
    // endpoint so the side lists are view-independent.
    useEffect(() => {
        let alive = true;
        setLoading(true);
        const promises = [
            fetchAllPages(fetchUrl, { from_date: todayStr })
                .then((rows) => {
                    if (!alive) return;
                    setRequests((prev) => mergeById(prev, rows));
                    setLeaveError(null);
                })
                .catch((err) => { if (alive) setLeaveError(errorMessage(err)); }),
        ];
        if (meetingFetchUrl) {
            promises.push(
                fetchAllPages(meetingFetchUrl, { from: todayStr })
                    .then((rows) => {
                        if (!alive) return;
                        setMeetings((prev) => mergeById(prev, rows));
                        setMeetingError(null);
                    })
                    .catch((err) => { if (alive) setMeetingError(errorMessage(err)); })
            );
        }
        Promise.all(promises).finally(() => { if (alive) setLoading(false); });
        return () => { alive = false; };
    }, [fetchUrl, meetingFetchUrl]);

    // Windowed feed — FullCalendar's visible range refills both feeds so
    // every navigated month/week gets its own rows (no 25-row page cap).
    useEffect(() => {
        if (!viewRange) return;
        let alive = true;
        fetchAllPages(fetchUrl, { from_date: viewRange.start, to_date: viewRange.end })
            .then((rows) => {
                if (!alive) return;
                setRequests((prev) => mergeById(prev, rows));
                setLeaveError(null);
            })
            .catch((err) => { if (alive) setLeaveError(errorMessage(err)); });
        if (meetingFetchUrl) {
            fetchAllPages(meetingFetchUrl, { from: viewRange.start, to: viewRange.end })
                .then((rows) => {
                    if (!alive) return;
                    setMeetings((prev) => mergeById(prev, rows));
                    setMeetingError(null);
                })
                .catch((err) => { if (alive) setMeetingError(errorMessage(err)); });
        }
        return () => { alive = false; };
    }, [viewRange, fetchUrl, meetingFetchUrl]);

    const handleDatesSet = useCallback((arg) => {
        // FullCalendar's end is exclusive — pull it back one day so the
        // overlap filter (start <= to) matches the rendered range exactly.
        const end = new Date(arg.end);
        end.setDate(end.getDate() - 1);
        setViewRange({
            start: toDateInputValue(arg.start),
            end: toDateInputValue(end),
        });
    }, [toDateInputValue]);

    // Map leave requests to FullCalendar events — every status renders,
    // including rejected/cancelled (the legend explains the colors).
    const leaveEvents = useMemo(() => {
        return requests
            .map((r) => {
                const colors = statusColors[r.status] || statusColors.pending;
                const start = r.start_date;
                const endDate = new Date(r.end_date);
                endDate.setDate(endDate.getDate() + 1);
                const end = toDateInputValue(endDate);

                const title = showEmployee && r.employee
                    ? `${r.employee.first_name} ${r.employee.last_name} - ${r.leave_type?.name || t('Leave')}`
                    : r.leave_type?.name || t('Leave');

                return {
                    id: `leave-${r.id}`,
                    title,
                    start,
                    end,
                    allDay: true,
                    backgroundColor: colors.background,
                    borderColor: colors.border,
                    textColor: colors.text,
                    classNames: 'rounded-md text-xs font-medium px-1',
                    extendedProps: {
                        type: 'leave',
                        status: r.status,
                        totalDays: r.total_days,
                        reason: r.reason,
                    },
                };
            });
    }, [requests, showEmployee, t]);

    // Map meetings to FullCalendar events (timed)
    const meetingEvents = useMemo(() => {
        if (!meetingFetchUrl) return [];
        return meetings
            .filter((m) => m.meeting_date && m.start_time && m.end_time)
            .map((m) => {
                const colors = meetingStatusColors[m.status] || meetingStatusColors.scheduled;
                const dateStr = toDateInputValue(m.meeting_date);
                const start = `${dateStr}T${m.start_time}`;
                const end = `${dateStr}T${m.end_time}`;
                const title = `📹 ${m.title}`;

                return {
                    id: `meeting-${m.id}`,
                    title,
                    start,
                    end,
                    allDay: false,
                    backgroundColor: colors.background,
                    borderColor: colors.border,
                    textColor: colors.text,
                    classNames: 'rounded-md text-xs font-medium px-1',
                    extendedProps: {
                        type: 'meeting',
                        status: m.status,
                        meetingType: m.type,
                        location: m.location,
                        meetingLink: m.meeting_link,
                        organizer: m.organizer?.name,
                    },
                };
            });
    }, [meetings, meetingFetchUrl]);

    const events = useMemo(() => [...leaveEvents, ...meetingEvents], [leaveEvents, meetingEvents]);

    const today = new Date();

    // "Upcoming" means leave that will actually happen — rejected and
    // cancelled requests render on the grid but never in this list.
    const upcomingLeaves = useMemo(() => {
        return requests
            .filter((r) => !['rejected', 'cancelled'].includes(r.status) && new Date(r.end_date) >= today)
            .sort((a, b) => new Date(a.start_date) - new Date(b.start_date))
            .slice(0, 6);
    }, [requests]);

    const upcomingMeetings = useMemo(() => {
        if (!meetingFetchUrl) return [];
        return meetings
            .filter((m) => ['scheduled', 'started', 'postponed'].includes(m.status) && (toDateInputValue(m.meeting_date) >= todayStr))
            .sort((a, b) => {
                const da = toDateInputValue(a.meeting_date);
                const db = toDateInputValue(b.meeting_date);
                if (da === db) return (a.start_time || '').localeCompare(b.start_time || '');
                return da.localeCompare(db);
            })
            .slice(0, 6);
    }, [meetings, meetingFetchUrl, todayStr]);

    const statusBadgeClasses = {
        pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300 border-amber-300 dark:border-amber-700',
        approved: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300 border-purple-300 dark:border-purple-700',
        rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300 border-red-300 dark:border-red-700',
        cancelled: 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-slate-400 border-gray-300 dark:border-slate-700',
    };

    const meetingStatusBadgeClasses = {
        scheduled: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 border-blue-300 dark:border-blue-700',
        started: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-300 border-cyan-300 dark:border-cyan-700',
        completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300 border-green-300 dark:border-green-700',
        cancelled: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300 border-red-300 dark:border-red-700',
        postponed: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300 border-amber-300 dark:border-amber-700',
    };

    const feedError = leaveError || meetingError;
    const feedErrorText = [
        leaveError && `${t('Leave')}: ${leaveError}`,
        meetingError && `${t('Meetings')}: ${meetingError}`,
    ].filter(Boolean).join('  ·  ');

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t(title)}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t(subtitle)}</p>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-4 gap-6">
                {/* FullCalendar */}
                <div className="lg:col-span-3 bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 shadow-sm">
                    {loading ? (
                        <div className="h-[600px] flex items-center justify-center text-gray-400">{t('Loading calendar...')}</div>
                    ) : (
                        <div className="h-[620px]">
                            <FullCalendar
                                plugins={[dayGridPlugin, timeGridPlugin, interactionPlugin]}
                                initialView="dayGridMonth"
                                events={events}
                                height="100%"
                                headerToolbar={{
                                    left: 'prev,next today',
                                    center: 'title',
                                    right: 'dayGridMonth,timeGridWeek,timeGridDay',
                                }}
                                buttonText={{
                                    today: t('Today'),
                                    month: t('Month'),
                                    week: t('Week'),
                                    day: t('Day'),
                                }}
                                firstDay={0}
                                dayMaxEvents={4}
                                moreLinkText={t('more')}
                                eventDisplay="block"
                                slotMinTime="00:00:00"
                                slotMaxTime="24:00:00"
                                allDaySlot={true}
                                navLinks={true}
                                editable={false}
                                selectable={false}
                                datesSet={handleDatesSet}
                                eventClick={(info) => {
                                    info.jsEvent.preventDefault();
                                }}
                            />
                        </div>
                    )}

                    {/* Feed failure banner — a 403 or network error can no
                        longer masquerade as an empty calendar. */}
                    {feedError && (
                        <div className="flex items-start gap-2 mt-4 p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 text-amber-800 dark:text-amber-300 text-xs">
                            <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" />
                            <span>{feedErrorText}</span>
                        </div>
                    )}

                    {/* Legend */}
                    <div className="flex flex-wrap items-center gap-4 mt-4 pt-4 border-t border-gray-100 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <span className="w-3 h-3 rounded-sm bg-purple-500" />
                            <span className="text-xs text-gray-600 dark:text-slate-400">{t('Approved Leave')}</span>
                        </div>
                        <div className="flex items-center gap-2">
                            <span className="w-3 h-3 rounded-sm bg-amber-500" />
                            <span className="text-xs text-gray-600 dark:text-slate-400">{t('Pending Leave')}</span>
                        </div>
                        <div className="flex items-center gap-2">
                            <span className="w-3 h-3 rounded-sm bg-red-500" />
                            <span className="text-xs text-gray-600 dark:text-slate-400">{t('Rejected Leave')}</span>
                        </div>
                        <div className="flex items-center gap-2">
                            <span className="w-3 h-3 rounded-sm bg-slate-500" />
                            <span className="text-xs text-gray-600 dark:text-slate-400">{t('Cancelled Leave')}</span>
                        </div>
                        {meetingFetchUrl && (
                            <>
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-sm bg-blue-500" />
                                    <span className="text-xs text-gray-600 dark:text-slate-400">{t('Scheduled Meeting')}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-sm bg-cyan-500" />
                                    <span className="text-xs text-gray-600 dark:text-slate-400">{t('Started Meeting')}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-sm bg-green-500" />
                                    <span className="text-xs text-gray-600 dark:text-slate-400">{t('Completed Meeting')}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-sm bg-amber-500" />
                                    <span className="text-xs text-gray-600 dark:text-slate-400">{t('Postponed Meeting')}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-sm bg-red-500" />
                                    <span className="text-xs text-gray-600 dark:text-slate-400">{t('Cancelled Meeting')}</span>
                                </div>
                            </>
                        )}
                    </div>
                </div>

                {/* Upcoming items sidebar */}
                <div className="space-y-4">
                    {/* Upcoming Leave */}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5 h-fit">
                        <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Upcoming Leave')}</h3>
                        {loading ? (
                            <p className="text-sm text-gray-400">{t('Loading...')}</p>
                        ) : leaveError ? (
                            <div className="flex items-start gap-2 py-4 text-xs text-amber-700 dark:text-amber-400">
                                <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" />
                                <span>{leaveError}</span>
                            </div>
                        ) : upcomingLeaves.length === 0 ? (
                            <div className="text-center py-6">
                                <CalendarX className="w-8 h-8 mx-auto text-gray-300 dark:text-slate-700 mb-2" />
                                <p className="text-sm text-gray-400 dark:text-slate-500">{t('No upcoming leave.')}</p>
                            </div>
                        ) : (
                            <div className="space-y-3 max-h-[260px] overflow-y-auto pr-1">
                                {upcomingLeaves.map((r) => (
                                    <div
                                        key={`leave-${r.id}`}
                                        className="p-3 rounded-lg border border-gray-100 dark:border-slate-800 hover:bg-purple-50 dark:hover:bg-purple-900/10 transition"
                                        style={{ borderLeftWidth: '4px', borderLeftColor: statusColors[r.status]?.background || '#f59e0b' }}
                                    >
                                        <div className="flex items-center justify-between mb-1">
                                            <span className="text-sm font-medium text-gray-700 dark:text-slate-300">{r.leave_type?.name}</span>
                                            <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${statusBadgeClasses[r.status] || statusBadgeClasses.pending}`}>
                                                {t(r.status)}
                                            </span>
                                        </div>
                                        {showEmployee && r.employee && (
                                            <p className="text-xs text-gray-600 dark:text-slate-400 mb-1">
                                                {r.employee.first_name} {r.employee.last_name}
                                            </p>
                                        )}
                                        <p className="text-xs text-gray-500 dark:text-slate-400">
                                            {formatDate(r.start_date)} → {formatDate(r.end_date)}
                                        </p>
                                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                                            {t('{n} day(s)', { n: parseFloat(r.total_days).toFixed(1) })}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Upcoming Meetings */}
                    {meetingFetchUrl && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5 h-fit">
                            <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4 flex items-center gap-2">
                                <Video className="w-4 h-4 text-blue-500" />
                                {t('Upcoming Meetings')}
                            </h3>
                            {loading ? (
                                <p className="text-sm text-gray-400">{t('Loading...')}</p>
                            ) : meetingError ? (
                                <div className="flex items-start gap-2 py-4 text-xs text-amber-700 dark:text-amber-400">
                                    <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" />
                                    <span>{meetingError}</span>
                                </div>
                            ) : upcomingMeetings.length === 0 ? (
                                <div className="text-center py-6">
                                    <Video className="w-8 h-8 mx-auto text-gray-300 dark:text-slate-700 mb-2" />
                                    <p className="text-sm text-gray-400 dark:text-slate-500">{t('No upcoming meetings.')}</p>
                                </div>
                            ) : (
                                <div className="space-y-3 max-h-[260px] overflow-y-auto pr-1">
                                    {upcomingMeetings.map((m) => {
                                        return (
                                            <div
                                                key={`meeting-${m.id}`}
                                                className="p-3 rounded-lg border border-gray-100 dark:border-slate-800 hover:bg-blue-50 dark:hover:bg-blue-900/10 transition"
                                                style={{ borderLeftWidth: '4px', borderLeftColor: (meetingStatusColors[m.status] || meetingStatusColors.scheduled).background }}
                                            >
                                                <div className="flex items-center justify-between mb-1">
                                                    <span className="text-sm font-medium text-gray-700 dark:text-slate-300 truncate">{m.title}</span>
                                                    <span className={`inline-flex px-2 py-0.5 text-xs font-medium rounded-full ${meetingStatusBadgeClasses[m.status] || meetingStatusBadgeClasses.scheduled}`}>
                                                        {t(m.status)}
                                                    </span>
                                                </div>
                                                {m.organizer && (
                                                    <p className="text-xs text-gray-600 dark:text-slate-400 mb-1">
                                                        {m.organizer.name}
                                                    </p>
                                                )}
                                                <p className="text-xs text-gray-500 dark:text-slate-400">
                                                    {formatDate(m.meeting_date)} · {formatWallTime(m.start_time)} – {formatWallTime(m.end_time)}
                                                </p>
                                                {m.type === 'virtual' && m.meeting_link && (
                                                    <a href={m.meeting_link} target="_blank" rel="noopener noreferrer" className="text-xs text-blue-600 dark:text-blue-400 hover:underline mt-1 inline-block truncate max-w-full">
                                                        {t('Join meeting')}
                                                    </a>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
