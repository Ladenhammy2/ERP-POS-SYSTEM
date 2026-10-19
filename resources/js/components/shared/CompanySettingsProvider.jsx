import React, { createContext, useContext, useState, useEffect, useCallback } from 'react';
import axios from 'axios';

const CompanySettingsContext = createContext(null);

export function CompanySettingsProvider({ children }) {
    const [company, setCompany] = useState(null);
    const [loading, setLoading] = useState(true);

    const fetchCompany = useCallback(async () => {
        setLoading(true);
        try {
            const res = await axios.get('api/company/current');
            setCompany(res.data.data);
        } catch (err) {
            setCompany(null);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        fetchCompany();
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
        defaultCurrencyPrecision: company?.default_currency_precision ? Number(company.default_currency_precision) : 2,
        currencySymbolPosition: company?.currency_symbol_position || 'after',
        receiptSettings: company?.receipt_settings || {},
        currencySymbol: company?.currency?.symbol || company?.default_currency_code || '',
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
