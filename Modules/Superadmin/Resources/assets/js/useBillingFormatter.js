import { useEffect, useState } from 'react';
import axios from 'axios';
import { useCurrencyFormatter } from '@shared';

/**
 * Formats amounts denominated in the platform billing currency
 * (sa_settings.billing_currency) — package prices, subscription
 * payments, commissions. These are platform-level amounts, not
 * company money, so they ignore the viewer's company currency.
 *
 * The code is cached module-wide so tabs don't refetch settings.
 */
let cachedCode = null;

export default function useBillingFormatter() {
    const { formatAmount } = useCurrencyFormatter();
    const [code, setCode] = useState(cachedCode || 'USD');

    useEffect(() => {
        if (cachedCode) return;
        axios.get('superadmin/api/settings')
            .then((res) => {
                cachedCode = res.data.data?.billing_currency || 'USD';
                setCode(cachedCode);
            })
            .catch(() => {});
    }, []);

    const bill = (v) => `${code} ${formatAmount(v)}`;

    return { bill, billingCurrency: code };
}
