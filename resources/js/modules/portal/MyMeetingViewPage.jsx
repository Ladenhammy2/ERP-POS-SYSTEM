import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh } from '../../components/shared';
import Button from '../../components/shared/Button';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { StatusBadge, TypeBadge } from '../hrmbot/meetings/components/meetingStatus';
import { ArrowLeft, Video, Calendar, Clock, MapPin, Link as LinkIcon, User, FileText, StickyNote, Users, CheckCircle2 } from 'lucide-react';

function InfoRow({ icon: Icon, label, value }) {
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-gray-400 mt-0.5 flex-shrink-0" />
            <div className="flex-1">
                <div className="text-xs text-gray-400 dark:text-slate-500">{label}</div>
                <div className="text-sm text-gray-700 dark:text-slate-300 break-words">{value || <span className="text-gray-400">—</span>}</div>
            </div>
        </div>
    );
}

export default function MyMeetingViewPage({ meetingId, onBack }) {
    const { formatDateWithDay, formatWallTime } = useDateFormatter();
    const [meeting, setMeeting] = useState(null);
    const [myAttendance, setMyAttendance] = useState(null);
    const [rsvpLoading, setRsvpLoading] = useState(false);
    const [loading, setLoading] = useState(true);
    const toast = useToast();

    const fetchMeeting = useCallback(({ silent = false } = {}) => {
        if (!meetingId) return;
        if (!silent) setLoading(true);
        axios.get(`api/self/meetings/${meetingId}`)
            .then((res) => {
                setMeeting(res.data.data);
                setMyAttendance(res.data.my_attendance || null);
            })
            .catch(() => { if (!silent) toast.error('Failed to load meeting'); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [meetingId, toast]);

    useEffect(() => { fetchMeeting(); }, [fetchMeeting]);
    useLiveRefresh(() => fetchMeeting({ silent: true }));

    const handleRsvp = async (rsvpStatus) => {
        setRsvpLoading(true);
        try {
            const res = await axios.post(`api/self/meetings/${meetingId}/rsvp`, { rsvp_status: rsvpStatus });
            setMyAttendance(res.data.data);
            toast.success(`You ${rsvpStatus} this meeting`);
            fetchMeeting();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to update your RSVP');
        } finally {
            setRsvpLoading(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-16">
                <p className="text-gray-400">Loading meeting...</p>
            </div>
        );
    }

    if (!meeting) {
        return (
            <div className="flex flex-col items-center justify-center py-16">
                <p className="text-sm text-gray-400 mb-4">Meeting not found.</p>
                <Button onClick={onBack} variant="secondary">Go Back</Button>
            </div>
        );
    }


    return (
        <div className="space-y-6">
            <button
                onClick={onBack}
                className="flex items-center gap-2 text-sm text-gray-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 transition"
            >
                <ArrowLeft className="w-4 h-4" /> Back to My Meetings
            </button>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                <div className="flex items-start justify-between gap-4">
                    <div className="flex-1 min-w-0">
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">{meeting.title}</h2>
                        <div className="flex items-center gap-2 mt-2">
                            <StatusBadge status={meeting.status} />
                            <TypeBadge type={meeting.type} />
                        </div>
                    </div>
                    {meeting.type === 'virtual' && meeting.meeting_link && (
                        <a href={meeting.meeting_link} target="_blank" rel="noopener noreferrer" className="flex-shrink-0 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition flex items-center gap-2">
                            <Video className="w-4 h-4" /> Join
                        </a>
                    )}
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">General Details</h4>
                    <InfoRow icon={Calendar} label="Date" value={formatDateWithDay(meeting.meeting_date) || '—'} />
                    <InfoRow icon={Clock} label="Time" value={`${formatWallTime(meeting.start_time)} – ${formatWallTime(meeting.end_time)}`} />
                    <InfoRow icon={User} label="Organizer" value={meeting.organizer?.name} />
                    <InfoRow icon={MapPin} label="Location" value={meeting.location} />
                    {meeting.meeting_link && (
                        <InfoRow icon={LinkIcon} label="Meeting Link" value={<a href={meeting.meeting_link} target="_blank" rel="noopener noreferrer" className="text-blue-600 dark:text-blue-400 hover:underline">{meeting.meeting_link}</a>} />
                    )}
                </div>

                <div className="space-y-6">
                    {meeting.description && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                            <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                                <FileText className="w-4 h-4 text-gray-400" /> Description
                            </h4>
                            <p className="text-sm text-gray-600 dark:text-slate-400 whitespace-pre-wrap">{meeting.description}</p>
                        </div>
                    )}

                    {meeting.agenda && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                            <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                                <FileText className="w-4 h-4 text-gray-400" /> Agenda
                            </h4>
                            <p className="text-sm text-gray-600 dark:text-slate-400 whitespace-pre-wrap">{meeting.agenda}</p>
                        </div>
                    )}
                </div>
            </div>

            {myAttendance && !['cancelled', 'completed'].includes(meeting.status) && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                        <CheckCircle2 className="w-4 h-4 text-gray-400" /> Your Response
                    </h4>
                    <div className="flex flex-wrap gap-3">
                        {[
                            { status: 'accepted', label: 'Accept', activeClass: 'bg-green-600 text-white' },
                            { status: 'declined', label: 'Decline', activeClass: 'bg-red-600 text-white' },
                        ].map(({ status, label, activeClass }) => (
                            <button
                                key={status}
                                onClick={() => handleRsvp(status)}
                                disabled={rsvpLoading}
                                className={`px-5 py-2.5 rounded-lg text-sm font-medium transition disabled:opacity-50 ${
                                    myAttendance.rsvp_status === status
                                        ? activeClass
                                        : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700'
                                }`}
                            >
                                {myAttendance.rsvp_status === status && <CheckCircle2 className="w-4 h-4 inline mr-2 -mt-0.5" />}
                                {label}
                            </button>
                        ))}
                        {myAttendance.rsvp_status === 'pending' && (
                            <span className="text-xs text-gray-400 dark:text-slate-500 self-center">No response yet</span>
                        )}
                    </div>
                </div>
            )}

            {meeting.attendees && meeting.attendees.length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                        <Users className="w-4 h-4 text-gray-400" /> Attendees ({meeting.attendees.length})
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
                                        {a.pivot.rsvp_status}
                                    </span>
                                )}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            {meeting.notes && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                        <StickyNote className="w-4 h-4 text-gray-400" /> Notes
                    </h4>
                    <p className="text-sm text-gray-600 dark:text-slate-400 whitespace-pre-wrap">{meeting.notes}</p>
                </div>
            )}
        </div>
    );
}
