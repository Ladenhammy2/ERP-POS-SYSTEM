import React, { useState, useEffect, useCallback } from 'react';
import axios from 'axios';
import ClockWidget from './MyClockWidget';
import { useToast } from '../../components/shared/ToastProvider';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { useT } from '../../components/shared';

const STATUS_LABELS = { PRESENT: 'Present', LATE: 'Late', ABSENT: 'Absent', ON_LEAVE: 'On Leave' };

export default function MyAttendance() {
    const t = useT();
    const { formatDate, formatTime } = useDateFormatter();
    const [history, setHistory] = useState([]);
    const [loading, setLoading] = useState(true);
    const toast = useToast();

    const fetchHistory = useCallback(async () => {
        try {
            const res = await axios.get('api/self/attendance/history');
            setHistory(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load attendance history'));
        } finally {
            setLoading(false);
        }
    }, [toast]);

    useEffect(() => {
        fetchHistory();
    }, [fetchHistory]);

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-1">
                    <ClockWidget onAction={fetchHistory} />
                </div>
                <div className="lg:col-span-2">
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                        <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Recent Attendance')}</h3>
                        {loading ? (
                            <p className="text-gray-400 dark:text-slate-500 text-sm">{t('Loading...')}</p>
                        ) : history.length === 0 ? (
                            <p className="text-gray-400 dark:text-slate-500 text-sm">{t('No attendance records yet.')}</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-gray-400 dark:text-slate-500 border-b border-gray-100 dark:border-slate-800">
                                            <th className="pb-2 font-medium">{t('Date')}</th>
                                            <th className="pb-2 font-medium">{t('Status')}</th>
                                            <th className="pb-2 font-medium">{t('In')}</th>
                                            <th className="pb-2 font-medium">{t('Out')}</th>
                                            <th className="pb-2 font-medium">{t('Worked')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-50 dark:divide-slate-800">
                                        {history.slice(0, 15).map((record) => (
                                            <tr key={record.id}>
                                                <td className="py-2.5 text-gray-700 dark:text-slate-300">{formatDate(record.work_date) || record.work_date}</td>
                                                <td className="py-2.5">
                                                    <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                                                        record.status === 'PRESENT' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' :
                                                        record.status === 'LATE' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' :
                                                        record.status === 'ABSENT' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' :
                                                        record.status === 'ON_LEAVE' ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' :
                                                        'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                                                    }`}>
                                                        {t(STATUS_LABELS[record.status] || record.status?.replace('_', ' '))}
                                                    </span>
                                                </td>
                                                <td className="py-2.5 text-gray-500 dark:text-slate-400">
                                                    {record.first_in ? formatTime(record.first_in) : '—'}
                                                </td>
                                                <td className="py-2.5 text-gray-500 dark:text-slate-400">
                                                    {record.last_out ? formatTime(record.last_out) : '—'}
                                                </td>
                                                <td className="py-2.5 text-gray-500 dark:text-slate-400">
                                                    {record.worked_minutes ? `${Math.floor(record.worked_minutes / 60)}h ${record.worked_minutes % 60}m` : '—'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
