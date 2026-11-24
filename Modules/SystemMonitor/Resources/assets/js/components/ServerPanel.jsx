import React from 'react';
import { Activity } from 'lucide-react';
import { useT } from '@shared';
import { formatMb } from './format';

function meterColor(pct) {
    if (pct === null || pct === undefined) return 'bg-slate-300 dark:bg-slate-600';
    if (pct >= 90) return 'bg-red-500';
    if (pct >= 70) return 'bg-amber-500';
    return 'bg-indigo-500';
}

function Meter({ label, pct, detail }) {
    return (
        <div>
            <div className="flex items-baseline justify-between mb-1">
                <span className="text-xs font-medium text-slate-500 dark:text-slate-400">{label}</span>
                <span className="text-xs text-slate-600 dark:text-slate-300">
                    {pct === null || pct === undefined ? 'n/a' : `${pct}%`}{detail ? ` · ${detail}` : ''}
                </span>
            </div>
            <div className="h-2 rounded-full bg-slate-100 dark:bg-slate-700 overflow-hidden">
                <div
                    className={`h-full rounded-full transition-all ${meterColor(pct)}`}
                    style={{ width: `${Math.min(pct ?? 0, 100)}%` }}
                />
            </div>
        </div>
    );
}

function Row({ label, value }) {
    return (
        <div className="flex justify-between py-1.5 text-sm">
            <span className="text-slate-500 dark:text-slate-400">{label}</span>
            <span className="font-medium text-slate-700 dark:text-slate-200">{value ?? 'n/a'}</span>
        </div>
    );
}

/**
 * Server resource card — every field renders 'n/a' when the probe can't
 * read it (Windows dev box has no /proc, no sys_getloadavg), never errors.
 */
export default function ServerPanel({ server, loading }) {
    const t = useT();
    const mem = server?.memory;
    const disk = server?.disk;
    const db = server?.database;
    const queue = server?.queue;
    const load = server?.load;

    return (
        <div className="bg-white dark:bg-slate-800 rounded-xl border border-slate-200 dark:border-slate-700 p-5">
            <div className="flex items-center gap-2 mb-4">
                <Activity className="w-4 h-4 text-slate-400" />
                <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Server Resources')}</h3>
                {loading && <span className="text-xs text-slate-400 ml-auto">{t('loading…')}</span>}
            </div>

            <div className="space-y-3 mb-4">
                <Meter
                    label={t('CPU load (1m)')}
                    pct={load ? Math.min(Math.round(load['1m'] * 100), 100) : null}
                    detail={load ? `5m ${load['5m']} · 15m ${load['15m']}` : null}
                />
                <Meter label={t('Memory')} pct={mem?.pct ?? null} detail={mem ? `${formatMb(mem.used_mb)} / ${formatMb(mem.total_mb)}` : null} />
                <Meter label={t('Disk')} pct={disk?.pct ?? null} detail={disk ? `${disk.used_gb} / ${disk.total_gb} GB` : null} />
            </div>

            <div className="divide-y divide-slate-100 dark:divide-slate-700">
                <Row label={t('DB size')} value={db ? formatMb(db.size_mb) : null} />
                <Row label={t('DB connections')} value={db?.threads_connected} />
                <Row label={t('Queue pending / failed')} value={queue ? `${queue.pending} / ${queue.failed}` : null} />
                <Row label={t('Avg API response')} value={server?.resp_ms_avg != null ? `${server.resp_ms_avg} ms` : null} />
                <Row label={t('Runtime')} value={server ? `PHP ${server.php} · Laravel ${server.laravel} · ${server.env}` : null} />
            </div>
        </div>
    );
}
