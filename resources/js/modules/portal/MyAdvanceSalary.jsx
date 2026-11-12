import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { DataTable, Modal, Button, FormSection, FormLabel, useCurrencyFormatter, AsyncSelect, useLiveRefresh } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { StatusBadge } from '../hrmbot/advance_salary/advanceSalaryStatus';
import { Wallet, Plus, Eye } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

export default function MyAdvanceSalary() {
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDateTime, toDateInputValue } = useDateFormatter();
    const [requests, setRequests] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('all');
    const [showForm, setShowForm] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [viewingRequest, setViewingRequest] = useState(null);
    const [form, setForm] = useState({
        amount: '',
        currency_code: '',
        reason: '',
        requested_month: toDateInputValue(new Date()).slice(0, 7),
        installments: '1',
    });
    const toast = useToast();

    const fetchRequests = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/self/advance-salary');
            setRequests(res.data.data || []);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || 'Failed to load your advance salary requests');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchRequests(); }, [fetchRequests]);
    useLiveRefresh(() => fetchRequests({ silent: true }));

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        try {
            await axios.post('api/self/advance-salary', form);
            toast.success('Advance salary request submitted successfully');
            setShowForm(false);
            setForm({ amount: '', currency_code: '', reason: '', requested_month: new Date().toISOString().slice(0, 7), installments: '1' });
            fetchRequests();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit request');
        } finally {
            setSubmitting(false);
        }
    };

    const formatMonth = (monthStr) => {
        if (!monthStr) return '—';
        const [year, month] = monthStr.split('-');
        const date = new Date(year, month - 1);
        return new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' }).format(date);
    };

    const filteredRequests = useMemo(() => {
        if (activeTab === 'all') return requests;
        return requests.filter((r) => r.status === activeTab);
    }, [requests, activeTab]);

    const counts = useMemo(() => ({
        all: requests.length,
        pending: requests.filter((r) => r.status === 'pending').length,
        approved: requests.filter((r) => r.status === 'approved').length,
        rejected: requests.filter((r) => r.status === 'rejected').length,
        stalled: requests.filter((r) => r.status === 'stalled').length,
    }), [requests]);

    const tabs = [
        { key: 'all', label: 'All', count: counts.all },
        { key: 'pending', label: 'Pending', count: counts.pending },
        { key: 'approved', label: 'Approved', count: counts.approved },
        { key: 'rejected', label: 'Rejected', count: counts.rejected },
        { key: 'stalled', label: 'Stalled', count: counts.stalled },
    ];

    const columns = [
        {
            key: 'amount',
            label: 'Amount',
            render: (row) => (
                <span className="text-sm font-semibold text-gray-700 dark:text-slate-200">
                    {formatCurrency(row.amount, row.currency_code)}
                </span>
            ),
        },
        {
            key: 'requested_month',
            label: 'Month',
            render: (row) => <span className="text-sm text-gray-600 dark:text-slate-300">{formatMonth(row.requested_month)}</span>,
        },
        {
            key: 'reason',
            label: 'Reason',
            render: (row) => <span className="text-sm text-gray-600 dark:text-slate-300 truncate max-w-xs block">{row.reason}</span>,
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'created_at',
            label: 'Requested',
            render: (row) => <span className="text-xs text-gray-400">{formatDateTime(row.created_at) || '—'}</span>,
        },
        {
            key: 'actions',
            label: 'Actions',
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    const rowActions = (row) => [
        { label: 'View', icon: Eye, onClick: () => setViewingRequest(row) },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Wallet className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">My Advance Salary</h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Request an advance on your salary and track its status.</p>
                    </div>
                </div>
                <Button
                    onClick={() => setShowForm(true)}
                    variant="primary"
                    icon={Plus}
                >
                    New Request
                </Button>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800 overflow-x-auto">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 whitespace-nowrap ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {tab.label}
                        {tab.count > 0 && (
                            <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-semibold rounded-full ${
                                activeTab === tab.key
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'
                                    : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                            }`}>
                                {tab.count}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            <DataTable
                data={filteredRequests}
                columns={columns}
                loading={loading}
                searchable
                searchKeys={['reason', 'requested_month', 'status']}
            />

            {/* New Request Modal */}
            <Modal
                isOpen={showForm}
                onClose={() => setShowForm(false)}
                title="Request Advance Salary"
                size="md"
            >
                <form onSubmit={handleSubmit} className="space-y-4">
                    <FormSection title="Request Details" columns={2}>
                        <div>
                            <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Amount *</FormLabel>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={form.amount}
                                onChange={(e) => setForm({ ...form, amount: e.target.value })}
                                required
                                className={inputClass}
                                placeholder="0.00"
                            />
                        </div>
                        <div>
                            <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Currency *</FormLabel>
                            <AsyncSelect
                                endpoint="api/currencies/search"
                                resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                                valueKey="code"
                                itemLabel={(c) => c.code || `#${c.id}`}
                                itemSublabel={(c) => c.name || null}
                                placeholder="Select currency"
                                value={form.currency_code}
                                onChange={(val) => setForm({ ...form, currency_code: val })}
                            />
                        </div>
                    </FormSection>

                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Salary Month *</FormLabel>
                        <input
                            type="month"
                            value={form.requested_month}
                            onChange={(e) => setForm({ ...form, requested_month: e.target.value })}
                            required
                            className={inputClass}
                        />
                        <p className="text-xs text-gray-400 mt-1">The month for which you are requesting the advance.</p>
                    </div>

                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Repayment Installments</FormLabel>
                        <select
                            value={form.installments}
                            onChange={(e) => setForm({ ...form, installments: e.target.value })}
                            className={inputClass}
                        >
                            {[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12].map((n) => (
                                <option key={n} value={n}>{n === 1 ? '1 — deduct in full this month' : `${n} months`}</option>
                            ))}
                        </select>
                        <p className="text-xs text-gray-400 mt-1">Spread the deduction over consecutive months — each installment is capped at your available net salary.</p>
                    </div>

                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Reason *</FormLabel>
                        <textarea
                            value={form.reason}
                            onChange={(e) => setForm({ ...form, reason: e.target.value })}
                            required
                            rows={3}
                            maxLength={500}
                            className={inputClass}
                            placeholder="Explain why you need the advance salary..."
                        />
                    </div>

                    <div className="flex gap-3">
                        <Button type="submit" variant="primary" loading={submitting}>
                            {submitting ? 'Submitting...' : 'Submit Request'}
                        </Button>
                        <Button type="button" variant="danger_outline" onClick={() => setShowForm(false)}>
                            Cancel
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* View Modal */}
            {!!viewingRequest && (
                <Modal
                    isOpen={!!viewingRequest}
                    onClose={() => setViewingRequest(null)}
                    title="Advance Salary Request Details"
                    size="md"
                >
                    <div className="space-y-3">
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <div className="text-xs text-gray-400">Amount</div>
                                <div className="text-sm font-semibold text-gray-700 dark:text-slate-300">
                                    {formatCurrency(viewingRequest.amount, viewingRequest.currency_code)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Status</div>
                                <div className="mt-1"><StatusBadge status={viewingRequest.status} /></div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Requested Month</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{formatMonth(viewingRequest.requested_month)}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Installments</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">
                                    {(viewingRequest.installments || 1) > 1
                                        ? `${viewingRequest.installments} × ${formatCurrency(Math.round(viewingRequest.amount / viewingRequest.installments * 100) / 100, viewingRequest.currency_code)}`
                                        : '1 (full amount)'}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">Requested On</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{formatDateTime(viewingRequest.created_at) || '—'}</div>
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400">Reason</div>
                            <div className="text-sm text-gray-700 dark:text-slate-300">{viewingRequest.reason}</div>
                        </div>
                        {viewingRequest.admin_remarks && (
                            <div>
                                <div className="text-xs text-gray-400">Admin Remarks</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{viewingRequest.admin_remarks}</div>
                            </div>
                        )}
                    </div>
                </Modal>
            )}
        </div>
    );
}
