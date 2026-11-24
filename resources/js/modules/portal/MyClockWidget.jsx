import React, { useState, useEffect, useCallback } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useT } from '../../components/shared';
import { LogIn, LogOut, Coffee, Play } from 'lucide-react';

export default function MyClockWidget({ onAction }) {
    const t = useT();
    const [summary, setSummary] = useState(null);
    const [loading, setLoading] = useState(false);
    const [currentTime, setCurrentTime] = useState(new Date());
    const toast = useToast();

    const fetchSummary = useCallback(async () => {
        try {
            const res = await axios.get('api/self/attendance/my-summary');
            setSummary(res.data.data);
        } catch (err) {
            console.error('Failed to fetch summary', err);
        }
    }, []);

    useEffect(() => {
        fetchSummary();
        const timer = setInterval(() => setCurrentTime(new Date()), 1000);
        return () => clearInterval(timer);
    }, [fetchSummary]);

    const handleAction = async (type) => {
        setLoading(true);
        try {
            const endpoint = type === 'CLOCK_IN' ? 'clock-in' :
                type === 'CLOCK_OUT' ? 'clock-out' :
                type === 'BREAK_START' ? 'break/start' : 'break/end';

            await axios.post(`api/self/attendance/${endpoint}`, {
                timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            });
            toast.success(t('{action} successful', { action: t(type.replace('_', ' ')) }));
            await fetchSummary();
            if (onAction) onAction();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Action failed'));
        } finally {
            setLoading(false);
        }
    };

    const isClockedIn = summary?.is_clocked_in;
    const onBreak = summary?.on_break;

    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
            <div className="text-center mb-6">
                <p className="text-3xl font-bold text-gray-800 dark:text-white tabular-nums">
                    {currentTime.toLocaleTimeString()}
                </p>
                <p className="text-sm text-gray-400 dark:text-slate-500 mt-1">
                    {currentTime.toLocaleDateString(undefined, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })}
                </p>
            </div>

            <div className="grid grid-cols-2 gap-3">
                <button
                    onClick={() => handleAction('CLOCK_IN')}
                    disabled={loading || isClockedIn}
                    className={`flex flex-col items-center gap-2 py-4 rounded-xl border-2 transition ${
                        isClockedIn
                            ? 'border-green-200 bg-green-50 dark:border-green-900/30 dark:bg-green-900/10 text-green-600 dark:text-green-400'
                            : 'border-gray-200 dark:border-slate-700 hover:border-green-400 dark:hover:border-green-700 text-gray-600 dark:text-slate-300 hover:bg-green-50 dark:hover:bg-green-900/10'
                    } disabled:opacity-50 disabled:cursor-not-allowed`}
                >
                    <LogIn className="w-6 h-6" />
                    <span className="text-sm font-medium">{t('Clock In')}</span>
                    {isClockedIn && <span className="text-xs text-green-500">{t('Active')}</span>}
                </button>

                <button
                    onClick={() => handleAction('CLOCK_OUT')}
                    disabled={loading || !isClockedIn || onBreak}
                    className={`flex flex-col items-center gap-2 py-4 rounded-xl border-2 transition ${
                        !isClockedIn
                            ? 'border-gray-200 dark:border-slate-700 text-gray-400 dark:text-slate-600'
                            : 'border-gray-200 dark:border-slate-700 hover:border-red-400 dark:hover:border-red-700 text-gray-600 dark:text-slate-300 hover:bg-red-50 dark:hover:bg-red-900/10'
                    } disabled:opacity-50 disabled:cursor-not-allowed`}
                >
                    <LogOut className="w-6 h-6" />
                    <span className="text-sm font-medium">{t('Clock Out')}</span>
                </button>

                <button
                    onClick={() => handleAction('BREAK_START')}
                    disabled={loading || !isClockedIn || onBreak}
                    className={`flex flex-col items-center gap-2 py-4 rounded-xl border-2 transition ${
                        onBreak
                            ? 'border-amber-200 bg-amber-50 dark:border-amber-900/30 dark:bg-amber-900/10 text-amber-600 dark:text-amber-400'
                            : 'border-gray-200 dark:border-slate-700 hover:border-amber-400 dark:hover:border-amber-700 text-gray-600 dark:text-slate-300 hover:bg-amber-50 dark:hover:bg-amber-900/10'
                    } disabled:opacity-50 disabled:cursor-not-allowed`}
                >
                    <Coffee className="w-6 h-6" />
                    <span className="text-sm font-medium">{t('Break Start')}</span>
                    {onBreak && <span className="text-xs text-amber-500">{t('On Break')}</span>}
                </button>

                <button
                    onClick={() => handleAction('BREAK_END')}
                    disabled={loading || !onBreak}
                    className={`flex flex-col items-center gap-2 py-4 rounded-xl border-2 transition ${
                        !onBreak
                            ? 'border-gray-200 dark:border-slate-700 text-gray-400 dark:text-slate-600'
                            : 'border-gray-200 dark:border-slate-700 hover:border-blue-400 dark:hover:border-blue-700 text-gray-600 dark:text-slate-300 hover:bg-blue-50 dark:hover:bg-blue-900/10'
                    } disabled:opacity-50 disabled:cursor-not-allowed`}
                >
                    <Play className="w-6 h-6" />
                    <span className="text-sm font-medium">{t('Break End')}</span>
                </button>
            </div>
        </div>
    );
}
