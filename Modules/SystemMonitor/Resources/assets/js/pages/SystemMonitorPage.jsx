import React, { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import {
    Monitor, Users, Clock, ShoppingCart, Coins, Bell,
    ScrollText, ShieldCheck, RefreshCw,
} from 'lucide-react';
import { KpiCard, useCurrencyFormatter, useDateFormatter, useT } from '@shared';
import { canImplied } from '../permissions';
import ServerPanel from '../components/ServerPanel';
import ChartsPanel from '../components/ChartsPanel';
import OnlineUsersTab from '../components/OnlineUsersTab';
import TerminalsTab from '../components/TerminalsTab';
import ActivityTab from '../components/ActivityTab';
import AlertsTab from '../components/AlertsTab';
import SecurityTab from '../components/SecurityTab';

const REFRESH_OPTIONS = [5, 10, 15, 30, 60];

/**
 * Polls `fn` every `ms` — pauses while the document is hidden and clears
 * on unmount/interval change. Latest fn is always used (ref pattern).
 */
function usePoll(fn, ms, enabled = true) {
    const ref = useRef(fn);
    ref.current = fn;
    useEffect(() => {
        if (!enabled || !ms) return undefined;
        const tick = () => { if (!document.hidden) ref.current(); };
        const id = setInterval(tick, ms * 1000);
        return () => clearInterval(id);
    }, [ms, enabled]);
}

export default function SystemMonitorPage({ permissions = [], user = null }) {
    const t = useT();
    const TABS = [
        { key: 'users', label: t('Online Users'), icon: Users },
        { key: 'terminals', label: t('Terminals'), icon: Monitor },
        { key: 'activity', label: t('Activity Feed'), icon: ScrollText },
        { key: 'alerts', label: t('Alerts'), icon: Bell },
        { key: 'security', label: t('Security'), icon: ShieldCheck },
    ];
    const { formatCurrency } = useCurrencyFormatter();
    const { formatTime } = useDateFormatter();
    const isSuper = user?.is_superadmin === true;
    const canManage = canImplied(permissions, 'system_monitor.manage');

    const [activeTab, setActiveTab] = useState('users');
    const [autoRefresh, setAutoRefresh] = useState(10);          // seconds, 0 = off
    const [companyFilter, setCompanyFilter] = useState('');      // superadmin only
    const [branchFilter, setBranchFilter] = useState('all');
    const [companies, setCompanies] = useState([]);
    const [sessionCompanyId, setSessionCompanyId] = useState(null);
    const [branches, setBranches] = useState([]);
    const [overview, setOverview] = useState(null);
    const [metrics, setMetrics] = useState(null);
    const [updatedAt, setUpdatedAt] = useState(null);

    // Company picker (superadmin sees all; everyone else sees theirs) — the
    // branch dropdown needs a company context, so resolve it here too.
    useEffect(() => {
        axios.get('api/companies/search').then((r) => {
            setCompanies(r.data?.data || []);
            setSessionCompanyId(r.data?.current_id ?? null);
        }).catch(() => {});
    }, []);

    const branchContextCompany = companyFilter || sessionCompanyId;
    useEffect(() => {
        if (!branchContextCompany) { setBranches([]); return; }
        axios.get('api/branches/search', {
            params: isSuper ? { company_id: branchContextCompany } : {},
        }).then((r) => setBranches(r.data?.data || [])).catch(() => setBranches([]));
    }, [branchContextCompany, isSuper]);

    const params = useMemo(() => {
        const p = {};
        if (isSuper && companyFilter) p.company_id = companyFilter;
        if (branchFilter !== 'all') p.branch_id = branchFilter;
        return p;
    }, [isSuper, companyFilter, branchFilter]);

    const loadOverview = async () => {
        try {
            const res = await axios.get('system-monitor/api/overview', { params });
            setOverview(res.data);
            setUpdatedAt(new Date());
        } catch (e) { /* banner stays stale until next tick */ }
    };
    const loadMetrics = async () => {
        try {
            const res = await axios.get('system-monitor/api/metrics', { params: { ...params, minutes: 60 } });
            setMetrics(res.data);
        } catch (e) {}
    };

    useEffect(() => { loadOverview(); }, [JSON.stringify(params)]);
    useEffect(() => { loadMetrics(); }, [JSON.stringify(params)]);
    usePoll(loadOverview, autoRefresh);
    usePoll(loadMetrics, 60);

    const kpis = overview?.kpis;

    return (
        <div className="space-y-6">
            {/* Header: title + filters + refresh control */}
            <div className="flex flex-wrap items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                    <Monitor className="w-5 h-5 text-indigo-600 dark:text-indigo-400" />
                </div>
                <div className="mr-auto">
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('System Monitor')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-0.5">
                        {t('Live users, terminals, activity, resources and alerts.')}
                        {updatedAt && <span className="ml-2 text-xs">{t('Updated')} {formatTime ? formatTime(updatedAt) : updatedAt.toLocaleTimeString()}</span>}
                    </p>
                </div>

                {isSuper && (
                    <select
                        value={companyFilter}
                        onChange={(e) => setCompanyFilter(e.target.value)}
                        className="text-sm border border-gray-300 dark:border-slate-600 rounded-lg px-3 py-1.5 bg-white dark:bg-slate-800 dark:text-slate-200"
                    >
                        <option value="">{t('All companies')}</option>
                        {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                )}
                <select
                    value={branchFilter}
                    onChange={(e) => setBranchFilter(e.target.value)}
                    disabled={!branchContextCompany}
                    className="text-sm border border-gray-300 dark:border-slate-600 rounded-lg px-3 py-1.5 bg-white dark:bg-slate-800 dark:text-slate-200 disabled:opacity-50"
                >
                    <option value="all">{t('All branches')}</option>
                    {branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                </select>
                <select
                    value={autoRefresh}
                    onChange={(e) => setAutoRefresh(Number(e.target.value))}
                    className="text-sm border border-gray-300 dark:border-slate-600 rounded-lg px-3 py-1.5 bg-white dark:bg-slate-800 dark:text-slate-200"
                    title={t('Auto-refresh interval')}
                >
                    <option value={0}>{t('Auto-refresh: off')}</option>
                    {REFRESH_OPTIONS.map((s) => <option key={s} value={s}>{t('Every {s}s', { s })}</option>)}
                </select>
                <button
                    onClick={() => { loadOverview(); loadMetrics(); }}
                    className="inline-flex items-center gap-1.5 text-sm px-3 py-1.5 rounded-lg border border-gray-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800"
                >
                    <RefreshCw className="w-4 h-4" /> {t('Refresh')}
                </button>
            </div>

            {/* Summary cards */}
            <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
                <KpiCard title={t('Online Users')} value={kpis?.online_users ?? '—'} icon={Users} loading={!overview} />
                <KpiCard title={t('Open Registers')} value={kpis?.open_registers ?? '—'} icon={Clock} loading={!overview} />
                <KpiCard title={t('Sales / min')} value={kpis?.sales_per_min ?? '—'} icon={ShoppingCart} loading={!overview} subtitle={t('last 5 min avg')} />
                <KpiCard title={t('Revenue Today')} value={kpis ? formatCurrency(kpis.revenue_today) : '—'} icon={Coins} loading={!overview} />
                <KpiCard title={t('Terminals Online')} value={kpis ? `${kpis.terminals.online} / ${kpis.terminals.open}` : '—'} icon={Monitor} loading={!overview} subtitle={t('online / open')} />
                <KpiCard title={t('Open Alerts')} value={kpis?.open_alerts ?? '—'} icon={Bell} loading={!overview} />
            </div>

            {/* Server resources + trend charts */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <ServerPanel server={overview?.server} loading={!overview} />
                <ChartsPanel metrics={metrics} />
            </div>

            {/* Tabs */}
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {TABS.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {tab.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'users' && <OnlineUsersTab canManage={canManage} params={params} pollSeconds={autoRefresh} />}
            {activeTab === 'terminals' && <TerminalsTab params={params} pollSeconds={autoRefresh} />}
            {activeTab === 'activity' && <ActivityTab params={params} permissions={permissions} pollSeconds={autoRefresh} />}
            {activeTab === 'alerts' && <AlertsTab canManage={canManage} params={params} pollSeconds={autoRefresh} />}
            {activeTab === 'security' && <SecurityTab canManage={canManage} params={params} pollSeconds={autoRefresh} />}
        </div>
    );
}
