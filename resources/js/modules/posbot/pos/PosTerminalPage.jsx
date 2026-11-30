import React, { useState, useEffect, useMemo, useCallback, useRef, memo } from 'react';
import posApi from '../../../lib/posApi';
import { printUrl } from '../../../lib/printDoc';
import { startConnectivity, isOnline } from '../../../lib/offlineConnectivity';
import { refreshCatalog, searchCustomersLocal, catalogAge } from '../../../lib/offlineStore';
import {
    drainOutbox, counts as outboxCounts, allItems as outboxItems,
    voidItem as voidOutboxItem, retryItem as retryOutboxItem,
    saleDisplaySnapshot, OUTBOX_EVENT,
} from '../../../lib/offlineOutbox';
import { offlineReceiptHtml } from '../../../lib/offlineReceipt';
import { setScope, deviceId } from '../../../lib/offlineDb';
import {
    useToast, useCurrencyFormatter, useCompanySettings, useDateFormatter,
    CustomerSelect, Button, Modal, DateChooser, CartTable, ReceiptPrintModal,
    sanitizeInteger, blockNonIntegerKeys, useT, useLocale,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { useEnabledModules } from '../../../navigation/enabledModules';
import { shortExpiryItems, shortExpiryFlag } from '../../../lib/shortExpiry';
import {
    Search, ShoppingCart, Trash2, Plus, Minus, X, Package, User,
    CreditCard, Calculator, Receipt, Loader2, CheckCircle2, Tag,
    Wallet, ArrowRight, Percent, FileText, Calendar, Pause, Clock,
    Lock, Unlock, ArrowDownCircle, ArrowUpCircle, History, AlertTriangle,
    ScanBarcode, MapPin, ChevronDown, WifiOff, RefreshCw,
    Grid2x2, Grid3x3, LayoutGrid,
} from 'lucide-react';

// Product card display sizes — a per-device density preference, persisted
// in localStorage (never company state, never synced).
const CARD_SIZES = {
    sm: {
        label: 'Small',
        Icon: LayoutGrid,
        grid: 'grid-cols-4 sm:grid-cols-5 md:grid-cols-6 lg:grid-cols-8 xl:grid-cols-10 2xl:grid-cols-12',
        pad: 'p-1.5',
        name: 'text-[10px] min-h-[1.5rem]',
        price: 'text-[11px]',
        icon: 'w-5 h-5',
        mb: 'mb-1',
    },
    md: {
        label: 'Medium',
        Icon: Grid3x3,
        grid: 'grid-cols-3 sm:grid-cols-4 md:grid-cols-5 lg:grid-cols-6 xl:grid-cols-8 2xl:grid-cols-10',
        pad: 'p-2',
        name: 'text-[11px] min-h-[1.75rem]',
        price: 'text-xs',
        icon: 'w-6 h-6',
        mb: 'mb-1.5',
    },
    lg: {
        label: 'Large',
        Icon: Grid2x2,
        grid: 'grid-cols-2 sm:grid-cols-3 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6',
        pad: 'p-3',
        name: 'text-sm min-h-[2.25rem]',
        price: 'text-sm',
        icon: 'w-8 h-8',
        mb: 'mb-2',
    },
};
const CARD_SIZE_KEYS = Object.keys(CARD_SIZES);

const PAYMENT_METHODS = [
    { value: 'CASH', label: 'Cash', icon: Wallet },
    { value: 'BANK_TRANSFER', label: 'Bank Transfer', icon: CreditCard },
    { value: 'CHEQUE', label: 'Cheque', icon: Receipt },
    { value: 'MOBILE_MONEY', label: 'Mobile Money', icon: Calculator },
    { value: 'CASH_UNLINKED', label: 'Cash (Unlinked)', icon: Wallet },
    { value: 'STORE_CREDIT', label: 'Store Credit', icon: Wallet },
];

// ─── Shared search cache (same pattern as CartTable/AsyncSelect) ──────
// Keyed by search term, 30s TTL, deduplicates in-flight requests.
const searchCache = new Map();
const pendingSearches = new Map();
const CACHE_TTL = 30_000;

// An unattended terminal is an open drawer — after this much inactivity the
// screen locks and the signed-in cashier's password is required to resume.
// The timeout is a company setting (pos_idle_lock_minutes); this is the
// fallback before company settings finish loading.
const DEFAULT_IDLE_LOCK_MINUTES = 5;

// Loyalty & Promotions pricing engine — globbed (never statically imported)
// so deleting the module folder degrades the terminal to plain pricing
// instead of breaking the build, mirroring moduleRegistry.js.
const lpEngineModules = import.meta.glob('../../../../../Modules/LoyaltyPromotions/Resources/assets/js/pricingEngine.js', { eager: true });
const lpPrice = Object.values(lpEngineModules)[0]?.price || null;

function fetchSearchProducts(search) {
    const key = search || '';
    const cached = searchCache.get(key);
    if (cached && Date.now() - cached.ts < CACHE_TTL) {
        return Promise.resolve(cached.data);
    }
    if (pendingSearches.has(key)) {
        return pendingSearches.get(key);
    }
    const promise = posApi.get('api/sales/search-products', { params: { search: key } })
        .then((res) => {
            const data = res.data.data || [];
            searchCache.set(key, { data, ts: Date.now() });
            pendingSearches.delete(key);
            return data;
        })
        .catch(() => {
            pendingSearches.delete(key);
            return [];
        });
    pendingSearches.set(key, promise);
    return promise;
}

function calcLine(row) {
    const qty = parseFloat(row.quantity) || 0;
    const unitPrice = parseFloat(row.unit_price) || 0;
    const grossBase = qty * unitPrice;
    const discValue = parseFloat(row.discount_value) || 0;
    const discType = row.discount_type;

    let discountAmount = 0;
    if (discType === 'PERCENTAGE') {
        discountAmount = Math.min(grossBase, grossBase * (discValue / 100));
    } else if (discType === 'FIXED') {
        discountAmount = Math.min(grossBase, discValue);
    }

    const taxableBase = grossBase - discountAmount;
    const taxRate = parseFloat(row.tax_rate) || 0;
    let netBase, taxAmount, lineTotal;
    if (row.tax_type === 'inclusive' && taxRate > 0) {
        netBase = taxableBase / (1 + taxRate / 100);
        taxAmount = taxableBase - netBase;
        lineTotal = taxableBase;
    } else {
        netBase = taxableBase;
        taxAmount = taxableBase * (taxRate / 100);
        lineTotal = netBase + taxAmount;
    }

    return { grossBase, discountAmount, netBase, taxAmount, lineTotal };
}

// ─── Item Edit Modal (price, discount, notes) ─────────────────────────
// priceFloor = the product's catalog price for the active price_type —
// without sales.price_override the input can't go below it (the server
// enforces the same floor via PricingPolicy).
function ItemEditModal({ item, formatCurrency, currencyCode, canPriceOverride, onClose, onSave }) {
    const t = useT();
    const priceFloor = canPriceOverride ? 0 : (parseFloat(item.catalog_price) || 0);
    const [unitPrice, setUnitPrice] = useState(item.unit_price || '');
    const [discountType, setDiscountType] = useState(item.discount_type || 'NONE');
    const [discountValue, setDiscountValue] = useState(item.discount_value || '');
    const [notes, setNotes] = useState(item.notes || '');

    // Calculate preview
    const qty = parseFloat(item.quantity) || 0;
    const price = parseFloat(unitPrice) || 0;
    const gross = qty * price;
    let discountAmount = 0;
    if (discountType === 'PERCENTAGE') {
        discountAmount = Math.min(gross, gross * ((parseFloat(discountValue) || 0) / 100));
    } else if (discountType === 'FIXED') {
        discountAmount = Math.min(gross, parseFloat(discountValue) || 0);
    }
    const taxableBase = gross - discountAmount;
    const taxRate = parseFloat(item.tax_rate) || 0;
    let netBase, taxAmount, lineTotal;
    if (item.tax_type === 'inclusive' && taxRate > 0) {
        netBase = taxableBase / (1 + taxRate / 100);
        taxAmount = taxableBase - netBase;
        lineTotal = taxableBase;
    } else {
        netBase = taxableBase;
        taxAmount = taxableBase * (taxRate / 100);
        lineTotal = netBase + taxAmount;
    }

    const handleSave = () => {
        onSave({
            unit_price: unitPrice,
            discount_type: discountType,
            discount_value: discountValue,
            notes,
        });
    };

    return (
        <Modal isOpen={true} onClose={onClose} title={t('Edit Item')} size="md">
            <div className="space-y-4">
                {/* Product info */}
                <div className="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700">
                    <p className="font-medium text-slate-700 dark:text-slate-200">{item.product_name}</p>
                    {item.product_sku && (
                        <p className="text-xs text-slate-400 mt-0.5">{t('SKU: {sku}', { sku: item.product_sku }, { digits: false })}</p>
                    )}
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        {t('Qty:')} <span className="font-medium">{qty}</span>
                    </p>
                </div>

                {/* Unit Price */}
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                        {t('Unit Price')}
                    </label>
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={unitPrice}
                        onChange={(e) => setUnitPrice(e.target.value)}
                        className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        placeholder="0.00"
                    />
                    {!canPriceOverride && priceFloor > 0 && (
                        <p className="text-xs text-amber-600 dark:text-amber-400 mt-1">
                            {t("Selling below {price} requires a manager's price override.", { price: formatCurrency(priceFloor, currencyCode) })}
                        </p>
                    )}
                </div>

                {/* Discount Type */}
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                        {t('Discount Type')}
                    </label>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={() => setDiscountType('NONE')}
                            className={`flex-1 px-3 py-2 text-sm font-medium rounded-lg border transition ${
                                discountType === 'NONE'
                                    ? 'bg-indigo-600 text-white border-indigo-600'
                                    : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700'
                            }`}
                        >
                            {t('None')}
                        </button>
                        <button
                            type="button"
                            onClick={() => setDiscountType('FIXED')}
                            className={`flex-1 px-3 py-2 text-sm font-medium rounded-lg border transition ${
                                discountType === 'FIXED'
                                    ? 'bg-indigo-600 text-white border-indigo-600'
                                    : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700'
                            }`}
                        >
                            {t('Fixed')}
                        </button>
                        <button
                            type="button"
                            onClick={() => setDiscountType('PERCENTAGE')}
                            className={`flex-1 px-3 py-2 text-sm font-medium rounded-lg border transition ${
                                discountType === 'PERCENTAGE'
                                    ? 'bg-indigo-600 text-white border-indigo-600'
                                    : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700'
                            }`}
                        >
                            {t('Percentage (%)')}
                        </button>
                    </div>
                </div>

                {/* Discount Value */}
                {discountType !== 'NONE' && (
                    <div>
                        <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                            {t('Discount Value')} {discountType === 'PERCENTAGE' ? '(%)' : `(${currencyCode || ''})`}
                        </label>
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={discountValue}
                            onChange={(e) => setDiscountValue(e.target.value)}
                            className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="0.00"
                        />
                    </div>
                )}

                {/* Notes */}
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                        {t('Note')}
                    </label>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={2}
                        className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500 resize-none"
                        placeholder={t('Add a note for this item (e.g. gift wrap, special instructions)...')}
                    />
                </div>

                {/* Summary preview */}
                <div className="p-3 rounded-lg bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-800 space-y-1">
                    <div className="flex justify-between text-xs">
                        <span className="text-slate-500 dark:text-slate-400">{t('Gross')}</span>
                        <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(gross, currencyCode)}</span>
                    </div>
                    {discountAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">{t('Discount')}</span>
                            <span className="font-medium text-red-600 dark:text-red-400">-{formatCurrency(discountAmount, currencyCode)}</span>
                        </div>
                    )}
                    {taxAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">{t('Tax ({rate}%)', { rate: taxRate })}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(taxAmount, currencyCode)}</span>
                        </div>
                    )}
                    <div className="flex justify-between text-sm pt-1 border-t border-indigo-200 dark:border-indigo-800">
                        <span className="font-medium text-slate-700 dark:text-slate-200">{t('Line Total')}</span>
                        <span className="font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(lineTotal, currencyCode)}</span>
                    </div>
                </div>

                {/* Actions */}
                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                    >
                        {t('Cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={handleSave}
                        className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                    >
                        <CheckCircle2 className="w-4 h-4" />
                        {t('Apply')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

// ─── Memoized ProductCard ─────────────────────────────────────────────
// Only re-renders when its own props change, not when cart/search state changes.
const ProductCard = memo(function ProductCard({ product, price, stock, outOfStock, currencyCode, formatCurrency, onAdd, size }) {
    const t = useT();
    const s = CARD_SIZES[size] || CARD_SIZES.md;
    const reorderLevel = product.reorder_level || 5;
    const isLowStock = !outOfStock && product.track_stock && stock <= reorderLevel;
    const expiry = shortExpiryFlag(product);

    return (
        <button
            onClick={() => onAdd(product)}
            disabled={outOfStock}
            className={`group relative flex flex-col items-center ${s.pad} rounded-lg border transition text-center ${outOfStock ? 'border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-900/50 opacity-60 cursor-not-allowed' : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 hover:border-indigo-400 dark:hover:border-indigo-500 hover:shadow-md cursor-pointer'}`}
        >
            {expiry && (
                <span
                    title={t('Batch {batch} expires {date}', { batch: expiry.batch_number, date: expiry.expiry_date })}
                    className="absolute top-1.5 left-1.5 px-1 py-0.5 text-[9px] font-bold rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/60 dark:text-amber-300">
                    {expiry.days_left <= 0 ? t('EXP TODAY') : t('EXP {days}D', { days: expiry.days_left })}
                </span>
            )}
            <div className={`w-full aspect-square ${s.mb} rounded-md bg-slate-100 dark:bg-slate-700 flex items-center justify-center overflow-hidden`}>
                {product.image ? (
                    <img src={product.image} alt={product.name} className="w-full h-full object-cover" loading="lazy" />
                ) : (
                    <Package className={`${s.icon} text-slate-300 dark:text-slate-600`} />
                )}
            </div>
            <p className={`${s.name} font-medium text-slate-700 dark:text-slate-200 line-clamp-2 mb-0.5 leading-tight`}>
                {product.name}
            </p>
            <p className={`${s.price} font-bold text-indigo-600 dark:text-indigo-400`}>
                {formatCurrency(price, currencyCode)}
            </p>
            {product.track_stock && (
                <span className={`absolute top-1.5 right-1.5 px-1 py-0.5 text-[9px] font-bold text-white rounded-full ${
                    outOfStock
                        ? 'bg-red-500'
                        : isLowStock
                        ? 'bg-amber-500'
                        : 'bg-green-500'
                }`}>
                    {outOfStock ? t('SOLD OUT') : t('{stock} · {status}', { stock, status: isLowStock ? t('REORDER') : t('IN STOCK') })}
                </span>
            )}
        </button>
    );
});

// ─── Memoized search result row ────────────────────────────────────────
const SearchResultRow = memo(function SearchResultRow({ product, price, stock, outOfStock, currencyCode, formatCurrency, onAdd }) {
    const t = useT();
    const reorderLevel = product.reorder_level || 5;
    const isLowStock = !outOfStock && product.track_stock && stock <= reorderLevel;
    const expiry = shortExpiryFlag(product);

    return (
        <button
            type="button"
            disabled={outOfStock}
            onClick={() => {
                if (!outOfStock) {
                    onAdd(product);
                }
            }}
            className={`w-full text-start px-4 py-2.5 flex items-center justify-between gap-3 text-sm border-b border-slate-100 dark:border-slate-700 last:border-b-0 transition ${outOfStock ? 'opacity-50 cursor-not-allowed' : 'hover:bg-indigo-50 dark:hover:bg-indigo-900/30 cursor-pointer'}`}
        >
            <div className="flex items-center gap-2.5 min-w-0 flex-1">
                <Package className={`w-4 h-4 flex-shrink-0 ${outOfStock ? 'text-slate-300 dark:text-slate-700' : 'text-slate-400'}`} />
                <div className="flex flex-col min-w-0">
                    <span className={`font-medium truncate ${outOfStock ? 'line-through' : 'text-slate-700 dark:text-slate-200'}`}>
                        {product.name}
                    </span>
                    <span className="text-xs text-slate-400 truncate">
                        {[
                            product.sku ? t('SKU: {sku}', { sku: product.sku }, { digits: false }) : '',
                            product.barcode ? t('Barcode: {barcode}', { barcode: product.barcode }, { digits: false }) : '',
                        ].filter(Boolean).join(' · ')}
                    </span>
                </div>
            </div>
            <div className="flex items-center gap-2 flex-shrink-0">
                {product.track_stock && (
                    <span className={`px-1.5 py-0.5 rounded-full text-[10px] font-semibold ${
                        outOfStock
                            ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                            : isLowStock
                            ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                            : 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                    }`}>
                        {outOfStock ? t('Out of stock') : isLowStock ? t('{stock} left', { stock }) : t('{stock} in stock', { stock })}
                    </span>
                )}
                {expiry && !outOfStock && (
                    <span
                        title={t('Batch {batch} expires {date}', { batch: expiry.batch_number, date: expiry.expiry_date })}
                        className="px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300 whitespace-nowrap">
                        {expiry.days_left <= 0 ? t('Exp today') : t('Exp {days}d', { days: expiry.days_left })}
                    </span>
                )}
                <span className="text-sm font-bold text-indigo-600 dark:text-indigo-400 whitespace-nowrap">
                    {formatCurrency(price, currencyCode)}
                </span>
                {outOfStock ? (
                    <span className="text-xs font-medium text-red-400">{t('Out of stock')}</span>
                ) : (
                    <Plus className="w-4 h-4 text-indigo-500" />
                )}
            </div>
        </button>
    );
});

export default function PosTerminalPage({ onBack, onViewSale, user }) {
    const t = useT();
    const { locale } = useLocale();
    // The server enforces the same floor via PricingPolicy — this just
    // floors the price input at the catalog price for non-managers.
    const canPriceOverride = user?.is_admin === true
        || (user?.permissions || []).includes('sales.price_override');
    const toast = useToast();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, posIdleLockMinutes, exchangeRates, convertToBase, convertFromBase } = useCompanySettings();
    const thermalReceipt = settings?.receipt_settings?.mode === 'thermal';
    const autoPrintReceipt = settings?.receipt_settings?.auto_print !== false;
    const receiptPaperWidth = settings?.receipt_settings?.paper_width || 80;
    const saleDocUrl = (id) => `api/sales/${id}/${thermalReceipt ? 'receipt' : 'pdf'}`;
    // Thermal mode shows the animated printer preview instead of firing the
    // OS print dialog directly.
    const [receiptPreviewId, setReceiptPreviewId] = useState(null);
    const { toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    // ─── Product catalog state ────────────────────────────────────────────
    const [products, setProducts] = useState([]);
    const [categories, setCategories] = useState([]);
    const [loadingProducts, setLoadingProducts] = useState(true);
    const [loadingMoreProducts, setLoadingMoreProducts] = useState(false);
    const [productsPage, setProductsPage] = useState(1);
    const [productsLastPage, setProductsLastPage] = useState(1);
    const [visibleCount, setVisibleCount] = useState(60);
    const [searchQuery, setSearchQuery] = useState('');
    const [searchResults, setSearchResults] = useState([]);
    const [searching, setSearching] = useState(false);
    const [showSearchDropdown, setShowSearchDropdown] = useState(false);
    const [selectedCategory, setSelectedCategory] = useState(null);
    const [cardSize, setCardSize] = useState(() => {
        try {
            const v = localStorage.getItem('pos_terminal_card_size');
            return CARD_SIZES[v] ? v : 'md';
        } catch { return 'md'; }
    });
    const [priceType, setPriceType] = useState('retail');

    // ─── Cart state ───────────────────────────────────────────────────────
    const [cart, setCart] = useState([]);
    const [editingItem, setEditingItem] = useState(null);
    const [customerId, setCustomerId] = useState('');
    const [customerCredit, setCustomerCredit] = useState(null);

    // Held store credit for the selected customer — drives the STORE_CREDIT
    // method button's balance hint.
    useEffect(() => {
        setCustomerCredit(null);
        if (!customerId) return;
        posApi.get(`api/customers/${customerId}/balance`)
            .then((res) => setCustomerCredit(parseFloat(res.data.data?.credit_balance ?? 0)))
            .catch(() => setCustomerCredit(null));
    }, [customerId]);

    // Persist the card-size preference per device.
    useEffect(() => {
        try { localStorage.setItem('pos_terminal_card_size', cardSize); } catch {}
    }, [cardSize]);

    const [invoiceNo, setInvoiceNo] = useState('');
    const [saleDate, setSaleDate] = useState(toDateInputValue(new Date()));
    const [notes, setNotes] = useState('');
    const [paymentMethod, setPaymentMethod] = useState('CASH');
    const [paymentAccountId, setPaymentAccountId] = useState('');
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const [paymentMethodDefaults, setPaymentMethodDefaults] = useState({});
    const [paymentAmount, setPaymentAmount] = useState('');
    const [tenderCurrency, setTenderCurrency] = useState('');
    const [tenderAmount, setTenderAmount] = useState('');
    const [orderTaxRate, setOrderTaxRate] = useState('');
    const [orderTaxRateId, setOrderTaxRateId] = useState('');
    const [taxRates, setTaxRates] = useState([]);
    const [invoiceDiscountType, setInvoiceDiscountType] = useState('NONE');
    const [invoiceDiscountValue, setInvoiceDiscountValue] = useState('');
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [showCheckout, setShowCheckout] = useState(false);
    const [lastSaleId, setLastSaleId] = useState(null);
    const [shortExpiryWarning, setShortExpiryWarning] = useState(null);
    const [pendingAction, setPendingAction] = useState(null);

    // ─── Register state ──────────────────────────────────────────────────
    const [activeRegister, setActiveRegister] = useState(null);
    const [loadingRegister, setLoadingRegister] = useState(true);
    const [showOpenRegister, setShowOpenRegister] = useState(false);
    const [showCloseRegister, setShowCloseRegister] = useState(false);
    const [showMovement, setShowMovement] = useState(false);
    const [showRegisterHistory, setShowRegisterHistory] = useState(false);
    const [openingFloat, setOpeningFloat] = useState('');
    const [openingNotes, setOpeningNotes] = useState('');
    const [closingCashCount, setClosingCashCount] = useState('');
    const [closingNotes, setClosingNotes] = useState('');
    const [movementType, setMovementType] = useState('PAYIN');
    const [movementAmount, setMovementAmount] = useState('');
    const [movementReason, setMovementReason] = useState('');
    const [movementContraId, setMovementContraId] = useState('');
    const [registerAccountId, setRegisterAccountId] = useState('');
    const [allAccounts, setAllAccounts] = useState([]);
    const [registerHistory, setRegisterHistory] = useState([]);
    const [loadingHistory, setLoadingHistory] = useState(false);
    const [branchRequired, setBranchRequired] = useState(false);
    const [branchOptions, setBranchOptions] = useState([]);
    const [openBranchId, setOpenBranchId] = useState('');

    // ─── Offline mode ────────────────────────────────────────────────────
    // `online` follows the api/ping heartbeat, not navigator.onLine — a dead
    // API behind live Wi-Fi still counts as offline here. The outbox badge
    // drives the sync-review modal; catalogAge labels the snapshot.
    const [online, setOnline] = useState(isOnline());
    const [outboxState, setOutboxState] = useState({ pending: 0, failed: 0, synced: 0 });
    const [snapshotAt, setSnapshotAt] = useState(null);
    const [showSyncModal, setShowSyncModal] = useState(false);
    const [syncQueue, setSyncQueue] = useState([]);
    const [offlineCustomers, setOfflineCustomers] = useState([]);
    const [offlineReceipt, setOfflineReceipt] = useState(null); // {html, ref}

    // ─── Terminal lock (entry + idle re-auth) ────────────────────────────
    const [locked, setLocked] = useState(true);
    const [unlockedOnce, setUnlockedOnce] = useState(false);
    const [unlockPassword, setUnlockPassword] = useState('');
    const [unlockError, setUnlockError] = useState('');
    const [unlocking, setUnlocking] = useState(false);
    const idleTimerRef = useRef(null);
    const idleLockMs = (posIdleLockMinutes || DEFAULT_IDLE_LOCK_MINUTES) * 60 * 1000;

    useEffect(() => {
        if (locked) return;
        const reset = () => {
            clearTimeout(idleTimerRef.current);
            idleTimerRef.current = setTimeout(() => setLocked(true), idleLockMs);
        };
        const events = ['mousemove', 'mousedown', 'keydown', 'touchstart', 'scroll'];
        events.forEach((e) => window.addEventListener(e, reset, { passive: true }));
        reset();
        return () => {
            clearTimeout(idleTimerRef.current);
            events.forEach((e) => window.removeEventListener(e, reset));
        };
    }, [locked, idleLockMs]);

    const handleUnlock = async () => {
        if (!unlockPassword || unlocking) return;
        setUnlocking(true);
        setUnlockError('');
        try {
            await posApi.post('api/auth/verify-password', { password: unlockPassword }, { offline: { userId: user?.id } });
            setLocked(false);
            setUnlockedOnce(true);
            setUnlockPassword('');
        } catch (err) {
            setUnlockError(err.response?.data?.message || t('Incorrect password'));
        } finally {
            setUnlocking(false);
        }
    };

    // ─── Working location (sale branch) state ────────────────────────────
    // Options come from api/branches/search — company-level users get the
    // "{Company} (Head Office)" pseudo option (id 0 → branch_id NULL sales).
    const [posBranchOptions, setPosBranchOptions] = useState([]);
    const [currentBranchId, setCurrentBranchId] = useState(null);
    const [hasCompanyAccess, setHasCompanyAccess] = useState(true);
    const [switchingBranch, setSwitchingBranch] = useState(false);

    // The location every offline sale is pinned to — same expression the
    // product grid uses (0 = Head Office for company-level users).
    const offlineLocationId = currentBranchId ?? (hasCompanyAccess ? 0 : null);

    // ─── Offline lifecycle ──────────────────────────────────────────────
    // Heartbeat drives `online`; reconnect triggers catalog refresh + the
    // ordered outbox drain. Scope pins every snapshot row to this
    // company/branch/user so a switch can never leak data.
    useEffect(() => {
        startConnectivity();
        const onConn = (e) => {
            setOnline(e.detail.online);
            if (e.detail.online) {
                refreshCatalog({ branchId: offlineLocationId }).catch(() => {});
                drainOutbox().catch(() => {});
            }
        };
        window.addEventListener('pos:connectivity', onConn);
        return () => window.removeEventListener('pos:connectivity', onConn);
    }, [offlineLocationId]);

    useEffect(() => {
        setScope({
            companyId: user?.current_company_id ?? 'x',
            branchId: offlineLocationId ?? 'all',
            userId: user?.id ?? 0,
        });
        catalogAge().then(setSnapshotAt).catch(() => {});
        searchCustomersLocal('').then(setOfflineCustomers).catch(() => {});
        if (isOnline()) {
            refreshCatalog({ branchId: offlineLocationId })
                .then(() => { catalogAge().then(setSnapshotAt).catch(() => {}); searchCustomersLocal('').then(setOfflineCustomers).catch(() => {}); })
                .catch(() => {});
            drainOutbox().catch(() => {});
        }
    }, [user?.id, user?.current_company_id, offlineLocationId]);

    useEffect(() => {
        const refresh = () => outboxCounts().then(setOutboxState).catch(() => {});
        refresh();
        window.addEventListener(OUTBOX_EVENT, refresh);
        return () => window.removeEventListener(OUTBOX_EVENT, refresh);
    }, []);

    // Offline tenders: cash only — bank/cheque/mobile-money/store-credit all
    // verify against live state. Coerce the selection when the link drops.
    useEffect(() => {
        if (!online && !['CASH', 'CASH_UNLINKED'].includes(paymentMethod)) {
            setPaymentMethod('CASH');
            setPaymentAccountId('');
        }
    }, [online]); // eslint-disable-line react-hooks/exhaustive-deps

    // Payment accounts (register link + checkout) and CoA (movement contra)
    // — only fetched while the Accounting module is installed.
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;

    // ─── Loyalty & Promotions ─────────────────────────────────────────────
    // Enabled only when the module is installed AND its JS engine globbed —
    // a removed module folder leaves lpPrice null and plain pricing returns.
    const loyaltyEnabled = !!(lpPrice && enabledModules?.includes('LoyaltyPromotions'));
    const [loyaltyData, setLoyaltyData] = useState(null); // {program, tiers, promotions, promo_codes}
    const [customerLoyalty, setCustomerLoyalty] = useState(null); // {current_balance, tier, cash_value}
    const [enteredCodes, setEnteredCodes] = useState([]);
    const [codeInput, setCodeInput] = useState('');
    const [codeError, setCodeError] = useState('');
    const [applyingCode, setApplyingCode] = useState(false);
    const [pointsToRedeem, setPointsToRedeem] = useState(0);
    const [showPointsModal, setShowPointsModal] = useState(false);
    const [pointsInput, setPointsInput] = useState('');

    // Active promos, codes, program and tiers — served live online and from
    // the catalog snapshot offline (loyalty/api/pos/sync is a CACHEABLE_GET).
    useEffect(() => {
        if (!loyaltyEnabled) return;
        posApi.get('loyalty/api/pos/sync', { params: { branch_id: offlineLocationId } })
            .then((res) => setLoyaltyData(res.data.data || null))
            .catch(() => setLoyaltyData(null));
    }, [loyaltyEnabled, offlineLocationId]);

    // Selected customer's points/tier — the lookup endpoint serves the
    // snapshot copy while offline.
    useEffect(() => {
        if (!loyaltyEnabled || !customerId) {
            setCustomerLoyalty(null);
            setPointsToRedeem(0);
            return;
        }
        let cancelled = false;
        posApi.get('loyalty/api/pos/lookup-customer', { params: { customer_id: customerId } })
            .then((res) => { if (!cancelled) setCustomerLoyalty(res.data.data?.account || null); })
            .catch(() => { if (!cancelled) setCustomerLoyalty(null); });
        return () => { cancelled = true; };
    }, [loyaltyEnabled, customerId]);

    useEffect(() => {
        if (!accountingEnabled) return;
        posApi.get('accounting/api/payment-accounts')
            .then((res) => setPaymentAccounts(res.data.data || []))
            .catch(() => setPaymentAccounts([]));
        posApi.get('accounting/api/payment-accounts/method-defaults')
            .then((res) => setPaymentMethodDefaults(res.data.data || {}))
            .catch(() => setPaymentMethodDefaults({}));
        posApi.get('accounting/api/accounts')
            .then((res) => setAllAccounts(res.data.data || []))
            .catch(() => setAllAccounts([]));
    }, [accountingEnabled]);

    const fetchActiveRegister = useCallback(() => {
        setLoadingRegister(true);
        return posApi.get('api/pos-registers/active')
            .then((res) => {
                setActiveRegister(res.data.data);
                setLoadingRegister(false);
            })
            .catch(() => {
                setActiveRegister(null);
                setLoadingRegister(false);
            });
    }, []);

    // Configured order-level tax rates (service charge, freight tax, …)
    useEffect(() => {
        posApi.get('api/tax-rates/search')
            .then((res) => setTaxRates(res.data.data || []))
            .catch(() => setTaxRates([]));
    }, []);

    const fetchBranchOptions = () => posApi.get('api/branches/accessible')
        .then((res) => setBranchOptions(res.data.data || []))
        .catch(() => setBranchOptions([]));

    const fetchBranchContext = useCallback(() => {
        posApi.get('api/branches/search')
            .then((res) => {
                setPosBranchOptions(res.data.data || []);
                setHasCompanyAccess(res.data.has_company_access !== false);
                setCurrentBranchId(res.data.current_id ?? null);
            })
            .catch(() => {});
    }, []);

    // Switch the working location (session branch). Stock counts, the active
    // register and held sales are all branch-scoped, so they refresh — and a
    // cart built against the old location's stock must be cleared first.
    const handleBranchSwitch = async (value) => {
        const next = value === '' ? null : parseInt(value, 10);
        const current = currentBranchId === null && hasCompanyAccess ? 0 : currentBranchId;
        if (next === current || (next === 0 && currentBranchId === null)) return;

        if (cart.length > 0 && !confirm(t('Switching branch will clear the current cart. Continue?'))) {
            return;
        }

        setSwitchingBranch(true);
        try {
            // Head Office (0) = clear the session branch → NULL-branch sale.
            if (!next) {
                await posApi.post('api/branch/clear');
            } else {
                await posApi.post(`api/branch/switch/${next}`);
            }
            searchCache.clear();
            setCart([]);
            setSearchQuery('');
            setSearchResults([]);
            // currentBranchId change re-triggers fetchProducts via its effect.
            setCurrentBranchId(next || null);
            fetchHoldsCount();
            fetchActiveRegister();
            toast.success(next ? t('Working location switched') : t('Working at Head Office'));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to switch branch'));
            fetchBranchContext();
        } finally {
            setSwitchingBranch(false);
        }
    };

    const handleOpenRegister = () => guard(async () => {
        if (branchRequired && !openBranchId) {
            toast.error(t('Select a branch before opening a register'));
            return;
        }
        setSaving(true);
        try {
            if (branchRequired && openBranchId) {
                await posApi.post(`api/branch/switch/${openBranchId}`);
                fetchBranchContext();
            }
            await posApi.post('api/pos-registers/open', {
                opening_float: parseFloat(openingFloat) || 0,
                payment_account_id: registerAccountId || null,
                opening_notes: openingNotes || null,
            }, { offline: { branchId: offlineLocationId } });
            toast.success(t('Register opened successfully'));
            setShowOpenRegister(false);
            setOpeningFloat('');
            setOpeningNotes('');
            setBranchRequired(false);
            setOpenBranchId('');
            fetchActiveRegister();
        } catch (err) {
            if (err.response?.data?.branch_required) {
                setBranchRequired(true);
                fetchBranchOptions();
            }
            toast.error(err.response?.data?.message || t('Failed to open register'));
        } finally {
            setSaving(false);
        }
    });

    const handleCloseRegister = () => guard(async () => {
        setSaving(true);
        try {
            await posApi.post(`api/pos-registers/${activeRegister.id}/close`, {
                closing_cash_count: parseFloat(closingCashCount) || 0,
                closing_notes: closingNotes || null,
            }, { offline: { branchId: offlineLocationId } });
            toast.success(t('Register closed successfully'));
            setShowCloseRegister(false);
            setClosingCashCount('');
            setClosingNotes('');
            setActiveRegister(null);
            fetchActiveRegister();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to close register'));
        } finally {
            setSaving(false);
        }
    });

    const handleAddMovement = () => guard(async () => {
        setSaving(true);
        try {
            await posApi.post(`api/pos-registers/${activeRegister.id}/movements`, {
                client_request_id: requestId(),
                type: movementType,
                amount: parseFloat(movementAmount) || 0,
                contra_account_id: movementContraId || null,
                reason: movementReason || null,
            }, { offline: { branchId: offlineLocationId } });
            toast.success(movementType === 'PAYIN' ? t('Cash added to register') : t('Cash removed from register'));
            rotateRequestId();
            setShowMovement(false);
            setMovementAmount('');
            setMovementReason('');
            setMovementType('PAYIN');
            fetchActiveRegister();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to add movement'));
        } finally {
            setSaving(false);
        }
    });

    const fetchRegisterHistory = useCallback(() => {
        setLoadingHistory(true);
        posApi.get('api/pos-registers')
            .then((res) => setRegisterHistory(res.data.data || []))
            .catch(() => toast.error(t('Failed to load register history')))
            .finally(() => setLoadingHistory(false));
    }, [toast]);

    // Register summary for display
    const registerSummary = useMemo(() => {
        if (!activeRegister) return null;
        return {
            expectedCash: parseFloat(activeRegister.expected_cash || activeRegister.opening_float || 0),
            openingFloat: parseFloat(activeRegister.opening_float || 0),
            totalSales: parseFloat(activeRegister.total_sales || 0),
            totalCashSales: parseFloat(activeRegister.total_cash_sales || 0),
            totalPayins: parseFloat(activeRegister.total_payins || 0),
            totalPayouts: parseFloat(activeRegister.total_payouts || 0),
        };
    }, [activeRegister]);

    const closingVariance = useMemo(() => {
        const expected = registerSummary?.expectedCash || 0;
        const counted = parseFloat(closingCashCount) || 0;
        return counted - expected;
    }, [registerSummary, closingCashCount]);

    const searchTimeoutRef = useRef(null);
    const searchAbortRef = useRef(null);
    const searchContainerRef = useRef(null);
    const gridScrollRef = useRef(null);

    // ─── Fetch categories ─────────────────────────────────────────────────
    useEffect(() => {
        posApi.get('api/product-categories/search', { params: { limit: 200 } })
            .then((res) => setCategories(res.data.data || []))
            .catch(() => toast.error(t('Failed to load categories')));
    }, [toast]);

    // ─── Fetch browse products (paginated, category-filtered grid) ────────
    const productQueryParams = useCallback(() => {
        const params = { is_active: true, per_page: 200, pos: 1 };
        if (selectedCategory) params.category_id = selectedCategory;
        // Stock + batches on the grid reflect the working location — a sale
        // decrements that location's stock, so the displayed qty must match.
        const locationId = currentBranchId ?? (hasCompanyAccess ? 0 : null);
        if (locationId !== null) params.branch_id = locationId;
        return params;
    }, [selectedCategory, currentBranchId, hasCompanyAccess]);

    const productGenRef = useRef(0);

    // Silently pull the remaining pages (3 concurrent at a time) so scrolling
    // through the catalogue never waits on a network roundtrip. Capped at
    // page 10 — catalogues beyond that fall back to on-demand fetchMore.
    const prefetchRemainingProducts = useCallback((startPage, lastPage) => {
        const gen = productGenRef.current;
        const params = productQueryParams();
        const cap = Math.min(lastPage, 10);
        const step = async (from) => {
            const pages = [];
            for (let p = from; p < from + 3 && p <= cap; p++) pages.push(p);
            await Promise.all(pages.map((p) =>
                posApi.get('api/products', { params: { ...params, page: p } })
                    .then((res) => {
                        if (gen !== productGenRef.current) return;
                        const rows = res.data.data || [];
                        setProducts((prev) => {
                            const seen = new Set(prev.map((x) => x.id));
                            return [...prev, ...rows.filter((r) => !seen.has(r.id))];
                        });
                        setProductsPage((prev) => Math.max(prev, p));
                    })
                    .catch(() => {})
            ));
            if (gen !== productGenRef.current) return;
            if (from + 3 <= cap) return step(from + 3);
        };
        return step(startPage);
    }, [productQueryParams]);

    const fetchProducts = useCallback(() => {
        productGenRef.current++; // supersede any in-flight "load more" page
        setLoadingProducts(true);
        setVisibleCount(60);
        posApi.get('api/products', { params: { ...productQueryParams(), page: 1 } })
            .then((res) => {
                setProducts(res.data.data || []);
                setProductsPage(1);
                const lastPage = res.data.last_page || 1;
                setProductsLastPage(lastPage);
                if (lastPage > 1) prefetchRemainingProducts(2, lastPage);
            })
            .catch(() => toast.error(t('Failed to load products')))
            .finally(() => setLoadingProducts(false));
    }, [productQueryParams, prefetchRemainingProducts, toast]);

    const loadingMoreRef = useRef(false);
    const fetchMoreProducts = useCallback(() => {
        if (loadingMoreRef.current || productsPage >= productsLastPage) return;
        const nextPage = productsPage + 1;
        const gen = productGenRef.current;
        loadingMoreRef.current = true;
        setLoadingMoreProducts(true);
        posApi.get('api/products', { params: { ...productQueryParams(), page: nextPage } })
            .then((res) => {
                if (gen !== productGenRef.current) return; // superseded by a fresh fetch
                const rows = res.data.data || [];
                setProducts((prev) => {
                    const seen = new Set(prev.map((p) => p.id));
                    return [...prev, ...rows.filter((p) => !seen.has(p.id))];
                });
                setProductsPage(nextPage);
                setProductsLastPage(res.data.last_page || 1);
            })
            .catch(() => toast.error(t('Failed to load more products')))
            .finally(() => {
                loadingMoreRef.current = false;
                setLoadingMoreProducts(false);
            });
    }, [productQueryParams, productsPage, productsLastPage, toast]);

    useEffect(() => {
        fetchProducts();
    }, [fetchProducts]);

    // Reset visible count when category changes
    useEffect(() => {
        setVisibleCount(60);
        if (gridScrollRef.current) gridScrollRef.current.scrollTop = 0;
    }, [selectedCategory]);

    // ─── Fetch invoice number on mount ────────────────────────────────────
    // ─── Mobile view toggle (products | cart) ───────────────────────────
    const [mobileView, setMobileView] = useState('products');

    // ─── Held Sales state & helpers (declared early to avoid TDZ) ─────────
    const [holdsCount, setHoldsCount] = useState(0);
    const [showHoldsModal, setShowHoldsModal] = useState(false);
    const [holds, setHolds] = useState([]);
    const [loadingHolds, setLoadingHolds] = useState(false);

    const fetchHoldsCount = useCallback(() => {
        posApi.get('api/pos-holds/count')
            .then((res) => setHoldsCount(res.data.data.count || 0))
            .catch(() => {});
    }, []);

    const fetchHolds = useCallback(() => {
        setLoadingHolds(true);
        posApi.get('api/pos-holds')
            .then((res) => setHolds(res.data.data || []))
            .catch(() => toast.error(t('Failed to load held sales')))
            .finally(() => setLoadingHolds(false));
    }, [toast]);

    useEffect(() => {
        posApi.get('api/sales/next-invoice-no')
            .then((res) => setInvoiceNo(res.data.data.invoice_no))
            .catch(() => {});
        fetchHoldsCount();
        fetchActiveRegister();
        fetchBranchContext();
    }, [fetchHoldsCount, fetchActiveRegister, fetchBranchContext]);

    // Auto-prompt to open a register when none is active after initial load
    useEffect(() => {
        if (!loadingRegister && !activeRegister) {
            setShowOpenRegister(true);
        }
    }, [loadingRegister, activeRegister]);

    // ─── Product display helpers ──────────────────────────────────────────
    const getProductPrice = useCallback((product) => {
        if (priceType === 'wholesale') {
            return product.wholesale_price || product.selling_price || 0;
        }
        return product.selling_price || 0;
    }, [priceType]);

    const getProductStock = useCallback((product) => {
        if (!product.track_stock) return null;
        if (product.available_qty !== undefined) return parseFloat(product.available_qty) || 0;
        const stock = product.master_product_stock;
        if (stock) return parseFloat(stock.quantity) || 0;
        return 0;
    }, []);

    // ─── Cart operations ──────────────────────────────────────────────────
    const addToCart = useCallback((product) => {
        const stock = getProductStock(product);
        if (product.track_stock && stock !== null && stock <= 0) {
            toast.error(t('{name} is out of stock', { name: product.name }));
            return;
        }
        const price = getProductPrice(product);
        setCart((prev) => {
            const existing = prev.find((r) => r.product_id === product.id);
            if (existing) {
                return prev.map((r) =>
                    r.product_id === product.id
                        ? { ...r, quantity: String((parseFloat(r.quantity) || 0) + 1) }
                        : r
                );
            }
            return [...prev, {
                product_id: product.id,
                product_name: product.name,
                product_sku: product.sku || '',
                category_id: product.category_id ?? null,
                cost_price: product.cost_price ?? null,
                available_qty: stock ?? 0,
                track_stock: !!product.track_stock,
                lot_batch_tracking: !!product.lot_batch_tracking,
                batches: product.batches || [],
                batch_id: '',
                batch_label: '',
                quantity: '1',
                unit_price: String(price),
                catalog_price: String(price),
                discount_type: 'NONE',
                discount_value: '',
                tax_rate: String(product.tax_rate ?? 0),
                tax_rate_id: product.tax_rate_id ?? null,
                tax_type: product.tax_type || 'exclusive',
                notes: '',
            }];
        });
    }, [getProductPrice, getProductStock, toast]);

    // ─── Search products via shared sales search endpoint ─────────────────
    // Uses cache + AbortController for fast, non-laggy search.
    const handleSearch = useCallback((query) => {
        setSearchQuery(query);
        if (searchTimeoutRef.current) clearTimeout(searchTimeoutRef.current);
        if (searchAbortRef.current) searchAbortRef.current.abort();

        if (!query) {
            setSearchResults([]);
            setShowSearchDropdown(false);
            return;
        }

        searchTimeoutRef.current = setTimeout(async () => {
            setSearching(true);
            setShowSearchDropdown(true);

            const controller = new AbortController();
            searchAbortRef.current = controller;

            try {
                const data = await fetchSearchProducts(query);
                // Ignore if a newer search was started
                if (controller.signal.aborted) return;

                // Auto-add to cart when exactly one product matches AND in stock
                if (data.length === 1) {
                    const product = data[0];
                    const stock = getProductStock(product);
                    const outOfStock = product.out_of_stock || (product.track_stock && stock !== null && stock <= 0);
                    if (!outOfStock) {
                        addToCart(product);
                        setSearchQuery('');
                        setSearchResults([]);
                        setShowSearchDropdown(false);
                        return;
                    }
                }
                setSearchResults(data);
            } catch {
                if (!controller.signal.aborted) setSearchResults([]);
            } finally {
                if (!controller.signal.aborted) setSearching(false);
            }
        }, 300);
    }, [addToCart, getProductStock]);

    // ─── Barcode scanning ───────────────────────────────────────────────
    // USB wedge scanners type the code then send Enter — skip the debounce
    // and add instantly on an exact barcode/SKU hit or a single result.
    const [scannerOpen, setScannerOpen] = useState(false);
    const scannerInstanceRef = useRef(null);

    const handleScanSubmit = useCallback(async (raw) => {
        const code = String(raw ?? searchQuery).trim();
        if (!code) return;
        if (searchTimeoutRef.current) clearTimeout(searchTimeoutRef.current);
        if (searchAbortRef.current) searchAbortRef.current.abort();
        try {
            const data = await fetchSearchProducts(code);
            // SKU is unique; a barcode can repeat on legacy rows — when
            // several products share the scanned code, never guess which
            // one to ring up: fall through to the results dropdown.
            const skuMatch = data.find((p) => p.sku === code);
            const barcodeMatches = data.filter((p) => p.barcode === code);
            const match = skuMatch
                || (barcodeMatches.length === 1 ? barcodeMatches[0] : null)
                || (barcodeMatches.length === 0 && data.length === 1 ? data[0] : null);
            if (match) {
                const stock = getProductStock(match);
                const outOfStock = match.out_of_stock || (match.track_stock && stock !== null && stock <= 0);
                if (!outOfStock) {
                    addToCart(match);
                    setSearchQuery('');
                    setSearchResults([]);
                    setShowSearchDropdown(false);
                } else {
                    toast.error(t('{name} is out of stock', { name: match.name }));
                }
                return;
            }
            setSearchResults(data);
            setShowSearchDropdown(true);
        } catch { /* keep current results on failure */ }
    }, [searchQuery, addToCart, getProductStock, toast]);

    // Camera scanner — html5-qrcode is already a dependency (HRM check-ins).
    useEffect(() => {
        if (!scannerOpen) return;
        let cancelled = false;

        (async () => {
            try {
                const { Html5Qrcode, Html5QrcodeSupportedFormats } = await import('html5-qrcode');
                if (cancelled) return;
                const qr = new Html5Qrcode('pos-camera-scanner', {
                    formatsToSupport: [
                        Html5QrcodeSupportedFormats.EAN_13, Html5QrcodeSupportedFormats.EAN_8,
                        Html5QrcodeSupportedFormats.UPC_A, Html5QrcodeSupportedFormats.UPC_E,
                        Html5QrcodeSupportedFormats.CODE_128, Html5QrcodeSupportedFormats.CODE_39,
                        Html5QrcodeSupportedFormats.QR_CODE,
                    ],
                    verbose: false,
                });
                scannerInstanceRef.current = qr;
                await qr.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 260, height: 160 } },
                    (decoded) => {
                        setScannerOpen(false);
                        handleScanSubmit(decoded);
                    },
                    () => {}
                );
            } catch {
                if (!cancelled) {
                    toast.error(t('Could not start the camera scanner'));
                    setScannerOpen(false);
                }
            }
        })();

        return () => {
            cancelled = true;
            scannerInstanceRef.current?.stop().catch(() => {});
            scannerInstanceRef.current = null;
        };
    }, [scannerOpen, handleScanSubmit, toast]);

    // Close dropdown on outside click
    useEffect(() => {
        const handleClickOutside = (e) => {
            if (searchContainerRef.current && !searchContainerRef.current.contains(e.target)) {
                setShowSearchDropdown(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    // Cleanup on unmount
    useEffect(() => {
        return () => {
            if (searchTimeoutRef.current) clearTimeout(searchTimeoutRef.current);
            if (searchAbortRef.current) searchAbortRef.current.abort();
        };
    }, []);

    const clearCart = useCallback(() => {
        setCart([]);
        setCustomerId('');
        setNotes('');
        setPaymentAmount('');
        setPaymentAccountId('');
        setOrderTaxRate('');
        setOrderTaxRateId('');
        setInvoiceDiscountType('NONE');
        setInvoiceDiscountValue('');
        setEnteredCodes([]);
        setCodeInput('');
        setCodeError('');
        setPointsToRedeem(0);
        setCustomerLoyalty(null);
        posApi.get('api/sales/next-invoice-no')
            .then((res) => setInvoiceNo(res.data.data.invoice_no))
            .catch(() => {});
    }, []);

    // ─── Promo codes & points redemption ──────────────────────────────────
    const applyPromoCode = async () => {
        const code = codeInput.trim().toUpperCase();
        if (!code) return;
        setApplyingCode(true);
        setCodeError('');
        try {
            const res = await posApi.post('loyalty/api/pos/validate-code', {
                code,
                customer_id: customerId ? parseInt(customerId, 10) : null,
            });
            if (res.data.data?.valid) {
                setEnteredCodes((prev) => (prev.includes(code) ? prev : [...prev, code]));
                setCodeInput('');
            } else {
                setCodeError(res.data.data?.message || t('Invalid promotion code.'));
            }
        } catch (err) {
            setCodeError(err.response?.data?.message || t('Invalid promotion code.'));
        } finally {
            setApplyingCode(false);
        }
    };

    const removePromoCode = (code) => {
        setEnteredCodes((prev) => prev.filter((c) => c !== code));
    };

    // Points the customer may redeem on this order — balance, program caps,
    // and the offline ceiling all bound the slider.
    const maxRedeemablePoints = useMemo(() => {
        const program = loyaltyData?.program;
        if (!program?.is_active || !customerLoyalty) return 0;
        let cap = parseInt(customerLoyalty.current_balance, 10) || 0;
        if (program.max_points_per_order != null) {
            cap = Math.min(cap, parseInt(program.max_points_per_order, 10) || 0);
        }
        if (!online && program.offline_max_points != null) {
            cap = Math.min(cap, parseInt(program.offline_max_points, 10) || 0);
        }
        return Math.max(0, cap);
    }, [loyaltyData, customerLoyalty, online]);

    // Line-level promo badges — a ref because cartColumns is memoized before
    // `totals` is computed; the render callbacks read the freshest map.
    const linePromosRef = useRef({});

    // ─── Cart columns for shared CartTable ────────────────────────────────
    const cartColumns = useMemo(() => [
        {
            key: 'product',
            label: t('Product'),
            className: 'text-left',
            cellClassName: 'text-left',
            render: (row) => {
                const qty = parseFloat(row.quantity) || 0;
                const overStock = row.track_stock && qty > (parseFloat(row.available_qty) || 0);
                return (
                    <div className="flex flex-col">
                        <button
                            type="button"
                            onClick={() => setEditingItem(row)}
                            className="font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-800 dark:hover:text-indigo-300 hover:underline text-left"
                            title={t('Click to edit price, discount, and notes')}
                        >
                            {row.product_name || '—'}
                        </button>
                        {row.product_sku && (
                            <span className="text-xs text-slate-400">SKU: {row.product_sku}</span>
                        )}
                        {row.notes && (
                            <span className="text-[10px] text-amber-600 dark:text-amber-400 mt-0.5 italic" title={row.notes}>
                                {row.notes.length > 30 ? row.notes.slice(0, 30) + '…' : row.notes}
                            </span>
                        )}
                        {(linePromosRef.current?.[row.product_id] || []).map((p, i) => (
                            <span key={i} className="inline-flex items-center gap-0.5 text-[10px] text-emerald-600 dark:text-emerald-400 mt-0.5">
                                <Tag className="w-2.5 h-2.5" /> {p.name} −{formatCurrency(p.amount, currencyCode)}
                            </span>
                        ))}
                        {overStock && (
                            <span className="text-[10px] text-red-500 mt-0.5">Max: {row.available_qty}</span>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'quantity',
            label: t('Qty'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '120px',
            render: (row, updateRow, idx, inputCls) => {
                const qty = parseFloat(row.quantity) || 0;
                const overStock = row.track_stock && qty > (parseFloat(row.available_qty) || 0);
                return (
                    <div className="flex items-center justify-center gap-0.5">
                        <button
                            type="button"
                            onClick={() => updateRow('quantity', String(Math.max(0, qty - 1)))}
                            className="w-6 h-6 flex items-center justify-center rounded text-slate-500 hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                        >
                            <Minus className="w-3 h-3" />
                        </button>
                        <input
                            type="number"
                            step="1"
                            min="0"
                            value={row.quantity}
                            onKeyDown={blockNonIntegerKeys}
                            onChange={(e) => updateRow('quantity', sanitizeInteger(e.target.value))}
                            className={`w-14 px-1 py-1 text-xs text-center border rounded bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-1 focus:ring-indigo-500 ${overStock ? 'border-red-400 dark:border-red-500' : 'border-slate-200 dark:border-slate-700'}`}
                            placeholder="0"
                        />
                        <button
                            type="button"
                            onClick={() => updateRow('quantity', String(qty + 1))}
                            className="w-6 h-6 flex items-center justify-center rounded text-slate-500 hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                        >
                            <Plus className="w-3 h-3" />
                        </button>
                    </div>
                );
            },
        },
        {
            key: 'unit_price',
            label: t('Price'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '110px',
            render: (row) => (
                <span className="text-xs font-medium text-slate-700 dark:text-slate-200 whitespace-nowrap">
                    {formatCurrency(parseFloat(row.unit_price) || 0, currencyCode)}
                </span>
            ),
        },
        {
            key: 'line_total',
            label: t('Subtotal'),
            className: 'text-right',
            cellClassName: 'text-right',
            width: '110px',
            render: (row) => {
                const c = calcLine(row);
                return <span className="font-bold text-slate-700 dark:text-slate-200 whitespace-nowrap">{formatCurrency(c.lineTotal, currencyCode)}</span>;
            },
        },
    ], [formatCurrency, currencyCode]);

    // ─── Loyalty pricing engine (mirrors server PricingEngine.php) ────────
    // Runs the identical 4-phase engine the sale endpoint runs — what the
    // cashier sees is what the server will commit, online AND offline.
    const currencyPrecision = parseInt(settings?.defaultCurrencyPrecision, 10) || 2;
    const pricing = useMemo(() => {
        if (!loyaltyEnabled || !lpPrice) return null;
        const program = loyaltyData?.program || {};
        // Offline redemption is capped by the program's offline ceiling —
        // the snapshot can't see points spent on other tills.
        let redeem = Math.max(0, parseInt(pointsToRedeem, 10) || 0);
        if (!online && program.offline_max_points != null) {
            redeem = Math.min(redeem, parseInt(program.offline_max_points, 10) || 0);
        }
        try {
            return lpPrice({
                cart: cart.filter((r) => r.product_id).map((r, i) => ({
                    id: i + 1,
                    product_id: parseInt(r.product_id, 10) || 0,
                    category_id: r.category_id != null ? parseInt(r.category_id, 10) : null,
                    sku: r.product_sku || '',
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    cost_price: r.cost_price != null ? parseFloat(r.cost_price) : null,
                    tax_rate: parseFloat(r.tax_rate) || 0,
                    tax_type: r.tax_type || 'exclusive',
                    manual_discount_type: r.discount_type || 'NONE',
                    manual_discount_value: parseFloat(r.discount_value) || 0,
                })),
                customer: customerLoyalty ? {
                    id: parseInt(customerId, 10) || null,
                    tier_id: customerLoyalty.tier?.id ?? customerLoyalty.tier_id ?? null,
                    tier_multiplier: parseFloat(customerLoyalty.tier?.earn_multiplier ?? customerLoyalty.tier_multiplier ?? 1) || 1,
                    current_balance: parseInt(customerLoyalty.current_balance, 10) || 0,
                } : null,
                activePromotions: loyaltyData?.promotions || [],
                enteredCodes,
                pointsToRedeem: redeem,
                loyaltyProgram: program,
                precision: currencyPrecision,
                branchId: currentBranchId ?? null,
                channel: 'pos',
            });
        } catch {
            return null; // engine failure must never freeze checkout
        }
    }, [loyaltyEnabled, loyaltyData, cart, customerLoyalty, customerId, enteredCodes, pointsToRedeem, online, currencyPrecision, currentBranchId]);

    // ─── Totals ───────────────────────────────────────────────────────────
    const totals = useMemo(() => {
        let grossSubtotal = 0;
        let discountTotal = 0;
        let taxTotal = 0;
        let lineGrandTotal = 0;

        if (pricing) {
            // Engine output — line totals already net every discount
            // (manual, promos, order-level, loyalty) back into each line.
            grossSubtotal = pricing.totals.gross_subtotal;
            discountTotal = pricing.totals.manual_discount_total;
            taxTotal = pricing.totals.tax_total;
            lineGrandTotal = pricing.totals.grand_total;
        } else {
            cart.forEach((row) => {
                if (!row.product_id) return;
                const c = calcLine(row);
                grossSubtotal += c.grossBase;
                discountTotal += c.discountAmount;
                taxTotal += c.taxAmount;
                lineGrandTotal += c.lineTotal;
            });
        }

        // Invoice-level discount (applied after line items, before order tax)
        const invDiscValue = parseFloat(invoiceDiscountValue) || 0;
        let invoiceDiscountAmount = 0;
        if (invoiceDiscountType === 'PERCENTAGE') {
            invoiceDiscountAmount = Math.min(lineGrandTotal, lineGrandTotal * (invDiscValue / 100));
        } else if (invoiceDiscountType === 'FIXED') {
            invoiceDiscountAmount = Math.min(lineGrandTotal, invDiscValue);
        }
        const afterInvoiceDiscount = lineGrandTotal - invoiceDiscountAmount;

        const oTaxRate = parseFloat(orderTaxRate) || 0;
        const orderTaxAmount = afterInvoiceDiscount * (oTaxRate / 100);
        const grandTotal = afterInvoiceDiscount + orderTaxAmount;

        return {
            grossSubtotal, discountTotal, taxTotal, lineGrandTotal,
            invoiceDiscountAmount, orderTaxAmount, grandTotal,
            promoTotal: pricing?.totals.promo_discount_total ?? 0,
            loyaltyDiscountTotal: pricing?.loyalty.redemption_discount ?? 0,
            pointsRedeemed: pricing?.loyalty.points_redeemed ?? 0,
            pointsEarned: pricing?.loyalty.points_to_earn ?? 0,
            appliedPromotions: pricing?.applied_promotions ?? [],
            linePromos: pricing
                ? Object.fromEntries(pricing.lines.map((l) => [l.product_id, l.applied_promotions || []]))
                : {},
            itemCount: cart.length,
            totalQty: cart.reduce((s, r) => s + (parseFloat(r.quantity) || 0), 0),
        };
    }, [cart, orderTaxRate, invoiceDiscountType, invoiceDiscountValue, pricing]);
    linePromosRef.current = totals.linePromos;

    const paidAmount = parseFloat(paymentAmount) || 0;
    const secondaryCurrencies = useMemo(() => Object.keys(exchangeRates || {}).filter((code) => code !== currencyCode), [exchangeRates, currencyCode]);
    const isCashMethod = paymentMethod === 'CASH' || paymentMethod === 'CASH_UNLINKED';
    const changeDue = isCashMethod ? Math.max(0, paidAmount - totals.grandTotal) : 0;
    const overpaymentNotAllowed = !isCashMethod && paidAmount > totals.grandTotal + 0.0001;

    // ─── Stock validation ─────────────────────────────────────────────────
    const hasStockErrors = useMemo(() => {
        return cart.some((row) => {
            if (!row.track_stock) return false;
            const qty = parseFloat(row.quantity) || 0;
            return qty > row.available_qty;
        });
    }, [cart]);

    // ─── Checkout ─────────────────────────────────────────────────────────
    // Batches FEFO will draw that expire within SHORT_EXPIRY_DAYS — the
    // expired-batch check this replaced could never fire now that
    // search-products only ships sellable (unexpired) batches.
    const getShortExpiryItems = useCallback(() => shortExpiryItems(cart), [cart]);

    // Cash payments default to the open register's drawer; other methods
    // fall back to their tender.* company mapping. Both stay overridable.
    const defaultAccountFor = useCallback((method) => {
        if (method === 'CASH') {
            return activeRegister?.payment_account_id ?? paymentMethodDefaults.CASH ?? '';
        }
        return paymentMethodDefaults[method] ?? '';
    }, [activeRegister, paymentMethodDefaults]);

    // Re-apply the method's default when the register or mappings arrive
    // after mount — but never overwrite an explicit user choice.
    useEffect(() => {
        if (paymentMethod && !paymentAccountId) {
            const def = defaultAccountFor(paymentMethod);
            if (def) setPaymentAccountId(def);
        }
    }, [paymentMethod, paymentAccountId, defaultAccountFor]);

    const openCheckout = () => {
        setTenderCurrency(currencyCode);
        setTenderAmount(toFixed(totals.grandTotal));
        setPaymentAmount(toFixed(totals.grandTotal));
        // Reset tender to base — a foreign-currency pick must not leak
        // into the next sale's checkout.
        setTenderCurrency(currencyCode);
        setTenderAmount(toFixed(totals.grandTotal));
        if (accountingEnabled) {
            posApi.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data.data || []))
                .catch(() => setPaymentAccounts([]));
            posApi.get('accounting/api/payment-accounts/method-defaults')
                .then((res) => setPaymentMethodDefaults(res.data.data || {}))
                .catch(() => setPaymentMethodDefaults({}));
        }
        setPaymentAccountId((prev) => prev || defaultAccountFor(paymentMethod));
        setShowCheckout(true);
    };

    const handleCheckoutClick = () => {
        const expiring = getShortExpiryItems();
        if (expiring.length > 0) {
            setPendingAction(() => openCheckout);
            setShortExpiryWarning(expiring);
            return;
        }
        openCheckout();
    };

    const handleSaveAsDueClick = () => {
        const expiring = getShortExpiryItems();
        if (expiring.length > 0) {
            setPendingAction(() => () => handleSaveAsDue());
            setShortExpiryWarning(expiring);
            return;
        }
        handleSaveAsDue();
    };

    const handleCheckout = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        if (!hasCompanyAccess && !currentBranchId) {
            toast.error(t('Select a branch before completing the sale'));
            return;
        }
        if (hasStockErrors) {
            toast.error(t('Some items have insufficient stock'));
            return;
        }
        for (const row of cart) {
            const qty = parseFloat(row.quantity) || 0;
            if (qty <= 0) {
                toast.error(t('Quantity must be greater than 0 for {name}', { name: row.product_name }));
                return;
            }
        }

        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: null,
                sale_date: saleDate,
                price_type: priceType,
                status: 'COMPLETED',
                notes: notes || null,
                items: cart.map((r) => ({
                    product_id: parseInt(r.product_id),
                    batch_id: r.batch_id ? parseInt(r.batch_id) : null,
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate_id: r.tax_rate_id ?? null,
                    notes: r.notes || null,
                })),
                invoice_discount_type: invoiceDiscountType,
                invoice_discount_value: parseFloat(invoiceDiscountValue) || 0,
                order_tax_rate_id: orderTaxRateId || null,
                promo_codes: enteredCodes,
                points_to_redeem: totals.pointsRedeemed || 0,
                device_id: await deviceId(),
                shipping_address: null,
                shipping_charges: 0,
                shipping_status: 'PENDING',
                delivered_to: null,
                delivery_person: null,
                shipping_document: null,
                payment: {
                    enabled: true,
                    method: paymentMethod,
                    payment_account_id: paymentAccountId || null,
                    reference_no: null,
                    amount: paidAmount || totals.grandTotal,
                    tendered_amount: paidAmount || totals.grandTotal,
                    currency_code: (tenderCurrency && tenderCurrency !== currencyCode) ? tenderCurrency : null,
                    foreign_amount: (tenderCurrency && tenderCurrency !== currencyCode) ? (parseFloat(tenderAmount) || null) : null,
                    date: saleDate,
                    notes: null,
                },
            };
            const offlineDisplay = saleDisplaySnapshot({
                cart, totals: {
                    subtotal: totals.grossSubtotal, tax: totals.taxTotal,
                    discount: totals.discountTotal + totals.invoiceDiscountAmount + totals.promoTotal,
                    points: totals.loyaltyDiscountTotal, grand: totals.grandTotal,
                },
                appliedPromos: totals.appliedPromotions,
                loyalty: {
                    points_redeemed: totals.pointsRedeemed,
                    points_earned: totals.pointsEarned,
                    new_balance: customerLoyalty
                        ? (parseInt(customerLoyalty.current_balance, 10) || 0) - totals.pointsRedeemed + totals.pointsEarned
                        : null,
                },
                payment: payload.payment,
                customer: { name: offlineCustomers.find((c) => c.id === Number(customerId))?.name || 'Walk-in Customer' },
                register: activeRegister,
            });
            // What this device itself priced — the sync endpoint diffs it
            // against the committed sale to flag offline discrepancies.
            const clientSnapshot = pricing ? {
                grand_total: totals.grandTotal,
                customer_id: customerId ? parseInt(customerId, 10) : null,
                points_redeemed: totals.pointsRedeemed,
                points_earned: totals.pointsEarned,
                points_delta: -totals.pointsRedeemed,
                codes: enteredCodes,
                applied_promotions: totals.appliedPromotions.map((p) => ({
                    promotion_id: p.promotion_id,
                    version: (loyaltyData?.promotions || [])
                        .find((x) => Number(x.id) === Number(p.promotion_id))?.version ?? null,
                })),
            } : null;
            const res = await posApi.post('api/sales', payload, {
                offline: {
                    registerId: activeRegister?.id ?? null,
                    branchId: offlineLocationId,
                    display: offlineDisplay,
                    snapshot: clientSnapshot,
                    changeGiven: Math.max(0, (paidAmount || totals.grandTotal) - totals.grandTotal),
                },
            });
            const savedSaleId = res.data.data.id;
            const wasOffline = !!res.data.data.offline;
            setLastSaleId(savedSaleId);
            const changeGiven = (res.data.data?.payments || [])
                .reduce((sum, p) => sum + (parseFloat(p.change_given) || 0), 0);
            toast.success(wasOffline
                ? t('Sale {invoice} recorded offline — will sync when reconnected', { invoice: res.data.data.invoice_no })
                : (changeGiven > 0
                    ? t('Sale completed — change due: {change}', { change: formatCurrency(changeGiven, currencyCode) })
                    : t('Sale completed and invoice generated')));
            fetchActiveRegister();

            // Print receipt (thermal mode prints the roll receipt; the
            // auto_print setting can disable automatic printing entirely).
            // Offline sales have no server receipt yet — print the local
            // provisional copy; reprint the real one after sync.
            if (autoPrintReceipt) {
                if (wasOffline) {
                    const html = offlineReceiptHtml(offlineDisplay, {
                        companyName: settings?.name, currencySymbol: currencyCode,
                        paperWidth: receiptPaperWidth, cashier: user?.name,
                        occurredAt: new Date().toISOString(),
                    });
                    setOfflineReceipt({ html, ref: res.data.data.invoice_no });
                } else if (thermalReceipt) {
                    setReceiptPreviewId(savedSaleId);
                } else {
                    printUrl(saleDocUrl(savedSaleId), t('Receipt'));
                }
            }

            rotateRequestId();
            setShowCheckout(false);
            clearCart();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to complete sale'));
        } finally {
            setSaving(false);
        }
    });

    // ─── Save as Draft (no stock deduction, no payment) ──────────────────
    const handleSaveAsDraft = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        if (!hasCompanyAccess && !currentBranchId) {
            toast.error(t('Select a branch before saving the sale'));
            return;
        }
        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: null,
                sale_date: saleDate,
                price_type: priceType,
                status: 'DRAFT',
                notes: notes || null,
                items: cart.map((r) => ({
                    product_id: parseInt(r.product_id),
                    batch_id: r.batch_id ? parseInt(r.batch_id) : null,
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate_id: r.tax_rate_id ?? null,
                    notes: r.notes || null,
                })),
                invoice_discount_type: invoiceDiscountType,
                invoice_discount_value: parseFloat(invoiceDiscountValue) || 0,
                order_tax_rate_id: orderTaxRateId || null,
                shipping_address: null,
                shipping_charges: 0,
                shipping_status: 'PENDING',
                delivered_to: null,
                delivery_person: null,
                shipping_document: null,
                payment: { enabled: false },
            };
            await posApi.post('api/sales', payload, {
                offline: {
                    registerId: activeRegister?.id ?? null,
                    branchId: offlineLocationId,
                },
            });
            toast.success(isOnline()
                ? t('Sale saved as draft. No stock was deducted.')
                : 'Draft saved offline — will sync when reconnected.');
            rotateRequestId();
            clearCart();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save draft'));
        } finally {
            setSaving(false);
        }
    });

    // ─── Hold Sale (save cart snapshot to pos_holds table) ────────────────
    const handleHoldSale = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                customer_name: customerId ? null : 'Walk-in Customer',
                sale_date: saleDate,
                price_type: priceType,
                grand_total: totals.grandTotal,
                item_count: cart.length,
                notes: notes || null,
                cart_payload: {
                    items: cart.map((r) => ({
                        product_id: r.product_id,
                        product_name: r.product_name,
                        product_sku: r.product_sku,
                        category_id: r.category_id ?? null,
                        cost_price: r.cost_price ?? null,
                        batch_id: r.batch_id || null,
                        batch_label: r.batch_label || null,
                        quantity: r.quantity,
                        unit_price: r.unit_price,
                        discount_type: r.discount_type,
                        discount_value: r.discount_value,
                        tax_rate: r.tax_rate,
                        tax_rate_id: r.tax_rate_id ?? null,
                        tax_type: r.tax_type || 'exclusive',
                        track_stock: r.track_stock,
                        available_qty: r.available_qty,
                        notes: r.notes || '',
                    })),
                    customer_id: customerId || null,
                    sale_date: saleDate,
                    price_type: priceType,
                    notes: notes || '',
                    order_tax_rate: orderTaxRate || '',
                    order_tax_rate_id: orderTaxRateId || null,
                    invoice_discount_type: invoiceDiscountType,
                    invoice_discount_value: invoiceDiscountValue || '',
                },
            };
            await posApi.post('api/pos-holds', payload, { offline: { branchId: offlineLocationId } });
            toast.success(t('Sale held successfully. Resume it later from the Held Sales list.'));
            rotateRequestId();
            clearCart();
            fetchHoldsCount();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to hold sale'));
        } finally {
            setSaving(false);
        }
    });

    const handleResumeHold = async (holdId) => {
        try {
            const res = await posApi.get(`api/pos-holds/${holdId}`);
            const hold = res.data.data;
            if (!hold || !hold.cart_payload) {
                toast.error(t('Could not load held sale data'));
                return;
            }
            const payload = hold.cart_payload;
            // Restore cart items
            const restoredCart = (payload.items || []).map((item) => ({
                product_id: item.product_id,
                product_name: item.product_name,
                product_sku: item.product_sku,
                category_id: item.category_id ?? null,
                cost_price: item.cost_price ?? null,
                batch_id: item.batch_id || null,
                batch_label: item.batch_label || null,
                quantity: String(item.quantity),
                unit_price: String(item.unit_price),
                discount_type: item.discount_type || 'NONE',
                discount_value: String(item.discount_value || 0),
                tax_rate: String(item.tax_rate || 0),
                tax_rate_id: item.tax_rate_id ?? null,
                tax_type: item.tax_type || 'exclusive',
                track_stock: item.track_stock ?? true,
                available_qty: item.available_qty ?? 0,
                notes: item.notes || '',
            }));
            setCart(restoredCart);
            setCustomerId(payload.customer_id ? String(payload.customer_id) : '');
            setSaleDate(payload.sale_date || toDateInputValue(new Date()));
            setPriceType(payload.price_type || 'retail');
            setNotes(payload.notes || '');
            setOrderTaxRate(payload.order_tax_rate || '');
            setOrderTaxRateId(payload.order_tax_rate_id ? String(payload.order_tax_rate_id) : '');
            setInvoiceDiscountType(payload.invoice_discount_type || 'NONE');
            setInvoiceDiscountValue(payload.invoice_discount_value || '');
            // Delete the hold after resuming — best effort: a hold parked by
            // another cashier can only be deleted by its owner or a manager,
            // so a 403 here just leaves it parked for its owner.
            try {
                await posApi.delete(`api/pos-holds/${holdId}`);
            } catch { /* resume still succeeded */ }
            setShowHoldsModal(false);
            fetchHoldsCount();
            toast.success(t('Held sale resumed. Review and complete the transaction.'));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to resume held sale'));
        }
    };

    const handleDeleteHold = async (holdId) => {
        if (!confirm(t('Delete this held sale? This cannot be undone.'))) return;
        try {
            await posApi.delete(`api/pos-holds/${holdId}`);
            setHolds((prev) => prev.filter((h) => h.id !== holdId));
            fetchHoldsCount();
            toast.success(t('Held sale deleted'));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete held sale'));
        }
    };

    // ─── Save as Due (completed sale, stock deducted, no payment) ─────────
    const handleSaveAsDue = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        if (!hasCompanyAccess && !currentBranchId) {
            toast.error(t('Select a branch before completing the sale'));
            return;
        }
        if (hasStockErrors) {
            toast.error(t('Some items have insufficient stock'));
            return;
        }
        for (const row of cart) {
            const qty = parseFloat(row.quantity) || 0;
            if (qty <= 0) {
                toast.error(t('Quantity must be greater than 0 for {name}', { name: row.product_name }));
                return;
            }
        }

        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: null,
                sale_date: saleDate,
                price_type: priceType,
                status: 'COMPLETED',
                notes: notes || null,
                items: cart.map((r) => ({
                    product_id: parseInt(r.product_id),
                    batch_id: r.batch_id ? parseInt(r.batch_id) : null,
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate_id: r.tax_rate_id ?? null,
                    notes: r.notes || null,
                })),
                invoice_discount_type: invoiceDiscountType,
                invoice_discount_value: parseFloat(invoiceDiscountValue) || 0,
                order_tax_rate_id: orderTaxRateId || null,
                promo_codes: enteredCodes,
                points_to_redeem: totals.pointsRedeemed || 0,
                device_id: await deviceId(),
                shipping_address: null,
                shipping_charges: 0,
                shipping_status: 'PENDING',
                delivered_to: null,
                delivery_person: null,
                shipping_document: null,
                payment: { enabled: false },
            };
            const offlineDisplay = saleDisplaySnapshot({
                cart, totals: {
                    subtotal: totals.grossSubtotal, tax: totals.taxTotal,
                    discount: totals.discountTotal + totals.invoiceDiscountAmount + totals.promoTotal,
                    points: totals.loyaltyDiscountTotal, grand: totals.grandTotal,
                },
                appliedPromos: totals.appliedPromotions,
                loyalty: {
                    points_redeemed: totals.pointsRedeemed,
                    points_earned: totals.pointsEarned,
                    new_balance: customerLoyalty
                        ? (parseInt(customerLoyalty.current_balance, 10) || 0) - totals.pointsRedeemed + totals.pointsEarned
                        : null,
                },
                payment: null,
                customer: { name: offlineCustomers.find((c) => c.id === Number(customerId))?.name || 'Walk-in Customer' },
                register: activeRegister,
            });
            const clientSnapshot = pricing ? {
                grand_total: totals.grandTotal,
                customer_id: customerId ? parseInt(customerId, 10) : null,
                points_redeemed: totals.pointsRedeemed,
                points_earned: totals.pointsEarned,
                points_delta: -totals.pointsRedeemed,
                codes: enteredCodes,
                applied_promotions: totals.appliedPromotions.map((p) => ({
                    promotion_id: p.promotion_id,
                    version: (loyaltyData?.promotions || [])
                        .find((x) => Number(x.id) === Number(p.promotion_id))?.version ?? null,
                })),
            } : null;
            const res = await posApi.post('api/sales', payload, {
                offline: {
                    registerId: activeRegister?.id ?? null,
                    branchId: offlineLocationId,
                    display: offlineDisplay,
                    snapshot: clientSnapshot,
                },
            });
            const savedSaleId = res.data.data.id;
            const wasOffline = !!res.data.data.offline;
            toast.success(wasOffline
                ? t('Due sale {invoice} recorded offline — will sync when reconnected', { invoice: res.data.data.invoice_no })
                : t('Sale saved as due. Stock deducted, no payment collected.'));
            rotateRequestId();
            fetchActiveRegister();
            if (autoPrintReceipt) {
                if (wasOffline) {
                    const html = offlineReceiptHtml(offlineDisplay, {
                        companyName: settings?.name, currencySymbol: currencyCode,
                        paperWidth: receiptPaperWidth, cashier: user?.name,
                        occurredAt: new Date().toISOString(),
                    });
                    setOfflineReceipt({ html, ref: res.data.data.invoice_no });
                } else if (thermalReceipt) setReceiptPreviewId(savedSaleId);
                else printPdf(saleDocUrl(savedSaleId));
            }
            clearCart();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save sale as due'));
        } finally {
            setSaving(false);
        }
    });

    // ─── Save as Quotation (no stock deduction) ───────────────────────────
    const handleSaveAsQuotation = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        setSaving(true);
        try {
            const validUntil = new Date(saleDate);
            validUntil.setDate(validUntil.getDate() + 30);
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: null,
                quote_date: saleDate,
                valid_until: validUntil.toISOString().slice(0, 10),
                status: 'DRAFT',
                notes: notes || null,
                items: cart.map((r) => ({
                    product_id: parseInt(r.product_id),
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate: parseFloat(r.tax_rate) || 0,
                    notes: r.notes || null,
                })),
            };
            const res = await posApi.post('api/quotations', payload);
            const savedId = res.data.data.id;
            toast.success(t('Quotation created successfully. No stock was deducted.'));
            rotateRequestId();
            printPdf(`api/quotations/${savedId}/pdf`);
            clearCart();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save quotation'));
        } finally {
            setSaving(false);
        }
    });

    // ─── Save as Proforma (no stock deduction) ────────────────────────────
    const handleSaveAsProforma = () => guard(async () => {
        if (cart.length === 0) {
            toast.error(t('Cart is empty'));
            return;
        }
        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: null,
                proforma_date: saleDate,
                valid_until: null,
                payment_terms: null,
                expected_ship_date: null,
                status: 'DRAFT',
                notes: notes || null,
                items: cart.map((r) => ({
                    product_id: parseInt(r.product_id),
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate: parseFloat(r.tax_rate) || 0,
                    notes: r.notes || null,
                })),
            };
            const res = await posApi.post('api/proformas', payload);
            const savedId = res.data.data.id;
            toast.success(t('Proforma invoice created successfully. No stock was deducted.'));
            rotateRequestId();
            printPdf(`api/proformas/${savedId}/pdf`);
            clearCart();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save proforma'));
        } finally {
            setSaving(false);
        }
    });

    // ─── Print PDF helper (same pattern as CreateSalePage) ─────────────────
    const printPdf = useCallback((url) => printUrl(url), []);

    // ─── Visible products for grid (paginated rendering) ──────────────────
    // Only render the first `visibleCount` products to keep DOM small.
    // Load more as the user scrolls down.
    const visibleProducts = useMemo(() => {
        return products.slice(0, visibleCount);
    }, [products, visibleCount]);

    const handleGridScroll = useCallback((e) => {
        const el = e.currentTarget;
        const scrollBottom = el.scrollTop + el.clientHeight;
        if (scrollBottom < el.scrollHeight - 200) return;
        if (visibleCount < products.length) {
            setVisibleCount((prev) => Math.min(prev + 60, products.length));
        } else {
            fetchMoreProducts();
        }
    }, [visibleCount, products.length, fetchMoreProducts]);

    // ─── Memoized card props factory ──────────────────────────────────────
    // Pre-compute price/stock/outOfStock per product so ProductCard's memo
    // comparison sees stable primitive props, not new function calls.
    const productCardProps = useMemo(() => {
        return products.map((product) => {
            const price = getProductPrice(product);
            const stock = getProductStock(product);
            const outOfStock = product.out_of_stock || (product.track_stock && stock !== null && stock <= 0);
            return { price, stock, outOfStock };
        });
    }, [products, getProductPrice, getProductStock]);

    return (
        <div className="flex flex-col h-full gap-0">
            {/* ─── Top Bar ─────────────────────────────────────────────────── */}
            <div className="flex items-center justify-between gap-2 px-3 sm:px-4 lg:px-6 py-3 bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800">
                {/* Left: Back + Title */}
                <div className="flex items-center gap-2 sm:gap-3 min-w-0">
                    <button
                        onClick={onBack}
                        className="p-2 text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg transition flex-shrink-0"
                        title={t('Back')}
                    >
                        <ArrowRight className="w-5 h-5 rotate-180" />
                    </button>
                    <div className="min-w-0">
                        <h1 className="text-base sm:text-lg font-bold text-slate-800 dark:text-white flex items-center gap-2">
                            <ShoppingCart className="w-5 h-5 text-indigo-500 flex-shrink-0" />
                            <span className="truncate">{t('POS Terminal')}</span>
                        </h1>
                        <p className="text-xs text-slate-400 truncate">{invoiceNo}</p>
                    </div>
                </div>
                {/* Right: Sale Date, Price Type, Held Sales, Register Controls, History */}
                <div className="flex items-center gap-2 sm:gap-3 flex-shrink-0">
                    {/* Sale Date Picker */}
                    <div className="hidden sm:block">
                        <DateChooser
                            value={saleDate}
                            onChange={(val) => setSaleDate(val)}
                            name="sale_date"
                            placeholder={t('Select date')}
                            buttonClassName="px-3 py-1.5 text-xs border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        />
                    </div>
                    {/* Price Type Toggle */}
                    <div className="hidden sm:flex gap-1 bg-slate-100 dark:bg-slate-800 rounded-lg p-1">
                        <button
                            onClick={() => setPriceType('retail')}
                            className={`px-3 py-1.5 rounded-md text-xs font-medium transition ${priceType === 'retail' ? 'bg-white dark:bg-slate-700 text-indigo-600 dark:text-indigo-400 shadow-sm' : 'text-slate-500 dark:text-slate-400'}`}
                        >
                            {t('Retail')}
                        </button>
                        <button
                            onClick={() => setPriceType('wholesale')}
                            className={`px-3 py-1.5 rounded-md text-xs font-medium transition ${priceType === 'wholesale' ? 'bg-white dark:bg-slate-700 text-indigo-600 dark:text-indigo-400 shadow-sm' : 'text-slate-500 dark:text-slate-400'}`}
                        >
                            {t('Wholesale')}
                        </button>
                    </div>
                    {/* Working location — decides which branch the sale posts to */}
                    {posBranchOptions.length > 0 && (
                        <div className="relative hidden sm:flex items-center">
                            <MapPin className="absolute start-2.5 w-4 h-4 text-slate-400 pointer-events-none" />
                            <select
                                value={currentBranchId === null ? (hasCompanyAccess ? '0' : '') : String(currentBranchId)}
                                onChange={(e) => handleBranchSwitch(e.target.value)}
                                disabled={switchingBranch}
                                title={t('Sale location — the branch this sale posts to')}
                                className="ps-8 pe-6 py-1.5 text-xs font-medium border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 appearance-none cursor-pointer disabled:opacity-50"
                            >
                                {!hasCompanyAccess && currentBranchId === null && (
                                    <option value="" disabled>{t('Select branch…')}</option>
                                )}
                                {posBranchOptions.map((b) => (
                                    <option key={b.id} value={String(b.id)}>{b.name}</option>
                                ))}
                            </select>
                            <ChevronDown className="absolute end-2 w-3.5 h-3.5 text-slate-400 pointer-events-none" />
                        </div>
                    )}
                    {/* Divider */}
                    <div className="h-8 w-px bg-slate-200 dark:bg-slate-700" />
                    {/* Offline status — heartbeat-driven; click opens the
                        sync queue (pending items drain automatically on
                        reconnect, failed ones surface here for review). */}
                    <button
                        onClick={() => {
                            setShowSyncModal(true);
                            outboxItems().then(setSyncQueue).catch(() => setSyncQueue([]));
                        }}
                        title={online
                            ? t('Online — sales post immediately')
                            : (snapshotAt ? t('Offline — selling from snapshot taken {time}', { time: new Date(snapshotAt).toLocaleString() }) : t('Offline — selling from snapshot'))}
                        className={`relative px-3 py-1.5 text-xs font-semibold rounded-lg border transition flex items-center gap-1.5 ${
                            online
                                ? 'text-green-700 dark:text-green-400 bg-green-50 dark:bg-green-900/20 border-green-200 dark:border-green-800'
                                : 'text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border-amber-300 dark:border-amber-700'
                        }`}
                    >
                        {online ? <RefreshCw className="w-4 h-4" /> : <WifiOff className="w-4 h-4" />}
                        <span className="hidden sm:inline">{online ? t('Online') : t('Offline')}</span>
                        {(outboxState.pending + outboxState.failed) > 0 && (
                            <span className={`absolute -top-1.5 -right-1.5 min-w-[18px] h-[18px] px-1 flex items-center justify-center text-[10px] font-bold text-white rounded-full ${outboxState.failed ? 'bg-red-600' : 'bg-amber-500'}`}>
                                {outboxState.pending + outboxState.failed}
                            </span>
                        )}
                    </button>
                    {/* Held Sales Button with Badge */}
                    <button
                        onClick={() => {
                            setShowHoldsModal(true);
                            fetchHolds();
                        }}
                        className="relative px-3 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 transition flex items-center gap-1.5"
                    >
                        <Pause className="w-4 h-4" />
                        <span className="hidden sm:inline">{t('Held Sales')}</span>
                        {holdsCount > 0 && (
                            <span className="absolute -top-1.5 -right-1.5 min-w-[18px] h-[18px] px-1 flex items-center justify-center text-[10px] font-bold text-white bg-indigo-600 rounded-full">
                                {holdsCount}
                            </span>
                        )}
                    </button>
                    {/* Register Controls */}
                    {activeRegister ? (
                        <div className="flex items-center gap-1.5">
                            <div className="px-3 py-1.5 text-xs font-semibold text-green-700 dark:text-green-400 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-lg flex items-center gap-1.5">
                                <Unlock className="w-4 h-4" />
                                <span className="hidden lg:inline">{activeRegister.register_no}</span>
                                <span className="text-green-600 dark:text-green-500 font-bold">
                                    {formatCurrency(registerSummary?.expectedCash || 0, currencyCode)}
                                </span>
                            </div>
                            <button
                                onClick={() => setShowMovement(true)}
                                className="px-2 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                                title={t('Cash In / Out')}
                            >
                                <ArrowDownCircle className="w-4 h-4" />
                            </button>
                            <button
                                onClick={() => setShowCloseRegister(true)}
                                className="px-2 py-1.5 text-xs font-semibold text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg hover:bg-red-100 dark:hover:bg-red-900/30 transition"
                                title={t('Close Register')}
                            >
                                <Lock className="w-4 h-4" />
                            </button>
                        </div>
                    ) : (
                        <button
                            onClick={() => setShowOpenRegister(true)}
                            className="px-3 py-1.5 text-xs font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition flex items-center gap-1.5"
                        >
                            <Unlock className="w-4 h-4" />
                            <span className="hidden sm:inline">{t('Open Register')}</span>
                        </button>
                    )}
                    {/* Register History */}
                    <button
                        onClick={() => {
                            setShowRegisterHistory(true);
                            fetchRegisterHistory();
                        }}
                        className="px-2 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                        title={t('Register History')}
                    >
                        <History className="w-4 h-4" />
                    </button>
                    {/* Terminal Lock */}
                    <button
                        onClick={() => setLocked(true)}
                        className="px-2 py-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                        title={t('Lock terminal')}
                    >
                        <Lock className="w-4 h-4" />
                    </button>
                </div>
            </div>

            {/* ─── Main Layout: Product Grid + Cart Panel ──────────────────── */}
            <div className="flex flex-1 overflow-hidden">
                {/* ─── Left: Product Catalog ──────────────────────────────── */}
                <div className={`flex-1 flex flex-col overflow-hidden ${mobileView === 'cart' ? 'hidden lg:flex' : 'flex'}`}>
                    {/* Search Bar + Dropdown */}
                    <div className="px-4 py-3 bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800">
                        <div className="relative" ref={searchContainerRef}>
                            <Search className="absolute start-3 top-1/2 -translate-y-1/2 w-5 h-5 text-slate-400" />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => handleSearch(e.target.value)}
                                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); handleScanSubmit(); } }}
                                onFocus={() => { if (searchResults.length > 0) setShowSearchDropdown(true); }}
                                placeholder={t('Search or scan barcode...')}
                                className="w-full ps-10 pe-16 py-2.5 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                autoFocus
                            />
                            <button
                                type="button"
                                onClick={() => setScannerOpen(true)}
                                title={t('Scan with camera')}
                                className="absolute end-9 top-1/2 -translate-y-1/2 p-1 text-slate-400 hover:text-indigo-500"
                            >
                                <ScanBarcode className="w-4 h-4" />
                            </button>
                            {searching ? (
                                <div className="absolute end-3 top-1/2 -translate-y-1/2">
                                    <Loader2 className="w-4 h-4 text-indigo-500 animate-spin" />
                                </div>
                            ) : searchQuery ? (
                                <button
                                    onClick={() => handleSearch('')}
                                    className="absolute end-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                                >
                                    <X className="w-4 h-4" />
                                </button>
                            ) : null}

                            {/* Search Results Dropdown */}
                            {showSearchDropdown && (
                                <div className="absolute z-30 left-0 right-0 mt-1 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-xl max-h-96 overflow-y-auto">
                                    {searching && searchResults.length === 0 ? (
                                        <div className="py-6 text-center">
                                            <Loader2 className="w-5 h-5 text-indigo-500 animate-spin mx-auto" />
                                        </div>
                                    ) : searchResults.length === 0 ? (
                                        <div className="py-6 text-center text-sm text-slate-400">
                                            {t('No products found for "{query}"', { query: searchQuery })}
                                        </div>
                                    ) : (
                                        <>
                                            {searchResults.map((product) => {
                                                const price = getProductPrice(product);
                                                const stock = getProductStock(product);
                                                const outOfStock = product.out_of_stock || (product.track_stock && stock !== null && stock <= 0);
                                                return (
                                                    <SearchResultRow
                                                        key={product.id}
                                                        product={product}
                                                        price={price}
                                                        stock={stock}
                                                        outOfStock={outOfStock}
                                                        currencyCode={currencyCode}
                                                        formatCurrency={formatCurrency}
                                                        onAdd={(p) => {
                                                            addToCart(p);
                                                            handleSearch('');
                                                            setShowSearchDropdown(false);
                                                        }}
                                                    />
                                                );
                                            })}
                                            <div className="px-3 py-1.5 border-t border-slate-100 dark:border-slate-700 text-[11px] text-slate-400">
                                                {searchResults.length === 1 ? t('1 result for "{query}"', { query: searchQuery }) : t('{count} results for "{query}"', { count: searchResults.length, query: searchQuery })}
                                            </div>
                                        </>
                                    )}
                                </div>
                            )}
                        </div>
                        {/* Category Chips + Card Size */}
                        <div className="flex items-center gap-2 mt-3 pb-1">
                            <div className="flex-1 flex items-center gap-2 overflow-x-auto">
                                <button
                                    onClick={() => setSelectedCategory(null)}
                                    className={`flex-shrink-0 px-3 py-1.5 rounded-full text-xs font-medium transition ${!selectedCategory ? 'bg-indigo-600 text-white' : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700'}`}
                                >
                                    {t('All')}
                                </button>
                                {categories.map((cat) => (
                                    <button
                                        key={cat.id}
                                        onClick={() => setSelectedCategory(cat.id)}
                                        className={`flex-shrink-0 px-3 py-1.5 rounded-full text-xs font-medium transition ${selectedCategory === cat.id ? 'bg-indigo-600 text-white' : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700'}`}
                                    >
                                        {cat.name}
                                    </button>
                                ))}
                            </div>
                            {/* Card size — Small / Medium / Large, kept per device */}
                            <div className="flex-shrink-0 flex items-center rounded-lg border border-slate-200 dark:border-slate-700 overflow-hidden">
                                {CARD_SIZE_KEYS.map((key) => {
                                    const { Icon, label } = CARD_SIZES[key];
                                    return (
                                        <button
                                            key={key}
                                            type="button"
                                            onClick={() => setCardSize(key)}
                                            title={t('{size} cards', { size: t(label) })}
                                            className={`px-2 py-1.5 transition ${cardSize === key ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-slate-800 text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-700'}`}
                                        >
                                            <Icon className="w-4 h-4" />
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    </div>

                    {/* Product Grid */}
                    <div
                        ref={gridScrollRef}
                        onScroll={handleGridScroll}
                        className="flex-1 overflow-y-auto p-4 bg-slate-50 dark:bg-slate-950"
                    >
                        {loadingProducts ? (
                            <div className="flex items-center justify-center py-20">
                                <Loader2 className="w-8 h-8 text-indigo-500 animate-spin" />
                            </div>
                        ) : products.length === 0 ? (
                            <div className="flex flex-col items-center justify-center py-20 text-slate-400">
                                <Package className="w-12 h-12 mb-3 opacity-50" />
                                <p className="text-sm">{t('No products found')}</p>
                            </div>
                        ) : (
                            <>
                                <div className={`grid ${CARD_SIZES[cardSize].grid} gap-2`}>
                                    {visibleProducts.map((product, idx) => {
                                        const props = productCardProps[idx];
                                        if (!props) return null;
                                        return (
                                            <ProductCard
                                                key={product.id}
                                                product={product}
                                                price={props.price}
                                                stock={props.stock}
                                                outOfStock={props.outOfStock}
                                                currencyCode={currencyCode}
                                                formatCurrency={formatCurrency}
                                                onAdd={addToCart}
                                                size={cardSize}
                                            />
                                        );
                                    })}
                                </div>
                                {(visibleCount < products.length || loadingMoreProducts || productsPage < productsLastPage) && (
                                    <div className="flex items-center justify-center py-4">
                                        <Loader2 className="w-5 h-5 text-indigo-500 animate-spin" />
                                    </div>
                                )}
                            </>
                        )}
                    </div>
                </div>

                {/* ─── Right: Cart Panel ──────────────────────────────────── */}
                <div className={`w-full lg:w-[42rem] xl:w-[48rem] flex flex-col bg-white dark:bg-slate-900 border-l border-slate-200 dark:border-slate-800 ${mobileView === 'products' ? 'hidden lg:flex' : 'flex'}`}>
                    {/* Cart Header */}
                    <div className="flex items-center justify-between px-4 py-3 border-b border-slate-200 dark:border-slate-800">
                        <div className="flex items-center gap-2">
                            <ShoppingCart className="w-5 h-5 text-indigo-500" />
                            <h2 className="text-sm font-semibold text-slate-700 dark:text-slate-200">
                                {t('Current Order')}
                            </h2>
                            <span className="px-2 py-0.5 text-xs font-medium text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 rounded-full">
                                {totals.itemCount}
                            </span>
                        </div>
                        {cart.length > 0 && (
                            <button
                                onClick={clearCart}
                                className="text-xs text-red-500 hover:text-red-600 font-medium flex items-center gap-1"
                            >
                                <Trash2 className="w-3.5 h-3.5" /> Clear
                            </button>
                        )}
                    </div>

                    {/* Customer Selector */}
                    <div className="px-4 py-3 border-b border-slate-200 dark:border-slate-800">
                        <div className="flex items-center gap-2 mb-2">
                            <User className="w-4 h-4 text-slate-400" />
                            <span className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Customer')}</span>
                        </div>
                        {online ? (
                            <CustomerSelect
                                value={customerId}
                                onChange={(val) => setCustomerId(val)}
                                valueKey="id"
                                placeholder={t('— Walk-in Customer —')}
                            />
                        ) : (
                            // Offline: the async picker hits the network — the
                            // cached snapshot serves the same list instead.
                            <select
                                value={customerId}
                                onChange={(e) => setCustomerId(e.target.value)}
                                className="w-full px-3 py-2.5 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            >
                                <option value="">{t('— Walk-in Customer —')}</option>
                                {offlineCustomers.map((c) => (
                                    <option key={c.id} value={c.id}>{c.name}{c.code ? ` (${c.code})` : ''}</option>
                                ))}
                            </select>
                        )}
                        {loyaltyEnabled && customerLoyalty && (
                            <div className="mt-2 flex items-center justify-between gap-2 px-2 py-1.5 rounded-lg bg-indigo-50/70 dark:bg-indigo-900/20 border border-indigo-100 dark:border-indigo-900/40">
                                <span className="flex items-center gap-1.5 text-[11px] font-semibold text-indigo-700 dark:text-indigo-300">
                                    {(customerLoyalty.tier?.name || customerLoyalty.tier_name) && (
                                        <span
                                            className="px-1.5 py-0.5 rounded text-[10px] font-bold text-white"
                                            style={{ backgroundColor: customerLoyalty.tier?.color || customerLoyalty.tier_color || '#6366f1' }}
                                        >
                                            {customerLoyalty.tier?.name || customerLoyalty.tier_name}
                                        </span>
                                    )}
                                    {(customerLoyalty.tier?.earn_multiplier || customerLoyalty.tier_multiplier) > 1 && (
                                        <span className="text-[10px]">{(customerLoyalty.tier?.earn_multiplier || customerLoyalty.tier_multiplier)}x</span>
                                    )}
                                </span>
                                <span className="text-[11px] font-medium text-slate-600 dark:text-slate-300">
                                    {t('{n} pts', { n: (customerLoyalty.current_balance || 0).toLocaleString() })}
                                    {customerLoyalty.cash_value != null && (
                                        <span className="text-slate-400"> ({formatCurrency(customerLoyalty.cash_value, currencyCode)})</span>
                                    )}
                                </span>
                            </div>
                        )}
                    </div>

                    {/* Cart Items — Shared CartTable */}
                    <div className="flex-1 overflow-y-auto px-4 py-2">
                        <CartTable
                            columns={cartColumns}
                            rows={cart}
                            onRowsChange={setCart}
                            hideSearch={true}
                            minRows={0}
                            title=""
                        />
                    </div>

                    {/* Edit Item Modal — price, discount, notes */}
                    {editingItem && (
                        <ItemEditModal
                            item={editingItem}
                            formatCurrency={formatCurrency}
                            currencyCode={currencyCode}
                            canPriceOverride={canPriceOverride}
                            onClose={() => setEditingItem(null)}
                            onSave={(updates) => {
                                setCart((prev) => prev.map((r) =>
                                    r.product_id === editingItem.product_id
                                        ? { ...r, ...updates }
                                        : r
                                ));
                                setEditingItem(null);
                            }}
                        />
                    )}

                    {/* Totals & Checkout */}
                    {cart.length > 0 && (
                        <div className="border-t border-slate-200 dark:border-slate-800 px-4 py-3 space-y-2 bg-white dark:bg-slate-900">
                            {/* Invoice Discount */}
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1 shrink-0">
                                    <Tag className="w-3 h-3" /> Discount
                                </span>
                                <div className="flex items-center gap-1">
                                    <select
                                        value={invoiceDiscountType}
                                        onChange={(e) => setInvoiceDiscountType(e.target.value)}
                                        className="px-1.5 py-1 text-xs border border-slate-200 dark:border-slate-700 rounded bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-1 focus:ring-indigo-500"
                                    >
                                        <option value="NONE">{t('None')}</option>
                                        <option value="FIXED">{t('Fixed')}</option>
                                        <option value="PERCENTAGE">%</option>
                                    </select>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={invoiceDiscountValue}
                                        onChange={(e) => setInvoiceDiscountValue(e.target.value)}
                                        placeholder="0"
                                        disabled={invoiceDiscountType === 'NONE'}
                                        className="w-20 px-2 py-1 text-xs text-right border border-slate-200 dark:border-slate-700 rounded bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-1 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed"
                                    />
                                </div>
                            </div>
                            {/* Order Tax — configured rates only */}
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1">
                                    <Percent className="w-3 h-3" /> Order Tax
                                </span>
                                <select
                                    value={orderTaxRateId}
                                    onChange={(e) => {
                                        const id = e.target.value;
                                        setOrderTaxRateId(id);
                                        const selected = taxRates.find((t) => String(t.id) === id);
                                        setOrderTaxRate(selected ? String(selected.rate) : '');
                                    }}
                                    className="w-40 px-2 py-1 text-xs border border-slate-200 dark:border-slate-700 rounded bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-1 focus:ring-indigo-500"
                                >
                                    <option value="">{t('None')}</option>
                                    {taxRates.map((rate) => (
                                        <option key={rate.id} value={String(rate.id)}>{rate.name} ({rate.rate}%)</option>
                                    ))}
                                </select>
                            </div>
                            {/* Promo code + points — LoyaltyPromotions module */}
                            {loyaltyEnabled && (
                                <div className="space-y-1.5">
                                    <div className="flex items-center gap-1">
                                        <input
                                            type="text"
                                            value={codeInput}
                                            onChange={(e) => { setCodeInput(e.target.value.toUpperCase()); setCodeError(''); }}
                                            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyPromoCode(); } }}
                                            placeholder={t('Promo code')}
                                            className="flex-1 min-w-0 px-2 py-1 text-xs border border-slate-200 dark:border-slate-700 rounded bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 uppercase focus:outline-none focus:ring-1 focus:ring-indigo-500"
                                        />
                                        <button
                                            type="button"
                                            onClick={applyPromoCode}
                                            disabled={applyingCode || !codeInput.trim()}
                                            className="px-2 py-1 text-xs font-semibold text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 border border-indigo-200 dark:border-indigo-800 rounded hover:bg-indigo-100 dark:hover:bg-indigo-900/50 disabled:opacity-50 transition"
                                        >
                                            {applyingCode ? '…' : t('Apply')}
                                        </button>
                                        {maxRedeemablePoints > 0 && loyaltyData?.program?.is_active && (
                                            <button
                                                type="button"
                                                onClick={() => { setPointsInput(String(pointsToRedeem || '')); setShowPointsModal(true); }}
                                                className="px-2 py-1 text-xs font-semibold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded hover:bg-amber-100 dark:hover:bg-amber-900/30 transition whitespace-nowrap"
                                            >
                                                {t('{n} pts', { n: (customerLoyalty?.current_balance || 0).toLocaleString() })}
                                            </button>
                                        )}
                                    </div>
                                    {codeError && <div className="text-[10px] text-red-500">{codeError}</div>}
                                    {(enteredCodes.length > 0 || totals.appliedPromotions.length > 0) && (
                                        <div className="flex flex-wrap gap-1">
                                            {enteredCodes.map((code) => (
                                                <span key={code} className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-indigo-100 dark:bg-indigo-900/40 text-indigo-700 dark:text-indigo-300">
                                                    {code}
                                                    <button type="button" onClick={() => removePromoCode(code)} className="hover:text-red-500">
                                                        <X className="w-2.5 h-2.5" />
                                                    </button>
                                                </span>
                                            ))}
                                            {pointsToRedeem > 0 && (
                                                <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-100 dark:bg-amber-900/40 text-amber-700 dark:text-amber-300">
                                                    {t('{n} pts', { n: pointsToRedeem.toLocaleString() })}
                                                    <button type="button" onClick={() => setPointsToRedeem(0)} className="hover:text-red-500">
                                                        <X className="w-2.5 h-2.5" />
                                                    </button>
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                            {/* Subtotal */}
                            <div className="flex items-center justify-between">
                                <span className="text-xs text-slate-500 dark:text-slate-400">{t('Subtotal')}</span>
                                <span className="text-xs text-slate-600 dark:text-slate-300">{formatCurrency(totals.grossSubtotal, currencyCode)}</span>
                            </div>
                            {totals.discountTotal > 0 && (
                                <div className="flex items-center justify-between">
                                    <span className="text-xs text-slate-500 dark:text-slate-400">{t('Line Discount')}</span>
                                    <span className="text-xs text-red-500">-{formatCurrency(totals.discountTotal, currencyCode)}</span>
                                </div>
                            )}
                            {totals.appliedPromotions.map((p, i) => (
                                <div key={i} className="flex items-center justify-between">
                                    <span className="text-xs text-emerald-600 dark:text-emerald-400 truncate">
                                        {p.name}{p.code ? ` (${p.code})` : ''}
                                    </span>
                                    <span className="text-xs text-emerald-600 dark:text-emerald-400 shrink-0">-{formatCurrency(p.amount, currencyCode)}</span>
                                </div>
                            ))}
                            {totals.loyaltyDiscountTotal > 0 && (
                                <div className="flex items-center justify-between">
                                    <span className="text-xs text-amber-600 dark:text-amber-400">{t('Points ({n})', { n: totals.pointsRedeemed.toLocaleString() })}</span>
                                    <span className="text-xs text-amber-600 dark:text-amber-400">-{formatCurrency(totals.loyaltyDiscountTotal, currencyCode)}</span>
                                </div>
                            )}
                            {totals.invoiceDiscountAmount > 0 && (
                                <div className="flex items-center justify-between">
                                    <span className="text-xs text-slate-500 dark:text-slate-400">{t('Invoice Discount')}</span>
                                    <span className="text-xs text-red-500">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                                </div>
                            )}
                            {totals.orderTaxAmount > 0 && (
                                <div className="flex items-center justify-between">
                                    <span className="text-xs text-slate-500 dark:text-slate-400">{t('Tax')}</span>
                                    <span className="text-xs text-slate-600 dark:text-slate-300">{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                                </div>
                            )}
                            {/* Grand Total */}
                            <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Total')}</span>
                                <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">
                                    {formatCurrency(totals.grandTotal, currencyCode)}
                                </span>
                            </div>
                            {loyaltyEnabled && totals.pointsEarned > 0 && (
                                <div className="text-right text-[10px] text-amber-600 dark:text-amber-400 -mt-1">
                                    {t('Earns {n} loyalty points', { n: totals.pointsEarned.toLocaleString() })}
                                </div>
                            )}
                            {/* Action Buttons */}
                            <div className="grid grid-cols-2 gap-2 mt-2">
                                <button
                                    onClick={handleHoldSale}
                                    disabled={saving}
                                    className="py-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                >
                                    <Pause className="w-4 h-4" />
                                    {t('Hold')}
                                </button>
                                <button
                                    onClick={handleSaveAsDueClick}
                                    disabled={saving || hasStockErrors || !activeRegister}
                                    className="py-2.5 text-xs font-semibold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg hover:bg-amber-100 dark:hover:bg-amber-900/30 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                >
                                    <Clock className="w-4 h-4" />
                                    {t('Sales Due')}
                                </button>
                                <button
                                    onClick={handleSaveAsQuotation}
                                    disabled={saving}
                                    className="py-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                >
                                    <FileText className="w-4 h-4" />
                                    {t('Make Quotation')}
                                </button>
                                <button
                                    onClick={handleSaveAsProforma}
                                    disabled={saving}
                                    className="py-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                >
                                    <FileText className="w-4 h-4" />
                                    {t('Make Proforma')}
                                </button>
                                <button
                                    onClick={handleSaveAsDraft}
                                    disabled={saving}
                                    className="py-2.5 text-xs font-semibold text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                >
                                    <FileText className="w-4 h-4" />
                                    {t('Save Draft')}
                                </button>
                                <button
                                    onClick={handleCheckoutClick}
                                    disabled={hasStockErrors || saving || !activeRegister}
                                    className="py-2.5 text-xs font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-1.5"
                                    title={!activeRegister ? t('Open a register first to checkout') : ''}
                                >
                                    <CreditCard className="w-4 h-4" />
                                    {t('Checkout')} · {formatCurrency(totals.grandTotal, currencyCode)}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {/* ─── Mobile View Toggle (Products / Cart) ─────────────────────── */}
            <div className="lg:hidden flex items-center border-t border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900">
                <button
                    onClick={() => setMobileView('products')}
                    className={`flex-1 py-2.5 text-xs font-semibold flex items-center justify-center gap-1.5 transition ${
                        mobileView === 'products'
                            ? 'text-indigo-600 dark:text-indigo-400 border-t-2 border-indigo-600 -mt-px'
                            : 'text-slate-500 dark:text-slate-400'
                    }`}
                >
                    <Package className="w-4 h-4" />
                    {t('Products')}
                </button>
                <button
                    onClick={() => setMobileView('cart')}
                    className={`flex-1 py-2.5 text-xs font-semibold flex items-center justify-center gap-1.5 transition relative ${
                        mobileView === 'cart'
                            ? 'text-indigo-600 dark:text-indigo-400 border-t-2 border-indigo-600 -mt-px'
                            : 'text-slate-500 dark:text-slate-400'
                    }`}
                >
                    <ShoppingCart className="w-4 h-4" />
                    {t('Cart')}
                    {totals.itemCount > 0 && (
                        <span className="min-w-[18px] h-[18px] px-1 flex items-center justify-center text-[10px] font-bold text-white bg-indigo-600 rounded-full">
                            {totals.itemCount}
                        </span>
                    )}
                </button>
            </div>

            {/* ─── Checkout Modal ─────────────────────────────────────────── */}
            {showCheckout && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget) setShowCheckout(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                        {/* Header */}
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <CreditCard className="w-5 h-5 text-indigo-500" />
                                {t('Payment')}
                            </h3>
                            <button
                                onClick={() => setShowCheckout(false)}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        {/* Body */}
                        <div className="px-6 py-5 space-y-4">
                            {/* Total Due */}
                            <div className="text-center py-4 bg-indigo-50 dark:bg-indigo-900/20 rounded-xl">
                                <p className="text-xs text-slate-500 dark:text-slate-400">{t('Total Due')}</p>
                                <p className="text-2xl font-bold text-indigo-600 dark:text-indigo-400">
                                    {formatCurrency(totals.grandTotal, currencyCode)}
                                </p>
                                {tenderCurrency && tenderCurrency !== currencyCode && (
                                    <p className="text-sm font-semibold text-indigo-500 dark:text-indigo-300 mt-1">
                                        ≈ {formatCurrency(convertFromBase(totals.grandTotal, tenderCurrency), tenderCurrency)}
                                        <span className="text-xs text-slate-400 ml-1.5 font-normal">
                                            (1 {currencyCode} = {exchangeRates[tenderCurrency]?.base_to_rate || '?'} {tenderCurrency})
                                        </span>
                                    </p>
                                )}
                            </div>

                            {/* Tender Currency Selector */}
                            {secondaryCurrencies.length > 0 && (
                                <div>
                                    <label className="block text-xs font-semibold text-slate-500 dark:text-slate-400 mb-1.5 uppercase tracking-wider">
                                        {t('Payment Currency')}
                                    </label>
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setTenderCurrency(currencyCode);
                                                setTenderAmount(toFixed(totals.grandTotal));
                                                setPaymentAmount(toFixed(totals.grandTotal));
                                            }}
                                            className={`flex-1 py-1.5 text-xs font-semibold rounded-lg border transition ${
                                                tenderCurrency === currencyCode
                                                    ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 shadow-sm'
                                                    : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400'
                                            }`}
                                        >
                                            {currencyCode} ({t('Base')})
                                        </button>
                                        {secondaryCurrencies.map((code) => (
                                            <button
                                                key={code}
                                                type="button"
                                                onClick={() => {
                                                    setTenderCurrency(code);
                                                    const converted = convertFromBase(totals.grandTotal, code);
                                                    setTenderAmount(toFixed(converted));
                                                    setPaymentAmount(toFixed(totals.grandTotal));
                                                }}
                                                className={`flex-1 py-1.5 text-xs font-semibold rounded-lg border transition ${
                                                    tenderCurrency === code
                                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 shadow-sm'
                                                        : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400'
                                                }`}
                                            >
                                                {code}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Payment Method */}
                            <div>
                                <label className="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-2">
                                    {t('Payment Method')}
                                </label>
                                <div className="grid grid-cols-2 gap-2">
                                    {PAYMENT_METHODS
                                        .filter((m) => m.value !== 'STORE_CREDIT' || !!customerId)
                                        // Offline tenders are cash only — the
                                        // other methods verify against live
                                        // balances/accounts.
                                        .filter((m) => online || m.value === 'CASH' || m.value === 'CASH_UNLINKED')
                                        .map((m) => {
                                        const Icon = m.icon;
                                        const creditHint = m.value === 'STORE_CREDIT' && customerCredit !== null
                                            ? ` (${formatCurrency(customerCredit, currencyCode)})`
                                            : '';
                                        return (
                                            <button
                                                key={m.value}
                                                onClick={() => { setPaymentMethod(m.value); setPaymentAccountId(defaultAccountFor(m.value)); }}
                                                className={`flex items-center gap-2 px-3 py-2.5 rounded-lg border text-sm transition ${paymentMethod === m.value ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 font-medium' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-slate-300'}`}
                                            >
                                                <Icon className="w-4 h-4" />
                                                {t(m.label)}{creditHint}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            {/* Payment Account */}
                            {paymentAccounts.length > 0 && (
                                <div>
                                    <label className="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">
                                        Deposit Into
                                    </label>
                                    <select
                                        value={paymentAccountId}
                                        onChange={(e) => setPaymentAccountId(e.target.value)}
                                        className="w-full px-3 py-2.5 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="">{t('None — link later')}</option>
                                        {paymentAccounts.map((a) => (
                                            <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {/* Amount Received */}
                            <div>
                                <div className="flex justify-between items-center mb-1">
                                    <label className="block text-sm font-medium text-slate-600 dark:text-slate-300">
                                        {t('Amount Received')} ({tenderCurrency || currencyCode})
                                    </label>
                                    {tenderCurrency && tenderCurrency !== currencyCode && (
                                        <span className="text-xs text-indigo-600 dark:text-indigo-400 font-medium">
                                            ≈ {formatCurrency(paidAmount, currencyCode)}
                                        </span>
                                    )}
                                </div>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={tenderCurrency && tenderCurrency !== currencyCode ? tenderAmount : paymentAmount}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        if (tenderCurrency && tenderCurrency !== currencyCode) {
                                            setTenderAmount(val);
                                            const base = convertToBase(val, tenderCurrency);
                                            setPaymentAmount(val ? toFixed(base) : '');
                                        } else {
                                            setPaymentAmount(val);
                                            setTenderAmount(val);
                                        }
                                    }}
                                    className="w-full px-3 py-2.5 text-lg font-semibold text-center border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder="0.00"
                                    autoFocus
                                />
                                {/* Quick amounts */}
                                <div className="flex gap-2 mt-2">
                                    <button
                                        onClick={() => {
                                            if (tenderCurrency && tenderCurrency !== currencyCode) {
                                                const converted = convertFromBase(totals.grandTotal, tenderCurrency);
                                                setTenderAmount(toFixed(converted));
                                                setPaymentAmount(toFixed(totals.grandTotal));
                                            } else {
                                                setPaymentAmount(toFixed(totals.grandTotal));
                                                setTenderAmount(toFixed(totals.grandTotal));
                                            }
                                        }}
                                        className="flex-1 py-1.5 text-xs font-medium text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 rounded-lg hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition"
                                    >
                                        {t('Exact')}
                                    </button>
                                    {[100, 200, 500].map((amt) => (
                                        <button
                                            key={amt}
                                            onClick={() => {
                                                if (tenderCurrency && tenderCurrency !== currencyCode) {
                                                    setTenderAmount(String(amt));
                                                    setPaymentAmount(toFixed(convertToBase(amt, tenderCurrency)));
                                                } else {
                                                    setPaymentAmount(String(amt));
                                                    setTenderAmount(String(amt));
                                                }
                                            }}
                                            className="flex-1 py-1.5 text-xs font-medium text-slate-600 dark:text-slate-300 bg-slate-100 dark:bg-slate-800 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-700 transition"
                                        >
                                            {formatCurrency(amt, tenderCurrency || currencyCode)}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            {/* Change Due */}
                            {changeDue > 0 && (
                                <div className="flex items-center justify-between p-3 bg-emerald-50 dark:bg-emerald-900/20 rounded-lg">
                                    <span className="text-sm text-emerald-700 dark:text-emerald-400 font-medium">{t('Change Due')}</span>
                                    <div className="text-right">
                                        {tenderCurrency && tenderCurrency !== currencyCode ? (
                                            <>
                                                <span className="text-lg font-bold text-emerald-700 dark:text-emerald-400 block">
                                                    {formatCurrency(convertFromBase(changeDue, tenderCurrency), tenderCurrency)}
                                                </span>
                                                <span className="text-xs text-emerald-600 dark:text-emerald-500 font-medium">
                                                    ≈ {formatCurrency(changeDue, currencyCode)}
                                                </span>
                                            </>
                                        ) : (
                                            <span className="text-lg font-bold text-emerald-700 dark:text-emerald-400">
                                                {formatCurrency(changeDue, currencyCode)}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            )}
                            {overpaymentNotAllowed && (
                                <div className="p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                    <span className="text-sm text-amber-700 dark:text-amber-400 font-medium">
                                        Overpayment is only allowed for cash payments.
                                    </span>
                                </div>
                            )}

                            {/* Notes */}
                            <div>
                                <label className="block text-sm font-medium text-slate-600 dark:text-slate-300 mb-1">
                                    {t('Notes (optional)')}
                                </label>
                                <input
                                    type="text"
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder={t('Add a note...')}
                                />
                            </div>
                        </div>

                        {/* Footer */}
                        <div className="flex gap-3 px-6 py-4 border-t border-slate-100 dark:border-slate-800">
                            <button
                                onClick={() => setShowCheckout(false)}
                                className="flex-1 py-2.5 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                            >
                                {t('Cancel')}
                            </button>
                            <button
                                onClick={() => handleCheckout()}
                                disabled={saving || overpaymentNotAllowed}
                                className="flex-1 py-2.5 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition flex items-center justify-center gap-2"
                            >
                                {saving ? (
                                    <>
                                        <Loader2 className="w-4 h-4 animate-spin" />
                                        Processing...
                                    </>
                                ) : (
                                    <>
                                        <CheckCircle2 className="w-4 h-4" />
                                        Complete Sale
                                    </>
                                )}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {/* ─── Held Sales Modal ────────────────────────────────────────── */}
            {showHoldsModal && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget) setShowHoldsModal(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-3xl border border-slate-200 dark:border-slate-800 overflow-hidden flex flex-col max-h-[80vh]">
                        {/* Header */}
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <Pause className="w-5 h-5 text-indigo-500" />
                                {t('Held Sales')}
                                {holdsCount > 0 && (
                                    <span className="px-2 py-0.5 text-xs font-bold text-white bg-indigo-600 rounded-full">
                                        {holdsCount}
                                    </span>
                                )}
                            </h3>
                            <button
                                onClick={() => setShowHoldsModal(false)}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        {/* Body */}
                        <div className="flex-1 overflow-y-auto p-4">
                            {loadingHolds ? (
                                <div className="flex items-center justify-center py-10 text-slate-400">
                                    <Loader2 className="w-6 h-6 animate-spin mr-2" />
                                    {t('Loading held sales...')}
                                </div>
                            ) : holds.length === 0 ? (
                                <div className="flex flex-col items-center justify-center py-10 text-slate-400">
                                    <Pause className="w-10 h-10 mb-3 opacity-30" />
                                    <p className="text-sm">{t('No held sales')}</p>
                                    <p className="text-xs mt-1">{t('Hold a sale to save it for later')}</p>
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    {holds.map((hold) => (
                                        <div
                                            key={hold.id}
                                            className="flex items-center justify-between p-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-sm font-semibold text-slate-700 dark:text-slate-200">
                                                        {hold.hold_reference}
                                                    </span>
                                                    <span className="text-xs text-slate-400">
                                                        {hold.item_count === 1 ? t('1 item') : t('{count} items', { count: hold.item_count })}
                                                    </span>
                                                </div>
                                                <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                                    {hold.customer_name || hold.customer?.name || t('Walk-in Customer')}
                                                    {' · '}
                                                    {hold.sale_date}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-2 ml-3">
                                                <span className="text-sm font-bold text-slate-700 dark:text-slate-200 whitespace-nowrap">
                                                    {formatCurrency(parseFloat(hold.grand_total) || 0, currencyCode)}
                                                </span>
                                                <button
                                                    onClick={() => handleResumeHold(hold.id)}
                                                    className="px-3 py-1.5 text-xs font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition flex items-center gap-1"
                                                >
                                                    <ArrowRight className="w-3.5 h-3.5" />
                                                    Resume
                                                </button>
                                                <button
                                                    onClick={() => handleDeleteHold(hold.id)}
                                                    className="p-1.5 text-slate-400 hover:text-red-500 transition"
                                                    title={t('Delete')}
                                                >
                                                    <Trash2 className="w-4 h-4" />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}
            {/* ─── Open Register Modal ─────────────────────────────────────── */}
            {showOpenRegister && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget && activeRegister) setShowOpenRegister(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <Unlock className="w-5 h-5 text-indigo-500" />
                                {t('Open Register')}
                            </h3>
                            {activeRegister && (
                                <button onClick={() => setShowOpenRegister(false)} className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                                    <X className="w-5 h-5" />
                                </button>
                            )}
                        </div>
                        <div className="p-6 space-y-4">
                            {!activeRegister && (
                                <p className="text-sm text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg p-3">
                                    {t('You need to open a register before you can process sales. Please enter an opening float to begin your shift.')}
                                </p>
                            )}
                            {branchRequired && (
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Branch (Location)')} <span className="text-red-500">*</span></label>
                                    <select
                                        value={openBranchId}
                                        onChange={(e) => setOpenBranchId(e.target.value)}
                                        className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="">{t('Select branch...')}</option>
                                        {branchOptions.map((b) => (
                                            <option key={b.id} value={b.id}>{b.name}</option>
                                        ))}
                                    </select>
                                    <p className="text-xs text-slate-400 dark:text-slate-500 mt-1">{t('A register always runs at a specific branch.')}</p>
                                </div>
                            )}
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Opening Float (Cash)')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={openingFloat}
                                    onChange={(e) => setOpeningFloat(e.target.value)}
                                    placeholder="0.00"
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            {paymentAccounts.length > 0 && (
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Payment Account')}</label>
                                    <select
                                        value={registerAccountId}
                                        onChange={(e) => setRegisterAccountId(e.target.value)}
                                        className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="">{t('Default cash account')}</option>
                                        {paymentAccounts.map((a) => (
                                            <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                        ))}
                                    </select>
                                </div>
                            )}
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Notes (optional)')}</label>
                                <textarea
                                    value={openingNotes}
                                    onChange={(e) => setOpeningNotes(e.target.value)}
                                    rows={2}
                                    placeholder={t('Opening notes...')}
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                        </div>
                        <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 flex justify-end gap-2">
                            {activeRegister && (
                                <button onClick={() => setShowOpenRegister(false)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                    {t('Cancel')}
                                </button>
                            )}
                            <button
                                onClick={handleOpenRegister}
                                disabled={saving}
                                className="px-4 py-2 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                            >
                                {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : t('Open Register')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {/* ─── Close Register Modal ────────────────────────────────────── */}
            {showCloseRegister && activeRegister && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget) setShowCloseRegister(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <Lock className="w-5 h-5 text-red-500" />
                                {t('Close Register')}
                            </h3>
                            <button onClick={() => setShowCloseRegister(false)} className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        <div className="p-6 space-y-3">
                            <div className="bg-slate-50 dark:bg-slate-800/50 rounded-lg p-3 space-y-1.5 text-xs">
                                <div className="flex justify-between">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Register')}</span>
                                    <span className="font-semibold text-slate-700 dark:text-slate-200">{activeRegister.register_no}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Opening Float')}</span>
                                    <span className="text-slate-700 dark:text-slate-200">{formatCurrency(registerSummary?.openingFloat || 0, currencyCode)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Cash Sales')}</span>
                                    <span className="text-slate-700 dark:text-slate-200">{formatCurrency(registerSummary?.totalCashSales || 0, currencyCode)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Pay-ins')}</span>
                                    <span className="text-green-600">+{formatCurrency(registerSummary?.totalPayins || 0, currencyCode)}</span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Payouts')}</span>
                                    <span className="text-red-500">-{formatCurrency(registerSummary?.totalPayouts || 0, currencyCode)}</span>
                                </div>
                                <div className="flex justify-between pt-1.5 border-t border-slate-200 dark:border-slate-700">
                                    <span className="font-semibold text-slate-700 dark:text-slate-200">{t('Expected Cash')}</span>
                                    <span className="font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(registerSummary?.expectedCash || 0, currencyCode)}</span>
                                </div>
                            </div>
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Counted Cash')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={closingCashCount}
                                    onChange={(e) => setClosingCashCount(e.target.value)}
                                    placeholder="0.00"
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            {closingCashCount !== '' && (
                                <div className={`flex justify-between text-sm font-semibold px-1 ${closingVariance === 0 ? 'text-slate-600 dark:text-slate-300' : closingVariance > 0 ? 'text-green-600' : 'text-red-500'}`}>
                                    <span>{t('Variance')}</span>
                                    <span>{closingVariance > 0 ? '+' : ''}{formatCurrency(closingVariance, currencyCode)}</span>
                                </div>
                            )}
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Closing Notes (optional)')}</label>
                                <textarea
                                    value={closingNotes}
                                    onChange={(e) => setClosingNotes(e.target.value)}
                                    rows={2}
                                    placeholder={t('Closing notes...')}
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                        </div>
                        <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 flex justify-end gap-2">
                            <button onClick={() => setShowCloseRegister(false)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button
                                onClick={handleCloseRegister}
                                disabled={saving || closingCashCount === ''}
                                className="px-4 py-2 text-sm font-semibold text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition"
                            >
                                {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : t('Close Register')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {/* ─── Cash In/Out Modal ──────────────────────────────────────── */}
            {showMovement && activeRegister && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget) setShowMovement(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <ArrowDownCircle className="w-5 h-5 text-indigo-500" />
                                {t('Cash In / Out')}
                            </h3>
                            <button onClick={() => setShowMovement(false)} className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        <div className="p-6 space-y-4">
                            <div className="flex gap-2">
                                <button
                                    onClick={() => setMovementType('PAYIN')}
                                    className={`flex-1 py-3 rounded-lg border text-sm font-semibold transition flex items-center justify-center gap-2 ${movementType === 'PAYIN' ? 'bg-green-600 text-white border-green-600' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700'}`}
                                >
                                    <ArrowDownCircle className="w-4 h-4" />
                                    {t('Cash In')}
                                </button>
                                <button
                                    onClick={() => setMovementType('PAYOUT')}
                                    className={`flex-1 py-3 rounded-lg border text-sm font-semibold transition flex items-center justify-center gap-2 ${movementType === 'PAYOUT' ? 'bg-red-600 text-white border-red-600' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700'}`}
                                >
                                    <ArrowUpCircle className="w-4 h-4" />
                                    {t('Cash Out')}
                                </button>
                            </div>
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Amount')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={movementAmount}
                                    onChange={(e) => setMovementAmount(e.target.value)}
                                    placeholder="0.00"
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                            {allAccounts.length > 0 && (
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                                        {t('Contra Account (optional — {kind})', { kind: movementType === 'PAYIN' ? t('where the cash came from') : t('what the cash was spent on') })}
                                    </label>
                                    <select
                                        value={movementContraId}
                                        onChange={(e) => setMovementContraId(e.target.value)}
                                        className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        <option value="">{t("Auto (Owner's Equity)")}</option>
                                        {allAccounts.filter((a) => !String(a.account_sub_type || '').endsWith('_group') && a.is_active !== false).map((a) => (
                                            <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                        ))}
                                    </select>
                                </div>
                            )}
                            <div>
                                <label className="text-xs font-medium text-slate-500 dark:text-slate-400">{t('Reason (optional)')}</label>
                                <input
                                    type="text"
                                    value={movementReason}
                                    onChange={(e) => setMovementReason(e.target.value)}
                                    placeholder={t('e.g. Petty cash, cash drop...')}
                                    className="w-full mt-1.5 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                />
                            </div>
                        </div>
                        <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 flex justify-end gap-2">
                            <button onClick={() => setShowMovement(false)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button
                                onClick={handleAddMovement}
                                disabled={saving || !movementAmount}
                                className={`px-4 py-2 text-sm font-semibold text-white rounded-lg disabled:opacity-50 transition ${movementType === 'PAYIN' ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700'}`}
                            >
                                {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : (movementType === 'PAYIN' ? t('Add Cash') : t('Remove Cash'))}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {/* ─── Register History Modal ─────────────────────────────────── */}
            {showRegisterHistory && (
                <div
                    className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
                    onClick={(e) => { if (e.target === e.currentTarget) setShowRegisterHistory(false); }}
                >
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-3xl border border-slate-200 dark:border-slate-800 overflow-hidden flex flex-col max-h-[80vh]">
                        <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                            <h3 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                                <History className="w-5 h-5 text-indigo-500" />
                                {t('Register History')}
                            </h3>
                            <button onClick={() => setShowRegisterHistory(false)} className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        <div className="flex-1 overflow-y-auto p-4">
                            {loadingHistory ? (
                                <div className="flex items-center justify-center py-10 text-slate-400">
                                    <Loader2 className="w-6 h-6 animate-spin mr-2" />
                                    {t('Loading...')}
                                </div>
                            ) : registerHistory.length === 0 ? (
                                <div className="flex flex-col items-center justify-center py-10 text-slate-400">
                                    <History className="w-10 h-10 mb-3 opacity-30" />
                                    <p className="text-sm">{t('No register history')}</p>
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    {registerHistory.map((reg) => (
                                        <div key={reg.id} className="flex items-center justify-between p-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50">
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-sm font-semibold text-slate-700 dark:text-slate-200">{reg.register_no}</span>
                                                    <span className={`px-1.5 py-0.5 text-[10px] font-bold rounded-full ${reg.status === 'OPEN' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}`}>
                                                        {t(reg.status)}
                                                    </span>
                                                </div>
                                                <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                                    {reg.user?.name || '—'} · {new Date(reg.opened_at).toLocaleString()}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-4 ml-3 text-xs">
                                                <div className="text-right">
                                                    <p className="text-slate-400">{t('Opening')}</p>
                                                    <p className="font-semibold text-slate-700 dark:text-slate-200">{formatCurrency(parseFloat(reg.opening_float) || 0, currencyCode)}</p>
                                                </div>
                                                <div className="text-right">
                                                    <p className="text-slate-400">{t('Expected')}</p>
                                                    <p className="font-semibold text-slate-700 dark:text-slate-200">{reg.expected_cash ? formatCurrency(parseFloat(reg.expected_cash), currencyCode) : '—'}</p>
                                                </div>
                                                <div className="text-right">
                                                    <p className="text-slate-400">{t('Variance')}</p>
                                                    <p className={`font-semibold ${reg.variance === null ? 'text-slate-400' : parseFloat(reg.variance) === 0 ? 'text-slate-700 dark:text-slate-200' : parseFloat(reg.variance) > 0 ? 'text-green-600' : 'text-red-500'}`}>
                                                        {reg.variance === null ? '—' : (parseFloat(reg.variance) > 0 ? '+' : '') + formatCurrency(parseFloat(reg.variance), currencyCode)}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {shortExpiryWarning && (
                <Modal isOpen={true} onClose={() => { setShortExpiryWarning(null); setPendingAction(null); }} title={t('Short-Expiry Product Warning')} size="md">
                    <div className="space-y-4">
                        <div className="flex items-start gap-3 p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                            <AlertTriangle className="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                            <div>
                                <p className="text-sm font-medium text-amber-700 dark:text-amber-300">
                                    {t('You are about to sell short-expiry products')}
                                </p>
                                <p className="text-xs text-amber-600 dark:text-amber-400 mt-1">
                                    {t('The following items draw from batches expiring within 30 days. Please verify before proceeding.')}
                                </p>
                            </div>
                        </div>
                        <div className="space-y-2 max-h-60 overflow-y-auto">
                            {shortExpiryWarning.map((item, idx) => (
                                <div key={idx} className="flex items-center justify-between p-2.5 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700">
                                    <div>
                                        <p className="text-sm font-medium text-slate-700 dark:text-slate-200">{item.product_name}</p>
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            Batch: {item.batch_number} • Qty: {item.quantity}
                                        </p>
                                    </div>
                                    <span className="text-xs font-medium text-amber-700 dark:text-amber-400 px-2 py-1 rounded-full bg-amber-100 dark:bg-amber-900/30">
                                        {item.days_left < 0 ? t('Expired: {date}', { date: item.expiry_date }) : item.days_left === 0 ? t('Expires today') : t('{days}d left ({date})', { days: item.days_left, date: item.expiry_date })}
                                    </span>
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-end gap-2 pt-1">
                            <button
                                type="button"
                                onClick={() => { setShortExpiryWarning(null); setPendingAction(null); }}
                                className="px-4 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-transparent border border-slate-300 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 transition"
                            >
                                {t('Cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    const action = pendingAction;
                                    setShortExpiryWarning(null);
                                    setPendingAction(null);
                                    if (action) action();
                                }}
                                className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-amber-600 rounded-lg hover:bg-amber-700 transition"
                            >
                                <AlertTriangle className="w-4 h-4" />
                                {t('Confirm Sale')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {scannerOpen && (
                <Modal isOpen={true} onClose={() => setScannerOpen(false)} title={t('Scan Barcode')} size="md">
                    <div className="space-y-3">
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {t('Point the camera at a product barcode — the item is added to the cart on a successful scan.')}
                        </p>
                        <div id="pos-camera-scanner" className="w-full rounded-lg overflow-hidden bg-slate-900" style={{ minHeight: '280px' }} />
                    </div>
                </Modal>
            )}

            {/* ─── Terminal Lock Overlay ─── */}
            {locked && (
                <div className="fixed inset-0 z-[999] flex items-center justify-center bg-slate-950/90 backdrop-blur-sm">
                    <div className="w-full max-w-sm mx-4 p-8 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-2xl text-center">
                        <div className="mx-auto w-14 h-14 rounded-full bg-indigo-100 dark:bg-indigo-900/40 flex items-center justify-center mb-4">
                            <Lock className="w-7 h-7 text-indigo-600 dark:text-indigo-400" />
                        </div>
                        <h2 className="text-lg font-bold text-slate-800 dark:text-slate-100">{t('Terminal Locked')}</h2>
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                            {unlockedOnce
                                ? t('Enter your password to resume this session.')
                                : t('Enter your password to access the POS terminal.')}
                        </p>
                        <form
                            onSubmit={(e) => { e.preventDefault(); handleUnlock(); }}
                            className="mt-5 space-y-3"
                        >
                            <input
                                type="password"
                                value={unlockPassword}
                                onChange={(e) => setUnlockPassword(e.target.value)}
                                placeholder={t('Password')}
                                autoFocus
                                autoComplete="current-password"
                                className="w-full px-4 py-2.5 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            />
                            {unlockError && (
                                <p className="text-xs text-red-600 dark:text-red-400">{unlockError}</p>
                            )}
                            <button
                                type="submit"
                                disabled={unlocking || !unlockPassword}
                                className="w-full py-2.5 text-sm font-semibold text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition disabled:opacity-50 flex items-center justify-center gap-2"
                            >
                                {unlocking
                                    ? <Loader2 className="w-4 h-4 animate-spin" />
                                    : <Unlock className="w-4 h-4" />}
                                {unlocking ? t('Verifying…') : t('Unlock Terminal')}
                            </button>
                        </form>
                    </div>
                </div>
            )}

            <ReceiptPrintModal
                isOpen={!!receiptPreviewId}
                onClose={() => setReceiptPreviewId(null)}
                url={receiptPreviewId ? `api/sales/${receiptPreviewId}/receipt` : ''}
                paperWidth={receiptPaperWidth}
            />

            {/* ─── Sync Queue Modal ─── */}
            <Modal isOpen={showSyncModal} onClose={() => setShowSyncModal(false)} title={t('Offline Sync Queue')} size="lg">
                <div className="space-y-2">
                    <p className="text-xs text-slate-500 dark:text-slate-400">
                        {t('Sales recorded while offline sync automatically when the connection returns.')}
                        {t('Snapshot: {time}', { time: snapshotAt ? new Date(snapshotAt).toLocaleString() : t('none yet') })}.
                        {outboxState.failed > 0 && (
                            <span className="text-red-600 dark:text-red-400 font-medium"> {t('{count} item(s) need review.', { count: outboxState.failed })}</span>
                        )}
                    </p>
                    <div className="max-h-80 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800">
                        {syncQueue.length === 0 && (
                            <p className="py-8 text-center text-sm text-slate-400">{t('Queue is empty.')}</p>
                        )}
                        {syncQueue.map((item) => (
                            <div key={item.seq} className="py-2.5 flex items-center gap-3">
                                <span className={`w-2 h-2 rounded-full flex-shrink-0 ${
                                    item.status === 'SYNCED' ? 'bg-green-500'
                                    : item.status === 'FAILED' ? 'bg-red-500'
                                    : item.status === 'VOIDED' ? 'bg-slate-300'
                                    : 'bg-amber-500'
                                }`} />
                                <div className="flex-1 min-w-0">
                                    <p className="text-sm font-medium text-slate-700 dark:text-slate-200 truncate">
                                        {item.offline_ref || item.type}
                                        <span className="ml-2 text-xs font-normal text-slate-400">
                                            {item.type.replace(/_/g, ' ')} · {new Date(item.created_at).toLocaleString()}
                                        </span>
                                    </p>
                                    {item.result?.invoice_no && (
                                        <p className="text-xs text-green-600 dark:text-green-400">→ {item.result.invoice_no}</p>
                                    )}
                                    {item.error && (
                                        <p className="text-xs text-red-600 dark:text-red-400">{item.error}</p>
                                    )}
                                </div>
                                <div className="flex items-center gap-1 flex-shrink-0">
                                    {item.display && (
                                        <button
                                            onClick={() => setOfflineReceipt({
                                                html: offlineReceiptHtml(item.display, {
                                                    companyName: settings?.name, currencySymbol: currencyCode,
                                                    paperWidth: receiptPaperWidth, cashier: user?.name,
                                                    occurredAt: item.occurred_at,
                                                }),
                                                ref: item.result?.invoice_no || item.offline_ref,
                                            })}
                                            className="p-1.5 text-slate-400 hover:text-indigo-500"
                                            title={t('Receipt')}
                                        >
                                            <Receipt className="w-4 h-4" />
                                        </button>
                                    )}
                                    {item.status === 'FAILED' && (
                                        <>
                                            <button
                                                onClick={async () => { await retryOutboxItem(item.seq); drainOutbox().catch(() => {}); setSyncQueue(await outboxItems()); }}
                                                className="px-2 py-1 text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:bg-indigo-50 dark:hover:bg-indigo-900/30 rounded"
                                            >
                                                {t('Retry')}
                                            </button>
                                            <button
                                                onClick={async () => { await voidOutboxItem(item.seq); setSyncQueue(await outboxItems()); }}
                                                className="px-2 py-1 text-xs font-medium text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/30 rounded"
                                            >
                                                {t('Void')}
                                            </button>
                                        </>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                    {(outboxState.pending > 0 || outboxState.failed > 0) && online && (
                        <Button onClick={async () => { await drainOutbox().catch(() => {}); setSyncQueue(await outboxItems()); }}>
                            {t('Sync Now')}
                        </Button>
                    )}
                </div>
            </Modal>

            {/* ─── Loyalty Points Redemption Modal ─── */}
            {showPointsModal && customerLoyalty && (
                <Modal isOpen={true} onClose={() => setShowPointsModal(false)} title={t('Redeem Loyalty Points')} size="sm">
                    {(() => {
                        const program = loyaltyData?.program || {};
                        const pointValue = parseFloat(program.point_value) || 0.01;
                        const minRedeem = parseInt(program.min_points_to_redeem, 10) || 0;
                        const balance = parseInt(customerLoyalty.current_balance, 10) || 0;
                        const requested = Math.max(0, parseInt(pointsInput, 10) || 0);
                        const capped = Math.min(requested, maxRedeemablePoints);
                        const cashValue = capped * pointValue;
                        const belowMin = capped > 0 && capped < minRedeem;
                        return (
                            <div className="space-y-3">
                                <div className="flex items-center justify-between text-xs">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Available balance')}</span>
                                    <span className="font-semibold text-slate-700 dark:text-slate-200">
                                        {t('{n} pts', { n: balance.toLocaleString() })} ({formatCurrency(balance * pointValue, currencyCode)})
                                    </span>
                                </div>
                                {!online && program.offline_max_points != null && (
                                    <div className="text-[10px] text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded px-2 py-1">
                                        {t('Offline redemption is capped at {n} points.', { n: program.offline_max_points.toLocaleString() })}
                                    </div>
                                )}
                                <div>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="number"
                                            min="0"
                                            max={maxRedeemablePoints}
                                            step="1"
                                            value={pointsInput}
                                            onChange={(e) => setPointsInput(e.target.value)}
                                            onKeyDown={blockNonIntegerKeys}
                                            className="flex-1 px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                            placeholder={t('Points to redeem')}
                                        />
                                        <button
                                            type="button"
                                            onClick={() => setPointsInput(String(maxRedeemablePoints))}
                                            className="px-3 py-2 text-xs font-semibold text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 border border-indigo-200 dark:border-indigo-800 rounded-lg hover:bg-indigo-100 transition whitespace-nowrap"
                                        >
                                            {t('Use Max')}
                                        </button>
                                    </div>
                                    <input
                                        type="range"
                                        min="0"
                                        max={maxRedeemablePoints}
                                        step="1"
                                        value={capped}
                                        onChange={(e) => setPointsInput(e.target.value)}
                                        className="w-full mt-2 accent-indigo-600"
                                    />
                                </div>
                                <div className="flex items-center justify-between text-xs border-t border-slate-100 dark:border-slate-800 pt-2">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Discount value')}</span>
                                    <span className="text-sm font-bold text-emerald-600 dark:text-emerald-400">
                                        -{formatCurrency(cashValue, currencyCode)}
                                    </span>
                                </div>
                                {minRedeem > 0 && (
                                    <div className={`text-[10px] ${belowMin ? 'text-red-500' : 'text-slate-400'}`}>
                                        {t('Minimum redemption: {n} points', { n: minRedeem.toLocaleString() })}
                                    </div>
                                )}
                                <div className="flex justify-end gap-2 pt-1">
                                    <Button variant="secondary" onClick={() => { setPointsToRedeem(0); setShowPointsModal(false); }}>
                                        {t('Remove')}
                                    </Button>
                                    <Button
                                        variant="primary"
                                        disabled={capped <= 0 || belowMin}
                                        onClick={() => { setPointsToRedeem(capped); setShowPointsModal(false); }}
                                    >
                                        {t('Apply')}{capped > 0 ? ` ${t('{n} pts', { n: capped.toLocaleString() })}` : ''}
                                    </Button>
                                </div>
                            </div>
                        );
                    })()}
                </Modal>
            )}

            {/* ─── Offline Receipt Preview ─── */}
            {offlineReceipt && (
                <Modal isOpen={true} onClose={() => setOfflineReceipt(null)} title={t('Receipt {ref}', { ref: offlineReceipt.ref || '' })} size="md">
                    <iframe
                        id="pos-offline-receipt-frame"
                        title={t('Offline receipt')}
                        srcDoc={offlineReceipt.html}
                        className="w-full bg-white rounded border border-slate-200 dark:border-slate-700"
                        style={{ height: '420px' }}
                    />
                    <div className="flex justify-end gap-2 mt-3">
                        <Button onClick={() => {
                            const f = document.getElementById('pos-offline-receipt-frame');
                            try { f?.contentWindow?.focus(); f?.contentWindow?.print(); } catch { /* noop */ }
                        }}>
                            {t('Print')}
                        </Button>
                    </div>
                </Modal>
            )}
        </div>
    );
}
