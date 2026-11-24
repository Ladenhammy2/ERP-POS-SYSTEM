import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, Button, FormContainer, FormSection, FormLabel,
    Modal, DateChooser, useCurrencyFormatter, useDateFormatter, useCompanySettings,
    PaymentFormModal, useLiveRefresh,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    ArrowLeft, Printer, Pencil, XCircle, CheckCircle, Ban,
    DollarSign, Plus, Paperclip, Download, Trash2, Send,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-700/30 dark:text-slate-400' },
    SUBMITTED: { label: t('Submitted'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PENDING_APPROVAL: { label: t('Pending'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    APPROVED: { label: t('Approved'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    REJECTED: { label: t('Rejected'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    PARTIALLY_PAID: { label: t('Partial'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const PAYMENT_METHODS = [
    { value: 'CASH', label: t('Cash') },
    { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
    { value: 'CHEQUE', label: t('Cheque') },
    { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    { value: 'CASH_UNLINKED', label: t('Cash (Unlinked)') },
    { value: 'CARD', label: t('Card') },
    { value: 'OTHER', label: t('Other') },
];

const PAYMENT_METHOD_LABELS = Object.fromEntries(PAYMENT_METHODS.map((m) => [m.value, m.label]));

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

function buildParty(expense) {
    if (expense.supplier) {
        return {
            name: expense.supplier.name,
            code: expense.supplier.code,
            phone: expense.supplier.phone,
            email: expense.supplier.email,
            address: expense.supplier.address,
        };
    }
    return {
        name: expense.payee_name || '—',
        code: null,
        phone: null,
        email: null,
        address: null,
    };
}

export default function ViewExpensePage({ expenseId, onBack, onEdit, permissions = [] }) {
    const [loading, setLoading] = useState(true);
    const [expense, setExpense] = useState(null);
    const [showPaymentModal, setShowPaymentModal] = useState(false);
    const [showCancelModal, setShowCancelModal] = useState(false);
    const [showRejectModal, setShowRejectModal] = useState(false);
    const [saving, setSaving] = useState(false);
    const [savingPayment, setSavingPayment] = useState(false);
    const { requestId: paymentRequestId, rotateRequestId: rotatePaymentRequestId, guard: paymentGuard } = useIdempotentSubmit();
    const [paymentSummary, setPaymentSummary] = useState(null);
    const [cancellationReason, setCancellationReason] = useState('');
    const [rejectionReason, setRejectionReason] = useState('');
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate, formatDateTime, toDateInputValue } = useDateFormatter();
    const { settings, company } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);

    const canView = permissions.includes('expense.view');
    const canEdit = permissions.includes('expense.edit');
    const canDelete = permissions.includes('expense.delete');
    const canPrint = permissions.includes('expense.view');
    const canApprove = permissions.includes('expense.approve');
    const canCancel = permissions.includes('expense.cancel');
    const canPay = permissions.includes('expense.pay');

    const fetchExpense = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/expenses/${expenseId}`);
            setExpense(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load expense'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [expenseId, toast]);

    useEffect(() => {
        fetchExpense();
    }, [fetchExpense]);
    useLiveRefresh(() => fetchExpense({ silent: true }));

    const handlePrint = () => {
        window.open(`api/expenses/${expenseId}/pdf`, '_blank');
    };

    const handleSubmit = async () => {
        try {
            await axios.post(`api/expenses/${expenseId}/submit`);
            toast.success(t('Expense submitted for approval'));
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to submit'));
        }
    };

    const handleApprove = async () => {
        try {
            await axios.post(`api/expenses/${expenseId}/approve`);
            toast.success(t('Expense approved'));
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve'));
        }
    };

    const handleReject = async () => {
        if (!rejectionReason) {
            toast.error(t('Please enter a rejection reason'));
            return;
        }
        setSaving(true);
        try {
            await axios.post(`api/expenses/${expenseId}/reject`, { rejection_reason: rejectionReason });
            toast.success(t('Expense rejected'));
            setShowRejectModal(false);
            setRejectionReason('');
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setSaving(false);
        }
    };

    const handleCancel = async () => {
        if (!cancellationReason) {
            toast.error(t('Please enter a cancellation reason'));
            return;
        }
        setSaving(true);
        try {
            await axios.post(`api/expenses/${expenseId}/cancel`, { cancellation_reason: cancellationReason });
            toast.success(t('Expense cancelled'));
            setShowCancelModal(false);
            setCancellationReason('');
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel'));
        } finally {
            setSaving(false);
        }
    };

    const handleOpenPayment = async () => {
        // Fetch payment summary for the shared modal
        try {
            const res = await axios.get(`api/expenses/${expenseId}/payments`);
            setPaymentSummary(res.data.summary || null);
        } catch {
            setPaymentSummary(null);
        }
        setShowPaymentModal(true);
    };

    const handleAddPayment = (formData) => paymentGuard(async () => {
        const amount = parseFloat(formData.amount);
        if (!amount || amount <= 0) {
            toast.error(t('Please enter a valid payment amount'));
            return;
        }
        setSavingPayment(true);
        try {
            await axios.post(`api/expenses/${expenseId}/payments`, {
                ...formData,
                client_request_id: paymentRequestId(),
            });
            toast.success(t('Payment recorded successfully'));
            rotatePaymentRequestId();
            setShowPaymentModal(false);
            setPaymentSummary(null);
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to record payment'));
        } finally {
            setSavingPayment(false);
        }
    });

    const handleDownloadAttachment = (attachmentId, fileName) => {
        window.open(`api/expenses/${expenseId}/attachments/${attachmentId}/download`, '_blank');
    };

    const handleDeleteAttachment = async (attachmentId) => {
        try {
            await axios.delete(`api/expenses/${expenseId}/attachments/${attachmentId}`);
            toast.success(t('Attachment deleted'));
            fetchExpense();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete attachment'));
        }
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400">{t('Loading...')}</div>
            </div>
        );
    }

    if (!expense) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400">{t('Expense not found')}</div>
            </div>
        );
    }

    const statusMeta = STATUS_META[expense.status] || STATUS_META.DRAFT;
    const payMeta = PAYMENT_STATUS_META[expense.payment_status] || PAYMENT_STATUS_META.UNPAID;
    const canAddPayment = expense.status === 'APPROVED' && parseFloat(expense.balance_due) > 0;

    return (
        <FormContainer
            title={t('Expense {no}', { no: expense.expense_number })}
            subtitle={expense.description}
            onBack={onBack}
            actions={
                <div className="flex flex-wrap gap-2">
                    {canPrint && (
                        <Button variant="secondary" size="sm" onClick={handlePrint} icon={Printer}>
                            {t('Print')}
                        </Button>
                    )}
                    {expense.status === 'DRAFT' && canEdit && (
                        <Button variant="secondary" size="sm" onClick={() => onEdit?.(expense)} icon={Pencil}>
                            {t('Edit')}
                        </Button>
                    )}
                    {expense.status === 'DRAFT' && canEdit && (
                        <Button variant="secondary" size="sm" onClick={handleSubmit} icon={Send}>
                            {t('Submit')}
                        </Button>
                    )}
                    {['SUBMITTED', 'PENDING_APPROVAL'].includes(expense.status) && canApprove && (
                        <>
                            <Button variant="primary" size="sm" onClick={handleApprove} icon={CheckCircle}>
                                {t('Approve')}
                            </Button>
                            <Button variant="danger" size="sm" onClick={() => setShowRejectModal(true)} icon={Ban}>
                                {t('Reject')}
                            </Button>
                        </>
                    )}
                    {canAddPayment && canPay && (
                        <Button variant="primary" size="sm" onClick={handleOpenPayment} icon={Plus}>
                            {t('Add Payment')}
                        </Button>
                    )}
                    {expense.status !== 'CANCELLED' && canCancel && (
                        <Button variant="danger" size="sm" onClick={() => setShowCancelModal(true)} icon={XCircle}>
                            {t('Cancel')}
                        </Button>
                    )}
                </div>
            }
        >
            {/* Status badges */}
            <div className="flex gap-3 mb-6">
                <span className={`inline-flex px-3 py-1.5 rounded-full text-sm font-medium ${statusMeta.cls}`}>
                    {t(statusMeta.label)}
                </span>
                <span className={`inline-flex px-3 py-1.5 rounded-full text-sm font-medium ${payMeta.cls}`}>
                    {t(payMeta.label)}
                </span>
            </div>

            {/* General Information */}
            <FormSection title={t('General Information')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Expense Number')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200 font-medium">{expense.expense_number}</p>
                    </div>
                    <div>
                        <FormLabel>{t('Expense Date')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200">{formatDate(expense.expense_date)}</p>
                    </div>
                    <div>
                        <FormLabel>{t('Category')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200">
                            {expense.category?.name || expense.category || 'N/A'}
                        </p>
                    </div>
                    <div>
                        <FormLabel>{t('Payee')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200">
                            {expense.payee_name || expense.supplier?.name || 'N/A'}
                        </p>
                    </div>
                    <div>
                        <FormLabel>{t('Reference No')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200">{expense.reference_no || 'N/A'}</p>
                    </div>
                    <div>
                        <FormLabel>{t('Created By')}</FormLabel>
                        <p className="text-sm text-slate-700 dark:text-slate-200">{expense.creator?.name || 'System'}</p>
                    </div>
                    {expense.approver && (
                        <>
                            <div>
                                <FormLabel>{t('Approved By')}</FormLabel>
                                <p className="text-sm text-slate-700 dark:text-slate-200">{expense.approver.name}</p>
                            </div>
                            <div>
                                <FormLabel>{t('Approved At')}</FormLabel>
                                <p className="text-sm text-slate-700 dark:text-slate-200">
                                    {expense.approved_at ? formatDateTime(expense.approved_at) : 'N/A'}
                                </p>
                            </div>
                        </>
                    )}
                </div>
            </FormSection>

            {/* Description */}
            <FormSection title={t('Description')}>
                <p className="text-sm text-slate-700 dark:text-slate-200 leading-relaxed">{expense.description}</p>
            </FormSection>

            {/* Amount Summary */}
            <FormSection title={t('Amount')}>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div className="p-4 rounded-lg bg-slate-50 dark:bg-slate-800/50">
                        <p className="text-xs text-slate-500 mb-1">{t('Expense Amount')}</p>
                        <p className="text-xl font-bold text-slate-800 dark:text-white">
                            {formatCurrency(expense.amount)}
                        </p>
                    </div>
                    <div className="p-4 rounded-lg bg-green-50 dark:bg-green-900/20">
                        <p className="text-xs text-green-600 mb-1">{t('Amount Paid')}</p>
                        <p className="text-xl font-bold text-green-700 dark:text-green-400">
                            {formatCurrency(expense.amount_paid)}
                        </p>
                    </div>
                    <div className="p-4 rounded-lg bg-red-50 dark:bg-red-900/20">
                        <p className="text-xs text-red-600 mb-1">{t('Balance Due')}</p>
                        <p className="text-xl font-bold text-red-700 dark:text-red-400">
                            {formatCurrency(expense.balance_due)}
                        </p>
                    </div>
                </div>
            </FormSection>

            {/* Payment History */}
            {expense.payments && expense.payments.length > 0 && (
                <FormSection title={t('Payment History')}>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b border-slate-200 dark:border-slate-700">
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 uppercase">{t('Payment #')}</th>
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 uppercase">{t('Date')}</th>
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 uppercase">{t('Method')}</th>
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 uppercase">{t('Reference')}</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-slate-500 uppercase">{t('Amount')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {expense.payments.map((pmt) => (
                                    <tr key={pmt.id} className="border-b border-slate-100 dark:border-slate-800">
                                        <td className="py-2 px-3 text-slate-700 dark:text-slate-200">{pmt.payment_no}</td>
                                        <td className="py-2 px-3 text-slate-600 dark:text-slate-300">{formatDate(pmt.payment_date)}</td>
                                        <td className="py-2 px-3 text-slate-600 dark:text-slate-300">
                                            {t(PAYMENT_METHOD_LABELS[pmt.payment_method] || pmt.payment_method)}
                                        </td>
                                        <td className="py-2 px-3 text-slate-600 dark:text-slate-300">{pmt.reference_no || 'N/A'}</td>
                                        <td className="py-2 px-3 text-right font-medium text-slate-700 dark:text-slate-200">
                                            {formatCurrency(pmt.amount)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            )}

            {/* Attachments */}
            {expense.attachments && expense.attachments.length > 0 && (
                <FormSection title={t('Attachments')} icon={Paperclip}>
                    <div className="space-y-2">
                        {expense.attachments.map((att) => (
                            <div
                                key={att.id}
                                className="flex items-center justify-between p-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50"
                            >
                                <div className="flex items-center gap-2">
                                    <Paperclip className="w-4 h-4 text-slate-400" />
                                    <span className="text-sm text-slate-700 dark:text-slate-300">{att.file_name}</span>
                                    <span className="text-xs text-slate-400">
                                        ({Math.round((att.file_size || 0) / 1024)} KB)
                                    </span>
                                </div>
                                <div className="flex gap-2">
                                    <button
                                        onClick={() => handleDownloadAttachment(att.id, att.file_name)}
                                        className="text-indigo-500 hover:text-indigo-700"
                                        title={t('Download')}
                                    >
                                        <Download className="w-4 h-4" />
                                    </button>
                                    <button
                                        onClick={() => handleDeleteAttachment(att.id)}
                                        className="text-red-500 hover:text-red-700"
                                        title={t('Delete')}
                                        hidden={!canDelete}
                                    >
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                </FormSection>
            )}

            {/* Rejection Reason */}
            {expense.rejection_reason && (
                <FormSection title={t('Rejection Reason')}>
                    <div className="p-4 rounded-lg bg-red-50 dark:bg-red-900/20 border-l-4 border-red-500">
                        <p className="text-sm text-red-700 dark:text-red-400">{expense.rejection_reason}</p>
                        {expense.approver && (
                            <p className="text-xs text-red-500 mt-2">{t('By {name}', { name: expense.approver.name })}</p>
                        )}
                    </div>
                </FormSection>
            )}

            {/* Cancellation Info */}
            {expense.cancellation_reason && (
                <FormSection title={t('Cancellation Reason')}>
                    <div className="p-4 rounded-lg bg-red-50 dark:bg-red-900/20 border-l-4 border-red-500">
                        <p className="text-sm text-red-700 dark:text-red-400">{expense.cancellation_reason}</p>
                        {expense.canceller && (
                            <p className="text-xs text-red-500 mt-2">{t('By {name}', { name: expense.canceller.name })}</p>
                        )}
                    </div>
                </FormSection>
            )}

            {/* Notes */}
            {expense.notes && (
                <FormSection title={t('Notes')}>
                    <p className="text-sm text-slate-700 dark:text-slate-200 leading-relaxed">{expense.notes}</p>
                </FormSection>
            )}

            {/* Payment Form Modal (shared component — same as sales/purchases) */}
            <PaymentFormModal
                isOpen={showPaymentModal}
                onClose={() => { setShowPaymentModal(false); setPaymentSummary(null); }}
                title={t('Add Payment — {no}', { no: expense?.expense_number || '' })}
                company={company}
                document={expense ? { ...expense, party: buildParty(expense) } : null}
                summary={paymentSummary ? {
                    grand_total: paymentSummary.grand_total,
                    total_paid: paymentSummary.amount_paid,
                    balance_due: paymentSummary.balance_due,
                    payment_status: paymentSummary.payment_status,
                } : null}
                currencyCode={currencyCode}
                config={{
                    partyLabel: 'Payee',
                    partyField: 'party',
                    documentLabel: 'Expense',
                    documentNumberField: 'expense_number',
                    dateField: 'expense_date',
                    dateLabel: 'Expense Date',
                    branchField: 'branch',
                }}
                onSave={handleAddPayment}
                saving={savingPayment}
                defaultDate={todayInTimezone()}
            />

            {/* Cancel Modal */}
            <Modal
                open={showCancelModal}
                onClose={() => setShowCancelModal(false)}
                title={t('Cancel Expense')}
                size="sm"
            >
                <div className="space-y-4">
                    <p className="text-sm text-slate-600 dark:text-slate-300">
                        {t('Are you sure you want to cancel expense {no}?', { no: expense.expense_number })}
                    </p>
                    <div>
                        <FormLabel required>{t('Cancellation Reason')}</FormLabel>
                        <textarea
                            className={inputCls}
                            rows={3}
                            value={cancellationReason}
                            onChange={(e) => setCancellationReason(e.target.value)}
                            placeholder={t('Enter the reason for cancellation...')}
                        />
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setShowCancelModal(false)}>
                            Close
                        </Button>
                        <Button variant="danger" size="sm" onClick={handleCancel} disabled={!cancellationReason || saving}>
                            {saving ? 'Cancelling...' : 'Cancel Expense'}
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Reject Modal */}
            <Modal
                open={showRejectModal}
                onClose={() => setShowRejectModal(false)}
                title={t('Reject Expense')}
                size="sm"
            >
                <div className="space-y-4">
                    <p className="text-sm text-slate-600 dark:text-slate-300">
                        {t('Reject expense {no}?', { no: expense.expense_number })}
                    </p>
                    <div>
                        <FormLabel required>{t('Rejection Reason')}</FormLabel>
                        <textarea
                            className={inputCls}
                            rows={3}
                            value={rejectionReason}
                            onChange={(e) => setRejectionReason(e.target.value)}
                            placeholder={t('Enter the reason for rejection...')}
                        />
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setShowRejectModal(false)}>
                            Close
                        </Button>
                        <Button variant="danger" size="sm" onClick={handleReject} disabled={!rejectionReason || saving}>
                            {saving ? 'Rejecting...' : 'Reject Expense'}
                        </Button>
                    </div>
                </div>
            </Modal>
        </FormContainer>
    );
}
