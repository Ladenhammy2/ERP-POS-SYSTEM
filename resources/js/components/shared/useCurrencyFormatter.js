import { useCallback } from 'react';
import { useCompanySettings } from './CompanySettingsProvider';
import { useLocale } from './LocaleProvider';

/**
 * Hook that returns currency formatting functions using the
 * company's default currency decimal precision and symbol position
 * from General Settings.
 *
 * Usage:
 *   const { formatCurrency, formatAmount } = useCurrencyFormatter();
 *   formatCurrency(1234.5, 'USD')  // "1,234.50 USD" (after) or "USD 1,234.50" (before)
 *   formatAmount(1234.5)           // "1,234.50"
 */
export function useCurrencyFormatter() {
    const { defaultCurrencyPrecision, currencySymbolPosition, currencySymbol } = useCompanySettings();
    const { locale } = useLocale();
    // Numbers localize with the UI language — ar renders Arabic-Indic digits
    // and Arabic separators. 'en'/undefined keeps the browser default.
    const intlLocale = locale === 'ar' ? 'ar-EG' : undefined;
    const precision = Number.isFinite(defaultCurrencyPrecision) ? defaultCurrencyPrecision : 2;
    const position = currencySymbolPosition === 'before' ? 'before' : 'after';

    const formatAmount = useCallback(
        (val) => {
            const num = parseFloat(val || 0);
            return num.toLocaleString(intlLocale, {
                minimumFractionDigits: precision,
                maximumFractionDigits: precision,
            });
        },
        [precision, intlLocale]
    );

    const formatCurrency = useCallback(
        (val, currency) => {
            const num = parseFloat(val || 0);
            const formatted = num.toLocaleString(intlLocale, {
                minimumFractionDigits: precision,
                maximumFractionDigits: precision,
            });
            // A caller-passed code (e.g. "USD" on a foreign-currency row)
            // always wins over the company default — otherwise amounts in
            // another currency would be labelled with the company's code.
            const display = currency || currencySymbol;
            if (!display) return formatted;
            return position === 'before'
                ? `${display} ${formatted}`
                : `${formatted} ${display}`;
        },
        // intlLocale must be a dep — without it the memoized callback keeps
        // the pre-switch digits after a language change until remount.
        [precision, intlLocale, position, currencySymbol]
    );

    const toFixed = useCallback(
        (val) => {
            const num = parseFloat(val || 0);
            return num.toFixed(precision);
        },
        [precision]
    );

    return { formatCurrency, formatAmount, toFixed, precision, currencySymbolPosition: position, currencySymbol };
}

export default useCurrencyFormatter;
