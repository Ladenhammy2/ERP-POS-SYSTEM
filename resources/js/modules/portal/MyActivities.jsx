import React, { useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { useT } from '../../components/shared';
import { Activity as ActivityIcon, Calendar, MapPin, Users, Clock } from 'lucide-react';

const CATEGORIES = [
    { value: 'TeamBuilding', label: t('Team Building'), color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' },
    { value: 'Wellness', label: t('Wellness'), color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' },
    { value: 'CSR', label: t('CSR'), color: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' },
    { value: 'Social', label: t('Social'), color: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300' },
    { value: 'Workshop', label: t('Workshop'), color: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' },
    { value: 'Training', label: t('Training'), color: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300' },
];

export default function MyActivities({ onView }) {
    const t = useT();
    const { formatDate, formatTime } = useDateFormatter();
    const [activities, setActivities] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeCategory, setActiveCategory] = useState('all');
    const toast = useToast();

    const fetchActivities = async () => {
        setLoading(true);
        try {
            const res = await axios.get('api/self/activities');
            setActivities(res.data.data || []);
        } catch (err) {
            toast.error(t('Failed to load activities'));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchActivities();
    }, []);

    const filtered = useMemo(() => {
        if (activeCategory === 'all') return activities;
        return activities.filter((a) => a.category === activeCategory);
    }, [activities, activeCategory]);

    const getCategoryMeta = (value) => CATEGORIES.find((c) => c.value === value) || CATEGORIES[0];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <ActivityIcon className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Activities')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View and RSVP to company activities and events.')}</p>
                </div>
            </div>

            <div className="flex gap-2 flex-wrap">
                <button
                    onClick={() => setActiveCategory('all')}
                    className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${
                        activeCategory === 'all'
                            ? 'bg-indigo-600 text-white'
                            : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700'
                    }`}
                >
                    {t('All')}
                </button>
                {CATEGORIES.map((cat) => (
                    <button
                        key={cat.value}
                        onClick={() => setActiveCategory(cat.value)}
                        className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${
                            activeCategory === cat.value
                                ? 'bg-indigo-600 text-white'
                                : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700'
                        }`}
                    >
                        {t(cat.label)}
                    </button>
                ))}
            </div>

            {loading ? (
                <div className="text-center py-12 text-gray-400 text-sm">{t('Loading...')}</div>
            ) : filtered.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-12 text-center">
                    <ActivityIcon className="w-12 h-12 text-gray-300 dark:text-slate-600 mx-auto mb-3" />
                    <p className="text-gray-400 dark:text-slate-500">{t('No activities available')}</p>
                </div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {filtered.map((activity) => {
                        const cat = getCategoryMeta(activity.category);
                        const myRsvp = activity.participants?.[0]?.rsvp_status;
                        const attending = (activity.participants || []).filter((p) => p.rsvp_status === 'Attending').length;

                        return (
                            <button
                                key={activity.id}
                                onClick={() => onView?.(activity)}
                                className="text-left bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5 hover:shadow-md transition"
                            >
                                <div className="flex items-start justify-between mb-3">
                                    <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ${cat.color}`}>
                                        {t(cat.label)}
                                    </span>
                                    {myRsvp && (
                                        <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${
                                            myRsvp === 'Attending' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' :
                                            myRsvp === 'Declined' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300' :
                                            myRsvp === 'Waitlisted' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' :
                                            'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                                        }`}>
                                            {t(myRsvp)}
                                        </span>
                                    )}
                                </div>
                                <h3 className="font-semibold text-gray-800 dark:text-white mb-2">{activity.title}</h3>
                                {activity.description && (
                                    <p className="text-sm text-gray-500 dark:text-slate-400 line-clamp-2 mb-3">{activity.description}</p>
                                )}
                                <div className="space-y-1.5 text-xs text-gray-500 dark:text-slate-400">
                                    <div className="flex items-center gap-2">
                                        <Calendar className="w-3.5 h-3.5" />
                                        {formatDate(activity.start_datetime) || '—'}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Clock className="w-3.5 h-3.5" />
                                        {formatTime(activity.start_datetime)}
                                        {' – '}
                                        {formatTime(activity.end_datetime)}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <MapPin className="w-3.5 h-3.5" />
                                        {t(activity.location_type)}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Users className="w-3.5 h-3.5" />
                                        {t('{n} attending', { n: attending })}{activity.max_capacity ? ` / ${activity.max_capacity}` : ''}
                                    </div>
                                </div>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
