import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { KpiCard, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { UserCheck, Clock, UserX, CalendarX, AlertTriangle } from 'lucide-react';

export default function AttendanceDashboard() {
    const t = useT();
    const { formatTime } = useDateFormatter();
    const [todaySummary, setTodaySummary] = useState({ present: 0, late: 0, absent: 0, onLeave: 0, incomplete: 0 });
    const [todayEvents, setTodayEvents] = useState([]);

    useEffect(() => {
        let alive = true;
        axios.get('api/attendance/daily/dashboard')
            .then((res) => {
                if (!alive) return;
                setTodaySummary(res.data.data?.summary || {});
                setTodayEvents(res.data.data?.events || []);
            })
            .catch(() => {
                if (!alive) return;
                setTodaySummary({});
                setTodayEvents([]);
            });
        return () => { alive = false; };
    }, []);

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
                <KpiCard title={t('Present')} value={todaySummary.present} icon={UserCheck} color="green" />
                <KpiCard title={t('Late')} value={todaySummary.late} icon={Clock} color="amber" />
                <KpiCard title={t('Absent')} value={todaySummary.absent} icon={UserX} color="red" />
                <KpiCard title={t('On Leave')} value={todaySummary.onLeave} icon={CalendarX} color="indigo" />
                <KpiCard title={t('Incomplete')} value={todaySummary.incomplete} icon={AlertTriangle} color="purple" />
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t("Today's Punch Activity")}</h3>
                {todayEvents.length === 0 ? (
                    <p className="text-gray-400 dark:text-slate-500 text-sm">{t('No punches recorded today.')}</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-gray-400 dark:text-slate-500 border-b border-gray-100 dark:border-slate-800">
                                    <th className="pb-2 font-medium">{t('Employee')}</th>
                                    <th className="pb-2 font-medium">{t('Event')}</th>
                                    <th className="pb-2 font-medium">{t('Time')}</th>
                                    <th className="pb-2 font-medium">{t('Source')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-50 dark:divide-slate-800">
                                {todayEvents.slice(0, 20).map((event) => (
                                    <tr key={event.id}>
                                        <td className="py-2.5 text-gray-700 dark:text-slate-300">
                                            {event.employee?.first_name} {event.employee?.last_name}
                                        </td>
                                        <td className="py-2.5">
                                            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                                                event.event_type === 'CLOCK_IN' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                                                event.event_type === 'CLOCK_OUT' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                                                event.event_type === 'BREAK_START' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' :
                                                'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                                            }`}>
                                                {t(event.event_type?.replace('_', ' '))}
                                            </span>
                                        </td>
                                        <td className="py-2.5 text-gray-500 dark:text-slate-400">
                                            {event.event_time ? formatTime(event.event_time) : '—'}
                                        </td>
                                        <td className="py-2.5 text-gray-500 dark:text-slate-400">{event.source}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}
