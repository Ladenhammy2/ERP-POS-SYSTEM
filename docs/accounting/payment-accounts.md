# Payment Accounts — Tills, Banks & Money Movement

Page: **Accounting → Payment Accounts** (`accounting.view`; movements
need `payments.manage`, transfers `journals.create`, account edits
`accounts.manage`).

Payment accounts = CoA **asset** accounts flagged `is_payment_account`:
cash drawers, bank accounts, mobile money, card clearing, gateways.
Their balance is `acc_accounts.current_balance` — the General Ledger
*is* the account book; there is no separate balance table.

## List (`GET payment-accounts`)

Active payment accounts ordered by `account_number` + a
`total_liquidity` aggregate (Σ `current_balance`). The page also offers
New Payment Account (inline account create), per-account ledger
(`onOpenLedger` → reports tab) and edit affordances.

## Deposit / Withdraw (`POST payment-accounts/deposit|withdraw`)

Draft→approve money movement — see `journals-transfers.md` for the
shared mechanics and the contra-type restrictions that keep revenue
un-fabricatable. Audited per draft; approval audits again.

## Method defaults (`GET payment-accounts/method-defaults`)

Resolves the company's `tender.*` mappings → payment account per
method (`CASH`→`tender.cash`, `BANK_TRANSFER`, `CHEQUE`,
`MOBILE_MONEY`, `CASH_UNLINKED`→`tender.cash_unlinked`); branch
override first, only mappings landing on active payment accounts are
offered. Used by payment forms to pre-select the destination account.

## Unlinked payments (`GET payment-accounts/unlinked`)

The "not linked" list — payment rows recorded **without** an explicit
`payment_account_id`. Their journals still post (via the tender.* method
mapping or Suspense); `current_account` shows where the money lands.

- Scans `sale_payments`, `purchase_payments`, `expense_payments`, and
  `sales_returns` (their refund tender leg) —
  `payment_account_id IS NULL`, branch-scoped via
  `BranchScope::accessibleIds`, newest-first, **500 rows per type**.
- Row: source_type/id, label, payment_no, document ref (invoice/PO/
  expense/return no), party (customer/supplier), method, amount, date,
  branch, `current_account` name (or `Suspense`).

## Link / unlink (`PATCH payment-accounts/link`, `payments.manage`)

Assigns (or clears) a payment's `payment_account_id` and **reposts its
journal** — the tender line moves to the chosen account (the reversal +
repost is idempotent; repeated links never double-count).

- `source_type` ∈ `pos_sale_payment` / `purchase_payment` /
  `expense_payment` / `sales_return`; the row is loaded
  `withoutGlobalScopes` inside the session company (cross-tenant ids
  404). Linking a return reposts the whole `sales_return` journal —
  only its refund tender leg moves accounts.
- **Branch authorization on the payment's own branch** — restricted
  users can't reassign cash in branches they can't access, and NULL-
  branch payments fail closed.
- Linking to a **branch-scoped** payment account additionally requires
  `BranchScope::assertCanAccess` on the account's branch.
- Audited `link`/`unlink` (`payment_account` module). Response flags
  `journal_posted` — a closed period repost fails safe and flags the
  payment on the integrity monitor instead of pretending it moved.

## How payments land in accounts (recap)

`payment_account_id` on the row → that account; else `tender.{method}`
→ its mapped account; unmapped → Suspense (integrity screen flags it).
`CASH_UNLINKED` payments land in **Suspense by design** — the key is
deliberately unseeded so unlinked cash is triaged through this queue
(`PaymentAccountTest` enforces it never touches Cash on Hand). AC1
fixed the UI half: `tender.cash_unlinked` is now in `MAPPING_KEYS`, so
a tenant preferring a dedicated account (e.g. "Undeposited Cash") can
map it; unmapped → Suspense triage remains.
