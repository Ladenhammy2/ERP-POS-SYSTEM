# Chart of Accounts & Account Mappings

Page: **Accounting → Chart of Accounts** (`accounting.view`; manage needs
`accounts.manage`) · Settings → Account Sub Types · Settings → Account
Mappings (`accounting.mappings`, exact-match).

## `acc_accounts`

| Column | Notes |
|---|---|
| `account_number` | unique per company, ≤30 chars, sort order |
| `name` | display |
| `account_type` | `asset` / `liability` / `equity` / `income` / `expense` — drives `isDebitNormal()` (asset+expense debit-normal) and every report's sign convention |
| `account_sub_type` | code string referencing `acc_account_sub_types` (e.g. `cash`, `receivable`, `payroll`) — `*_group` codes are headers: can't receive journal lines, mappings, or opening balances |
| `parent_id` | tree grouping (group accounts parent leaves) |
| `current_balance` | denormalized ledger-maintained balance; positive = normal side |
| `is_system` | seeded accounts postings depend on — can't be deleted or deactivated |
| `is_active` | off = excluded from pickers/validation; history stays |
| `is_payment_account` | "holds real money" — selectable on payment forms, drives Payment Accounts page + cash-flow report. **Asset accounts only** |
| `bank_account_number`, `description` | reconciliation/display metadata |
| `branch_id` | NULL = company-level account |

## Seeded default tree (24 accounts)

| # | Account | Type / Sub-type | Sys |
|---|---|---|---|
| 1000 | Assets | asset / asset_group | group |
| 1010–1060 | Cash on Hand · Bank · Mobile Money · Card Clearing · Cheques in Hand · Other Receipts | asset (payment accounts) | ✓ |
| 1100 | Accounts Receivable | asset / receivable | ✓ |
| 1150 | Employee Advances | asset / receivable | ✓ |
| 1200 | Inventory | asset / inventory | ✓ |
| 2000–2100 | Liabilities · Accounts Payable | liability | ✓ |
| 2200 | Tax Payable | liability / tax | ✓ |
| 2300 | Payroll Payable | liability / payroll | ✓ |
| 2350 | Payroll Deductions Payable | liability / deductions_payable | ✓ |
| 2400 | Expense Payable | liability / expense_payable | ✓ |
| 2500 | Customer Deposits | liability / customer_deposits | ✓ |
| 3000–3120 | Equity · Owner's Equity · Contributions · Drawings | equity | ✓ |
| 3900 | Retained Earnings · 3950 Opening Balance Equity | equity | ✓ |
| 4000–4250 | Income · Sales Revenue · Sales Returns · Cash Overage | income | ✓ |
| 5000–5400 | Expenses · COGS · Operating · Payroll · Cash Shortage · Inventory Adjustments | expense | ✓ |
| 5999 | Suspense Account | expense / suspense | ✓ |

## Sub-types — `acc_account_sub_types`

28 seeded `is_system` codes across the 5 types (`asset_group`, `cash`,
`bank`, `mobile_money`, `card`, `cheque`, `other`, `receivable`,
`inventory`, `payable`, `tax`, `payroll`, `expense_payable`,
`customer_deposits`, `owners_equity`, `owner_contributions`,
`owner_drawings`, `retained_earnings`, `opening_balance`, `sales`,
`sales_returns`, `other_income`, `cogs`, `operating`, `other_expense`,
`inventory_adjustment`, `suspense` + the `*_group` headers).

- Users may add custom sub-types (`accounts.manage`); code is derived
  from the name and made unique per type.
- System sub-types can't deactivate; a sub-type's `account_type` can't
  change while accounts reference it; deletion blocked while in use.
- `AccountSubType::accountsCount()` powers the in-use guards; the
  ledger report accepts `account_type`+`account_sub_type` to show a
  combined sub-type ledger.

## Account CRUD rules (`AccountController`)

- Create: unique `account_number` per company; `is_payment_account`
  requires `account_type=asset`; `parent_id` must be a company account.
- Update: can't self-parent; **system accounts can't deactivate**;
  accounts **with journal history** can't change `account_type` or
  `is_payment_account` (reclassifying retroactively reinterprets every
  posted line and report — the fix is a new account + a transfer
  journal).
- Delete: refused for system accounts, accounts with journal lines, or
  parents with children. Otherwise hard delete + audit.
- Index filters: `account_type`, `is_active`, `payment_only`,
  `branch_id` (`BranchScope::assertCanAccess`), `search` on
  name/number; 60s user+company+branch-keyed cache.

## Event → account mappings — `acc_account_mappings`

The indirection layer: `PostingService` emits `account_key` lines, the
engine resolves key → `account_id`. Rows are unique per
`(company_id, branch_id, key)` — branch overrides win over the
company-level (`branch_id NULL`) row.

### The 25 UI-managed keys (`AccountMappingController::MAPPING_KEYS`)

| Key | Default | Drives |
|---|---|---|
| `tender.cash/bank_transfer/mobile_money/card/cheque/other` | 1010–1060 | payment tender lines when no explicit `payment_account_id` |
| `tender.deposit` | 2500 | DEPOSIT-method payments (held-deposit application) |
| `sale.customer_deposits` | 2500 | deposit receive/refund |
| `sale.receivable` / `sale.revenue` / `sale.returns` / `sale.tax_payable` / `sale.cogs` / `sale.inventory` | 1100 / 4100 / 4200 / 2200 / 5100 / 1200 | the sale + return journal anatomy |
| `purchase.inventory` / `purchase.payable` | 1200 / 2100 | GRN + supplier payments |
| `expense.operating` / `expense.payable` | 5200 / 2400 | expense accrual + payment |
| `payroll.expense` / `payroll.payable` / `payroll.deductions_payable` / `payroll.tax_payable` / `payroll.tender` | 5300 / 2300 / 2350 / 2200 / 1010 | payroll journals (`payroll.tender` is the no-explicit-account fallback) |
| `payroll.employee_advances` | 1150 | advance disburse + payslip recovery (seeded mapping; **absent from MAPPING_KEYS** — not UI-editable) |
| `register.payin` / `register.payout` | 3110 / 3120 | drawer cash in/out default contra |
| `register.cash_short` / `register.cash_over` | 5350 / 4250 | close variance |
| `inventory.adjustment` | 5400 | stock adjustments + return write-offs |
| `equity.opening_balance` | 3950 | opening-balance offset |
| `system.suspense` | 5999 | unmapped-key fallback |

### Update path

- `PUT account-mappings` — `{key, account_id, branch_id?}` rows; key
  must be in `MAPPING_KEYS`, account must be an active non-group company
  account, `branch_id` validated via `TenantRule::exists('branches')`.
- Upserts per row; audit records each **changed** key with
  from→to account names (the highest-leverage config write in the
  module — remapping `tender.cash` redirects where future cash lands).
- **Branch-override rows resolve and store correctly but the page only
  edits company-level** (`key|0` bucket) — per-branch mapping is
  backend-only today (info AC7).
- **`tender.cash_unlinked` is deliberately unseeded** (AC1 fixed):
  `CASH_UNLINKED` tenders park in Suspense so the unlinked-payments
  queue can collect them — `PaymentAccountTest` enforces that they
  never touch Cash on Hand. The key IS in `MAPPING_KEYS`, so a tenant
  that wants a dedicated "Undeposited Cash" account can re-point it;
  absent a mapping the Suspense triage remains.

## Where account selection also lives

- `payment_account_id` columns on `sale_payments`, `purchase_payments`,
  `expense_payments`, `sales_returns`, `pos_registers`,
  `pos_register_movements` (+`contra_account_id`),
  `advance_salary_requests` — core migrations add the columns
  unconditionally; they inert when the module is absent
  (`paymentAccountRule` → `Rule::in([])`).
- Registers can pin a drawer to a specific payment account
  (`pos_registers.payment_account_id`) — drawer movements and variances
  post against it instead of the generic cash account.
