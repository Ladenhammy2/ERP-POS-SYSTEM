# POS / Inventory Module

Point-of-sale, inventory, purchasing and customer-facing money flow.

## Pages

| Page | Doc | Status |
|---|---|---|
| Sales | [sales.md](sales.md) | draft |
| Create / Edit Sale | [create-sale.md](create-sale.md) | draft |
| View Sale | [view-sale.md](view-sale.md) | draft |
| POS Terminal | [pos-terminal.md](pos-terminal.md) | draft |
| POS Dashboard | [pos-dashboard.md](pos-dashboard.md) | draft |
| Products | [products.md](products.md) | draft |
| Product Lookups | [product-lookups.md](product-lookups.md) | draft |
| Product Imports | [product-imports.md](product-imports.md) | draft |
| Opening Stock | [opening-stock.md](opening-stock.md) | draft |
| Print Labels | [print-labels.md](print-labels.md) | draft |
| Stock Movement | [stock-movement.md](stock-movement.md) | draft |
| Sales Returns | [sales-returns.md](sales-returns.md) | draft |
| Quotations | [quotations.md](quotations.md) | draft |
| Proforma Invoices | [proformas.md](proformas.md) | draft |
| Purchases | [purchases.md](purchases.md) | draft |
| Stock Transfers | [stock-transfers.md](stock-transfers.md) | draft |
| Stock Adjustments | [stock-adjustments.md](stock-adjustments.md) | draft |
| Expenses | [expenses.md](expenses.md) | draft |
| Suppliers | [suppliers.md](suppliers.md) | draft |
| Customers | [customers.md](customers.md) | draft |
| POS Reports — Financial | [reports-financial.md](reports-financial.md) | draft (Sales, Purchases, Payments, P&L, Tax done) |
| POS Reports — Products | [reports-products.md](reports-products.md) | draft |
| POS Reports — Stock | [reports-stock.md](reports-stock.md) | draft |
| POS Reports — Parties | [reports-parties.md](reports-parties.md) | draft |
| POS Reports — Registry | [reports-registry.md](reports-registry.md) | draft |
| Recycle Bin | [recycle-bin.md](recycle-bin.md) | draft |

## Module rules (apply to every POS page)

- **Scope:** every listing/detail is company-scoped and branch-scoped;
  restricted users see only their assigned branches ("All Assigned Branches").
- **Stock direction:** COMPLETED sales deduct stock (FEFO for batch-tracked
  products); drafts, quotations, proformas and returns-pending do not.
- **Credit:** a COMPLETED sale with `balance_due > 0` is checked against the
  customer's `credit_limit` company-wide; `sales.credit_override` bypasses.
- **Expiry:** expired batches cannot be sold — pickers hide them, explicit
  batch choices are refused, and stock that only exists expired must be
  written off via stock adjustment.
- **Documents:** sale print output follows `receipt_settings.mode` — A4
  invoice (`pdf`) or thermal roll (`receipt`, shown in the animated
  printer preview).
