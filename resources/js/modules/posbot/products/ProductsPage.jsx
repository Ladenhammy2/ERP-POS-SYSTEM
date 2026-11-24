import React, { useState, useMemo } from 'react';
import { useT } from '../../../components/shared';
import { Plus, Package, FolderTree, Tag, Layers, Ruler, ShieldCheck, Upload, PackageOpen, Percent } from 'lucide-react';
import AllProductsPage from './AllProductsPage';
import ProductCategoryPage from './ProductCategoryPage';
import ProductBrandPage from './ProductBrandPage';
import ProductVariationPage from './ProductVariationPage';
import ProductUnitsPage from './ProductUnitsPage';
import ProductWarrantyPage from './ProductWarrantyPage';
import TaxRatesPage from './TaxRatesPage';
import ImportProductPage from './ImportProductPage';
import ImportOpeningStockPage from './ImportOpeningStockPage';

const TABS = [
    { key: 'all', label: t('All Products'), icon: Package, permission: 'products.manage' },
    { key: 'category', label: t('Categories'), icon: FolderTree, permission: 'product_categories.manage' },
    { key: 'brand', label: t('Brands'), icon: Tag, permission: 'product_brands.manage' },
    { key: 'variation', label: t('Variations'), icon: Layers, permission: 'product_variations.manage' },
    { key: 'units', label: t('Units'), icon: Ruler, permission: 'product_units.manage' },
    { key: 'warranty', label: t('Warranties'), icon: ShieldCheck, permission: 'product_warranties.manage' },
    { key: 'tax', label: t('Tax Rates'), icon: Percent, permission: 'tax_rates.manage' },
    { key: 'import', label: t('Import Products'), icon: Upload, permission: 'products.import' },
    { key: 'import_stock', label: t('Import Opening Stock'), icon: PackageOpen, permission: 'products.import_opening_stock' },
];

const canCreateProducts = (permissions) => permissions.includes('products.create');

export default function ProductsPage({ initialTab = 'all', onAdd, onEdit, onView, onOpeningStock, onStockMovement, permissions = [] }) {
    const t = useT();
    const [activeTab, setActiveTab] = useState(initialTab);

    const tabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Products')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage your product inventory, categories, brands, and more.')}</p>
                </div>
                {activeTab === 'all' && onAdd && canCreateProducts(permissions) && (
                    <button
                        onClick={onAdd}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        <Plus className="w-4 h-4" />
                        {t('Add Product')}
                    </button>
                )}
            </div>

            {/* Tabs */}
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {tabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {/* Tab Content */}
            {activeTab === 'all' && (
                <AllProductsPage
                    onAdd={onAdd}
                    onEdit={onEdit}
                    onView={onView}
                    onOpeningStock={onOpeningStock}
                    onStockMovement={onStockMovement}
                    permissions={permissions}
                />
            )}
            {activeTab === 'category' && <ProductCategoryPage permissions={permissions} />}
            {activeTab === 'brand' && <ProductBrandPage permissions={permissions} />}
            {activeTab === 'variation' && <ProductVariationPage permissions={permissions} />}
            {activeTab === 'units' && <ProductUnitsPage permissions={permissions} />}
            {activeTab === 'warranty' && <ProductWarrantyPage permissions={permissions} />}
            {activeTab === 'tax' && <TaxRatesPage permissions={permissions} />}
            {activeTab === 'import' && <ImportProductPage permissions={permissions} />}
            {activeTab === 'import_stock' && <ImportOpeningStockPage permissions={permissions} />}
        </div>
    );
}
