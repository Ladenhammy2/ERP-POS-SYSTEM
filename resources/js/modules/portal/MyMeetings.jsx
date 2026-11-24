import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { Video, Calendar, Clock, MapPin, Link as LinkIcon, Eye, Users } from 'lucide-react';
import { StatusBadge, TypeBadge, statusConfig } from '../hrmbot/meetings/components/meetingStatus';

export default function MyMeetings({ onView }) {
    const t = useT();
    const { formatDateWithDay, formatWallTime, toDateInputValue } = useDateFormatter();
    const [meetings, setMeetings] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('upcoming');
    const toast = useToast();

    const fetchMeetings = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/self/meetings');
            setMeetings(res.data.data || []);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load your meetings'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchMeetings(); }, [fetchMeetings]);
    useLiveRefresh(() => fetchMeetings({ silent: true }));

    const today = useMemo(() => toDateInputValue(new Date()), [toDateInputValue]);
    const getMeetingDateKey = (meetingDate) => {
        if (!meetingDate) return '';
        return typeof meetingDate === 'string' ? meetingDate.slice(0, 10) : toDateInputValue(meetingDate);
    };

    const filteredMeetings = useMemo(() => {
        if (activeTab === 'upcoming') {
            return meetings.filter((m) => m.status === 'scheduled' && getMeetingDateKey(m.meeting_date) >= today);
        }
        if (activeTab === 'completed') {
            return meetings.filter((m) => m.status === 'completed');
        }
        if (activeTab === 'cancelled') {
            return meetings.filter((m) => m.status === 'cancelled' || m.status === 'postponed');
        }
        return meetings;
    }, [meetings, activeTab, today]);

    const counts = useMemo(() => ({
        all: meetings.length,
        upcoming: meetings.filter((m) => m.status === 'scheduled' && getMeetingDateKey(m.meeting_date) >= today).length,
        completed: meetings.filter((m) => m.status === 'completed').length,
        cancelled: meetings.filter((m) => m.status === 'cancelled' || m.status === 'postponed').length,
    }), [meetings, today]);

    const tabs = [
        { key: 'upcoming', label: t('Upcoming'), count: counts.upcoming },
        { key: 'all', label: t('All Meetings'), count: counts.all },
        { key: 'completed', label: t('Completed'), count: counts.completed },
        { key: 'cancelled', label: t('Cancelled'), count: counts.cancelled },
    ];


    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Video className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Meetings')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View meetings you are organizing or invited to attend.')}</p>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {tab.label}
                        {tab.count > 0 && (
                            <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-semibold rounded-full ${
                                activeTab === tab.key
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'
                                    : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                            }`}>
                                {tab.count}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            {/* Meeting Cards */}
            {loading ? (
                <div className="flex items-center justify-center py-16">
                    <p className="text-gray-400">{t('Loading your meetings...')}</p>
                </div>
            ) : filteredMeetings.length === 0 ? (
                <div className="flex flex-col items-center justify-center py-16">
                    <Video className="w-12 h-12 text-gray-300 dark:text-slate-700 mb-3" />
                    <p className="text-sm text-gray-400 dark:text-slate-500">{t('No meetings in this category.')}</p>
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {filteredMeetings.map((m) => {
                        return (
                            <div
                                key={m.id}
                                className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5 hover:shadow-md transition cursor-pointer"
                                onClick={() => onView(m)}
                            >
                                <div className="flex items-start justify-between mb-3">
                                    <div className="flex-1 min-w-0">
                                        <h3 className="text-sm font-semibold text-gray-800 dark:text-white truncate">{m.title}</h3>
                                        <div className="flex items-center gap-2 mt-1">
                                            <StatusBadge status={m.status} />
                                            <TypeBadge type={m.type} />
                                        </div>
                                    </div>
                                    <button
                                        onClick={(e) => { e.stopPropagation(); onView(m); }}
                                        className="p-1.5 text-gray-400 hover:text-indigo-600 dark:hover:text-indigo-400 transition"
                                        title={t('View Details')}
                                    >
                                        <Eye className="w-4 h-4" />
                                    </button>
                                </div>

                                <div className="space-y-1.5 text-xs text-gray-500 dark:text-slate-400">
                                    <div className="flex items-center gap-2">
                                        <Calendar className="w-3.5 h-3.5" />
                                        <span>{formatDateWithDay(m.meeting_date) || '—'}</span>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Clock className="w-3.5 h-3.5" />
                                        <span>{formatWallTime(m.start_time)} – {formatWallTime(m.end_time)}</span>
                                    </div>
                                    {m.location && (
                                        <div className="flex items-center gap-2">
                                            <MapPin className="w-3.5 h-3.5" />
                                            <span className="truncate">{m.location}</span>
                                        </div>
                                    )}
                                    {m.meeting_link && (
                                        <div className="flex items-center gap-2">
                                            <LinkIcon className="w-3.5 h-3.5" />
                                            <a href={m.meeting_link} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} className="text-blue-600 dark:text-blue-400 hover:underline truncate">
                                                {t('Join meeting')}
                                            </a>
                                        </div>
                                    )}
                                    <div className="flex items-center gap-2">
                                        <Users className="w-3.5 h-3.5" />
                                        <span>{m.organizer?.name || '—'}</span>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
