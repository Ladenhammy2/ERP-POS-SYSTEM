/**
 * documentationContent.js — user-guide content for the Documentation page.
 *
 * The text lives in resources/data/documentation.json — outside resources/js
 * so the deploy bundle ships it and the AI Assistant's documentation tools
 * read the SAME source of truth. This file only resolves what JSON cannot
 * carry: lucide icon components (by name) and bundled screenshots (by path).
 *
 * Screenshot regen: node scripts/docs-screenshot*.mjs — see the JSON's
 * sibling docs/<topic>/ folders; bullet labels reference the numbered badges.
 */
import {
    LayoutDashboard, Filter, CalendarDays, ShoppingCart, Package,
    BarChart, Users, Truck, Receipt, ClipboardList, AlertTriangle, Clock,
    ArrowUpDown, ListChecks, ListOrdered, Menu, Plus, SlidersHorizontal,
    Tags, Trash2, Percent, PackageOpen, Boxes, Store, Save,
    Hash, Calendar, GitBranch, FileText, DollarSign,
    Printer, Eye, Settings2, Barcode, Pencil,
    FolderTree, Award, Palette, Scale, ShieldCheck, Upload,
    FileSpreadsheet, Layers, CreditCard, Undo2,
    Calculator, Banknote, Search, PackageCheck, Inbox, PackagePlus, ShoppingBag,
    ArrowLeftRight, Wallet, RotateCcw, XCircle, CheckCircle, MapPin, Landmark,
    PackageX,
} from 'lucide-react';
import posFull from './pos/00-full.png';
import posFilters from './pos/01-filters.png';
import posToday from './pos/02-today-kpis.png';
import posSales from './pos/03-sales-kpis.png';
import posPurchases from './pos/04-purchases-kpis.png';
import posTrend from './pos/05-sales-trend.png';
import posCustomers from './pos/06-top-customers.png';
import posSuppliers from './pos/07-top-suppliers.png';
import posRecentSales from './pos/08-recent-sales.png';
import posRecentPurchases from './pos/09-recent-purchases.png';
import posReorder from './pos/10-reorder-alerts.png';
import posExpiry from './pos/11-expiry-alerts.png';
import prodFull from './products/00-full.png';
import prodHeader from './products/01-header.png';
import prodTabs from './products/02-tabs.png';
import prodInnerHeader from './products/03-inner-header.png';
import prodFilters from './products/04-filters.png';
import prodToolbar from './products/05-toolbar.png';
import prodTable from './products/06-table.png';
import prodActions from './products/07-actions-menu.png';
import prodColumns from './products/08-columns-menu.png';
import prodPagination from './products/09-pagination.png';
import prodDelete from './products/10-delete-modal.png';
import cpBasic from './create-product/s1.png';
import cpPricing from './create-product/s2.png';
import cpInventory from './create-product/s3.png';
import cpVariants from './create-product/s4.png';
import cpPos from './create-product/s5.png';
import cpSupplier from './create-product/s6.png';
import cpFooter from './create-product/s7.png';
import osHeader from './opening-stock/s1.png';
import osLines from './opening-stock/s2.png';
import osNotesSummary from './opening-stock/s3.png';
import osActions from './opening-stock/s4.png';
import osExpiredModal from './opening-stock/s5-expired-modal.png';
import plHeader from './print-labels/s1.png';
import plProducts from './print-labels/s2.png';
import plOptions from './print-labels/s3.png';
import plLayout from './print-labels/s4.png';
import plPreview from './print-labels/s5.png';
import plPresets from './print-labels/s6.png';
import plPresetForm from './print-labels/s7.png';
import pdCatList from './product-details/cat-list.png';
import pdCatForm from './product-details/cat-form.png';
import pdCatDelete from './product-details/cat-delete.png';
import pdBrandList from './product-details/brand-list.png';
import pdBrandForm from './product-details/brand-form.png';
import pdBrandDelete from './product-details/brand-delete.png';
import pdVarList from './product-details/var-list.png';
import pdVarForm from './product-details/var-form.png';
import pdVarDelete from './product-details/var-delete.png';
import pdUnitList from './product-details/unit-list.png';
import pdUnitForm from './product-details/unit-form.png';
import pdUnitDelete from './product-details/unit-delete.png';
import pdWarList from './product-details/war-list.png';
import pdWarForm from './product-details/war-form.png';
import pdWarDelete from './product-details/war-delete.png';
import pdTaxList from './product-details/tax-list.png';
import pdTaxForm from './product-details/tax-form.png';
import pdTaxDelete from './product-details/tax-delete.png';
import pdImportPage from './product-details/import-page.png';
import pdImportResults from './product-details/import-results.png';
import slList from './sales/s-list.png';
import slActions from './sales/s-actions.png';
import slPayment from './sales/s-payment.png';
import slPayments from './sales/s-payments.png';
import slDelete from './sales/s-delete.png';
import csMeta from './sales/cs-meta.png';
import csLines from './sales/cs-lines.png';
import csItemModal from './sales/cs-itemmodal.png';
import csDiscountTax from './sales/cs-discount-tax.png';
import csShipping from './sales/cs-shipping.png';
import csNotesPay from './sales/cs-notes-pay.png';
import csSummary from './sales/cs-summary.png';
import drList from './sales/d-list.png';
import drActions from './sales/d-actions.png';
import cdMeta from './sales/cd-meta.png';
import cdLines from './sales/cd-lines.png';
import cdTail from './sales/cd-tail.png';
import pfList from './sales/pf-list.png';
import pfActions from './sales/pf-actions.png';
import cpfMeta from './sales/cpf-meta.png';
import cpfLines from './sales/cpf-lines.png';
import cpfTerms from './sales/cpf-terms.png';
import cpfSummary from './sales/cpf-summary.png';
import qList from './sales/q-list.png';
import qActions from './sales/q-actions.png';
import cqMeta from './sales/cq-meta.png';
import cqLines from './sales/cq-lines.png';
import cqTerms from './sales/cq-terms.png';
import cqSummary from './sales/cq-summary.png';
import rtList from './sales/r-list.png';
import rtView from './sales/r-view.png';
import rtSearch from './sales/r-search.png';
import rtMeta from './sales/r-meta.png';
import rtItems from './sales/r-items.png';
import rtRefund from './sales/r-refund.png';
import poList from './purchases/po-list.png';
import poActions from './purchases/po-actions.png';
import poViewModal from './purchases/po-view-modal.png';
import poDelete from './purchases/po-delete.png';
import poView from './purchases/po-view.png';
import cpoMeta from './purchases/cpo-meta.png';
import cpoLines from './purchases/cpo-lines.png';
import cpoTerms from './purchases/cpo-terms.png';
import cpoShipping from './purchases/cpo-shipping.png';
import cpoTail from './purchases/cpo-tail.png';
import rcPicker from './purchases/rc-picker.png';
import rcGrid from './purchases/rc-grid.png';
import rcTerms from './purchases/rc-terms.png';
import rcNotes from './purchases/rc-notes.png';
import rcPay from './purchases/rc-pay.png';
import rcSummary from './purchases/rc-summary.png';
import cpList from './purchases/cp-list.png';
import cpActions from './purchases/cp-actions.png';
import cpPayment from './purchases/cp-payment.png';
import cpPayments from './purchases/cp-payments.png';
import cpViewModal from './purchases/cp-view-modal.png';
import cpDelete from './purchases/cp-delete.png';
import cvPage from './purchases/cv-page.png';
import grnList from './purchases/grn-list.png';
import grnView from './purchases/grn-view.png';
import stList from './stock-transfers/st-list.png';
import stActions from './stock-transfers/st-actions.png';
import stReceive from './stock-transfers/st-receive.png';
import stCancel from './stock-transfers/st-cancel.png';
import stDelete from './stock-transfers/st-delete.png';
import stView from './stock-transfers/st-view.png';
import cstMeta from './stock-transfers/cst-meta.png';
import cstLines from './stock-transfers/cst-lines.png';
import cstTail from './stock-transfers/cst-tail.png';
import saList from './stock-adjustments/sa-list.png';
import saActions from './stock-adjustments/sa-actions.png';
import saPost from './stock-adjustments/sa-post.png';
import saDelete from './stock-adjustments/sa-delete.png';
import saView from './stock-adjustments/sa-view.png';
import csaMeta from './stock-adjustments/csa-meta.png';
import csaLines from './stock-adjustments/csa-lines.png';
import csaTail from './stock-adjustments/csa-tail.png';
import expList from './expenses/exp-list.png';
import expActions from './expenses/exp-actions.png';
import expPayment from './expenses/exp-payment.png';
import expPayments from './expenses/exp-payments.png';
import expCancel from './expenses/exp-cancel.png';
import expReject from './expenses/exp-reject.png';
import ceForm from './expenses/ce-form.png';
import ceAmount from './expenses/ce-amount.png';
import expView from './expenses/exp-view.png';
import catsList from './expenses/cats-list.png';
import catsModal from './expenses/cats-modal.png';
import supList from './suppliers/sup-list.png';
import supActions from './suppliers/sup-actions.png';
import supDelete from './suppliers/sup-delete.png';
import csupInfo from './suppliers/csup-info.png';
import csupContact from './suppliers/csup-contact.png';
import csupFin from './suppliers/csup-fin.png';
import supImport from './suppliers/sup-import.png';
import supImportResults from './suppliers/sup-import-results.png';
import custList from './customers/cust-list.png';
import custActions from './customers/cust-actions.png';
import custDelete from './customers/cust-delete.png';
import ccustInfo from './customers/ccust-info.png';
import ccustContact from './customers/ccust-contact.png';
import ccustFin from './customers/ccust-fin.png';
import custImport from './customers/cust-import.png';
import custImportResults from './customers/cust-import-results.png';
import rbPage from './recycle-bin/rb-page.png';
import rbRestore from './recycle-bin/rb-restore.png';
import rbDelete from './recycle-bin/rb-delete.png';
import rbExpenses from './recycle-bin/rb-expenses.png';
import repShell from './reports/rep-shell.png';
import repSalesTop from './reports/rep-sales-top.png';
import repSalesBottom from './reports/rep-sales-bottom.png';
import repPurchasesTop from './reports/rep-purchases-top.png';
import repPurchasesBottom from './reports/rep-purchases-bottom.png';
import repBatchTop from './reports/rep-batch-top.png';
import repBatchBottom from './reports/rep-batch-bottom.png';
import repPurchasepayTop from './reports/rep-purchasepay-top.png';
import repPurchasepayBottom from './reports/rep-purchasepay-bottom.png';
import repSalepayTop from './reports/rep-salepay-top.png';
import repSalepayBottom from './reports/rep-salepay-bottom.png';
import repCustomerTop from './reports/rep-customer-top.png';
import repCustomerBottom from './reports/rep-customer-bottom.png';
import repSupplierTop from './reports/rep-supplier-top.png';
import repSupplierBottom from './reports/rep-supplier-bottom.png';
import repAdjustmentTop from './reports/rep-adjustment-top.png';
import repAdjustmentBottom from './reports/rep-adjustment-bottom.png';
import repProdsaleTop from './reports/rep-prodsale-top.png';
import repProdsaleBottom from './reports/rep-prodsale-bottom.png';
import repTrendTop from './reports/rep-trend-top.png';
import repTrendBottom from './reports/rep-trend-bottom.png';
import repProdpurchaseTop from './reports/rep-prodpurchase-top.png';
import repProdpurchaseBottom from './reports/rep-prodpurchase-bottom.png';
import repProductTop from './reports/rep-product-top.png';
import repProductBottom from './reports/rep-product-bottom.png';
import repStockTop from './reports/rep-stock-top.png';
import repStockBottom from './reports/rep-stock-bottom.png';
import repDeadstockTop from './reports/rep-deadstock-top.png';
import repDeadstockBottom from './reports/rep-deadstock-bottom.png';
import repPlTop from './reports/rep-pl-top.png';
import repPlStatement from './reports/rep-pl-statement.png';
import repPlTables from './reports/rep-pl-tables.png';
import repTaxTop from './reports/rep-tax-top.png';
import repTaxBottom from './reports/rep-tax-bottom.png';
import repRegistryTop from './reports/rep-registry-top.png';
import repRegistryBottom from './reports/rep-registry-bottom.png';

import DOC_DATA from '../../../../data/documentation.json';

const DOC_ICONS = {
    "LayoutDashboard": LayoutDashboard,
    "Filter": Filter,
    "CalendarDays": CalendarDays,
    "ShoppingCart": ShoppingCart,
    "Package": Package,
    "BarChart": BarChart,
    "Users": Users,
    "Truck": Truck,
    "Receipt": Receipt,
    "ClipboardList": ClipboardList,
    "AlertTriangle": AlertTriangle,
    "Clock": Clock,
    "ArrowUpDown": ArrowUpDown,
    "ListChecks": ListChecks,
    "ListOrdered": ListOrdered,
    "Menu": Menu,
    "Plus": Plus,
    "SlidersHorizontal": SlidersHorizontal,
    "Tags": Tags,
    "Trash2": Trash2,
    "Percent": Percent,
    "PackageOpen": PackageOpen,
    "Boxes": Boxes,
    "Store": Store,
    "Save": Save,
    "Hash": Hash,
    "Calendar": Calendar,
    "GitBranch": GitBranch,
    "FileText": FileText,
    "DollarSign": DollarSign,
    "Printer": Printer,
    "Eye": Eye,
    "Settings2": Settings2,
    "Barcode": Barcode,
    "Pencil": Pencil,
    "FolderTree": FolderTree,
    "Award": Award,
    "Palette": Palette,
    "Scale": Scale,
    "ShieldCheck": ShieldCheck,
    "Upload": Upload,
    "FileSpreadsheet": FileSpreadsheet,
    "Layers": Layers,
    "CreditCard": CreditCard,
    "Undo2": Undo2,
    "Calculator": Calculator,
    "Banknote": Banknote,
    "Search": Search,
    "PackageCheck": PackageCheck,
    "Inbox": Inbox,
    "PackagePlus": PackagePlus,
    "ShoppingBag": ShoppingBag,
    "ArrowLeftRight": ArrowLeftRight,
    "Wallet": Wallet,
    "RotateCcw": RotateCcw,
    "XCircle": XCircle,
    "CheckCircle": CheckCircle,
    "MapPin": MapPin,
    "Landmark": Landmark,
    "PackageX": PackageX,
};

const DOC_IMAGES = {
    "pos/00-full.png": posFull,
    "pos/01-filters.png": posFilters,
    "pos/02-today-kpis.png": posToday,
    "pos/03-sales-kpis.png": posSales,
    "pos/04-purchases-kpis.png": posPurchases,
    "pos/05-sales-trend.png": posTrend,
    "pos/06-top-customers.png": posCustomers,
    "pos/07-top-suppliers.png": posSuppliers,
    "pos/08-recent-sales.png": posRecentSales,
    "pos/09-recent-purchases.png": posRecentPurchases,
    "pos/10-reorder-alerts.png": posReorder,
    "pos/11-expiry-alerts.png": posExpiry,
    "products/00-full.png": prodFull,
    "products/01-header.png": prodHeader,
    "products/02-tabs.png": prodTabs,
    "products/03-inner-header.png": prodInnerHeader,
    "products/04-filters.png": prodFilters,
    "products/05-toolbar.png": prodToolbar,
    "products/06-table.png": prodTable,
    "products/07-actions-menu.png": prodActions,
    "products/08-columns-menu.png": prodColumns,
    "products/09-pagination.png": prodPagination,
    "products/10-delete-modal.png": prodDelete,
    "create-product/s1.png": cpBasic,
    "create-product/s2.png": cpPricing,
    "create-product/s3.png": cpInventory,
    "create-product/s4.png": cpVariants,
    "create-product/s5.png": cpPos,
    "create-product/s6.png": cpSupplier,
    "create-product/s7.png": cpFooter,
    "opening-stock/s1.png": osHeader,
    "opening-stock/s2.png": osLines,
    "opening-stock/s3.png": osNotesSummary,
    "opening-stock/s4.png": osActions,
    "opening-stock/s5-expired-modal.png": osExpiredModal,
    "print-labels/s1.png": plHeader,
    "print-labels/s2.png": plProducts,
    "print-labels/s3.png": plOptions,
    "print-labels/s4.png": plLayout,
    "print-labels/s5.png": plPreview,
    "print-labels/s6.png": plPresets,
    "print-labels/s7.png": plPresetForm,
    "product-details/cat-list.png": pdCatList,
    "product-details/cat-form.png": pdCatForm,
    "product-details/cat-delete.png": pdCatDelete,
    "product-details/brand-list.png": pdBrandList,
    "product-details/brand-form.png": pdBrandForm,
    "product-details/brand-delete.png": pdBrandDelete,
    "product-details/var-list.png": pdVarList,
    "product-details/var-form.png": pdVarForm,
    "product-details/var-delete.png": pdVarDelete,
    "product-details/unit-list.png": pdUnitList,
    "product-details/unit-form.png": pdUnitForm,
    "product-details/unit-delete.png": pdUnitDelete,
    "product-details/war-list.png": pdWarList,
    "product-details/war-form.png": pdWarForm,
    "product-details/war-delete.png": pdWarDelete,
    "product-details/tax-list.png": pdTaxList,
    "product-details/tax-form.png": pdTaxForm,
    "product-details/tax-delete.png": pdTaxDelete,
    "product-details/import-page.png": pdImportPage,
    "product-details/import-results.png": pdImportResults,
    "sales/s-list.png": slList,
    "sales/s-actions.png": slActions,
    "sales/s-payment.png": slPayment,
    "sales/s-payments.png": slPayments,
    "sales/s-delete.png": slDelete,
    "sales/cs-meta.png": csMeta,
    "sales/cs-lines.png": csLines,
    "sales/cs-itemmodal.png": csItemModal,
    "sales/cs-discount-tax.png": csDiscountTax,
    "sales/cs-shipping.png": csShipping,
    "sales/cs-notes-pay.png": csNotesPay,
    "sales/cs-summary.png": csSummary,
    "sales/d-list.png": drList,
    "sales/d-actions.png": drActions,
    "sales/cd-meta.png": cdMeta,
    "sales/cd-lines.png": cdLines,
    "sales/cd-tail.png": cdTail,
    "sales/pf-list.png": pfList,
    "sales/pf-actions.png": pfActions,
    "sales/cpf-meta.png": cpfMeta,
    "sales/cpf-lines.png": cpfLines,
    "sales/cpf-terms.png": cpfTerms,
    "sales/cpf-summary.png": cpfSummary,
    "sales/q-list.png": qList,
    "sales/q-actions.png": qActions,
    "sales/cq-meta.png": cqMeta,
    "sales/cq-lines.png": cqLines,
    "sales/cq-terms.png": cqTerms,
    "sales/cq-summary.png": cqSummary,
    "sales/r-list.png": rtList,
    "sales/r-view.png": rtView,
    "sales/r-search.png": rtSearch,
    "sales/r-meta.png": rtMeta,
    "sales/r-items.png": rtItems,
    "sales/r-refund.png": rtRefund,
    "purchases/po-list.png": poList,
    "purchases/po-actions.png": poActions,
    "purchases/po-view-modal.png": poViewModal,
    "purchases/po-delete.png": poDelete,
    "purchases/po-view.png": poView,
    "purchases/cpo-meta.png": cpoMeta,
    "purchases/cpo-lines.png": cpoLines,
    "purchases/cpo-terms.png": cpoTerms,
    "purchases/cpo-shipping.png": cpoShipping,
    "purchases/cpo-tail.png": cpoTail,
    "purchases/rc-picker.png": rcPicker,
    "purchases/rc-grid.png": rcGrid,
    "purchases/rc-terms.png": rcTerms,
    "purchases/rc-notes.png": rcNotes,
    "purchases/rc-pay.png": rcPay,
    "purchases/rc-summary.png": rcSummary,
    "purchases/cp-list.png": cpList,
    "purchases/cp-actions.png": cpActions,
    "purchases/cp-payment.png": cpPayment,
    "purchases/cp-payments.png": cpPayments,
    "purchases/cp-view-modal.png": cpViewModal,
    "purchases/cp-delete.png": cpDelete,
    "purchases/cv-page.png": cvPage,
    "purchases/grn-list.png": grnList,
    "purchases/grn-view.png": grnView,
    "stock-transfers/st-list.png": stList,
    "stock-transfers/st-actions.png": stActions,
    "stock-transfers/st-receive.png": stReceive,
    "stock-transfers/st-cancel.png": stCancel,
    "stock-transfers/st-delete.png": stDelete,
    "stock-transfers/st-view.png": stView,
    "stock-transfers/cst-meta.png": cstMeta,
    "stock-transfers/cst-lines.png": cstLines,
    "stock-transfers/cst-tail.png": cstTail,
    "stock-adjustments/sa-list.png": saList,
    "stock-adjustments/sa-actions.png": saActions,
    "stock-adjustments/sa-post.png": saPost,
    "stock-adjustments/sa-delete.png": saDelete,
    "stock-adjustments/sa-view.png": saView,
    "stock-adjustments/csa-meta.png": csaMeta,
    "stock-adjustments/csa-lines.png": csaLines,
    "stock-adjustments/csa-tail.png": csaTail,
    "expenses/exp-list.png": expList,
    "expenses/exp-actions.png": expActions,
    "expenses/exp-payment.png": expPayment,
    "expenses/exp-payments.png": expPayments,
    "expenses/exp-cancel.png": expCancel,
    "expenses/exp-reject.png": expReject,
    "expenses/ce-form.png": ceForm,
    "expenses/ce-amount.png": ceAmount,
    "expenses/exp-view.png": expView,
    "expenses/cats-list.png": catsList,
    "expenses/cats-modal.png": catsModal,
    "suppliers/sup-list.png": supList,
    "suppliers/sup-actions.png": supActions,
    "suppliers/sup-delete.png": supDelete,
    "suppliers/csup-info.png": csupInfo,
    "suppliers/csup-contact.png": csupContact,
    "suppliers/csup-fin.png": csupFin,
    "suppliers/sup-import.png": supImport,
    "suppliers/sup-import-results.png": supImportResults,
    "customers/cust-list.png": custList,
    "customers/cust-actions.png": custActions,
    "customers/cust-delete.png": custDelete,
    "customers/ccust-info.png": ccustInfo,
    "customers/ccust-contact.png": ccustContact,
    "customers/ccust-fin.png": ccustFin,
    "customers/cust-import.png": custImport,
    "customers/cust-import-results.png": custImportResults,
    "recycle-bin/rb-page.png": rbPage,
    "recycle-bin/rb-restore.png": rbRestore,
    "recycle-bin/rb-delete.png": rbDelete,
    "recycle-bin/rb-expenses.png": rbExpenses,
    "reports/rep-shell.png": repShell,
    "reports/rep-sales-top.png": repSalesTop,
    "reports/rep-sales-bottom.png": repSalesBottom,
    "reports/rep-purchases-top.png": repPurchasesTop,
    "reports/rep-purchases-bottom.png": repPurchasesBottom,
    "reports/rep-batch-top.png": repBatchTop,
    "reports/rep-batch-bottom.png": repBatchBottom,
    "reports/rep-purchasepay-top.png": repPurchasepayTop,
    "reports/rep-purchasepay-bottom.png": repPurchasepayBottom,
    "reports/rep-salepay-top.png": repSalepayTop,
    "reports/rep-salepay-bottom.png": repSalepayBottom,
    "reports/rep-customer-top.png": repCustomerTop,
    "reports/rep-customer-bottom.png": repCustomerBottom,
    "reports/rep-supplier-top.png": repSupplierTop,
    "reports/rep-supplier-bottom.png": repSupplierBottom,
    "reports/rep-adjustment-top.png": repAdjustmentTop,
    "reports/rep-adjustment-bottom.png": repAdjustmentBottom,
    "reports/rep-prodsale-top.png": repProdsaleTop,
    "reports/rep-prodsale-bottom.png": repProdsaleBottom,
    "reports/rep-trend-top.png": repTrendTop,
    "reports/rep-trend-bottom.png": repTrendBottom,
    "reports/rep-prodpurchase-top.png": repProdpurchaseTop,
    "reports/rep-prodpurchase-bottom.png": repProdpurchaseBottom,
    "reports/rep-product-top.png": repProductTop,
    "reports/rep-product-bottom.png": repProductBottom,
    "reports/rep-stock-top.png": repStockTop,
    "reports/rep-stock-bottom.png": repStockBottom,
    "reports/rep-deadstock-top.png": repDeadstockTop,
    "reports/rep-deadstock-bottom.png": repDeadstockBottom,
    "reports/rep-pl-top.png": repPlTop,
    "reports/rep-pl-statement.png": repPlStatement,
    "reports/rep-pl-tables.png": repPlTables,
    "reports/rep-tax-top.png": repTaxTop,
    "reports/rep-tax-bottom.png": repTaxBottom,
    "reports/rep-registry-top.png": repRegistryTop,
    "reports/rep-registry-bottom.png": repRegistryBottom,
};

const resolveSection = (s) => ({
    ...s,
    icon: s.icon ? DOC_ICONS[s.icon] : undefined,
    image: s.image ? DOC_IMAGES[s.image] : undefined,
});

export const DOC_TOPICS = DOC_DATA.map((t) => ({
    ...t,
    icon: t.icon ? DOC_ICONS[t.icon] : undefined,
    hero: t.hero ? { ...t.hero, image: t.hero.image ? DOC_IMAGES[t.hero.image] : undefined } : t.hero,
    sections: (t.sections || []).map(resolveSection),
}));
