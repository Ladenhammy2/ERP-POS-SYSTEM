/**
 * documentationContent.js — user-guide content for the Documentation page.
 *
 * Each topic is a screen in the app. Sections explain one card/widget of the
 * screen, paired with an annotated screenshot (rose highlight = the area
 * being explained). Screenshots live beside this file under `docs/<topic>/`
 * and are regenerated with `node scripts/docs-screenshot.mjs` (POS Dashboard),
 * `node scripts/docs-screenshot-products.mjs` (All Products), or
 * `node scripts/docs-screenshot-create-product.mjs` (Create Product — fields
 * carry numbered badges 1–36; bullet labels reference them), or
 * `node scripts/docs-screenshot-opening-stock.mjs` (Opening Stock — badges 1–26),
 * `node scripts/docs-screenshot-print-labels.mjs` (Print Labels — badges 1–41),
 * `node scripts/docs-screenshot-product-details.mjs` (Product Details — badges restart per page),
 * or `node scripts/docs-screenshot-sales.mjs` (Sales — badges restart per page).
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

export const DOC_TOPICS = [
    {
        id: 'pos-dashboard',
        nav: 'POS Dashboard',
        title: 'POS Dashboard',
        tagline: 'Sales, purchases, and expense overview',
        menuPath: 'POS → POS Dashboard',
        icon: LayoutDashboard,
        intro:
            'The POS Dashboard is the first screen you see for a business — a live snapshot of how sales, ' +
            'purchases, and stock are doing right now. Every figure is scoped to the company and branch ' +
            'you pick in the filters, money is shown in your company\u2019s currency and precision, and ' +
            '\u201Ctoday\u201D means today in your company\u2019s timezone. The page refreshes itself automatically, ' +
            'so numbers update as sales are rung up and goods are received — no reload needed.',
        hero: {
            image: posFull,
            caption: 'The full POS Dashboard: filters on top, KPI card groups, charts, then the activity tables and stock alerts.',
        },
        sections: [
            {
                id: 'filters',
                title: 'Page Filters',
                icon: Filter,
                image: posFilters,
                caption: 'The Filters strip — Company, Branch, and Date Range — controls every card and table below it.',
                intro:
                    'The filter strip at the top decides which data the whole page shows. Every card, chart, ' +
                    'and table answers to these three controls.',
                bullets: [
                    { label: 'Company', text: 'Pick which business you are looking at. It lists every company your account belongs to; with a single company it comes pre-selected.' },
                    { label: 'Branch', text: '\u201CAll Branches\u201D combines every branch you can access into one view. Choose a single branch to focus every figure on that location.' },
                    { label: 'Date Range', text: 'Limit the page to a period — today, this week, last month, or any custom range. It narrows the Sales and Purchases cards and the Recent tables. The \u201CToday\u2019s Overview\u201D row switches to show totals for your chosen period.' },
                    { label: 'Clear all', text: 'Appears whenever a filter is active — resets everything to the default all-branches, all-dates view.' },
                    { label: 'Filters badge & chevron', text: 'The number on the Filters heading counts active filters so you can tell at a glance that a view is narrowed. The chevron collapses the strip to reclaim space.' },
                ],
                tip: 'Your last filter choices are remembered on this device, so the dashboard comes back exactly how you left it.',
            },
            {
                id: 'today-overview',
                title: "Today's Overview — KPI Cards",
                icon: CalendarDays,
                image: posToday,
                caption: "Today's Overview: net sales, collections, credit, and today's purchasing — all live.",
                intro:
                    'Four cards answering \u201Chow is today going?\u201D — always in your company\u2019s timezone and ' +
                    'up to the minute.',
                bullets: [
                    { label: "Today's Sales", text: 'Net value sold today: gross sales minus today\u2019s returns. Hover the card to see the gross figure and what was returned. The line underneath counts today\u2019s transactions.' },
                    { label: "Today's Paid Sales", text: 'Money actually collected from today\u2019s sales — cash, bank, and other tenders combined.' },
                    { label: "Today's Credit Sales", text: 'The part of today\u2019s sales customers still owe — sold now, payment later.' },
                    { label: "Today's Purchases", text: 'Value of stock received today against purchase orders, with the order count underneath.' },
                ],
                tip: 'Set a Date Range in the filters and this row becomes a period summary — the card labels drop the \u201CToday\u2019s\u201D prefix and total up your chosen days instead.',
            },
            {
                id: 'sales-kpis',
                title: 'Sales — KPI Cards',
                icon: ShoppingCart,
                image: posSales,
                caption: 'The Sales card group: money coming in from customers for the selected period.',
                intro:
                    'The money coming in from customers — for your chosen date range, or all recorded ' +
                    'history when no range is set. Cancelled and draft sales never count.',
                bullets: [
                    { label: 'Net Sales', text: 'Invoiced sales minus returned goods — your real revenue for the period. The subtitle counts transactions; hover the card for the gross and returns split.' },
                    { label: 'Credit Sales', text: 'Still owed by customers — the unpaid balance on credit and partially-paid sales. This is the money to chase.' },
                    { label: 'Paid Sales', text: 'Collected so far, across all payment methods.' },
                    { label: 'Total Sale Return', text: 'Value of goods customers brought back in the period.' },
                ],
                tip: 'Quick health check: the gap between Net Sales and Paid Sales is outstanding customer credit — it should roughly match the Credit Sales card.',
            },
            {
                id: 'purchases-kpis',
                title: 'Purchases — KPI Cards',
                icon: Package,
                image: posPurchases,
                caption: 'The Purchases card group: money going out to suppliers, valued at what you actually received.',
                intro:
                    'The money going out to suppliers, for the selected period. Purchases are valued at ' +
                    'received quantities — an order only counts once its goods arrive through a Goods ' +
                    'Received Note, and a half-received order counts half its value.',
                bullets: [
                    { label: 'Total Purchases', text: 'Value of stock actually received, with the order count underneath.' },
                    { label: 'Credit Purchases', text: 'Received value on orders that still owe the supplier — your outstanding supplier liability.' },
                    { label: 'Paid Purchases', text: 'Paid to suppliers so far.' },
                    { label: 'Total Purchase Return', text: 'Value of goods sent back to suppliers.' },
                ],
                tip: 'A purchase order you have placed but not yet received does not appear here yet — it counts once a GRN posts stock in.',
            },
            {
                id: 'sales-trend',
                title: "This Month's Sales — Line Chart",
                icon: BarChart,
                image: posTrend,
                caption: "This Month's Sales: day-by-day net sales for the current month, one line per branch.",
                intro:
                    'Day-by-day net sales for the current month — the fastest way to see which days are ' +
                    'busy, spot a trend, or notice a sudden dip.',
                bullets: [
                    { label: 'Points & axes', text: 'Each point is one day of the month, plotted as sales minus that day\u2019s returns. Hover any point for the exact amount.' },
                    { label: 'Lines per branch', text: 'With multiple branches, each gets its own colored line — use the Branch filter or the legend to isolate one.' },
                    { label: 'Always this month', text: 'The chart always shows the current month in your company timezone — the Date Range filter does not move it. Days after today stay flat at zero.' },
                ],
                tip: 'Use it to plan: recurring slow weekdays mean you can schedule stock takes or staff training then without hurting sales.',
            },
            {
                id: 'top-customers',
                title: 'Top 5 Customers — Pie Chart',
                icon: Users,
                image: posCustomers,
                caption: 'Top 5 Customers by revenue — each slice is one customer\u2019s share of sales.',
                intro:
                    'Who brings in the most revenue — a pie of your five biggest customers by total sales.',
                bullets: [
                    { label: 'Slices', text: 'Each slice is a customer\u2019s share of sales in the current branch scope. Hover a slice for the name, exact amount, and percentage.' },
                    { label: 'Walk-in Customer', text: 'Anonymous till sales are grouped under \u201CWalk-in Customer\u201D — a big slice here is normal for retail counters.' },
                    { label: 'Scope', text: 'Follows the Branch filter. It is an all-time ranking — the Date Range filter does not apply.' },
                ],
                tip: 'If one slice dominates, that customer is a key account — protect the relationship and watch their credit balance.',
            },
            {
                id: 'top-suppliers',
                title: 'Top 5 Suppliers — Pie Chart',
                icon: Truck,
                image: posSuppliers,
                caption: 'Top 5 Suppliers by spend — where your purchasing money goes.',
                intro:
                    'Where your purchasing money goes — the five suppliers you spend the most with, by ' +
                    'value of goods received.',
                bullets: [
                    { label: 'Slices', text: 'Each slice is a supplier\u2019s share of what you\u2019ve received — hover for name, amount, and percentage.' },
                    { label: 'Scope', text: 'Follows the Branch filter; all-time, not limited by the Date Range.' },
                ],
                tip: 'A concentrated pie is leverage — it\u2019s who you negotiate payment terms with first.',
            },
            {
                id: 'recent-sales',
                title: 'Recent Sales — Table',
                icon: Receipt,
                image: posRecentSales,
                caption: 'Recent Sales: the 10 latest invoices, with their own filters, search, sorting, and export.',
                intro:
                    'A live feed of the 10 most recent sales in your filter scope — what the tills have ' +
                    'been doing, newest first.',
                bullets: [
                    { label: 'Invoice & Date', text: 'The invoice number and sale date (your company\u2019s date format).' },
                    { label: 'Customer & Branch', text: 'Who bought, and where — \u201CWalk-in Customer\u201D for unnamed till sales.' },
                    { label: 'Total, Paid, Balance', text: 'Invoice value, amount collected (green), and what\u2019s still owed — shown red whenever a balance remains.' },
                    { label: 'Status', text: 'Payment badge: Paid (green), Partial (amber), Unpaid/Credit (red).' },
                    { label: 'Table filters', text: 'The card\u2019s own strip — Company, Branch, and Payment Status — narrows just this table without touching the rest of the page.' },
                ],
                tip: 'Every table on the dashboard shares the same toolbox: a search box, a Columns picker to show/hide columns, sortable headers, rows-per-page, and export (CSV, Excel, PDF, print).',
            },
            {
                id: 'recent-purchases',
                title: 'Recent Purchases — Table',
                icon: ClipboardList,
                image: posRecentPurchases,
                caption: 'Recent Purchases: the 10 latest received orders — see what came in and what is still owed.',
                intro:
                    'The 10 most recent purchase orders with goods received — what has come in, what you ' +
                    'paid, and what is still owed.',
                bullets: [
                    { label: 'PO Number, Date, Supplier, Branch', text: 'Which order, when it was placed, who supplied it, and where it landed.' },
                    { label: 'Total', text: 'The received value — for a partially received order this is the prorated value of what arrived, not the full order.' },
                    { label: 'Paid & Balance', text: 'Paid to the supplier (green) and the outstanding balance (red when owed).' },
                    { label: 'Status', text: 'Payment badge — Paid, Partial, or Unpaid/Credit — plus the order\u2019s receiving state.' },
                    { label: 'Table filters', text: 'Company, Branch, and Payment Status, applied to this table only.' },
                ],
                tip: 'An order only appears once something has been received — ordered-but-not-yet-received POs live under Purchases, not here.',
            },
            {
                id: 'reorder-alerts',
                title: 'Stock Reorder Alerts — Table',
                icon: AlertTriangle,
                image: posReorder,
                caption: 'Stock Reorder Alerts: products at or below their reorder level, worst first.',
                intro:
                    'Your restocking to-do list — products whose stock has fallen to or below the reorder ' +
                    'level set on the product. Out-of-stock items rise to the top, then the biggest gaps.',
                bullets: [
                    { label: 'On Hand', text: 'Current stock — red means completely out, amber means running low.' },
                    { label: 'Reorder', text: 'The reorder level configured on the product — the line you never want to cross.' },
                    { label: 'Suggest', text: 'Recommended quantity to order — the product\u2019s reorder quantity, or at least enough to cover the shortfall.' },
                    { label: 'Branch', text: 'Which location(s) still hold stock for this product.' },
                    { label: 'Table filters', text: 'Branch, plus Status to show only Out of Stock or only Low Stock items.' },
                ],
                tip: 'Only products with a reorder level set appear — set it on the product form, then work this list into your next purchase order.',
            },
            {
                id: 'expiry-alerts',
                title: 'Expiry Alerts — Table',
                icon: Clock,
                image: posExpiry,
                caption: 'Expiry Alerts: batches expiring within 30 days that still have stock, soonest first.',
                intro:
                    'Batches expiring within the next 30 days that still have units on hand — sell them, ' +
                    'return them, or write them off before their value is lost.',
                bullets: [
                    { label: 'Product & Batch', text: 'Which product and which lot is expiring.' },
                    { label: 'Qty & Branch', text: 'Units left in the batch, and the branch holding it.' },
                    { label: 'Expiry & Days', text: 'The batch\u2019s expiry date and the countdown to it.' },
                    { label: 'Urgency', text: 'Critical — 7 days or less (red); Warning — 14 days (amber); Notice — up to 30 days. Filter by urgency to triage.' },
                ],
                tip: 'The POS already sells soonest-expiry stock first (FEFO), so what lands here is what even FEFO can\u2019t clear — discount it, return it to the supplier, or write it off with a stock adjustment. Expired batches are blocked from sale automatically.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Everything is company- and branch-scoped: users only ever see figures for the branches they have access to.',
                'Amounts use your company\u2019s default currency and decimal precision; dates use its date format; \u201Ctoday\u201D resolves in its timezone.',
                'The page live-refreshes — leave it open on a screen and it keeps itself current as sales and receipts post.',
            ],
        },
    },
    {
        id: 'all-products',
        nav: 'All Products',
        title: 'All Products',
        tagline: 'Your whole product catalogue in one searchable table',
        menuPath: 'POS → Products → All Products',
        icon: Package,
        intro:
            'All Products is the master list of everything your business sells, buys, or assembles — ' +
            'every product across every branch of the current company. It is a server-driven table: ' +
            'searching, sorting, filtering, and paging all happen against live data, so large catalogues ' +
            'stay fast. Prices show in your company\u2019s currency and precision, and the list is scoped ' +
            'to the company you are working in — other tenants never appear here.',
        hero: {
            image: prodFull,
            caption: 'The full All Products page: header, product tabs, the list header, filters, toolbar, the table, and pagination.',
        },
        sections: [
            {
                id: 'page-header',
                title: 'Page Header & Add Product',
                icon: Plus,
                image: prodHeader,
                caption: 'The page header — title, description, and the Add Product button that opens the create form.',
                intro:
                    'The header identifies the Products area and gives you the main action: creating a ' +
                    'new product.',
                bullets: [
                    { label: 'Title & description', text: '\u201CProducts — manage your product inventory, categories, brands, and more.\u201D Confirms you are in the product catalogue.' },
                    { label: 'Add Product', text: 'Opens the product creation form — name, SKU, prices, category, brand, tracking, and more. Only shown if your role has the products.create permission.' },
                ],
                tip: 'The same Add Product button also appears on the list header below — both open the identical form.',
            },
            {
                id: 'product-tabs',
                title: 'Product Section Tabs',
                icon: Tags,
                image: prodTabs,
                caption: 'The tab strip — All Products, Categories, Brands, Variations, Units, Warranties, Tax Rates, and the two import tools.',
                intro:
                    'Everything product-related lives under this one strip of tabs — the catalogue plus ' +
                    'all its supporting lists and import tools.',
                bullets: [
                    { label: 'All Products', text: 'The catalogue table this guide covers.' },
                    { label: 'Categories, Brands, Variations, Units', text: 'The lookup lists products are built from — group products, record manufacturers, manage size/colour variants, and define units of measure.' },
                    { label: 'Warranties, Tax Rates', text: 'Warranty policies attachable to products, and the tax rates applied on sale lines.' },
                    { label: 'Import Products / Import Opening Stock', text: 'Bulk CSV tools — create many products at once, or seed starting quantities per branch.' },
                ],
                tip: 'You only see the tabs your permissions allow — a cashier may see just All Products while an admin sees all nine.',
            },
            {
                id: 'list-header',
                title: 'List Header',
                icon: Package,
                image: prodInnerHeader,
                caption: 'The All Products list header — heading, description, and a second Add Product button.',
                intro:
                    'Inside the All Products tab, a second header marks the catalogue table itself. Its ' +
                    'Add Product button does exactly the same thing as the one in the page header — ' +
                    'whichever is closer, use it.',
                bullets: [
                    { label: 'Heading', text: '\u201CAll Products — view and manage all products in your inventory.\u201D' },
                    { label: 'Add Product', text: 'Same products.create-gated button — opens the creation form.' },
                ],
                tip: null,
            },
            {
                id: 'table-filters',
                title: 'Table Filters',
                icon: Filter,
                image: prodFilters,
                caption: 'The Filters card — Company, Type, and Status dropdowns narrowing the whole table.',
                intro:
                    'A collapsible Filters card sits on top of the table. Its dropdowns narrow the entire ' +
                    'product list — and unlike the search box, they filter on the server.',
                bullets: [
                    { label: 'Company', text: 'Which company\u2019s catalogue you are viewing — the list shows only products of the selected company. Pre-selected to your current business.' },
                    { label: 'Type', text: 'Physical, Service, Assembly, or Digital — narrows to one product kind.' },
                    { label: 'Status', text: 'Active or Inactive — use Inactive to find discontinued or not-yet-launched products.' },
                    { label: 'Filters heading & chevron', text: 'Collapse the card to reclaim space; active selections keep working while collapsed.' },
                ],
                tip: 'Filters combine — Type plus Status plus the search box all narrow the same list, and the count in the pagination bar tells you how many matched.',
            },
            {
                id: 'table-toolbar',
                title: 'Table Toolbar — Search, Location & Export',
                icon: SlidersHorizontal,
                image: prodToolbar,
                caption: 'The toolbar — search box, All Locations picker, Columns visibility, and the export/print shortcuts.',
                intro:
                    'The row between the filters and the table holds the everyday controls — find a ' +
                    'product, scope the list to a branch, tune the columns, or export.',
                bullets: [
                    { label: 'Search', text: 'One box searches product name, SKU, barcode, category, brand, or supplier — type a few letters of any of them. Runs on the server, so it covers the whole catalogue, not just the visible page.' },
                    { label: 'All Locations', text: 'Pick a branch to scope the list and its stock column to that location — the picker shows branch names with their codes. Leave it on All Locations for the company-wide view.' },
                    { label: 'Columns', text: 'Opens the column visibility checklist (covered in its own section below).' },
                    { label: 'Export & print', text: 'The icon buttons export the current filtered list — PDF, Excel, CSV — or open a print view. They respect your active filters, search, and location.' },
                ],
                tip: 'Choosing a location changes the Stock column\u2019s heading from \u201CStock (All Locations)\u201D to \u201CStock (Filtered)\u201D — the numbers then mean stock at that branch only.',
            },
            {
                id: 'product-table',
                title: 'The Product Table',
                icon: ArrowUpDown,
                image: prodTable,
                caption: 'The product table — one row per product; click a column header to sort.',
                intro:
                    'One row per product. Most columns are sortable — click a header to sort ascending, ' +
                    'again for descending (the little arrows show which column is active).',
                bullets: [
                    { label: 'Product', text: 'Thumbnail (or a package icon), product name, and the SKU underneath it.' },
                    { label: 'Type', text: 'Colored badge — Physical (blue), Service (amber), Assembly (purple), Digital (teal).' },
                    { label: 'Category & Brand', text: 'The product\u2019s grouping and manufacturer — a dash means it was never assigned.' },
                    { label: 'Cost, Retail Price, Wholesale', text: 'The three price columns, all in your company\u2019s currency and decimal precision.' },
                    { label: 'Stock', text: 'Quantity on hand for stock-tracked products — \u201CNot tracked\u201D for services or untracked items. Reflects all locations, or the picked branch.' },
                    { label: 'Branches', text: 'Which branches hold stock for this product — \u201CNo stock\u201D when tracked but empty everywhere.' },
                    { label: 'Status', text: 'Active (green) or Inactive (grey). Inactive products stay in the catalogue and their history, but are removed from selling screens.' },
                    { label: 'Added On / Added By', text: 'When the product was created and by whom — in your company\u2019s date format.' },
                ],
                tip: 'Sorting happens on the server too — sorting by Retail Price genuinely ranks the whole catalogue, not just the 25 rows on screen.',
            },
            {
                id: 'row-actions',
                title: 'Row Actions Menu',
                icon: Menu,
                image: prodActions,
                caption: 'Every row\u2019s Actions dropdown — View, Opening Stock, Stock Movement, Print Labels, Edit, and Delete.',
                intro:
                    'Each row ends with an Actions button holding everything you can do to that product. ' +
                    'You only see the actions your permissions allow.',
                bullets: [
                    { label: 'View', text: 'Opens the product detail screen — full record, pricing, stock, and history. Requires products.view.' },
                    { label: 'Opening Stock', text: 'Set starting quantities per branch — used when first bringing a product into inventory. Requires products.opening_stock.' },
                    { label: 'Stock Movement', text: 'The product\u2019s full in/out ledger — every sale, receipt, adjustment, and transfer. Requires products.stock_movement.' },
                    { label: 'Print Labels', text: 'Queues this product for barcode label printing. Only appears when the Labels module is enabled for your company and you hold label.view.' },
                    { label: 'Edit', text: 'Opens the product form to change details. Requires products.edit.' },
                    { label: 'Delete', text: 'Removes the product after a confirmation prompt — red, because it cannot be undone. Requires products.delete.' },
                ],
                tip: 'Can\u2019t see an action a colleague has? It\u2019s a permission — ask an admin to grant it under Roles & Permissions rather than sharing logins.',
            },
            {
                id: 'column-visibility',
                title: 'Column Visibility',
                icon: ListChecks,
                image: prodColumns,
                caption: 'The Columns checklist — tick the columns you want on screen.',
                intro:
                    'The Columns button opens a checklist of every available column. Untick what you ' +
                    'don\u2019t need — the table reflows instantly.',
                bullets: [
                    { label: 'Checkboxes', text: 'Each entry is one column — Product, Type, Category, Brand, Cost, Retail Price, Wholesale, Stock, and the rest. Ticked means visible.' },
                    { label: 'Applies live', text: 'The table updates as you tick and untick — a narrow screen can drop Branches or Added By to keep the important numbers readable.' },
                ],
                tip: 'Hiding a column changes the display only — exports and the underlying data are unaffected.',
            },
            {
                id: 'pagination',
                title: 'Pagination',
                icon: ListOrdered,
                image: prodPagination,
                caption: 'The pagination bar — records per page, entry counts, and page navigation.',
                intro:
                    'At the foot of the table: the page-size selector and the position counter.',
                bullets: [
                    { label: 'Records per page', text: 'How many products each page shows — your company\u2019s default page size applies automatically, and you can change it here.' },
                    { label: '\u201CShowing X to Y of Z entries\u201D', text: 'Z is the total matching your current search and filters — the quickest way to answer \u201Chow many products do we have?\u201D' },
                    { label: 'Page buttons', text: 'Step through the catalogue — pages are fetched from the server as you go, so thousands of products stay fast.' },
                ],
                tip: null,
            },
            {
                id: 'delete-modal',
                title: 'Delete Confirmation',
                icon: Trash2,
                image: prodDelete,
                caption: 'Deleting a product always asks first — Confirming Delete removes it permanently.',
                intro:
                    'Choosing Delete from a row\u2019s Actions menu opens this confirmation — it names the ' +
                    'exact product so you can double-check before committing.',
                bullets: [
                    { label: 'The prompt', text: '\u201CAre you sure you want to delete this product? This action cannot be undone.\u201D — with the product\u2019s name in the message.' },
                    { label: 'Cancel / Delete', text: 'Cancel closes the dialog safely; Delete removes the product and refreshes the list.' },
                ],
                tip: 'If a product has transaction history, prefer deactivating it (Edit → Inactive) over deleting — you keep the audit trail and it stops appearing in sales screens anyway.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'The catalogue is company- and branch-scoped: you only see the current company\u2019s products, and the location picker only offers branches you can access.',
                'Prices and the Added On column use your company\u2019s default currency, decimal precision, and date format.',
                'Everything on this table is server-driven — search, sort, filters, location scope, and pagination always describe the whole catalogue, never just the rows on screen.',
                'Every action is permission-gated (products.*), and Print Labels additionally needs the Labels module enabled on the company.',
            ],
        },
    },
    {
        id: 'product-details',
        nav: 'Product Details',
        title: 'Product Details',
        tagline: 'The lookup lists and bulk tools your catalogue is built from',
        menuPath: 'POS → Products → [tab]',
        icon: Tags,
        intro:
            'Behind the product catalogue sit seven supporting pages — Categories, Brands, Variations, ' +
            'Units, Warranties, Tax Rates, and Import Products — each a tab on the Products screen. ' +
            'The six list pages share one layout: a header with an Add button, a collapsible Filters ' +
            'card, a server-driven DataTable with search, column toggles, and export icons, a per-row ' +
            'Actions menu, and a pagination bar. In the screenshots every control carries a numbered ' +
            'badge — badges 1–7 are always the same shared chrome, so the numbers restart on each page. ' +
            'Everything is scoped to the current company, and every action is permission-gated.',
        hero: {
            image: pdCatList,
            caption: 'The shared layout all six detail lists use — shown here on Product Categories: header, Add button, Filters card, toolbar, table, row actions, and pagination.',
        },
        sections: [
            {
                id: 'pd-cat-list',
                title: 'Categories — List & Filters',
                icon: FolderTree,
                image: pdCatList,
                caption: 'Badges 1–7: the Product Categories list — the shared layout every detail page uses.',
                intro:
                    'Categories group your products for browsing, reporting, and POS filtering. The list ' +
                    'is company- and branch-scoped and fully server-driven.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CProduct Categories — manage product categories for your company and branches.\u201D' },
                    { label: '2 · Add Category', text: 'Opens the create form. Only shown with the product_categories.create permission.' },
                    { label: '3 · Filters', text: 'Company — which tenant\u2019s list you are viewing · Branch — narrow to one location\u2019s categories · Status — Active or Inactive.' },
                    { label: '4 · Toolbar', text: 'Search categories… matches name, code, and description on the server. Columns toggles column visibility; the icons export PDF / Excel / CSV or print (file name product-categories).' },
                    { label: '5 · Category table', text: 'Name (with its icon and colour chip), Code, Parent, Description, Order, Status, Added On, Added By. Click a column header to sort.' },
                    { label: '6 · Actions', text: 'Per-row menu — Edit (product_categories.edit) and Delete (product_categories.delete). No menu appears without those grants.' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and a \u201CShowing X to Y of Z\u201D counter describing the whole filtered set.' },
                ],
                tip: 'Categories are hierarchical — a row\u2019s Parent column shows which category it sits under.',
            },
            {
                id: 'pd-cat-form',
                title: 'Categories — Create / Edit Form',
                icon: Plus,
                image: pdCatForm,
                caption: 'Badges 8–16: the Add Product Category modal — same form for create and edit.',
                intro:
                    'One modal handles both creating and editing — when editing it opens pre-filled and ' +
                    'the submit button reads Update Category.',
                bullets: [
                    { label: '8 · Name *', text: 'The category\u2019s display name — the only required field.' },
                    { label: '9 · Code', text: 'Short code (e.g. ELEC) used in imports and lookups.' },
                    { label: '10 · Sort Order', text: 'Lower numbers list first in pickers and POS browsing.' },
                    { label: '11 · Description', text: 'Optional internal note about what belongs in the category.' },
                    { label: '12 · Parent Category', text: 'Assigns this category under another — build trees like Medicines → Pain Relief. Leave as None (Top-level) for a root category; a category can never be its own parent.' },
                    { label: '13 · Icon (emoji or name)', text: 'An emoji or icon name shown beside the name in lists.' },
                    { label: '14 · Color', text: 'Colour swatch + hex code used for the category\u2019s chip.' },
                    { label: '15 · Active', text: 'Uncheck to hide the category from pickers without deleting it.' },
                    { label: '16 · Cancel / Create Category', text: 'Discard, or save — the button reads Update Category when editing.' },
                ],
                tip: 'Deleting a category that still has children or products is refused — reassign them first.',
            },
            {
                id: 'pd-cat-delete',
                title: 'Categories — Delete Confirmation',
                icon: Trash2,
                image: pdCatDelete,
                caption: 'Badges 17–18: the delete confirmation dialog.',
                intro: 'Deletes always go through a confirmation dialog — nothing is removed on the first click.',
                bullets: [
                    { label: '17 · Warning message', text: 'Names the category being deleted and warns the action cannot be undone.' },
                    { label: '18 · Cancel / Delete', text: 'Cancel closes harmlessly; Delete removes the record — needs product_categories.delete.' },
                ],
                tip: null,
            },
            {
                id: 'pd-brand-list',
                title: 'Brands — List & Filters',
                icon: Award,
                image: pdBrandList,
                caption: 'Badges 1–7: the Product Brands list.',
                intro:
                    'Brands record the manufacturer or label behind a product — used for filtering, ' +
                    'reports, and label printing.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CProduct Brands — manage product brands for your company and branches.\u201D' },
                    { label: '2 · Add Brand', text: 'Opens the create form — needs product_brands.create.' },
                    { label: '3 · Filters', text: 'Company · Branch · Status — same shared filter card as every detail page.' },
                    { label: '4 · Toolbar', text: 'Search brands… plus Columns and the export icons (file name product-brands).' },
                    { label: '5 · Brand table', text: 'Brand Name, Code, Country, Website (a clickable link), Order, Status, Added On, Added By.' },
                    { label: '6 · Actions', text: 'Edit (product_brands.edit) and Delete (product_brands.delete).' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and entry counter.' },
                ],
                tip: null,
            },
            {
                id: 'pd-brand-form',
                title: 'Brands — Create / Edit Form',
                icon: Plus,
                image: pdBrandForm,
                caption: 'Badges 8–16: the Add Product Brand modal.',
                intro: 'One modal for create and edit — pre-filled when editing.',
                bullets: [
                    { label: '8 · Name *', text: 'The brand name — required.' },
                    { label: '9 · Code', text: 'Short code for imports and lookups (e.g. SMSG).' },
                    { label: '10 · Sort Order', text: 'Ordering in pickers — lower first.' },
                    { label: '11 · Description', text: 'Optional internal note.' },
                    { label: '12 · Country', text: 'Country of origin — e.g. South Korea.' },
                    { label: '13 · Website', text: 'The brand\u2019s URL — renders as a clickable link in the list.' },
                    { label: '14 · Logo URL', text: 'Link to the brand\u2019s logo image, for displays that can show it.' },
                    { label: '15 · Active', text: 'Uncheck to hide the brand from pickers.' },
                    { label: '16 · Cancel / Create Brand', text: 'Discard or save — Update Brand when editing.' },
                ],
                tip: null,
            },
            {
                id: 'pd-brand-delete',
                title: 'Brands — Delete Confirmation',
                icon: Trash2,
                image: pdBrandDelete,
                caption: 'Badges 17–18: the delete confirmation dialog.',
                intro: 'Deletes always confirm first.',
                bullets: [
                    { label: '17 · Warning message', text: 'Names the brand and warns deletion cannot be undone.' },
                    { label: '18 · Cancel / Delete', text: 'Cancel or confirm — needs product_brands.delete.' },
                ],
                tip: 'A brand still linked to products cannot be deleted — reassign those products first.',
            },
            {
                id: 'pd-var-list',
                title: 'Variations — List & Filters',
                icon: Layers,
                image: pdVarList,
                caption: 'Badges 1–7: the Product Variations & Attributes list.',
                intro:
                    'Variations (attributes) define the options a product can come in — Pack Size, ' +
                    'Strength, Colour — and each attribute carries the values the POS offers.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CProduct Variations & Attributes — define master options and values for your POS catalog.\u201D' },
                    { label: '2 · Create Attribute', text: 'Opens the attribute + values form — needs product_variations.create.' },
                    { label: '3 · Filters', text: 'Company · Branch · Display Type (Buttons, Swatches, Dropdown, Radio) · Status.' },
                    { label: '4 · Toolbar', text: 'Search variations… plus Columns and export icons (file name product-variations).' },
                    { label: '5 · Attribute table', text: 'Attribute Name, Display Type (colour-coded chip), Values / Options preview chips, Usage (how many options), Status, Added On, Added By.' },
                    { label: '6 · Actions', text: 'Edit and Duplicate (product_variations.edit) — Duplicate clones the attribute with its values — and Delete (product_variations.delete).' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and entry counter.' },
                ],
                tip: 'These attributes are what the Create Product form\u2019s variant matrix consumes — each product picks attributes here and gets one variant per option combination.',
            },
            {
                id: 'pd-var-form',
                title: 'Variations — Attribute & Values Form',
                icon: Palette,
                image: pdVarForm,
                caption: 'Badges 8–15: the attribute form — the shot shows Color Swatches, which adds the Color column.',
                intro:
                    'An attribute is its name plus the list of values a product can take — all edited ' +
                    'in one modal.',
                bullets: [
                    { label: '8 · Attribute Title *', text: 'Internal name — e.g. Strength. Required.' },
                    { label: '9 · Public Label', text: 'Optional customer-facing label; falls back to the title.' },
                    { label: '10 · POS Control Style', text: 'How POS renders the choice: Buttons / Chips (short lists) · Color Swatches (hex circles) · Dropdown List (long lists) · Radio List.' },
                    { label: '11 · Sort Order', text: 'Ordering of this attribute in pickers.' },
                    { label: '12 · Active', text: 'Inactive attributes stop appearing on products.' },
                    { label: '13 · Values matrix', text: 'One row per option: Value Name (e.g. 250 mg), Code (short code, e.g. 250), and a remove button. Choosing Color Swatches adds a colour picker column per row.' },
                    { label: '14 · Add Value', text: 'Appends a new option row to the matrix.' },
                    { label: '15 · Cancel / Create Variation', text: 'Discard or save — Update Variation when editing.' },
                ],
                tip: 'Save a value-less attribute and it simply has no options yet — add values any time via Edit.',
            },
            {
                id: 'pd-var-delete',
                title: 'Variations — Type-to-Confirm Delete',
                icon: AlertTriangle,
                image: pdVarDelete,
                caption: 'Badges 16–17: deleting an attribute requires typing its name — the Delete button stays disabled until it matches.',
                intro:
                    'Attributes are deleted with an extra guard: because removing one also removes every ' +
                    'value under it, you must type the attribute name to unlock the button.',
                bullets: [
                    { label: '16 · Type the attribute name to confirm', text: 'Enter the attribute\u2019s exact name (shown as the placeholder) — the field warns the attribute and all its values are permanently removed.' },
                    { label: '17 · Cancel / Delete', text: 'Delete stays greyed out until the typed name matches — needs product_variations.delete.' },
                ],
                tip: 'If the attribute is still used by products\u2019 variant lists, clean those up first — the delete removes the master attribute and all its values.',
            },
            {
                id: 'pd-unit-list',
                title: 'Units — List & Filters',
                icon: Scale,
                image: pdUnitList,
                caption: 'Badges 1–7: the Product Units list.',
                intro:
                    'Units of measure define how products are counted and stocked — pieces, boxes, ' +
                    'kilograms — and how bigger units convert to a base.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CProduct Units — manage units of measurement for your products.\u201D' },
                    { label: '2 · Add Unit', text: 'Opens the create form — needs product_units.create.' },
                    { label: '3 · Filters', text: 'Company · Branch · Status.' },
                    { label: '4 · Toolbar', text: 'Search units… plus Columns and export icons (file name product-units).' },
                    { label: '5 · Unit table', text: 'Unit Name, Code, Base Unit, Conversion (e.g. 1 box = 12 pieces), Order, Status, Added On, Added By.' },
                    { label: '6 · Actions', text: 'Edit (product_units.edit) and Delete (product_units.delete).' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and entry counter.' },
                ],
                tip: null,
            },
            {
                id: 'pd-unit-form',
                title: 'Units — Create / Edit Form',
                icon: Plus,
                image: pdUnitForm,
                caption: 'Badges 8–16: the Add Product Unit modal.',
                intro: 'One modal for create and edit.',
                bullets: [
                    { label: '8 · Unit Name *', text: 'Full name — e.g. Kilogram. Required.' },
                    { label: '9 · Short Name *', text: 'The abbreviation printed everywhere — kg, pcs, box. Required.' },
                    { label: '10 · Code', text: 'Short code for imports and lookups.' },
                    { label: '11 · Description', text: 'Optional internal note.' },
                    { label: '12 · Base Unit', text: 'The smaller unit this one converts into — e.g. gram for Kilogram. Leave blank if this IS the base.' },
                    { label: '13 · Conversion Factor', text: 'How many base units make one of this unit — a live preview under the pair reads 1 kg = 1000 gram as you type.' },
                    { label: '14 · Sort Order', text: 'Ordering in pickers.' },
                    { label: '15 · Active', text: 'Uncheck to hide the unit.' },
                    { label: '16 · Cancel / Create Unit', text: 'Discard or save — Update Unit when editing.' },
                ],
                tip: 'Conversions let purchasing in bulk (box) stock down to the base unit (piece) automatically.',
            },
            {
                id: 'pd-unit-delete',
                title: 'Units — Delete Confirmation',
                icon: Trash2,
                image: pdUnitDelete,
                caption: 'Badges 17–18: the delete confirmation dialog.',
                intro: 'Deletes always confirm first.',
                bullets: [
                    { label: '17 · Warning message', text: 'Names the unit and warns deletion cannot be undone.' },
                    { label: '18 · Cancel / Delete', text: 'Cancel or confirm — needs product_units.delete.' },
                ],
                tip: null,
            },
            {
                id: 'pd-war-list',
                title: 'Warranties — List & Filters',
                icon: ShieldCheck,
                image: pdWarList,
                caption: 'Badges 1–7: the Warranty Profiles list.',
                intro:
                    'Warranty profiles define the guarantee attached to a product — duration, coverage, ' +
                    'and whether it\u2019s free, fixed-price, or a percentage of the item.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CWarranty Profiles — define warranty periods, terms, and coverage rules for products.\u201D' },
                    { label: '2 · Create Policy', text: 'Opens the policy form — needs product_warranties.create.' },
                    { label: '3 · Filters', text: 'Company · Branch · Type (Manufacturer, Store, Extended) · Status.' },
                    { label: '4 · Toolbar', text: 'Search policies… plus Columns and export icons (file name warranty-policies).' },
                    { label: '5 · Policy table', text: 'Policy Name, Type chip, Duration (e.g. 12 Months), Coverage scope, Pricing summary, Status, Added On, Added By.' },
                    { label: '6 · Actions', text: 'Edit (product_warranties.edit) and Delete (product_warranties.delete).' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and entry counter.' },
                ],
                tip: 'Products pick a policy on their Supplier & Procurement section — one profile serves many products.',
            },
            {
                id: 'pd-war-form',
                title: 'Warranties — Policy Form',
                icon: Pencil,
                image: pdWarForm,
                caption: 'Badges 8–20: the warranty policy form — the shot shows a Store warranty with Fixed Price.',
                intro:
                    'The policy form has three blocks — Policy Information, Duration & Coverage, and ' +
                    'Terms & Pricing.',
                bullets: [
                    { label: '8 · Policy Name *', text: 'Internal name — e.g. Standard 1-Year Hardware. Required.' },
                    { label: '9 · Display Name on Receipt', text: 'What customers see printed — e.g. 12-Month Limited Warranty.' },
                    { label: '10 · Warranty Type', text: 'Manufacturer (vendor handles claims) · Store (your business services it) · Extended Protection (a paid add-on at checkout).' },
                    { label: '11 · Sort Order', text: 'Ordering in pickers.' },
                    { label: '12 · Active', text: 'Inactive policies stop being offered.' },
                    { label: '13 · Duration Value *', text: 'How long coverage runs — e.g. 12. Required.' },
                    { label: '14 · Duration Unit *', text: 'Days, Months, or Years — pairs with the value to read \u201C12 Months\u201D.' },
                    { label: '15 · Coverage Scope', text: 'Parts Only · Labor Only · Full Replacement · Accidental Damage.' },
                    { label: '16 · Terms & Conditions', text: 'The fine print — printed on receipts or sent by email.' },
                    { label: '17 · Pricing Type', text: 'None (free) · Fixed Price · Percentage of Item Price — extended warranties charge at the till.' },
                    { label: '18 · Price Amount', text: 'The fixed price or percentage — shown in your company\u2019s currency and decimal precision.' },
                    { label: '19 · Requires serial number scanning', text: 'When ticked, checkout must scan a serial number to sell the warranty.' },
                    { label: '20 · Cancel / Create Warranty', text: 'Discard or save — Update Warranty when editing.' },
                ],
                tip: null,
            },
            {
                id: 'pd-war-delete',
                title: 'Warranties — Delete Confirmation',
                icon: Trash2,
                image: pdWarDelete,
                caption: 'Badges 21–22: the delete confirmation dialog.',
                intro: 'Deletes always confirm first.',
                bullets: [
                    { label: '21 · Warning message', text: 'Names the policy and warns deletion cannot be undone.' },
                    { label: '22 · Cancel / Delete', text: 'Cancel or confirm — needs product_warranties.delete.' },
                ],
                tip: null,
            },
            {
                id: 'pd-tax-list',
                title: 'Tax Rates — List & Filters',
                icon: Percent,
                image: pdTaxList,
                caption: 'Badges 1–7: the Tax Rates list.',
                intro:
                    'Tax rates are the percentages applied to sale lines — single rates like VAT 15%, ' +
                    'or tax groups that sum several component rates into one.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CTax Rates — configure tax rates and composite tax groups applied to products and orders.\u201D' },
                    { label: '2 · Create Tax Rate', text: 'Opens the rate/group form — needs tax_rates.create.' },
                    { label: '3 · Filters', text: 'Company · Type (Rates or Groups) · Status — tax rates are company-level, so there is no Branch filter here.' },
                    { label: '4 · Toolbar', text: 'Search tax rates… plus Columns and export icons (file name tax-rates).' },
                    { label: '5 · Rate table', text: 'Name, Rate %, Type (Rate or Group), Products (how many products use it), Status, Added On, Added By.' },
                    { label: '6 · Actions', text: 'Edit (tax_rates.edit) and Delete (tax_rates.delete).' },
                    { label: '7 · Pagination', text: 'Records-per-page selector and entry counter.' },
                ],
                tip: 'The Products column tells you how widely a rate is used before you edit or delete it.',
            },
            {
                id: 'pd-tax-form',
                title: 'Tax Rates — Rate & Group Form',
                icon: Percent,
                image: pdTaxForm,
                caption: 'Badges 8–13: the tax form with the group option ticked — Rate becomes derived and the component picker appears.',
                intro:
                    'One form creates both single rates and composite tax groups — ticking the group ' +
                    'checkbox changes what the form asks for.',
                bullets: [
                    { label: '8 · Name *', text: 'The rate\u2019s name — e.g. VAT@10%. Required.' },
                    { label: '9 · Rate (%) *', text: 'The percentage for a normal rate. For groups it is derived automatically — the helper text says so — from the sum of the selected components.' },
                    { label: '10 · Tax group checkbox', text: '\u201CThis is a tax group (sum of component rates)\u201D — tick it to combine several rates into one composite rate.' },
                    { label: '11 · Component Rates *', text: 'Only shown for groups: check the active regular rates that add together — e.g. VAT Reduced 5% + VAT Standard 15% = 20%.' },
                    { label: '12 · Active', text: 'Uncheck to retire the rate from pickers.' },
                    { label: '13 · Cancel / Create', text: 'Discard or save — Update when editing.' },
                ],
                tip: 'Component options are only active, non-group rates — a group can never contain another group.',
            },
            {
                id: 'pd-tax-delete',
                title: 'Tax Rates — Delete Confirmation',
                icon: Trash2,
                image: pdTaxDelete,
                caption: 'Badges 14–15: the delete confirmation dialog.',
                intro: 'Deletes always confirm first.',
                bullets: [
                    { label: '14 · Warning message', text: 'Names the rate and warns deletion cannot be undone.' },
                    { label: '15 · Cancel / Delete', text: 'Cancel or confirm — needs tax_rates.delete.' },
                ],
                tip: 'Deleting a rate that products still reference is refused — re-point those products first.',
            },
            {
                id: 'pd-import-page',
                title: 'Import Products — Upload & Options',
                icon: Upload,
                image: pdImportPage,
                caption: 'Badges 1–9: the import page — instructions card, file upload, options, and the three action buttons.',
                intro:
                    'Import Products bulk-creates new products from a spreadsheet — up to 5,000 rows per ' +
                    'file. It only creates; it never updates existing products, imports opening stock, or ' +
                    'creates variants. Needs the products.import permission.',
                bullets: [
                    { label: '1 · Page header', text: '\u201CImport Products — bulk import product master data via Excel or CSV. This creates new products only.\u201D' },
                    { label: '2 · Download Template', text: 'Downloads the official CSV template — all 27 columns in the exact order the importer expects (name, sku, barcode, type, category, brand, unit, pricing, tax, stock, supplier, warranty, channel flags).' },
                    { label: '3 · How to import card', text: 'The built-in checklist: use the template\u2019s exact headers, lookups must match existing company records, booleans accept yes/no · true/false · 1/0, blank SKU auto-generates, opening stock and variants are not imported.' },
                    { label: '4 · Upload File', text: 'Drop or browse for the filled template — .xlsx, .xls, or .csv, max 10 MB.' },
                    { label: '5 · Skip rows with errors', text: 'ON (default): bad rows are skipped and good rows still import. OFF: the whole file is atomic — the first error rolls back every row and any auto-created categories/brands/units.' },
                    { label: '6 · File has a header row', text: 'ON (default): row 1 is treated as column headers. Turn off if your file starts straight on data.' },
                    { label: '7 · Preview', text: 'Validates the file WITHOUT writing anything — shows the results card so you can fix errors first. Preview never creates products or lookup records.' },
                    { label: '8 · Import Products', text: 'Runs the real import — creates the valid rows as products in the current company.' },
                    { label: '9 · Reset', text: 'Clears the file and results so you can start over.' },
                ],
                tip: 'Lookup columns resolve by name: category, brand, and unit are AUTO-CREATED when missing — but only if you also hold that entity\u2019s create permission (product_categories.create etc.), otherwise the row errors. Supplier and warranty_policy must already exist.',
            },
            {
                id: 'pd-import-results',
                title: 'Import Products — Results & Errors',
                icon: FileSpreadsheet,
                image: pdImportResults,
                caption: 'Badges 10–13: a real import result — 2 products created, 1 row failed with three validation errors.',
                intro:
                    'After a Preview or Import run, the results card shows exactly what happened — the ' +
                    'heading reads Preview Results (nothing saved) or Import Results (products written).',
                bullets: [
                    { label: '10 · Results heading', text: 'Import Results for a real run; Preview Results reminds you nothing was saved. The shot shows a real import.' },
                    { label: '11 · Summary cards', text: 'Total Rows processed · Created (products written) · Skipped · Failed. Here: 3 rows, 2 created, 1 failed.' },
                    { label: '12 · Created Products table', text: 'Every product the import wrote — SKU and Product Name, ready to open on All Products. Only populated on a real import.' },
                    { label: '13 · Errors table', text: 'Every validation failure by row number — the shot\u2019s row 3 failed three ways at once: invalid type, SKU already exists, product name already exists.' },
                ],
                tip: 'Rows fail on duplicate SKU / barcode / product name (against the company AND within the file), invalid type / tax class / age restriction, or unresolved lookups. If the file would exceed your package\u2019s product limit the import stops with a package-limit message. Selling and wholesale prices can be left blank — they auto-calculate from cost price plus the profit percentages.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'All six list pages are company- and branch-scoped — you only ever see the current company\u2019s records, and the Branch filter narrows within it (tax rates are company-level, so they skip the branch filter).',
                'The shared chrome is identical everywhere: badges 1–7 are always header, Add button, filters, toolbar, table, row actions, and pagination — learn it once.',
                'Every action is permission-gated — product_categories / product_brands / product_variations / product_units / product_warranties / tax_rates (.view/.create/.edit/.delete) and products.import; without the grant the button or menu item simply does not render.',
                'Deleting is guarded: a record still referenced by products (category, brand, unit, warranty, tax rate) cannot be removed, and attributes make you type their name to confirm.',
                'Dates and money follow company defaults — the Added On column uses your date format, and warranty prices use your currency and decimal precision.',
            ],
        },
    },
    {
        id: 'create-product',
        nav: 'Create Product',
        title: 'Create Product',
        tagline: 'Every field of the Add Product form, numbered and explained',
        menuPath: 'POS → Products → Add Product',
        icon: PackageOpen,
        intro:
            'The Add Product form creates one product — or a whole family of variants — in six numbered ' +
            'sections. Only the name is required: everything else is optional or comes pre-filled from ' +
            'your company defaults. In the screenshots below, every field carries a numbered badge — ' +
            'find the number, then read what it does here. Prices are calculated and displayed in your ' +
            'company\u2019s currency and decimal precision.',
        sections: [
            {
                id: 'cp-basic',
                title: 'Section 1 — Basic Product Information',
                icon: Package,
                image: cpBasic,
                caption: 'Fields 1–9: identity, type, grouping, and image of the product.',
                intro:
                    'Who the product is: its name, codes, type, and how it is grouped. Only Product Name ' +
                    'is mandatory.',
                bullets: [
                    { label: '1 · Product Name *', text: 'The display name used everywhere — lists, POS search, invoices, labels. The only required field on the form.' },
                    { label: '2 · SKU', text: 'Stock-keeping code, auto-generated by the system (e.g. PRD-0001). Read-only — the sequence guarantees it is unique.' },
                    { label: '3 · Barcode / UPC / EAN', text: 'The scannable product code, if you use barcodes. Type it or scan it in — used at checkout and for label printing.' },
                    { label: '4 · Barcode type', text: 'The symbology — Code 128 (auto), EAN-13, UPC-A, Code 39. When the Labels module is enabled, its configured types and default preset appear here instead.' },
                    { label: '5 · Product Type', text: 'Physical Stock — tangible goods tracked in inventory · Service / Labor — non-stock services · Assembly / Kit — a bundle built from other products · Digital — goods delivered without stock.' },
                    { label: '6 · Category', text: 'Product grouping (managed on the Categories tab). Type to search — shows the category name and code.' },
                    { label: '7 · Brand / Manufacturer', text: 'Optional brand or maker (managed on the Brands tab).' },
                    { label: '8 · Description / Notes', text: 'Free text — internal staff notes or customer-facing product specs.' },
                    { label: '9 · Product Image', text: 'Choose File uploads a thumbnail shown in lists and on the POS. JPG, PNG, WEBP or GIF, max 4 MB — Change/Remove after picking.' },
                ],
                tip: 'Set the Product Type carefully — it decides whether stock, assembly components, or digital delivery apply downstream. You can still change it later in Edit.',
            },
            {
                id: 'cp-pricing',
                title: 'Section 2 — Pricing & Tax Structure',
                icon: Percent,
                image: cpPricing,
                caption: 'Fields 10–17: cost, margins, and tax — retail and wholesale prices calculate themselves.',
                intro:
                    'Enter the cost and margins; the two price fields compute automatically and stay ' +
                    'read-only so prices are always consistent with the margin.',
                bullets: [
                    { label: '10 · Cost Price (COGS)', text: 'What the product costs you — feeds both price calculations and profit reporting.' },
                    { label: '11 · Tax Class', text: 'Standard Tax, Zero-Rated, or Exempt — the regulatory bucket for this product.' },
                    { label: '12 · Default Tax Rate', text: 'Pick one of your company\u2019s configured tax rates (shown with its %), or No tax.' },
                    { label: '13 · Tax Type', text: 'Exclusive — tax is added on top of the price · Inclusive — the price already contains tax.' },
                    { label: '14 · Retail Profit %', text: 'Margin over cost for normal sales — pre-filled with your company\u2019s default retail margin; override per product.' },
                    { label: '15 · Selling Price (Retail)', text: 'Auto-calculated: Cost × (1 + Retail %). Read-only — change the cost or the margin, not this box.' },
                    { label: '16 · Wholesale Profit %', text: 'Margin over cost for wholesale/bulk sales — also pre-filled from the company default.' },
                    { label: '17 · Wholesale Price', text: 'Auto-calculated: Cost × (1 + Wholesale %). Shown in your company\u2019s currency.' },
                ],
                tip: 'Fill Cost Price first — both price fields live-update as you type, so you can watch the retail and wholesale price settle before saving.',
            },
            {
                id: 'cp-inventory',
                title: 'Section 3 — Inventory & Stock Tracking',
                icon: Boxes,
                image: cpInventory,
                caption: 'Fields 18–24: stock tracking switch plus reorder, unit, batch, expiry, and serial options.',
                intro:
                    'How the product behaves in inventory. Fields 19–24 only appear while the master ' +
                    'switch (18) is on — untracked products never count stock.',
                bullets: [
                    { label: '18 · Track stock quantity', text: 'On by default. Untick for products with no physical quantity — the stock column then shows \u201CNot tracked\u201D and reorder/expiry features skip it.' },
                    { label: '19 · Reorder Level', text: 'The low-stock threshold — at or below this the product lands on the POS Dashboard\u2019s Stock Reorder Alerts. Whole numbers only.' },
                    { label: '20 · Reorder Quantity', text: 'The suggested order size shown next to that alert — your usual supplier order quantity.' },
                    { label: '21 · Unit of Measure (UOM)', text: 'How stock is counted — Piece, Box, Bottle, etc. (managed on the Units tab).' },
                    { label: '22 · Lot / Batch Tracking', text: 'Record quantities per batch/lot — needed for batch visibility and required before expiry tracking is meaningful.' },
                    { label: '23 · Expiry Date Tracking', text: 'Batches carry expiry dates — drives FEFO picking at the till, the Expiry Alerts list, and the automatic block on selling expired stock.' },
                    { label: '24 · Serial Number Tracking', text: 'Each unit carries a serial, scanned or entered at checkout — for phones, appliances, and warrantied equipment.' },
                ],
                tip: 'Pharmacy-style perishables: turn on all of Lot/Batch + Expiry + Track stock — that combination is what makes FEFO and the expiry alerts work.',
            },
            {
                id: 'cp-variants',
                title: 'Section 4 — Product Variants & Modifiers',
                icon: Tags,
                image: cpVariants,
                caption: 'Fields 25–27: enable variants, pick attributes, and price each generated combination.',
                intro:
                    'For products sold in options (strengths, sizes, colors): tick the box, pick the ' +
                    'attributes, and a matrix generates one row per combination.',
                bullets: [
                    { label: '25 · This product has variants', text: 'The master switch — tick it to reveal the attribute picker and matrix.' },
                    { label: '26 · Attribute chips', text: 'One chip per active attribute from the Variations tab — the number in brackets counts its values (e.g. Strength (2)). Click to include it in the matrix; combine several for a full grid (2 sizes × 2 strengths = 4 variants).' },
                    { label: '27 · Variant matrix', text: 'One row per combination. SKU auto-fills as base-N (PRD-0001-1, -2…). Enter each variant\u2019s Barcode and optionally its own Cost / Retail % / Wholesale % — the two price columns auto-calculate. Defaults copy down from the base cost and margins.' },
                ],
                tip: 'On save, each matrix row becomes a separate product named \u201CName (Attr: value, …)\u201D — variants behave like normal products afterwards (stock, sales, reports).',
            },
            {
                id: 'cp-pos',
                title: 'Section 5 — POS & Channel Settings',
                icon: Store,
                image: cpPos,
                caption: 'Fields 28–31: where the product can be sold and who can buy it.',
                intro:
                    'Channel switches and a regulatory guard — where this product may be sold.',
                bullets: [
                    { label: '28 · Sellable on POS terminals', text: 'On by default — the product appears in till search. Untick for back-office-only items.' },
                    { label: '29 · Sellable online / E-commerce', text: 'Marks the product available to online channels.' },
                    { label: '30 · Pin to POS fast keys', text: 'Adds the product to the terminal\u2019s quick-grid shortcuts — for your fastest movers.' },
                    { label: '31 · Age / Regulatory Restriction', text: 'No Restriction, 18+ Required, 21+ Required, or Prescription Required — flagged to the cashier at sale time.' },
                ],
                tip: null,
            },
            {
                id: 'cp-supplier',
                title: 'Section 6 — Supplier & Procurement',
                icon: Truck,
                image: cpSupplier,
                caption: 'Fields 32–34: who you buy it from and what covers it after the sale.',
                intro: 'Optional procurement details — used for purchasing and after-sales support.',
                bullets: [
                    { label: '32 · Primary Supplier / Vendor', text: 'The default vendor — speeds up purchase orders and shows in supplier lookups.' },
                    { label: '33 · Supplier Product Code / Part #', text: 'The vendor\u2019s own code for this item — printed/searched on purchase documents.' },
                    { label: '34 · Warranty Policy', text: 'Optional policy from the Warranties tab (shown with its duration, e.g. 12 months) attached to the product for after-sales claims.' },
                ],
                tip: null,
            },
            {
                id: 'cp-footer',
                title: 'Activation & Saving',
                icon: Save,
                image: cpFooter,
                caption: 'Fields 35–36: the Active switch and the form\u2019s action buttons.',
                intro: 'Two last controls decide whether the product goes live when you save.',
                bullets: [
                    { label: '35 · Active', text: 'On by default — untick to create the product as Inactive: kept in the catalogue but hidden from selling screens until you activate it.' },
                    { label: '36 · Cancel / Create Product', text: 'Cancel discards and returns to All Products. Create Product validates the name, saves (with the image attached when picked), and lands you back on the list — in variant mode it creates one product per matrix row and tells you how many were created.' },
                ],
                tip: 'Missing something in the dropdowns — a category, brand, unit, or warranty? Create it on its own tab (the same tab strip at the top of Products), then come back and pick it.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Only Product Name is required — every other field is optional, company-defaulted, or auto-calculated.',
                'SKU, Selling Price, and Wholesale Price are read-only by design: the system generates/calculates them so catalogue data stays consistent.',
                'Margins (14, 16) start at your company\u2019s default retail and wholesale profit percentages — set those defaults once in company settings and every new product inherits them.',
                'Variant mode saves several products at once (one per matrix row); a plain product saves once. Both paths post to the same products endpoint.',
                'All pickers (category, brand, unit, supplier, warranty) list only the current company\u2019s records — nothing leaks across tenants.',
            ],
        },
    },
    {
        id: 'opening-stock',
        nav: 'Opening Stock',
        title: 'Opening Stock Entry',
        tagline: 'Seed a product\u2019s starting inventory, batch by batch',
        menuPath: 'POS → Products → All Products → row Actions → Opening Stock',
        icon: Boxes,
        intro:
            'Opening Stock records a product\u2019s starting inventory — the quantities already on the ' +
            'shelf when the product goes live in the system. You reach it from the product\u2019s row ' +
            'Actions menu on All Products (requires the products.opening_stock permission). Each entry ' +
            'is one document per product: a header (reference, branch, date) plus one line per batch ' +
            'received. Entries can be saved as a draft and finished later, or posted immediately — ' +
            'posting creates the stock batches and cannot be edited afterwards. Amounts use your ' +
            'company\u2019s currency and precision; dates use its date format. Every control below ' +
            'carries a numbered badge in the screenshots — find the number, then read what it does here.',
        sections: [
            {
                id: 'os-header',
                title: 'Entry Header — Reference, Branch & Date',
                icon: Hash,
                image: osHeader,
                caption: 'Fields 1–5: the entry\u2019s identity — reference, product, branch, entry date, and existing entries.',
                intro:
                    'The top card identifies the document: which product, which branch, and on what ' +
                    'date the stock is being brought in.',
                bullets: [
                    { label: '1 · Reference #', text: 'Auto-generated document number (OS-YYYYMMDD-nnn), fetched when the page opens. Read-only — it uniquely identifies this entry on stock movement and audit screens.' },
                    { label: '2 · Product', text: 'The product you came from — fixed, since opening stock is entered one product at a time. Its SKU and barcode show underneath the card.' },
                    { label: '3 · Branch / Location', text: 'Which branch receives the stock. Leave it on \u201C(company) (Main)\u201D for the head-office location, or pick any branch you can access — the batches land there. If your account is restricted to specific branches, a selection is required — company-level posting is for unrestricted users.' },
                    { label: '4 · Entry Date', text: 'The stock-take / receipt date of this entry — defaults to today in your company\u2019s timezone. Required; the posted batches carry this date.' },
                    { label: '5 · Existing entries', text: 'Chips for every entry already recorded for this product: amber = draft (unfinished, re-opened automatically below), green = posted (stock already created, read-only history).' },
                ],
                tip: 'If a draft already exists for the product, the form loads it automatically — same reference number, same lines — and saving updates that draft instead of creating a duplicate.',
            },
            {
                id: 'os-lines',
                title: 'Line Items Table',
                icon: ClipboardList,
                image: osLines,
                caption: 'Fields 6–16: one row per batch — quantity, cost, batch number, dates, and per-line notes.',
                intro:
                    'Each row is one batch of stock coming in. The same product can arrive in several ' +
                    'lots — add a line per batch so expiry tracking and FEFO picking work correctly later.',
                bullets: [
                    { label: '6 · Item', text: 'Line number — the row\u2019s position in the entry. On narrow screens this column becomes the card header.' },
                    { label: '7 · Qty', text: 'Units received in this batch — whole numbers only, must be greater than 0 to save.' },
                    { label: '8 · Unit Cost', text: 'Cost per unit, pre-filled from the product\u2019s cost price — adjust if this batch was bought differently. Drives the entry\u2019s valuation.' },
                    { label: '9 · Batch / Lot #', text: 'The supplier\u2019s lot number for this line. Optional in the field, but recommended for batch-tracked products — it is what expiry alerts and stock movement reports trace.' },
                    { label: '10 · Mfg Date', text: 'Manufacturing date of the batch (optional). The picker won\u2019t allow a date after this line\u2019s expiry date.' },
                    { label: '11 · Exp Date', text: 'Expiry date of the batch. Shows \u201CRequired\u201D in red when the product is expiry-tracked — a posted entry cannot save without it. Must be after the mfg date; the picker won\u2019t allow earlier.' },
                    { label: '12 · Subtotal', text: 'Qty × Unit Cost for the line, in your company\u2019s currency — a dash while either input is empty.' },
                    { label: '13 · Notes', text: 'Free text on the line — shelf, rack, or box location is the usual note (\u201CRack A, Box #2\u2026\u201D).' },
                    { label: '14 · Auto', text: 'Generates a batch number for the line (BATCH-<timestamp>-<line>) when the supplier gave none — keeps batch traceability without inventing labels yourself.' },
                    { label: '15 · Remove line', text: 'The red trash icon deletes that row after an inline confirmation. Disabled while only one line remains — an entry needs at least one.' },
                    { label: '16 · Add Line Item', text: 'Appends an empty batch row (unit cost pre-filled from the product again). Add one row per distinct batch/lot received.' },
                ],
                tip: 'Never merge different expiry dates into one line — split them so FEFO can sell the soonest-expiring batch first and expiry alerts stay accurate.',
            },
            {
                id: 'os-notes-summary',
                title: 'General Notes & Summary',
                icon: FileText,
                image: osNotesSummary,
                caption: 'Fields 17–20: free-text notes on the left; the live totals panel on the right.',
                intro:
                    'Notes document the entry for auditors; the Summary card totals the lines live as ' +
                    'you type — check it against the physical count sheet before saving.',
                bullets: [
                    { label: '17 · General Notes', text: 'Free text saved on the entry header — e.g. \u201CNovember stock take — count sheets attached\u201D. Visible later on the entry\u2019s record.' },
                    { label: '18 · Total Line Items', text: 'Number of batch rows in the entry.' },
                    { label: '19 · Total Quantity', text: 'Sum of Qty across all lines, in the product\u2019s units.' },
                    { label: '20 · Grand Total Value', text: 'Sum of every line\u2019s Qty × Unit Cost — the total value of stock this entry puts on the books, in your company\u2019s currency and precision.' },
                ],
                tip: 'Grand Total Value should match the stock-take valuation sheet — if it doesn\u2019t, a line\u2019s quantity or unit cost is off.',
            },
            {
                id: 'os-actions',
                title: 'Save Actions',
                icon: Save,
                image: osActions,
                caption: 'Fields 21–23: cancel, save a draft to finish later, or post the stock now.',
                intro:
                    'Three ways out. Draft keeps your work without touching inventory; posting creates ' +
                    'the batches and is final.',
                bullets: [
                    { label: '21 · Cancel', text: 'Discards the form and returns to All Products — nothing is saved (an auto-loaded draft keeps its previously saved state).' },
                    { label: '22 · Create Draft Opening Stock', text: 'Saves the entry as a draft — it appears as an amber chip under Existing entries and can be finished or corrected later. Posting validation (like required expiry dates) is skipped; quantity and cost are still required. Saves are idempotent — a double-click or retry can\u2019t create two entries.' },
                    { label: '23 · Create Opening Stock', text: 'Validates every line, posts the entry, creates the stock batches at the chosen branch, and returns to All Products. Posted entries show as green chips and can no longer be edited.' },
                ],
                tip: 'Save a draft when you are mid-count or waiting on paperwork; post only once the physical count and costs are confirmed.',
            },
            {
                id: 'os-expired',
                title: 'Receiving Expired Stock — Confirmation',
                icon: AlertTriangle,
                image: osExpiredModal,
                caption: 'Fields 24–26: posting a line whose expiry date is already past triggers this confirmation.',
                intro:
                    'If any line\u2019s expiry date is already in the past when you post with ' +
                    'Create Opening Stock, the server refuses and asks whether you really meant it — ' +
                    'expired stock is received as unsellable. Drafts skip this check, so the warning ' +
                    'can also surface when you post a draft saved earlier.',
                bullets: [
                    { label: '24 · Warning message', text: 'Names the exact expiry date and product: \u201CExpiry date 2025-10-15 for Amoxicillin 250mg (100 caps) is already in the past. The batch will be posted as expired (unsellable) stock — confirm to proceed.\u201D' },
                    { label: '25 · Cancel', text: 'Closes the dialog and saves nothing — fix the expiry date on the line (it\u2019s usually a typo) and save again. The \u00D7 in the corner does the same.' },
                    { label: '26 · Receive as expired', text: 'Confirms the batch is genuinely expired — the save is retried with an explicit receive-expired flag, and the batch lands in inventory flagged unsellable so it can never reach a customer.' },
                ],
                tip: 'Expired batches received this way show up for write-off via stock adjustment — they will never appear in sale screens or POS search, which blocks expired stock automatically.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Opening stock is per product and per branch: branch selection is company-scoped, and only users with products.opening_stock see the action.',
                'Drafts are per product — reopening the page auto-loads the existing draft so there is never a duplicate; posting it flips the chip from amber to green.',
                'Batch fields matter downstream: expiry-tracked products need Exp Date to post, batch numbers drive traceability, and expired stock requires an explicit confirmation.',
                'Every save carries an idempotency key — refreshing, retrying, or double-clicking never double-posts stock.',
                'Quantities and values follow your company\u2019s currency, decimal precision, and date format throughout.',
            ],
        },
    },
    {
        id: 'print-labels',
        nav: 'Print Labels',
        title: 'Print Labels',
        tagline: 'Barcode stickers on sheets or thermal rolls — every field numbered',
        menuPath: 'POS → Print Labels  ·  or a product\u2019s row Actions → Print Labels',
        icon: Printer,
        intro:
            'Print Labels produces barcode stickers for your products — on A4 sticker sheets or ' +
            'continuous thermal rolls. The page exists when the Labels module is enabled for your ' +
            'company, and opens for users holding the label.view permission. Items reach the print ' +
            'queue three ways: the search box on this page, a product\u2019s row Actions → Print ' +
            'Labels on All Products, or Print Labels on a purchase / goods-received note (which pulls ' +
            'every received line with its quantities and batch dates). Prices print in your company\u2019s ' +
            'currency. Every control below carries a numbered badge — find the number, then read ' +
            'what it does here.',
        sections: [
            {
                id: 'lp-header',
                title: 'Page Header & Tabs',
                icon: Printer,
                image: plHeader,
                caption: 'Fields 1–3: the page title and the two tabs — Print Labels and Barcode Settings.',
                intro: 'The top of the page names the tool and holds the two areas it is split into.',
                bullets: [
                    { label: '1 · Header & description', text: '\u201CPrint Labels — print product barcode labels on sticker sheets or thermal rolls.\u201D Confirms where you are.' },
                    { label: '2 · Print Labels tab', text: 'The working tab — build a queue of products, choose what prints, pick the paper, preview, and print. Everything in the next four sections lives here.' },
                    { label: '3 · Barcode Settings tab', text: 'The paper presets — sticker size, sheet dimensions, and default barcode symbology. Covered in the last two sections of this guide.' },
                ],
                tip: 'You only need to visit Barcode Settings once per paper type — printing day-to-day happens entirely on the first tab.',
            },
            {
                id: 'lp-products',
                title: 'Products — the Print Queue',
                icon: Barcode,
                image: plProducts,
                caption: 'Fields 4–10: search to queue products, then set quantities and dates per line.',
                intro:
                    'The queue is the list of stickers you are about to print — one row per product, ' +
                    'with how many labels of each.',
                bullets: [
                    { label: '4 · Product search', text: 'Type a product name, SKU, or barcode — a live dropdown lists matches (searches the server, 300ms debounce). Click a match to queue it; clicking it again adds +1 to its label count instead of duplicating the row.' },
                    { label: '5 · Product', text: 'Queued product name with its SKU underneath — fixed once added.' },
                    { label: '6 · Barcode', text: 'The code that will be rendered on the sticker — the product\u2019s barcode, or its SKU when no barcode is stored.' },
                    { label: '7 · No. of Labels', text: 'How many stickers of this product to print (1–9999). The total across all rows shows on the Print button.' },
                    { label: '8 · Packing Date', text: 'Optional packed-on date — prints on the sticker only when the Packing date toggle (17) is on. Rows sent from a purchase or GRN arrive pre-filled from the batch.' },
                    { label: '9 · Expiry Date', text: 'Optional expiry — prints only when the Expiry date toggle (18) is on. Also pre-filled when the row came from a GRN batch.' },
                    { label: '10 · Remove row', text: 'The trash icon drops the product from the queue immediately.' },
                ],
                tip: 'The fastest way to label a goods receipt: open the GRN (or the purchase) and use its Print Labels action — every received line lands here with quantities and batch dates already filled.',
            },
            {
                id: 'lp-options',
                title: 'Information to Show in Labels',
                icon: Eye,
                image: plOptions,
                caption: 'Fields 11–18: eight checkboxes decide exactly what appears on each sticker.',
                intro:
                    'Each checkbox is one printed element. The first five are on by default; tick only ' +
                    'what fits your sticker size — a crowded label scans worse.',
                bullets: [
                    { label: '11 · Product name', text: 'The product\u2019s name at the top of the sticker.' },
                    { label: '12 · Product price', text: 'The selling price in your company\u2019s currency and precision (e.g. 12.50 SSP) — needed on shelf-edge stickers.' },
                    { label: '13 · Business name', text: 'Your company name across the top — branding for customer-facing items.' },
                    { label: '14 · Barcode graphic', text: 'The scannable bars themselves — effectively always on.' },
                    { label: '15 · Barcode number', text: 'The human-readable code printed under the bars — lets staff type it when a scan fails.' },
                    { label: '16 · Brand', text: 'The product\u2019s brand line — useful for shop-floor picking labels.' },
                    { label: '17 · Packing date', text: 'The per-row Packing Date from field 8 — for packed goods and food handling.' },
                    { label: '18 · Expiry date', text: 'The per-row Expiry Date from field 9 — essential on pharmacy and perishable stickers.' },
                ],
                tip: 'A minimal warehouse label: barcode graphic + number only. A shelf label for customers: name, price, and business name on top.',
            },
            {
                id: 'lp-layout',
                title: 'Paper Layout & Print Actions',
                icon: Settings2,
                image: plLayout,
                caption: 'Fields 19–22: pick the paper preset and symbology, preview the sheet, then print.',
                intro: 'The last row decides which paper the output is laid out for and sends it to the printer.',
                bullets: [
                    { label: '19 · Barcode setting', text: 'The paper preset — each entry is a preset from Barcode Settings, marked \u201C(roll)\u201D for continuous thermal rolls and \u201C— default\u201D on the preset that auto-loads. The default preset is pre-selected every visit.' },
                    { label: '20 · Barcode type', text: 'Auto uses each product\u2019s stored symbology, falling back to the preset\u2019s — or force one type for the whole run: Code 128 (auto), EAN-13, UPC-A, or Code 39. Codes that don\u2019t fit the forced symbology fall back to Code 128 automatically.' },
                    { label: '21 · Preview', text: 'Renders the exact print output below — check it before spending sticker paper. Disabled until at least one label is queued.' },
                    { label: '22 · Print (N)', text: 'Opens the printable sheet in a new browser window set to the preset\u2019s exact dimensions — N is the total label count across all queued rows. If nothing opens, allow popups for this site and click again.' },
                ],
                tip: 'First print on a new paper? Run one page on plain paper, hold it over the sticker sheet to the light, and adjust the preset\u2019s margins/gaps before the real run.',
            },
            {
                id: 'lp-preview',
                title: 'Preview — Exact Print Output',
                icon: Eye,
                image: plPreview,
                caption: 'Field 23: the rendered sheet, one sticker per queued label — what you see is what prints.',
                intro:
                    'Field 23 is the live preview: the real stickers laid out on the selected paper, ' +
                    'rendered by the same engine that produces the print file.',
                bullets: [
                    { label: '23 · Label preview', text: 'Every queued label repeated by its count — here 6 stickers: business name, product name, price (in your company currency), barcode graphic, and barcode number per sticker. Verify scannability and that text isn\u2019t clipped by the sticker size.' },
                ],
                tip: 'If a product name overflows its sticker, shorten the name, drop the Brand line, or pick a preset with a taller sticker.',
            },
            {
                id: 'lp-presets',
                title: 'Barcode Settings — Paper Presets',
                icon: Settings2,
                image: plPresets,
                caption: 'Fields 24–26: the Barcode Settings tab — saved paper layouts feeding field 19.',
                intro:
                    'The second tab holds your saved paper layouts. Each preset describes one sticker ' +
                    'sheet or thermal roll so printing lands exactly on the labels.',
                bullets: [
                    { label: '24 · New Setting', text: 'Opens the preset form (next section). Requires the label.manage permission — view-only users can print but not create presets.' },
                    { label: '25 · Preset table', text: 'One row per saved layout: Name (star = the default preset auto-selected on the Print tab), Type (Sheet or Continuous roll), Sticker size, Paper size, stickers Per row, and the Barcode symbology it defaults to. Searchable and sortable like every shared table.' },
                    { label: '26 · Row Actions', text: 'Each row\u2019s menu: Edit (reopens the form), Set Default (marks this preset as the auto-selected one), and Delete with a confirmation — also label.manage-gated.' },
                ],
                tip: 'Keep one preset per physical paper — renaming the paper\u2019s packaging (\u201CA4 Sheet — 24 labels\u201D) beats guessing dimensions later.',
            },
            {
                id: 'lp-preset-form',
                title: 'New / Edit Barcode Setting',
                icon: Pencil,
                image: plPresetForm,
                caption: 'Fields 27–41: the preset form — name and symbology up top, every inch dimension below.',
                intro:
                    'The preset defines one paper\u2019s geometry — measure the physical sheet once, save ' +
                    'it, and every future print lands on the stickers. All sizes are in inches.',
                bullets: [
                    { label: '27 · Setting name', text: 'A recognisable label — e.g. \u201C20 Labels per Sheet\u201D or the paper\u2019s product code.' },
                    { label: '28 · Description', text: 'Optional note — where this paper is used or which printer it\u2019s loaded in.' },
                    { label: '29 · Continuous feed / thermal roll', text: 'Tick for roll paper (thermal label printers) — the paper-size, per-row, margin, and gap fields hide because a roll has no fixed sheet; only sticker size applies.' },
                    { label: '30 · Default preset', text: 'Makes this the auto-selected preset when the Print tab opens — one default per company.' },
                    { label: '31 · Barcode type', text: 'The preset\u2019s symbology — used whenever the print run is on Auto (field 20) and a product has no stored type.' },
                    { label: '32 · Sticker width *', text: 'Width of one sticker, inches. Required.' },
                    { label: '33 · Sticker height *', text: 'Height of one sticker, inches. Required — too small and text clips.' },
                    { label: '34 · Paper width *', text: 'Sheet width (e.g. 8.27 for A4). Sheets only — hidden on rolls.' },
                    { label: '35 · Paper height *', text: 'Sheet height (e.g. 11.69 for A4). Sheets only.' },
                    { label: '36 · Stickers per row', text: 'How many stickers across each printed row — with the sticker width this fixes the column pitch.' },
                    { label: '37 · Top margin', text: 'Dead space above the first row of stickers — compensates for the sheet\u2019s unprintable edge.' },
                    { label: '38 · Left margin', text: 'Dead space before the first column.' },
                    { label: '39 · Row gap', text: 'Vertical gap between sticker rows.' },
                    { label: '40 · Column gap', text: 'Horizontal gap between sticker columns.' },
                    { label: '41 · Save', text: 'Stores the preset — it appears in field 19\u2019s dropdown immediately. Edit a preset any time from the list\u2019s Actions menu.' },
                ],
                tip: 'Measure with a ruler against the physical sheet: margins and gaps are the fields that fix \u201Cprints slightly off\u201D — a 0.05\u2033 tweak is usually enough.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Print Labels requires the Labels module enabled on your company plus the label.view permission; creating, editing, defaulting, or deleting presets needs label.manage.',
                'Three ways to fill the queue: the search box, a product\u2019s Actions → Print Labels, or Print Labels on a purchase/GRN (which also fills quantities and batch dates).',
                'Printing opens a new window with the sheet laid out to the preset\u2019s exact dimensions — allow popups for the app once and it works every time.',
                'Prices on stickers use your company\u2019s default currency and decimal precision; barcode values fall back to the SKU when a product has no barcode stored.',
                'Rows queued by product merge instead of duplicating — re-adding a product just raises its label count.',
            ],
        },
    },
    {
        id: 'sales',
        nav: 'Sales',
        title: 'Sales',
        tagline: 'Invoices, drafts, proformas, quotations, payments, and returns — the whole sell-side flow.',
        menuPath: 'POS → Sales (Drafts, Proforma, and Sales Returns live as tabs on the same page; Quotations is its own POS menu item)',
        icon: ShoppingCart,
        intro:
            'The Sales page is where completed sales land and where every related document type starts. The ' +
            'screenshots below walk the list, the row actions, payment collection, then each create/edit ' +
            'form — fields carry numbered badges and the bullets reference those numbers. Everything is ' +
            'scoped to your company and, where a branch is involved, the branch picked on the document.',
        sections: [
            {
                id: 'sl-list',
                title: 'Sales List',
                icon: ClipboardList,
                image: slList,
                caption: 'Fields 1–8: the Sales tab — completed and returned invoices with live tab counts.',
                intro:
                    'The Sales tab lists completed sales plus partially and fully returned ones. Tab badges ' +
                    'show live counts for the current filter set.',
                bullets: [
                    { label: '1 · Page header', text: 'Sales — manage sales transactions, invoices, and returns.' },
                    { label: '2 · New Sale', text: 'Opens the sale form — needs sales.create.' },
                    { label: '3 · Tabs', text: 'Sales, Drafts, Proforma, and Sales Returns — each tab only appears when you hold its permission (sales.manage, sales.drafts.manage, proforma.manage, sales_returns.manage).' },
                    { label: '4 · Filters', text: 'Company (fixed), Branch, Status, Payment status, Payment Method, Price Type (Retail/Wholesale), Customer, and Added By — all combinable.' },
                    { label: '5 · Toolbar', text: 'Title, invoice/customer search, a date-range picker, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '6 · Sales table', text: 'Invoice #, Customer, Branch, Sale Date, Price Type, Discount, Grand Total, Cash Paid, Balance Due, Method, Payment, and Status — with a totals footer summing the visible rows. Currency and dates follow company defaults.' },
                    { label: '7 · Row Actions', text: 'The per-sale menu — see the next section.' },
                    { label: '8 · Pagination', text: 'Records-per-page picker and range indicator.' },
                ],
            },
            {
                id: 'sl-actions',
                title: 'Sale Row Actions',
                icon: ListChecks,
                image: slActions,
                caption: 'Field 9: the full action menu on a sale row.',
                intro: 'What each row of the Sales table can do, in menu order.',
                bullets: [
                    { label: '9 · Actions menu', text: 'View opens the sale detail; Edit re-opens the form when the sale is still editable (completed edits ask for an audit reason). Print Invoice/Receipt, Print Packing Slip, and Print Delivery Note produce the document PDFs. View Payment lists collected payments; Payment records a new one (next section). Convert to Quotation, Make Draft, and Make Proforma copy the sale into that document type. Send Notification emails the customer. Return opens the return wizard pre-filled; Delete asks for confirmation first.' },
                ],
                tip: 'Options hide themselves when they do not apply — a fully-paid sale keeps Payment available for partial refunds context, but a sale with no balance skips nothing; the menu always reflects the row\u2019s real state.',
            },
            {
                id: 'sl-payment',
                title: 'Record a Payment',
                icon: CreditCard,
                image: slPayment,
                caption: 'Fields 10–17: the payment-collection modal on a sale with a balance due.',
                intro: 'Actions → Payment on a sale that still owes money opens this modal.',
                bullets: [
                    { label: '10 · Payment Date', text: 'When the money was received — defaults to today in the company timezone.' },
                    { label: '11 · Amount', text: 'Defaults to the outstanding balance; partial amounts leave the sale Partially Paid.' },
                    { label: '12 · Payment Method', text: 'Cash, Bank Transfer, Cheque, Mobile Money, and any tender configured for the company.' },
                    { label: '13 · Payment Account', text: 'The accounting account the money lands in — pre-filled from the method\u2019s mapped account when Accounting is enabled; "None — link later" keeps it unposted.' },
                    { label: '14 · Reference No', text: 'Cheque or transaction ID — optional.' },
                    { label: '15 · Collected By', text: 'Who took the money — defaults to you.' },
                    { label: '16 · Notes', text: 'Free-text note stored on the payment.' },
                    { label: '17 · Cancel / Record Payment', text: 'Record posts the payment, updates the sale\u2019s paid/balance figures, and — with Accounting on — writes the journal.' },
                ],
            },
            {
                id: 'sl-payments',
                title: 'Payment Records',
                icon: Banknote,
                image: slPayments,
                caption: 'Field 18: every payment collected against the sale.',
                intro: 'Actions → View Payment lists what was actually collected.',
                bullets: [
                    { label: '18 · Payment Records', text: 'Payment No (SP-…), Date, Method, Reference, Recorded By, Collected By, and Amount per payment, plus per-row print, edit, and delete icons and the Total Paid. Deleting a payment re-opens the balance and reverses its journal.' },
                ],
            },
            {
                id: 'sl-delete',
                title: 'Delete a Sale',
                icon: Trash2,
                image: slDelete,
                caption: 'Fields 19–20: the delete confirmation.',
                bullets: [
                    { label: '19 · Warning', text: 'Deleting a sale reverses its stock movements, batches, and payments — it is not a soft status change.' },
                    { label: '20 · Cancel / Delete', text: 'Delete moves the sale to the Recycle Bin, where it can be restored or purged permanently.' },
                ],
            },
            {
                id: 'cs-meta',
                title: 'Create Sale — Header',
                icon: Hash,
                image: csMeta,
                caption: 'Fields 1–6: the document header on the New Sale form (POS → Sales → New Sale).',
                bullets: [
                    { label: '1 · Invoice Number', text: 'Auto-assigned from the INV- sequence — read-only.' },
                    { label: '2 · Branch / Location', text: 'The selling branch; defaults to your working location (Head Office when none is set). Stock and invoice numbering follow this branch.' },
                    { label: '3 · Customer', text: 'Customer picker — leave on Walk-in Customer for counter sales.' },
                    { label: '4 · Sale Date', text: 'The transaction date in company date format; drives reporting and backdating rules.' },
                    { label: '5 · Price Type', text: 'Retail or Wholesale — line prices default from the matching product price.' },
                    { label: '6 · Items', text: 'Live count of cart lines — read-only.' },
                ],
            },
            {
                id: 'cs-lines',
                title: 'Create Sale — Line Items',
                icon: ListOrdered,
                image: csLines,
                caption: 'Fields 7–8: the product search and the cart table with a real row added.',
                bullets: [
                    { label: '7 · Product search', text: 'Type a name, SKU, or barcode and pick a result — sellable stock only; expired batches never appear.' },
                    { label: '8 · Line Items', text: 'Each row: product (click the name to edit price/discount/note), Batch selector (Auto = FEFO), available Stock, Qty, Unit Price, per-line Discount, Tax, and Line Total — with a remove-line action. Stock errors block a completed save but never a draft.' },
                ],
            },
            {
                id: 'cs-itemmodal',
                title: 'Create Sale — Edit a Line',
                icon: Pencil,
                image: csItemModal,
                caption: 'Fields 9–13: the per-item editor opened from the product name cell.',
                bullets: [
                    { label: '9 · Unit Price', text: 'Override the default price for this line.' },
                    { label: '10 · Discount Type', text: 'None, Fixed, or Percentage — shown as segmented buttons.' },
                    { label: '11 · Discount Value', text: 'Appears once a discount type is chosen; the label shows the unit (currency or %).' },
                    { label: '12 · Note', text: 'Line-level note kept on the item.' },
                    { label: '13 · Cancel / Apply', text: 'Apply writes the values back to the row — the Gross/Line Total preview above the buttons recalculates live.' },
                ],
            },
            {
                id: 'cs-discount-tax',
                title: 'Create Sale — Discount & Tax',
                icon: Percent,
                image: csDiscountTax,
                caption: 'Fields 14–15: document-level discount and order tax.',
                bullets: [
                    { label: '14 · Invoice Discount', text: 'Discount Type (None/Fixed/Percentage) plus Discount Value — applied to the whole invoice after line discounts.' },
                    { label: '15 · Order Tax', text: 'Order Tax Rate — pick from the company\u2019s tax rates; a grouped rate expands to its components.' },
                ],
            },
            {
                id: 'cs-shipping',
                title: 'Create Sale — Shipping Details',
                icon: Truck,
                image: csShipping,
                caption: 'Fields 16–22: delivery metadata for the sale.',
                bullets: [
                    { label: '16 · Sale Person', text: 'The rep credited with the sale — optional user picker.' },
                    { label: '17 · Shipping Address', text: 'Free-text delivery address.' },
                    { label: '18 · Shipping Charges', text: 'Added to the grand total.' },
                    { label: '19 · Shipping Status', text: 'Pending, In Transit, Delivered — drives delivery-note state.' },
                    { label: '20 · Delivered To', text: 'Recipient name or note.' },
                    { label: '21 · Delivery Person', text: 'Who carries it.' },
                    { label: '22 · Shipping Document', text: 'Reference number or document link for the shipment.' },
                ],
            },
            {
                id: 'cs-notes-pay',
                title: 'Create Sale — Notes & Payment',
                icon: FileText,
                image: csNotesPay,
                caption: 'Fields 23–24: internal notes and the collect-payment block.',
                bullets: [
                    { label: '23 · Notes', text: 'Internal note stored on the sale.' },
                    { label: '24 · Payment Collection', text: 'Tick Collect payment to take money at save time — reveals Method, Amount (defaults to the total), Deposit Into, Reference No, and Payment Date. Unticked, the sale saves unpaid and can be collected later from Actions → Payment.' },
                ],
            },
            {
                id: 'cs-summary',
                title: 'Create Sale — Summary & Actions',
                icon: Calculator,
                image: csSummary,
                caption: 'Fields 25–26: the live totals and the submit row.',
                bullets: [
                    { label: '25 · Financial Summary', text: 'Gross Subtotal, line and invoice discounts, tax, shipping, and Grand Total — recalculated on every edit, in company currency and precision.' },
                    { label: '26 · Action buttons', text: 'Cancel, Create Draft Sale, Save as Quotation, Save as Proforma, and Create Sale — one form feeds every downstream document type without re-typing the cart.' },
                ],
            },
            {
                id: 'dr-list',
                title: 'Drafts List',
                icon: FileText,
                image: drList,
                caption: 'Fields 1–8: the Drafts tab — parked sales with DRT- numbers.',
                intro:
                    'Drafts hold unfinished sales. They never deduct stock, never take payment, and convert to ' +
                    'real invoices on completion. The list shares the Sales table layout.',
                bullets: [
                    { label: '1 · Page header', text: 'Same Sales page — the tab context switches the action button.' },
                    { label: '2 · Create Draft', text: 'Opens the draft form — needs sales.drafts.manage.' },
                    { label: '3 · Tabs', text: 'Drafts shows its live count (1 here).' },
                    { label: '4 · Filters', text: 'Same filter set as Sales.' },
                    { label: '5 · Toolbar', text: 'Draft Sales title, search, date range, Columns, exports, Print.' },
                    { label: '6 · Drafts table', text: 'DRT- numbered rows — Invoice #, Customer, Branch, Sale Date, Price Type, Discount, Grand Total, paid/balance (always 0 paid), Method, Payment, Status — with the totals footer.' },
                    { label: '7 · Row Actions', text: 'The draft action menu — next section.' },
                    { label: '8 · Pagination', text: 'Records-per-page and range.' },
                ],
            },
            {
                id: 'dr-actions',
                title: 'Draft Row Actions',
                icon: ListChecks,
                image: drActions,
                caption: 'Field 9: the trimmed action set on a draft row.',
                bullets: [
                    { label: '9 · Draft actions', text: 'View and Edit re-open the draft; Convert to Sale completes it (stock is deducted and payment can be collected at that point); Print Invoice/Receipt for a preview; Delete removes the draft. No payment, return, or document-conversion actions — those exist only after completion.' },
                ],
            },
            {
                id: 'cd-meta',
                title: 'Create Draft — Header',
                icon: Hash,
                image: cdMeta,
                caption: 'Fields 1–6: the same header, issuing a DRT- number instead of INV-.',
                bullets: [
                    { label: '1 · Invoice Number', text: 'Auto-assigned from the draft sequence (DRT-…) — becomes a real INV- only on conversion.' },
                    { label: '2 · Branch / Location', text: 'Selling branch — defaults to the working location.' },
                    { label: '3 · Customer', text: 'Customer picker; walk-in allowed.' },
                    { label: '4 · Sale Date', text: 'Planned sale date.' },
                    { label: '5 · Price Type', text: 'Retail or Wholesale.' },
                    { label: '6 · Items', text: 'Live line count.' },
                ],
            },
            {
                id: 'cd-lines',
                title: 'Create Draft — Line Items',
                icon: ListOrdered,
                image: cdLines,
                caption: 'Fields 7–8: same cart as the sale form, without stock blocking.',
                bullets: [
                    { label: '7 · Product search', text: 'Same sellable-product search.' },
                    { label: '8 · Line Items', text: 'Identical columns and per-line editing — but draft mode skips stock validation entirely, so out-of-stock carts can be parked.' },
                ],
            },
            {
                id: 'cd-tail',
                title: 'Create Draft — Draft Mode & Save',
                icon: AlertTriangle,
                image: cdTail,
                caption: 'Fields 9–10: the draft banner and the save row.',
                bullets: [
                    { label: '9 · Draft mode banner', text: 'Reminder that no stock is deducted — stock validation, payment collection, and invoice printing are skipped until the sale completes from the Drafts tab.' },
                    { label: '10 · Cancel / Create Draft Sale', text: 'Saves the draft under its DRT- number; it re-opens in place on Edit, so re-saving updates rather than duplicating.' },
                ],
            },
            {
                id: 'pf-list',
                title: 'Proforma List',
                icon: FileText,
                image: pfList,
                caption: 'Fields 1–8: the Proforma tab inside Sales.',
                intro:
                    'Proforma invoices are pre-sale documents — sent to a customer for approval before stock ' +
                    'moves. They live on the Sales page\u2019s Proforma tab (proforma.manage).',
                bullets: [
                    { label: '1 · Page header', text: 'Sales page; the tab drives the context button.' },
                    { label: '2 · Create Proforma', text: 'Opens the proforma form.' },
                    { label: '3 · Tabs', text: 'Proforma sits beside Sales and Drafts.' },
                    { label: '4 · Filters', text: 'Company, Branch, Status (Draft, Sent, Accepted, Rejected, Expired, Converted).' },
                    { label: '5 · Toolbar', text: 'Proforma Invoices title, search, date range, Columns, exports, Print.' },
                    { label: '6 · Proformas table', text: 'Proforma #, Customer, Branch, Date, Valid Until, and Status.' },
                    { label: '7 · Row Actions', text: 'The proforma menu — next section.' },
                    { label: '8 · Pagination', text: 'Records-per-page and range.' },
                ],
            },
            {
                id: 'pf-actions',
                title: 'Proforma Row Actions',
                icon: ListChecks,
                image: pfActions,
                caption: 'Field 9: the proforma action menu.',
                bullets: [
                    { label: '9 · Proforma actions', text: 'View and Edit; Print Proforma; Send to Customer (marks it Sent); Accept and Reject record the customer\u2019s answer; Convert to Sale turns an accepted document into a real invoice; Delete removes it.' },
                ],
            },
            {
                id: 'cpf-meta',
                title: 'Create Proforma — Header',
                icon: Hash,
                image: cpfMeta,
                caption: 'Fields 1–9: the proforma document header.',
                bullets: [
                    { label: '1 · Proforma Number', text: 'Auto-assigned — read-only.' },
                    { label: '2 · Branch / Location', text: 'Issuing branch; defaults to the working location.' },
                    { label: '3 · Customer', text: 'Customer picker.' },
                    { label: '4 · Proforma Date', text: 'Document date.' },
                    { label: '5 · Items', text: 'Live line count.' },
                    { label: '6 · Valid Until', text: 'Optional expiry — "— No expiry —" keeps it open-ended; must be on or after the proforma date.' },
                    { label: '7 · Expected Ship Date', text: 'Optional promised-ship date shown on the document.' },
                    { label: '8 · Prepared By', text: 'The sales person credited — user picker.' },
                    { label: '9 · Payment Terms', text: 'Free-text terms line, e.g. "50% advance, 50% on delivery".' },
                ],
            },
            {
                id: 'cpf-lines',
                title: 'Create Proforma — Line Items',
                icon: ListOrdered,
                image: cpfLines,
                caption: 'Fields 10–11: product search and the shared cart.',
                bullets: [
                    { label: '10 · Product search', text: 'Same sellable-product search as the sale form.' },
                    { label: '11 · Line Items', text: 'Same cart columns — proformas price lines identically to sales but never touch stock.' },
                ],
            },
            {
                id: 'cpf-terms',
                title: 'Create Proforma — Discount, Tax & Terms',
                icon: Percent,
                image: cpfTerms,
                caption: 'Fields 12–14: totals-affecting fields and the document terms.',
                bullets: [
                    { label: '12 · Proforma Discount', text: 'Discount Type plus Value on the whole document.' },
                    { label: '13 · Order Tax', text: 'Order Tax Rate from the company tax rates.' },
                    { label: '14 · Terms & Notes', text: 'Terms printed on the proforma plus internal notes.' },
                ],
            },
            {
                id: 'cpf-summary',
                title: 'Create Proforma — Summary & Actions',
                icon: Calculator,
                image: cpfSummary,
                caption: 'Fields 15–16: totals and submit.',
                bullets: [
                    { label: '15 · Financial Summary', text: 'Live totals — same layout as the sale form.' },
                    { label: '16 · Action buttons', text: 'Cancel, Create Draft Proforma, or Create Proforma — the draft button saves without sending.' },
                ],
            },
            {
                id: 'q-list',
                title: 'Quotations List',
                icon: FileText,
                image: qList,
                caption: 'Fields 1–7: the standalone Quotations page (POS → Quotations).',
                intro:
                    'Quotations price a proposed sale for the customer and convert on acceptance. Unlike ' +
                    'proformas they are their own POS menu item — quotations.manage.',
                bullets: [
                    { label: '1 · Page header', text: 'Quotations — manage your sales quotations.' },
                    { label: '2 · New Quotation', text: 'Opens the quotation form.' },
                    { label: '3 · Filters', text: 'Company, Branch, Status (Draft, Sent, Accepted, Rejected, Expired, Converted).' },
                    { label: '4 · Toolbar', text: 'All Quotations title, search, date range, Columns, exports, Print.' },
                    { label: '5 · Quotations table', text: 'Quote #, Customer, Branch, Quote Date, Valid Until, and Status.' },
                    { label: '6 · Row Actions', text: 'The quotation menu — next section.' },
                    { label: '7 · Pagination', text: 'Records-per-page and range.' },
                ],
            },
            {
                id: 'q-actions',
                title: 'Quotation Row Actions',
                icon: ListChecks,
                image: qActions,
                caption: 'Field 8: the quotation action menu.',
                bullets: [
                    { label: '8 · Quotation actions', text: 'View and Edit; Print Quotation; Send to Customer; Convert to Sale on acceptance; Delete. A quotation past its Valid Until flips to Expired automatically.' },
                ],
            },
            {
                id: 'cq-meta',
                title: 'Create Quotation — Header',
                icon: Hash,
                image: cqMeta,
                caption: 'Fields 1–7: the quotation document header.',
                bullets: [
                    { label: '1 · Quote Number', text: 'Auto-assigned — read-only.' },
                    { label: '2 · Branch / Location', text: 'Issuing branch.' },
                    { label: '3 · Customer', text: 'Customer picker.' },
                    { label: '4 · Quote Date', text: 'Document date.' },
                    { label: '5 · Valid Until Date', text: 'Expiry for the offer — required to be on or after the quote date.' },
                    { label: '6 · Prepared By', text: 'The sales person credited.' },
                    { label: '7 · Items', text: 'Live line count.' },
                ],
            },
            {
                id: 'cq-lines',
                title: 'Create Quotation — Line Items',
                icon: ListOrdered,
                image: cqLines,
                caption: 'Fields 8–9: product search and the shared cart.',
                bullets: [
                    { label: '8 · Product search', text: 'Same sellable-product search.' },
                    { label: '9 · Line Items', text: 'Same cart columns and per-line editing as the sale form.' },
                ],
            },
            {
                id: 'cq-terms',
                title: 'Create Quotation — Discount, Tax & Terms',
                icon: Percent,
                image: cqTerms,
                caption: 'Fields 10–12: totals fields and printed terms.',
                bullets: [
                    { label: '10 · Quote Discount', text: 'Document-level Discount Type plus Value.' },
                    { label: '11 · Order Tax', text: 'Order Tax Rate from the company tax rates.' },
                    { label: '12 · Terms & Notes', text: 'Terms printed on the quotation plus internal notes.' },
                ],
            },
            {
                id: 'cq-summary',
                title: 'Create Quotation — Summary & Actions',
                icon: Calculator,
                image: cqSummary,
                caption: 'Fields 13–14: totals and submit.',
                bullets: [
                    { label: '13 · Financial Summary', text: 'Live totals — same layout as the sale form.' },
                    { label: '14 · Action buttons', text: 'Cancel, Create Draft Quotation, or Create Quotation.' },
                ],
            },
            {
                id: 'rt-list',
                title: 'Sales Returns List',
                icon: Undo2,
                image: rtList,
                caption: 'Fields 1–8: the Sales Returns tab inside Sales.',
                intro:
                    'Returns reverse part or all of a sale — stock, money, and journals — under ' +
                    'sales_returns.manage. The tab lives inside the Sales page.',
                bullets: [
                    { label: '1 · Page header', text: 'Sales page, returns context.' },
                    { label: '2 · New Return', text: 'Opens the two-step return wizard (find invoice → pick items).' },
                    { label: '3 · Tabs', text: 'Sales Returns beside Proforma.' },
                    { label: '4 · Filters', text: 'Company, Branch, Status (Draft, Completed, Cancelled), Added By.' },
                    { label: '5 · Toolbar', text: 'Return No/invoice/customer search, date range, Columns, exports, Print.' },
                    { label: '6 · Returns table', text: 'Return No., Original Invoice, Customer, Branch, Return Date, Return Total, Refund, Refund Method, Status, Added On, Added By.' },
                    { label: '7 · Row actions', text: 'Inline icons — View, Print PDF, and Cancel Return on a live return.' },
                    { label: '8 · Pagination', text: 'Records-per-page and range.' },
                ],
            },
            {
                id: 'rt-view',
                title: 'View a Return',
                icon: Eye,
                image: rtView,
                caption: 'Fields 9–15: the return detail page.',
                bullets: [
                    { label: '9 · Return number', text: 'SR-… identifier with its status chip.' },
                    { label: '10 · Print PDF', text: 'The return document.' },
                    { label: '11 · Return Information', text: 'Return Number, Return Date, Reason, and Processed By.' },
                    { label: '12 · Original Sale', text: 'Invoice No., Sale Date, Customer, Original Total, and amount Paid — links back to the sale.' },
                    { label: '13 · Returned Items', text: 'Product, Qty, Unit Price, Discount, Tax, Total, and the recorded Condition.' },
                    { label: '14 · Financial Summary', text: 'Gross/Discount/Tax → Return Total, then the effect on the sale: Original Sale, Net Sale After Return, Previously Paid, and the New Customer Due.' },
                    { label: '15 · Refund Information', text: 'The refund record — or, as here, "No Refund Required" when the return only reduces an unpaid balance.' },
                ],
            },
            {
                id: 'rt-search',
                title: 'Create Return — Find the Invoice',
                icon: Search,
                image: rtSearch,
                caption: 'Fields 1–3: step 1 of the wizard.',
                bullets: [
                    { label: '1 · Search Original Invoice', text: 'Returns always hang off a completed sale.' },
                    { label: '2 · Invoice input', text: 'Type the exact invoice number, e.g. INV-2026-00019 — the match must be exact.' },
                    { label: '3 · Search', text: 'Loads the sale and advances to the return form.' },
                ],
            },
            {
                id: 'rt-meta',
                title: 'Create Return — Details',
                icon: Hash,
                image: rtMeta,
                caption: 'Fields 4–7: the return header once an invoice loads.',
                bullets: [
                    { label: '4 · Invoice Number', text: 'The sale being returned — read-only.' },
                    { label: '5 · Customer', text: 'Inherited from the sale — read-only.' },
                    { label: '6 · Return Date', text: 'When the goods came back — defaults to today.' },
                    { label: '7 · Reason', text: 'Customer Return, Damaged, Wrong Product, Defective, Wrong Size, or Other — required.' },
                ],
            },
            {
                id: 'rt-items',
                title: 'Create Return — Items & Exchange',
                icon: Package,
                image: rtItems,
                caption: 'Fields 8–9: per-line return quantities and the optional exchange cart.',
                bullets: [
                    { label: '8 · Returnable items', text: 'Each sale line shows Sold, already Returned, Returnable, Unit Price, a Return Qty input, and a Condition select — Resalable restores stock and reverses COGS; Damaged/Defective/Expired/Other writes the units off.' },
                    { label: '9 · Replacement Items', text: 'Tick "Exchange — take replacement items in the same transaction" to build a second cart: the return credit applies to the new items first and any difference is collected or kept as store credit.' },
                ],
            },
            {
                id: 'rt-refund',
                title: 'Create Return — Refund & Submit',
                icon: CreditCard,
                image: rtRefund,
                caption: 'Fields 10–14: money out and the submit row.',
                bullets: [
                    { label: '10 · Refund Method', text: 'Shown only when money actually goes back — Refund Method, Pay From Account, and Reference No, with the computed Refund Amount.' },
                    { label: '11 · Notes', text: 'Free-text note on the return.' },
                    { label: '12 · Return Impact on Original Sale', text: 'Preview of the sale after return: Original Sale Total, Less Return Total, Net Sale After Return, Previously Paid, and New Customer Due — the sale\u2019s status flips to partially or fully returned accordingly.' },
                    { label: '13 · Financial Summary', text: 'The return\u2019s own totals — Gross Subtotal, discounts, tax, Return Total, Refund to Customer, and New Customer Due.' },
                    { label: '14 · Cancel / Create Sales Return', text: 'Creates the return, restores or writes off stock by condition, posts the refund journal when one applies, and updates the original sale.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Each document type is permission-gated: sales.manage for sales, sales.drafts.manage for drafts, proforma.manage for proformas, quotations.manage for quotations, and sales_returns.manage for returns — tabs and menu items hide without the grant.',
                'Drafts, proformas, and quotations never deduct stock; only a completed sale (or a completed return) moves inventory and posts journals.',
                'Amounts render in the company default currency and decimal precision; dates follow the company date format and timezone.',
                'Convert to Quotation / Make Draft / Make Proforma and Save as Quotation / Save as Proforma let one cart become any document type without re-entering lines.',
                'Deleting a sale reverses its stock, batches, and payments and sends it to the Recycle Bin; deleting a payment re-opens the sale\u2019s balance.',
            ],
        },
    },
    {
        id: 'purchases',
        nav: 'Purchases',
        title: 'Purchases',
        tagline: 'Purchase orders, goods receiving (GRNs), supplier payments, and completed purchases — the whole buy-side flow.',
        menuPath: 'POS → Purchases (Purchase Orders, Receive Purchase, and Completed Purchases are tabs on one page)',
        icon: ShoppingBag,
        intro:
            'The Purchases page covers ordering stock from suppliers, recording deliveries as goods received ' +
            'notes, and paying supplier balances. The screenshots below walk each tab, the create-order form, ' +
            'the three-step receiving form, and the GRN register — fields carry numbered badges and the ' +
            'bullets reference those numbers. Everything is scoped to your company and, where a branch is ' +
            'involved, the branch picked on the order.',
        sections: [
            {
                id: 'pu-list',
                title: 'Purchase Orders List',
                icon: ClipboardList,
                image: poList,
                caption: 'Fields 1–8: the Purchase Orders tab — open and partially-received orders with live tab counts.',
                intro:
                    'The Purchase Orders tab lists orders still in progress — Pending, Ordered, and ' +
                    'Partially Received rows — plus fully-received ones until they are filtered out. ' +
                    'Received stock moves the order toward the Completed Purchases tab.',
                bullets: [
                    { label: '1 · Page header', text: 'Purchases — manage purchase orders, receive inventory, and track completed purchases.' },
                    { label: '2 · Create Purchase Order', text: 'Opens the order form — needs purchases.order.create. Only shows on the Purchase Orders tab.' },
                    { label: '3 · Tabs', text: 'Purchase Orders, Receive Purchase, and Completed Purchases with live counts — each tab only appears when you hold its permission (purchases.order.manage, purchases.receive.manage, purchases.completed.manage).' },
                    { label: '4 · Filters', text: 'Company (fixed), Branch, Status, Supplier, payment Method, and Added By — all combinable.' },
                    { label: '5 · Toolbar', text: 'Title, PO/GRN/supplier search, a date-range picker on the order date, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '6 · Orders table', text: 'PO Number, Supplier, Branch, Order Date, Expected, Status, Method (payment methods used so far), Payment status, Items, Remaining Qty (ordered minus received), and Grand Total — with a totals footer. Partially-received rows show the received grand total under a struck-through order total.' },
                    { label: '7 · Row Actions', text: 'The per-order menu — see the next section. Clicking the row itself opens the quick view.' },
                    { label: '8 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'pu-actions',
                title: 'Order Row Actions',
                icon: Menu,
                image: poActions,
                caption: 'Field 9: the actions menu on an Ordered purchase order.',
                bullets: [
                    { label: '9 · Actions menu', text: 'View opens the full order page; Edit reopens the form (Pending and Ordered orders only, needs purchases.order.edit); Receive jumps straight into the receiving form for this order (Ordered and Partially Received, needs purchases.receive.create); Delete reverses the order — including any received stock — and needs purchases.order.delete.' },
                ],
            },
            {
                id: 'pu-quickview',
                title: 'Order Quick View',
                icon: Eye,
                image: poViewModal,
                caption: 'Field 10: the row-click quick view — the full order in a modal.',
                bullets: [
                    { label: '10 · Quick view', text: 'Clicking a table row opens the Purchase Order Details modal — header, status/payment badges, line items, notes, shipping details, and the financial summary — without leaving the list. Use Close or the × to return.' },
                ],
            },
            {
                id: 'pu-delete',
                title: 'Delete Purchase Order',
                icon: Trash2,
                image: poDelete,
                caption: 'Fields 11–12: the delete confirmation.',
                bullets: [
                    { label: '11 · Warning', text: 'Deleting a purchase order that has received stock reverses all received records and stock movements — the warning spells this out before you commit.' },
                    { label: '12 · Cancel / Delete', text: 'Cancel closes the dialog; Delete confirms. Deleted orders land in the Recycle Bin where they can be restored or purged.' },
                ],
            },
            {
                id: 'pu-view',
                title: 'View Purchase Order',
                icon: FileText,
                image: poView,
                caption: 'Fields 1–5: the full order page reached from the View row action.',
                bullets: [
                    { label: '1 · Title', text: 'Purchase Order — PO-… with the order number. Back to List returns to the orders tab.' },
                    { label: '2 · Header info', text: 'PO Number, Branch / Location, Supplier, Order Date, and Expected Delivery — plus status, payment status, and the creating user.' },
                    { label: '3 · Line Items', text: 'Every ordered line: product, qty, unit cost, discount, tax, and line total.' },
                    { label: '4 · Financial Summary', text: 'Gross subtotal, line discount, net subtotal, line tax, invoice discount, order tax, shipping, grand total, total paid, and balance due. Partially-received orders label the totals as Received amounts.' },
                    { label: '5 · Action bar', text: 'Print (purchases.order.print), Edit Order (Pending/Ordered + purchases.order.edit), and Receive Stock (Ordered/Partially Received + purchases.receive.create) — Receive Stock opens the same GRN form as the Receive Purchase tab.' },
                ],
            },
            {
                id: 'cpo-meta',
                title: 'Create Order — Header',
                icon: Truck,
                image: cpoMeta,
                caption: 'Fields 1–5: order header details.',
                bullets: [
                    { label: '1 · PO Number', text: 'Auto-generated (PO-YYYY-NNNN) and read-only.' },
                    { label: '2 · Branch / Location', text: 'Which branch the stock will be received into — defaults to your working branch; branch-restricted users must pick one before saving.' },
                    { label: '3 · Supplier', text: 'Required — pick from active suppliers. Selecting a supplier also enables previous-price hints on the line items.' },
                    { label: '4 · Order Date', text: 'Required — the date the order is placed (company date format).' },
                    { label: '5 · Expected Delivery', text: 'Optional — must be on/after the order date; drives the Expected column on the list.' },
                ],
            },
            {
                id: 'cpo-lines',
                title: 'Create Order — Line Items',
                icon: Package,
                image: cpoLines,
                caption: 'Fields 6–7: the product search and order lines.',
                bullets: [
                    { label: '6 · Product search', text: 'Search by name, SKU, or barcode to add a line — an exact single match is added automatically.' },
                    { label: '7 · Line Items', text: 'Per line: qty, unit cost, discount type/value, and tax rate. When a supplier is selected, a "last received/ordered" hint shows under the cost so you can compare the previous price paid. Add Blank Row inserts an empty line.' },
                ],
            },
            {
                id: 'cpo-terms',
                title: 'Create Order — Discount & Tax',
                icon: Percent,
                image: cpoTerms,
                caption: 'Fields 8–9: order-level discount and tax.',
                bullets: [
                    { label: '8 · Invoice Discount', text: 'Order-wide discount — None, Fixed amount, or Percentage — applied after the line totals.' },
                    { label: '9 · Order Tax', text: 'Order-wide tax rate from the company’s active tax rates — applied on top of line taxes.' },
                ],
            },
            {
                id: 'cpo-shipping',
                title: 'Create Order — Shipping',
                icon: Truck,
                image: cpoShipping,
                caption: 'Fields 10–15: delivery tracking details.',
                bullets: [
                    { label: '10 · Shipping Address', text: 'Where the supplier should deliver.' },
                    { label: '11 · Shipping Charges', text: 'Extra cost added to the grand total (company currency).' },
                    { label: '12 · Shipping Status', text: 'Pending, In Transit, Delivered, or Cancelled — a tracking flag, it does not change stock.' },
                    { label: '13 · Delivered To', text: 'Recipient name at the delivery point.' },
                    { label: '14 · Delivery Person', text: 'Driver or courier name.' },
                    { label: '15 · Shipping Document', text: 'Tracking number or delivery-note reference.' },
                ],
            },
            {
                id: 'cpo-tail',
                title: 'Create Order — Notes, Summary & Save',
                icon: Calculator,
                image: cpoTail,
                caption: 'Fields 16–18: notes, the financial summary, and the save buttons.',
                bullets: [
                    { label: '16 · Notes & Payment Terms', text: 'Free-text notes — payment terms, supplier promises, anything the receiving team should see.' },
                    { label: '17 · Order Financial Summary', text: 'Live recalculation of gross, discounts, taxes, shipping, and the grand total as lines change.' },
                    { label: '18 · Save buttons', text: 'Create Draft Purchase Order saves a Pending order you can still edit freely; Create Purchase Order places it as Ordered — the status that unlocks receiving. Both are idempotent — double-clicks cannot create duplicates.' },
                ],
            },
            {
                id: 'rc-picker',
                title: 'Receive — Step 1: Pick the Order',
                icon: Inbox,
                image: rcPicker,
                caption: 'Fields 1–5: the Goods Receiving Entry header.',
                intro:
                    'The Receive Purchase tab (and the Receive row action) opens the GRN form. It always ' +
                    'starts at Step 1 — pick the purchase order the delivery belongs to. The GRN number in ' +
                    'the title is assigned up front.',
                bullets: [
                    { label: '1 · Supplier', text: 'Fills in once a PO is chosen — locked to the order’s supplier.' },
                    { label: '2 · PO Reference', text: 'Searchable picker listing only receivable orders — Ordered and Partially Received. Fully-received orders never appear.' },
                    { label: '3 · Branch / Location', text: 'Read-only — comes from the order; received stock lands in this branch.' },
                    { label: '4 · Delivery Note / Invoice #', text: 'The supplier’s delivery-note or invoice number for this shipment — stored on the GRN.' },
                    { label: '5 · Received Date', text: 'Date the goods physically arrived — drives stock-movement dating, expiry checks, and payment-date validation.' },
                ],
            },
            {
                id: 'rc-grid',
                title: 'Receive — Step 2: Receiving Grid',
                icon: PackageCheck,
                image: rcGrid,
                caption: 'Fields 6–9: per-line receiving with batch/expiry capture.',
                intro:
                    'Once a PO loads, every order line appears with what was ordered, already received, ' +
                    'and remaining. Fill All Remaining tops up every line in one click.',
                bullets: [
                    { label: '6 · Receiving Grid', text: 'Columns: product (with Batch/Expiry tracking chips), Ordered, Recd, Remaining, Recv Now, Gross Cost, per-line Discount, Net Unit, Batch #, MFG Date, and Exp Date.' },
                    { label: '7 · Recv Now', text: 'Units arriving now — cannot exceed the remaining qty; only lines with a quantity post to stock.' },
                    { label: '8 · Batch #', text: 'Batch/lot number for batch-tracked products (required when the chip shows Batch); shows N/A otherwise.' },
                    { label: '9 · Exp Date', text: 'Required for expiry-tracked products and must be after the received date — expired stock is refused at save; MFG date must be earlier.' },
                ],
            },
            {
                id: 'rc-terms',
                title: 'Receive — Step 3: Order Terms',
                icon: Percent,
                image: rcTerms,
                caption: 'Fields 10–12: the PO’s own discount, tax, and shipping — read-only.',
                bullets: [
                    { label: '10 · Invoice Discount (from PO)', text: 'The order-level discount recorded on the PO — shown for reference while you receive.' },
                    { label: '11 · Order Tax (from PO)', text: 'The order-level tax rate on the PO.' },
                    { label: '12 · Shipping Details (from PO)', text: 'Shipping address, charges, status, delivered-to, delivery person, and document carried over from the order — edit them on the PO itself if the delivery details changed.' },
                ],
            },
            {
                id: 'rc-notes',
                title: 'Receive — Notes & Payment Toggle',
                icon: FileText,
                image: rcNotes,
                caption: 'Fields 13–14: receiving notes and the payment-collection toggle.',
                bullets: [
                    { label: '13 · Notes', text: 'Receiving notes — discrepancies, damaged cartons, vendor remarks — saved on the GRN.' },
                    { label: '14 · Payment Collection', text: 'The “Collect payment now” checkbox reveals the payment block — record the supplier payment in the same step that stocks the goods.' },
                ],
            },
            {
                id: 'rc-pay',
                title: 'Receive — Payment Fields',
                icon: Banknote,
                image: rcPay,
                caption: 'Fields 15–19: the payment block after toggling collection on.',
                bullets: [
                    { label: '15 · Method', text: 'Cash, bank transfer, cheque, mobile money, and other tender types — each maps to a payment account.' },
                    { label: '16 · Amount', text: 'Defaults offered are the receipt value or the full PO balance — the payment may not exceed the remaining balance due.' },
                    { label: '17 · Reference No', text: 'Optional transaction/cheque reference.' },
                    { label: '18 · Payment Date', text: 'Required when collecting — defaults to today in the company timezone.' },
                    { label: '19 · Payment Notes', text: 'Optional remarks stored on the payment record.' },
                ],
            },
            {
                id: 'rc-summary',
                title: 'Receive — Summary & Post',
                icon: Calculator,
                image: rcSummary,
                caption: 'Fields 20–21: the receiving summary and the post button.',
                bullets: [
                    { label: '20 · Receiving & Payment Summary', text: 'This-receipt totals (qty, gross, discounts, net) plus the PO-level roll-up — subtotal, invoice discount, order tax, shipping, grand total, already paid, balance due, and what the new payment leaves outstanding.' },
                    { label: '21 · Action bar', text: 'Cancel abandons the entry; Edit Order jumps back to the order form (when editable); Process Receipt & Payment creates the GRN, posts the stock movements, and records the payment — idempotent, so retries can never double-receive. The PO status flips to Partially or Fully Received automatically.' },
                ],
            },
            {
                id: 'cp-list',
                title: 'Completed Purchases List',
                icon: PackageCheck,
                image: cpList,
                caption: 'Fields 1–7: the Completed Purchases tab — orders that have received stock.',
                intro:
                    'The Completed Purchases tab lists every order with received stock — fully received, ' +
                    'partially received, and cancelled — with what was paid against each.',
                bullets: [
                    { label: '1 · Page header', text: 'Same Purchases header — the create button only shows on the Purchase Orders tab.' },
                    { label: '2 · Tabs', text: 'The count badge shows how many orders have received stock.' },
                    { label: '3 · Filters', text: 'Same five filters as the orders tab, except Status is limited to Fully Received, Partially Received, and Cancelled.' },
                    { label: '4 · Toolbar', text: 'Search PO, GRN, or supplier; date range; columns; CSV/Excel/PDF; print.' },
                    { label: '5 · Completed table', text: 'GRN / PO shows each goods received note stacked over its order; then Supplier, Branch, Grand Total (received total when partially received), Cash Paid, Balance Due (red when outstanding), Payment status, Items, and Added On — with grand/paid/balance totals in the footer.' },
                    { label: '6 · Row Actions', text: 'The per-row menu — the next sections cover payments from here.' },
                    { label: '7 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'cp-actions',
                title: 'Completed Row Actions',
                icon: Menu,
                image: cpActions,
                caption: 'Field 8: the actions menu on a partially-paid completed purchase.',
                bullets: [
                    { label: '8 · Actions menu', text: 'View opens the completed-purchase page; Receive More appears on partially-received orders; View Payment lists the recorded payments (only when money has been paid); Payment opens the add-payment modal (only while a balance is due); Delete reverses the purchase — received stock included. Each item checks its permission (purchases.completed.*, purchases.order.payment, purchases.receive.create).' },
                ],
            },
            {
                id: 'cp-payment',
                title: 'Record a Supplier Payment',
                icon: Banknote,
                image: cpPayment,
                caption: 'Fields 9–15: the Add Payment modal.',
                intro:
                    'The Payment action opens the shared payment modal showing the supplier, the order ' +
                    'summary (grand total, paid, balance due), and the payment fields below.',
                bullets: [
                    { label: '9 · Payment Date', text: 'Defaults to today (company timezone) — backdate if the money left earlier.' },
                    { label: '10 · Amount', text: 'The payment amount — must be positive and cannot exceed the balance due.' },
                    { label: '11 · Payment Method', text: 'Cash, bank transfer, cheque, mobile money, card, or credit — drives the account suggestion.' },
                    { label: '12 · Payment Account', text: 'Which account the money comes out of — defaults to the method’s mapped account, or “None — link later” to record without an accounting link.' },
                    { label: '13 · Reference No', text: 'Optional transaction/cheque reference.' },
                    { label: '14 · Notes', text: 'Optional remarks on the payment.' },
                    { label: '15 · Cancel / Record Payment', text: 'Record Payment saves with an idempotency key — retries can never double-post — and refreshes the row’s paid/balance columns.' },
                ],
            },
            {
                id: 'cp-payments',
                title: 'Payment Records',
                icon: Receipt,
                image: cpPayments,
                caption: 'Field 16: the Payment Records modal on a paid purchase.',
                bullets: [
                    { label: '16 · Payment Records', text: 'Every payment against the order — payment number, date, method, reference, amount — with per-row print, edit, and delete (purchases.order.payment). The header shows the order summary so you can see what remains outstanding.' },
                ],
            },
            {
                id: 'cp-quickview',
                title: 'Completed Quick View',
                icon: Eye,
                image: cpViewModal,
                caption: 'Field 17: the row-click quick view.',
                bullets: [
                    { label: '17 · Quick view', text: 'Clicking a row opens the Completed Purchase Details modal — the same content as the full view page: received items, GRN history, notes, and the received financial summary.' },
                ],
            },
            {
                id: 'cp-delete',
                title: 'Delete Completed Purchase',
                icon: Trash2,
                image: cpDelete,
                caption: 'Fields 18–19: deleting a purchase with received stock.',
                bullets: [
                    { label: '18 · Warning', text: 'Same delete dialog — on a completed purchase it explicitly warns that all received records and stock movements will be reversed.' },
                    { label: '19 · Cancel / Delete', text: 'Delete sends the order and its GRNs to the Recycle Bin; the stock comes back out of inventory.' },
                ],
            },
            {
                id: 'cv-page',
                title: 'Completed Purchase Page',
                icon: FileText,
                image: cvPage,
                caption: 'Fields 1–5: the full completed-purchase view.',
                bullets: [
                    { label: '1 · Title', text: 'Completed Purchase — PO-… ; Back to List returns to the completed tab.' },
                    { label: '2 · Received Items', text: 'Ordered vs received per line, remaining qty (a tick when fully received), unit cost, and the received line total.' },
                    { label: '3 · GRN History', text: 'Every goods received note against the order — GRN number, received date, who received it, supplier invoice #, item count, and net amount.' },
                    { label: '4 · Received Financial Summary', text: 'Received qty and value, discounts and tax actually received, the received grand total, total paid, and the balance still due.' },
                    { label: '5 · Action bar', text: 'Print Labels (queues the received products for barcode labels — Labels module), Print (purchases.completed.print), and Edit Order / Receive More when the order state still allows them.' },
                ],
            },
            {
                id: 'grn-list',
                title: 'Goods Received Notes',
                icon: PackageOpen,
                image: grnList,
                caption: 'Fields 1–6: the GRN register — every stock receipt.',
                intro:
                    'Goods Received Notes is the register of every receipt posted through the receiving ' +
                    'form — the audit trail behind the completed-purchase quantities.',
                bullets: [
                    { label: '1 · Page header', text: 'Goods Received Notes — stock receipt history.' },
                    { label: '2 · Filters', text: 'Company (fixed), Branch, and Added By.' },
                    { label: '3 · Toolbar', text: 'GRN/invoice/supplier search, date range on the received date, columns, exports, print.' },
                    { label: '4 · GRN table', text: 'GRN Number, PO Reference, Supplier, Invoice #, Received Date, and Net Amount.' },
                    { label: '5 · Row Actions', text: 'View opens the GRN page; Delete reverses the receipt — stock movements roll back and the purchase order status is recalculated.' },
                    { label: '6 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'grn-view',
                title: 'GRN Detail',
                icon: PackagePlus,
                image: grnView,
                caption: 'Fields 7–11: a single goods received note.',
                bullets: [
                    { label: '7 · Title', text: 'GRN — GRN-… ; Back to List returns to the register.' },
                    { label: '8 · Header info', text: 'GRN number, supplier, PO reference, and received date — plus the supplier invoice # and the user who received it.' },
                    { label: '9 · Received Items', text: 'Qty received, gross/net unit cost, per-line discount, and the captured batch / MFG / expiry details per line.' },
                    { label: '10 · Financial Summary', text: 'Total gross amount, total discount, and the net value added to stock — the figure inventory was increased by.' },
                    { label: '11 · Linked Payments', text: 'Payments attached to this receipt — number, date, method, reference, amount — when payment was collected during receiving. The Print Labels button queues these products for barcode labels.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Order → Receive → Pay: the three tabs mirror the lifecycle. An order only reaches Completed Purchases once stock is received; payment can happen during receiving or any time after from the row actions.',
                'Everything is company- and branch-scoped — received stock lands in the order\u2019s branch, and branch-restricted users must pick a branch before saving an order.',
                'Partially-received orders track received totals separately — the struck-through figure is the full order value, the coloured one is what has actually arrived.',
                'Deletes are reversible through the Recycle Bin, but they do roll back the GRNs and the stock movements behind them.',
            ],
        },
    },
    {
        id: 'stock-transfers',
        nav: 'Stock Transfer',
        title: 'Stock Transfers',
        tagline: 'Move stock between the head office and branches — draft, dispatch, receive, and cancel.',
        menuPath: 'POS → Stock Transfer',
        icon: ArrowLeftRight,
        intro:
            'The Stock Transfer page manages physical stock movement between your company-level stock ' +
            '(Head Office) and real branches, or between branches. The screenshots below walk the list, ' +
            'the row actions, the receive/cancel/delete modals, the view page, and the create form — ' +
            'fields carry numbered badges and the bullets reference those numbers. Transfers deduct from ' +
            'the source on dispatch and only add to the destination on receipt.',
        sections: [
            {
                id: 'st-list',
                title: 'Stock Transfers List',
                icon: ClipboardList,
                image: stList,
                caption: 'Fields 1–7: the transfer register — every draft, in-transit, and completed transfer.',
                intro:
                    'The register lists every transfer for the company, newest first. The seeded rows show ' +
                    'an in-transit dispatch (STR-2026-00002) and a draft (STR-2026-00001) both bound for ' +
                    'Bentiu Branch.',
                bullets: [
                    { label: '1 · Page header', text: 'Stock Transfers — transfer physical stock between internal company locations; validates source balances and requires destination acceptance.' },
                    { label: '2 · New Transfer', text: 'Opens the transfer form — needs stock_transfer.create.' },
                    { label: '3 · Filters', text: 'Company (fixed), Branch, Status (Draft, In Transit, Completed, Partially Received, Cancelled), and Added By — all combinable.' },
                    { label: '4 · Toolbar', text: 'Title, transfer-number search, a dispatch-date range picker, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '5 · Transfers table', text: 'Transfer #, Branch, From, To, Dispatch Date, Total Qty, Total Value, and Status — plus the Added On / Added By audit columns. Values use your default currency and dates use the company format/timezone.' },
                    { label: '6 · Row Actions', text: 'The per-transfer menu — see the next section. Items shown depend on the transfer\u2019s status.' },
                    { label: '7 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'st-actions',
                title: 'Transfer Row Actions',
                icon: Menu,
                image: stActions,
                caption: 'Field 8: the actions menu on an In Transit transfer.',
                bullets: [
                    { label: '8 · Actions menu', text: 'View opens the full transfer page; Edit reopens the form (Draft only, needs stock_transfer.edit); Print Waybill produces the dispatch document (stock_transfer.print); Receive Stock opens the receipt modal (In Transit / Partially Received, needs stock_transfer.receive); Cancel stops the transfer (Draft and In Transit, needs stock_transfer.cancel); Delete removes a Draft (stock_transfer.delete) — deleted transfers land in the Recycle Bin.' },
                ],
            },
            {
                id: 'st-receive',
                title: 'Receive Stock Modal',
                icon: PackageCheck,
                image: stReceive,
                caption: 'Fields 9–10: confirming what actually arrived at the destination.',
                bullets: [
                    { label: '9 · Receipt grid', text: 'Each transferred line with its batch and the quantity dispatched — adjust the Received column when there was transit damage or shortfall; receiving fewer units marks the transfer Partially Received.' },
                    { label: '10 · Confirm Receipt', text: 'Posts the receipt — stock lands in the destination branch\u2019s on-hand immediately. Idempotent: re-submitting the same receipt cannot double-add stock.' },
                ],
            },
            {
                id: 'st-cancel',
                title: 'Cancel Transfer',
                icon: XCircle,
                image: stCancel,
                caption: 'Field 11: the cancel confirmation.',
                bullets: [
                    { label: '11 · Cancel Transfer', text: 'Cancelling a draft voids it entirely; cancelling an in-transit transfer returns the goods to the source — the modal warns that the stock will be moved back before you commit.' },
                ],
            },
            {
                id: 'st-delete',
                title: 'Delete Transfer',
                icon: Trash2,
                image: stDelete,
                caption: 'Field 12: deleting a draft transfer.',
                bullets: [
                    { label: '12 · Delete confirmation', text: 'Draft transfers can be deleted outright — the record moves to the Recycle Bin where it can be restored or purged. Dispatched transfers can never be deleted; cancel and receive them instead.' },
                ],
            },
            {
                id: 'st-view',
                title: 'View Stock Transfer',
                icon: FileText,
                image: stView,
                caption: 'Fields 1–9: the full transfer page reached from the View row action.',
                bullets: [
                    { label: '1 · Title', text: 'The STR-… transfer number — Back to List returns to the register.' },
                    { label: '2 · Print Waybill', text: 'The dispatch document for the goods in transit (stock_transfer.print).' },
                    { label: '3 · Receive Stock', text: 'Jump straight to the receipt modal — only shown while the transfer is receivable. Edit sits beside it on drafts.' },
                    { label: '4 · From (Source)', text: 'The sending location — Head Office (company stock) or a branch, with code and contact details.' },
                    { label: '5 · Transfer Details', text: 'Dispatch date, carrier / driver name, waybill or gate-pass reference, and the creating user.' },
                    { label: '6 · To (Destination)', text: 'The receiving branch with its code.' },
                    { label: '7 · Items', text: 'Every transferred line: product, batch #, dispatched qty, received qty, unit cost, and line value.' },
                    { label: '8 · Transfer Summary', text: 'Total items, total quantity, and the total value moved — at default currency and precision.' },
                    { label: '9 · Receipt Status', text: 'Where the stock physically is — In Transit, Partially Received, or fully Received — with the receiving trail.' },
                ],
            },
            {
                id: 'cst-meta',
                title: 'Create Transfer — Header',
                icon: Pencil,
                image: cstMeta,
                caption: 'Fields 1–4: transfer header details.',
                intro:
                    'The create form moves stock out of a source you pick first — the product search stays ' +
                    'disabled until a source is chosen so availability checks are correct.',
                bullets: [
                    { label: '1 · Transfer Number', text: 'Auto-generated STR-… sequence — display only.' },
                    { label: '2 · Transfer Date', text: 'Defaults to today in the company timezone; adjust for backdated paperwork.' },
                    { label: '3 · Source Location', text: 'Where stock leaves — Head Office (company-level stock) or any branch you can access.' },
                    { label: '4 · Destination Branch', text: 'Where stock lands — a real branch; must differ from the source.' },
                ],
            },
            {
                id: 'cst-lines',
                title: 'Create Transfer — Items',
                icon: PackagePlus,
                image: cstLines,
                caption: 'Fields 5–7: the item and batch selection table.',
                bullets: [
                    { label: '5 · Product search', text: 'Searches products that actually have stock at the source — name, SKU, or barcode.' },
                    { label: '6 · Items table', text: 'Per line: product, Batch # (Exp) — Auto (FEFO) or an explicit batch — Avail at source, Transfer Qty, Unit Cost, and Total Value. Quantity is validated against availability when you dispatch.' },
                    { label: '7 · Remove line', text: 'The trash button drops the line from the transfer.' },
                ],
            },
            {
                id: 'cst-tail',
                title: 'Create Transfer — Dispatch & Save',
                icon: Save,
                image: cstTail,
                caption: 'Fields 8–12: carrier details, notes, summary, and the two save paths.',
                bullets: [
                    { label: '8 · Dispatch Details', text: 'Driver / Carrier Name and the external waybill or gate-pass number — the paperwork trail for goods on the road.' },
                    { label: '9 · Notes / Reason', text: 'Free-text audit note stored on the transfer.' },
                    { label: '10 · Transfer Summary', text: 'Total items and selected quantity — a sanity check before saving.' },
                    { label: '11 · Total Transfer Value', text: 'The value moving at cost — used by inventory valuation reports.' },
                    { label: '12 · Footer', text: 'Cancel discards; Create Draft Stock Transfer saves without moving stock (editable later); Create Stock Transfer dispatches — deducts from the source and marks the goods In Transit. Both saves are idempotent.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Draft → In Transit → Partially Received → Completed is the lifecycle; Cancelled is reachable from Draft or In Transit.',
                'Stock only moves twice: deducted from the source at dispatch, added to the destination at receipt — a cancelled in-transit transfer returns it.',
                'The destination must be a real branch — Head Office (company-level stock) can be the source but transfers between branches are supported too.',
                'Permissions are granular: stock_transfer.view, .create, .edit, .delete, .receive, .cancel, and .print — receiving and cancelling are separate grants from editing.',
            ],
        },
    },
    {
        id: 'stock-adjustments',
        nav: 'Stock Adjustment',
        title: 'Stock Adjustments',
        tagline: 'Correct on-hand quantities for damage, expiry, shrinkage, finds, and count corrections.',
        menuPath: 'POS → Stock Adjustment',
        icon: SlidersHorizontal,
        intro:
            'Stock Adjustments record physical-count corrections that are not sales or purchases — damaged ' +
            'goods, expired lots, found stock, shrinkage, and data-entry corrections. Drafts hold the ' +
            'paperwork without touching stock; posting applies the quantity deltas. The screenshots below ' +
            'walk the list, row actions, the post/delete confirmations, the view page, and the create form.',
        sections: [
            {
                id: 'sa-list',
                title: 'Stock Adjustments List',
                icon: ClipboardList,
                image: saList,
                caption: 'Fields 1–7: the adjustment register — drafts awaiting post and posted corrections.',
                bullets: [
                    { label: '1 · Page header', text: 'Stock Adjustments — record inventory corrections, damages, and physical-count variances.' },
                    { label: '2 · Add Adjustment', text: 'Opens the adjustment form — needs stock_adjustment.create.' },
                    { label: '3 · Filters', text: 'Company (fixed), Branch, Status (draft / posted / cancelled), Reason (Damaged, Expired, Found, Shrinkage, Internal Use, Correction), and Added By — all combinable.' },
                    { label: '4 · Toolbar', text: 'Title, reference-number search, an adjustment-date range picker, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '5 · Adjustments table', text: 'Reference #, Adjustment Date, Branch / Location, line/item counts, quantity and value deltas, and Status — plus Added On / Added By audit columns.' },
                    { label: '6 · Row Actions', text: 'The per-adjustment menu — see the next section.' },
                    { label: '7 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'sa-actions',
                title: 'Adjustment Row Actions',
                icon: Menu,
                image: saActions,
                caption: 'Field 8: the actions menu on a draft adjustment.',
                bullets: [
                    { label: '8 · Actions menu', text: 'View opens the detail page; Edit reopens the form (needs stock_adjustment.edit, unavailable once cancelled); Post Adjustment applies the quantity changes to stock (drafts only, stock_adjustment.post); Print produces the adjustment document; Cancel voids a draft (stock_adjustment.cancel); Delete removes the record — posted deletes reverse the stock movements (stock_adjustment.delete).' },
                ],
            },
            {
                id: 'sa-post',
                title: 'Post Adjustment',
                icon: CheckCircle,
                image: saPost,
                caption: 'Field 9: the post confirmation.',
                bullets: [
                    { label: '9 · Post Adjustment', text: 'Confirms the draft — stock quantities change immediately per line (ADD raises, SUBTRACT lowers) and the adjustment locks to posted. This is the commit step the workflow exists for: drafts are safe to prepare and review, only posting touches inventory.' },
                ],
            },
            {
                id: 'sa-delete',
                title: 'Delete Adjustment',
                icon: Trash2,
                image: saDelete,
                caption: 'Field 10: deleting an adjustment.',
                bullets: [
                    { label: '10 · Delete confirmation', text: 'Draft deletes simply remove the record. Posted deletes are stronger — the stock movements they created are reversed first, so inventory returns to its pre-adjustment state. Deleted adjustments land in the Recycle Bin.' },
                ],
            },
            {
                id: 'sa-view',
                title: 'View Stock Adjustment',
                icon: FileText,
                image: saView,
                caption: 'Fields 1–5: the full adjustment page reached from the View row action.',
                bullets: [
                    { label: '1 · Title', text: 'The ADJ-… reference — Back to List returns to the register.' },
                    { label: '2 · Action bar', text: 'Status badge plus Print, Edit, and Delete — Edit is unavailable on cancelled rows.' },
                    { label: '3 · Adjustment Details', text: 'Reference #, branch / location, adjustment date, status, and the audit notes captured on the form.' },
                    { label: '4 · Summary', text: 'Total line items, status, and the net stock/value effect of the adjustment.' },
                    { label: '5 · Adjustment Items', text: 'Every line: product, batch, direction (Add/Sub), adjusted quantity, and reason — the exact changes posting applied.' },
                ],
            },
            {
                id: 'csa-meta',
                title: 'Create Adjustment — Header',
                icon: Pencil,
                image: csaMeta,
                caption: 'Fields 1–3: adjustment header details.',
                bullets: [
                    { label: '1 · Reference #', text: 'Auto-generated ADJ-… sequence — display only.' },
                    { label: '2 · Branch / Location', text: 'The branch whose stock is being corrected — head office / company stock is option 0 in the picker.' },
                    { label: '3 · Adjustment Date', text: 'Defaults to today in the company timezone.' },
                ],
            },
            {
                id: 'csa-lines',
                title: 'Create Adjustment — Items',
                icon: PackagePlus,
                image: csaLines,
                caption: 'Fields 4–6: the correction lines — direction, quantity, and reason per row.',
                bullets: [
                    { label: '4 · Product search', text: 'Searches products to add to the adjustment — the current on-hand at the chosen branch shows as Current.' },
                    { label: '5 · Items table', text: 'Per line: Product, Batch / Lot, Current on-hand, Direction (Add / Sub toggle), Adj Qty, New Qty (computed live), Adj Value, Reason (Damaged, Expired, Found Stock, Shrinkage, Internal Use, Data Entry Correction), and a per-line note. Subtracting more than the available quantity is blocked by validation.' },
                    { label: '6 · Remove line', text: 'The trash button drops the line.' },
                ],
            },
            {
                id: 'csa-tail',
                title: 'Create Adjustment — Audit & Save',
                icon: Save,
                image: csaTail,
                caption: 'Fields 7–9: audit notes, the summary, and the save buttons.',
                bullets: [
                    { label: '7 · Audit Notes', text: 'The explanation attached to the whole adjustment — what was counted, what was found, why it changes. Stored on the record.' },
                    { label: '8 · Summary', text: 'Total line items and the net stock change the adjustment will apply.' },
                    { label: '9 · Footer', text: 'Cancel discards; Update Draft Stock Adjustment / Save Draft holds without touching stock; Post Adjustment applies the deltas immediately. Saves are idempotent — the same submission cannot double-adjust.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Drafts never touch stock — posting does. Keep the draft until the physical count is verified, then post once.',
                'A posted adjustment deleted later reverses its stock movements — the audit trail stays intact either way.',
                'Subtract is validated against on-hand at the selected branch — you cannot push a line negative through the form.',
                'Permissions are split: stock_adjustment.view, .create, .edit, .delete, .post, .cancel, and .print.',
            ],
        },
    },
    {
        id: 'expenses',
        nav: 'Expenses',
        title: 'Expenses',
        tagline: 'Operating costs — record, submit, approve, pay, and categorize business expenses.',
        menuPath: 'POS → Expenses',
        icon: Wallet,
        intro:
            'The Expenses page tracks operating spend with an approval workflow: drafts are prepared, ' +
            'submitted for review, approved (or rejected), and paid against their balance. The screenshots ' +
            'below walk the list, KPIs, row actions, the payment modals, the cancel/reject dialogs, the ' +
            'create form, the view page, and the embedded Categories tab.',
        sections: [
            {
                id: 'exp-list',
                title: 'Expenses List',
                icon: ClipboardList,
                image: expList,
                caption: 'Fields 1–9: the expense register with live KPIs and tab counts.',
                bullets: [
                    { label: '1 · Page header', text: 'Expenses — track and manage business expenses with approvals and payments.' },
                    { label: '2 · New Expense', text: 'Opens the expense form — needs expense.create.' },
                    { label: '3 · Tabs', text: 'All Expenses and Categories — the second tab needs expense.manage_categories.' },
                    { label: '4 · KPI cards', text: 'Today, This Week, This Month, Total Paid, and Outstanding — computed over the current filter set in your default currency.' },
                    { label: '5 · Filters', text: 'Company (fixed), Branch, Status (Draft → Rejected), Payment status (Unpaid / Partial / Paid), Category, and Added By — all combinable.' },
                    { label: '6 · Toolbar', text: 'Title, expense/payee search, an expense-date range picker, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '7 · Expenses table', text: 'Expense #, Date, Category, Description, Payee, Amount, Status, and payment columns — approved rows show paid/balance; drafts show the workflow badges.' },
                    { label: '8 · Row Actions', text: 'The per-expense menu — see the next section.' },
                    { label: '9 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'exp-actions',
                title: 'Expense Row Actions',
                icon: Menu,
                image: expActions,
                caption: 'Field 10: the actions menu on an approved, partially-paid expense.',
                bullets: [
                    { label: '10 · Actions menu', text: 'View opens the detail page; Print produces the expense document; Edit reopens the form (Draft only); Submit sends a draft for approval; Approve and Reject act on Submitted / Pending rows (expense.approve); Cancel voids any non-cancelled expense with a reason; View Payments lists recorded payments (shown once anything is paid); Add Payment collects money (Approved rows with a positive balance, expense.pay).' },
                ],
            },
            {
                id: 'exp-payment',
                title: 'Add Payment Modal',
                icon: Banknote,
                image: expPayment,
                caption: 'Fields 11–12: collecting an expense payment — the shared payment form.',
                bullets: [
                    { label: '11 · Payment form', text: 'The shared payment modal scoped to the expense — payee context, payment date, amount (Pay Full Balance fills the remainder), method, account, reference, and notes. Currency follows the company default.' },
                    { label: '12 · Record Payment', text: 'Posts the payment — idempotent, so a retry can never double-pay the expense.' },
                ],
            },
            {
                id: 'exp-payments',
                title: 'Payment Records Modal',
                icon: Receipt,
                image: expPayments,
                caption: 'Field 13: the recorded payments for an expense.',
                bullets: [
                    { label: '13 · Payment Records', text: 'Every EP-… payment against the expense: date, method, reference, recorded-by, and amount — with per-row print / edit / delete and the running total. Payment deletes reverse into the balance.' },
                ],
            },
            {
                id: 'exp-cancel',
                title: 'Cancel Expense',
                icon: XCircle,
                image: expCancel,
                caption: 'Field 14: the cancel dialog — a reason is required.',
                bullets: [
                    { label: '14 · Cancellation Reason', text: 'Cancelling voids the expense permanently — the reason is mandatory and stored on the record. Close exits without changes; Cancel Expense commits.' },
                ],
            },
            {
                id: 'exp-reject',
                title: 'Reject Expense',
                icon: XCircle,
                image: expReject,
                caption: 'Field 15: rejecting a submitted expense.',
                bullets: [
                    { label: '15 · Rejection Reason', text: 'Rejects the approval request — the expense drops out of the submit → approve flow with the reason stored for the submitter. Available on Submitted / Pending Approval rows to users holding expense.approve.' },
                ],
            },
            {
                id: 'ce-form',
                title: 'Create Expense — Details',
                icon: Pencil,
                image: ceForm,
                caption: 'Fields 1–6: expense header and classification.',
                intro: 'A new expense only needs a date, description, and amount — everything else enriches it.',
                bullets: [
                    { label: '1 · Expense Number', text: 'Auto-generated EXP-… sequence — display only.' },
                    { label: '2 · Expense Date *', text: 'Required — defaults to today in the company timezone.' },
                    { label: '3 · Category', text: 'An expense category from the Categories tab — optional but recommended for reporting.' },
                    { label: '4 · Payee', text: 'Who was paid — free text; used as the payee on payment records.' },
                    { label: '5 · Description *', text: 'Required — what the expense is for.' },
                    { label: '6 · Reference No', text: 'External receipt or voucher number for audit matching.' },
                ],
            },
            {
                id: 'ce-amount',
                title: 'Create Expense — Amount & Save',
                icon: Save,
                image: ceAmount,
                caption: 'Fields 7–10: the amount, notes, and the two save paths.',
                bullets: [
                    { label: '7 · Amount *', text: 'The expense total in the company\u2019s default currency and precision — required.' },
                    { label: '8 · Notes', text: 'Free-text audit note. Attachments appear here too — but only after the expense exists (uploads need the saved record).' },
                    { label: '9 · Create Draft Expense', text: 'Saves as a draft — editable, not yet in the approval flow.' },
                    { label: '10 · Create Expense', text: 'Saves and enters the workflow — ready to submit for approval. Both buttons are idempotent saves.' },
                ],
            },
            {
                id: 'exp-view',
                title: 'View Expense',
                icon: FileText,
                image: expView,
                caption: 'Fields 1–5: the full expense page reached from the View row action.',
                bullets: [
                    { label: '1 · Header', text: 'Back link plus the EXP-… number — edit/workflow actions sit beside it.' },
                    { label: '2 · General Information', text: 'Number, date, category, payee, status and payment badges, the creating user, and the reference number.' },
                    { label: '3 · Description', text: 'The full expense narrative.' },
                    { label: '4 · Amount', text: 'Expense amount, amount paid, and the outstanding balance — in default currency.' },
                    { label: '5 · Payment History', text: 'Every payment recorded against the expense with date, method, and amount.' },
                ],
            },
            {
                id: 'cats-list',
                title: 'Expense Categories',
                icon: Tags,
                image: catsList,
                caption: 'Fields 1–4: the Categories tab inside Expenses.',
                bullets: [
                    { label: '1 · New Category', text: 'Opens the category modal — needs expense.manage_categories.' },
                    { label: '2 · Filters', text: 'Company (fixed), Branch, Status, and Added By — the standard shared filter strip.' },
                    { label: '3 · Categories table', text: 'Category Name, Code, Parent, Status, and the Added On / Added By audit columns — shared DataTable with search, Columns, and exports.' },
                    { label: '4 · Row Actions', text: 'Edit reopens the modal pre-filled; Delete removes the category (expenses keep their stored values).' },
                ],
            },
            {
                id: 'cats-modal',
                title: 'New / Edit Category',
                icon: Pencil,
                image: catsModal,
                caption: 'Field 5: the category form — name, code, parent, status, description.',
                bullets: [
                    { label: '5 · Category modal', text: 'Category Name (required), Code, Parent Category (for a hierarchy), Status (Active / Inactive), and Description — saved via the embedded Categories tab.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'The workflow is Draft → Submitted / Pending Approval → Approved or Rejected; Cancelled is reachable at any point with a required reason.',
                'Payments only attach to Approved expenses with an outstanding balance — Add Payment hides everywhere else.',
                'Attachments upload only after the expense is saved — create the record first, then attach receipts from the edit form.',
                'Payment records are shared components (same as sales/purchases): per-row print, edit, and delete, all posting back into the expense balance.',
                'Permissions: expense.view, .create, .edit, .submit, .approve, .cancel, .pay, .print, and expense.manage_categories for the Categories tab.',
            ],
        },
    },
    {
        id: 'suppliers',
        nav: 'Suppliers',
        title: 'Suppliers',
        tagline: 'Vendor master data — contacts, banking, payment terms, opening balances, and CSV import.',
        menuPath: 'POS → Suppliers',
        icon: Truck,
        intro:
            'The Suppliers page is the vendor register that purchases, expenses, and payments link to. The ' +
            'screenshots below walk the list, row actions, the delete confirmation, the three-part create ' +
            'form, and the Import tab — fields carry numbered badges and the bullets reference those numbers.',
        sections: [
            {
                id: 'sup-list',
                title: 'Suppliers List',
                icon: ClipboardList,
                image: supList,
                caption: 'Fields 1–8: the supplier register.',
                bullets: [
                    { label: '1 · Page header', text: 'Suppliers — manage your supplier data.' },
                    { label: '2 · Add Supplier', text: 'Opens the create form — needs suppliers.create.' },
                    { label: '3 · Tabs', text: 'All Suppliers and Import Suppliers — the import tab needs suppliers.import.' },
                    { label: '4 · Filters', text: 'Company (fixed), Branch, Type (Individual / Business), Status (Active / Inactive), and Added By.' },
                    { label: '5 · Toolbar', text: 'Title, name/phone/email search, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '6 · Suppliers table', text: 'Supplier Name (with code), Type, Phone, Email, City, Lead Time, Balance (opening + payables), and Status — plus audit columns.' },
                    { label: '7 · Row Actions', text: 'The per-supplier menu — Edit and Delete.' },
                    { label: '8 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'sup-actions',
                title: 'Supplier Row Actions',
                icon: Menu,
                image: supActions,
                caption: 'Field 9: the actions menu — two-item menu per supplier.',
                bullets: [
                    { label: '9 · Actions menu', text: 'Edit opens the supplier form pre-filled (suppliers.edit); Delete removes the supplier (suppliers.delete) — deleted suppliers go to the Recycle Bin, preserving purchase history integrity.' },
                ],
            },
            {
                id: 'sup-delete',
                title: 'Delete Supplier',
                icon: Trash2,
                image: supDelete,
                caption: 'Fields 10–11: the delete confirmation.',
                bullets: [
                    { label: '10 · Warning', text: 'Deleting a supplier removes them from pickers and lists — their purchase orders, GRNs, and payments are untouched.' },
                    { label: '11 · Cancel / Delete', text: 'Cancel closes; Delete confirms — the record lands in the Recycle Bin for restore or permanent purge.' },
                ],
            },
            {
                id: 'csup-info',
                title: 'Create Supplier — Identity',
                icon: Pencil,
                image: csupInfo,
                caption: 'Fields 1–7: name, code, type, and registration details.',
                bullets: [
                    { label: '1 · Supplier Name *', text: 'Required — the trading name used everywhere the supplier is picked.' },
                    { label: '2 · Code', text: 'Auto-generated SUP-… code — editable if you keep your own numbering.' },
                    { label: '3 · Supplier Type', text: 'Individual or Business — affects how the record reports.' },
                    { label: '4 · Contact Person', text: 'Primary contact at the vendor.' },
                    { label: '5 · Website', text: 'Vendor\u2019s site.' },
                    { label: '6 · Tax Number', text: 'Tax / VAT identification for invoices.' },
                    { label: '7 · Registration Number', text: 'Company registration for business suppliers.' },
                ],
            },
            {
                id: 'csup-contact',
                title: 'Create Supplier — Contact & Address',
                icon: MapPin,
                image: csupContact,
                caption: 'Fields 8–14: how to reach them and where they are.',
                bullets: [
                    { label: '8 · Email', text: 'Primary email for orders and remittances.' },
                    { label: '9 · Phone', text: 'Primary phone — Alternate Phone sits beside it.' },
                    { label: '10 · Address', text: 'Street address.' },
                    { label: '11 · City', text: 'City.' },
                    { label: '12 · State', text: 'State / region.' },
                    { label: '13 · Postal Code', text: 'Postal / ZIP code.' },
                    { label: '14 · Country', text: 'Country.' },
                ],
            },
            {
                id: 'csup-fin',
                title: 'Create Supplier — Financial & Save',
                icon: Landmark,
                image: csupFin,
                caption: 'Fields 15–22: balances, banking, terms, and the footer.',
                bullets: [
                    { label: '15 · Opening Balance', text: 'Amount already owed to this supplier at onboarding — feeds the Balance column and payable reports.' },
                    { label: '16 · Bank Name', text: 'Their bank — used on payment instructions.' },
                    { label: '17 · Bank Account', text: 'Their account number / IBAN.' },
                    { label: '18 · Lead Time (Days)', text: 'Typical days between order and delivery — drives expected-delivery suggestions on purchase orders.' },
                    { label: '19 · Payment Terms', text: 'Free-text terms — e.g. Net 30, COD.' },
                    { label: '20 · Notes', text: 'Internal notes about the supplier.' },
                    { label: '21 · Active', text: 'Uncheck to hide the supplier from pickers without deleting.' },
                    { label: '22 · Footer', text: 'Cancel discards; Create Supplier saves — idempotent (a retry cannot create a duplicate).' },
                ],
            },
            {
                id: 'sup-import',
                title: 'Import Suppliers',
                icon: Upload,
                image: supImport,
                caption: 'Fields 1–8: the bulk-import tab.',
                intro:
                    'Import maps a CSV/XLSX onto the supplier schema — download the template first so the ' +
                    'columns line up exactly.',
                bullets: [
                    { label: '1 · Page header', text: 'Import Suppliers — bulk import suppliers from a spreadsheet.' },
                    { label: '2 · Download Template', text: 'The exact column set the parser expects — fill it in and re-upload.' },
                    { label: '3 · How to import', text: 'Step-by-step instructions plus the full column list: name, code, type, contact_person, email, phone, alt_phone, website, tax_number, registration_number, address, city, state, postal_code, country, opening_balance, bank_name, bank_account, lead_time_days, payment_terms, notes, is_active.' },
                    { label: '4 · Upload File', text: 'CSV or XLSX — drag-and-drop or browse.' },
                    { label: '5 · Skip rows with errors', text: 'On, valid rows import while bad rows are reported; off, any error fails the whole file atomically.' },
                    { label: '6 · File has a header row', text: 'Untick when the first row is data, not column names.' },
                    { label: '7 · Preview', text: 'Dry-run — validates every row and shows what would be created without saving anything.' },
                    { label: '8 · Import Suppliers', text: 'Runs the import for real — created rows, errors, and summary cards appear below.' },
                ],
            },
            {
                id: 'sup-import-results',
                title: 'Import Preview Results',
                icon: FileSpreadsheet,
                image: supImportResults,
                caption: 'Fields 9–10: preview outcome — created, skipped, and failed counts with the error table.',
                bullets: [
                    { label: '9 · Preview Results', text: 'Total Rows, Created, Skipped, and Failed summary cards — the run captured 3 rows: 2 valid, 1 failing. Preview never saves suppliers.' },
                    { label: '10 · Errors', text: 'Per-row failure table — row number, the invalid value, and the reason (here: an unrecognized type). Fix the file and re-upload, or rely on skip-errors to keep the good rows.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Suppliers are company-scoped and soft-deleted — deletes land in the Recycle Bin; historical purchases keep the supplier name snapshot.',
                'Opening balance is what you already owe at onboarding — it feeds payables and supplier balance reports.',
                'The import is collision-safe by code/name — re-running the same file reports duplicates rather than creating them.',
                'Permissions: suppliers.view, .create, .edit, .delete, and suppliers.import for the Import tab.',
            ],
        },
    },
    {
        id: 'customers',
        nav: 'Customers',
        title: 'Customers',
        tagline: 'Buyer master data — contacts, credit limits, opening balances, and CSV import.',
        menuPath: 'POS → Customers',
        icon: Users,
        intro:
            'The Customers page is the buyer register used by sales, returns, and receivables. The ' +
            'screenshots below walk the list, row actions, the delete confirmation, the three-part create ' +
            'form, and the Import tab — fields carry numbered badges and the bullets reference those numbers.',
        sections: [
            {
                id: 'cust-list',
                title: 'Customers List',
                icon: ClipboardList,
                image: custList,
                caption: 'Fields 1–8: the customer register.',
                bullets: [
                    { label: '1 · Page header', text: 'Customers — manage your customer data.' },
                    { label: '2 · Add Customer', text: 'Opens the create form — needs customers.create.' },
                    { label: '3 · Tabs', text: 'All Customers and Import Customers — the import tab needs customers.import.' },
                    { label: '4 · Filters', text: 'Company (fixed), Branch, Type (Individual / Business), Status (Active / Inactive), and Added By.' },
                    { label: '5 · Toolbar', text: 'Title, name/phone/email search, Columns, CSV/Excel/PDF exports, and Print.' },
                    { label: '6 · Customers table', text: 'Customer Name (with code), Type, Phone, Email, City, Balance (opening + receivables), and Status — plus audit columns.' },
                    { label: '7 · Row Actions', text: 'The per-customer menu — Edit and Delete.' },
                    { label: '8 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'cust-actions',
                title: 'Customer Row Actions',
                icon: Menu,
                image: custActions,
                caption: 'Field 9: the actions menu — two-item menu per customer.',
                bullets: [
                    { label: '9 · Actions menu', text: 'Edit opens the customer form pre-filled (customers.edit); Delete removes the customer (customers.delete) — deleted customers go to the Recycle Bin while their sales history stays intact.' },
                ],
            },
            {
                id: 'cust-delete',
                title: 'Delete Customer',
                icon: Trash2,
                image: custDelete,
                caption: 'Fields 10–11: the delete confirmation.',
                bullets: [
                    { label: '10 · Warning', text: 'Deleting a customer removes them from pickers and lists — invoices, returns, and payments recorded against them are untouched.' },
                    { label: '11 · Cancel / Delete', text: 'Cancel closes; Delete confirms — the record lands in the Recycle Bin for restore or permanent purge.' },
                ],
            },
            {
                id: 'ccust-info',
                title: 'Create Customer — Identity',
                icon: Pencil,
                image: ccustInfo,
                caption: 'Fields 1–5: name, code, type, and registration details.',
                bullets: [
                    { label: '1 · Customer Name *', text: 'Required — the name shown on invoices and pickers.' },
                    { label: '2 · Code', text: 'Auto-generated CU-… code — editable if you keep your own numbering.' },
                    { label: '3 · Customer Type', text: 'Individual or Business.' },
                    { label: '4 · Tax Number', text: 'Tax / VAT identification for invoicing.' },
                    { label: '5 · Registration Number', text: 'Company registration for business customers.' },
                ],
            },
            {
                id: 'ccust-contact',
                title: 'Create Customer — Contact & Address',
                icon: MapPin,
                image: ccustContact,
                caption: 'Fields 6–12: how to reach them and where they are.',
                bullets: [
                    { label: '6 · Email', text: 'Primary email for invoices and statements.' },
                    { label: '7 · Phone', text: 'Primary phone — Alternate Phone sits beside it.' },
                    { label: '8 · Address', text: 'Street address.' },
                    { label: '9 · City', text: 'City.' },
                    { label: '10 · State', text: 'State / region.' },
                    { label: '11 · Postal Code', text: 'Postal / ZIP code.' },
                    { label: '12 · Country', text: 'Country.' },
                ],
            },
            {
                id: 'ccust-fin',
                title: 'Create Customer — Financial & Save',
                icon: Landmark,
                image: ccustFin,
                caption: 'Fields 13–18: balances, credit, terms, and the footer.',
                bullets: [
                    { label: '13 · Opening Balance', text: 'Amount the customer already owes at onboarding — feeds the Balance column and receivable reports.' },
                    { label: '14 · Credit Limit', text: 'Maximum outstanding balance allowed — sales that would push the customer over are flagged/blocked.' },
                    { label: '15 · Payment Terms', text: 'Free-text terms — e.g. Net 14, Cash on delivery.' },
                    { label: '16 · Notes', text: 'Internal notes about the customer.' },
                    { label: '17 · Active', text: 'Uncheck to hide the customer from pickers without deleting.' },
                    { label: '18 · Footer', text: 'Cancel discards; Create Customer saves — idempotent (a retry cannot create a duplicate).' },
                ],
            },
            {
                id: 'cust-import',
                title: 'Import Customers',
                icon: Upload,
                image: custImport,
                caption: 'Fields 1–8: the bulk-import tab.',
                bullets: [
                    { label: '1 · Page header', text: 'Import Customers — bulk import customers from a spreadsheet.' },
                    { label: '2 · Download Template', text: 'The exact column set the parser expects — fill it in and re-upload.' },
                    { label: '3 · How to import', text: 'Step-by-step instructions plus the full column list: name, code, type, email, phone, alt_phone, tax_number, registration_number, address, city, state, postal_code, country, opening_balance, credit_limit, payment_terms, notes, is_active.' },
                    { label: '4 · Upload File', text: 'CSV or XLSX — drag-and-drop or browse.' },
                    { label: '5 · Skip rows with errors', text: 'On, valid rows import while bad rows are reported; off, any error fails the whole file atomically.' },
                    { label: '6 · File has a header row', text: 'Untick when the first row is data, not column names.' },
                    { label: '7 · Preview', text: 'Dry-run — validates every row and shows what would be created without saving anything.' },
                    { label: '8 · Import Customers', text: 'Runs the import for real — created rows, errors, and summary cards appear below.' },
                ],
            },
            {
                id: 'cust-import-results',
                title: 'Import Preview Results',
                icon: FileSpreadsheet,
                image: custImportResults,
                caption: 'Fields 9–10: preview outcome — created, skipped, and failed counts with the error table.',
                bullets: [
                    { label: '9 · Preview Results', text: 'Total Rows, Created, Skipped, and Failed summary cards — preview never saves customers.' },
                    { label: '10 · Errors', text: 'Per-row failure table — row number, the invalid value, and the reason. Fix the file and re-upload, or rely on skip-errors to keep the good rows.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Customers are company-scoped and soft-deleted — deletes land in the Recycle Bin; sales history keeps the customer name snapshot.',
                'Opening balance is what the customer already owes at onboarding; credit limit guards future credit sales.',
                'Walk-in customers can be created inline during a sale — full records belong here.',
                'Permissions: customers.view, .create, .edit, .delete, and customers.import for the Import tab.',
            ],
        },
    },
    {
        id: 'recycle-bin',
        nav: 'Recycle Bin',
        title: 'Recycle Bin',
        tagline: 'Recover or permanently purge deleted records — every soft-deleted entity in one place.',
        menuPath: 'POS → Recycle Bin',
        icon: RotateCcw,
        intro:
            'The Recycle Bin holds every soft-deleted record in the company — sales, products, customers, ' +
            'suppliers, documents, and stock movements — with per-type counts. Restore puts a record back; ' +
            'Delete removes it permanently. The screenshots below walk the page, the type tabs, and both ' +
            'confirmation dialogs.',
        sections: [
            {
                id: 'rb-page',
                title: 'Recycle Bin Page',
                icon: ClipboardList,
                image: rbPage,
                caption: 'Fields 1–8: the bin showing the Customers type tab with a deleted customer.',
                bullets: [
                    { label: '1 · Page header', text: 'Recycle Bin — restore or permanently delete deleted records.' },
                    { label: '2 · KPI cards', text: 'Total Deleted plus the first five type counts — live from the trash register.' },
                    { label: '3 · Type tabs', text: 'Thirteen record types — Sales, Products, Customers, Suppliers, Quotations, Proformas, Purchases, Expenses, Sales Returns, Stock Transfers, Stock Adjustments, GRNs, and Opening Stock — each with its live count badge.' },
                    { label: '4 · Toolbar', text: 'Title (type + count), search scoped to the active type, and Columns — the trash list is not exportable.' },
                    { label: '5 · Records table', text: 'Columns adapt per type: the record\u2019s number, Name for contacts, Date, Amount and Status for financial documents, Deleted On, plus Added On / Added By. Sorted by deletion date, newest first.' },
                    { label: '6 · Restore', text: 'Per-row restore — puts the record back into its original listing (needs recycle_bin.restore).' },
                    { label: '7 · Delete', text: 'Per-row permanent delete — the irreversible purge (needs recycle_bin.delete).' },
                    { label: '8 · Pagination', text: 'Records per page, entry range, and page controls.' },
                ],
            },
            {
                id: 'rb-restore',
                title: 'Restore Record',
                icon: RotateCcw,
                image: rbRestore,
                caption: 'Field 9: the restore confirmation.',
                bullets: [
                    { label: '9 · Restore dialog', text: 'Names the exact record about to come back — it returns to its original listing with all its data intact. Cancel exits; Restore commits.' },
                ],
            },
            {
                id: 'rb-delete',
                title: 'Delete Permanently',
                icon: Trash2,
                image: rbDelete,
                caption: 'Field 10: the permanent-delete warning.',
                bullets: [
                    { label: '10 · Permanent delete', text: 'This action cannot be undone — the record and all its related data are purged from the database. Only the recycle_bin.delete grant exposes it. If there is any doubt, restore instead.' },
                ],
            },
            {
                id: 'rb-expenses',
                title: 'Expenses Type Tab',
                icon: Wallet,
                image: rbExpenses,
                caption: 'Fields 11–14: the same page on the Expenses type — Amount and Status columns appear.',
                bullets: [
                    { label: '11 · Type tabs', text: 'The active tab highlights with its count — switching types reloads the list.' },
                    { label: '12 · Expenses table', text: 'Expense #, Date, Amount, Status, Deleted On, and audit columns — the column set follows the type\u2019s own document shape.' },
                    { label: '13 · Restore', text: 'Restores the expense back to the Expenses list.' },
                    { label: '14 · Delete', text: 'Permanently purges the expense.' },
                ],
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Recycle Bin is one list per type — counts update live; a tab with no rows still opens, just empty.',
                'Restore is fully reversible; permanent delete is not — the two actions sit behind separate permissions (recycle_bin.restore vs recycle_bin.delete) so most users can only restore.',
                'Soft-deleted records still hold their unique values (SKUs, codes, document numbers) until permanently deleted — re-creating the same code can collide while it sits in the bin.',
                'Deleting transactional parents cascades: a deleted purchase takes its GRNs and stock movements down with it.',
            ],
        },
    },
    {
        id: 'pos-reports',
        nav: 'POS Reports',
        title: 'POS Reports',
        tagline: 'Seventeen live reports — sales, purchases, payments, batches, stock, profit & loss, tax, and the register audit — with every formula explained.',
        menuPath: 'POS → POS Reports',
        icon: BarChart,
        intro:
            'POS Reports is a single page with seventeen tabs. Every tab reads live data — nothing is ' +
            'cached — so the figures always reflect the moment you open the tab. Each tab shows ' +
            'only when you hold its permission (pos_reports.sales, pos_reports.stock, ' +
            'pos_reports.registry, …), and every figure is scoped to your company plus the branch ' +
            'chosen in the Filters strip. The sections below walk all seventeen tabs; numbered ' +
            'bullets match the badges on each screenshot, and each report includes a "How the ' +
            'numbers are derived" block naming the source pages, tables, and exact formulas.',
        sections: [
            {
                id: 'rep-shell',
                title: 'POS Reports — The Tab Strip',
                icon: BarChart,
                image: repShell,
                caption: 'Fields 1–2: the reports landing page and the 17-tab strip.',
                intro:
                    'The tab strip is the whole report catalog. It stays visible while you work, ' +
                    'remembers the last tab you opened on this device, and hides any tab your ' +
                    'account is not permitted to see.',
                bullets: [
                    { label: '1 · Page header', text: 'POS Reports — "view and export sales, purchase, payment, and inventory reports".' },
                    { label: '2 · Report tabs', text: 'Seventeen reports in three rows: Sales Report, Purchases Report, Batch & Expiry, Purchase Payment, Sale Payment, Customer, Supplier, Adjustment Report, Product Sale Report, Trending Products, Product Purchase Report, Product Report, Stock Report, Dead Stock, Profit & Loss, Tax Report, Registry Report. A tab renders only when you hold its permission — e.g. pos_reports.sales for Sales Report, pos_reports.registry for Registry Report.' },
                ],
                tip: 'Every tab shares the same layout: a header with a date-range picker (and often a Group By), a collapsible Filters card, one or two rows of KPI cards, a charts row, then breakdown pills over a data table with its own search, column picker, exports (CSV/Excel/PDF), print, and pagination.',
            },
            {
                id: 'rep-sales-top',
                title: 'Sales Report — Header, Filters & KPIs',
                icon: ShoppingCart,
                image: repSalesTop,
                caption: 'Fields 1–6: Sales & Profitability Analytics — filters, KPI rows, and the charts row.',
                intro:
                    'The Sales Report answers "what did we sell, at what margin, and how much is ' +
                    'still owed". Every sale written by Create Sale, the POS terminal, a draft ' +
                    'conversion, or an offline sync lands here once it reaches a live status ' +
                    '(COMPLETED and the other live states) — drafts, cancelled, and held sales are ' +
                    'excluded. Completed sales returns appear as negative line quantities.',
                bullets: [
                    { label: '1 · Page header', text: 'Sales & Profitability Analytics — the report title and scope note.' },
                    { label: '2 · Period controls', text: 'Select date range bounds every number on the tab (default: all recorded history). Group By — Daily / Weekly / Monthly / Yearly — sets the bucket size of the trend chart only.' },
                    { label: '3 · Filters', text: 'Company (fixed to the session), Branch (auto-selects your assigned branch), Category, Brand, Customer, Sales Person, Status, and Payment Status. Picking a Status overrides the default live-status rule.' },
                    { label: '4 · Primary KPIs', text: 'Gross Revenue = Σ(qty × unit price) across sale lines. Total Discounts = Σ(line discounts + each line\u2019s share of the invoice discount), shown negative. Net Revenue = gross − all discounts (Σ of net_base − invoice-discount share). Estimated COGS = Σ(qty × unit cost) using the cost stamped on each sold batch. Gross Profit = Net Revenue − Estimated COGS; the percentage beside it is Gross Profit ÷ Net Revenue.' },
                    { label: '5 · Secondary KPIs', text: 'Total Sales Count = matching sale documents. Total Collected = Σ amount_paid on those sales (all tenders). Outstanding Balance = Σ balance_due. Avg Order Value = invoiced grand total ÷ sale count.' },
                    { label: '6 · Charts row', text: 'Sales & Profitability Trend plots Revenue, Collected, COGS, and Gross Profit per Group-By bucket. Beside it: Sales by Status donut, a Payment Status donut, and Top 5 Customers / Top 5 Products (by quantity) bars.' },
                ],
                tip: 'Where the data comes from: Sales → All Sales and the POS terminal write the sales + sale_items rows; the totals footer sums them live. "Estimated" COGS because the report uses the unit cost recorded on each sale line at sell time — the same values the Profit & Loss tab reads.',
            },
            {
                id: 'rep-sales-bottom',
                title: 'Sales Report — Breakdowns & Sale Details',
                icon: ClipboardList,
                image: repSalesBottom,
                caption: 'Fields 7–9: the seven breakdown pills, the grouped table, and pagination.',
                intro:
                    'Under the charts, the same sale lines are regrouped seven ways. Each pill swaps ' +
                    'the grouping column; the money columns are identical formulas to the KPI row.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product, By Category, By Brand, By Customer, By Branch, By Payment Method, By Sales Person — each groups the same filtered sale items by a different key. "By Payment Method" splits a multi-tender sale across its sale_payments rows.' },
                    { label: '8 · Breakdown table', text: 'One row per group member: Qty Sold, Avg Price, Gross Sales, Discounts, Net Revenue, COGS, Gross Profit, and Margin % — a bold totals footer re-sums the whole filtered set. Search, Columns, export buttons, and Print sit in the table toolbar.' },
                    { label: '9 · Pagination', text: 'Records-per-page selector (5 shown — the company default applies on first load), the entry range, and page controls. Below this card, the Sale Details table lists the underlying invoices one row per sale.' },
                ],
                tip: 'Cross-check: By Product → 460.00 qty, 3,555.50 gross, 2,233.60 COGS, 1,321.90 profit = the KPI row exactly — every view of this report shares one filtered line set.',
            },
            {
                id: 'rep-purchases-top',
                title: 'Purchases Report — Header, Filters & KPIs',
                icon: ShoppingBag,
                image: repPurchasesTop,
                caption: 'Fields 1–6: Purchases & Procurement Analytics.',
                intro:
                    'The mirror of the Sales Report on the buy side: "what have we ordered, ' +
                    'received, and paid". Rows come from Purchases → Purchase Orders; quantities ' +
                    'fill in as you receive stock on the Receive Purchase tab (GRNs), and money ' +
                    'figures fill in as you pay on Completed Purchases. The key rule: every line ' +
                    'value is RECEIVED-PROPORTIONED — an order only contributes the share of its ' +
                    'lines that have actually been received.',
                bullets: [
                    { label: '1 · Page header', text: 'Purchases & Procurement Analytics — procurement spend and supplier performance.' },
                    { label: '2 · Period controls', text: 'Date range on the order date plus a Group By for the spend-trend chart.' },
                    { label: '3 · Filters', text: 'Company, Branch, Category, Brand, Supplier, Purchase Person (who raised the order), Status, and Payment Status.' },
                    { label: '4 · Primary KPIs', text: 'Total Spent = Σ(line total − invoice-discount share) × the received fraction of each line — a half-received order counts half its value. Total Discounts = the same proportion of each line\u2019s discount + share. Avg PO Value = Total Spent ÷ order count.' },
                    { label: '5 · Secondary KPIs', text: 'Total POs = matching orders. Total Paid = Σ purchase_payments.amount recorded against them. Outstanding = Σ(grand total − amount paid). Partially-received orders therefore carry outstanding even before a payment.' },
                    { label: '6 · Charts row', text: 'Procurement Spend Trend (received-proportioned spend per bucket), Purchases by Status donut, Payment Status donut, Top 5 Suppliers by received spend, and Top 5 Products by ordered quantity.' },
                ],
                tip: 'Where the data comes from: purchase_orders + purchase_order_items are written by Purchases → Create Purchase Order; received_qty is stamped by each GRN processed on Receive Purchase; amount_paid grows with every payment on Completed Purchases. Nothing you enter elsewhere double-counts.',
            },
            {
                id: 'rep-purchases-bottom',
                title: 'Purchases Report — Breakdowns & Details',
                icon: ClipboardList,
                image: repPurchasesBottom,
                caption: 'Fields 7–9: supplier/branch/method/person breakdowns over the received-value table.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product, By Supplier, By Branch, By Payment Method, By Purchase Person — the same received-proportioned aggregates regrouped.' },
                    { label: '8 · Breakdown table', text: 'Qty Ordered, Qty Received, Received % (received ÷ ordered), Gross Cost, Discounts, Net Cost, and Total — all money columns apply the received fraction, and the footer totals the filtered set.' },
                    { label: '9 · Pagination', text: 'Page-size selector, entry range, and controls. The purchase details table below lists the orders themselves.' },
                ],
                tip: 'A PO at ORDERED status with zero received units shows its quantities but contributes 0.00 to the money columns — that is the received-proportioning rule at work, not missing data.',
            },
            {
                id: 'rep-batch-top',
                title: 'Batch & Expiry — Header, Filters & KPIs',
                icon: Package,
                image: repBatchTop,
                caption: 'Fields 1–6: batch stock position with expiry-status buckets.',
                intro:
                    'Every batch row ever received — from a GRN, opening stock, or a transfer — ' +
                    'lives in product_batches. This report reads those rows (with their parent ' +
                    'product and branch) and classifies each by days-until-expiry computed in the ' +
                    'company timezone: Expired < 0 days, Expiring Soon 0–30, Expiring Mid 31–90, ' +
                    'Safe > 90, and No Expiry when the date is blank.',
                bullets: [
                    { label: '1 · Page header', text: 'Batch & Expiry Management — stock position per lot.' },
                    { label: '2 · Period control', text: 'An as-of date picker — the expiry buckets are measured from this date, so you can preview how the list looked or will look on another day.' },
                    { label: '3 · Filters', text: 'Company, Branch, Product, Status (Expired = dated and past with quantity left; Active = the rest), and Expiry Status (the five buckets above). Only batches still holding stock appear by default.' },
                    { label: '4 · Batch KPIs', text: 'Total Batches, Active Batches, Expired Batches, and Expiring Soon counts — each counts batch rows in the filtered set.' },
                    { label: '5 · Value KPIs', text: 'Total Stock Value = Σ(current qty × batch unit cost). Expired Stock Value and Expiring-Soon Value apply the same formula to their bucket. Consumed % on each row = (initial qty − current qty) ÷ initial qty.' },
                    { label: '6 · Charts row', text: 'Expiry Status Distribution and Stock Value by Expiry Status pies, Top 10 Products by batch value, and a monthly expiry forecast bar.' },
                ],
                tip: 'Where the data comes from: product_batches rows are created by Receive Purchase (batch # + expiry on the GRN line), Opening Stock, and incoming Stock Transfers; sale and adjustment draws decrement current_quantity. The same "expired never reaches the till" policy that blocks POS sales is what the Expired bucket flags for write-off.',
            },
            {
                id: 'rep-batch-bottom',
                title: 'Batch & Expiry — Breakdowns & Batch Table',
                icon: ClipboardList,
                image: repBatchBottom,
                caption: 'Fields 7–9: batches grouped by product or branch, with per-batch detail.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product rolls batches up per product (batches count, total qty, total value, earliest expiry). By Branch groups the same rows per location.' },
                    { label: '8 · Batch table', text: 'Batch #, Product, Branch, Expiry Date, Days Until Expiry, Expiry Status label, Initial / Current Qty, Consumed %, and Stock Value — sortable, exportable, printable.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Use Expired + a branch filter to build the write-off list — then post it on Stock Adjustment (SUBTRACT, reason Expired), which is exactly what the Adjustment Report and the P&L "Inventory write-offs" line then pick up.',
            },
            {
                id: 'rep-purchasepay-top',
                title: 'Purchase Payment — Header, Filters & KPIs',
                icon: CreditCard,
                image: repPurchasepayTop,
                caption: 'Fields 1–6: supplier-payment analytics and payables aging.',
                intro:
                    'Tracks money out to suppliers: every payment recorded via Receive Purchase\u2019s ' +
                    'payment step or Completed Purchases → Payment lands in purchase_payments. The ' +
                    'unpaid side comes from each order\u2019s grand total minus what has been paid so far.',
                bullets: [
                    { label: '1 · Page header', text: 'Purchase Payment Analytics — supplier disbursements and open payables.' },
                    { label: '2 · Period controls', text: 'Date range on the payment date, plus Group By for the payment-trend chart.' },
                    { label: '3 · Filters', text: 'Company, Branch, Supplier, Payment Method, Buyer (who recorded the payment), and Payment Status.' },
                    { label: '4 · Paid KPIs', text: 'Total Paid = Σ payment amounts in range. Total Outstanding = Σ(order grand total − amount paid) over matching orders.' },
                    { label: '5 · Count KPIs', text: 'Total Payments = payment rows; Fully Paid / Partially Paid / Unpaid POs split orders by their payment_status.' },
                    { label: '6 · Charts row', text: 'Payment Trend per bucket, payments by Method donut, a payables Aging bar (unpaid balance bucketed 0–30 / 31–60 / 61–90 / 90+ days from the order date), and Top 5 Suppliers by amount paid.' },
                ],
                tip: 'Where the data comes from: the Payment modal on Completed Purchases and the "Collect payment now" step on Receive Purchase both write purchase_payments rows; the aging chart reads the remaining balance_due on each purchase_order.',
            },
            {
                id: 'rep-purchasepay-bottom',
                title: 'Purchase Payment — Breakdowns & Outstanding',
                icon: ClipboardList,
                image: repPurchasepayBottom,
                caption: 'Fields 7–9: who was paid, how, and what is still owed.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Supplier, By Payment Method, By Buyer, By Branch — Σ amount grouped four ways, plus an Outstanding pill listing open balances.' },
                    { label: '8 · Payments table', text: 'Per group: Payments count and Total Paid; the Outstanding view lists each unpaid order with its aging bucket (0–30 … 90+), so the oldest debt is one click away.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'The aging buckets are measured from each order\u2019s order_date to today, weighted by remaining balance — the 90+ bucket is your overdue-payables watchlist.',
            },
            {
                id: 'rep-salepay-top',
                title: 'Sale Payment — Header, Filters & KPIs',
                icon: Wallet,
                image: repSalepayTop,
                caption: 'Fields 1–6: customer-collection analytics and receivables aging.',
                intro:
                    'The mirror of Purchase Payment on the sell side: money collected from ' +
                    'customers. Every tender row — checkout payment, "Record Payment" on a sale, ' +
                    'POS cash/card/bank — is a sale_payments row; the receivable side is ' +
                    'Σ balance_due on live sales.',
                bullets: [
                    { label: '1 · Page header', text: 'Sale Payment Analytics — collections and open receivables.' },
                    { label: '2 · Period controls', text: 'Date range on the payment date plus Group By for the collection-trend chart.' },
                    { label: '3 · Filters', text: 'Company, Branch, Customer, Payment Method, Collected By, and Payment Status.' },
                    { label: '4 · Collection KPIs', text: 'Total Collected = Σ payment amounts in range. Total Outstanding = Σ balance_due across matching sales.' },
                    { label: '5 · Count KPIs', text: 'Total Payments = payment rows; Fully Paid / Partially Paid / Unpaid counts split sales by payment_status.' },
                    { label: '6 · Charts row', text: 'Payment Collection Trend per bucket, Method donut, a receivables Aging bar (balance_due bucketed 0–30 / 31–60 / 61–90 / 90+ days from sale date), and Top 5 Customers by amount paid.' },
                ],
                tip: 'Where the data comes from: checkout on the POS terminal, the Collect-payment block on Create Sale, and Record Payment on a sale\u2019s actions menu all write sale_payments rows; voiding a payment removes it from every figure here.',
            },
            {
                id: 'rep-salepay-bottom',
                title: 'Sale Payment — Breakdowns & Aging',
                icon: ClipboardList,
                image: repSalepayBottom,
                caption: 'Fields 7–9: collections grouped by customer, method, collector, and branch.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Customer, By Payment Method, By Sales Person / Collected By, By Branch — Σ amount paid per group.' },
                    { label: '8 · Payments table', text: 'Payments count + Total per group; the customer view doubles as a collections leaderboard — pair it with the Customer report\u2019s credit analysis for the full receivables picture.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Aging is on the unpaid remainder, not the invoice total — a half-paid sale lands half its balance in its age bucket.',
            },
            {
                id: 'rep-customer-top',
                title: 'Customer Report — Header, Filters & KPIs',
                icon: Users,
                image: repCustomerTop,
                caption: 'Fields 1–6: customer analytics with credit exposure.',
                intro:
                    'Customer 360°: who buys, how much they owe, and how close they are to their ' +
                    'credit limit. Base records come from POS → Customers; the money side sums ' +
                    'their live sales.',
                bullets: [
                    { label: '1 · Page header', text: 'Customer Analytics — purchase history, receivables, and credit usage.' },
                    { label: '2 · Period controls', text: 'Group By for the revenue trend plus a date range on sale dates.' },
                    { label: '3 · Filters', text: 'Company, Branch, Customer, Customer Type (Individual / Business), and Active status.' },
                    { label: '4 · Base KPIs', text: 'Total Customers, Active Customers, and Total Revenue = Σ grand_total over their live sales. Total Orders counts the matching sales.' },
                    { label: '5 · Credit KPIs', text: 'New This Month, Total Credit Limit = Σ credit_limit, Total Credit Used = Σ balance_due, and Credit Utilization = used ÷ limit — with a count of customers whose outstanding already exceeds their limit.' },
                    { label: '6 · Charts row', text: 'Revenue Trend per Group-By bucket, Customers by Type donut, a credit-utilization bar, and Top 5 Customers by revenue.' },
                ],
                tip: 'Where the data comes from: customers rows are created on POS → Customers or at checkout; revenue/outstanding aggregates join that master data to live sales — the same balance_due the Sale Payment tab ages.',
            },
            {
                id: 'rep-customer-bottom',
                title: 'Customer Report — Breakdowns & Detail Table',
                icon: ClipboardList,
                image: repCustomerBottom,
                caption: 'Fields 7–9: top customers, branch/type splits, and the per-customer table.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'Top Customers (revenue-ranked), By Branch, By Type — plus a Credit Analysis view listing each customer\u2019s limit, outstanding, and utilization %.' },
                    { label: '8 · Customer table', text: 'Name/Code, Type, Orders, Total Revenue, Total Paid, Outstanding, Credit Limit, and Utilization % — over-limit rows are flagged so collectors see them first. A row\u2019s transactions and ledger are reachable from the customer record itself.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Utilization = outstanding ÷ credit_limit; a blank-limit customer shows no bar but still contributes to Total Credit Used.',
            },
            {
                id: 'rep-supplier-top',
                title: 'Supplier Report — Header, Filters & KPIs',
                icon: Truck,
                image: repSupplierTop,
                caption: 'Fields 1–6: supplier analytics — spend, lead time, and payables.',
                intro:
                    'The buy-side counterpart of the Customer report: supplier master records from ' +
                    'POS → Suppliers joined to their purchase orders and payments.',
                bullets: [
                    { label: '1 · Page header', text: 'Supplier Analytics — spend concentration and open payables per supplier.' },
                    { label: '2 · Period controls', text: 'Group By for the spend trend plus a date range on order dates.' },
                    { label: '3 · Filters', text: 'Company, Branch, Supplier, Type, and Active status.' },
                    { label: '4 · Base KPIs', text: 'Total Suppliers, Active Suppliers, Total Spent (received-proportioned order value), and Total POs.' },
                    { label: '5 · Relationship KPIs', text: 'New This Month, Avg Lead Time (each supplier\u2019s lead_time days averaged — 0d means none recorded), Outstanding payable Σ, and on-time performance where receipts exist.' },
                    { label: '6 · Charts row', text: 'Spend Trend, Suppliers by Type donut, payable aging, and Top 5 Suppliers by spend.' },
                ],
                tip: 'Where the data comes from: suppliers rows from POS → Suppliers (including the lead-time field on the financial tab); spend and payables join to purchase_orders — the same received-proportioned rule as the Purchases Report.',
            },
            {
                id: 'rep-supplier-bottom',
                title: 'Supplier Report — Breakdowns & Detail Table',
                icon: ClipboardList,
                image: repSupplierBottom,
                caption: 'Fields 7–9: top suppliers, branch/type splits, per-supplier table.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'Top Suppliers, By Branch, By Type — spend-ranked views of the same supplier set.' },
                    { label: '8 · Supplier table', text: 'Name/Code, Type, POs, Total Spent, Total Paid, Outstanding, and lead-time indicators — exportable for procurement review.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'A supplier with orders but no receipts yet shows qty columns with 0.00 spend — received-proportioning again; payables appear once the order is invoiced.',
            },
            {
                id: 'rep-adjustment-top',
                title: 'Adjustment Report — Header, Filters & KPIs',
                icon: ArrowUpDown,
                image: repAdjustmentTop,
                caption: 'Fields 1–6: manual stock-correction analytics.',
                intro:
                    'Counts every stock adjustment written on the Stock Adjustment page — ' +
                    'drafts, posted corrections, and cancellations. Line-level direction ' +
                    '(ADD / SUBTRACT) and the reason chosen at save time drive every figure.',
                bullets: [
                    { label: '1 · Page header', text: 'Stock Adjustment Report — audit of manual quantity corrections.' },
                    { label: '2 · Period control', text: 'Date range on the adjustment date.' },
                    { label: '3 · Filters', text: 'Company, Branch, Product, Direction (ADD/SUBTRACT), Reason (damaged, expired, count correction, …), and Status.' },
                    { label: '4 · Volume KPIs', text: 'Total Adjustments = header rows; Line Items and Products Affected count the item rows behind them.' },
                    { label: '5 · Quantity KPIs', text: 'Net Quantity Change = Σ adjusted qty where direction = ADD − Σ where direction = SUBTRACT; Draft / Posted / Cancelled counts split headers by status; This Month counts the current calendar month.' },
                    { label: '6 · Charts row', text: 'Adjustments by Reason bar, the Added-vs-Removed direction split, a monthly trend, and Top Products by adjusted quantity.' },
                ],
                tip: 'Where the data comes from: Stock Adjustment → New Adjustment writes stock_adjustments + items; posting a draft is what actually moves stock — draft rows appear here but only posted ones changed on-hand quantities (and only posted SUBTRACTs flow into the P&L write-offs line).',
            },
            {
                id: 'rep-adjustment-bottom',
                title: 'Adjustment Report — Breakdowns & Lines',
                icon: ClipboardList,
                image: repAdjustmentBottom,
                caption: 'Fields 7–9: reason/branch/product groupings over the adjustment register.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Reason, By Branch, By Product — the same ADD/SUBTRACT quantities regrouped.' },
                    { label: '8 · Adjustments table', text: 'Reference, Date, Branch, Direction, Reason, Items, Total Qty, and Status — matching the Stock Adjustment register row-for-row.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Net Quantity Change of 0.00 with activity showing means adds and removes cancel out — check the direction split chart rather than the KPI.',
            },
            {
                id: 'rep-prodsale-top',
                title: 'Product Sale Report — Header, Filters & KPIs',
                icon: PackageCheck,
                image: repProdsaleTop,
                caption: 'Fields 1–6: per-product sales performance.',
                intro:
                    'The product lens on live sale lines: for each product, quantity sold, revenue ' +
                    'after discounts, cost, tax, and margin. Rows are written by the same pages ' +
                    'as the Sales Report — Create Sale, POS terminal, conversions, sync.',
                bullets: [
                    { label: '1 · Page header', text: 'Product Sale Report — per-product sales performance.' },
                    { label: '2 · Period controls', text: 'Date range on sale date plus Group By for the revenue/profit trend.' },
                    { label: '3 · Filters', text: 'Company, Branch, Category, Brand, Product, Customer, and Status.' },
                    { label: '4 · Volume KPIs', text: 'Qty Sold = Σ line qty; Products Sold = distinct products; Net Revenue = Σ(net_base − invoice-discount share).' },
                    { label: '5 · Money KPIs', text: 'Total Discounts (line + share), Total Orders (distinct sales), Avg Qty per Order; per-product Profit = Net Revenue − Σ(qty × unit cost) and Margin % = Profit ÷ Net Revenue.' },
                    { label: '6 · Charts row', text: 'Revenue & Profit Trend per bucket, sales by category pie, and top-product bars.' },
                ],
                tip: 'Where the data comes from: sale_items joined to live sales — returns appear as negative lines because a COMPLETED sales return rewrites the product\u2019s sold quantity downward.',
            },
            {
                id: 'rep-prodsale-bottom',
                title: 'Product Sale Report — Breakdowns & Lines',
                icon: ClipboardList,
                image: repProdsaleBottom,
                caption: 'Fields 7–9: product/category/brand/branch groupings and the line table.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product, By Category, By Brand, By Branch — margin math identical in each; only the grouping changes.' },
                    { label: '8 · Lines table', text: 'Product, SKU, Qty, Avg Price, Gross Sales, Discounts, Net Revenue, Cost, Profit, Margin % — the totals footer re-sums the filtered set.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Sort by Margin % to spot products that sell but earn little — their unit_cost on sale lines is what the P&L counts as COGS.',
            },
            {
                id: 'rep-trend-top',
                title: 'Trending Products — Header, Filters & KPIs',
                icon: BarChart,
                image: repTrendTop,
                caption: 'Fields 1–5: momentum detection — this period vs the previous equal period.',
                intro:
                    'The only comparative report: it splits the timeline at your range midpoint — ' +
                    '"current" vs the previous equal-length window — and ranks products by the ' +
                    'change in quantity sold. Classification uses a ±25% threshold: change ≥ +25% ' +
                    'is Rising, ≤ −25% is Falling, in between is Stable; a product sold now but ' +
                    'not before is New, sold before but not now is Lost.',
                bullets: [
                    { label: '1 · Page header', text: 'Trending Products Report — products gaining or losing momentum.' },
                    { label: '2 · Period controls', text: 'Date range (the two halves of the range are compared) plus Group By.' },
                    { label: '3 · Filters', text: 'Company, Branch, Category, and Brand.' },
                    { label: '4 · Direction KPIs', text: 'Products Tracked, Rising / Falling / New / Lost counts — each class per the ±25% rule.' },
                    { label: '5 · Charts row', text: 'Trend Direction donut (class sizes) and a change-% bar of the biggest movers.' },
                ],
                tip: 'Where the data comes from: the same live sale_items set — change % = (current-period qty − previous-period qty) ÷ previous qty; a zero previous makes the product New rather than an infinite percentage.',
            },
            {
                id: 'rep-trend-bottom',
                title: 'Trending Products — Class Pills & Table',
                icon: ClipboardList,
                image: repTrendBottom,
                caption: 'Fields 6–8: filter to one direction class plus the comparison table.',
                bullets: [
                    { label: '6 · Class pills', text: 'All Products, Rising, Falling, New, Lost, and the By Category / By Brand / By Branch rollups — each row shows current vs previous quantity side by side.' },
                    { label: '7 · Trend table', text: 'Product, Previous Qty, Current Qty, Change %, Direction badge (RISING / FALLING / NEW / LOST / stable), and net revenue for context.' },
                    { label: '8 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'New demo data reads mostly "New" — the report needs two populated periods to show Rising/Falling; widen the date range to see the full classification.',
            },
            {
                id: 'rep-prodpurchase-top',
                title: 'Product Purchase Report — Header, Filters & KPIs',
                icon: PackagePlus,
                image: repProdpurchaseTop,
                caption: 'Fields 1–6: per-product procurement — ordered vs received.',
                intro:
                    'Per-product view of purchase_order_items: how much of each product was ' +
                    'ordered, how much has physically arrived, and what it cost. Written by ' +
                    'Create Purchase Order; received_qty advances on each GRN.',
                bullets: [
                    { label: '1 · Page header', text: 'Product Purchase Report — purchasing efficiency per product.' },
                    { label: '2 · Period controls', text: 'Date range on order date plus Group By.' },
                    { label: '3 · Filters', text: 'Company, Branch, Category, Brand, Product, Supplier, and Status.' },
                    { label: '4 · Quantity KPIs', text: 'Qty Ordered = Σ ordered_qty; Qty Received = Σ received_qty; Pending = ordered − received.' },
                    { label: '5 · Money KPIs', text: 'Total Discounts and Total Tax over the lines, plus Purchase Cost — values received-proportioned like the Purchases Report.' },
                    { label: '6 · Charts row', text: 'Cost & Quantity Trend per bucket and supplier/category splits.' },
                ],
                tip: 'Where the data comes from: purchase_order_items joined to purchase_orders — a line\u2019s received_qty climbs with every Receive Purchase pass until the order completes.',
            },
            {
                id: 'rep-prodpurchase-bottom',
                title: 'Product Purchase Report — Breakdowns & Table',
                icon: ClipboardList,
                image: repProdpurchaseBottom,
                caption: 'Fields 7–9: product/category/brand/supplier views of ordered-vs-received.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product, By Category, By Brand, By Supplier, By Branch — fulfillment % = received ÷ ordered in each.' },
                    { label: '8 · Lines table', text: 'Product, Ordered, Received, Pending, Avg Unit Cost, Discounts, Tax, and Net Cost — under-received products surface first when sorted by Pending.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'The Pending column is the follow-up list — anything stuck there means a GRN was never processed for the ordered balance.',
            },
            {
                id: 'rep-product-top',
                title: 'Product Report — Header, Filters & KPIs',
                icon: PackageOpen,
                image: repProductTop,
                caption: 'Fields 1–6: the combined buy-vs-sell view per product.',
                intro:
                    'One row per product combining BOTH flows: purchased in (purchase_order_items) ' +
                    'and sold out (sale_items), plus the stock still on hand. This is the product ' +
                    'P&L — it answers "is this item worth stocking".',
                bullets: [
                    { label: '1 · Page header', text: 'Product Report — combined product performance.' },
                    { label: '2 · Period controls', text: 'Date range plus Group By.' },
                    { label: '3 · Filters', text: 'Company, Branch, Category, Brand, Product, and Supplier.' },
                    { label: '4 · Sell-side KPIs', text: 'Total Products, Qty Sold, Net Revenue, gross profit, and margin — same line formulas as the Product Sale Report.' },
                    { label: '5 · Buy-side KPIs', text: 'Qty Purchased (ordered), Purchase Cost, received fraction, and current on-hand valuation — so a product\u2019s sell-through is visible at a glance.' },
                    { label: '6 · Charts row', text: 'Revenue & Profit Trend plus purchased-vs-sold comparisons.' },
                ],
                tip: 'Where the data comes from: products master + sale_items + purchase_order_items + product_stocks — four tables joined per product; that is why this tab is the widest lens of the seventeen.',
            },
            {
                id: 'rep-product-bottom',
                title: 'Product Report — Breakdowns & Table',
                icon: ClipboardList,
                image: repProductBottom,
                caption: 'Fields 7–9: product/category/brand/branch/stock-status views.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'By Product, By Category, By Brand, By Branch, and Stock Status — the last reuses the Stock Report\u2019s IN / LOW / OUT_OF_STOCK / OVERSTOCK classes.' },
                    { label: '8 · Products table', text: 'Qty Sold, Net Revenue, Profit, Margin, Qty Purchased, Purchase Cost, and On Hand — sell-through = sold ÷ purchased for the period.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'High purchased + low sold = the rows the Dead Stock report will flag next cycle.',
            },
            {
                id: 'rep-stock-top',
                title: 'Stock Report — Header, Filters & KPIs',
                icon: Boxes,
                image: repStockTop,
                caption: 'Fields 1–6: the full inventory position — levels, valuation, movements, transfers.',
                intro:
                    'The inventory truth-table: product_stocks (per product × branch) for levels, ' +
                    'stock_movements for flow history, and stock_transfers for in-flight goods. ' +
                    'Every page that moves stock writes here — Opening Stock, GRNs, Stock ' +
                    'Adjustment, Stock Transfer, sales and POS draws, sales returns.',
                bullets: [
                    { label: '1 · Page header', text: 'Stock Report — comprehensive inventory reporting.' },
                    { label: '2 · Period controls', text: 'Date range bounds the movement/transfer counts (level figures are always as-of-now) plus Group By for the movement trend.' },
                    { label: '3 · Filters', text: 'Company, Branch, Product, and Movement Type — an explicit branch pick is access-checked server-side.' },
                    { label: '4 · Level KPIs', text: 'Total Stock Qty = Σ on-hand; Stock Value (Cost) = Σ(qty × cost_price); Retail Value = Σ(qty × selling_price); Wholesale Value = Σ(qty × wholesale_price); Reserved and Available = Σ of those columns.' },
                    { label: '5 · Alert & flow KPIs', text: 'Low Stock = reorder_level > 0 AND on-hand ≤ reorder_level; Out of Stock = on-hand ≤ 0; Total Movements, Inflow = Σ positive quantity_delta, Outflow = Σ |negative deltas|; Transfers count + In-Transit count + total transfer qty.' },
                    { label: '6 · Charts row', text: 'Stock Movement Trend (Inflow vs Outflow per bucket), value by category, and the low/out-of-stock lists.' },
                ],
                tip: 'Stock status classes: OUT_OF_STOCK when on-hand ≤ 0, LOW_STOCK when a reorder level exists and on-hand ≤ it, OVERSTOCK when on-hand > 2× reorder level, else IN_STOCK. Reorder suggestion = max(reorder_qty, reorder_level − on_hand) — reorder_quantity is the whole top-up when a product is already at zero.',
            },
            {
                id: 'rep-stock-bottom',
                title: 'Stock Report — Levels, Movements & Transfers',
                icon: ClipboardList,
                image: repStockBottom,
                caption: 'Fields 7–9: stock levels per product, plus movements and transfer tabs.',
                bullets: [
                    { label: '7 · Breakdown pills', text: 'Stock Levels (per product×branch), By Branch, By Category, By Brand, Stock Status, Movements, and Transfers — movements and transfers read their own tables within the range.' },
                    { label: '8 · Levels table', text: 'Product, Branch, On Hand, Reserved, Available, Reorder Level/Qty, Status, and valuations at cost / retail / wholesale; the Movements view lists each delta with its source document.' },
                    { label: '9 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Inflow vs Outflow balance plus adjustments should reconcile with on-hand drift — a divergence means an unposted draft or a cancelled document mid-flow.',
            },
            {
                id: 'rep-deadstock-top',
                title: 'Dead Stock — Header, Filters & KPIs',
                icon: PackageX,
                image: repDeadstockTop,
                caption: 'Fields 1–5: inventory aging — products with stock but no recent sales.',
                intro:
                    'Dead Stock finds capital trapped on shelves: products still holding on-hand ' +
                    'quantity whose last completed sale is at least the "Dead After" threshold ' +
                    'ago — or that never sold at all. Days idle = as-of date − most recent ' +
                    'completed sale date; a product with no sale is classed NEVER_SOLD.',
                bullets: [
                    { label: '1 · Page header', text: 'Dead Stock Report — stock sitting unsold.' },
                    { label: '2 · As-of control', text: 'The reference date for idle-day math — defaults to today (company timezone).' },
                    { label: '3 · Filters', text: 'Company, Branch, Product, Dead After (30 / 60 / 90 / 180 / 365 days — the idle threshold a product must exceed to appear), and Include Never Sold. The count badge shows how many filters are active.' },
                    { label: '4 · Dead KPIs', text: 'Dead Items, Qty Stuck = Σ on-hand of qualifying products, Capital Tied Up = Σ(on-hand × cost_price), Never-Sold count, Critical count (idle ≥ 180 days), and Avg Days Idle.' },
                    { label: '5 · Charts row', text: 'Inventory Aging Distribution pie — stock value bucketed 0–30 / 31–60 / 61–90 / 91–180 / 180+ / Never — plus Dead Value by Category, Top 10 Dead by Value, and Dead Value by Brand.' },
                ],
                tip: 'Where the data comes from: product_stocks joined to the latest sales.sale_date per product — items only qualify when on-hand > 0; fresh demo data may show zero dead items until enough days pass (lower Dead After to 30 to check sooner).',
            },
            {
                id: 'rep-deadstock-bottom',
                title: 'Dead Stock — Items & Rollups',
                icon: ClipboardList,
                image: repDeadstockBottom,
                caption: 'Fields 6–7: the dead-item register and its category/brand/branch rollups.',
                bullets: [
                    { label: '6 · Breakdown pills', text: 'Dead Stock Items, By Category, By Brand, By Branch — the rollups show item count, qty stuck, and value tied up per group.' },
                    { label: '7 · Items table', text: 'Product, Category, Brand, On Hand, Value at Cost, Last Sale date, Days Idle, and Status — NEVER_SOLD, DEAD, or CRITICAL (idle ≥ 180 days). Empty here means everything is selling within your threshold.' },
                ],
                tip: 'The action path from here: clearance pricing on the product, or write the quantity off via Stock Adjustment (SUBTRACT → Expired/Damaged) so the P&L picks up the loss honestly.',
            },
            {
                id: 'rep-pl-top',
                title: 'Profit & Loss — Filters & KPIs',
                icon: Scale,
                image: repPlTop,
                caption: 'Fields 1–5: the P&L filter bar, KPI rows, and statement + trend cards.',
                intro:
                    'The financial summary of the whole POS operation — accrual revenue and COGS ' +
                    'from live sale lines, cash-basis operating expenses, and stock valuation at ' +
                    'both cost and selling price. Unlike the other tabs it has no title heading: ' +
                    'the top card is the date-range filter bar.',
                bullets: [
                    { label: '1 · Filter bar', text: 'Date range bounds the whole statement — revenue, COGS, expenses, and the opening/closing stock snapshots are all measured against it.' },
                    { label: '2 · Filters', text: 'Company and Branch — the statement is always company-scoped, and a branch pick rebuilds every figure for that location.' },
                    { label: '3 · Result KPIs', text: 'Net Revenue = Gross Sales − Sales Returns − Sales Discounts + Shipping Income. Gross Profit = Net Revenue − Total COGS (margin shown beneath). Operating Expenses = cash actually paid out (expense amount_paid + posted payroll). Net Profit = Gross Profit − Operating Expenses with its own margin.' },
                    { label: '4 · Stock-valuation KPIs', text: 'Opening Stock (Purchase) and Closing Stock (Purchase) value on-hand quantity at cost price at the range start/end; the (Sales) pair value the same quantities at selling price — the spread between the pairs is your unrealised retail margin sitting in stock.' },
                    { label: '5 · Statement & trend row', text: 'The Profit & Loss Statement card (detailed next) beside the monthly P&L Trend chart — Net Revenue, COGS, Gross Profit, and Net Profit lines per month.' },
                ],
                tip: 'Where the data comes from: sale_items (accrual revenue/COGS), sales returns, stock_adjustment write-offs (posted SUBTRACTs valued at batch cost), expense payments (cash-basis — unpaid expenses never appear), payroll payslips, and product_stocks for the valuation snapshots.',
            },
            {
                id: 'rep-pl-statement',
                title: 'Profit & Loss — The Statement',
                icon: FileText,
                image: repPlStatement,
                caption: 'Fields 1–2: the full P&L statement layout and the monthly trend.',
                bullets: [
                    { label: '1 · Profit & Loss Statement', text: 'Revenue section: Gross Sales, less Sales Returns (with returned-count note), less Sales Discounts, plus Shipping Income → Net Revenue. COGS section: COGS (Sold Items) + Purchase Shipping − Purchase Returns − COGS of Sales Returns + Inventory Write-offs → Total COGS. Gross Profit = Net Revenue − Total COGS. Operating Expenses itemised per category → Total Operating Expenses. Net Profit (or Net Loss, bordered red) = Gross Profit − Operating Expenses.' },
                    { label: '2 · P&L Trend', text: 'Month-by-month Net Revenue / COGS / Gross Profit / Net Profit — returns and write-offs are already netted into each month\u2019s bars.' },
                ],
                tip: 'Write-off math: a posted SUBTRACT adjustment contributes adjusted_qty × (batch unit_cost, else product cost_price) to the COGS section — demo shows 9.60 SSP. Sales returns appear twice: revenue reduced by return net value, COGS reduced by return COGS (18.00 SSP) — margin is preserved, not double-hit.',
            },
            {
                id: 'rep-pl-bottom',
                title: 'Profit & Loss — Expense & Valuation Tables',
                icon: ClipboardList,
                image: repPlTables,
                caption: 'Fields 3–5: expense breakdown, branch comparison, and the stock-valuation grid.',
                bullets: [
                    { label: '3 · Expense Breakdown by Category', text: 'Each expense category with its Type, Transactions count, Amount (cash-basis — Σ amount_paid on expenses), and % of Total bar; payroll appears as its own category when payslips exist in the range.' },
                    { label: '4 · Branch Comparison', text: 'Net Revenue / COGS / Gross Profit / Operating Expenses / Net Profit / Margin % per branch — same statement, one row per location, so branch profitability compares directly.' },
                    { label: '5 · Stock Valuation Detail', text: 'Per product: Opening Qty and Closing Qty for the range, Cost Price, Selling Price, and the four valuations — Opening/Closing × Purchase price and × Sales price. The card header repeats the four valuation totals as chips.' },
                ],
                tip: 'These three tables back every KPI above: the expense table sums to Operating Expenses, the branch table re-adds to the statement, and the valuation detail foots to the opening/closing KPI cards.',
            },
            {
                id: 'rep-tax-top',
                title: 'Tax Report — Header, Filters & KPIs',
                icon: Percent,
                image: repTaxTop,
                caption: 'Fields 1–4: output vs input tax and the net payable position.',
                intro:
                    'The tax liability view: output tax charged on sales versus input tax paid on ' +
                    'purchases. Tax amounts are the tax_total + order_tax_amount stamped on each ' +
                    'document at save time by the tax rates configured under Product Details → ' +
                    'Tax Rates.',
                bullets: [
                    { label: '1 · Page header', text: 'Tax Report — output tax collected on sales vs input tax paid on purchases.' },
                    { label: '2 · Period control', text: 'Date range on document dates.' },
                    { label: '3 · Filters', text: 'Company and Branch.' },
                    { label: '4 · Tax KPIs', text: 'Output Tax (Sales) = Σ(item tax_amount + order_tax_amount) on completed sales − the tax on completed sales returns. Input Tax (Purchases) = the same aggregates on received purchase lines minus purchase returns. Net Payable = Output − Input (a negative figure means a refundable position). Sale/Purchase counts sit beneath each figure.' },
                ],
                tip: 'Where the data comes from: tax columns stamped per line at save — Create Sale\u2019s Order Tax picker, the per-line tax on the sale form, and the same on the purchase-order form. Untaxed operations (the demo) legitimately read 0.00.',
            },
            {
                id: 'rep-tax-bottom',
                title: 'Tax Report — Tax by Rate',
                icon: ClipboardList,
                image: repTaxBottom,
                caption: 'Fields 5–6: per-rate liability table.',
                bullets: [
                    { label: '5 · Tax by Rate table', text: 'One row per configured tax rate: Output Tax (Sales), Input Tax (Purchases), and Net = Output − Input — sorted by liability, so the rate you owe most sits on top. Rates only appear when documents actually used them.' },
                    { label: '6 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Reconcile a rate row against Sale Payment collections: output tax is part of the invoiced total customers pay, so the tax column there always matches what this report calls Output.',
            },
            {
                id: 'rep-registry-top',
                title: 'Registry Report — Header, Filters & KPIs',
                icon: Landmark,
                image: repRegistryTop,
                caption: 'Fields 1–5: the cash-register audit — floats, tenders, and variances.',
                intro:
                    'The drawer audit: every POS register session opened on the terminal — its ' +
                    'float, the cash that moved through it, and what the cashier counted at ' +
                    'close. Registers are created by POS Terminal → Open Register and closed by ' +
                    'the owning cashier.',
                bullets: [
                    { label: '1 · Page header', text: 'Registry Report — all POS cash registers.' },
                    { label: '2 · Period control', text: 'Date range on the register session dates.' },
                    { label: '3 · Filters', text: 'Company, Branch, Cashier (register owner), and Status (Open / Closed).' },
                    { label: '4 · Session KPIs', text: 'Total Registers, Open, Closed, Opening Float = Σ opening_float, Cash Sales = Σ cash-tendered sale payments linked to those registers, and Variance = Σ(closing count − expected).' },
                    { label: '5 · Movement KPIs', text: 'Pay-ins and Payouts = non-sale cash movements on the drawer; Expected Cash and Counted Cash total the theoretical vs physical drawer contents.' },
                ],
                tip: 'The expected-cash formula per register: opening_float + cash sales − cash refunds + pay-ins − payouts − cash purchase payouts − cash expense payouts, counted only for CASH and CASH_UNLINKED methods. Variance = closing_cash_count − expected_cash — a non-zero variance is the teller discrepancy you investigate.',
            },
            {
                id: 'rep-registry-bottom',
                title: 'Registry Report — Register Table',
                icon: ClipboardList,
                image: repRegistryBottom,
                caption: 'Fields 6–7: the register register — every session, its tenders, and its variance.',
                bullets: [
                    { label: '6 · Registers table', text: 'Register # (REG-year-sequence), Status, Cashier, Branch, Opening Float, Cash Sales, Refunds, Pay-ins/Payouts, Expected Cash, Counted Cash, Variance, and the open/close timestamps — expandable to the per-session Z-summary.' },
                    { label: '7 · Pagination', text: 'Page size, entry range, and controls.' },
                ],
                tip: 'Where the data comes from: pos_registers rows written by the terminal\u2019s open/close flow; sales link via sales.register_id, and pay-ins/payouts come from the register\u2019s own cash-movement records — offline-terminal sales land on the right session once synced.',
            },
        ],
        footer: {
            title: 'Good to know',
            items: [
                'Every report is live — nothing is cached, so a fresh sale, GRN, or payment appears the moment you reopen a tab; the date-range picker defaults to all recorded history unless a filter narrows it.',
                'Reports are permission-gated per tab (pos_reports.<name>) and company/branch-scoped — an explicit branch filter is authorized server-side.',
                'All money uses the company default currency and decimal precision; all dates use the company timezone and default date format; all tables share the standard search / columns / export / print / pagination chrome.',
            ],
        },
    },
];
