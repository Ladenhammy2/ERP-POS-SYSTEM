import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, Button, FormContainer, FormSection, FormLabel,
    DateChooser, useCompanySettings, useDateFormatter, useCurrencyFormatter, AsyncSelect,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    Save, Send, ArrowLeft, Hash, Calendar, Tag, FileText,
    DollarSign, Upload, Paperclip, X,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

export default function ExpenseFormPage({ expenseId, onBack }) {
    const { toDateInputValue } = useDateFormatter();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [expenseNumber, setExpenseNumber] = useState('');
    const [expenseDate, setExpenseDate] = useState(() => toDateInputValue(new Date()));
    const [categoryId, setCategoryId] = useState('');
    const [payeeName, setPayeeName] = useState('');
    const [description, setDescription] = useState('');
    const [referenceNo, setReferenceNo] = useState('');
    const [amount, setAmount] = useState('');
    const [notes, setNotes] = useState('');
    const [attachments, setAttachments] = useState([]);
    const [uploadingFiles, setUploadingFiles] = useState(false);
    const toast = useToast();
    const t = useT();
    const { company } = useCompanySettings();
    const { formatCurrency, precision } = useCurrencyFormatter();

    const fetchInitialData = useCallback(async () => {
        try {
            const numRes = await axios.get('api/expenses/next-number');
            setExpenseNumber(numRes.data.data.expense_number);

            if (expenseId) {
                const detailRes = await axios.get(`api/expenses/${expenseId}`);
                const exp = detailRes.data.data;
                setExpenseNumber(exp.expense_number);
                setExpenseDate(exp.expense_date ? String(exp.expense_date).split('T')[0] : toDateInputValue(new Date()));
                setCategoryId(exp.category_id ? String(exp.category_id) : '');
                setPayeeName(exp.payee_name || '');
                setDescription(exp.description || '');
                setReferenceNo(exp.reference_no || '');
                setAmount(String(exp.amount ?? ''));
                setNotes(exp.notes || '');
                setAttachments(exp.attachments || []);
            }
        } catch {
            toast.error(t('Failed to load data'));
        } finally {
            setLoading(false);
        }
    }, [expenseId, toast, toDateInputValue]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    const handleFileUpload = async (files) => {
        if (!expenseId) {
            toast.info(t('Please save the expense first before uploading attachments'));
            return;
        }
        setUploadingFiles(true);
        try {
            for (const file of files) {
                const formData = new FormData();
                formData.append('file', file);
                await axios.post(`api/expenses/${expenseId}/attachments`, formData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
            }
            toast.success(t('{n} file(s) uploaded', { n: files.length }));
            const res = await axios.get(`api/expenses/${expenseId}`);
            setAttachments(res.data.data.attachments || []);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to upload files'));
        } finally {
            setUploadingFiles(false);
        }
    };

    const handleDeleteAttachment = async (attachmentId) => {
        try {
            await axios.delete(`api/expenses/${expenseId}/attachments/${attachmentId}`);
            toast.success(t('Attachment deleted'));
            setAttachments(attachments.filter((a) => a.id !== attachmentId));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete attachment'));
        }
    };

    const doSave = async (status, confirmDuplicate = false) => {
        if (!expenseDate || !description || !amount) {
            toast.error(t('Please fill in all required fields'));
            return;
        }

        const payload = {
            client_request_id: requestId(),
            expense_date: expenseDate,
            category_id: categoryId || null,
            payee_name: payeeName || null,
            description,
            reference_no: referenceNo || null,
            amount: parseFloat(amount),
            notes: notes || null,
            status,
        };
        if (confirmDuplicate) {
            payload.confirm_duplicate_reference = true;
        }

        setSaving(true);
        try {
            if (expenseId) {
                await axios.put(`api/expenses/${expenseId}`, payload);
                toast.success(t('Expense updated successfully'));
            } else {
                const res = await axios.post('api/expenses', payload);
                toast.success(status === 'SUBMITTED' ? t('Expense submitted') : t('Expense saved as draft'));
                if (res.data.data?.id) {
                    onBack?.();
                    return;
                }
            }
            rotateRequestId();
            onBack?.();
        } catch (err) {
            // Duplicate reference_no — the same client_request_id retries as
            // the same logical request once the user confirms.
            if (err.response?.data?.duplicate_reference && !confirmDuplicate
                && window.confirm(`${err.response.data.message}\n\nSubmit anyway?`)) {
                return doSave(status, true);
            }
            const fieldErrors = Object.values(err.response?.data?.errors || {}).flat().join(' ');
            toast.error(fieldErrors || err.response?.data?.message || t('Failed to save expense'));
        } finally {
            setSaving(false);
        }
    };

    const handleSave = (status) => guard(() => doSave(status));

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400">{t('Loading...')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={expenseId ? t('Edit Expense') : t('New Expense')}
            subtitle={expenseNumber}
            onBack={onBack}
            actions={
                <div className="flex gap-2">
                    <Button variant="danger_outline" size="sm" onClick={onBack}>
                        {t('Cancel')}
                    </Button>
                    <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => handleSave('DRAFT')}
                        disabled={saving}
                        icon={Save}
                    >
                        {saving ? t('Saving...') : expenseId ? t('Update Draft Expense') : t('Create Draft Expense')}
                    </Button>
                    <Button
                        variant="primary"
                        size="sm"
                        onClick={() => handleSave('SUBMITTED')}
                        disabled={saving}
                        icon={Send}
                    >
                        {saving ? t('Saving...') : expenseId ? t('Update Expense') : t('Create Expense')}
                    </Button>
                </div>
            }
        >
            {/* General Information */}
            <FormSection title={t('General Information')} icon={FileText}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Expense Number')}</FormLabel>
                        <input className={inputClsRo} value={expenseNumber} readOnly />
                    </div>
                    <div>
                        <FormLabel required>{t('Expense Date')}</FormLabel>
                        <DateChooser
                            value={expenseDate}
                            onChange={setExpenseDate}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Category')}</FormLabel>
                        <AsyncSelect
                            endpoint="api/expense-categories/search"
                            resolveEndpoint={(id) => `api/expense-categories/${id}/lookup`}
                            value={categoryId}
                            onChange={(val) => setCategoryId(val || '')}
                            valueKey="id"
                            itemLabel={(cat) => cat.name || `#${cat.id}`}
                            itemSublabel={(cat) => cat.code || null}
                            placeholder={t('— Select Category —')}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Payee')}</FormLabel>
                        <input
                            className={inputCls}
                            value={payeeName}
                            onChange={(e) => setPayeeName(e.target.value)}
                            placeholder={t('e.g. Juba Electricity Company')}
                        />
                    </div>
                    <div className="md:col-span-2">
                        <FormLabel required>{t('Description')}</FormLabel>
                        <textarea
                            className={inputCls}
                            rows={3}
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={t('What is this expense for?')}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Reference No')}</FormLabel>
                        <input
                            className={inputCls}
                            value={referenceNo}
                            onChange={(e) => setReferenceNo(e.target.value)}
                            placeholder={t('Invoice/receipt/cheque number')}
                        />
                    </div>
                </div>
            </FormSection>

            {/* Amount */}
            <FormSection title={t('Amount')} icon={DollarSign}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('Amount')}</FormLabel>
                        <input
                            type="number"
                            step={10 ** -Math.min(precision, 4)}
                            min="0"
                            className={inputCls}
                            value={amount}
                            onChange={(e) => setAmount(e.target.value)}
                            placeholder="0.00"
                        />
                        {amount && (
                            <p className="mt-1 text-xs text-slate-400">
                                {formatCurrency(parseFloat(amount) || 0)}
                            </p>
                        )}
                    </div>
                </div>
            </FormSection>

            {/* Attachments (only for existing expenses) */}
            {expenseId && (
                <FormSection title={t('Attachments')} icon={Paperclip}>
                    <div className="space-y-3">
                        {attachments.length > 0 && (
                            <div className="space-y-2">
                                {attachments.map((att) => (
                                    <div
                                        key={att.id}
                                        className="flex items-center justify-between p-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50"
                                    >
                                        <div className="flex items-center gap-2">
                                            <Paperclip className="w-4 h-4 text-slate-400" />
                                            <span className="text-sm text-slate-700 dark:text-slate-300">
                                                {att.file_name}
                                            </span>
                                            <span className="text-xs text-slate-400">
                                                ({Math.round((att.file_size || 0) / 1024)} {t('KB')})
                                            </span>
                                        </div>
                                        <button
                                            onClick={() => handleDeleteAttachment(att.id)}
                                            className="text-red-500 hover:text-red-700"
                                        >
                                            <X className="w-4 h-4" />
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                        <label className="flex flex-col items-center justify-center p-6 border-2 border-dashed border-slate-300 dark:border-slate-700 rounded-lg cursor-pointer hover:border-indigo-400 transition-colors">
                            <Upload className="w-6 h-6 text-slate-400 mb-2" />
                            <span className="text-sm text-slate-500 dark:text-slate-400">
                                {uploadingFiles ? t('Uploading...') : t('Click to upload receipts/documents')}
                            </span>
                            <input
                                type="file"
                                multiple
                                className="hidden"
                                onChange={(e) => {
                                    if (e.target.files?.length) {
                                        handleFileUpload(Array.from(e.target.files));
                                    }
                                }}
                                disabled={uploadingFiles}
                            />
                        </label>
                    </div>
                </FormSection>
            )}

            {/* Notes */}
            <FormSection title={t('Notes')} icon={FileText}>
                <textarea
                    className={inputCls}
                    rows={3}
                    value={notes}
                    onChange={(e) => setNotes(e.target.value)}
                    placeholder={t('Additional information about this expense...')}
                />
            </FormSection>
        </FormContainer>
    );
}
