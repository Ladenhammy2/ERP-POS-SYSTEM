import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import AsyncSelect from '../../../../components/shared/AsyncSelect';
import useServerTable from '../../../../components/shared/useServerTable';
import { useT } from '../../../../components/shared';
import PayslipTable from '../components/PayslipTable';
import { Receipt, Sparkles, RefreshCw } from 'lucide-react';

export default function PayslipPage({ permissions = [], onAdd, onEdit, onView }) {
    const [showGenerate, setShowGenerate] = useState(false);
    const [showRegenerate, setShowRegenerate] = useState(false);
    const [generatePeriod, setGeneratePeriod] = useState('');
    const [regeneratePeriod, setRegeneratePeriod] = useState('');
    const [generating, setGenerating] = useState(false);
    const [regenerating, setRegenerating] = useState(false);
    const [paidModal, setPaidModal] = useState(null);
    const [paying, setPaying] = useState(false);
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const [payAccountId1, setPayAccountId1] = useState('');
    const [payAccountId2, setPayAccountId2] = useState('');
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/payslips', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    const handleDelete = async (payslip) => {
        try {
            await axios.delete(`api/payslips/${payslip.id}`);
            toast.success(t('Payslip deleted successfully'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete payslip'));
        }
    };

    const handleApprove = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/approve`);
            toast.success(t('Payslip approved successfully'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve payslip'));
        }
    };

    const handleOpenMarkPaid = (payslip) => {
        setPaidModal(payslip);
        setPayAccountId1(payslip.payment_account_id ? String(payslip.payment_account_id) : '');
        setPayAccountId2(payslip.payment_account_id_2 ? String(payslip.payment_account_id_2) : '');
        if (paymentAccounts.length === 0) {
            axios.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data?.data || []))
                .catch(() => {});
        }
    };

    const handleConfirmMarkPaid = async () => {
        if (!paidModal) return;
        setPaying(true);
        try {
            await axios.post(`api/payslips/${paidModal.id}/mark-paid`, {
                payment_account_id: payAccountId1 ? parseInt(payAccountId1, 10) : null,
                payment_account_id_2: payAccountId2 ? parseInt(payAccountId2, 10) : null,
            });
            toast.success(t('Payslip marked as paid'));
            setPaidModal(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to mark payslip as paid'));
        } finally {
            setPaying(false);
        }
    };

    const handleCancel = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/cancel`);
            toast.success(t('Payslip cancelled successfully'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel payslip'));
        }
    };

    const handleReturnToDraft = async (payslip) => {
        try {
            await axios.post(`api/payslips/${payslip.id}/return-to-draft`);
            toast.success(t('Payslip returned to draft'));
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to return payslip to draft'));
        }
    };

    const handleGenerate = async () => {
        if (!generatePeriod) {
            toast.error(t('Please select a payroll period'));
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
                toast.warning(t("{n} assignment(s) skipped — currency doesn't match the payslip currencies: {names}", { n: dropped.length, names: names + (dropped.length > 3 ? ', …' : '') }));
            }
            setShowGenerate(false);
            setGeneratePeriod('');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to generate payslips'));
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
                toast.warning(t("{n} assignment(s) skipped — currency doesn't match the payslip currencies: {names}", { n: dropped.length, names: names + (dropped.length > 3 ? ', …' : '') }));
            }
            setShowRegenerate(false);
            setRegeneratePeriod('');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to regenerate payslips'));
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
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Payslips')}</h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Generate and manage employee payslips.')}</p>
                    </div>
                </div>
                {permissions.includes('payslip.create') && (
                    <div className="flex items-center gap-2">
                        <button
                            onClick={() => setShowGenerate(true)}
                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-violet-700 dark:text-violet-300 bg-violet-100 dark:bg-violet-900/30 rounded-lg hover:bg-violet-200 dark:hover:bg-violet-900/50 transition"
                        >
                            <Sparkles className="w-4 h-4" />
                            {t('Bulk Generate')}
                        </button>
                        <button
                            onClick={() => setShowRegenerate(true)}
                            className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-amber-700 dark:text-amber-300 bg-amber-100 dark:bg-amber-900/30 rounded-lg hover:bg-amber-200 dark:hover:bg-amber-900/50 transition"
                        >
                            <RefreshCw className="w-4 h-4" />
                            {t('Regenerate')}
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
                onMarkPaid={handleOpenMarkPaid}
                onCancelPayslip={handleCancel}
                onReturnToDraft={handleReturnToDraft}
                permissions={permissions}
            />

            {/* Bulk Generate Modal */}
            <Modal
                isOpen={showGenerate}
                onClose={() => setShowGenerate(false)}
                title={t('Bulk Generate Payslips')}
                size="md"
            >
                <div className="space-y-4">
                    <p className="text-sm text-gray-600 dark:text-slate-400">
                        {t('Generate draft payslips for all active employees in the selected payroll period. Existing payslips for that period will be skipped.')}
                    </p>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Payroll Period')}</label>
                        <AsyncSelect
                            value={generatePeriod}
                            onChange={(val) => setGeneratePeriod(val)}
                            endpoint="api/payroll-periods/search"
                            resolveEndpoint={(id) => `api/payroll-periods/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(p) => p.name || `#${p.id}`}
                            itemSublabel={(p) => [p.start_date, p.end_date].filter(Boolean).join(' → ') || null}
                            placeholder={t('Select a period')}
                        />
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={() => setShowGenerate(false)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={handleGenerate}
                            disabled={generating || !generatePeriod}
                            className="px-4 py-2 text-sm font-medium text-white bg-violet-600 rounded-lg hover:bg-violet-700 disabled:opacity-50 transition"
                        >
                            {generating ? t('Generating...') : t('Generate')}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Regenerate Modal */}
            <Modal
                isOpen={showRegenerate}
                onClose={() => setShowRegenerate(false)}
                title={t('Regenerate Draft Payslips')}
                size="md"
            >
                <div className="space-y-4">
                    <p className="text-sm text-gray-600 dark:text-slate-400">
                        {t('Re-sync all draft payslips from the current employee allowances and deductions. Only payslips with status')} <span className="font-medium">{t('Draft')}</span> {t('are affected — approved and paid payslips are left untouched.')}
                    </p>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Payroll Period (optional)')}</label>
                        <AsyncSelect
                            value={regeneratePeriod}
                            onChange={(val) => setRegeneratePeriod(val)}
                            endpoint="api/payroll-periods/search"
                            resolveEndpoint={(id) => `api/payroll-periods/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(p) => p.name || `#${p.id}`}
                            itemSublabel={(p) => [p.start_date, p.end_date].filter(Boolean).join(' → ') || null}
                            placeholder={t('All periods')}
                        />
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">
                            {t('Leave as "All periods" to regenerate every draft payslip, or pick a specific period.')}
                        </p>
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={() => setShowRegenerate(false)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            type="button"
                            onClick={handleRegenerate}
                            disabled={regenerating}
                            className="px-4 py-2 text-sm font-medium text-white bg-amber-600 rounded-lg hover:bg-amber-700 disabled:opacity-50 transition"
                        >
                            {regenerating ? t('Regenerating...') : t('Regenerate')}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Mark as Paid Modal */}
            <Modal
                isOpen={!!paidModal}
                onClose={() => setPaidModal(null)}
                title={t('Mark Payslip as Paid')}
                size="md"
            >
                {paidModal && (
                    <div className="space-y-4">
                        <div className="p-3.5 rounded-lg bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 text-sm">
                            <div className="flex justify-between items-center mb-1">
                                <span className="font-semibold text-gray-800 dark:text-white">
                                    {paidModal.employee ? `${paidModal.employee.first_name || ''} ${paidModal.employee.last_name || ''}`.trim() : (paidModal.employee_name || t('Employee'))}
                                </span>
                                <span className="font-mono text-xs text-gray-500 dark:text-slate-400">
                                    {paidModal.payslip_number}
                                </span>
                            </div>
                            <div className="text-xs text-gray-500 dark:text-slate-400">
                                {paidModal.payroll_period?.name || paidModal.period_name || ''}
                            </div>
                        </div>

                        {/* Payment for Currency 1 */}
                        <div className="p-3.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 space-y-2">
                            <div className="flex justify-between items-center">
                                <span className="text-xs font-semibold text-gray-600 dark:text-slate-400 uppercase tracking-wider">
                                    {t('Primary Payout')} ({paidModal.currency_code})
                                </span>
                                <span className="text-base font-bold text-gray-900 dark:text-white">
                                    {paidModal.net_pay} {paidModal.currency_code}
                                </span>
                            </div>
                            {paymentAccounts.length > 0 && (
                                <div>
                                    <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">
                                        {t('Pay from Account')} ({paidModal.currency_code})
                                    </label>
                                    <select
                                        value={payAccountId1}
                                        onChange={(e) => setPayAccountId1(e.target.value)}
                                        className="w-full px-3 py-2 text-sm border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="">{t('Default Tender Account')}</option>
                                        {paymentAccounts.map((a) => (
                                            <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                        ))}
                                    </select>
                                </div>
                            )}
                        </div>

                        {/* Payment for Currency 2 (if present) */}
                        {paidModal.currency_code_2 && parseFloat(paidModal.net_pay_2) > 0 && (
                            <div className="p-3.5 rounded-lg border border-indigo-200 dark:border-indigo-900/50 bg-indigo-50/40 dark:bg-indigo-950/20 space-y-2">
                                <div className="flex justify-between items-center">
                                    <span className="text-xs font-semibold text-indigo-600 dark:text-indigo-400 uppercase tracking-wider">
                                        {t('Secondary Payout')} ({paidModal.currency_code_2})
                                    </span>
                                    <span className="text-base font-bold text-gray-900 dark:text-white">
                                        {paidModal.net_pay_2} {paidModal.currency_code_2}
                                    </span>
                                </div>
                                {paymentAccounts.length > 0 && (
                                    <div>
                                        <label className="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">
                                            {t('Pay from Account')} ({paidModal.currency_code_2})
                                        </label>
                                        <select
                                            value={payAccountId2}
                                            onChange={(e) => setPayAccountId2(e.target.value)}
                                            className="w-full px-3 py-2 text-sm border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 outline-none focus:ring-2 focus:ring-indigo-500"
                                        >
                                            <option value="">{t('Default Tender Account')}</option>
                                            {paymentAccounts.map((a) => (
                                                <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="flex justify-end gap-3 pt-2">
                            <button
                                type="button"
                                onClick={() => setPaidModal(null)}
                                className="px-4 py-2 text-sm font-medium text-gray-600 dark:text-slate-400 bg-transparent border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                            >
                                {t('Cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={handleConfirmMarkPaid}
                                disabled={paying}
                                className="px-4 py-2 text-sm font-medium text-white bg-green-600 rounded-lg hover:bg-green-700 disabled:opacity-50 transition"
                            >
                                {paying ? t('Processing...') : t('Confirm Paid')}
                            </button>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
