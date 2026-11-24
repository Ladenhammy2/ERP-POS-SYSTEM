import React, { useState, useEffect, useMemo } from 'react';
import { useT } from '../../../../components/shared';
import {
    BarChart, ShoppingCart, CreditCard, Layers, Wallet, Receipt, Users, Truck,
    SlidersHorizontal, Package, PackagePlus, Boxes, ClipboardList, Scale, Lock, PackageX,
    TrendingUp, Percent,
} from 'lucide-react';
import SalesReportPage from './SalesReportPage';
import PurchasesReportPage from './PurchasesReportPage';
import BatchExpiryReportPage from './BatchExpiryReportPage';
import PurchasePaymentReportPage from './PurchasePaymentReportPage';
import SalePaymentReportPage from './SalePaymentReportPage';
import CustomerReportPage from './CustomerReportPage';
import SupplierReportPage from './SupplierReportPage';
import AdjustmentReportPage from './AdjustmentReportPage';
import ProductSaleReportPage from './ProductSaleReportPage';
import ProductTrendReportPage from './ProductTrendReportPage';
import ProductPurchaseReportPage from './ProductPurchaseReportPage';
import ProductReportPage from './ProductReportPage';
import StockReportPage from './StockReportPage';
import DeadStockReportPage from './DeadStockReportPage';
import ProfitLossReportPage from './ProfitLossReportPage';
import RegistryReportPage from './RegistryReportPage';
import TaxReportPage from './TaxReportPage';
import ReportPlaceholderPage from './ReportPlaceholderPage';

const TABS = [
    { key: 'sales', label: t('Sales Report'), icon: ShoppingCart, permission: 'pos_reports.sales' },
    { key: 'purchases', label: t('Purchases Report'), icon: CreditCard, permission: 'pos_reports.purchases' },
    { key: 'batch_expiry', label: t('Batch & Expiry'), icon: Layers, permission: 'pos_reports.batch_expiry' },
    { key: 'purchase_payment', label: t('Purchase Payment'), icon: Wallet, permission: 'pos_reports.purchase_payment' },
    { key: 'sale_payment', label: t('Sale Payment'), icon: Receipt, permission: 'pos_reports.sale_payment' },
    { key: 'customer', label: t('Customer'), icon: Users, permission: 'customers.reports' },
    { key: 'supplier', label: t('Supplier'), icon: Truck, permission: 'suppliers.reports' },
    { key: 'adjustment', label: t('Adjustment Report'), icon: SlidersHorizontal, permission: 'pos_reports.adjustment' },
    { key: 'product_sale', label: t('Product Sale Report'), icon: Package, permission: 'pos_reports.product_sale' },
    { key: 'product_trend', label: t('Trending Products'), icon: TrendingUp, permission: 'pos_reports.product_trend' },
    { key: 'product_purchase', label: t('Product Purchase Report'), icon: PackagePlus, permission: 'pos_reports.product_purchase' },
    { key: 'product', label: t('Product Report'), icon: ClipboardList, permission: 'pos_reports.product' },
    { key: 'stock', label: t('Stock Report'), icon: Boxes, permission: 'pos_reports.stock' },
    { key: 'dead_stock', label: t('Dead Stock'), icon: PackageX, permission: 'pos_reports.dead_stock' },
    { key: 'profit_loss', label: t('Profit & Loss'), icon: Scale, permission: 'pos_reports.profit_loss' },
    { key: 'tax', label: t('Tax Report'), icon: Percent, permission: 'pos_reports.tax' },
    { key: 'registry', label: t('Registry Report'), icon: Lock, permission: 'pos_reports.registry' },
];

export default function PosReportsTabbedPage({ initialTab = 'sales', onViewCustomer, onViewSupplier, permissions = [] }) {
    const t = useT();
    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    const [activeTab, setActiveTab] = useState(() => {
        try {
            const saved = localStorage.getItem('pos_reports_active_tab');
            const validKeys = visibleTabs.map((t) => t.key);
            if (saved && validKeys.includes(saved)) return saved;
        } catch (e) {}
        return visibleTabs[0]?.key || initialTab;
    });

    useEffect(() => {
        try {
            localStorage.setItem('pos_reports_active_tab', activeTab);
        } catch (e) {}
    }, [activeTab]);

    // If the active tab is no longer visible (permissions changed), switch to the first visible tab.
    useEffect(() => {
        if (visibleTabs.length > 0 && !visibleTabs.some((t) => t.key === activeTab)) {
            setActiveTab(visibleTabs[0].key);
        }
    }, [visibleTabs, activeTab]);

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <BarChart className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('POS Reports')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View and export sales, purchases, payment, and inventory reports.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {visibleTabs.map((tab) => {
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

            {activeTab === 'sales' && <SalesReportPage permissions={permissions} />}
            {activeTab === 'purchases' && <PurchasesReportPage permissions={permissions} />}
            {activeTab === 'batch_expiry' && <BatchExpiryReportPage permissions={permissions} />}
            {activeTab === 'purchase_payment' && <PurchasePaymentReportPage permissions={permissions} />}
            {activeTab === 'sale_payment' && <SalePaymentReportPage permissions={permissions} />}
            {activeTab === 'customer' && <CustomerReportPage onViewCustomer={onViewCustomer} permissions={permissions} />}
            {activeTab === 'supplier' && <SupplierReportPage onViewSupplier={onViewSupplier} permissions={permissions} />}
            {activeTab === 'adjustment' && <AdjustmentReportPage permissions={permissions} />}
            {activeTab === 'product_sale' && <ProductSaleReportPage permissions={permissions} />}
            {activeTab === 'product_trend' && <ProductTrendReportPage permissions={permissions} />}
            {activeTab === 'product_purchase' && <ProductPurchaseReportPage permissions={permissions} />}
            {activeTab === 'product' && <ProductReportPage permissions={permissions} />}
            {activeTab === 'stock' && <StockReportPage permissions={permissions} />}
            {activeTab === 'dead_stock' && <DeadStockReportPage permissions={permissions} />}
            {activeTab === 'profit_loss' && <ProfitLossReportPage permissions={permissions} />}
            {activeTab === 'tax' && <TaxReportPage permissions={permissions} />}
            {activeTab === 'registry' && <RegistryReportPage permissions={permissions} />}
        </div>
    );
}
