import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Button, FormContainer, FormSection, FormLabel, useCompanySettings, useT } from '../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';
const checkboxClass = 'w-5 h-5 rounded border-slate-300 dark:border-slate-600 text-indigo-600 focus:ring-indigo-500';

const DEFAULT_RECEIPT = {
    mode: 'a4',
    paper_width: 80,
    auto_print: true,
    copies: 1,
    show_logo: true,
    show_customer: true,
    show_cashier: true,
    show_tax_breakdown: false,
    show_due_balance: true,
    show_barcode: false,
    header_note: '',
    footer_text: '',
};

export default function GeneralSettingsPage({ readOnly = false }) {
    const { company, defaultPagination, defaultCurrencyPrecision, currencySymbolPosition, posIdleLockMinutes, refresh, loading: settingsLoading } = useCompanySettings();
    const [form, setForm] = useState({
        default_pagination: 10,
        pos_idle_lock_minutes: 5,
        page_live_refresh_seconds: 0,
        pos_max_discount_percent: '',
        attendance_geofence_required: false,
        default_currency_precision: 2,
        currency_symbol_position: 'after',
        invoice_header_color: '#2f93ee',
        receipt_settings: { ...DEFAULT_RECEIPT },
    });
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    useEffect(() => {
        if (company) {
            setForm({
                default_pagination: defaultPagination,
                pos_idle_lock_minutes: posIdleLockMinutes,
                page_live_refresh_seconds: company.page_live_refresh_seconds ?? 0,
                pos_max_discount_percent: company.pos_max_discount_percent ?? '',
                attendance_geofence_required: !!company.attendance_geofence_required,
                default_currency_precision: defaultCurrencyPrecision,
                currency_symbol_position: currencySymbolPosition,
                invoice_header_color: company.invoice_header_color || '#2f93ee',
                receipt_settings: { ...DEFAULT_RECEIPT, ...(company.receipt_settings || {}) },
            });
        }
    }, [company, defaultPagination, defaultCurrencyPrecision, currencySymbolPosition, posIdleLockMinutes]);

    const handleChange = (e) => {
        const { name, value, type, checked } = e.target;
        setForm((prev) => ({ ...prev, [name]: type === 'checkbox' ? checked : value }));
    };

    const handleReceiptChange = (e) => {
        const { name, value, type, checked } = e.target;
        const parsed = type === 'checkbox' ? checked : (name === 'paper_width' || name === 'copies' ? parseInt(value, 10) : value);
        setForm((prev) => ({
            ...prev,
            receipt_settings: { ...prev.receipt_settings, [name]: parsed },
        }));
    };

    const safeInvoiceHeaderColor = /^#[0-9A-Fa-f]{6}$/.test(form.invoice_header_color || '')
        ? form.invoice_header_color
        : '#2f93ee';

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (!company) return;
        setSaving(true);
        try {
            await axios.put(`api/companies/${company.id}`, {
                name: company.name,
                ...form,
                // Blank ceiling = uncapped; send null so it clears.
                pos_max_discount_percent: form.pos_max_discount_percent === '' ? null : Number(form.pos_max_discount_percent),
                page_live_refresh_seconds: Number(form.page_live_refresh_seconds) || 0,
            });
            toast.success(t('General settings saved successfully'));
            await refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save settings'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('General Settings')}
            description={t('Manage default preferences for your organization.')}
            loading={settingsLoading}
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                <fieldset disabled={readOnly} className="contents">
                <FormSection title={t('Defaults')} columns={2}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Default Pagination')}</FormLabel>
                        <input
                            name="default_pagination"
                            type="number"
                            min="1"
                            max="500"
                            value={form.default_pagination}
                            onChange={handleChange}
                            required
                            className={inputClass}
                            placeholder="10"
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Number of rows shown per page in tables across the system.')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('POS Terminal Auto-Lock (minutes)')}</FormLabel>
                        <input
                            name="pos_idle_lock_minutes"
                            type="number"
                            min="1"
                            max="480"
                            value={form.pos_idle_lock_minutes}
                            onChange={handleChange}
                            required
                            className={inputClass}
                            placeholder="5"
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Minutes of inactivity before the POS terminal locks and requires the cashier\u2019s password (1–480).')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Page Live Refresh')}</FormLabel>
                        <select
                            name="page_live_refresh_seconds"
                            value={form.page_live_refresh_seconds}
                            onChange={handleChange}
                            className={inputClass}
                        >
                            <option value={0}>{t('Off')}</option>
                            <option value={15}>{t('Every 15 seconds')}</option>
                            <option value={30}>{t('Every 30 seconds')}</option>
                            <option value={60}>{t('Every 1 minute')}</option>
                            <option value={120}>{t('Every 2 minutes')}</option>
                            <option value={300}>{t('Every 5 minutes')}</option>
                            <option value={600}>{t('Every 10 minutes')}</option>
                        </select>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Automatically reloads table and dashboard data on every page at this interval. Pauses while the tab is hidden.')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Default Currency Decimal Precision')}</FormLabel>
                        <input
                            name="default_currency_precision"
                            type="number"
                            min="0"
                            max="6"
                            value={form.default_currency_precision}
                            onChange={handleChange}
                            required
                            className={inputClass}
                            placeholder="2"
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Number of decimal places used when displaying currency values (0–6).')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Currency Symbol Position')}</FormLabel>
                        <select
                            name="currency_symbol_position"
                            value={form.currency_symbol_position}
                            onChange={handleChange}
                            className={inputClass}
                        >
                            <option value="after">{t('After value (e.g. 1,234.50 USD)')}</option>
                            <option value="before">{t('Before value (e.g. USD 1,234.50)')}</option>
                        </select>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Where the currency code appears relative to the amount.')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Invoice Header Colour')}</FormLabel>
                        <div className="flex items-center gap-3">
                            <input
                                name="invoice_header_color"
                                type="color"
                                value={safeInvoiceHeaderColor}
                                onChange={handleChange}
                                className="h-11 w-16 p-1 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 cursor-pointer"
                            />
                            <input
                                name="invoice_header_color"
                                type="text"
                                value={form.invoice_header_color}
                                onChange={handleChange}
                                className={inputClass}
                                placeholder="#2f93ee"
                                pattern="^#[0-9A-Fa-f]{6}$"
                            />
                        </div>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Used for the invoice table header row colour in printed invoice PDFs.')}
                        </p>
                    </div>
                </FormSection>

                <FormSection title={t('POS & Attendance Controls')} columns={2}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Maximum Discount (%)')}</FormLabel>
                        <input
                            name="pos_max_discount_percent"
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            value={form.pos_max_discount_percent}
                            onChange={handleChange}
                            className={inputClass}
                            placeholder={t('No limit')}
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Discounts above this limit on sales, quotations and proformas require the {code} permission. Leave empty for no cap.', { code: 'sales.discount_override' })}
                        </p>
                    </div>
                    <div className="flex items-start gap-3 pt-2">
                        <input
                            type="checkbox"
                            id="attendance_geofence_required"
                            name="attendance_geofence_required"
                            checked={form.attendance_geofence_required}
                            onChange={handleChange}
                            className={checkboxClass}
                        />
                        <label htmlFor="attendance_geofence_required" className="text-sm text-slate-700 dark:text-slate-300">
                            {t('Require geofenced punches')}
                            <span className="block text-xs text-gray-500 dark:text-slate-400 mt-0.5">
                                {t('Web clock-ins outside every configured attendance location are refused instead of only flagged.')}
                            </span>
                        </label>
                    </div>
                </FormSection>

                <FormSection title={t('Receipt Printing')} columns={2}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Sale Print Format')}</FormLabel>
                        <select
                            name="mode"
                            value={form.receipt_settings.mode}
                            onChange={handleReceiptChange}
                            className={inputClass}
                        >
                            <option value="a4">{t('Standard Invoice (A4)')}</option>
                            <option value="thermal">{t('Thermal Receipt')}</option>
                        </select>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Which document is produced when printing a sale.')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Paper Width')}</FormLabel>
                        <select
                            name="paper_width"
                            value={form.receipt_settings.paper_width}
                            onChange={handleReceiptChange}
                            disabled={form.receipt_settings.mode !== 'thermal'}
                            className={inputClass}
                        >
                            <option value={80}>{t('80mm (standard roll)')}</option>
                            <option value={58}>{t('58mm (narrow roll)')}</option>
                        </select>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Width of the thermal paper roll in the printer.')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Copies')}</FormLabel>
                        <input
                            name="copies"
                            type="number"
                            min="1"
                            max="3"
                            value={form.receipt_settings.copies}
                            onChange={handleReceiptChange}
                            disabled={form.receipt_settings.mode !== 'thermal'}
                            className={inputClass}
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Number of receipt copies printed per sale (1–3).')}
                        </p>
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Header Note')}</FormLabel>
                        <input
                            name="header_note"
                            type="text"
                            maxLength="255"
                            value={form.receipt_settings.header_note}
                            onChange={handleReceiptChange}
                            disabled={form.receipt_settings.mode !== 'thermal'}
                            className={inputClass}
                            placeholder={t('e.g. VAT Invoice')}
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Optional line printed under the company details.')}
                        </p>
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Footer Text')}</FormLabel>
                        <textarea
                            name="footer_text"
                            rows="2"
                            maxLength="500"
                            value={form.receipt_settings.footer_text}
                            onChange={handleReceiptChange}
                            disabled={form.receipt_settings.mode !== 'thermal'}
                            className={inputClass}
                            placeholder={t('e.g. Goods once sold are not returnable. Thank you!')}
                        />
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            {t('Printed at the bottom of the receipt. Defaults to a thank-you line.')}
                        </p>
                    </div>
                    <div className="sm:col-span-2 grid grid-cols-2 sm:grid-cols-3 gap-3 pt-1">
                        {[
                            ['auto_print', 'Auto-print after sale'],
                            ['show_logo', 'Show logo'],
                            ['show_customer', 'Show customer'],
                            ['show_cashier', 'Show cashier'],
                            ['show_tax_breakdown', 'Itemised tax'],
                            ['show_due_balance', 'Show balance due'],
                            ['show_barcode', 'Show barcode'],
                        ].map(([key, label]) => (
                            <div key={key} className="flex items-center gap-3">
                                <input
                                    type="checkbox"
                                    id={`receipt_${key}`}
                                    name={key}
                                    checked={!!form.receipt_settings[key]}
                                    onChange={handleReceiptChange}
                                    disabled={key !== 'auto_print' && form.receipt_settings.mode !== 'thermal'}
                                    className={checkboxClass}
                                />
                                <label htmlFor={`receipt_${key}`} className="text-sm text-slate-700 dark:text-slate-300">{t(label)}</label>
                            </div>
                        ))}
                    </div>
                    <p className="sm:col-span-2 text-xs text-gray-500 dark:text-slate-400">
                        {t('Thermal mode prints a roll-width receipt for the sale instead of the A4 invoice — in the POS terminal, the sales list, and the sale detail page (the A4 invoice remains available there as a secondary option).')}
                    </p>
                </FormSection>

                </fieldset>
                {!readOnly && (
                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-2">
                        <Button type="button" variant="danger_outline" onClick={() => window.location.reload()} disabled={saving}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : t('Update Settings')}
                        </Button>
                    </div>
                )}
            </form>
        </FormContainer>
    );
}
