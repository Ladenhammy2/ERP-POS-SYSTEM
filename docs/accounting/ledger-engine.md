# The Ledger Engine — `LedgerService` + `PostingService`

Two services, one contract: `PostingService` translates an operational
event into a line list; `LedgerService` is the only code allowed to write
`acc_journals`/`acc_journal_lines` and move `acc_accounts.current_balance`.
Nothing else writes the ledger — not controllers, not jobs, not commands.

## `LedgerService` — the write choke point

Entry shape (all postings):

```php
[
  'company_id' => int, 'branch_id' => ?int, 'entry_date' => 'Y-m-d',
  'reference_number' => ?string,
  'source_type' => ?string, 'source_id' => ?int,   // idempotency key
  'memo' => ?string, 'created_by' => ?int,
  'client_request_id' => ?string,                 // manual-path idempotency
  'currency_code'/'fx_rate'/'foreign_amount' => FX capture (optional),
  'lines' => [
    ['account_id' => int, 'debit' => float, 'memo' => ?string],
    ['account_key' => 'sale.revenue', 'credit' => float], // resolved via mappings
  ],
]
```

### `post($entry)` — automated path

1. `assertPeriodOpen(company, entry_date)` — `ClosedAccountingPeriodException`
   if the entry's month is closed (see `periods-integrity.md`).
2. **Source idempotency**: a `posted` journal already exists for
   `source_type`+`source_id`+company ⇒ returned as-is. Re-saves, queue
   retries, double-clicks never double-post.
3. `normalizeLines` — `account_key` resolves via `acc_account_mappings`
   (branch-specific row first, then `branch_id NULL` company default);
   an **unmapped key falls back to the company Suspense account** with a
   warning log — an operational event is never blocked by a config gap
   (the miss is still surfaced on the integrity screen). Line rules:
   exactly one positive `debit` XOR `credit`, ≥2 lines total.
4. `assertBalanced` — Σ debits == Σ credits at 4dp (`bccomp`).
5. `DB::transaction`: `journal_no = JRN-YYYY-NNNNN`
   (`NumberSequence`), `status='posted'`, `posted_at=now`, lines created
   (each `account_id` must exist and belong to the journal's company),
   then `applyBalances`.

### `draft($entry)` — manual path

Same validation pipeline, but `status='draft'` and **no balance
application** — a draft is invisible to reports and `current_balance`.
Every manual entry (journals, transfers, deposits, withdrawals) starts
here: maker-checker.

### `approve($journal)` — draft → posted

- Only `draft` → only via `journals.approve`.
- **Maker ≠ checker**: `created_by === approver` 403s for non-admins
  (admins may self-approve — the F-series SoD policy).
- Re-checks: period still open *on the journal's own entry date*, the
  approver's branch access covers `journal.branch_id`
  (`assertJournalBranchAccess` — restricted users need the journal's
  branch in `accessibleIds`; NULL-branch journals need unrestricted
  access), and `assertSufficientBalances` **again** (balances may have
  moved since drafting).
- Then `applyBalances` + `status='posted'`, `approved_by/at`, `posted_at`.

### `discardDraft($journal)` — hard delete, drafts only.

### `reverse($journal, $memo)` — the only void

- Only `posted` journals. Posts a mirror-image journal (each line's
  debit↔credit swapped) dated **today**, `source_type='journal_reversal'`,
  `source_id=original.id`; original marked `voided` +
  `reversed_by_journal_id` link.
- **Two period gates**: the original's own period must be open (voiding
  into a filed month would rewrite its statements) AND today's period
  must be open (that's where the reversal lands). The proper
  closed-period correction is a new entry in the open period.
- Posted journals are **never edited or deleted** — the ledger is
  append-only; corrections are always reversals.

### `repost($entry)` — void + post in one

Void the existing posted journal for the source (if any), then `post`.
Used by every edit-capable automated path — a repost is itself
idempotent (the second call finds the fresh posted journal and returns
it).

### `assertSufficientBalances($lines, $companyId)`

Manual-path-only guard: nets each line per account, `lockForUpdate`s the
account rows, and throws `InsufficientBalanceException` when any account
would go below zero on its normal side. **Not** applied inside
`post`/`reverse` — automated postings and reversals must never be
blocked (a reversal is the correction path; a sale can't be refused
because AR would dip).

### `applyBalances($journal)`

Adds Σ(debit−credit) to `acc_accounts.current_balance`, sign-normalized
by `isDebitNormal()` (asset+expense = debit-normal; liability+equity+
income = credit-normal). `current_balance` is a denormalized cache —
the journal lines are the truth; `verifyBalances`/`repairBalances`
re-derive and re-tie it (see `periods-integrity.md`).

### `resolveAccountId($key, $companyId, $branchId)`

Branch override (`branch_id = journal branch`) → company default
(`branch_id NULL`) → `UnmappedAccountException`. Publicly used by
`postCustomerDeposit`/`accountIdForKey` so callers can point a contra
line at a mapped account without importing module classes.

## `PostingService` — event → journal translator

One method per operational event (`posting-map.md` has all 15). Every
call:

- Loads the needed relations, computes amounts, builds `lines[]` with
  `account_key`/`account_id` mixes, then calls `ledger->post` or
  `->repost` inside `safely(...)`.
- `tenderLine($model, $amount, $side)` — the money-side helper: an
  explicit `payment_account_id` on the payment row posts to that CoA
  account directly; otherwise `tender.{payment_method}` resolves the
  method's mapped account.
- `push($lines, $key, $amount, $side)` — skips zeros, flips negatives
  onto the opposite side (signed inputs like return values and stock
  deltas stay one code path).

### `safely($fn, $sourceType, $sourceId, $companyId)` — failure contract

| Mode | On posting exception |
|---|---|
| `accounting.required=false` (default) | Log error → `PostingFailure` row (`acc_posting_failures`, upserted per source) → `posting_failed` audit row → throttled `AccountingPostingFailedNotification` to admins + `accounting.manage` holders (first occurrence or once/24h via `notified_at`) → **return null, operation commits**. The gap is durable state: the integrity monitor lists it, `repost` heals it. |
| `ACCOUNTING_REQUIRED=true` | Same recording, then throws `HttpResponseException` 422 → the **entire operational transaction rolls back**. The ledger becomes a hard gate — pick deliberately. |

All failure recording lives **inside the caller's transaction** (the flag
commits exactly when the operation does) and is itself try/catch-wrapped
so failure-logging can never poison a poisoned connection. A successful
post deletes any stored flag — self-healing.

### `voidSource($sourceType, $sourceId, $companyId, $memo)`

The delete-side counterpart: mirror-reverses every posted journal for
the source and clears its `PostingFailure` flag inside the same
transaction. Callers invoke it **before** deleting payment/document
rows so the reversal is the surviving money trail.

`voidSale($sale)` = `voidSource('pos_sale')` + `voidSource` per payment
(the `pos_sale_payment` journals are separate sources).
`repostSale($sale)` posts payments **first** so `postSale` treats them
as externally posted and never double-counts tenders — the restore path
(TrashController).

## Exceptions

`UnbalancedJournalException` (bad line shape/imbalance),
`ClosedAccountingPeriodException` (closed month),
`UnmappedAccountException` (no suspense account — a seeding failure),
`InsufficientBalanceException` (manual-path guard only).

## Immutability summary

- Posted journals: never edited, never deleted — void = reversal.
- Drafts: created/discarded freely; invisible to balances and reports.
- `current_balance`: denormalized cache, applied only at post/approve/
  reversal time, verifiable against Σ posted lines.
- Accounts with any journal history: type can't change, payment flag
  can't flip (retroactive reinterpretation guard — see
  `chart-of-accounts.md`).
