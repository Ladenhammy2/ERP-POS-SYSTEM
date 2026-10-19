# Financial Reports & Reconciliation

Page: **Accounting → Financial Reports** (`accounting.reports`; integrity
tab shares the code). Every report reads **posted** journal lines only —
drafts and voided originals are invisible (their reversals still count).
All report queries run through `reportBranchIds` — `?branch_id=` is
`assertCanAccess`-validated and restricted users are auto-narrowed;
because every journal is internally balanced, a per-branch trial balance
still ties out. Exports reuse `ExportsTable` (`export.view` + audit).

## Trial Balance — `GET accounting/reports/trial-balance`

`from`/`to`/`branch_id` → per-account Σ debit, Σ credit, net —
posted lines only. Footer totals must be equal by construction (a
non-zero diff means data corruption, not a feature).

## Profit & Loss — `GET accounting/reports/profit-loss`

Income accounts: credit − debit per account; expense accounts:
debit − credit. Returns `income[]`, `expenses[]`, `total_income`,
`total_expenses`, `net_profit` over the window.

## Balance Sheet — `GET accounting/reports/balance-sheet`

Point-in-time (`as_of`, default today): cumulative normal-side balances
for asset/liability/equity sections + a computed **"Current Period
Earnings"** equity line (income − expenses to date) so
Assets = Liabilities + Equity holds without a formal close process.

## General Ledger — `GET accounting/reports/ledger`

Per-account (or per `account_type`+`account_sub_type` combined) running
statement:

- `opening_balance` = net posted movement **before** `from`; closing =
  opening + whole-window net — both independent of pagination/search.
- Each row carries a SQL window `cumulative` so the running balance is
  correct on any filtered page; `balance` = sign × (opening +
  cumulative), sign-flipped for credit-normal accounts.
- Filters `from`/`to`/`branch_id`/`search` (journal_no, reference, memo,
  source, account); chronological order enforced; paginated; exports a
  full statement (date, journal, source, ref, account, memo, debit,
  credit, running balance).
- With no account selected it returns an empty page — the server-driven
  table mounts before a pick.

## AR Ageing — `GET accounting/reports/ageing-receivable`

Basis: **`sales.balance_due`** on COMPLETED, UNPAID/PARTIALLY_PAID
sales (the operational truth, which the AR account mirrors via
`postSale`/`postSalePayment`). Effective due = `due_date ?? sale_date`.

## AP Ageing — `GET accounting/reports/ageing-payable`

Basis: **`PurchaseOrder::received_balance_due`** (line totals prorated
by received qty, net of payments) on PARTIALLY/FULLY_RECEIVED POs —
only *received* goods are payable, matching the GRN posting trigger.

Both: `as_of`, `contact_id`, `branch_id`, `view=summary|details`,
`bucket_days` (default 30) → buckets `Current`, `1–N`, `N+1–2N`,
`2N+1–3N`, `>3N`. Summary aggregates per contact; details lists every
document. PHP bucketing (identical on MySQL + SQLite).

## Cash Flow — `GET accounting/reports/cash-flow`

Money in/out through `is_payment_account` accounts: a posted-line debit
is money in, a credit is money out.

- **Accounts** table: per-account opening (net pre-window), inflow,
  outflow, net, closing — the account list is itself a permission
  scope: restricted users see only accounts in their accessible
  branches; `?branch_id=` narrows journal lines, never which accounts
  may appear.
- **Categories**: lines bucketed by `source_type` — POS Sales, Sale
  Payments, Sales Refunds, Supplier Payments, Expense Payments,
  Payroll Payments, Advance Salary, Register Cash In/Out, Register
  Short/Over, Deposits, Withdrawals, Fund Transfers, Opening Balances,
  Manual Journals, Reversals (unknown types fall back to a title-cased
  key).
- **Transactions**: the full line-level view, paginated + searchable.
- `account_id` filter available; empty account set returns zeroed
  aggregates.

## Statement Reconciliation — `accounting/api/reconciliations*`

Bank / mobile-money / cash statement tie-out. `ReconStatement` (header:
payment account, `period_start`/`period_end`, `opening_balance`,
`closing_balance`, `source ∈ bank|mobile_money|cash|other`, status
`open`/`confirmed`) + `ReconLine` (imported external lines:
`line_date`, `description`, `reference`, signed `amount`,
`matched_journal_line_id`).

- **Import** (`POST {statement}/lines`): structured rows or pasted CSV
  (`date,description,amount[,reference]`); dates accept `Y-m-d`,
  `d/m/Y`, `m/d/Y`; non-zero signed amounts; ≤2000 lines/100KB CSV;
  per-row error reporting, partial import allowed. Locked on confirmed
  statements.
- **Auto-match** (`auto-match`): each unmatched statement line pairs
  with a posted journal line on the same account — same signed side
  (inflow→debit, outflow→credit), amount within **0.005**, journal date
  within **±3 days**, closest date wins. A journal line serves exactly
  one statement line, globally (`matchedJournalLineIds` across all
  statements).
- **Manual match/unmatch** — same validations; `match` validates the
  journal line belongs to the statement's account + a posted journal.
- **Confirm** — `closing_balance` must tie: `opening + Σ lines` within
  **0.01** else 422. Confirmed statements are immutable (imports,
  matches, delete all lock) — the match trail is the audit evidence;
  audit notes unmatched-line count at confirm.
- **Candidate list** (`show`): unmatched posted journal lines on the
  account within the window ± tolerance + summary (`lines`, `matched`,
  `expected_closing`, `ties` flag, `unmatched_journal_lines`).
- Audited: `statement_created`, `statement_confirmed`,
  `statement_deleted` (module `bank_reconciliation`; audit failures are
  swallowed — recon must never break on logging).
