import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, useColumnPresets, DateRangePicker, DeleteConfirmation, Modal, Button, ADDED_BY_FILTER, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import {
    Plus, Eye, Pencil, Printer, Trash2, FileText, Send, Rocket, AlertCircle,
    CheckCircle, XCircle,
} from 'lucide-react';

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    SENT: { label: t('Sent'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    ACCEPTED: { label: t('Accepted'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    REJECTED: { label: t('Rejected'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    EXPIRED: { label: t('Expired'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    CONVERTED: { label: t('Converted'), cls: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

export default function ProformasPage({ onAdd, onView, onEdit, onConvert, permissions = [], embedded = false }) {
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const [convertItem, setConvertItem] = useState(null);
    const [converting, setConverting] = useState(false);
    const [shortageInfo, setShortageInfo] = useState(null);
    const [actionLoading, setActionLoading] = useState(null);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const { grandTotalColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';
    const canCreateProformas = permissions.includes('proforma.create');
    const canEditProformas = permissions.includes('proforma.edit');
    const canDeleteProformas = permissions.includes('proforma.delete');

    const printPdf = useCallback((url) => {
        return printUrl(url, 'Proforma');
    }, []);

    const proformasTable = useServerTable('api/proformas', {
        baseParams: {
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });
    const fetchProformas = proformasTable.refresh;
    const loading = proformasTable.loading;
    const filterValues = proformasTable.filterValues;
    const setFilterValues = proformasTable.onFilterChange;

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/proformas/${itemToDelete.id}`);
            toast.success(t('Proforma deleted successfully'));
            setItemToDelete(null);
            fetchProformas();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete proforma'));
            setItemToDelete(null);
        }
    };

    const handleSend = async (row) => {
        setActionLoading(row.id);
        try {
            await axios.post(`api/proformas/${row.id}/send`);
            toast.success(t('Proforma marked as sent'));
            fetchProformas();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to send proforma'));
        } finally {
            setActionLoading(null);
        }
    };

    const handleAccept = async (row) => {
        setActionLoading(row.id);
        try {
            await axios.post(`api/proformas/${row.id}/accept`);
            toast.success(t('Proforma accepted'));
            fetchProformas();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to accept proforma'));
        } finally {
            setActionLoading(null);
        }
    };

    const handleReject = async (row) => {
        setActionLoading(row.id);
        try {
            await axios.post(`api/proformas/${row.id}/reject`);
            toast.success(t('Proforma rejected'));
            fetchProformas();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject proforma'));
        } finally {
            setActionLoading(null);
        }
    };

    const handleConvert = async () => {
        if (!convertItem) return;
        setConverting(true);
        try {
            const res = await axios.post(`api/proformas/${convertItem.id}/convert`, {});
            toast.success(res.data.message || t('Proforma converted to sale successfully'));
            setConvertItem(null);
            setShortageInfo(null);
            const saleId = res.data.data?.sale?.id;
            if (saleId && onConvert) {
                onConvert(saleId);
            } else {
                fetchProformas();
            }
        } catch (err) {
            if (err.response?.status === 422 && err.response?.data?.data?.shortages) {
                setShortageInfo(err.response.data.data.shortages);
            } else {
                toast.error(err.response?.data?.message || t('Failed to convert proforma'));
            }
        } finally {
            setConverting(false);
        }
    };

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
            accessor: (row) => row.status,
        },
        BRANCH_FILTER,
        ADDED_BY_FILTER,
    ], []);

    const columns = useMemo(() => [
        {
            key: 'proforma_number',
            label: t('Proforma #'),
            sortable: true,
            render: (row) => <span className="font-mono text-xs font-medium text-slate-700 dark:text-slate-200">{row.proforma_number}</span>,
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
            key: 'proforma_date',
            label: t('Date'),
            sortable: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-300">{formatDate(row.proforma_date)}</span>,
            exportValue: (row) => formatDate(row.proforma_date),
        },
        {
            key: 'valid_until',
            label: t('Valid Until'),
            sortable: true,
            render: (row) => {
                if (!row.valid_until) return <span className="text-sm text-slate-400">—</span>;
                const expired = row.status !== 'CONVERTED' && new Date(row.valid_until) < new Date();
                return (
                    <span className={`text-sm ${expired ? 'text-red-600 dark:text-red-400 font-medium' : 'text-slate-600 dark:text-slate-300'}`}>
                        {formatDate(row.valid_until)}
                    </span>
                );
            },
            exportValue: (row) => formatDate(row.valid_until),
        },
        grandTotalColumn(),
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
    ], [formatCurrency, toFixed, currencyCode, companyName, formatDate, grandTotalColumn]);

    const totals = useMemo(() => ({
        grand_total: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(rows.reduce((s, r) => s + parseFloat(r.grand_total || 0), 0), currencyCode)}</span>,
    }), [formatCurrency, currencyCode]);

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: (row) => canEditProformas && (row.status === 'DRAFT' || row.status === 'SENT'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Print Proforma'),
            icon: Printer,
            onClick: (row) => printPdf(`api/proformas/${row.id}/pdf`),
        },
        {
            label: t('Send to Customer'),
            icon: Send,
            show: (row) => canEditProformas && row.status === 'DRAFT',
            onClick: (row) => handleSend(row),
        },
        {
            label: t('Accept'),
            icon: CheckCircle,
            variant: 'green',
            show: (row) => canEditProformas && (row.status === 'SENT' || row.status === 'DRAFT'),
            onClick: (row) => handleAccept(row),
        },
        {
            label: t('Reject'),
            icon: XCircle,
            variant: 'red',
            show: (row) => canEditProformas && (row.status === 'SENT' || row.status === 'DRAFT' || row.status === 'ACCEPTED'),
            onClick: (row) => handleReject(row),
        },
        {
            label: t('Convert to Sale'),
            icon: Rocket,
            variant: 'green',
            show: (row) => canCreateProformas && ['SENT', 'ACCEPTED'].includes(row.status),
            onClick: (row) => {
                setConvertItem(row);
                setShortageInfo(null);
            },
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => canDeleteProformas && row.status !== 'CONVERTED',
            onClick: (row) => setItemToDelete(row),
        },
    ];

    return (
        <div className="space-y-6">
            {!embedded && (
                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                            <FileText className="w-5 h-5 text-indigo-500" />
                            {t('Proforma Invoices')}
                        </h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage proforma invoices and convert them to sales when the customer confirms.')}</p>
                    </div>
                    {canCreateProformas && (
                        <button
                            onClick={() => onAdd?.()}
                            className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg transition shadow-sm"
                        >
                            <Plus className="w-4 h-4" />
                            {t('New Proforma')}
                        </button>
                    )}
                </div>
            )}

            <DataTable
                title={embedded ? t('Proforma Invoices') : t('All Proformas')}
                columns={columns}
                {...proformasTable.tableProps}
                searchable
                searchPlaceholder={t('Search proforma # or customer...')}
                exportable
                exportFilename="proformas"
                permissions={permissions}
                filters={tableFilters}
                actions={dataTableActions}
                rowActions={rowActions}
                totals={totals}
                emptyMessage={t("No proformas found. Click 'Create Proforma' to create one.")}
            />

            {itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete Proforma')}
                    message={t('Are you sure you want to delete proforma "{no}"? This action cannot be undone.', { no: itemToDelete.proforma_number })}
                    onConfirm={handleDelete}
                    onCancel={() => setItemToDelete(null)}
                />
            )}

            <Modal
                isOpen={!!convertItem}
                onClose={() => { setConvertItem(null); setShortageInfo(null); }}
                title={t('Convert Proforma — {no}', { no: convertItem?.proforma_number || '' })}
                size="md"
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                        <Button variant="danger_outline" onClick={() => { setConvertItem(null); setShortageInfo(null); }}>{t('Cancel')}</Button>
                        <Button variant="primary" onClick={() => handleConvert()} disabled={converting}>
                            {converting ? t('Converting...') : t('Convert to Sale')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    {!shortageInfo && (
                        <div className="text-sm text-slate-600 dark:text-slate-300">
                            <p>{t('Converting this proforma to a sale will:')}</p>
                            <ul className="list-disc list-inside mt-2 space-y-1 text-xs">
                                <li>{t('Check current stock availability for all proforma items')}</li>
                                <li>{t('Create a completed sale with stock deductions')}</li>
                                <li>{t('Set the sale payment status to UNPAID')}</li>
                                <li>{t('Mark this proforma as CONVERTED')}</li>
                                <li>{t('Link the proforma to the new sale')}</li>
                            </ul>
                        </div>
                    )}
                    {shortageInfo && (
                        <div className="space-y-3">
                            <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                                <p className="text-sm font-medium text-amber-800 dark:text-amber-400">
                                    {t('Some proforma items are out of stock or insufficient.')}
                                </p>
                                <p className="text-xs text-amber-700 dark:text-amber-500 mt-1">
                                    {t('Please restock the items below before converting this proforma to a sale.')}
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
                                            <div className="text-slate-600 dark:text-slate-300">{t('Proforma: {qty}', { qty: toFixed(s.proforma_qty) })}</div>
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
        </div>
    );
}
