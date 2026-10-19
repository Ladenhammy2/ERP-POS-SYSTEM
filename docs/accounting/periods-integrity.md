# Periods, Integrity Monitor & Ops Commands

Page: **Accounting → Settings → Periods** (`accounting.manage`) +
integrity surface inside Financial Reports (`accounting.reports`).

## Accounting periods — `acc_periods`

Month-granularity soft locks: `unique(company_id, year, month)`;
`closed_at`/`closed_by` + `reopened_at`/`reopened_by`/`reopen_reason`.

- `isClosed()` = `closed_at` set AND (`reopened_at` null OR
  `closed_at > reopened_at`) — both timestamps are kept, so
  close→reopen→close keeps a full forensic history instead of flipping
  a boolean.
- **Close** (`POST accounting-periods/close`): upserts the row with
  `closed_at=now` — closing an already-closed month just re-stamps;
  audit `closed` (module `acc_period`).
- **Reopen** (`POST accounting-periods/reopen`): requires a reason
  (5–500); keeps `closed_at`/`closed_by` as evidence and stamps the
  reopen fields; audit `reopened`.
- `AccPeriod::manualEntryFloor($companyId)` = first day of the earliest
  still-closed month — manual entries can't be backdated before it
  (before any close: `2000-01-01`). Journals, transfers, deposits,
  withdrawals all validate `entry_date >= floor`.

### What the gate actually blocks (`assertPeriodOpen`)

- `post`/`draft`/`repost`: the **entry's own month** must be open.
- `reverse`: **both** the original's month and today's month must be
  open — a voided closed-period entry would silently rewrite filed
  statements; the correction is a new entry in the open period.
- Automated postings hitting a closed month fail via `safely()` →
  durable `PostingFailure` + integrity row (or 422 rollback with
  `ACCOUNTING_REQUIRED`) — the document commits, the journal waits
  for a repost after reopen or lands nowhere.

## Posting failures — `acc_posting_failures`

`unique(company_id, source_type, source_id)`; `error` (≤1000),
`notified_at`. Written inside the caller's transaction by
`safely()` → the flag exists exactly iff the document does and the
journal doesn't; cleared on the next successful post (self-healing)
and on `voidSource`. `notified_at` throttles the alert to first-
occurrence / once-per-24h — `AccountingPostingFailedNotification`
goes database+mail to company admins + `accounting.manage` holders.

## Integrity monitor — `GET accounting/integrity/unposted`

Three gap classes on one screen:

1. **Unposted** — operational records that should carry a journal but
   don't. Scans all 13 automated source types (≤1000 rows each,
   ≤200 issues), `BranchScope::constrain`-ed per source's own branch
   column; `pos_sale_payment` rows within **300s** of their sale's
   `created_at` count as *inline* (carried inside the sale journal —
   same heuristic as `postSale`/backfill). Each issue carries its
   `PostingFailure` error + timestamp when flagged. A source whose
   *scan* fails surfaces as a `scan_error` row instead of hiding
   everything.
2. **Suspense** — posted journals that touched the company's Suspense
   account (unmapped `account_key` landed there); shows journal no,
   source, the suspense amount. Fix = map the key + repost.
3. **Balance drift** — `LedgerService::verifyBalances` re-derives
   Σ posted lines per account and diffs `current_balance` (tolerance
   0.0001); drift means a write bypassed the ledger path. Fix =
   `accounting:verify --fix`.

### Repost (`POST accounting/integrity/repost`, `journals.create`)

`{source_type, source_id}` → looks up the model (company-checked, 404
across tenants), `BranchScope::accessibleIds`-gates the record's own
branch (NULL branch fails closed for restricted users), then runs the
right poster — idempotent by source key. Response distinguishes "posted"
from "still failing (closed period / missing suspense / zero amount)".

## Console commands

All console-only (no schedule) — run on demand:

| Command | Purpose | Flags |
|---|---|---|
| `accounting:backfill` | Replay historical documents through `PostingService` — installs on a live book. Order matters: standalone sale payments first (so `postSale` excludes them), then sales, returns, GRNs, purchase payments, expenses, expense payments, adjustments, payroll. Skips sources already posted — safe to re-run. | `--from`, `--to`, `--company`, `--dry-run` |
| `accounting:repair` | Void **orphan journals** — posted journals whose source row no longer exists (deleted while module absent, hard deletes, pre-cascade data). Orphans are voided via reversal (never hard-deleted) — except orphans in **closed periods**, which are skipped + listed (a cleanup job never rewrites a filed period). `journal_reversal` orphans are listed only — they're the surviving audit trail. | `--company`, `--dry-run` |
| `accounting:verify` | Tie `current_balance` to Σ posted lines per company; exit 1 on any drift (monitoring-friendly). `--fix` writes the expected balance back + audits each correction. | `--company`, `--fix` |

## Failure-handling recap

`config('accounting.required')` (`ACCOUNTING_REQUIRED` env):

- **false (default)** — posting failure ⇒ flag + audit + notify, return
  null. Operations never block on bookkeeping; the integrity monitor is
  the reconciliation surface.
- **true** — posting failure ⇒ 422 + full transaction rollback. The
  ledger becomes a hard gate: nothing commits unjournalised. Choose
  before go-live; flipping mid-stream only affects new failures.

## Findings & gaps

- Info — `assertPeriodOpen` compares `closed_at > reopened_at` per
  month: re-closing a reopened month re-stamps `closed_at` — reopen
  history survives in the audit log, not the row (by design).
- Info — manual-entry floor uses the **earliest** closed month: entries
  can't predate it even in never-closed earlier months — the boundary
  between "open history" and "managed periods".
- Info — automated postings into a closed month park as
  `PostingFailure`s with no automatic retry — the integrity monitor +
  repost is the intentional recovery path.
