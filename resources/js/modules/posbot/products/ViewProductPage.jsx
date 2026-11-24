import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Button, FormContainer, FormSection, FormLabel, useCurrencyFormatter, useCompanySettings, useLiveRefresh, useT } from '../../../components/shared';
import {
    Package, ArrowLeft, Pencil, Boxes, Wrench, PackageCheck,
    Tag, Barcode, DollarSign, Percent, Layers, Truck, ShieldCheck,
    ToggleLeft, ToggleRight, AlertTriangle,
} from 'lucide-react';

const productTypeMeta = {
    physical: { label: t('Physical'), icon: Package, cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    service: { label: t('Service'), icon: Wrench, cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    assembly: { label: t('Assembly'), icon: Boxes, cls: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' },
    digital: { label: t('Digital'), icon: PackageCheck, cls: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400' },
};

const taxClassLabels = {
    standard: 'Standard Tax',
    zero_rated: 'Zero-Rated',
    exempt: 'Exempt',
};

const ageRestrictionLabels = {
    none: 'No Restriction',
    '18_plus': '18+ Required',
    '21_plus': '21+ Required',
    prescription: 'Prescription Required',
};

function InfoRow({ icon: Icon, label, children }) {
    const t = useT();
    return (
        <div className="flex items-start gap-3 py-2.5">
            <div className="flex-shrink-0 w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                <Icon className="w-4 h-4 text-slate-400" />
            </div>
            <div className="flex-1 min-w-0">
                <div className="text-xs text-slate-400">{t(label)}</div>
                <div className="text-sm text-slate-700 dark:text-slate-200 mt-0.5">{children || <span className="text-slate-400">—</span>}</div>
            </div>
        </div>
    );
}

function Badge({ active, label }) {
    const t = useT();
    return (
        <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-500'}`}>
            {t(label)}
        </span>
    );
}

export default function ViewProductPage({ productId, onCancel, onEdit }) {
    const [product, setProduct] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const fetchProduct = useCallback(async ({ silent = false } = {}) => {
        if (!productId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/products/${productId}`);
            setProduct(res.data.data);
        } catch {
            if (!silent) toast.error(t('Failed to load product data'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [productId, toast]);

    useEffect(() => { fetchProduct(); }, [fetchProduct]);
    useLiveRefresh(() => fetchProduct({ silent: true }));

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading product details...')}</div>
            </div>
        );
    }

    if (!product) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Product not found.')}</div>
            </div>
        );
    }

    const typeMeta = productTypeMeta[product.type] || productTypeMeta.physical;
    const TypeIcon = typeMeta.icon;

    return (
        <FormContainer
            title={t('Product Details')}
            subtitle={product.name}
            icon={Package}
            actions={
                <div className="flex items-center gap-2">
                    <Button onClick={onCancel} variant="danger_outline">
                        <ArrowLeft className="w-4 h-4 mr-1" />
                        {t('Back to Products')}
                    </Button>
                    {onEdit && (
                        <Button onClick={() => onEdit(product)} variant="primary">
                            <Pencil className="w-4 h-4 mr-1" />
                            {t('Edit Product')}
                        </Button>
                    )}
                </div>
            }
        >
            {/* Header card with image and basic info */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-6 mb-6">
                <div className="flex items-start gap-6">
                    <div className="flex-shrink-0">
                        {product.image ? (
                            <img src={product.image} alt={product.name} className="w-24 h-24 rounded-xl object-cover border border-slate-200 dark:border-slate-700" />
                        ) : (
                            <div className="w-24 h-24 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                <Package className="w-10 h-10 text-slate-300" />
                            </div>
                        )}
                    </div>
                    <div className="flex-1 min-w-0">
                        <div className="flex items-center gap-3 flex-wrap">
                            <h2 className="text-xl font-bold text-slate-800 dark:text-white">{product.name}</h2>
                            <span className={`inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium ${typeMeta.cls}`}>
                                <TypeIcon className="w-3 h-3" />
                                {t(typeMeta.label)}
                            </span>
                            <Badge active={product.is_active} label={product.is_active ? 'Active' : 'Inactive'} />
                        </div>
                        {product.description && (
                            <p className="text-sm text-slate-500 dark:text-slate-400 mt-2">{product.description}</p>
                        )}
                    </div>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Identification */}
                <FormSection title={t('Identification')} icon={Tag}>
                    <div className="divide-y divide-slate-100 dark:divide-slate-800">
                        <InfoRow icon={Tag} label="SKU">{product.sku}</InfoRow>
                        <InfoRow icon={Barcode} label="Barcode">
                            {product.barcode}
                            {product.barcode && product.barcode_type ? ` (${product.barcode_type})` : ''}
                        </InfoRow>
                        <InfoRow icon={Package} label="Category">{product.category?.name}</InfoRow>
                        <InfoRow icon={Tag} label="Brand">{product.brand?.name}</InfoRow>
                        <InfoRow icon={Layers} label="Unit">{product.unit?.name}</InfoRow>
                        <InfoRow icon={Tag} label="Supplier">{product.supplier?.name}</InfoRow>
                        <InfoRow icon={Tag} label="Supplier Product Code">{product.supplier_product_code}</InfoRow>
                    </div>
                </FormSection>

                {/* Pricing */}
                <FormSection title={t('Pricing')} icon={DollarSign}>
                    <div className="divide-y divide-slate-100 dark:divide-slate-800">
                        <InfoRow icon={DollarSign} label="Cost Price">
                            {product.cost_price ? formatCurrency(product.cost_price, currencyCode) : null}
                        </InfoRow>
                        <InfoRow icon={DollarSign} label="Weighted Avg Cost">
                            {product.weighted_average_cost ? formatCurrency(product.weighted_average_cost, currencyCode) : null}
                        </InfoRow>
                        <InfoRow icon={Percent} label="Retail Profit %">
                            {product.retail_profit_percent ? `${product.retail_profit_percent}%` : null}
                        </InfoRow>
                        <InfoRow icon={DollarSign} label="Retail Price">
                            {product.selling_price ? formatCurrency(product.selling_price, currencyCode) : null}
                        </InfoRow>
                        <InfoRow icon={Percent} label="Wholesale Profit %">
                            {product.wholesale_profit_percent ? `${product.wholesale_profit_percent}%` : null}
                        </InfoRow>
                        <InfoRow icon={DollarSign} label="Wholesale Price">
                            {product.wholesale_price ? formatCurrency(product.wholesale_price, currencyCode) : null}
                        </InfoRow>
                        <InfoRow icon={Percent} label="Tax Class">
                            {t(taxClassLabels[product.tax_class] || product.tax_class)}
                        </InfoRow>
                        <InfoRow icon={Percent} label="Tax Rate">
                            {product.tax_rate ? `${product.tax_rate.name} (${product.tax_rate.rate}%)` : t('None')}
                        </InfoRow>
                        <InfoRow icon={Percent} label="Tax Inclusive">
                            <Badge active={product.tax_inclusive} label={product.tax_inclusive ? 'Yes' : 'No'} />
                        </InfoRow>
                    </div>
                </FormSection>

                {/* Inventory & Stock */}
                <FormSection title={t('Inventory & Stock')} icon={Boxes}>
                    <div className="divide-y divide-slate-100 dark:divide-slate-800">
                        <InfoRow icon={ToggleLeft} label="Track Stock">
                            <Badge active={product.track_stock} label={product.track_stock ? 'Yes' : 'No'} />
                        </InfoRow>
                        {product.track_stock && (
                            <>
                                <InfoRow icon={Boxes} label="Current Stock">
                                    {product.master_product_stock ? formatAmount(product.master_product_stock.quantity) : '0'}
                                </InfoRow>
                                <InfoRow icon={Boxes} label="Opening Quantity">
                                    {product.opening_quantity ? formatAmount(product.opening_quantity) : '0'}
                                </InfoRow>
                                <InfoRow icon={AlertTriangle} label="Reorder Level">
                                    {product.reorder_level ? formatAmount(product.reorder_level) : null}
                                </InfoRow>
                                <InfoRow icon={Boxes} label="Reorder Quantity">
                                    {product.reorder_quantity ? formatAmount(product.reorder_quantity) : null}
                                </InfoRow>
                            </>
                        )}
                        <InfoRow icon={ToggleLeft} label="Lot / Batch Tracking">
                            <Badge active={product.lot_batch_tracking} label={product.lot_batch_tracking ? 'Yes' : 'No'} />
                        </InfoRow>
                        <InfoRow icon={ToggleLeft} label="Expiry Tracking">
                            <Badge active={product.expiry_tracking} label={product.expiry_tracking ? 'Yes' : 'No'} />
                        </InfoRow>
                        <InfoRow icon={ToggleLeft} label="Serial Tracking">
                            <Badge active={product.serial_tracking} label={product.serial_tracking ? 'Yes' : 'No'} />
                        </InfoRow>
                    </div>
                </FormSection>

                {/* Sales & Warranty */}
                <FormSection title={t('Sales & Warranty')} icon={ShieldCheck}>
                    <div className="divide-y divide-slate-100 dark:divide-slate-800">
                        <InfoRow icon={ToggleRight} label="Sellable in POS">
                            <Badge active={product.sellable_pos} label={product.sellable_pos ? 'Yes' : 'No'} />
                        </InfoRow>
                        <InfoRow icon={ToggleRight} label="Sellable Online">
                            <Badge active={product.sellable_online} label={product.sellable_online ? 'Yes' : 'No'} />
                        </InfoRow>
                        <InfoRow icon={ToggleRight} label="Fast Key">
                            <Badge active={product.fast_key} label={product.fast_key ? 'Yes' : 'No'} />
                        </InfoRow>
                        <InfoRow icon={AlertTriangle} label="Age Restriction">
                            {t(ageRestrictionLabels[product.age_restriction] || product.age_restriction)}
                        </InfoRow>
                        <InfoRow icon={ShieldCheck} label="Warranty Policy">
                            {product.warrantyPolicy?.name}
                        </InfoRow>
                    </div>
                </FormSection>
            </div>

            {/* Variants */}
            {product.has_variants && Array.isArray(product.variant_data) && product.variant_data.length > 0 && (
                <FormSection title={t('Product Variants')} icon={Layers}>
                    <div className="overflow-x-auto mt-4">
                        <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                            <thead className="bg-slate-50 dark:bg-slate-800/50">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Variant')}</th>
                                    <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('SKU')}</th>
                                    <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Barcode')}</th>
                                    <th className="px-3 py-2 text-end font-medium text-slate-500 dark:text-slate-400">{t('Retail Price')}</th>
                                    <th className="px-3 py-2 text-end font-medium text-slate-500 dark:text-slate-400">{t('Wholesale Price')}</th>
                                    <th className="px-3 py-2 text-end font-medium text-slate-500 dark:text-slate-400">{t('Stock')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                {product.variant_data.map((row, idx) => (
                                    <tr key={idx}>
                                        <td className="px-3 py-2 text-slate-700 dark:text-slate-300">
                                            {Array.isArray(row.attributes) ? row.attributes.map((c) => `${c.attrName}: ${c.value}`).join(', ') : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-slate-600 dark:text-slate-400 text-xs">{row.sku || '—'}</td>
                                        <td className="px-3 py-2 text-slate-600 dark:text-slate-400 text-xs">{row.barcode || '—'}</td>
                                        <td className="px-3 py-2 text-end text-slate-700 dark:text-slate-300">
                                            {row.retail_price ? formatCurrency(row.retail_price, currencyCode) : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-end text-slate-700 dark:text-slate-300">
                                            {row.wholesale_price ? formatCurrency(row.wholesale_price, currencyCode) : '—'}
                                        </td>
                                        <td className="px-3 py-2 text-end text-slate-700 dark:text-slate-300">
                                            {row.stock || '0'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </FormSection>
            )}
        </FormContainer>
    );
}
