import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { useCurrencyFormatter, useLiveRefresh } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { ArrowLeft, Users, Image as ImageIcon, Star, BarChart3, QrCode, CheckCircle2, XCircle, Clock, Upload, Trash2, Award } from 'lucide-react';
import { getCategoryMeta, getStatusMeta, getLocationMeta, getRsvpMeta } from '../components/activityConstants';
import ActivityCheckIn from '../components/ActivityCheckIn';

export default function ActivityViewPage({ activityId, permissions = [], onBack }) {
    const canEdit = permissions.includes('activities.edit');
    const canManage = permissions.includes('activities.manage');
    const canManageBadges = permissions.includes('activities.badges.manage');
    // Door staff carry the dedicated check_in grant; activities.manage
    // also scans in (it satisfies the code server-side).
    const canCheckIn = canEdit || canManage || permissions.includes('activities.check_in');
    const { formatDate, formatDateTime, formatTime } = useDateFormatter();
    const [activity, setActivity] = useState(null);
    const [myParticipant, setMyParticipant] = useState(null);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('overview');
    const [participants, setParticipants] = useState([]);
    const [media, setMedia] = useState([]);
    const [feedback, setFeedback] = useState([]);
    const [feedbackSummary, setFeedbackSummary] = useState(null);
    const [badges, setBadges] = useState([]);
    const [badgeSearch, setBadgeSearch] = useState('');
    const [analytics, setAnalytics] = useState(null);
    const [uploading, setUploading] = useState(false);
    const toast = useToast();
    const { formatAmount } = useCurrencyFormatter();

    const fetchActivity = useCallback(async ({ silent = false } = {}) => {
        try {
            const res = await axios.get(`api/activities/${activityId}`);
            setActivity(res.data.data);
            setMedia(res.data.data.media || []);
            setFeedback(res.data.data.feedback || []);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || 'Failed to load activity');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [activityId, toast]);

    const fetchParticipants = useCallback(async ({ silent = false } = {}) => {
        try {
            const res = await axios.get(`api/activities/${activityId}/participants`);
            setParticipants(res.data.data || []);
        } catch (err) {
            if (!silent) toast.error('Failed to load participants');
        }
    }, [activityId, toast]);

    const fetchFeedbackSummary = async () => {
        try {
            const res = await axios.get(`api/activities/${activityId}/feedback/summary`);
            setFeedbackSummary(res.data.data);
        } catch (err) {
            // silent
        }
    };

    const fetchBadges = async () => {
        try {
            const res = await axios.get('api/activity-badges/search', {
                params: { search: badgeSearch || undefined, limit: 30 },
            });
            setBadges(res.data.data || []);
        } catch (err) {
            // silent
        }
    };

    const fetchAnalytics = async () => {
        try {
            const res = await axios.get('api/activities/analytics');
            setAnalytics(res.data.data);
        } catch (err) {
            // silent
        }
    };

    useEffect(() => {
        fetchActivity();
    }, [fetchActivity]);

    // Company live-refresh — activity, media and feedback always update;
    // tab-scoped data refreshes only while its tab is open.
    useLiveRefresh(() => {
        fetchActivity({ silent: true });
        if (activeTab === 'participants' || activeTab === 'checkin') fetchParticipants({ silent: true });
        if (activeTab === 'feedback') fetchFeedbackSummary();
        if (activeTab === 'analytics') fetchAnalytics();
    });

    useEffect(() => {
        if (activeTab === 'participants') fetchParticipants();
        if (activeTab === 'feedback') fetchFeedbackSummary();
        if (activeTab === 'checkin') fetchParticipants();
        if (activeTab === 'analytics') fetchAnalytics();
    }, [activeTab]);

    useEffect(() => {
        if (activeTab !== 'badges') return;
        const timer = setTimeout(fetchBadges, 250);
        return () => clearTimeout(timer);
    }, [activeTab, badgeSearch]);

    const handlePublish = async () => {
        try {
            await axios.post(`api/activities/${activityId}/publish`);
            toast.success('Activity published successfully');
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to publish');
        }
    };

    const handleCancel = async () => {
        if (!confirm('Are you sure you want to cancel this activity?')) return;
        try {
            await axios.post(`api/activities/${activityId}/cancel`);
            toast.success('Activity cancelled');
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel');
        }
    };

    const handlePromoteWaitlist = async () => {
        try {
            const res = await axios.post(`api/activities/${activityId}/promote-waitlist`);
            toast.success(res.data.message || 'Participant promoted');
            fetchParticipants();
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Promotion failed');
        }
    };

    const handleManualCheckIn = async (userId) => {
        try {
            await axios.post(`api/activities/${activityId}/manual-check-in`, { user_id: userId });
            toast.success('Check-in successful');
            fetchParticipants();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Check-in failed');
        }
    };

    const handleMediaUpload = async (e) => {
        const file = e.target.files[0];
        if (!file) return;
        setUploading(true);
        const formData = new FormData();
        formData.append('file', file);
        formData.append('media_type', file.type.startsWith('video') ? 'Video' : file.type.startsWith('image') ? 'Image' : 'Document');
        try {
            await axios.post(`api/activities/${activityId}/media`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            toast.success('Media uploaded');
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Upload failed');
        } finally {
            setUploading(false);
        }
    };

    const handleMediaApprove = async (mediaId) => {
        try {
            await axios.post(`api/activity-media/${mediaId}/approve`);
            toast.success('Media approved');
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Approval failed');
        }
    };

    const handleMediaDelete = async (mediaId) => {
        if (!confirm('Delete this media?')) return;
        try {
            await axios.delete(`api/activity-media/${mediaId}`);
            toast.success('Media deleted');
            fetchActivity();
        } catch (err) {
            toast.error('Delete failed');
        }
    };

    const handleAwardBadge = async (badgeId) => {
        try {
            await axios.post(`api/activities/${activityId}/award-badge`, { badge_id: badgeId });
            toast.success('Badge awarded to present participants');
        } catch (err) {
            toast.error(err.response?.data?.message || 'Award failed');
        }
    };

    if (loading) return <div className="flex items-center justify-center py-24 text-gray-400 text-sm">Loading...</div>;
    if (!activity) return <div className="text-center py-24 text-gray-400">Activity not found</div>;

    const cat = getCategoryMeta(activity.category);
    const st = getStatusMeta(activity.status);
    const loc = getLocationMeta(activity.location_type);
    const CatIcon = cat.icon;
    const LocIcon = loc.icon;

    const tabs = [
        { key: 'overview', label: 'Overview', icon: BarChart3 },
        { key: 'participants', label: 'Participants', icon: Users },
        { key: 'media', label: 'Media', icon: ImageIcon },
        { key: 'feedback', label: 'Feedback', icon: Star },
        { key: 'checkin', label: 'Check-in', icon: QrCode },
        ...(canManageBadges ? [{ key: 'badges', label: 'Badges', icon: Award }] : []),
        { key: 'analytics', label: 'Analytics', icon: BarChart3 },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <button onClick={onBack} className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                    <ArrowLeft className="w-5 h-5 text-slate-600 dark:text-slate-400" />
                </button>
                <div className="flex-1">
                    <div className="flex items-center gap-3">
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">{activity.title}</h2>
                        <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ${st.color}`}>{st.label}</span>
                    </div>
                    <div className="flex items-center gap-3 mt-1 text-sm text-gray-500 dark:text-slate-400">
                        <span className={`inline-flex items-center gap-1 ${cat.color} px-2 py-0.5 rounded-full text-xs`}>
                            <CatIcon className="w-3 h-3" />{cat.label}
                        </span>
                        <span className="inline-flex items-center gap-1">
                            <LocIcon className="w-3.5 h-3.5" />{loc.label}
                        </span>
                    </div>
                </div>
                {activity.status === 'Draft' && canEdit && (
                    <button onClick={handlePublish} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition">
                        Publish
                    </button>
                )}
                {['Draft', 'Published', 'Ongoing'].includes(activity.status) && canManage && (
                    <button onClick={handleCancel} className="px-4 py-2 bg-red-50 text-red-600 dark:bg-red-900/30 dark:text-red-400 rounded-lg text-sm font-medium hover:bg-red-100 dark:hover:bg-red-900/50 transition">
                        Cancel
                    </button>
                )}
            </div>

            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800 overflow-x-auto">
                {tabs.map((tab) => {
                    const TabIcon = tab.icon;
                    return (
                        <button
                            key={tab.key}
                            onClick={() => setActiveTab(tab.key)}
                            className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 whitespace-nowrap ${
                                activeTab === tab.key
                                    ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                    : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                            }`}
                        >
                            <TabIcon className="w-4 h-4" />
                            {tab.label}
                        </button>
                    );
                })}
            </div>

            {activeTab === 'overview' && (
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <div className="lg:col-span-2 space-y-4">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Description</h3>
                            <p className="text-gray-700 dark:text-slate-300 whitespace-pre-wrap">{activity.description || 'No description provided.'}</p>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Details</h3>
                            <div className="grid grid-cols-2 gap-4 text-sm">
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">Start</span>
                                    <p className="text-gray-700 dark:text-slate-300">{formatDateTime(activity.start_datetime) || '—'}</p>
                                </div>
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">End</span>
                                    <p className="text-gray-700 dark:text-slate-300">{formatDateTime(activity.end_datetime) || '—'}</p>
                                </div>
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">Max Capacity</span>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.max_capacity || 'Unlimited'}</p>
                                </div>
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">RSVP Deadline</span>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.rsvp_deadline ? formatDateTime(activity.rsvp_deadline) : 'None'}</p>
                                </div>
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">Organizer</span>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.organizer?.name || '—'}</p>
                                </div>
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">Venue / Link</span>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.venue_address_or_link || '—'}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="space-y-4">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Budget</h3>
                            <div className="space-y-2 text-sm">
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Primary</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">{activity.budget ? formatAmount(activity.budget) : '—'}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Secondary</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">{activity.budget_2 ? formatAmount(activity.budget_2) : '—'}</span>
                                </div>
                                <div className="border-t border-gray-100 dark:border-slate-800 pt-2 flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Actual Cost</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">{activity.actual_cost ? formatAmount(activity.actual_cost) : '—'}</span>
                                </div>
                            </div>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Target Audience</h3>
                            <div className="space-y-3 text-sm">
                                <div>
                                    <span className="text-gray-400 dark:text-slate-500">Departments</span>
                                    {(activity.target_departments || []).length > 0 ? (
                                        <div className="flex flex-wrap gap-1.5 mt-1">
                                            {activity.target_departments.map((name) => (
                                                <span key={name} className="px-2 py-0.5 rounded-full text-xs bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">{name}</span>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-gray-700 dark:text-slate-300">Everyone in the company</p>
                                    )}
                                </div>
                                {(activity.target_audience?.locations || []).length > 0 && (
                                    <div>
                                        <span className="text-gray-400 dark:text-slate-500">Locations (informational)</span>
                                        <div className="flex flex-wrap gap-1.5 mt-1">
                                            {activity.target_audience.locations.map((name) => (
                                                <span key={name} className="px-2 py-0.5 rounded-full text-xs bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">{name}</span>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Quick Stats</h3>
                            <div className="space-y-2 text-sm">
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Attending</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">
                                        {(activity.participants || []).filter((p) => p.rsvp_status === 'Attending').length}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Waitlisted</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">
                                        {(activity.participants || []).filter((p) => p.rsvp_status === 'Waitlisted').length}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Media Items</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">{(activity.media || []).length}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">Feedback</span>
                                    <span className="text-gray-700 dark:text-slate-300 font-medium">{(activity.feedback || []).length}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {activeTab === 'participants' && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 overflow-hidden">
                    {participants.some((p) => p.rsvp_status === 'Waitlisted') && (
                        <div className="px-4 py-3 border-b border-gray-200 dark:border-slate-800 flex items-center justify-between bg-amber-50/50 dark:bg-amber-900/10">
                            <span className="text-sm text-amber-700 dark:text-amber-400">
                                {participants.filter((p) => p.rsvp_status === 'Waitlisted').length} on the waitlist — seats backfill automatically when an attendee leaves; promote manually when capacity was raised
                            </span>
                            {canManage && (
                                <button onClick={handlePromoteWaitlist} className="px-3 py-1.5 bg-amber-600 text-white rounded-lg text-xs font-medium hover:bg-amber-700 transition whitespace-nowrap ml-4">
                                    Promote next
                                </button>
                            )}
                        </div>
                    )}
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Name</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Department</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">RSVP</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Attendance</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Check-in Time</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Plus Ones</th>
                                <th className="text-left px-4 py-3 font-medium text-gray-500 dark:text-slate-400">Ticket</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100 dark:divide-slate-800">
                            {participants.length === 0 ? (
                                <tr><td colSpan={7} className="text-center py-8 text-gray-400 dark:text-slate-500">No participants yet</td></tr>
                            ) : participants.map((p) => {
                                const rsvp = getRsvpMeta(p.rsvp_status);
                                return (
                                    <tr key={p.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-4 py-3 text-gray-700 dark:text-slate-300">{p.user?.name || '—'}</td>
                                        <td className="px-4 py-3 text-gray-500 dark:text-slate-400">{p.user?.department?.name || '—'}</td>
                                        <td className="px-4 py-3">
                                            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${rsvp.color}`}>{rsvp.label}</span>
                                        </td>
                                        <td className="px-4 py-3">
                                            {p.attendance_status === 'Present' ? (
                                                <span className="inline-flex items-center gap-1 text-green-600 dark:text-green-400 text-xs font-medium">
                                                    <CheckCircle2 className="w-3.5 h-3.5" />Present
                                                </span>
                                            ) : p.attendance_status === 'Absent' ? (
                                                <span className="inline-flex items-center gap-1 text-red-600 dark:text-red-400 text-xs font-medium">
                                                    <XCircle className="w-3.5 h-3.5" />Absent
                                                </span>
                                            ) : (
                                                <span className="text-gray-400 text-xs">Pending</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-gray-500 dark:text-slate-400 text-xs">
                                            {p.check_in_time ? formatTime(p.check_in_time) : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-gray-500 dark:text-slate-400">{p.plus_ones || 0}</td>
                                        <td className="px-4 py-3">
                                            {p.ticket_hash ? (
                                                <button
                                                    type="button"
                                                    title={`${p.ticket_hash} — click to copy`}
                                                    onClick={() => {
                                                        navigator.clipboard?.writeText(p.ticket_hash);
                                                        toast.success('Ticket code copied');
                                                    }}
                                                    className="font-mono text-xs text-indigo-600 dark:text-indigo-400 hover:underline"
                                                >
                                                    {p.ticket_hash.slice(0, 12)}…
                                                </button>
                                            ) : '—'}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            {activeTab === 'media' && (
                <div className="space-y-4">
                    <div className="flex items-center justify-between">
                        <h3 className="text-lg font-semibold text-gray-800 dark:text-white">Media Gallery</h3>
                        {canManage && (
                            <label className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition cursor-pointer">
                                <Upload className="w-4 h-4 inline mr-2" />
                                {uploading ? 'Uploading...' : 'Upload Media'}
                                <input type="file" className="hidden" onChange={handleMediaUpload} disabled={uploading} accept="image/*,video/*,.pdf,.doc,.docx" />
                            </label>
                        )}
                    </div>
                    {media.length === 0 ? (
                        <div className="text-center py-12 text-gray-400 dark:text-slate-500">No media uploaded yet</div>
                    ) : (
                        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
                            {media.map((m) => (
                                <div key={m.id} className="relative group bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 overflow-hidden">
                                    {m.media_type === 'Image' ? (
                                        <img src={m.file_url} alt={m.caption || ''} className="w-full h-40 object-cover" />
                                    ) : m.media_type === 'Video' ? (
                                        <video src={m.file_url} className="w-full h-40 object-cover" controls />
                                    ) : (
                                        <div className="w-full h-40 flex items-center justify-center bg-slate-100 dark:bg-slate-800">
                                            <ImageIcon className="w-8 h-8 text-slate-400" />
                                        </div>
                                    )}
                                    <div className="p-2">
                                        <p className="text-xs text-gray-500 dark:text-slate-400 truncate">{m.caption || m.media_type}</p>
                                        <p className="text-xs text-gray-400 dark:text-slate-500">by {m.uploader?.name || 'Unknown'}</p>
                                        {!m.is_approved && (
                                            <span className="inline-block mt-1 text-[10px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">Pending review</span>
                                        )}
                                    </div>
                                    {canManage && (
                                        <div className="absolute top-2 right-2 flex gap-1.5 opacity-0 group-hover:opacity-100 transition">
                                            {!m.is_approved && (
                                                <button
                                                    onClick={() => handleMediaApprove(m.id)}
                                                    title="Approve"
                                                    className="p-1.5 bg-green-600 text-white rounded-lg"
                                                >
                                                    <CheckCircle2 className="w-3.5 h-3.5" />
                                                </button>
                                            )}
                                            <button
                                                onClick={() => handleMediaDelete(m.id)}
                                                title="Delete"
                                                className="p-1.5 bg-red-600 text-white rounded-lg"
                                            >
                                                <Trash2 className="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {activeTab === 'feedback' && (
                <div className="space-y-6">
                    {feedbackSummary && (
                        <div className="grid grid-cols-3 gap-4">
                            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                                <p className="text-3xl font-bold text-gray-800 dark:text-white">{feedbackSummary.average_rating}</p>
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Average Rating</p>
                            </div>
                            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                                <p className="text-3xl font-bold text-gray-800 dark:text-white">{feedbackSummary.total_responses}</p>
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Total Responses</p>
                            </div>
                            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4">
                                <div className="space-y-1">
                                    {[5, 4, 3, 2, 1].map((star) => (
                                        <div key={star} className="flex items-center gap-2 text-xs">
                                            <span className="text-gray-500 dark:text-slate-400 w-4">{star}★</span>
                                            <div className="flex-1 bg-slate-100 dark:bg-slate-800 rounded-full h-2">
                                                <div className="bg-amber-400 h-2 rounded-full" style={{ width: `${feedbackSummary.total_responses > 0 ? (feedbackSummary.rating_distribution[star] / feedbackSummary.total_responses) * 100 : 0}%` }} />
                                            </div>
                                            <span className="text-gray-500 dark:text-slate-400 w-6 text-right">{feedbackSummary.rating_distribution[star] || 0}</span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    )}
                    <div className="space-y-3">
                        {feedback.length === 0 ? (
                            <div className="text-center py-12 text-gray-400 dark:text-slate-500">No feedback submitted yet</div>
                        ) : feedback.map((f) => (
                            <div key={f.id} className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4">
                                <div className="flex items-center justify-between mb-2">
                                    <div className="flex items-center gap-2">
                                        <div className="flex">
                                            {[1, 2, 3, 4, 5].map((s) => (
                                                <Star key={s} className={`w-4 h-4 ${s <= f.rating ? 'text-amber-400 fill-amber-400' : 'text-slate-300 dark:text-slate-600'}`} />
                                            ))}
                                        </div>
                                        <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                                            {f.is_anonymous ? 'Anonymous' : f.user?.name || 'Unknown'}
                                        </span>
                                    </div>
                                    <span className="text-xs text-gray-400 dark:text-slate-500">
                                        {formatDate(f.submitted_at) || '—'}
                                    </span>
                                </div>
                                {f.comments && <p className="text-sm text-gray-600 dark:text-slate-400">{f.comments}</p>}
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {activeTab === 'checkin' && (
                <ActivityCheckIn
                    activity={activity}
                    participants={participants}
                    canCheckIn={canCheckIn}
                    canManualCheckIn={canManage}
                    onManualCheckIn={handleManualCheckIn}
                />
            )}

            {activeTab === 'badges' && (
                <div className="space-y-4">
                    <h3 className="text-lg font-semibold text-gray-800 dark:text-white">Award Badges</h3>
                    <p className="text-sm text-gray-500 dark:text-slate-400">Click a badge to award it to all present participants of this activity.</p>
                    <input
                        value={badgeSearch}
                        onChange={(e) => setBadgeSearch(e.target.value)}
                        className="w-full max-w-md px-3 py-2 rounded-lg border border-gray-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm text-gray-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                        placeholder="Search badges..."
                    />
                    <div className="grid grid-cols-2 lg:grid-cols-3 gap-4">
                        {badges.length === 0 ? (
                            <div className="col-span-full text-center py-8 text-gray-400 dark:text-slate-500">No badges created yet. Create badges from the Badge Management page.</div>
                        ) : badges.map((b) => (
                            <button
                                key={b.id}
                                onClick={() => handleAwardBadge(b.id)}
                                className="flex items-center gap-3 p-4 bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 hover:border-indigo-300 dark:hover:border-indigo-700 transition text-left"
                            >
                                <div className="w-10 h-10 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                    <Award className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                                </div>
                                <div className="flex-1">
                                    <p className="font-medium text-gray-800 dark:text-white">{b.name}</p>
                                    <p className="text-xs text-gray-400 dark:text-slate-500">{b.description || 'No description'}</p>
                                </div>
                            </button>
                        ))}
                    </div>
                </div>
            )}

            {activeTab === 'analytics' && analytics && (
                <div className="space-y-6">
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                            <p className="text-2xl font-bold text-gray-800 dark:text-white">{analytics.total_activities}</p>
                            <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Total Activities</p>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                            <p className="text-2xl font-bold text-gray-800 dark:text-white">{analytics.total_participants}</p>
                            <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Total Participants</p>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                            <p className="text-2xl font-bold text-gray-800 dark:text-white">{analytics.attendance_rate}%</p>
                            <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Attendance Rate</p>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                            <p className="text-2xl font-bold text-gray-800 dark:text-white">{analytics.total_present}</p>
                            <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">Total Present</p>
                        </div>
                    </div>
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">By Category</h3>
                            <div className="space-y-2">
                                {Object.entries(analytics.by_category || {}).map(([cat, count]) => (
                                    <div key={cat} className="flex items-center gap-2 text-sm">
                                        <span className="text-gray-600 dark:text-slate-400 w-32">{cat}</span>
                                        <div className="flex-1 bg-slate-100 dark:bg-slate-800 rounded-full h-3">
                                            <div className="bg-indigo-500 h-3 rounded-full" style={{ width: `${analytics.total_activities > 0 ? (count / analytics.total_activities) * 100 : 0}%` }} />
                                        </div>
                                        <span className="text-gray-500 dark:text-slate-400 w-8 text-right">{count}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">Participation by Department</h3>
                            <div className="space-y-2">
                                {Object.entries(analytics.participation_by_department || {}).map(([dept, count]) => (
                                    <div key={dept} className="flex items-center gap-2 text-sm">
                                        <span className="text-gray-600 dark:text-slate-400 w-32 truncate">{dept}</span>
                                        <div className="flex-1 bg-slate-100 dark:bg-slate-800 rounded-full h-3">
                                            <div className="bg-green-500 h-3 rounded-full" style={{ width: `${analytics.total_participants > 0 ? (count / analytics.total_participants) * 100 : 0}%` }} />
                                        </div>
                                        <span className="text-gray-500 dark:text-slate-400 w-8 text-right">{count}</span>
                                    </div>
                                ))}
                                {Object.keys(analytics.participation_by_department || {}).length === 0 && (
                                    <p className="text-sm text-gray-400 dark:text-slate-500">No data available</p>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
