import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { DataTable, DateRangePicker, useToast, useLiveRefresh, useT } from '@shared';

export default function CrmReportsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const [matrix, setMatrix] = useState({ data: [], range: {} });
    const [conversion, setConversion] = useState([]);
    const [pipeline, setPipeline] = useState([]);
    const [range, setRange] = useState({ start: '', end: '' });
    const [loading, setLoading] = useState(true);

    const load = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const params = {};
            if (range.start) params.start_date = range.start;
            if (range.end) params.end_date = range.end;
            const [m, c, p] = await Promise.all([
                axios.get('crm/api/reports/followup-matrix', { params }),
                axios.get('crm/api/reports/conversion-by-source'),
                axios.get('crm/api/reports/pipeline'),
            ]);
            setMatrix({ data: m.data.data || [], range: m.data.range || {} });
            setConversion(c.data.data || []);
            setPipeline(p.data.data || []);
        } catch (e) {
            if (!silent) toast.error(t('Failed to load CRM reports'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [range, toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const maxDeals = Math.max(1, ...pipeline.map((r) => r.total_deals));

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('CRM Reports')}</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('Follow-up activity, lead conversion and pipeline analytics')}</p>
            </div>

            {/* Follow-up activity matrix */}
            <div className="space-y-3">
                <div className="flex items-center justify-between flex-wrap gap-2">
                    <div>
                        <h2 className="text-base font-semibold text-gray-800 dark:text-gray-200">{t('Follow-up Activity Matrix')}</h2>
                        <p className="text-xs text-slate-500">{t('Staff performance — totals by assignee for the selected period')}</p>
                    </div>
                    <DateRangePicker
                        startDate={range.start}
                        endDate={range.end}
                        onChange={(s, e) => setRange({ start: s || '', end: e || '' })}
                    />
                </div>
                <DataTable
                    title={t('Activity by Staff')}
                    columns={[
                        { key: 'name', label: t('Staff'), render: (r) => <span className="font-medium whitespace-nowrap">{r.name}</span> },
                        { key: 'total_followups', label: t('Total'), className: 'text-right', render: (r) => <span className="font-medium">{r.total_followups}</span> },
                        { key: 'completed_count', label: t('Completed'), className: 'text-right', render: (r) => <span className="text-green-600 font-medium">{r.completed_count}</span> },
                        { key: 'overdue_count', label: t('Overdue'), className: 'text-right', render: (r) => <span className="text-red-600 font-medium">{r.overdue_count}</span> },
                        { key: 'scheduled_count', label: t('Scheduled'), className: 'text-right', render: (r) => <span className="text-blue-600 font-medium">{r.scheduled_count}</span> },
                        { key: 'cancelled_count', label: t('Cancelled'), className: 'text-right', render: (r) => <span className="text-slate-500">{r.cancelled_count}</span> },
                    ]}
                    data={matrix.data}
                    loading={loading}
                    exportable
                    permissions={permissions}
                    exportFilename="crm-followup-matrix"
                    emptyMessage={t('No follow-up activity in this period.')}
                    showAddedOn={false}
                />
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Conversion by source */}
                <DataTable
                    title={t('Lead Conversion by Source')}
                    columns={[
                        { key: 'source_name', label: t('Source'), render: (r) => <span className="font-medium whitespace-nowrap">{r.source_name}</span> },
                        { key: 'total_contacts', label: t('Contacts'), className: 'text-right', render: (r) => <span className="font-medium">{r.total_contacts}</span> },
                        { key: 'converted_count', label: t('Converted'), className: 'text-right', render: (r) => <span className="text-green-600 font-medium">{r.converted_count}</span> },
                        { key: 'conversion_rate', label: t('Rate'), className: 'text-right', render: (r) => (
                            <span className="font-medium">{r.conversion_rate ?? 0}%</span>
                        ) },
                    ]}
                    data={conversion}
                    loading={loading}
                    exportable
                    permissions={permissions}
                    exportFilename="crm-conversion-by-source"
                    emptyMessage={t('No sources yet.')}
                    showAddedOn={false}
                />

                {/* Pipeline */}
                <div className="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 p-4">
                    <h2 className="text-base font-semibold text-gray-800 dark:text-gray-200 mb-1">{t('Pipeline by Stage')}</h2>
                    <p className="text-xs text-slate-500 mb-4">{t('Open leads per life stage')}</p>
                    {loading ? (
                        <p className="text-sm text-slate-400 py-8 text-center">{t('Loading…')}</p>
                    ) : pipeline.length === 0 ? (
                        <p className="text-sm text-slate-400 py-8 text-center">{t('No life stages configured.')}</p>
                    ) : (
                        <ul className="space-y-3">
                            {pipeline.map((row) => (
                                <li key={row.stage_id}>
                                    <div className="flex justify-between text-sm mb-1">
                                        <span className="font-medium text-gray-700 dark:text-gray-300">{row.stage_name}</span>
                                        <span className="text-slate-500">{row.total_deals}</span>
                                    </div>
                                    <div className="h-2.5 bg-gray-100 dark:bg-gray-800 rounded-full overflow-hidden">
                                        <div
                                            className="h-full bg-blue-500 rounded-full transition-all"
                                            style={{ width: `${(row.total_deals / maxDeals) * 100}%` }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </div>
    );
}
