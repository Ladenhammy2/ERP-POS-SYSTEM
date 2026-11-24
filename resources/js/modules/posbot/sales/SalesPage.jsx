import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, useColumnPresets, DateRangePicker, DeleteConfirmation, Modal, Button, PaymentViewModal,
    PaymentFormModal, ADDED_BY_FILTER, BRANCH_FILTER, PAYMENT_METHOD_FILTER, SendNotificationModal, useServerTable, ReceiptPrintModal,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { useEnabledModules } from '../../../navigation/enabledModules';
import { SalesReturnsPage } from '../sales_returns';
import { ProformasPage } from '../proformas';
import SaleViewModal from './SaleViewModal';
import {
    Plus, Eye, Pencil, Printer, Trash2, ShoppingCart, CreditCard, Receipt, FileText,
    Undo2, RotateCcw, FileClock, FileText as ProformaIcon, Rocket, AlertCircle, Bell,
} from 'lucide-react';



const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    COMPLETED: { label: t('Completed'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    PARTIALLY_RETURNED: { label: t('Part Returned'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    FULLY_RETURNED: { label: t('Fully Returned'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    CONVERTED: { label: t('Converted'), cls: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));
const PAYMENT_OPTIONS = Object.entries(PAYMENT_STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

const PRICE_TYPE_OPTIONS = [
    { value: 'retail', label: t('Retail') },
    { value: 'wholesale', label: t('Wholesale') },
];

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
    STORE_CREDIT: 'Store Credit',
};

const TABS = [
    { key: 'sales', label: t('Sales'), icon: ShoppingCart, permission: 'sales.manage' },
    { key: 'drafts', label: t('Drafts'), icon: FileClock, permission: 'sales.drafts.manage' },
    { key: 'proforma', label: t('Proforma'), icon: ProformaIcon, permission: 'proforma.manage' },
    { key: 'returns', label: t('Sales Returns'), icon: RotateCcw, permission: 'sales_returns.manage' },
];

export default function SalesPage({ onAdd, onAddDraft, onView, onEdit, onConvertToQuotation, onMakeProforma, onReturn, onReturnView, onReturnCreate, onProformaAdd, onProformaView, onProformaEdit, onProformaConvert, initialTab = 'sales', permissions = [] }) {
    const [activeTab, setActiveTab] = useState(initialTab);
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const [convertItem, setConvertItem] = useState(null);
    const [converting, setConverting] = useState(false);
    const [completeItem, setCompleteItem] = useState(null);
    const [completing, setCompleting] = useState(false);
    const [shortageInfo, setShortageInfo] = useState(null);
    const [makeDraftItem, setMakeDraftItem] = useState(null);
    const [makingDraft, setMakingDraft] = useState(false);
    const [makeProformaItem, setMakeProformaItem] = useState(null);
    const [makingProforma, setMakingProforma] = useState(false);
    const [paymentSale, setPaymentSale] = useState(null);
    const [paymentSummary, setPaymentSummary] = useState(null);
    const [savingPayment, setSavingPayment] = useState(false);
    const { requestId: paymentRequestId, rotateRequestId: rotatePaymentRequestId, guard: paymentGuard } = useIdempotentSubmit();
    const [viewSaleId, setViewSaleId] = useState(null);
    const [viewPaymentSale, setViewPaymentSale] = useState(null);
    const [viewPaymentRecords, setViewPaymentRecords] = useState([]);
    const [viewPaymentSummary, setViewPaymentSummary] = useState(null);
    const [viewPaymentRefunds, setViewPaymentRefunds] = useState([]);
    const [loadingViewPayments, setLoadingViewPayments] = useState(false);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, timezone, company } = useCompanySettings();
    const thermalReceipt = settings?.receipt_settings?.mode === 'thermal';
    const receiptPaperWidth = settings?.receipt_settings?.paper_width || 80;
    const saleDocUrl = (id) => `api/sales/${id}/${thermalReceipt ? 'receipt' : 'pdf'}`;
    const [receiptPreviewId, setReceiptPreviewId] = useState(null);
    const printSaleDoc = (id) => {
        if (thermalReceipt) setReceiptPreviewId(id);
        else printPdf(saleDocUrl(id));
    };
    const { formatDate, toDateInputValue } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';
    const canCreateSales = permissions.includes('sales.create');
    const canEditSales = permissions.includes('sales.edit');
    const canEditCompletedSales = permissions.includes('sales.edit_completed');
    const canDeleteSales = permissions.includes('sales.delete');
    const canPrintSales = permissions.includes('sales.print');
    const canPaymentSales = permissions.includes('sales.payment');
    const canReturnSales = permissions.includes('sales.return');

    const canCreateDrafts = permissions.includes('sales.drafts.create');
    const canEditDrafts = permissions.includes('sales.drafts.edit');
    const canDeleteDrafts = permissions.includes('sales.drafts.delete');

    const canCreateProformas = permissions.includes('proforma.create');

    // Notifications module — "Send Notification" action only renders when
    // the module is installed+enabled and the user may send.
    const enabledModules = useEnabledModules();
    const canSendNotification = (enabledModules?.includes('Notifications') ?? false)
        && permissions.includes('notifications.send');
    const [notifySale, setNotifySale] = useState(null);

    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);

    const printPdf = useCallback((url) => {
        return printUrl(url);
    }, []);

    // Server-side table: only the current page is loaded; search, filters,
    // sort, pagination and export all run on the server. `status` follows the
    // active tab (Sales = COMPLETED, Drafts = DRAFT); `with_counts` returns
    // per-status totals for the tab badges.
    const salesTable = useServerTable('api/sales', {
        baseParams: {
            status: activeTab === 'drafts' ? 'DRAFT' : 'COMPLETED,PARTIALLY_RETURNED,FULLY_RETURNED',
            with_counts: 1,
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });
    const fetchSales = salesTable.refresh;
    const loading = salesTable.loading;
    const filterValues = salesTable.filterValues;
    const setFilterValues = salesTable.onFilterChange;
    const statusCounts = salesTable.extra?.status_counts || {};
    const completedCount = Number(statusCounts.COMPLETED || 0);
    const draftCount = Number(statusCounts.DRAFT || 0);

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/sales/${itemToDelete.id}`);
            toast.success(t('Sale moved to Recycle Bin. Stock reversed.'));
            setItemToDelete(null);
            fetchSales();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete sale'));
            setItemToDelete(null);
        }
    };

    const handleConvertToQuotation = async () => {
        if (!convertItem) return;
        setConverting(true);
        try {
            const res = await axios.post(`api/sales/${convertItem.id}/convert-to-quotation`);
            toast.success(res.data.message || t('Sale converted to quotation successfully'));
            const quotationId = res.data.data?.quotation?.id;
            setConvertItem(null);
            if (quotationId && onConvertToQuotation) {
                onConvertToQuotation(quotationId);
            } else {
                fetchSales();
            }
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to convert sale to quotation'));
        } finally {
            setConverting(false);
        }
    };

    const handleCompleteDraft = async () => {
        if (!completeItem) return;
        setCompleting(true);
        try {
            const res = await axios.post(`api/sales/${completeItem.id}/complete`, {});
            toast.success(res.data.message || t('Draft sale completed successfully'));
            const saleId = res.data.data?.id;
            setCompleteItem(null);
            setShortageInfo(null);
            if (saleId) {
                onView?.({ id: saleId });
            } else {
                fetchSales();
            }
        } catch (err) {
            if (err.response?.status === 422 && err.response?.data?.data?.shortages) {
                setShortageInfo(err.response.data.data.shortages);
            } else {
                toast.error(err.response?.data?.message || t('Failed to complete draft sale'));
            }
        } finally {
            setCompleting(false);
        }
    };

    const handleMakeDraft = async () => {
        if (!makeDraftItem) return;
        setMakingDraft(true);
        try {
            const res = await axios.post(`api/sales/${makeDraftItem.id}/make-draft`);
            toast.success(res.data.message || t('Sale reverted to draft successfully'));
            setMakeDraftItem(null);
            fetchSales();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to revert sale to draft'));
        } finally {
            setMakingDraft(false);
        }
    };

    const handleMakeProforma = async () => {
        if (!makeProformaItem) return;
        setMakingProforma(true);
        try {
            const res = await axios.post(`api/sales/${makeProformaItem.id}/make-proforma`);
            toast.success(res.data.message || t('Sale converted to proforma successfully'));
            const proformaId = res.data.data?.proforma?.id;
            setMakeProformaItem(null);
            if (proformaId && onMakeProforma) {
                onMakeProforma(proformaId);
            } else {
                fetchSales();
            }
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to convert sale to proforma'));
        } finally {
            setMakingProforma(false);
        }
    };

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
            accessor: (row) => row.status,
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            options: PAYMENT_OPTIONS,
            accessor: (row) => row.payment_status,
        },
        PAYMENT_METHOD_FILTER,
        {
            key: 'price_type',
            label: t('Price Type'),
            options: PRICE_TYPE_OPTIONS,
            accessor: (row) => row.price_type || 'retail',
        },
        {
            key: 'customer_id',
            label: t('Customer'),
            asyncOptions: { endpoint: 'api/customers/search', valueKey: 'id', labelKey: 'name' },
            accessor: (row) => String(row.customer_id || ''),
        },
        BRANCH_FILTER,
        ADDED_BY_FILTER,
    ], []);

    const columns = useMemo(() => [
        {
            key: 'invoice_no',
            label: t('Invoice #'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <div className="flex items-center gap-1.5">
                    <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.invoice_no}</span>
                    {parseFloat(row.total_returned_amount) > 0 && (
                        <span
                            className="inline-flex items-center justify-center text-red-600 dark:text-red-400"
                            title={t('This sale has returns — {amount} returned', { amount: formatCurrency(row.total_returned_amount, currencyCode) })}
                        >
                            <Undo2 className="w-3.5 h-3.5" />
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'customer',
            label: t('Customer'),
            sortable: true,
            exportValue: (row) => row.customer?.name || t('Walk-in Customer'),
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-sm text-slate-700 dark:text-slate-200">{row.customer?.name || t('Walk-in Customer')}</span>
                    {row.customer?.phone && (
                        <span className="text-xs text-slate-400">{row.customer.phone}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'branch',
            label: t('Branch'),
            sortable: false,
            hideOnMobile: true,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.branch?.name || companyName}</span>
            ),
        },
        {
            key: 'sale_date',
            label: t('Sale Date'),
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.sale_date)}</span>,
            exportValue: (row) => formatDate(row.sale_date),
        },
        {
            key: 'price_type',
            label: t('Price Type'),
            sortable: true,
            hideOnMobile: true,
            render: (row) => {
                const pt = row.price_type || 'retail';
                const cls = pt === 'wholesale'
                    ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400'
                    : 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400';
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${cls}`}>
                        {t(pt === 'wholesale' ? 'Wholesale' : 'Retail')}
                    </span>
                );
            },
            exportValue: (row) => (row.price_type || 'retail').charAt(0).toUpperCase() + (row.price_type || 'retail').slice(1),
        },
        {
            key: 'total_discount',
            label: t('Discount'),
            className: 'text-right',
            hideOnMobile: true,
            render: (row) => {
                const d = parseFloat(row.discount_total || 0) + parseFloat(row.invoice_discount_amount || 0);
                return (
                    <span className="text-red-600 dark:text-red-400 whitespace-nowrap">
                        {d > 0 ? `-${formatCurrency(d, currencyCode)}` : '—'}
                    </span>
                );
            },
            exportValue: (row) => parseFloat(row.discount_total || 0) + parseFloat(row.invoice_discount_amount || 0),
        },
        grandTotalColumn(),
        cashPaidColumn(),
        balanceDueColumn(),
        {
            key: 'payment_methods',
            label: t('Method'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => {
                const methods = row.payment_methods || [];
                if (methods.length === 0) {
                    return <span className="text-xs text-slate-400">—</span>;
                }
                return (
                    <div className="flex flex-wrap gap-1">
                        {methods.map((m) => (
                            <span key={m} className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700/40 dark:text-slate-300">
                                {t(PAYMENT_METHOD_LABELS[m] || m)}
                            </span>
                        ))}
                    </div>
                );
            },
            exportValue: (row) => (row.payment_methods || []).join(', '),
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            sortable: true,
            render: (row) => {
                const meta = PAYMENT_STATUS_META[row.payment_status] || PAYMENT_STATUS_META.UNPAID;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.DRAFT;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
    ], [formatCurrency, toFixed, currencyCode, companyName, formatDate, grandTotalColumn, cashPaidColumn, balanceDueColumn]);

    const totals = useMemo(() => ({
        grand_total: (rows) => {
            // Invoices stay as-issued — the footer shows gross plus the
            // return-adjusted net so the page total isn't overstated.
            const gross = rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0);
            const returned = rows.reduce((s, r) => s + parseFloat(r.total_returned_amount || 0), 0);
            return (
                <div className="flex flex-col">
                    <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(gross, currencyCode)}</span>
                    {returned > 0 && (
                        <span
                            className="text-xs text-red-500 dark:text-red-400"
                            title={t('Returns this page: {amount}', { amount: formatCurrency(returned, currencyCode) })}
                        >
                            {t('Net {amount}', { amount: formatCurrency(Math.max(0, gross - returned), currencyCode) })}
                        </span>
                    )}
                </div>
            );
        },
        amount_paid: (rows) => <span className="font-bold text-green-600 dark:text-green-400">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.amount_paid || 0), 0), currencyCode)}</span>,
        balance_due: (rows) => <span className="font-bold text-amber-600 dark:text-amber-400">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.balance_due || 0), 0), currencyCode)}</span>,
    }), [formatCurrency, currencyCode]);

    const handleOpenPayment = useCallback(async (sale) => {
        setPaymentSale(sale);
        try {
            const res = await axios.get(`api/sales/${sale.id}/payments`);
            setPaymentSummary(res.data.summary || null);
        } catch {
            setPaymentSummary(null);
        }
    }, []);

    const handleClosePayment = useCallback(() => {
        setPaymentSale(null);
        setPaymentSummary(null);
    }, []);

    const handleOpenViewPayment = useCallback(async (sale) => {
        setViewPaymentSale(sale);
        setLoadingViewPayments(true);
        setViewPaymentRecords([]);
        setViewPaymentSummary(null);
        try {
            const res = await axios.get(`api/sales/${sale.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            toast.error(t('Failed to load payment records'));
        } finally {
            setLoadingViewPayments(false);
        }
    }, [toast]);

    const handleCloseViewPayment = useCallback(() => {
        setViewPaymentSale(null);
        setViewPaymentRecords([]);
        setViewPaymentSummary(null);
    }, []);

    const refreshViewPaymentData = useCallback(async (saleId) => {
        try {
            const res = await axios.get(`api/sales/${saleId}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentRefunds(res.data.refunds || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            // silent
        }
    }, []);

    const handleEditPayment = useCallback(async (paymentId, paymentData) => {
        if (!viewPaymentSale) return;
        try {
            await axios.put(`api/sales/${viewPaymentSale.id}/payments/${paymentId}`, paymentData);
            toast.success(t('Payment updated successfully'));
            await refreshViewPaymentData(viewPaymentSale.id);
            fetchSales();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update payment'));
            throw err;
        }
    }, [viewPaymentSale, toast, refreshViewPaymentData, fetchSales]);

    const handleDeletePayment = useCallback(async (paymentId) => {
        if (!viewPaymentSale) return;
        try {
            await axios.delete(`api/sales/${viewPaymentSale.id}/payments/${paymentId}`);
            toast.success(t('Payment deleted successfully'));
            await refreshViewPaymentData(viewPaymentSale.id);
            fetchSales();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete payment'));
            throw err;
        }
    }, [viewPaymentSale, toast, refreshViewPaymentData, fetchSales]);

    const handleSavePayment = useCallback((formData) => paymentGuard(async () => {
        if (!paymentSale) return;
        const amount = parseFloat(formData.amount);
        if (!amount || amount <= 0) {
            toast.error(t('Please enter a valid payment amount'));
            return;
        }
        setSavingPayment(true);
        try {
            await axios.post(`api/sales/${paymentSale.id}/payments`, {
                ...formData,
                client_request_id: paymentRequestId(),
            });
            toast.success(t('Payment recorded successfully'));
            rotatePaymentRequestId();
            handleClosePayment();
            fetchSales();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to record payment'));
        } finally {
            setSavingPayment(false);
        }
    }), [paymentSale, toast, handleClosePayment, fetchSales, paymentGuard, paymentRequestId, rotatePaymentRequestId]);

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    // Memoized: a fresh array every render would invalidate DataTable's
    // downstream memos (columns → virtualizer re-measure over all rows)
    // every time a modal opens/closes.
    const rowActions = useMemo(() => [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: (row) => canEditSales && (row.status === 'DRAFT' || (row.status === 'COMPLETED' && canEditCompletedSales)),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: thermalReceipt ? 'Print Receipt' : 'Print Invoice',
            icon: Printer,
            show: () => canPrintSales,
            onClick: (row) => printSaleDoc(row.id),
        },
        {
            label: t('Print Packing Slip'),
            icon: Printer,
            show: () => canPrintSales,
            onClick: (row) => printPdf(`api/sales/${row.id}/packing-slip`),
        },
        {
            label: t('Print Delivery Note'),
            icon: Printer,
            show: () => canPrintSales,
            onClick: (row) => printPdf(`api/sales/${row.id}/delivery-note`),
        },
        {
            label: t('View Payment'),
            icon: Receipt,
            show: (row) => canPaymentSales && parseFloat(row.amount_paid) > 0,
            onClick: (row) => handleOpenViewPayment(row),
        },
        {
            label: t('Payment'),
            icon: CreditCard,
            show: (row) => canPaymentSales && ['COMPLETED', 'PARTIALLY_RETURNED'].includes(row.status) && parseFloat(row.balance_due) > 0,
            onClick: (row) => handleOpenPayment(row),
        },
        {
            label: t('Convert to Quotation'),
            icon: FileText,
            variant: 'indigo',
            show: (row) => canCreateSales && row.status === 'COMPLETED',
            onClick: (row) => setConvertItem(row),
        },
        {
            label: t('Make Draft'),
            icon: FileClock,
            variant: 'amber',
            show: (row) => canEditCompletedSales && row.status === 'COMPLETED',
            onClick: (row) => setMakeDraftItem(row),
        },
        {
            label: t('Make Proforma'),
            icon: ProformaIcon,
            variant: 'indigo',
            show: (row) => canCreateSales && row.status === 'COMPLETED',
            onClick: (row) => setMakeProformaItem(row),
        },
        {
            label: t('Send Notification'),
            icon: Bell,
            variant: 'indigo',
            show: (row) => canSendNotification && row.status !== 'CANCELLED',
            onClick: (row) => setNotifySale(row),
        },
        {
            label: t('Return'),
            icon: Undo2,
            variant: 'red',
            show: (row) => canReturnSales && (row.status === 'COMPLETED' || row.status === 'PARTIALLY_RETURNED'),
            onClick: (row) => onReturn?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: () => canDeleteSales,
            onClick: (row) => setItemToDelete(row),
        },
    ], [onView, onEdit, printPdf, printSaleDoc, thermalReceipt, canPrintSales, canEditSales, canEditCompletedSales, canPaymentSales, handleOpenViewPayment, handleOpenPayment, canCreateSales, canSendNotification, canReturnSales, onReturn, canDeleteSales]);

    // Row actions for draft sales — limited to view, edit, print, complete, delete.
    // Drafts don't have payments, returns, or convert-to-quotation.
    const draftRowActions = useMemo(() => [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: () => canEditDrafts,
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Convert to Sale'),
            icon: Rocket,
            variant: 'green',
            show: () => canCreateDrafts,
            onClick: (row) => {
                setCompleteItem(row);
                setShortageInfo(null);
            },
        },
        {
            label: thermalReceipt ? 'Print Receipt' : 'Print Invoice',
            icon: Printer,
            show: () => canPrintSales,
            onClick: (row) => printSaleDoc(row.id),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: () => canDeleteDrafts,
            onClick: (row) => setItemToDelete(row),
        },
    ], [onView, onEdit, printPdf, printSaleDoc, thermalReceipt, canPrintSales, canEditDrafts, canCreateDrafts, canDeleteDrafts]);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                        <ShoppingCart className="w-5 h-5 text-indigo-500" />
                        {t('Sales')}
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage your sales transactions, invoices, and returns.')}</p>
                </div>
                {activeTab === 'sales' && canCreateSales && (
                    <button
                        onClick={() => onAdd?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        {t('New Sale')}
                    </button>
                )}
                {activeTab === 'drafts' && canCreateDrafts && (
                    <button
                        onClick={() => onAddDraft?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        {t('Create Draft')}
                    </button>
                )}
                {activeTab === 'proforma' && canCreateProformas && (
                    <button
                        onClick={() => onProformaAdd?.()}
                        className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                    >
                        <Plus className="w-4 h-4" />
                        {t('Create Proforma')}
                    </button>
                )}
            </div>

            {/* Tabs */}
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        const count = tab.key === 'sales'
                            ? completedCount
                            : tab.key === 'drafts'
                                ? draftCount
                                : null;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                                {count !== null && count > 0 && (
                                    <span className={`ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-medium rounded-full ${
                                        isActive
                                            ? 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400'
                                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                                    }`}>
                                        {count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {/* Tab Content */}
            {activeTab === 'sales' && (
                <DataTable
                    title={t('All Sales')}
                    columns={columns}
                    {...salesTable.tableProps}
                    searchable
                    searchPlaceholder="Search invoice # or customer..."
                    exportable
                    exportFilename="sales"
                    permissions={permissions}
                    filters={tableFilters}
                    actions={dataTableActions}
                    rowActions={rowActions}
                    onRowClick={(row) => setViewSaleId(row.id)}
                    totals={totals}
                    emptyMessage={t("No sales found. Click 'New Sale' to create one.")}
                />
            )}

            {activeTab === 'drafts' && (
                <DataTable
                    title={t('Draft Sales')}
                    columns={columns}
                    {...salesTable.tableProps}
                    searchable
                    searchPlaceholder="Search invoice # or customer..."
                    exportable
                    exportFilename="draft-sales"
                    permissions={permissions}
                    filters={tableFilters}
                    actions={dataTableActions}
                    rowActions={draftRowActions}
                    onRowClick={(row) => setViewSaleId(row.id)}
                    totals={totals}
                    emptyMessage={t("No draft sales found. Click 'Create Draft' to create one.")}
                />
            )}

            {activeTab === 'proforma' && (
                <ProformasPage
                    permissions={permissions}
                    onAdd={onProformaAdd}
                    onView={onProformaView}
                    onEdit={onProformaEdit}
                    onConvert={onProformaConvert}
                    embedded
                />
            )}

            {activeTab === 'returns' && (
                <SalesReturnsPage
                    permissions={permissions}
                    onView={onReturnView}
                    onCreate={onReturnCreate}
                    embedded
                />
            )}

            {itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete Sale')}
                    message={t('Are you sure you want to delete sale "{no}"? All stock, batches, and payments will be reversed. The sale will be moved to the Recycle Bin.', { no: itemToDelete.invoice_no })}
                    onConfirm={handleDelete}
                    onCancel={() => setItemToDelete(null)}
                />
            )}

            <Modal
                isOpen={!!convertItem}
                onClose={() => setConvertItem(null)}
                title={t('Convert Sale — {no}', { no: convertItem?.invoice_no || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setConvertItem(null)}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={handleConvertToQuotation} disabled={converting}>
                            {converting ? t('Converting...') : t('Convert to Quotation')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>{t('Converting this sale to a quotation will:')}</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            <li>{t('Reverse all stock deductions and restore inventory')}</li>
                            <li>{t('Delete all stock movement records for this sale')}</li>
                            <li>{t('Delete all payment records and line items for this sale')}</li>
                            <li>{t('Create a new draft quotation with the same line items')}</li>
                            <li>{t('Mark this sale as CONVERTED (it will no longer appear in the Sales or Drafts tabs)')}</li>
                            <li>{t('Set the quotation validity to 30 days from today')}</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            {t("A new quotation will be created with the sale's details. The original sale record is preserved for audit trail but will not appear in the Sales or Drafts tabs.")}
                        </p>
                    </div>
                </div>
            </Modal>

            {/* Complete Draft Modal */}
            <Modal
                isOpen={!!completeItem}
                onClose={() => { setCompleteItem(null); setShortageInfo(null); }}
                title={t('Convert Draft to Sale — {no}', { no: completeItem?.invoice_no || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => { setCompleteItem(null); setShortageInfo(null); }}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={() => handleCompleteDraft()} disabled={completing || !!shortageInfo}>
                            {completing ? t('Completing...') : t('Complete Sale')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    {!shortageInfo && (
                        <div className="text-sm text-slate-600 dark:text-slate-300">
                            <p>{t('Completing this draft sale will:')}</p>
                            <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                                <li>{t('Check current stock availability for all items')}</li>
                                <li>{t('Assign batches using FEFO (First-Expiry-First-Out)')}</li>
                                <li>{t('Deduct stock and log stock movements')}</li>
                                <li>{t('Generate a final invoice number')}</li>
                                <li>{t('Set the sale payment status to UNPAID')}</li>
                                <li>{t('Mark the sale as COMPLETED')}</li>
                            </ul>
                        </div>
                    )}
                    {shortageInfo && (
                        <div className="space-y-3">
                            <div className="p-3 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800">
                                <p className="text-sm font-medium text-red-800 dark:text-red-400">
                                    {t('Some draft items are out of stock or insufficient.')}
                                </p>
                                <p className="text-xs text-red-700 dark:text-red-500 mt-1">
                                    {t('The sale cannot be completed because the items below do not have enough stock. Please restock them before completing this sale.')}
                                </p>
                            </div>
                            <div className="space-y-2">
                                {shortageInfo.map((s, i) => (
                                    <div key={i} className="flex items-center justify-between p-2 rounded-lg bg-slate-50 dark:bg-slate-800">
                                        <div className="flex flex-col">
                                            <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{s.product_name}</span>
                                            {s.sku && <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: s.sku })}</span>}
                                        </div>
                                        <div className="text-right text-xs">
                                            <div className="text-slate-600 dark:text-slate-300">{t('Draft: {qty}', { qty: toFixed(s.draft_qty) })}</div>
                                            <div className="text-red-600 dark:text-red-400">{t('Available: {qty}', { qty: toFixed(s.available_qty) })}</div>
                                            <div className="text-red-700 dark:text-red-500 font-medium">{t('Short by: {qty}', { qty: toFixed(s.shortfall) })}</div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </Modal>

            {/* Make Draft Modal */}
            <Modal
                isOpen={!!makeDraftItem}
                onClose={() => setMakeDraftItem(null)}
                title={t('Revert to Draft — {no}', { no: makeDraftItem?.invoice_no || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setMakeDraftItem(null)}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={handleMakeDraft} disabled={makingDraft}>
                            {makingDraft ? t('Reverting...') : t('Revert to Draft')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>{t('Reverting this completed sale to a draft will:')}</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            <li>{t('Reverse all stock deductions and restore inventory')}</li>
                            <li>{t('Delete all stock movement records for this sale')}</li>
                            <li>{t('Delete all payment records for this sale')}</li>
                            <li>{t('Clear batch assignments on line items')}</li>
                            <li>{t('Set payment status to UNPAID')}</li>
                            <li>{t('Mark the sale as DRAFT')}</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            {t('The sale will remain in the system as a draft. You can edit it, complete it, or convert it to a proforma/quotation later. The original invoice number will be preserved on the draft.')}
                        </p>
                    </div>
                </div>
            </Modal>

            {/* Make Proforma Modal */}
            <Modal
                isOpen={!!makeProformaItem}
                onClose={() => setMakeProformaItem(null)}
                title={t('Convert to Proforma — {no}', { no: makeProformaItem?.invoice_no || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => setMakeProformaItem(null)}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={handleMakeProforma} disabled={makingProforma}>
                            {makingProforma ? t('Converting...') : t('Convert to Proforma')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <div className="text-sm text-slate-600 dark:text-slate-300">
                        <p>{t('Converting this completed sale to a proforma will:')}</p>
                        <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                            <li>{t('Reverse all stock deductions and restore inventory')}</li>
                            <li>{t('Delete all stock movement records for this sale')}</li>
                            <li>{t('Delete all payment records and line items for this sale')}</li>
                            <li>{t('Create a new draft proforma with the same line items and totals')}</li>
                            <li>{t('Mark this sale as CONVERTED (it will no longer appear in the Sales or Drafts tabs)')}</li>
                        </ul>
                    </div>
                    <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                        <p className="text-xs text-amber-700 dark:text-amber-500">
                            {t("A new proforma will be created with the sale's details. The original sale record is preserved for audit trail but will not appear in the Sales or Drafts tabs. The proforma will not deduct stock until it is converted to a sale.")}
                        </p>
                    </div>
                </div>
            </Modal>

            <PaymentFormModal
                isOpen={!!paymentSale}
                onClose={handleClosePayment}
                title={t('Add Payment — {no}', { no: paymentSale?.invoice_no || '' })}
                company={company}
                document={paymentSale}
                summary={paymentSummary ? {
                    grand_total: paymentSummary.grand_total,
                    total_paid: paymentSummary.amount_paid,
                    balance_due: paymentSummary.balance_due,
                    payment_status: paymentSummary.payment_status,
                } : null}
                currencyCode={currencyCode}
                config={{
                    partyLabel: 'Customer',
                    partyField: 'customer',
                    documentLabel: 'Invoice',
                    documentNumberField: 'invoice_no',
                    dateField: 'sale_date',
                    dateLabel: 'Sale Date',
                    branchField: 'branch',
                    showCollectedBy: true,
                }}
                onSave={handleSavePayment}
                saving={savingPayment}
                defaultDate={todayInTimezone()}
                allowChange
            />

            {/* View Payment Modal */}
            <PaymentViewModal
                isOpen={!!viewPaymentSale}
                onClose={handleCloseViewPayment}
                title={t('Payment Records — {no}', { no: viewPaymentSale?.invoice_no || '' })}
                company={company}
                document={viewPaymentSale}
                payments={viewPaymentRecords}
                refunds={viewPaymentRefunds}
                summary={viewPaymentSummary ? {
                    grand_total: viewPaymentSummary.grand_total,
                    total_paid: viewPaymentSummary.amount_paid,
                    balance_due: viewPaymentSummary.balance_due,
                    payment_status: viewPaymentSummary.payment_status,
                } : null}
                loading={loadingViewPayments}
                currencyCode={currencyCode}
                config={{
                    partyLabel: 'Customer',
                    partyField: 'customer',
                    documentLabel: 'Invoice',
                    documentNumberField: 'invoice_no',
                    dateField: 'sale_date',
                    dateLabel: 'Sale Date',
                    branchField: 'branch',
                    showCollectedBy: true,
                }}
                onEditPayment={handleEditPayment}
                onDeletePayment={handleDeletePayment}
                paymentReceiptUrl={(payment) => `api/sales/${viewPaymentSale.id}/payments/${payment.id}/pdf`}
            />

            {/* Animated thermal-printer preview (thermal receipt mode only) */}
            <ReceiptPrintModal
                isOpen={!!receiptPreviewId}
                onClose={() => setReceiptPreviewId(null)}
                url={receiptPreviewId ? `api/sales/${receiptPreviewId}/receipt` : ''}
                paperWidth={receiptPaperWidth}
            />

            {/* Row-click sale view modal */}
            <SaleViewModal
                isOpen={!!viewSaleId}
                onClose={() => setViewSaleId(null)}
                saleId={viewSaleId}
                permissions={permissions}
            />

            {/* Notifications module — manual send (module endpoints only
                exist when installed; the action is hidden otherwise) */}
            {canSendNotification && (
                <SendNotificationModal
                    isOpen={!!notifySale}
                    onClose={() => setNotifySale(null)}
                    trigger="new_sale"
                    documentType="sale"
                    documentId={notifySale?.id}
                    title={t('Send Notification — {no}', { no: notifySale?.invoice_no || '' })}
                    canOverride={permissions.includes('notifications.override')}
                />
            )}

            <ReceiptPrintModal
                isOpen={!!receiptPreviewId}
                onClose={() => setReceiptPreviewId(null)}
                url={receiptPreviewId ? `api/sales/${receiptPreviewId}/receipt` : ''}
                paperWidth={receiptPaperWidth}
            />
        </div>
    );
}
