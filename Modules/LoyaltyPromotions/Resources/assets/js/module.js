/**
 * Loyalty & Promotions module manifest — picked up by
 * resources/js/moduleRegistry.js via import.meta.glob. Removing this
 * folder simply drops the 'loyalty.promotions' key and the page unmounts.
 */
export default {
    name: 'LoyaltyPromotions',
    pages: {
        'loyalty.promotions': () => import('./index.js'),
    },
};
