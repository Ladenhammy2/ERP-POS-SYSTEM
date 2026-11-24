import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Printer, Banknote, Send, Ban, Eye } from 'lucide-react';
import {
    DataTable, Modal, Button, FormLabel, DateRangePicker,
    useToast, useServerTable, useCurrencyFormatter, useDateFormatter, useIdempotentSubmit, useT,
} from '@shared';
import { canImplied, canExact } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_COLORS = { PAID: '#059669', UNPAID: '#ef4444', PARTIALLY_PAID: '#f59e0b' };

export default function RepairInvoicesPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const PAYMENT_METHODS = [
        { value: 'CASH', label: t('Cash') },
        { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
        { value: 'CHEQUE', label: t('Cheque') },
        { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    ];
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const canManage = canImplied(permissions, 'repair.invoices.manage');
    // Exact-match code — repair.manage does NOT imply void server-side.
    const canVoid = canExact(permissions, 'repair.void_invoices');

    const [dateRange, setDateRange] = useState({ from: '', to: '' });
    const invoicesTable = useServerTable('repair/api/invoices', {
        baseParams: {
            from: dateRange.from || undefined,
            to: dateRange.to || undefined,
        },
        defaultSort: 'sale_date',
        defaultDir: 'desc',
    });
    const [paying, setPaying] = useState(null);
    const [sending, setSending] = useState(null);
    const [voiding, setVoiding] = useState(null);
    const [voidReason, setVoidReason] = useState('');
    const [payForm, setPayForm] = useState({ payment_date: new Date().toISOString().slice(0, 10), amount: '', payment_method: 'CASH', reference_no: '', notes: '' });
    const [channels, setChannels] = useState({ email: true, sms: false, whatsapp: false });
    const [saving, setSaving] = useState(false);

    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const collectPayment = () => guard(async () => {
        setSaving(true);
        try {
            await axios.post(`repair/api/invoices/${paying.id}/payments`, { ...payForm, client_request_id: requestId() });
            rotateRequestId();
            toast.success(t('Payment recorded'));
            setPaying(null);
            invoicesTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Payment failed'));
        } finally {
            setSaving(false);
        }
    });

    const sendNotification = async () => {
        const chosen = Object.keys(channels).filter((c) => channels[c]);
        if (!chosen.length) return;
        setSaving(true);
        try {
            await axios.post(`repair/api/invoices/${sending.id}/send-notification`, { channels: chosen });
            toast.success(t('Notification queued'));
            setSending(null);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Send failed'));
        } finally {
            setSaving(false);
        }
    };

    const voidInvoice = async () => {
        setSaving(true);
        try {
            await axios.post(`repair/api/invoices/${voiding.id}/void`, { reason: voidReason.trim() });
            toast.success(t('Invoice voided — stock restored'));
            setVoiding(null);
            setVoidReason('');
            invoicesTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Void failed'));
        } finally {
            setSaving(false);
        }
    };

    const statusChip = (s) => (
        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold text-white" style={{ backgroundColor: STATUS_COLORS[s] || '#6b7280' }}>
            {s === 'PARTIALLY_PAID' ? t('Partial') : s === 'UNPAID' ? t('Due') : t('Paid')}
        </span>
    );

    const filters = useMemo(() => [
        { key: 'payment_status', label: t('Payment Status'), options: [
            { value: 'PAID', label: t('Paid') },
            { value: 'PARTIALLY_PAID', label: t('Partial') },
            { value: 'UNPAID', label: t('Due') },
        ]},
    ], [t]);

    const columns = useMemo(() => [
        { key: 'invoice_no', label: t('Invoice'), render: (r) => <span className="font-medium">{r.invoice_no}</span> },
        { key: 'job_sheet_no', label: t('Job Sheet'), render: (r) => r.job_sheet_no || '—' },
        { key: 'customer', label: t('Customer'), render: (r) => r.customer?.name || '—' },
        { key: 'sale_date', label: t('Date'), render: (r) => formatDate(r.sale_date) },
        { key: 'grand_total', label: t('Total'), className: 'text-right', render: (r) => formatCurrency(r.grand_total) },
        { key: 'balance_due', label: t('Balance'), className: 'text-right', render: (r) => formatCurrency(r.balance_due) },
        { key: 'payment_status', label: t('Payment'), render: (r) => statusChip(r.payment_status) },
        { key: 'due_date', label: t('Due Date'), render: (r) => formatDate(r.due_date) || '—' },
    ], [formatCurrency, formatDate, t]);

    const rowActions = useMemo(() => [
        // Module print route — repair viewers never need core sales.print.
        { label: t('Print Invoice'), icon: Printer, onClick: (r) => window.open(`repair/api/invoices/${r.id}/print`, '_blank') },
        canManage && { label: t('Collect Payment'), icon: Banknote, onClick: (r) => { setPaying(r); setPayForm((f) => ({ ...f, amount: r.balance_due })); }, show: (r) => r.payment_status !== 'PAID' },
        canManage && { label: t('Send to Customer'), icon: Send, onClick: (r) => setSending(r) },
        canVoid && { label: t('Void'), icon: Ban, danger: true, onClick: (r) => { setVoidReason(''); setVoiding(r); } },
    ].filter(Boolean), [canManage, canVoid, t]);

    return (
        <div className="space-y-6">
            <DataTable
                title={t('Repair Invoices')}
                permissions={permissions}
                columns={columns}
                {...invoicesTable.tableProps}
                searchable
                exportable={canImplied(permissions, 'repair.export') && canExact(permissions, 'export.view')}
                searchPlaceholder={t('Search invoice, customer…')}
                filters={filters}
                exportFilename="repair-invoices"
                emptyMessage={t('No repair invoices yet — convert a job sheet to invoice one.')}
                rowActions={rowActions}
                actions={
                    <DateRangePicker
                        startDate={dateRange.from}
                        endDate={dateRange.to}
                        onChange={(from, to) => setDateRange({ from, to })}
                    />
                }
            />

            {/* Collect payment */}
            <Modal isOpen={!!paying} onClose={() => setPaying(null)} title={t('Collect Payment — {no}', { no: paying?.invoice_no })} size="sm">
                <div className="space-y-4">
                    <div className="text-sm text-gray-600 dark:text-slate-400">
                        {t('Balance due')}: <span className="font-semibold text-gray-900 dark:text-white">{formatCurrency(paying?.balance_due)}</span>
                    </div>
                    <div><FormLabel required>{t('Date')}</FormLabel><input type="date" className={`${inputCls} mt-1.5`} value={payForm.payment_date} onChange={(e) => setPayForm({ ...payForm, payment_date: e.target.value })} /></div>
                    <div><FormLabel required>{t('Amount')}</FormLabel><input type="number" min="0.01" step="0.01" className={`${inputCls} mt-1.5`} value={payForm.amount} onChange={(e) => setPayForm({ ...payForm, amount: e.target.value })} /></div>
                    <div>
                        <FormLabel required>{t('Method')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={payForm.payment_method} onChange={(e) => setPayForm({ ...payForm, payment_method: e.target.value })}>
                            {PAYMENT_METHODS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
                        </select>
                    </div>
                    <div><FormLabel>{t('Reference No.')}</FormLabel><input className={`${inputCls} mt-1.5`} value={payForm.reference_no} onChange={(e) => setPayForm({ ...payForm, reference_no: e.target.value })} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setPaying(null)}>{t('Cancel')}</Button>
                    <Button onClick={collectPayment} disabled={saving || !payForm.amount}>{saving ? t('Saving…') : t('Record Payment')}</Button>
                </div>
            </Modal>

            {/* Send notification */}
            <Modal isOpen={!!sending} onClose={() => setSending(null)} title={t('Send {no} to Customer', { no: sending?.invoice_no })} size="sm">
                <div className="space-y-3">
                    {['email', 'sms', 'whatsapp'].map((ch) => (
                        <label key={ch} className="flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300 capitalize">
                            <input type="checkbox" checked={channels[ch]} onChange={(e) => setChannels({ ...channels, [ch]: e.target.checked })} className="rounded border-gray-300 text-indigo-600" />
                            {ch === 'sms' ? 'SMS' : ch === 'whatsapp' ? 'WhatsApp' : t('Email')}
                        </label>
                    ))}
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setSending(null)}>{t('Cancel')}</Button>
                    <Button onClick={sendNotification} disabled={saving || !Object.values(channels).some(Boolean)}>{saving ? t('Sending…') : t('Send')}</Button>
                </div>
            </Modal>

            {/* Void */}
            <Modal isOpen={!!voiding} onClose={() => setVoiding(null)} title={t('Void {no}', { no: voiding?.invoice_no })} size="sm">
                <p className="text-sm text-gray-600 dark:text-slate-400">
                    {t('Voiding restores deducted stock, voids the accounting entries, and returns the job sheet to a billable state. The sale moves to the recycle bin.')}
                </p>
                {Number(voiding?.amount_paid) > 0 && (
                    <p className="mt-3 text-sm text-amber-700 dark:text-amber-400">
                        {t('This invoice has {amount} collected. Reverse those payments from the sale\'s payment history first — the void will be refused until then.', { amount: formatCurrency(voiding.amount_paid) })}
                    </p>
                )}
                <div className="mt-4">
                    <FormLabel required>{t('Reason')}</FormLabel>
                    <textarea
                        rows={3}
                        maxLength={500}
                        className={`${inputCls} mt-1.5`}
                        value={voidReason}
                        onChange={(e) => setVoidReason(e.target.value)}
                        placeholder={t('Why is this invoice being voided? (min. 5 characters)')}
                    />
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setVoiding(null)}>{t('Cancel')}</Button>
                    <Button variant="danger" onClick={voidInvoice} disabled={saving || voidReason.trim().length < 5}>{saving ? t('Voiding…') : t('Void Invoice')}</Button>
                </div>
            </Modal>
        </div>
    );
}
