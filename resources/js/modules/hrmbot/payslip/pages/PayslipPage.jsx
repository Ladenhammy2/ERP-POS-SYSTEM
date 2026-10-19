import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import AsyncSelect from '../../../../components/shared/AsyncSelect';
import useServerTable from '../../../../components/shared/useServerTable';
import PayslipTable from '../components/PayslipTable';
import { Receipt, Sparkles, RefreshCw } from 'lucide-react';

export default function PayslipPage({ permissions = [], onAdd, onEdit, onView }) {
    const [showGenerate, setShowGenerate] = useState(false);
    const [showRegenerate, setShowRegenerate] = useState(false);
    const [generatePeriod, setGeneratePeriod] = useState('');
    const [regeneratePeriod, setRegeneratePeriod] = useState('');
    const [generating, setGenerating] = useState(false);
    const [regenerating, setRegenerating] = useState(false);
    const toast = useToast();
    const table = useServerTable('api/payslips', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    const handleDelete = async (payslip) => {
        try {
            await axios.delete(`api/payslips/${payslip.id}`);
            toast.success('Payslip deleted successfully');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete payslip');
        }
    };

    const handleApprove = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/approve`);
            toast.success('Payslip approved successfully');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to approve payslip');
        }
    };

    const handleMarkPaid = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/mark-paid`);
            toast.success('Payslip marked as paid');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to mark payslip as paid');
        }
    };

    const handleCancel = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/cancel`);
            toast.success('Payslip cancelled successfully');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel payslip');
        }
    };

    const handleGenerate = async () => {
        if (!generatePeriod) {
            toast.error('Please select a payroll period');
            return;
        }
        setGenerating(true);
        try {
            const res = await axios.post('api/payslips/generate', {
                payroll_period_id: generatePeriod,
            });
            toast.success(res.data.message);
            const dropped = res.data.data?.dropped_items || [];
            if (dropped.length) {
                const names = [...new Set(dropped.map((d) => `${d.name} (${d.currency_code})`))].slice(0, 3).join(', ');
                toast.warning(`${dropped.length} assignment(s) skipped — currency doesn't match the payslip currencies: ${names}${dropped.length > 3 ? ', …' : ''}`);
            }
            setShowGenerate(false);
            setGeneratePeriod('');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to generate payslips');
        } finally {
            setGenerating(false);
        }
    };

    const handleRegenerate = async () => {
        setRegenerating(true);
        try {
            const payload = {};
            if (regeneratePeriod) {
                payload.payroll_period_id = regeneratePeriod;
            }
            const res = await axios.post('api/payslips/regenerate', payload);
            toast.success(res.data.message);
            const dropped = res.data.data?.dropped_items || [];
            if (dropped.length) {
                const names = [...new Set(dropped.map((d) => `${d.name} (${d.currency_code})`))].slice(0, 3).join(', ');
                toast.warning(`${dropped.length} assignment(s) skipped — currency doesn't match the payslip currencies: ${names}${dropped.length > 3 ? ', …' : ''}`);
            }
            setShowRegenerate(false);
            setRegeneratePeriod('');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to regenerate payslips');
        } finally {
            setRegenerating(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Receipt className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">Payslips</h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Generate and manage employee payslips.</p>
                    </div>
                </div>
                {permissions.includes('payslip.create') && (
                    <div className="flex items-center gap-2">
                        <button
                            onClick={() => setShowGenerate(true)}
                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-violet-700 dark:text-violet-300 bg-violet-100 dark:bg-violet-900/30 rounded-lg hover:bg-violet-200 dark:hover:bg-violet-900/50 transition"
                        >
                            <Sparkles className="w-4 h-4" />
                            Bulk Generate
                        </button>
                        <button
                            onClick={() => setShowRegenerate(true)}
                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-amber-700 dark:text-amber-300 bg-amber-100 dark:bg-amber-900/30 rounded-lg hover:bg-amber-200 dark:hover:bg-amber-900/50 transition"
                        >
                            <RefreshCw className="w-4 h-4" />
                            Regenerate
                        </button>
                    </div>
                )}
            </div>

            <PayslipTable
                table={table}
                onAdd={onAdd}
                onEdit={onEdit}
                onView={onView}
                onDelete={handleDelete}
                onApprove={handleApprove}
                onMarkPaid={handleMarkPaid}
                onCancelPayslip={handleCancel}
                permissions={permissions}
            />

            {/* Bulk Generate Modal */}
            <Modal
                isOpen={showGenerate}
                onClose={() => setShowGenerate(false)}
                title="Bulk Generate Payslips"
                size="md"
            >
                <div className="space-y-4">
                    <p className="text-sm text-gray-600 dark:text-slate-400">
                        Generate draft payslips for all active employees in the selected payroll period. Existing payslips for that period will be skipped.
                    </p>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Payroll Period</label>
                        <AsyncSelect
                            value={generatePeriod}
                            onChange={(val) => setGeneratePeriod(val)}
                            endpoint="api/payroll-periods/search"
                            resolveEndpoint={(id) => `api/payroll-periods/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(p) => p.name || `#${p.id}`}
                            itemSublabel={(p) => [p.start_date, p.end_date].filter(Boolean).join(' → ') || null}
                            placeholder="Select a period"
                        />
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={() => setShowGenerate(false)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={handleGenerate}
                            disabled={generating || !generatePeriod}
                            className="px-4 py-2 text-sm font-medium text-white bg-violet-600 rounded-lg hover:bg-violet-700 disabled:opacity-50 transition"
                        >
                            {generating ? 'Generating...' : 'Generate'}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Regenerate Modal */}
            <Modal
                isOpen={showRegenerate}
                onClose={() => setShowRegenerate(false)}
                title="Regenerate Draft Payslips"
                size="md"
            >
                <div className="space-y-4">
                    <p className="text-sm text-gray-600 dark:text-slate-400">
                        Re-sync all draft payslips from the current employee allowances and deductions. Only payslips with status <span className="font-medium">Draft</span> are affected — approved and paid payslips are left untouched.
                    </p>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Payroll Period (optional)</label>
                        <AsyncSelect
                            value={regeneratePeriod}
                            onChange={(val) => setRegeneratePeriod(val)}
                            endpoint="api/payroll-periods/search"
                            resolveEndpoint={(id) => `api/payroll-periods/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(p) => p.name || `#${p.id}`}
                            itemSublabel={(p) => [p.start_date, p.end_date].filter(Boolean).join(' → ') || null}
                            placeholder="All periods"
                        />
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">
                            Leave as "All periods" to regenerate every draft payslip, or pick a specific period.
                        </p>
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={() => setShowRegenerate(false)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={handleRegenerate}
                            disabled={regenerating}
                            className="px-4 py-2 text-sm font-medium text-white bg-amber-600 rounded-lg hover:bg-amber-700 disabled:opacity-50 transition"
                        >
                            {regenerating ? 'Regenerating...' : 'Regenerate'}
                        </button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
