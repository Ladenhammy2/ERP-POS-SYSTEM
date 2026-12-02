import React, { createContext, useContext, useState, useEffect, useCallback } from 'react';
import { prefetchCompanyCurrent, resetCompanyPrefetch } from '../../lib/bootPrefetch';

const CompanySettingsContext = createContext(null);

export function CompanySettingsProvider({ children }) {
    const [company, setCompany] = useState(null);
    const [loading, setLoading] = useState(true);

    // fresh=false (mount) may consume the boot prefetch; refresh() always
    // forces a new request — it runs after company switches where the
    // prefetched payload belongs to the OLD session company.
    const fetchCompany = useCallback(async (fresh = true) => {
        if (fresh) resetCompanyPrefetch();
        setLoading(true);
        try {
            const company = await prefetchCompanyCurrent();
            setCompany(company);
            // Mirror for the offline POS boot — currency/receipt/idle-lock
            // settings must survive a reload with no network.
            import('../../lib/offlineDb')
                .then(({ offlineDb }) => offlineDb.meta.put({ key: 'boot:company', value: company }))
                .catch(() => {});
        } catch (err) {
            if (!err?.response) {
                try {
                    const { offlineDb } = await import('../../lib/offlineDb');
                    const cached = await offlineDb.meta.get('boot:company');
                    if (cached?.value) {
                        setCompany(cached.value);
                        return;
                    }
                } catch { /* no cache → fall through to null */ }
            }
            setCompany(null);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        // Mount may consume the boot prefetch promise — post-mount refreshes
        // (company switch) go through refresh() → fetchCompany() → fresh=true.
        fetchCompany(false);
    }, [fetchCompany]);

    useEffect(() => {
        if (company?.logo_path) {
            let link = document.querySelector("link[rel~='icon']");
            if (!link) {
                link = document.createElement('link');
                link.rel = 'icon';
                document.head.appendChild(link);
            }
            link.href = company.logo_path;
        }

        if (company?.name) {
            document.title = company.name + ' · SehaCore';
        }
    }, [company]);

    const exchangeRates = React.useMemo(() => {
        const raw = company?.exchange_rates;
        if (!raw) return {};
        if (Array.isArray(raw)) {
            const map = {};
            raw.forEach((r) => { if (r?.currency_code) map[r.currency_code] = r; });
            return map;
        }
        return typeof raw === 'object' ? raw : {};
    }, [company?.exchange_rates]);

    const baseCurrencyCode = company?.default_currency_code || '';

    const getExchangeRate = useCallback((currencyCode) => {
        if (!currencyCode || currencyCode === baseCurrencyCode) return 1.0;
        const entry = exchangeRates[currencyCode];
        if (!entry) return 1.0;
        if (entry.rate_to_base != null && Number(entry.rate_to_base) > 0) {
            return Number(entry.rate_to_base);
        }
        if (entry.base_to_rate != null && Number(entry.base_to_rate) > 0) {
            return 1 / Number(entry.base_to_rate);
        }
        return 1.0;
    }, [baseCurrencyCode, exchangeRates]);

    const convertToBase = useCallback((amount, foreignCode) => {
        const num = parseFloat(amount) || 0;
        if (num === 0 || !foreignCode || foreignCode === baseCurrencyCode) return num;
        return num * getExchangeRate(foreignCode);
    }, [baseCurrencyCode, getExchangeRate]);

    const convertFromBase = useCallback((amount, targetCode) => {
        const num = parseFloat(amount) || 0;
        if (num === 0 || !targetCode || targetCode === baseCurrencyCode) return num;
        const entry = exchangeRates[targetCode];
        if (entry?.base_to_rate != null && Number(entry.base_to_rate) > 0) {
            return num * Number(entry.base_to_rate);
        }
        const rate = getExchangeRate(targetCode);
        return rate > 0 ? num / rate : num;
    }, [baseCurrencyCode, exchangeRates, getExchangeRate]);

    const convertCurrency = useCallback((amount, fromCode, toCode) => {
        if (!fromCode || !toCode || fromCode === toCode) return parseFloat(amount) || 0;
        const base = convertToBase(amount, fromCode);
        return convertFromBase(base, toCode);
    }, [convertToBase, convertFromBase]);

    const value = {
        company,
        settings: company || {},
        loading,
        refresh: fetchCompany,
        exchangeRates,
        getExchangeRate,
        convertToBase,
        convertFromBase,
        convertCurrency,
        defaultPagination: company?.default_pagination ? Number(company.default_pagination) : 10,
        posIdleLockMinutes: company?.pos_idle_lock_minutes ? Number(company.pos_idle_lock_minutes) : 5,
        liveRefreshSeconds: company?.page_live_refresh_seconds ? Number(company.page_live_refresh_seconds) : 0,
        defaultCurrencyPrecision: company?.default_currency_precision != null ? Number(company.default_currency_precision) : 2,
        currencySymbolPosition: company?.currency_symbol_position || 'after',
        receiptSettings: company?.receipt_settings || {},
        // Display uses the ISO 4217 code ("KES", "USD") — stored symbols are
        // ambiguous across currencies ("Sh" is shared by KES/UGX/TZS, "£" by
        // GBP/EGP/SDG/SSP, "$"/"¥"/"Fr" by dozens). The symbol column remains
        // as reference data on the Currency page only.
        currencySymbol: company?.default_currency_code || company?.currency?.symbol || '',
        dateFormat: company?.date_format || 'd/m/Y',
        timeFormat: company?.time_format || 'H:i',
        timezone: company?.timezone || 'UTC',
        defaultRetailProfitPercent: company?.default_retail_profit_percent != null ? Number(company.default_retail_profit_percent) : 0,
        defaultWholesaleProfitPercent: company?.default_wholesale_profit_percent != null ? Number(company.default_wholesale_profit_percent) : 0,
    };

    return (
        <CompanySettingsContext.Provider value={value}>
            {children}
        </CompanySettingsContext.Provider>
    );
}

export function useCompanySettings() {
    const context = useContext(CompanySettingsContext);
    if (!context) {
        throw new Error('useCompanySettings must be used within a CompanySettingsProvider');
    }
    return context;
}
