import React, { useRef, useState, useEffect } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { QrCode, ScanLine, CheckCircle2, UserPlus } from 'lucide-react';
import { useT } from '../../../../components/shared';

export default function ActivityCheckIn({ activity, participants, canCheckIn = false, canManualCheckIn = false, onManualCheckIn }) {
    const t = useT();
    const { formatTime } = useDateFormatter();
    const [scanResult, setScanResult] = useState(null);
    const [scannerActive, setScannerActive] = useState(false);
    const [recentCheckIns, setRecentCheckIns] = useState([]);
    const scannerRef = useRef(null);
    const html5QrCodeRef = useRef(null);
    const toast = useToast();

    const attendingParticipants = participants.filter((p) => p.rsvp_status === 'Attending' || p.rsvp_status === 'Interested');

    const startScanner = async () => {
        setScannerActive(true);
        setScanResult(null);
    };

    const stopScanner = () => {
        if (html5QrCodeRef.current) {
            html5QrCodeRef.current.stop().catch(() => {});
            html5QrCodeRef.current = null;
        }
        setScannerActive(false);
    };

    useEffect(() => {
        if (!scannerActive) return;

        let cancelled = false;

        (async () => {
            try {
                const { Html5Qrcode } = await import('html5-qrcode');
                if (cancelled) return;

                const html5QrCode = new Html5Qrcode(scannerRef.current.id);
                html5QrCodeRef.current = html5QrCode;

                html5QrCode.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 250, height: 250 } },
                    async (decodedText) => {
                        await html5QrCode.stop();
                        html5QrCodeRef.current = null;
                        setScannerActive(false);

                        try {
                            const res = await axios.post(`api/activities/${activity.id}/check-in`, {
                                ticket_hash: decodedText,
                            });
                            setScanResult({ success: true, data: res.data.data });
                            setRecentCheckIns((prev) => [{ name: res.data.data.user?.name, time: formatTime(new Date()) }, ...prev].slice(0, 10));
                            toast.success(t('Checked in: {name}', { name: res.data.data.user?.name }));
                        } catch (err) {
                            setScanResult({ success: false, message: err.response?.data?.message || t('Check-in failed') });
                            toast.error(err.response?.data?.message || t('Check-in failed'));
                        }
                    },
                    () => {}
                );
            } catch (err) {
                toast.error(t('Failed to start camera scanner'));
                setScannerActive(false);
            }
        })();

        return () => {
            cancelled = true;
            if (html5QrCodeRef.current) {
                html5QrCodeRef.current.stop().catch(() => {});
                html5QrCodeRef.current = null;
            }
        };
    }, [scannerActive, activity.id]);

    const presentCount = participants.filter((p) => p.attendance_status === 'Present').length;
    const totalAttending = attendingParticipants.length;

    return (
        <div className="space-y-6">
            <div className="grid grid-cols-3 gap-4">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <p className="text-2xl font-bold text-green-600 dark:text-green-400">{presentCount}</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Checked In')}</p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <p className="text-2xl font-bold text-gray-800 dark:text-white">{totalAttending}</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Total Expected')}</p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 text-center">
                    <p className="text-2xl font-bold text-gray-800 dark:text-white">{totalAttending > 0 ? Math.round((presentCount / totalAttending) * 100) : 0}%</p>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('Rate')}</p>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <div className="flex items-center justify-between mb-4">
                        <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 flex items-center gap-2">
                            <ScanLine className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                            {t('QR Scanner')}
                        </h3>
                        {canCheckIn && (!scannerActive ? (
                            <button onClick={startScanner} className="px-3 py-1.5 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition">
                                {t('Start Scanning')}
                            </button>
                        ) : (
                            <button onClick={stopScanner} className="px-3 py-1.5 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 transition">
                                {t('Stop')}
                            </button>
                        ))}
                    </div>
                    <div id="qr-scanner" ref={scannerRef} className="w-full rounded-lg overflow-hidden bg-slate-900" style={{ minHeight: scannerActive ? '300px' : '0' }} />
                    {!scannerActive && !scanResult && (
                        <div className="flex flex-col items-center justify-center py-12 text-gray-400 dark:text-slate-500">
                            <QrCode className="w-12 h-12 mb-2" />
                            <p className="text-sm">{canCheckIn ? t('Click "Start Scanning" to check in participants') : t('Check-in requires the activities.check_in or activities.edit permission')}</p>
                        </div>
                    )}
                    {scanResult && (
                        <div className={`mt-4 p-4 rounded-lg ${scanResult.success ? 'bg-green-50 dark:bg-green-900/20' : 'bg-red-50 dark:bg-red-900/20'}`}>
                            {scanResult.success ? (
                                <div className="flex items-center gap-2 text-green-700 dark:text-green-400">
                                    <CheckCircle2 className="w-5 h-5" />
                                    <div>
                                        <p className="font-medium">{scanResult.data.user?.name}</p>
                                        <p className="text-xs">{t('Checked in at')} {formatTime(scanResult.data.check_in_time) || '—'}</p>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-red-600 dark:text-red-400 text-sm">{scanResult.message}</p>
                            )}
                        </div>
                    )}
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Manual Check-in')}</h3>
                    <div className="space-y-2 max-h-96 overflow-y-auto">
                        {attendingParticipants.length === 0 ? (
                            <p className="text-sm text-gray-400 dark:text-slate-500 text-center py-8">{t('No participants to check in')}</p>
                        ) : attendingParticipants.map((p) => (
                            <div key={p.id} className="flex items-center justify-between p-2 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                <div className="flex items-center gap-2">
                                    <div className="flex flex-col">
                                        <span className="text-sm font-medium text-gray-700 dark:text-slate-300">{p.user?.name}</span>
                                        <span className="text-xs text-gray-400 dark:text-slate-500">{p.user?.department?.name || '—'}</span>
                                    </div>
                                </div>
                                {p.attendance_status === 'Present' ? (
                                    <span className="inline-flex items-center gap-1 text-green-600 dark:text-green-400 text-xs font-medium">
                                        <CheckCircle2 className="w-4 h-4"  />{t('Present')}
                                    </span>
                                ) : canManualCheckIn ? (
                                    <button
                                        onClick={() => onManualCheckIn(p.user_id)}
                                        className="px-3 py-1 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 rounded-lg text-xs font-medium hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition flex items-center gap-1"
                                    >
                                        <UserPlus className="w-3.5 h-3.5"  />{t('Check In')}
                                    </button>
                                ) : (
                                    <span className="text-gray-400 text-xs">{t('Pending')}</span>
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {recentCheckIns.length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Recent Check-ins')}</h3>
                    <div className="space-y-1">
                        {recentCheckIns.map((c, i) => (
                            <div key={i} className="flex items-center justify-between text-sm py-1.5 border-b border-gray-100 dark:border-slate-800 last:border-0">
                                <span className="text-gray-700 dark:text-slate-300">{c.name}</span>
                                <span className="text-xs text-gray-400 dark:text-slate-500">{c.time}</span>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
