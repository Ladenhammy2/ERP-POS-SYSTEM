import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { DatabaseBackup, Download, Trash2, Play, HardDrive, FileClock, CalendarClock, Binary, CloudOff, CloudUpload, Lock, BadgeCheck } from 'lucide-react';
import { DataTable, Button, DeleteConfirmation, useToast, FormSection, FormLabel, useDateFormatter, useLiveRefresh } from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const INTERVALS = [
    { value: 5, label: 'Every 5 minutes' },
    { value: 15, label: 'Every 15 minutes' },
    { value: 30, label: 'Every 30 minutes' },
    { value: 60, label: 'Hourly' },
    { value: 360, label: 'Every 6 hours' },
    { value: 720, label: 'Every 12 hours' },
    { value: 1440, label: 'Daily' },
];

function humanSize(bytes) {
    if (!bytes) return '0 KB';
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`;
}

export default function BackupsPage() {
    const toast = useToast();
    const { formatDateTime } = useDateFormatter();
    const [backups, setBackups] = useState([]);
    const [status, setStatus] = useState(null);
    const [settings, setSettings] = useState(null);
    const [loading, setLoading] = useState(true);
    const [running, setRunning] = useState(false);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);

    const load = useCallback(async ({ silent = false } = {}) => {
        try {
            const [backupsRes, statusRes, settingsRes] = await Promise.all([
                axios.get('backup/api/backups'),
                axios.get('backup/api/status'),
                axios.get('backup/api/settings'),
            ]);
            setBackups(backupsRes.data.data || []);
            setStatus(statusRes.data.data || null);
            setSettings(settingsRes.data.data || null);
        } catch (e) {
            if (!silent) toast.error(e.response?.data?.message || 'Failed to load backups');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const runNow = async () => {
        setRunning(true);
        try {
            const res = await axios.post('backup/api/backups/run');
            toast.success(`Backup created: ${res.data.data.filename}`);
            await load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Backup failed');
        } finally {
            setRunning(false);
        }
    };

    const saveSettings = async () => {
        setSaving(true);
        try {
            await axios.put('backup/api/settings', settings);
            toast.success('Backup settings saved');
            await load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to save settings');
        } finally {
            setSaving(false);
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`backup/api/backups/${encodeURIComponent(deleting.filename)}`);
            toast.success('Backup deleted');
            setDeleting(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Delete failed');
        }
    };

    const verify = async (row) => {
        try {
            const res = await axios.post(`backup/api/backups/${encodeURIComponent(row.filename)}/verify`);
            const checks = Object.entries(res.data.data.checks)
                .filter(([, v]) => v !== null)
                .map(([k, v]) => `${k}: ${v ? 'ok' : 'FAIL'}`)
                .join(', ');
            res.data.data.ok
                ? toast.success(`Verified ${row.filename} — ${checks}`)
                : toast.warning(`Verification failed for ${row.filename} — ${checks}`);
        } catch (e) {
            const checks = e.response?.data?.data?.checks;
            toast.error(`Verification failed for ${row.filename}${checks ? ' — ' + JSON.stringify(checks) : ''}`);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Database Backups</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">
                        Scheduled mysqldump snapshots stored in <code>storage/app/backups</code>. Continuous per-operation capture is covered by MariaDB binary logging.
                    </p>
                </div>
                <Button icon={Play} onClick={runNow} disabled={running || loading}>
                    {running ? 'Running…' : 'Run Backup Now'}
                </Button>
            </div>

            {/* Status cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <FileClock className="w-4 h-4" /> Last backup
                    </div>
                    <p className="text-sm font-semibold text-gray-800 dark:text-white">
                        {status?.last_run ? formatDateTime(status.last_run.created_at) : 'Never'}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <CalendarClock className="w-4 h-4" /> Next auto backup
                    </div>
                    <p className="text-sm font-semibold text-gray-800 dark:text-white">
                        {status?.enabled === false
                            ? 'Disabled'
                            : status?.next_due ? formatDateTime(status.next_due) : 'Pending'}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <HardDrive className="w-4 h-4" /> Snapshots on disk
                    </div>
                    <p className="text-sm font-semibold text-gray-800 dark:text-white">{status?.total_files ?? 0}</p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <Binary className="w-4 h-4" /> Live capture (binlog)
                    </div>
                    <p className={`text-sm font-semibold ${status?.binlog?.enabled ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>
                        {status?.binlog?.enabled ? `On · ${status.binlog.files} file(s)` : 'Off — enable in my.ini'}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <Lock className="w-4 h-4" /> Encryption at rest
                    </div>
                    <p className={`text-sm font-semibold ${status?.encryption ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>
                        {status?.encryption ? 'On — AES-256' : 'Off — set BACKUP_ENCRYPTION_KEY'}
                    </p>
                </div>
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400 mb-1">
                        {status?.offsite ? <CloudUpload className="w-4 h-4" /> : <CloudOff className="w-4 h-4" />} Offsite copy
                    </div>
                    <p className={`text-sm font-semibold ${status?.offsite ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}>
                        {status?.offsite ? 'Configured' : 'Off — set BACKUP_OFFSITE_PATH'}
                    </p>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                {/* Snapshot list */}
                <div className="lg:col-span-2">
                    <DataTable
                        title="Snapshots"
                        columns={[
                            { key: 'filename', label: 'File', render: (r) => (
                                <span className="font-mono text-xs inline-flex items-center gap-1.5">
                                    {r.filename}
                                    {r.encrypted && <span title="Encrypted at rest"><Lock className="w-3.5 h-3.5 text-emerald-600" /></span>}
                                    {r.uploaded_at && <span title="Copied offsite"><CloudUpload className="w-3.5 h-3.5 text-sky-600" /></span>}
                                    {r.kind === 'files' && <span className="text-[10px] px-1.5 py-0.5 rounded bg-indigo-100 dark:bg-indigo-900/40 text-indigo-700 dark:text-indigo-300">files</span>}
                                </span>
                            ) },
                            { key: 'size_bytes', label: 'Size', className: 'text-right', render: (r) => humanSize(r.size_bytes) },
                            { key: 'created_at', label: 'Created', render: (r) => formatDateTime(r.created_at) },
                            { key: 'duration_ms', label: 'Duration', className: 'text-right', render: (r) => r.duration_ms != null ? `${(r.duration_ms / 1000).toFixed(1)}s` : '—' },
                            { key: 'triggered_by', label: 'Trigger', render: (r) => (
                                <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                                    {r.triggered_by || '—'}
                                </span>
                            ) },
                        ]}
                        data={backups}
                        loading={loading}
                        searchable
                        emptyMessage="No backups yet — click Run Backup Now."
                        rowActions={[
                            { label: 'Verify', icon: BadgeCheck, onClick: verify },
                            { label: 'Download', icon: Download, href: (r) => `backup/api/backups/${encodeURIComponent(r.filename)}/download` },
                            { label: 'Delete', icon: Trash2, danger: true, onClick: (r) => setDeleting(r) },
                        ]}
                        showAddedOn={false}
                    />
                </div>

                {/* Settings */}
                <FormSection title="Schedule & Retention" icon={DatabaseBackup} columns={1}>
                    <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input
                            type="checkbox"
                            checked={!!settings?.enabled}
                            onChange={(e) => setSettings({ ...settings, enabled: e.target.checked })}
                        />
                        Automatic backups enabled
                    </label>
                    <div>
                        <FormLabel>Interval</FormLabel>
                        <select
                            value={settings?.interval_minutes ?? 60}
                            onChange={(e) => setSettings({ ...settings, interval_minutes: Number(e.target.value) })}
                            className={`${inputCls} mt-1.5`}
                        >
                            {INTERVALS.map((i) => (
                                <option key={i.value} value={i.value}>{i.label}</option>
                            ))}
                        </select>
                        <p className="text-xs text-slate-500 mt-1">Checked every minute by the scheduler; the dump runs when the interval has elapsed.</p>
                    </div>
                    <div>
                        <FormLabel>Keep backups for (days)</FormLabel>
                        <input
                            type="number" min="1" max="365"
                            value={settings?.retention_days ?? 14}
                            onChange={(e) => setSettings({ ...settings, retention_days: Number(e.target.value) })}
                            className={`${inputCls} mt-1.5`}
                        />
                        <p className="text-xs text-slate-500 mt-1">Older snapshots are pruned automatically after each run.</p>
                    </div>
                    <div>
                        <FormLabel>Keep at most (files)</FormLabel>
                        <input
                            type="number" min="1" max="1000"
                            value={settings?.max_files ?? 20}
                            onChange={(e) => setSettings({ ...settings, max_files: Number(e.target.value) })}
                            className={`${inputCls} mt-1.5`}
                        />
                        <p className="text-xs text-slate-500 mt-1">When a new backup pushes past this limit, the oldest file is deleted.</p>
                    </div>
                    <div>
                        <FormLabel>Total disk budget (MB)</FormLabel>
                        <input
                            type="number" min="256" max="102400"
                            value={settings?.max_total_mb ?? 2048}
                            onChange={(e) => setSettings({ ...settings, max_total_mb: Number(e.target.value) })}
                            className={`${inputCls} mt-1.5`}
                        />
                        <p className="text-xs text-slate-500 mt-1">Hard cap on all backup files combined — protects the disk a full DB can't see coming.</p>
                    </div>
                    <div className="flex justify-end">
                        <Button variant="primary" size="sm" onClick={saveSettings} disabled={saving || !settings}>
                            {saving ? 'Saving…' : 'Save'}
                        </Button>
                    </div>
                </FormSection>
            </div>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={destroy}
                itemName={deleting?.filename || ''}
            />
        </div>
    );
}
