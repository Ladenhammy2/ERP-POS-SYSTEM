# Registry Report — Cash Registers

> **POS Reports Implementation — register / cash-drawer audit.** A
> single report under the `pos.reports` tab shell listing every POS
> register session — opening floats, cash sales, pay-ins, payouts,
> expected cash, and close variances.
>
> Unlike the other report docs there is **no dedicated report
> controller**: the page reuses `PosRegisterController`'s operational
> endpoints (`api/pos-registers`, `api/pos-registers/summary`). All
> queries are company-scoped via `BelongsToCompany`; `branch_id`
> filters go through `BranchScope::assertCanAccess`
> (`branch_id=0` = Head Office / NULL-branch drawers behind
> `assertCanViewCompanyLevel`); the table is server-paginated at
> 25/page through `useServerTable` and exports via `ExportsTable`;
> money uses the company default currency/precision, timestamps the
> default format.
>
> | Report | Tab | Permission | Endpoints |
> |---|---|---|---|
> | Registry Report | Registry Report | `pos_reports.registry` | `GET api/pos-registers` (list/export) · `GET api/pos-registers/summary` (KPIs) — the endpoints also accept `pos_register.view` or `pos_terminal.view` (writes like open/close/movements stay `pos_register.manage`) |

**Frontend:** `reports/pages/RegistryReportPage.jsx` ("Registry Report")
**Backend:** `POSbot/PosRegisterController.php` (`index`, `summary`,
`computeRegisterSummary`)

---

## Purpose & Scope

**Purpose.** The cash-register report — every drawer session with its
opening float, expected cash, counted cash and variance, so register
activity can be audited per cashier and location.

**In scope**

- Filters → request params (branch, user, status, dates)
- The summary KPI cards and the `computeRegisterSummary()` money math —
  what counts into expected cash
- The All Registers table — every column and status
- What the register lifecycle states mean for the numbers
- Edge cases — register-less cash, edited payments, movements

**Out of scope**

- Opening/closing a register at the till — [pos-terminal.md](pos-terminal.md)
- Payment-level analysis — [reports-financial.md](reports-financial.md)

## Filters → request params

`DateRangePicker` (`date_from`/`date_to` — applied to
`pos_registers.opened_at`; `date_to` is padded to `23:59:59`, i.e. it
matches registers **opened** in the range, not closed) · `FilterDropdown`
persisted under `report-filters:registry`:

- **Branch** (`BRANCH_FILTER`) — `0` = Head Office drawers
  (`branch_id` NULL, `assertCanViewCompanyLevel`).
- **Cashier** (`USER_FILTER`, relabeled) — `pos_registers.user_id`, the
  user who opened the drawer.
- **Status** — `OPEN` / `CLOSED`.

The same params are sent to **both** endpoints, so the KPI cards and
the table always agree.

## KPI cards (`GET api/pos-registers/summary`)

Two rows — 6 + 4 cards, all over the filtered `pos_registers` set:

```
Total Registers   = COUNT(*)
Open              = COUNT(*) WHERE status = 'OPEN'
Closed            = COUNT(*) WHERE status = 'CLOSED'
Opening Float     = Σ opening_float                                  (all rows)
Cash Sales        = Σ total_cash_sales  (stored column — see caveat) (all rows)
Pay-ins           = Σ total_payins      (stored column)              (all rows)
Payouts           = Σ total_payouts     (stored column)              (all rows)
Expected Cash     = Σ expected_cash     (CLOSED rows only)
Counted Cash      = Σ closing_cash_count(CLOSED rows only)
Variance          = Σ variance          (CLOSED rows only; card is green ≥ 0, red < 0)
```

> **KPI caveat — stored columns only.** The summary sums the
> **persisted** columns, which are written when a register
> **closes** (`close()` stores `total_cash_sales`, `total_payins`,
> `total_payouts`, `expected_cash`, `variance`…). OPEN registers carry
> zeros in those columns, so the Cash Sales / Pay-ins / Payouts cards
> effectively reflect **closed registers** — even though the table
> below shows live recomputed numbers for open drawers (next section).

## Register money math — `computeRegisterSummary()`

This is the formula every cash figure on the page derives from. For a
register it computes, live:

```
total_sales            = Σ sales.grand_total
                          where sale.register_id = reg ∧ status = COMPLETED

total_cash_sales       = Σ sale_payments.amount
                          on those COMPLETED register sales
                          where payment_method ∈ (CASH, CASH_UNLINKED)

total_refunds          = Σ sale_refunds.amount
                          where (refund.register_id = reg
                              OR refund.original_sale.register_id = reg)
                          ∧ payment_method ∈ (CASH, CASH_UNLINKED)

total_payins           = Σ pos_register_movements.amount WHERE type = 'PAYIN'
total_payouts          = Σ pos_register_movements.amount WHERE type = 'PAYOUT'
total_purchase_payouts = Σ purchase_payments.amount
                          WHERE register_id = reg ∧ payment_method ∈ CASH_METHODS
total_expense_payouts  = Σ expense_payments.amount
                          WHERE register_id = reg ∧ payment_method ∈ CASH_METHODS

expected_cash = opening_float + total_cash_sales − total_refunds
              + total_payins − total_payouts
              − total_purchase_payouts − total_expense_payouts      (rounded 4dp)
```

At close: `variance = closing_cash_count − expected_cash` — a positive
variance = cash over, negative = short. The close-time snapshot
(including all the totals above) is then **persisted** to the
register row, and `AccountingPoster::postRegisterVariance` journals
the difference — so the report reads closed drawers from stored
values while the accounting side already has the variance booked.

**Live hydration on read.** `index()` runs `hydrateOpenRegisters()` on
every result page: for each `OPEN` row it recomputes
`computeRegisterSummary` and overwrites `expected_cash`,
`total_sales`, `total_cash_sales`, `total_payins`, `total_payouts` —
open drawers always display current figures even though their stored
columns are still zero. CLOSED rows read the close-time snapshot.

## All Registers table — `GET api/pos-registers`

Server-paginated (25/page), default sort `opened_at` desc, export via
`?export=` → `registry-report` (13 CSV columns matching the table).
`search` filters `register_no`, `opening_notes`, `closing_notes`,
cashier name, branch name/code. Sortable whitelist covers every
column key. **No row actions** — this is a read-only listing (the
`{posRegister}` show endpoint exists but the report doesn't call it).

| Column | Source / formula | Notes |
|---|---|---|
| Register # | `register_no` | sortable, indigo mono |
| Status | `status` | sortable; OPEN = green badge + unlock icon, CLOSED = slate + lock |
| Cashier | `user.name` or `—` | sortable (`register_users.name`) |
| Branch | `branch.name` or `—` | sortable; NULL = Head Office |
| Opened | `opened_at` | sortable, `formatDateTime` |
| Closed | `closed_at` | sortable; `—` while open |
| Opening Float | `opening_float` | sortable, right |
| Cash Sales | `total_cash_sales` | sortable, right, green — live for OPEN, stored for CLOSED |
| Pay-ins | `total_payins` | sortable, right, green `+` prefix |
| Payouts | `total_payouts` | sortable, right, red `−` prefix |
| Expected Cash | `expected_cash` | sortable, right, semibold — live for OPEN; `—` when NULL |
| Counted Cash | `closing_cash_count` | sortable, right; `—` while open |
| Variance | `variance` | sortable, right, bold — `0` slate, `>0` green `+`, `<0` red; `—` while open |

Totals row (page-level sums): Opening Float, Cash Sales, Pay-ins,
Payouts, Expected Cash, Counted Cash, Variance.

## Register lifecycle (what the numbers mean)

| Phase | Endpoint | Effect on the report |
|---|---|---|
| Open | `POST api/pos-registers/open` | creates the `OPEN` row (`register_no` auto-generated); one OPEN register **per user+location** — a second open at the same branch 422s; branch-restricted users must pin a branch |
| Movements | `POST …/{reg}/movements` | PAYIN/PAYOUT rows (`PAYOUT` requires a reason and cannot exceed current `expected_cash`; movements are register-locked and idempotent) |
| Refunds / supplier & expense payouts | sale refund + payment endpoints | cash methods carrying `register_id` feed the expected-cash formula above |
| Close | `POST …/{reg}/close` | cashier-typed `closing_cash_count`; computes `variance`, snapshots all totals, flips status, posts the variance journal |

Only the owner can close or add movements (`user_id` check → 422);
close is compare-and-set on `status = OPEN` so a double-close can't
post a second variance journal.

## Errors — Registry Report

Read-only report reusing the register endpoints — errors are
permission and scope failures.

| Error | Cause |
|---|---|
| Generic `CheckPermission` 403 | `pos_reports.registry` on the summary/table/export endpoints |
| `BranchScope` 403 | foreign `?branch_id=` — including Head Office (0) for restricted users |
| Silent empty table | filter/permission mismatch renders an empty page, not a toast |

### Non-error behaviors

- OPEN registers are **live-hydrated** — `expected_cash` and variance
  recompute per read; a momentarily inconsistent row self-heals on the
  next fetch.
- `date_to` is padded to end-of-day and matches `opened_at` — a
  register opened inside the range but closed outside still appears.
- No close/move/delete actions exist here — the page never writes, so
  there are no validation paths.

## Edge cases & caveats

- **KPI vs table drift** — cards sum *stored* columns (closed drawers
  effectively), table rows show *live* values for open drawers; expect
  the Open card's rows to show richer cash figures than the KPI
  totals imply.
- **Variance is a close-time snapshot** — it never changes afterwards;
  `expected_cash`/`closing_cash_count`/`variance` are all `—` for
  OPEN rows until closed.
- **`date_from`/`date_to` filter `opened_at`** — a register opened
  before the range but closed inside it won't appear.
- **Non-cash sales don't move the drawer** — only `CASH` /
  `CASH_UNLINKED` payments and cash refunds/payouts enter
  `expected_cash`; `total_sales` (all-tender) is computed but not
  rendered on this page.
- **Payout ceiling** — a PAYOUT movement above the live
  `expected_cash` is refused server-side, which is why drawer cash
  can never go negative through movements.
- **Refunds count via two paths** — a cash refund linked directly to
  the register, or to a sale originally rung on it, both deduct.
