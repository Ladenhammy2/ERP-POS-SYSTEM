import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { useT } from '../../components/shared';
import { Award, Star, Trophy, Zap } from 'lucide-react';

export default function MyActivityBadges() {
    const t = useT();
    const { formatDate } = useDateFormatter();
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();

    const fetchBadges = async () => {
        try {
            const res = await axios.get('api/self/activity-badges');
            setData(res.data.data);
        } catch (err) {
            toast.error(t('Failed to load badges'));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchBadges();
    }, []);

    if (loading) return <div className="text-center py-24 text-gray-400 text-sm">{t('Loading...')}</div>;

    const badges = data?.badges || [];
    const totalPoints = data?.total_points || 0;
    const badgeCount = data?.badge_count || 0;

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Award className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Badges')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Your engagement achievements and points.')}</p>
                </div>
            </div>

            <div className="grid grid-cols-3 gap-4">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <Trophy className="w-6 h-6 text-amber-500 mx-auto mb-2" />
                    <p className="text-2xl font-bold text-gray-800 dark:text-white">{badgeCount}</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Badges Earned')}</p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <Zap className="w-6 h-6 text-indigo-500 mx-auto mb-2" />
                    <p className="text-2xl font-bold text-gray-800 dark:text-white">{totalPoints}</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Engagement Points')}</p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <Star className="w-6 h-6 text-purple-500 mx-auto mb-2" />
                    <p className="text-2xl font-bold text-gray-800 dark:text-white">{badges.length}</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Total Awards')}</p>
                </div>
            </div>

            {badges.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-12 text-center">
                    <Award className="w-12 h-12 text-gray-300 dark:text-slate-600 mx-auto mb-3" />
                    <p className="text-gray-400 dark:text-slate-500">{t('No badges earned yet. Participate in activities to earn badges!')}</p>
                </div>
            ) : (
                <div className="grid grid-cols-2 lg:grid-cols-3 gap-4">
                    {badges.map((ub, i) => (
                        <div key={i} className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                            <div className="flex items-center gap-3 mb-3">
                                <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-amber-400 to-orange-500 flex items-center justify-center">
                                    <Award className="w-6 h-6 text-white" />
                                </div>
                                <div>
                                    <p className="font-semibold text-gray-800 dark:text-white">{ub.badge?.name}</p>
                                    <p className="text-xs text-gray-400 dark:text-slate-500">
                                        {formatDate(ub.awarded_at) || '—'}
                                    </p>
                                </div>
                            </div>
                            {ub.badge?.description && (
                                <p className="text-sm text-gray-500 dark:text-slate-400 mb-2">{ub.badge.description}</p>
                            )}
                            {ub.engagement_points > 0 && (
                                <div className="flex items-center gap-1 text-xs font-medium text-indigo-600 dark:text-indigo-400">
                                    <Zap className="w-3.5 h-3.5" />
                                    {t('{n} points', { n: ub.engagement_points })}
                                </div>
                            )}
                            {ub.activity?.title && (
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-2">{t('From: {title}', { title: ub.activity.title })}</p>
                            )}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
