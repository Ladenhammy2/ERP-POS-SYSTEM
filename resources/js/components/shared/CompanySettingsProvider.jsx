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
            document.title = company.name + ' · HRMbot';
        }
    }, [company]);

    const value = {
        company,
        settings: company || {},
        loading,
        refresh: fetchCompany,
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
