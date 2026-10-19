# Journals, Transfers & Opening Balances

The manual-money pages: Journal Entries (`journals.view`), Fund Transfers,
payment-account Deposits/Withdrawals (`payments.manage`), and the one-shot
Opening Balances tool. **Every manual entry is maker-checker** — it saves
as a `draft` and only moves money when a *different* user approves it.

## `acc_journals` / `acc_journal_lines`

| Column | Notes |
|---|---|
| `journal_no` | `JRN-YYYY-NNNNN`, globally unique, `NumberSequence` |
| `entry_date` | the accounting date — drives period gating |
| `reference_number` | operational ref (invoice_no, GRN no, payment no) |
| `source_type` + `source_id` | idempotency + traceability (`pos_sale`, `manual_journal`, `journal_reversal`, …) |
| `client_request_id` | manual-path idempotency (`Idempotent`) |
| `memo` | free text ≤1000 |
| `currency_code` / `fx_rate` / `foreign_amount` | FX capture — base = foreign × fx_rate (payslips, manual entries) |
| `status` | `draft` → `posted` → `voided` |
| `reversed_by_journal_id` | voided → its reversal journal |
| `created_by` / `approved_by` / `approved_at` / `posted_at` | the maker-checker trail |
| `branch_id` | document branch; NULL = company-level |

Lines: `account_id` (restrictOnDelete — a posted line locks its account
from deletion), `debit` XOR `credit` (decimal 16,4 — enforced at the DB
level via CHECK on MySQL and by `normalizeLines` everywhere), `memo`.

## Journal Entries page (`JournalsPage`)

- `GET journals` — filters `from`/`to`, `status`, `source_type`,
  `account_id` (whereHas lines), `branch_id`
  (`BranchScope::assertCanAccess`), `search` (journal_no / reference /
  memo / creator). Sortable: journal_no, entry_date, source_type,
  reference, memo, amount, totals, status, creator; default
  `entry_date desc`, 25/page. Export (csv/json/pdf/print) gated on
  `export.view` server-side — audited `data_export`.
- Row actions by status: **draft** → Approve (needs `journals.approve`,
  different user) or Discard; **posted** → Void (needs `journals.void`
  + a reason); **voided** → read-only, shows `reversed_by` link.
- Show = full line detail with account numbers/names + creator +
  reversal chain.

## Manual journal (`POST journals`, `JournalFormPage`)

- `entry_date` ≤ today, ≥ `AccPeriod::manualEntryFloor` — once a
  company starts closing periods, manual entries can't be backdated
  before its earliest still-closed month (before any close: anything
  back to 2000).
- `lines` 2–200, each `account_id` = active, non-group, company account;
  debit XOR credit; optional per-line memo.
- Optional FX capture: `currency_code` (currencies table) + `fx_rate`
  (>0) + `foreign_amount` — for entries reflecting a foreign-currency
  document.
- Validations: `assertSufficientBalances` (no account below zero on its
  normal side — row-locked against races) → `ledger->draft` → audit
  `created` (module `accounting_journal`).
- `client_request_id` + `Idempotent::run` — retries return the original
  draft (`deduplicated: true`).

## Approve (`POST journals/{id}/approve`, `journals.approve`)

`LedgerService::approve` — draft only; non-admin approver can't be the
creator; period still open on the journal's entry date; approver's
branch scope covers `journal.branch_id`; sufficiency re-checked under
lock; then `applyBalances` + `posted`. Audit `approved` — the moment
money actually moves is separately audited from drafting.

## Discard (`DELETE journals/{id}`, `journals.create`)

Drafts only — audit `draft_discarded` then hard delete (lines cascade).
Note: the audit is written *before* the delete call — a discard that
threw would leave an orphan audit claim (info AC10).

## Void (`POST journals/{id}/void`, `journals.void`)

Reason required (5–500 chars) → `LedgerService::reverse` — mirror-image
reversal posted today, original → `voided` + linked. Two period gates:
the original's month AND today's month must both be open (a filed
period is never rewritten — correct with a new entry). Audit `voided`
with reason + reversal journal_no.

## Fund transfers (`POST account-transfers`, `journals.create`)

Two-line draft: **Dr destination / Cr source**. `from ≠ to`, both active
non-group company accounts, amount > 0, same entry-date floor +
idempotency + sufficiency lock as journals. `TransfersPage` lists
`source_type='fund_transfer'` drafts with the same approve/discard/void
cycle and shows a live insufficiency hint against `current_balance`.

## Deposits & withdrawals (`payments.manage`, Payment Accounts page)

Same draft→approve mechanics, restricted contra types:

- **Deposit** (money IN, source_type `deposit`): Dr payment account /
  Cr `credit_account_id` — contra limited to **equity/liability**
  leaf accounts. Crediting income here would fabricate revenue straight
  into the bank — that's why income is excluded.
- **Withdrawal** (money OUT, source_type `withdrawal`): Dr
  `debit_account_id` / Cr payment account — contra limited to
  **asset/expense/equity/liability** (income excluded — debiting income
  hides it) + `assertSufficientBalances` on the spend.
- Both audited (`payment_account` module) at draft; the approval writes
  its own `accounting_journal` audit.

## Opening balances (`POST journals/opening-balances`, `accounts.manage`)

Go-live tool: `{entry_date, memo?, balances: [{account_id, amount}]}`
— each amount posts on the account's **normal side**; the net
difference offsets against `equity.opening_balance` (3950). Posted
directly (no draft stage) via `repost` on sentinel `source_id=1` —
**re-submitting voids the previous opening journal and posts fresh**;
exactly one live opening journal per company.

- Balances only to active non-group accounts; ≥1 non-zero required.
- Audit `opening_balances_posted`.

## Account picker

`GET journals/accounts` — active accounts, `search` on name/number,
top-50 by account_number; 60s cache keyed
company+branch+user+search.
