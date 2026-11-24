import React, { useState, useEffect, useCallback } from 'react';
import axios from 'axios';
import { KpiCard, useToast, fetchAllPages, useLiveRefresh, useT } from '@shared';
import { canImplied } from '../permissions';
import { Users, UserCheck, CalendarClock, AlertTriangle, FileText, RefreshCw, Loader2, TrendingUp } from 'lucide-react';

export default function CrmDashboardPage({ onOpenContact, permissions = [] }) {
    const toast = useToast();
    const t = useT();
    // Stage moves PUT the contact — requires crm.leads.manage server-side.
    const canMove = canImplied(permissions, 'crm.leads.manage');
    const [stats, setStats] = useState(null);
    const [leads, setLeads] = useState([]);
    const [loading, setLoading] = useState(true);
    const [moving, setMoving] = useState(null);

    const load = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const [dashRes, leadsRes] = await Promise.all([
                axios.get('crm/api/dashboard'),
                fetchAllPages('crm/api/contacts', { type: 'lead' }),
            ]);
            setStats(dashRes.data.data);
            setLeads(leadsRes);
        } catch (e) {
            if (!silent) toast.error(t('Failed to load CRM dashboard'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const moveLead = async (lead, stageId) => {
        if (!stageId || Number(stageId) === lead.life_stage_id) return;
        setMoving(lead.id);
        try {
            await axios.put(`crm/api/contacts/${lead.id}`, { life_stage_id: Number(stageId) });
            toast.success(t('Moved {name} stage', { name: displayName(lead) }));
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to move lead'));
        } finally {
            setMoving(null);
        }
    };

    const displayName = (c) => {
        const n = `${c.first_name || ''} ${c.last_name || ''}`.trim();
        return n || c.company_name || `#${c.id}`;
    };

    if (loading && !stats) {
        return <div className="flex justify-center py-16"><Loader2 className="w-6 h-6 animate-spin text-blue-600" /></div>;
    }

    const totals = stats?.totals || {};

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
                <KpiCard title={t('Open Leads')} value={totals.leads ?? 0} icon={Users} color="blue" />
                <KpiCard title={t('Customers')} value={totals.customers ?? 0} icon={UserCheck} color="green" />
                <KpiCard title={t('Converted (Month)')} value={totals.converted_this_month ?? 0} icon={TrendingUp} color="purple" />
                <KpiCard title={t('Follow-ups Due')} value={totals.followups_today ?? 0} icon={CalendarClock} color="amber" />
                <KpiCard title={t('Overdue')} value={totals.followups_overdue ?? 0} icon={AlertTriangle} color="red" />
                <KpiCard title={t('Open Proposals')} value={totals.proposals_open ?? 0} icon={FileText} color="gray" />
            </div>

            <div className="flex items-center justify-between">
                <h2 className="text-sm font-semibold text-gray-700 dark:text-gray-300 uppercase tracking-wide">{t('Pipeline')}</h2>
                <button onClick={load} className="text-gray-500 hover:text-gray-700 dark:hover:text-gray-300" title={t('Refresh')}>
                    <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} />
                </button>
            </div>

            {/* Kanban — one column per life stage; move leads via the stage select on each card */}
            <div className="flex gap-3 overflow-x-auto pb-2">
                {(stats?.pipeline || []).map((stage) => {
                    const stageLeads = leads.filter((l) => l.life_stage_id === stage.id);
                    return (
                        <div key={stage.id} className="min-w-[220px] w-60 shrink-0 bg-gray-50 dark:bg-gray-800/50 rounded-xl border border-gray-200 dark:border-gray-700">
                            <div className="flex items-center justify-between px-3 py-2 border-b border-gray-200 dark:border-gray-700">
                                <span className="text-sm font-medium text-gray-800 dark:text-gray-200">{stage.name}</span>
                                <span className="text-xs font-semibold bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300 rounded-full px-2 py-0.5">{stage.leads}</span>
                            </div>
                            <div className="p-2 space-y-2 max-h-[480px] overflow-y-auto">
                                {stageLeads.length === 0 && (
                                    <p className="text-xs text-gray-400 text-center py-4">{t('No leads')}</p>
                                )}
                                {stageLeads.map((lead) => (
                                    <div key={lead.id} className="bg-white dark:bg-gray-900 rounded-lg border border-gray-200 dark:border-gray-700 p-2.5 shadow-sm">
                                        <button
                                            onClick={() => onOpenContact?.(lead.id)}
                                            className="text-sm font-medium text-blue-600 hover:underline dark:text-blue-400 text-left w-full truncate"
                                        >
                                            {displayName(lead)}
                                        </button>
                                        {lead.company_name && <p className="text-xs text-gray-500 truncate">{lead.company_name}</p>}
                                        <div className="flex items-center justify-between mt-2 gap-1">
                                            <span className="text-[11px] text-gray-400 truncate">{lead.source?.name || '—'}</span>
                                            <select
                                                value={lead.life_stage_id || ''}
                                                disabled={!canMove || moving === lead.id}
                                                title={canMove ? undefined : t('Requires crm.leads.manage')}
                                                onChange={(e) => moveLead(lead, e.target.value)}
                                                className="text-[11px] border border-gray-200 dark:border-gray-700 rounded px-1 py-0.5 bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-300 disabled:opacity-50 disabled:cursor-not-allowed"
                                            >
                                                {(stats?.pipeline || []).map((s) => (
                                                    <option key={s.id} value={s.id}>{s.name}</option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
