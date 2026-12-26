import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { QRCodeSVG } from 'qrcode.react';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { ArrowLeft, Calendar, Clock, MapPin, Users, Star, Upload, CheckCircle2 } from 'lucide-react';

export default function MyActivityViewPage({ activityId, onBack }) {
    const { formatDateTime } = useDateFormatter();
    const [activity, setActivity] = useState(null);
    const [myParticipant, setMyParticipant] = useState(null);
    const [myFeedback, setMyFeedback] = useState(null);
    const [loading, setLoading] = useState(true);
    const [rsvpLoading, setRsvpLoading] = useState(false);
    const [feedbackForm, setFeedbackForm] = useState({ rating: 5, comments: '', is_anonymous: false });
    const [feedbackLoading, setFeedbackLoading] = useState(false);
    const [uploading, setUploading] = useState(false);
    const toast = useToast();

    const fetchActivity = useCallback(async ({ silent = false } = {}) => {
        try {
            const res = await axios.get(`api/self/activities/${activityId}`);
            setActivity(res.data.data);
            setMyParticipant(res.data.my_participant);
            setMyFeedback(res.data.my_feedback);
        } catch (err) {
            if (!silent) toast.error('Failed to load activity');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [activityId, toast]);

    useEffect(() => { fetchActivity(); }, [fetchActivity]);
    useLiveRefresh(() => fetchActivity({ silent: true }));

    const handleRsvp = async (rsvpStatus) => {
        setRsvpLoading(true);
        try {
            const res = await axios.post(`api/self/activities/${activityId}/rsvp`, { rsvp_status: rsvpStatus });
            toast.success(`RSVP: ${rsvpStatus}`);
            setMyParticipant(res.data.data);
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'RSVP failed');
        } finally {
            setRsvpLoading(false);
        }
    };

    const handleFeedbackSubmit = async (e) => {
        e.preventDefault();
        setFeedbackLoading(true);
        try {
            await axios.post(`api/self/activities/${activityId}/feedback`, feedbackForm);
            toast.success('Feedback submitted');
            fetchActivity();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit feedback');
        } finally {
            setFeedbackLoading(false);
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
            await axios.post(`api/self/activities/${activityId}/media`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            toast.success('Media uploaded — pending review');
            fetchActivity();
        } catch (err) {
            toast.error('Upload failed');
        } finally {
            setUploading(false);
        }
    };

    if (loading) return <div className="text-center py-24 text-gray-400 text-sm">Loading...</div>;
    if (!activity) return <div className="text-center py-24 text-gray-400">Activity not found</div>;

    const isCompleted = activity.status === 'Completed';
    const canFeedback = isCompleted && !myFeedback;
    const myRsvp = myParticipant?.rsvp_status;

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <button onClick={onBack} className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                    <ArrowLeft className="w-5 h-5 text-slate-600 dark:text-slate-400" />
                </button>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{activity.title}</h2>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-2 space-y-6">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Description</h3>
                        <p className="text-gray-700 dark:text-slate-300 whitespace-pre-wrap">{activity.description || 'No description provided.'}</p>
                    </div>

                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">Details</h3>
                        <div className="grid grid-cols-2 gap-4 text-sm">
                            <div className="flex items-center gap-2">
                                <Calendar className="w-4 h-4 text-gray-400" />
                                <div>
                                    <p className="text-gray-400 dark:text-slate-500 text-xs">Start</p>
                                    <p className="text-gray-700 dark:text-slate-300">{formatDateTime(activity.start_datetime) || '—'}</p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <Clock className="w-4 h-4 text-gray-400" />
                                <div>
                                    <p className="text-gray-400 dark:text-slate-500 text-xs">End</p>
                                    <p className="text-gray-700 dark:text-slate-300">{formatDateTime(activity.end_datetime) || '—'}</p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <MapPin className="w-4 h-4 text-gray-400" />
                                <div>
                                    <p className="text-gray-400 dark:text-slate-500 text-xs">Location</p>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.location_type}</p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <Users className="w-4 h-4 text-gray-400" />
                                <div>
                                    <p className="text-gray-400 dark:text-slate-500 text-xs">Capacity</p>
                                    <p className="text-gray-700 dark:text-slate-300">{activity.max_capacity || 'Unlimited'}</p>
                                </div>
                            </div>
                        </div>
                        {activity.venue_address_or_link && (
                            <div className="mt-4 pt-4 border-t border-gray-100 dark:border-slate-800">
                                <p className="text-gray-400 dark:text-slate-500 text-xs mb-1">Venue / Link</p>
                                <p className="text-gray-700 dark:text-slate-300 text-sm">{activity.venue_address_or_link}</p>
                            </div>
                        )}
                    </div>

                    {activity.media && activity.media.length > 0 && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">Media Gallery</h3>
                            <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
                                {activity.media.map((m) => (
                                    <div key={m.id} className="relative rounded-lg overflow-hidden border border-gray-200 dark:border-slate-800">
                                        {m.media_type === 'Image' ? (
                                            <img src={m.file_url} alt={m.caption || ''} className="w-full h-32 object-cover" />
                                        ) : m.media_type === 'Video' ? (
                                            <video src={m.file_url} className="w-full h-32 object-cover" controls />
                                        ) : (
                                            <div className="w-full h-32 flex items-center justify-center bg-slate-100 dark:bg-slate-800 text-slate-400 text-xs">{m.media_type}</div>
                                        )}
                                        {!m.is_approved && (
                                            <span className="absolute bottom-1 left-1 text-[10px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-900/60 dark:text-amber-300">Pending review</span>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {canFeedback && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">Share Your Feedback</h3>
                            <form onSubmit={handleFeedbackSubmit} className="space-y-4">
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">Rating</label>
                                    <div className="flex gap-1">
                                        {[1, 2, 3, 4, 5].map((s) => (
                                            <button
                                                key={s}
                                                type="button"
                                                onClick={() => setFeedbackForm({ ...feedbackForm, rating: s })}
                                            >
                                                <Star className={`w-7 h-7 ${s <= feedbackForm.rating ? 'text-amber-400 fill-amber-400' : 'text-slate-300 dark:text-slate-600'}`} />
                                            </button>
                                        ))}
                                    </div>
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Comments</label>
                                    <textarea
                                        rows={3}
                                        value={feedbackForm.comments}
                                        onChange={(e) => setFeedbackForm({ ...feedbackForm, comments: e.target.value })}
                                        className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                                    />
                                </div>
                                <label className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-400">
                                    <input
                                        type="checkbox"
                                        checked={feedbackForm.is_anonymous}
                                        onChange={(e) => setFeedbackForm({ ...feedbackForm, is_anonymous: e.target.checked })}
                                        className="rounded"
                                    />
                                    Submit anonymously
                                </label>
                                <button
                                    type="submit"
                                    disabled={feedbackLoading}
                                    className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition disabled:opacity-50"
                                >
                                    {feedbackLoading ? 'Submitting...' : 'Submit Feedback'}
                                </button>
                            </form>
                        </div>
                    )}

                    {myFeedback && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Your Feedback</h3>
                            <div className="flex items-center gap-2 mb-2">
                                {[1, 2, 3, 4, 5].map((s) => (
                                    <Star key={s} className={`w-4 h-4 ${s <= myFeedback.rating ? 'text-amber-400 fill-amber-400' : 'text-slate-300 dark:text-slate-600'}`} />
                                ))}
                            </div>
                            {myFeedback.comments && <p className="text-sm text-gray-600 dark:text-slate-400">{myFeedback.comments}</p>}
                        </div>
                    )}
                </div>

                <div className="space-y-4">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">RSVP</h3>
                        <div className="space-y-2">
                            {['Attending', 'Interested', 'Declined'].map((status) => (
                                <button
                                    key={status}
                                    onClick={() => handleRsvp(status)}
                                    disabled={rsvpLoading}
                                    className={`w-full px-4 py-2.5 rounded-lg text-sm font-medium transition disabled:opacity-50 ${
                                        myRsvp === status
                                            ? status === 'Attending' ? 'bg-green-600 text-white'
                                                : status === 'Declined' ? 'bg-red-600 text-white'
                                                : 'bg-blue-600 text-white'
                                            : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700'
                                    }`}
                                >
                                    {myRsvp === status && <CheckCircle2 className="w-4 h-4 inline mr-2" />}
                                    {status}
                                </button>
                            ))}
                            {myRsvp === 'Waitlisted' && (
                                <div className="px-4 py-2.5 bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 rounded-lg text-sm font-medium text-center">
                                    You are on the waitlist
                                </div>
                            )}
                        </div>
                    </div>

                    {myParticipant?.ticket_hash && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 text-center">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-4">Your QR Ticket</h3>
                            <div className="flex justify-center mb-3">
                                <QRCodeSVG value={myParticipant.ticket_hash} size={180} />
                            </div>
                            <p className="text-xs text-gray-400 dark:text-slate-500 mb-2">Show this at the check-in desk</p>
                            <p className="font-mono text-[10px] text-gray-400 dark:text-slate-500 break-all select-all">{myParticipant.ticket_hash}</p>
                        </div>
                    )}

                    {activity.status !== 'Completed' && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                            <h3 className="text-sm font-semibold text-gray-500 dark:text-slate-400 mb-3">Upload Media</h3>
                            <label className="block w-full px-4 py-2 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 rounded-lg text-sm font-medium hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition cursor-pointer text-center">
                                <Upload className="w-4 h-4 inline mr-2" />
                                {uploading ? 'Uploading...' : 'Upload Photo/Video'}
                                <input type="file" className="hidden" onChange={handleMediaUpload} disabled={uploading} accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,video/quicktime" />
                            </label>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
