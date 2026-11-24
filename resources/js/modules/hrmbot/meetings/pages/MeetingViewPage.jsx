import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { useLiveRefresh } from '../../../../components/shared';
import Button from '../../../../components/shared/Button';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { StatusBadge, TypeBadge, statusConfig, typeConfig } from '../components/meetingStatus';
import { useT } from '../../../../components/shared';
import { ArrowLeft, Video, Calendar, Clock, MapPin, Link as LinkIcon, User, FileText, StickyNote, Check, X, Users, PauseCircle, PlayCircle, CheckCircle2, XCircle } from 'lucide-react';

function InfoRow({ icon: Icon, label, value }) {
    const t = useT();
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-gray-400 mt-0.5 flex-shrink-0" />
            <div className="flex-1">
                <div className="text-xs text-gray-400 dark:text-slate-500">{t(label)}</div>
                <div className="text-sm text-gray-700 dark:text-slate-300 break-words">{value || <span className="text-gray-400">—</span>}</div>
            </div>
        </div>
    );
}

const TRANSITIONABLE = ['scheduled', 'started', 'postponed'];

export default function MeetingViewPage({ meetingId, onBack, onEdit, permissions = [] }) {
    const { formatDateTime, formatDateWithDay, formatWallTime } = useDateFormatter();
    const [meeting, setMeeting] = useState(null);
    const [loading, setLoading] = useState(true);
    const [transitioning, setTransitioning] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchMeeting = useCallback(async ({ silent = false } = {}) => {
        if (!meetingId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/meetings/${meetingId}`);
            setMeeting(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load meeting'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [meetingId, toast]);

    useEffect(() => { fetchMeeting(); }, [fetchMeeting]);
    useLiveRefresh(() => fetchMeeting({ silent: true }));

    const handleTransition = async (action) => {
        setTransitioning(true);
        try {
            await axios.post(`api/meetings/${meetingId}/${action}`);
            await fetchMeeting();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update meeting'));
        } finally {
            setTransitioning(false);
        }
    };

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Meetings')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading meeting...')}</p>
            </div>
        );
    }

    if (!meeting) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Meetings')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Meeting not found.')}</p>
            </div>
        );
    }

    const typeLabel = t(typeConfig[meeting.type]?.label || meeting.type);
    const statusLabel = t(statusConfig[meeting.status]?.label || meeting.status);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Video className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{meeting.title}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1 flex items-center gap-2">
                            <StatusBadge status={meeting.status} /> · <TypeBadge type={meeting.type} />
                        </p>
                    </div>
                </div>
                <div className="flex gap-2 flex-wrap justify-end">
                    {permissions.includes('meetings.edit') && meeting.status === 'scheduled' && (
                        <Button onClick={() => handleTransition('postpone')} icon={PauseCircle} variant="secondary" disabled={transitioning}>
                            {t('Postpone')}
                        </Button>
                    )}
                    {permissions.includes('meetings.edit') && meeting.status === 'postponed' && (
                        <Button onClick={() => handleTransition('resume')} icon={PlayCircle} variant="secondary" disabled={transitioning}>
                            {t('Resume')}
                        </Button>
                    )}
                    {permissions.includes('meetings.edit') && TRANSITIONABLE.includes(meeting.status) && (
                        <Button onClick={() => handleTransition('complete')} icon={CheckCircle2} variant="secondary" disabled={transitioning}>
                            {t('Mark Completed')}
                        </Button>
                    )}
                    {permissions.includes('meetings.edit') && TRANSITIONABLE.includes(meeting.status) && (
                        <Button onClick={() => handleTransition('cancel')} icon={XCircle} variant="danger" disabled={transitioning}>
                            {t('Cancel Meeting')}
                        </Button>
                    )}
                    {onEdit && permissions.includes('meetings.edit') && (
                        <Button onClick={() => onEdit(meeting)} variant="secondary">
                            {t('Edit')}
                        </Button>
                    )}
                    <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Meetings')}</Button>
                </div>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('General')}</h4>
                        <InfoRow icon={User} label="Organizer" value={meeting.organizer?.name} />
                        <InfoRow icon={Calendar} label="Date" value={formatDateWithDay(meeting.meeting_date) || '—'} />
                        <InfoRow icon={Clock} label="Time" value={`${formatWallTime(meeting.start_time)} – ${formatWallTime(meeting.end_time)}`} />
                        <InfoRow icon={FileText} label="Type" value={typeLabel} />
                        <InfoRow icon={Check} label="Status" value={statusLabel} />
                    </div>

                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Location')}</h4>
                        {(meeting.type === 'physical' || meeting.type === 'hybrid') && (
                            <InfoRow icon={MapPin} label="Physical Location" value={meeting.location} />
                        )}
                        {(meeting.type === 'virtual' || meeting.type === 'hybrid') && (
                            <div className="flex items-start gap-2 py-1.5">
                                <LinkIcon className="w-4 h-4 text-gray-400 mt-0.5 flex-shrink-0" />
                                <div className="flex-1">
                                    <div className="text-xs text-gray-400 dark:text-slate-500">{t('Meeting Link')}</div>
                                    {meeting.meeting_link ? (
                                        <a href={meeting.meeting_link} target="_blank" rel="noopener noreferrer" className="text-sm text-indigo-600 dark:text-indigo-400 hover:underline break-all">
                                            {meeting.meeting_link}
                                        </a>
                                    ) : (
                                        <div className="text-sm text-gray-400">—</div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {meeting.description && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Description')}</h4>
                    <p className="text-sm text-gray-600 dark:text-slate-400 whitespace-pre-wrap">{meeting.description}</p>
                </div>
            )}

            {meeting.agenda && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Agenda')}</h4>
                    <div className="space-y-1">
                        {meeting.agenda.split('\n').filter((line) => line.trim()).map((line, idx) => (
                            <div key={idx} className="flex items-start gap-2 text-sm text-gray-600 dark:text-slate-400">
                                <span className="text-indigo-500 font-medium flex-shrink-0">{idx + 1}.</span>
                                <span>{line.trim()}</span>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {meeting.notes && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                        <StickyNote className="w-4 h-4 text-gray-400" /> {t('Notes')}
                    </h4>
                    <p className="text-sm text-gray-600 dark:text-slate-400 whitespace-pre-wrap">{meeting.notes}</p>
                </div>
            )}

            {meeting.attendees && meeting.attendees.length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                        <Users className="w-4 h-4 text-gray-400" /> {t('Attendees')} ({meeting.attendees.length})
                    </h4>
                    <div className="flex flex-wrap gap-2">
                        {meeting.attendees.map((a) => (
                            <span
                                key={a.id}
                                className="inline-flex items-center gap-2 px-3 py-1.5 text-sm rounded-lg bg-gray-50 dark:bg-slate-800 border border-gray-200 dark:border-slate-700"
                            >
                                <span className="w-6 h-6 rounded-full bg-indigo-100 dark:bg-indigo-900/40 flex items-center justify-center text-xs font-semibold text-indigo-600 dark:text-indigo-300">
                                    {a.name?.charAt(0).toUpperCase()}
                                </span>
                                <span className="text-gray-700 dark:text-slate-300">{a.name}</span>
                                {a.pivot?.rsvp_status && a.pivot.rsvp_status !== 'pending' && (
                                    <span className={`text-xs px-1.5 py-0.5 rounded-full ${a.pivot.rsvp_status === 'accepted' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}>
                                        {t(a.pivot.rsvp_status)}
                                    </span>
                                )}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Metadata')}</h4>
                <div className="grid grid-cols-2 sm:grid-cols-3 gap-4 text-sm">
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Created By')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{meeting.creator?.name || '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Created At')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{formatDateTime(meeting.created_at) || '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Last Updated')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{formatDateTime(meeting.updated_at) || '—'}</div>
                    </div>
                </div>
            </div>
        </div>
    );
}
