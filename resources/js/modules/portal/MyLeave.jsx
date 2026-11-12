import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { DataTable, Modal, useToast, AsyncSelect, DateChooser, useLiveRefresh } from '../../components/shared';
import { CalendarX, Plus } from 'lucide-react';

export default function MyLeave() {
    const [balances, setBalances] = useState([]);
    const [requests, setRequests] = useState([]);
    const [loading, setLoading] = useState(true);
    const [showForm, setShowForm] = useState(false);
    const [formLoading, setFormLoading] = useState(false);
    const [form, setForm] = useState({ leave_type_id: '', start_date: '', end_date: '', day_part: 'full', reason: '', notes: '' });
    const [totalDays, setTotalDays] = useState(0);
    const [calendarDays, setCalendarDays] = useState(0);
    const toast = useToast();

    const fetchData = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        Promise.all([
            axios.get('api/self/leave-balances').catch(() => null),
            axios.get('api/self/leave-requests').catch(() => null),
        ]).then(([lb, lr]) => {
            setBalances(lb?.data?.data || []);
            setRequests(lr?.data?.data || []);
            if (!silent) setLoading(false);
        });
    }, []);

    useEffect(() => { fetchData(); }, [fetchData]);
    useLiveRefresh(() => fetchData({ silent: true }));

    const handleSubmit = async (e) => {
        e.preventDefault();
        setFormLoading(true);
        try {
            await axios.post('api/self/leave-requests', form);
            toast.success('Leave request submitted successfully');
            setShowForm(false);
            setForm({ leave_type_id: '', start_date: '', end_date: '', day_part: 'full', reason: '', notes: '' });
            fetchData();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to submit request');
        } finally {
            setFormLoading(false);
        }
    };

    const fmt = (val) => parseFloat(val || 0).toFixed(1);

    // Server-truth working-day count — same engine the submit uses.
    useEffect(() => {
        if (!(form.start_date && form.end_date)) {
            setTotalDays(0);
            setCalendarDays(0);
            return;
        }
        const start = new Date(form.start_date);
        const end = new Date(form.end_date);
        const diff = Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1;
        setCalendarDays(diff > 0 ? diff : 0);
        setTotalDays(diff > 0 ? diff : 0);
        axios.get('api/self/leave-requests/working-days', {
            params: { start_date: form.start_date, end_date: form.end_date, day_part: form.day_part },
        })
            .then((res) => setTotalDays(parseFloat(res.data?.data?.working_days ?? diff)))
            .catch(() => {});
    }, [form.start_date, form.end_date, form.day_part]);

    // Half days are single-date — collapse back to full when the span widens.
    useEffect(() => {
        if (form.day_part !== 'full' && form.start_date !== form.end_date) {
            setForm((p) => ({ ...p, day_part: 'full' }));
        }
    }, [form.start_date, form.end_date]);

    const spansTwoYears = form.start_date && form.end_date
        && new Date(form.start_date).getFullYear() !== new Date(form.end_date).getFullYear();

    const statusStyles = {
        pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
        approved: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
        rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
        cancelled: 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-slate-400',
    };

    // Find the matching balance for the selected leave type + year
    const selectedYear = form.start_date ? new Date(form.start_date).getFullYear() : new Date().getFullYear();
    const selectedBalance = useMemo(() => {
        if (!form.leave_type_id) return null;
        return balances.find((b) =>
            String(b.leave_type_id) === String(form.leave_type_id)
            && Number(b.year) === Number(selectedYear)
        ) || null;
    }, [balances, form.leave_type_id, selectedYear]);

    const availableDays = selectedBalance ? parseFloat(selectedBalance.available_days ?? 0) : null;
    const exceedsAvailable = availableDays !== null && totalDays > availableDays;

    const balanceColumns = [
        { key: 'leave_type', label: 'Leave Type', sortable: true, render: (row) => row.leave_type?.name || '-' },
        { key: 'year', label: 'Year', sortable: true },
        { key: 'allocated_days', label: 'Allocated', sortable: true, render: (row) => fmt(row.allocated_days) },
        { key: 'used_days', label: 'Used', sortable: true, render: (row) => fmt(row.used_days) },
        {
            key: 'pending_days',
            label: 'Pending',
            sortable: false,
            render: (row) => {
                const pending = parseFloat(row.pending_days || 0);
                const colorClass = pending > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-500 dark:text-slate-400';
                return <span className={`font-medium ${colorClass}`}>{pending.toFixed(1)}</span>;
            },
        },
        {
            key: 'remaining',
            label: 'Remaining',
            sortable: false,
            render: (row) => {
                const remaining = parseFloat(row.allocated_days || 0) - parseFloat(row.used_days || 0) + parseFloat(row.carried_forward_days || 0);
                const colorClass = remaining > 0 ? 'text-green-600 dark:text-green-400' : remaining < 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-600 dark:text-slate-400';
                return <span className={`font-medium ${colorClass}`}>{remaining.toFixed(1)}</span>;
            },
        },
        {
            key: 'available_days',
            label: 'Available',
            sortable: false,
            render: (row) => {
                const available = parseFloat(row.available_days ?? (row.remaining_days - (row.pending_days || 0)));
                const colorClass = available > 0 ? 'text-indigo-600 dark:text-indigo-400' : available < 0 ? 'text-red-600 dark:text-red-400' : 'text-gray-600 dark:text-slate-400';
                return <span className={`font-bold ${colorClass}`}>{available.toFixed(1)}</span>;
            },
        },
    ];

    const requestColumns = [
        { key: 'leave_type', label: 'Leave Type', sortable: true, render: (row) => row.leave_type?.name || '-' },
        { key: 'start_date', label: 'Start Date', sortable: true },
        { key: 'end_date', label: 'End Date', sortable: true },
        {
            key: 'total_days',
            label: 'Days',
            sortable: true,
            render: (row) => (
                <span>
                    {fmt(row.total_days)}
                    {row.day_part && row.day_part !== 'full' && (
                        <span className="ml-1 text-xs text-gray-400 dark:text-slate-500">
                            ({row.day_part === 'first_half' ? 'AM' : 'PM'})
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'status',
            label: 'Status',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${statusStyles[row.status] || statusStyles.pending}`}>
                    {row.status}
                </span>
            ),
        },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">My Leave</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">View your leave balances and submit requests.</p>
                </div>
                <button
                    onClick={() => setShowForm(true)}
                    className="flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                >
                    <Plus className="w-4 h-4" /> New Request
                </button>
            </div>

            {/* Leave Balances */}
            <DataTable
                title="Leave Balances"
                columns={balanceColumns}
                data={balances}
                loading={loading}
                exportFilename="my-leave-balances"
            />

            {/* Leave Requests */}
            <DataTable
                title="Leave Requests"
                columns={requestColumns}
                data={requests}
                loading={loading}
                exportFilename="my-leave-requests"
            />

            {/* New Request Modal */}
            {showForm && (
                <Modal isOpen={showForm} onClose={() => setShowForm(false)} title="New Leave Request" size="md">
                    <form onSubmit={handleSubmit} className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Leave Type</label>
                            <AsyncSelect
                                value={form.leave_type_id}
                                onChange={(val) => setForm((prev) => ({ ...prev, leave_type_id: val }))}
                                endpoint="api/leave-types/search"
                                resolveEndpoint={(id) => `api/leave-types/${id}/lookup`}
                                valueKey="id"
                                itemLabel={(lt) => lt.name || `#${lt.id}`}
                                itemSublabel={(lt) => lt.code || null}
                                placeholder="Select leave type"
                            />
                        </div>

                        {/* Balance info for the selected leave type */}
                        {form.leave_type_id && (
                            <div className="rounded-lg border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800/50 p-3">
                                {!selectedBalance ? (
                                    <p className="text-sm text-red-600 dark:text-red-400">
                                        No leave balance allocated for this leave type in {selectedYear}. Please contact HR.
                                    </p>
                                ) : (
                                    <div className="grid grid-cols-3 sm:grid-cols-5 gap-2">
                                        <div>
                                            <div className="text-xs text-gray-500 dark:text-slate-400">Allocated</div>
                                            <div className="text-sm font-semibold text-gray-800 dark:text-slate-200">{fmt(selectedBalance.allocated_days)}</div>
                                        </div>
                                        <div>
                                            <div className="text-xs text-gray-500 dark:text-slate-400">Used</div>
                                            <div className="text-sm font-semibold text-gray-800 dark:text-slate-200">{fmt(selectedBalance.used_days)}</div>
                                        </div>
                                        <div>
                                            <div className="text-xs text-gray-500 dark:text-slate-400">Pending</div>
                                            <div className="text-sm font-semibold text-amber-600 dark:text-amber-400">{fmt(selectedBalance.pending_days)}</div>
                                        </div>
                                        <div>
                                            <div className="text-xs text-gray-500 dark:text-slate-400">Remaining</div>
                                            <div className="text-sm font-semibold text-green-600 dark:text-green-400">{fmt(selectedBalance.remaining_days)}</div>
                                        </div>
                                        <div>
                                            <div className="text-xs text-gray-500 dark:text-slate-400">Available</div>
                                            <div className={`text-sm font-bold ${availableDays < 0 ? 'text-red-600 dark:text-red-400' : 'text-indigo-600 dark:text-indigo-400'}`}>
                                                {availableDays !== null ? availableDays.toFixed(1) : '—'}
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Start Date</label>
                                <DateChooser
                                    name="start_date"
                                    value={form.start_date}
                                    onChange={(val) => setForm({ ...form, start_date: val })}
                                    required
                                    buttonClassName="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">End Date</label>
                                <DateChooser
                                    name="end_date"
                                    value={form.end_date}
                                    onChange={(val) => setForm({ ...form, end_date: val })}
                                    required
                                    minDate={form.start_date || ''}
                                    buttonClassName="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                />
                            </div>
                        </div>
                        {form.start_date && form.start_date === form.end_date && (
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Day Part</label>
                                <select
                                    name="day_part"
                                    value={form.day_part}
                                    onChange={(e) => setForm({ ...form, day_part: e.target.value })}
                                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                >
                                    <option value="full">Full day</option>
                                    <option value="first_half">First half (morning)</option>
                                    <option value="second_half">Second half (afternoon)</option>
                                </select>
                            </div>
                        )}
                        {spansTwoYears && (
                            <div className="rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-3 text-sm text-amber-700 dark:text-amber-300">
                                This request spans two leave years — it will be split into separate year-segment requests, each drawing from its own year's balance.
                            </div>
                        )}
                        {calendarDays > 0 && (
                            <div className={`rounded-lg p-3 text-center ${exceedsAvailable || totalDays <= 0 ? 'bg-red-50 dark:bg-red-900/20' : 'bg-indigo-50 dark:bg-indigo-900/20'}`}>
                                <span className="text-sm text-gray-600 dark:text-slate-400">Total Days: </span>
                                <span className={`text-lg font-bold ${exceedsAvailable || totalDays <= 0 ? 'text-red-600 dark:text-red-400' : 'text-indigo-600 dark:text-indigo-400'}`}>{totalDays}</span>
                                {calendarDays > totalDays && (
                                    <span className="text-xs text-gray-500 dark:text-slate-400"> working days ({calendarDays} calendar days)</span>
                                )}
                                {totalDays === 0 && (
                                    <span className="block text-xs text-red-600 dark:text-red-400 mt-1">
                                        The selected range contains no working days for your schedule.
                                    </span>
                                )}
                                {exceedsAvailable && (
                                    <span className="block text-xs text-red-600 dark:text-red-400 mt-1">
                                        Requested days exceed available balance ({availableDays?.toFixed(1)} days). The request will be rejected.
                                    </span>
                                )}
                            </div>
                        )}
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Reason</label>
                            <textarea value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} rows={3} className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none" placeholder="Reason for leave..." />
                        </div>
                        <div className="flex justify-end gap-3">
                            <button type="button" onClick={() => setShowForm(false)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">Cancel</button>
                            <button type="submit" disabled={formLoading || exceedsAvailable || (calendarDays > 0 && totalDays <= 0) || (form.leave_type_id && !selectedBalance)} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">{formLoading ? 'Submitting...' : 'Create Leave Request'}</button>
                        </div>
                    </form>
                </Modal>
            )}
        </div>
    );
}
