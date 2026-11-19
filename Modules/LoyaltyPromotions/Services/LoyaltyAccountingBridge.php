<?php

namespace Modules\LoyaltyPromotions\Services;

class LoyaltyAccountingBridge
{
    /**
     * Resolves the ledger mapping key for loyalty point redemptions.
     * Returns 'sale.loyalty_expense' if mapped in Accounting, else 'sale.discounts'.
     */
    public static function resolveLoyaltyAccountKey(?int $companyId = null): string
    {
        if (class_exists(\Modules\Accounting\Models\AccountMapping::class)) {
            $hasMapping = \Modules\Accounting\Models\AccountMapping::withoutGlobalScopes()
                ->where('company_id', $companyId ?: session('current_company_id'))
                ->where('mapping_key', 'sale.loyalty_expense')
                ->exists();

            if ($hasMapping) {
                return 'sale.loyalty_expense';
            }
        }

        return 'sale.discounts';
    }
}
