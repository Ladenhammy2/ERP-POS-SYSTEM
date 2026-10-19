import React, { useMemo } from 'react';
import { useCurrencyFormatter } from './useCurrencyFormatter';
import { useCompanySettings } from './CompanySettingsProvider';

/**
 * Preset column factories for DataTable.
 *
 * These produce consistent, styled column definitions for the common
 * financial columns used across POS and report pages:
 *   - Grand Total  (slate, medium font)
 *   - Cash Paid    (green, medium font)
 *   - Balance Due  (red when > 0, slate when 0)
 *
 * Usage:
 *   import { useColumnPresets } from '../../../../components/shared';
 *   const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
 *   const columns = [
 *     grandTotalColumn(),                      // defaults to key 'grand_total'
 *     cashPaidColumn({ key: 'total_paid' }),   // override key for purchases
 *     balanceDueColumn(),
 *   ];
 */
export function useColumnPresets() {
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    // Memoized so the factories keep stable identities — callers put them in
    // useMemo dep lists for `columns`, and fresh closures would invalidate
    // that memo (plus everything downstream in DataTable) on every render.
    return useMemo(() => {
        const grandTotalColumn = (opts = {}) => {
            const key = opts.key ?? 'grand_total';
            return {
                key,
                label: 'Grand Total',
                sortable: true,
                className: 'text-right whitespace-nowrap',
                exportValue: (row) => toFixed(row[key]),
                render: (row) => (
                    <span className="font-medium text-slate-700 dark:text-slate-200">
                        {formatCurrency(row[key], currencyCode)}
                    </span>
                ),
                ...opts,
            };
        };

        const cashPaidColumn = (opts = {}) => {
            const key = opts.key ?? 'amount_paid';
            return {
                key,
                label: 'Cash Paid',
                sortable: true,
                className: 'text-right whitespace-nowrap',
                exportValue: (row) => toFixed(row[key]),
                render: (row) => (
                    <span className="font-medium text-green-600 dark:text-green-400">
                        {formatCurrency(row[key], currencyCode)}
                    </span>
                ),
                ...opts,
            };
        };

        const balanceDueColumn = (opts = {}) => {
            const key = opts.key ?? 'balance_due';
            return {
                key,
                label: 'Balance Due',
                sortable: true,
                className: 'text-right whitespace-nowrap',
                exportValue: (row) => toFixed(row[key]),
                render: (row) => (
                    <span className={`font-medium ${parseFloat(row[key]) > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>
                        {formatCurrency(row[key], currencyCode)}
                    </span>
                ),
                ...opts,
            };
        };

        return { grandTotalColumn, cashPaidColumn, balanceDueColumn };
    }, [formatCurrency, toFixed, currencyCode]);
}

export default useColumnPresets;
