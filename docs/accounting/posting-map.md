# Posting Map — How Every Page Writes the Ledger

Every operational page posts through `app(AccountingPoster::class)` — the
shim that forwards to `PostingService` when `Modules/Accounting` is bound,
and no-ops when it isn't. This page is the complete event→journal
reference: **who calls, when, what lines, and what happens on edit/delete**.

Call conventions:

- `post()` — create-once; a second call returns the existing journal
  (source idempotency). Used for append-only events.
- `repost()` — void any existing journal for the source, then post fresh.
  Used when the document can be **edited** after posting.

Unless noted, every call sits inside the caller's `DB::transaction` —
journal + document commit or roll back together — and every poster runs
under `safely()` (failure = flag + notify, or rollback with
`ACCOUNTING_REQUIRED=true`).

---

## POS Sales — `pos_sale`

**Callers**: `SaleController::store` (create-as-COMPLETED), `::update`
(edit that becomes/stays COMPLETED), `::complete` (draft→COMPLETED) ·
`RepairInvoiceService::finalize` (repair invoices are sales).
**Method**: `postSale(Sale)` → `repost`.

| Side | Account | Amount |
|---|---|---|
| Dr | `tender.{method}` — one line per *inline* payment (or explicit `payment_account_id`) | each payment amount |
| Dr | `sale.receivable` (1100 AR) | `grand_total − inline_paid` |
| Cr | `sale.revenue` (4100) | `grand_total − tax` |
| Cr | `sale.tax_payable` (2200) | `tax_total + order_tax_amount` |
| Dr | `sale.cogs` (5100) | Σ `quantity × unit_cost` |
| Cr | `sale.inventory` (1200) | same COGS |

- **Inline vs external payments**: a `SalePayment` that already has a
  posted `pos_sale_payment` journal is excluded from the tender debits —
  the AR line then carries its amount, and the payment journal draws AR
  down. A repost after an edit re-evaluates this exclusion.
- `entry_date` = `sale_date`; `reference_number` = `invoice_no`;
  `branch_id` copied from the sale — branch-restricted users see only
  their branch's journals in reports/logs.
- **Edits**: repost voids the old journal (`Superseded by updated
  pos_sale #id`) and posts the corrected one — the ledger always
  reflects the current sale, with the reversal trail intact.
- **Deletes/reverts** (`destroy`, `revertToDraft`, `convertToProforma`,
  `convertToQuotation`): `voidSale` — the sale journal AND every
  `pos_sale_payment` journal get mirror reversals **before** payment
  rows are deleted. Restoring from trash calls `repostSale` (payments
  first, then the sale).
- Change/overpayment: cash tenders over `grand_total` push AR negative —
  `push()` flips it to a small AR credit (customer overpaid = mini
  liability), correct by construction.

## Sale Payments — `pos_sale_payment`

**Caller**: `SalePaymentController::store` + `::update` (follow-up
payments, any time after the sale) · `RepairInvoiceController::collect`.
**Method**: `postSalePayment` → `repost`.

| Dr | `tender.{payment_method}` (or `payment_account_id`) | amount |
| Cr | `sale.receivable` | amount |

- `payment_method='DEPOSIT'` → `tender.deposit` → 2500 Customer Deposits:
  applying a held deposit debits the liability, not cash. DEPOSIT
  payments are managed by their source document (Repair) — edit/delete
  on the payment row 422s ("void that document to reverse it").
- `payment_method='STORE_CREDIT'` → `tender.store_credit` → 2500 Customer
  Deposits: settling an invoice from the customer's held credit draws the
  liability down. Requires a registered customer + sufficient
  `credit_balance` (row-locked `REDEEM`); deleting the payment restores
  the balance in the same transaction.
- Delete → `voidSource('pos_sale_payment', …)` mirror reversal.
- `payment_account_id` may later be (re)assigned on the Payment
  Accounts page — `link` reposts this journal so the tender debit moves
  accounts (`payment-accounts.md`).

## Sales Returns — `sales_return`

**Caller**: `SalesReturnService` (complete) · cancel path `voidSource`.
**Method**: `postSalesReturn` → `repost`.

| Dr | `sale.returns` (4200) | `net_subtotal` |
| Dr | `sale.tax_payable` | `tax_total` (reversal of sale tax) |
| Cr | `sale.receivable` | `return_total − refund_amount` (applied against due) |
| Cr | `tender.{refund_method}` (or return `payment_account_id`) | `refund_amount` when settled |
| Cr | `sale.refunds_payable` | `refund_amount` when the method settles later |
| Dr | `sale.inventory` / Cr `sale.cogs` | Σ cost of `RESALABLE` items |
| Dr | `inventory.adjustment` / Cr `sale.cogs` | Σ cost of damaged/defective write-off |

Net-zero-cost items drop out via `push()`. Cash refunds through a drawer
record `register_id` on the return (Z-report counts them).

`net_subtotal` and `tax_total` are **allocation-adjusted** — each returned
line carries its pro-rata share of the invoice-level `invoice_discount`
(`sales_return_items.invoice_discount_share`, summed on the header as
`invoice_discount_total`) and `order_tax` (`order_tax_share` /
`order_tax_total`), weighted by the line's share of the invoice's line
totals. So the contra-revenue debit nets out the discount the customer
actually received and the tax reversal includes the order-tax slice —
matching the sale journal where `revenue = grand_total − total_tax`.
Shipping never returns (consumed service); a sale is `FULLY_RETURNED`
when `total_returned_amount` covers `grand_total − shipping_charges`.

**Refund timing** — cash-family and `STORE_CREDIT` refunds are `PAID` at
creation (store credit posts to `tender.store_credit` → 2500 Customer
Deposits). Bank/cheque/mobile refunds start `PENDING` — the credit leg
lands on `sale.refunds_payable` (Refunds Payable) instead of a tender.

**Settlement** — `POST api/sale-refunds/{id}/mark-paid` posts
`pos_sale_refund_settlement` (`postSaleRefundSettlement`):

| Dr | `sale.refunds_payable` | refund amount |
| Cr | `tender.{payment_method}` (or refund `payment_account_id`) | refund amount |

Cancel (`voidSource('sales_return', …)`) is refused once a non-cash
refund is `PAID` (the settlement journal already fired) or issued store
credit was spent.

## Goods Received — `goods_received`

**Caller**: `GoodsReceivedNoteController::store` (posting the GRN).
**Method**: `postGoodsReceived` → `repost` — skipped when
`total_net_amount ≤ 0`.

| Dr | `purchase.inventory` (1200) | `total_net_amount` |
| Cr | `purchase.payable` (2100) | same |

- The PO itself posts nothing — the ledger only sees goods when
  received (AP accrues on receipt, matching the ageing report's
  received-basis AP).
- A GRN with an **immediate payment** also posts the payment's own
  `purchase_payment` journal right after.
- `destroy`: payment journals void first, then
  `voidSource('goods_received')`. PO delete cascades the same voids for
  every child GRN + payment. Restore reposts both (TrashController).
- No update endpoint — a wrong receipt is deleted + re-received.

## Purchase Payments — `purchase_payment`

**Caller**: `PurchasePaymentController::store/update` · GRN immediate
payment · PO/GRN delete cascades `voidSource`.
**Method**: `postPurchasePayment` → `repost`.

| Dr | `purchase.payable` (2100) | amount |
| Cr | `tender.{method}` / `payment_account_id` | amount |

## Expenses — `expense` + `expense_payment`

**Callers**: `ExpenseController::approve` → `postExpenseAccrual` ·
`ExpensePaymentController::store/update` → `postExpensePayment` ·
cancel/delete → `voidSource`. Both `repost`.

| Accrual (`expense`) | Dr `expense.operating` (5200) · Cr `expense.payable` (2400) |
| Payment (`expense_payment`) | Dr `expense.payable` · Cr `tender.{method}`/`payment_account_id` |

- Accrual lands at **approval** (a pending expense is off-ledger);
  zero-amount skipped. Category detail is operational, not ledger —
  every expense credits the single `expense.operating`/`expense.payable`
  pair (info AC12).

## Stock Adjustments — `stock_adjustment`

**Caller**: `StockAdjustmentController` (save/post paths ×3) →
`postStockAdjustment` → `repost`; skipped when the net value ≈ 0.

| Direction | Lines |
|---|---|
| Net positive (ADD > SUBTRACT value) | Dr `sale.inventory` · Cr `inventory.adjustment` (5400) |
| Net negative (write-off/shrinkage) | `push` flips: Dr `inventory.adjustment` · Cr `sale.inventory` |

Cost basis per line: batch `unit_cost` → `weighted_average_cost` →
`cost_price`. Transfers between branches post **nothing** — same-company
inventory moves at identical cost, net zero (info note).

## Payroll — `payslip_accrual` + `payslip_payment` + `advance_salary`

**Callers**: `PayslipController::approve` → accrual · `::markPaid` →
payment · `::destroy` → `voidSource` ·
`AdvanceSalaryRequestController` disburse → `postAdvanceSalaryDisbursement`.

| Event | Lines |
|---|---|
| Accrual (`postPayslipAccrual`, `post`) | Dr `payroll.expense` (gross) · Cr `payroll.payable` (net + advance recovery) · Cr `payroll.tax_payable` (tax) · Cr `payroll.deductions_payable` (non-advance deductions) |
| Payment (`postPayslipPayment`, `post`) | Dr `payroll.payable` (net + advance recovery) · Cr `tender.{method}`/`payment_account_id` (net) · Cr `payroll.employee_advances` (ADVANCE_SALARY deduction total) |
| Advance (`postAdvanceSalaryDisbursement`, `post`) | Dr `payroll.employee_advances` (1150) · Cr `tender`/`payment_account_id` |

- **Multi-currency**: when the payslip's `currency_code_2` IS the
  company base, the `*_2` amounts post instead; FX fields
  (`currency_code`, `fx_rate` = base/foreign, `foreign_amount`) are
  stamped on the journal — conversions stay visible.
- Advance recovery reads the frozen `payslip_items` deduction rows
  matching the company's `ADVANCE_SALARY` deduction name.
- **Payroll Payable clears per payslip** (AC2 fixed): accrual credits
  2300 with net + advance recovery only — exactly what the payment
  journal debits. Non-advance deductions (loans, NSSF, custom) credit
  **`2350` Payroll Deductions Payable** — correctly classified as
  third-party liabilities awaiting remittance (no remittance flow
  exists yet; they remain open payables, not residue). Account +
  `payroll.deductions_payable` mapping are backfilled for existing
  tenants by `2026_12_15_000000_payroll_deductions_payable_account`.

## Registers — `pos_register_movement` + `pos_register_variance`

**Caller**: `PosRegisterController::movement` (drawer cash in/out) ·
`::close` (variance) · deposit-linked movements via Repair. `post`.

| Event | Lines |
|---|---|
| PAYIN | Dr drawer cash account · Cr contra (`contra_account_id` chosen on the form, else `register.payin` → 3110 Owner Contributions) |
| PAYOUT | Dr contra (`contra_account_id` else `register.payout` → 3120 Owner Drawings) · Cr drawer cash account |
| Variance short | Dr `register.cash_short` (5350) · Cr drawer account |
| Variance over | Dr drawer account · Cr `register.cash_over` (4250) |

- Drawer account = `payment_account_id` on the movement → register's own
  `payment_account_id` → `tender.cash` fallback.
- The **opening float posts nothing** — the drawer's balance already
  lives in its payment account; the float is a Z-report bookkeeping
  figure, not a ledger movement.
- Close validates via compare-and-set; the variance journal is skipped
  when |variance| ≤ 0.0001.
- Repair cash deposits/refunds route through these same drawer
  movements (so the Z-report sees them); non-cash repair deposits use
  `postCustomerDeposit` below.

## Customer Deposits — `repair_deposit` / `repair_deposit_refund`

**Caller**: `RepairDepositService` (non-drawer deposits only —
cash-in-drawer deposits become register movements instead). `post`.

| Receive | Dr `tender`/`payment_account_id` · Cr `sale.customer_deposits` (2500) |
| Refund | Dr 2500 · Cr `tender`/`payment_account_id` |

Applying a held deposit to an invoice creates a `DEPOSIT` sale_payment →
`tender.deposit` → Dr 2500 (liability drawn down) · Cr AR. The whole
deposit machinery is exercised only by Repair today (info AC6).

## Manual paths — `manual_journal` / `fund_transfer` / `deposit` / `withdrawal` / `opening_balances`

All land as **drafts** (`journals.create`) and post only on
`journals.approve` — full detail in `journals-transfers.md`.

| Path | Source | Lines |
|---|---|---|
| Manual journal | `JournalController::store` | free-form ≤200 lines, leaf accounts only |
| Fund transfer | `TransferController::store` | Dr destination · Cr source |
| Payment-account deposit | `PaymentAccountController::deposit` | Dr payment account · Cr equity/liability contra |
| Withdrawal | `::withdraw` | Dr asset/expense/equity/liability contra · Cr payment account (balance-guarded) |
| Opening balances | `::openingBalances` | each balance on its normal side · net ↔ `equity.opening_balance` — `repost` on `source_id=1` (one per company) |
| Reversal | `void`/voidSource | mirror image, `journal_reversal` source |

## Void / delete cascade summary

| Operational action | Ledger action |
|---|---|
| Sale delete/revert/convert | `voidSale` → reversal for sale journal + every payment journal (before rows delete) |
| Payment delete | `voidSource` on that payment's journal |
| Return cancel | `voidSource('sales_return')` |
| GRN/PO delete | `voidSource` on GRN + every linked `purchase_payment` |
| Expense cancel / payment delete | `voidSource` on accrual / payment |
| Payslip delete | `voidSource` on accrual + payment sources |
| Trash restore (sale) | `repostSale` — payments repost first, then the sale |
| Trash restore (PO) | `postGoodsReceived` + `postPurchasePayment` repost per child |
| Manual void (`journals.void`) | `reverse` with a required reason |
| Orphans from module-absent deletes | `accounting:repair` voids them on reinstall |

Nothing ever hard-deletes a posted journal — every removal is a
`voided` marker + a linked `journal_reversal` row.
