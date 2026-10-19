# Project Notes

## After dropping tables / re-migrating

The `sessions` table migration (`0001_01_01_000003_create_sessions_table.php`) is
included in the migrations directory. When using `SESSION_DRIVER=database`, this
table must exist or every request will fail with `Table 'pay.sessions' doesn't exist`.

Always run these commands after `php artisan migrate:fresh` or dropping tables:

```
php artisan migrate
php artisan db:seed
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear

npm run deploy:build

php artisan queue:work database --stop-when-empty



unzip -p backup.zip | mysql -h 127.0.0.1 -u u137213770_sehacore -p u137213770_sehacore
```

Then clear browser cookies (or open in incognito) to drop stale session IDs.

This prevents:
- "No application encryption key has been specified" (stale config cache)
- "Table 'pay.sessions' doesn't exist" (missing sessions table)
- "Access denied for user 'root'@'localhost'" (stale cached DB credentials)

## APP_KEY / "No application encryption key has been specified"

That error means `config('app.key')` was NULL at request time — for these
requests `.env` contributed nothing (the `production.ERROR` log prefix is the
fingerprint: `APP_ENV=local` in `.env`, so `production` is the hardcoded
fallback in `config/app.php`). Two causes:

- **Stale `bootstrap/cache/config.php`** — `config:cache`/`optimize` run while
  `.env` was unreadable bakes `'key' => null` permanently; while the cache file
  exists `.env` is never read. `php artisan config:clear` recovers. Do NOT run
  `config:cache`/`optimize` on this dev box unless `config('app.key')` verifies
  non-empty first.
- **`.env` transiently unreadable** — non-atomic editor saves, `key:generate`
  rewrites, backup tools. phpdotenv `safeLoad()` boots silently with zero vars.
  Avoid editing `.env` while Apache is serving requests.

`public/index.php` contains a boot guard that self-heals and refuses cleanly:

- Deletes a cached config whose `app.key` is empty (or corrupt/unreadable);
  if the unlink fails it refuses rather than booting keyless.
- When a valid cache exists the key is guaranteed — `.env` isn't consulted.
- A non-empty OS-level `APP_KEY` satisfies Laravel even if `.env` is
  unreadable; a **set-but-empty** one poisons it (Dotenv is immutable —
  `.env` can never override) → refused with `boot.ERROR`.
- `.env` is re-read 6×50ms — editor writes on Windows are non-atomic
  (truncate-then-write), so a single empty read at request time is the
  common false-negative. Still failing after ~300ms → `503` +
  `Retry-After: 2` + `boot.ERROR` log line, never the
  MissingAppKeyException cascade. If `boot.ERROR` lines appear, check what
  was writing `.env` at that timestamp.

Optional belt-and-suspenders: set `APP_KEY` as a real server env var — Dotenv
never overrides existing env vars, so the key survives any `.env` hiccup
(do NOT leave it as an empty string — that beats `.env` and keyless-boots
the app until the var is unset or filled):

```
setx /M APP_KEY "base64:<key>"   (then restart Apache)
# or Apache vhost:  SetEnv APP_KEY "base64:<key>"
```

Never keep live `.env` copies inside the repo tree (`datacopies/.env` holds a
DIFFERENT APP_KEY — if it ever shadows the real `.env`, all encrypted
sessions/cookies break with MAC errors).

## Company & branch data isolation

One rule: `company_user` = tenant membership; `branch_user` = permitted
locations — **restrictive whenever any exist for that company**.

- `User::hasCompanyAccess($companyId)` returns false the moment the user
  holds branch rows in that company (even with a `company_user` row) —
  this drives `accessibleBranchIds()`, the `BelongsToCompany` global
  scope, `EnforceUserScope`, and every `BranchController` endpoint.
- `User::accessibleCompanies()` = `company_user` companies + companies
  reached through branch assignments. Use it for switchers/payloads
  (login, `api/user`, `api/auth/profile`, `api/companies`) — never the
  raw `companies` relation.
- `BelongsToCompany` applies two global scopes: `company` (session
  `current_company_id`, `1=0` outside console without it) and `branch`
  (session `current_branch_id` narrow → else restricted `whereIn` →
  unrestricted users get no filter). Models opt out of NULL-row sharing
  via `protected static function branchScopeIncludesSharedRows(): bool
  { return false; }` — already set on all transactional models (sales,
  purchases, payments, expenses, registers, stock, transfers,
  adjustments, returns, proforma/quotation, HRM transactional).
  Masters (products, customers, suppliers, catalogs) keep the default
  `true` so company-level rows stay visible to branch users.
- **`App\Support\BranchScope`** is the chokepoint for queries that bypass
  the global scope (`DB::table`, `withoutGlobalScopes`):
  - `accessibleIds(): ?array` — null = unrestricted; `[]` = no access.
  - `assertCanAccess($branchId)` — 403s on foreign/other-company ids.
  - `resolvedBranchId($request)` — validated `?branch_id=` else session.
  - `constrain($query, $column, $narrowTo = null, $includeSharedRows = false)`
    — `$narrowTo` accepts a `Request` (validated) or a trusted int.
  - Any endpoint accepting `branch_id` MUST call `assertCanAccess`
    first — unvalidated request branch ids are an IDOR hole.
- `UserController` access pivots are actor-scoped end to end:
  - `store` never auto-attaches the session company when `branch_ids`
    are provided; with BOTH empty it copies the actor's own slice —
    session company for company-level actors, **their own branches**
    for restricted ones.
  - `assertIdsAssignable` requires `hasCompanyAccess` for company
    grants (branch-reach alone can't mint membership) and confines
    branch grants to the actor's accessible set; ids the target
    already holds are exempt.
  - `update` **merges** pivots: submitted ids replace only the actor's
    manageable slice — grants outside it (foreign companies/branches)
    are preserved, not wiped or required to be re-submitted.
- `branch_id` is mass-assignable and **required on `employees` and
  `departments` once the company has any branch** (`TenantRule::exists(
  'branches')` + `assertCanAccess`) — a NULL row would be invisible to
  every restricted user. Payslips inherit `employee.branch_id` on
  create/update/generate. NULLs are legacy data only.
- Transfers are special: index shows rows where owning/source/
  destination branch ∈ accessible; create/update require source ∈
  accessible (destination may be any company branch); location=0
  (company-level) is unrestricted-users only.
- Frontend: sidebar shows "All Assigned Branches" (union) for restricted
  multi-branch users; all filter dropdowns use `api/branches/search` or
  `api/branches/accessible` (both restricted server-side). `api/branches/search`
  also returns `has_company_access` + `current_id` (session branch); the shared
  `BRANCH_FILTER` in `FilterDropdown.jsx` consumes them via `autoSelectCurrent`
  (pre-selects current/only branch like the sidebar) and `restrictedAllLabel`
  ("All Assigned Branches"). `$user->branches()` join queries must select
  `branches.*`-qualified columns — bare `id` is ambiguous with `branch_user.id`.
  Filter async-option caches are keyed by `current_company_id`.
  `api/companies/search` (open) returns accessible companies + `current_id`
  + `can_switch` (superadmin, or `isAdmin` with >1 accessible — mirrors the
  switch endpoint's admin gate); `FilterDropdown`'s `CompanyContextSelect` renders it at the
  head of every `section`/`inline` filter strip (opt out via
  `showCompanySwitch={false}`). Never use `api/companies` for pickers — it
  requires `companies.view`. Company switching is **admin-only**:
  `api/company/switch` 403s non-admins (`isAdmin()`/superadmin enforced
  server-side), the sidebar + filter company
  controls render read-only for them, and `App.jsx` skips its storedId
  switch-sync for non-admin users.
- **Picker label resolves are open like their searches:** the
  `{resource}/{id}/lookup` endpoints are permission `null`
  (`users`, `departments`, `employees`, `payroll-periods`, currencies,
  product categories/brands/units, expense categories, warranty
  policies) — never resolve through `show()`: it requires `*.view` and
  writes a `viewed` audit per label resolution. Scope enforcement lives
  inside `lookup()` (company scope via model binding /
  `assertUserInScope`). `api/users/{id}/lookup` additionally strips
  `email` without `users.view|users.manage` and 403s permissionless
  sessions, mirroring `api/users/search`. `api/roles/{id}/lookup` is the
  deliberate exception — the F10 route middleware
  (`roles.view,roles.manage,users.view,users.create,users.edit`) keeps
  the role catalog management-only while returning only `{id,name,code}`.
- `ContextFilterStrip` (exported from `FilterDropdown`) renders Company +
  Branch controls as a standalone card for dashboard-style pages whose
  widgets are server-scoped (e.g. `PosHomePage`). It is a plain FILTER:
  emits `{ company_id, branch_id }` via onChange (`branch_id: 'all'` =
  accessible union) which the page sends as request params — no session
  mutation, no reload. Endpoints opt in with
  `BranchScope::applyContext($request)` (validates `?company_id=` against
  accessible companies, stashes it so `BelongsToCompany` scopes +
  `accessibleIds`/`assertCanAccess` follow), then pass `$request` to
  `constrain`/`resolvedBranchId` for `?branch_id=` (or `'all'`).
  `api/branches/search` accepts `?company_id=` for the same reason.
- Tests: `tests/Feature/BranchScopingTest.php` covers restricted/union/
  session-narrow/403/admin semantics.
- **Delete semantics are asymmetric:** `companies` delete
  `cascadeOnDelete`s every `company_id` (~100+ tables) **except**
  `audit_logs`/`document_audit_logs`, which are `nullable +
  nullOnDelete` — a deleted tenant's trail detaches (`company_id →
  NULL`) instead of dying (migration
  `2026_10_13_220000`). `branches` delete `nullOnDelete`s every
  `branch_id` (~70 tables — rows relocate to company-level NULL,
  visible only to unrestricted users) **except** `stock_transfers`
  (both endpoints `cascadeOnDelete` — transfer rows die) and
  `branch_user` (grants cascade). Company delete is guarded
  (superadmin-only, session-company 422, typed-confirm UI,
  delete+audit in one transaction — CO1). **Branch delete is
  attended** (BR1): `BranchController::REFERENCE_TABLES` drives a
  `references` + `is_current` decoration on index rows; the UI requires
  typing the branch name and splits the consequence into "moved to
  company level" vs "permanently deleted" counts; `destroy` 403s
  branch-restricted actors ("Only a company-level user can delete a
  branch") and wraps delete+audit in one `DB::transaction`. A branch
  delete still NULLs `employees`/`departments` (where `branch_id` is
  required once the company has branches) — the dialog discloses it,
  but the "legacy NULL" repair burden remains a known cost.
- **Company suspension (`companies.is_active`) is enforced:**
  `User::accessibleCompanies()` excludes suspended companies for
  non-superadmins (index, pickers, switch targets, `api/user`
  companies), `EnforceUserScope` forgets the session scope and 403s
  when the session company is suspended, and `is_active` is stripped
  from non-superadmin update payloads — suspension is a superadmin
  lever. Superadmins retain full access to suspended tenants.

## Tenant-safe validation

Never use plain `exists:table,id` for company-owned tables — it validates
against every tenant. Use `App\Support\TenantRule`:

- `TenantRule::exists('customers')` — tables with a `company_id` column.
- `TenantRule::existsForParent('sale_items', 'sales', 'sale_id')` — child
  tables without `company_id`, scoped through the parent row.
- `TenantRule::companyUser()` — `users` (no `company_id`; membership is via
  `company_user` / `branch_user` pivots).
- `TenantRule::unique('employees', 'employee_number')` /
  `TenantRule::unique('branches', 'code')` — per-company
  uniqueness for tenant natural keys. With no session company it stays
  GLOBAL (stricter, not weaker — the inverse of exists' fail-closed).

All three fail closed (match nothing) when there is no session company.
Global tables (`roles`, `permissions`, `companies`, `currencies`,
`sa_*`) stay on plain `exists`.

## Child-table tenancy (models WITHOUT company_id)

Line-item tables (`sale_items`, `purchase_order_items`,
`goods_received_note_items`, `sales_return_items`,
`stock_adjustment_items`, `stock_transfer_items`, `opening_stock_items`,
`quotation_items`, `proforma_items`, `expense_attachments`,
`acc_journal_lines`) have **no `company_id`/`branch_id` column** — they
cannot use `BelongsToCompany`. Isolation flows through the scoped
parent: `existsForParent` on writes, and on reads every query MUST pin
to the parent — `->whereHas('sale')`, `->whereIn('sale_id',
$scopedSubquery)`, or a product/expense id already resolved inside the
tenant. The trap: `SaleItem::query()` with only *conditional* whereHas
aggregates every tenant's rows — `AdjustmentReportController::
applyFilters` leaked this way until an unconditional
`whereHas('header')` was added at its top. Any new report/aggregate on
a child model needs the same unconditional parent pin.
`stock_transfer_item_batches`/`payslip_items` DO carry `company_id` and
use the trait normally. `currencies` is referenced by
**`code` string, never id** — `CurrencyController::REFERENCE_COLUMNS`
maps all 10 loose-string columns across 9 tables
(`companies.default_currency_code`, `employees.currency_1/2`,
`deliveries.cost_currency`, `payslips.currency_code/_2`,
`payslip_items`, `allowances`, `employee_allowance`, `deductions`,
`employee_deduction`, `advance_salary_requests`). Consequently:
`code` is immutable on update (`Rule::in([current])`), `destroy` is
in-use-guarded by that map, `index`/`show` ship `references_count`,
`search` is `is_active`-only (existing references still resolve via
unfiltered `lookup` + `company.currency`), and `currencies.manage`
sits on `security.platform_permissions` — keep it there; tenant
writes to a global catalog hit every tenant. Write-side consumers
validate via `TenantRule::currencyCode($grandfathered)` —
`exists:currencies,code` + `is_active` (own unchanged code
grandfathered on update, `assertActive` convention). Any new
consumer storing a currency code MUST use it, never a bare
`size:3`. `AsyncSelect` pickers for such code-valued fields
must use `valueKey="code"` — its `resolveEndpoint` only fires for
`valueKey='id'`, so passing a `/lookup` resolver there is dead code
unless binding switches to `{currency:code}`.

`is_active` is a separate axis — `exists` deliberately does NOT filter
on it (a document edited after its party was deactivated must stay
correctable). Where a NEW reference is written, call
`TenantRule::assertActive('products', $ids, $grandfatheredIds)` — 422
"Inactive records cannot be used: {names}". Applied on sale/PO/
quotation/proforma store and update (items + PO supplier), with lines
already on the document grandfathered. Deliberately open: customers
on any path (#11 — inactive means no new credit, cash sales stay
legal), GRN receipt, stock adjustments/transfers/opening stock
(deactivated stock still needs write-offs and receiving), expense
payee (paying a deactivated supplier's old invoices).

## Expiry & batch policy on sale paths

Expired stock never leaves the building. Every route that deducts stock
through a sale (`SaleController::store/update/complete`, proforma and
quotation `convert`) enforces `App\Support\BatchExpiryPolicy`:

- `BatchExpiryPolicy::assertSellable($batch, $product)` — an explicitly
  supplied `batch_id` must not be expired (422). On `update()`, batches
  already attributed to the sale are exempt (restore + re-deduct is
  net-zero bookkeeping); only newly introduced expired batches are blocked.
- `BatchExpiryPolicy::assertExpiryRequired($product, $expiryDate)` —
  `expiry_tracking` products must carry `expiry_date` on every created
  batch (GRN receipt, posted opening stock) — a NULL expiry never alerts
  and never blocks. Stock-adjustment ADD refuses to auto-create an
  undated batch for expiry-tracked products (pick an existing dated
  batch). Drafts are exempt (no batches created until posted).
- `BatchExpiryPolicy::today()` resolves "today" in the **company
  timezone** (session company → `companies.timezone`, app TZ fallback) —
  every expiry comparison (`isExpired`, `scopeSellable`,
  `assertNotOnlyExpiredStock`, the batch-expiry report, the expiry-alert
  command) uses it so the POS block and the dashboard/report agree on
  what "expired today" means. `isExpired` still returns false for NULL.
- `BatchExpiryPolicy::scopeSellable($query)` — FEFO and POS batch pickers
  only see unexpired stock. A batch expiring today is still sellable.
  **FEFO ordering is `orderByRaw('expiry_date IS NULL')` then
  `expiry_date ASC`** — plain ASC sorts NULL first in MySQL/SQLite, which
  would consume never-expiring stock before tomorrow-expiring stock.
- `BatchExpiryPolicy::assertNotOnlyExpiredStock($product, $branchId, $qty)` —
  for `lot_batch_tracking` **or `expiry_tracking`** products whose
  request can't be covered without expired stock at the location
  (`on_hand − expired < qty`, so unbatched headroom counts as sellable):
  refuse (422) so it gets written off via stock adjustment instead.
- **FEFO runs on every sale write path for tracked products**
  (`lot_batch_tracking OR expiry_tracking`, no explicit batch): store(),
  update(), complete() all multi-batch-consume earliest-expiring sellable
  batches at the sale's location (first batch stamps `sale_items.batch_id`,
  guarded decrement, race → retry-then-skip). Partial coverage falls to
  `assertNotOnlyExpiredStock` on the uncovered remainder. Untracked
  products stay unbatched unless a batch is explicitly chosen.
- There is no `confirm_expired` override anywhere — batch validation also
  requires the batch to belong to the item's product and the sale's
  location (`branch_id` NULL-safe).
- **`product_batches.status` is derived, never stored** — the column was
  dropped; `ProductBatch::getStatusAttribute` computes DEPLETED
  (`current_quantity <= 0`), EXPIRED (`expiry_date < today`), else
  ACTIVE. `BatchExpiryReportController` maps the `status` filter/KPI to
  those predicates.
- **Per-batch attribution (`sale_item_batches`)** — every consumed portion
  records `{sale_item_id, batch_id, quantity}`; `sale_items.batch_id` keeps
  the first lot for display. Resalable returns restock **pro-rata** across
  the actual splits (`SaleItemBatch::proportionalAllocations` — last split
  absorbs rounding); cancel-return recomputes the same allocation.
  `restoreFrom` reverses reversals (sale update/destroy/makeDraft/
  makeProforma/convertToQuotation) per-lot, with `batch_id` fallback for
  legacy unsplit items. Rewritten `sale_items` wipe stale splits on update
  (`batchSplits()->delete()` before re-deduct) and on `complete()`.
- **GRN batch resolution** — identity is `(product, batch_number,
  branch)`; dates are attributes, not matchers. Matching number +
  matching dates → top-up (`current`+`initial` qty grow, `unit_cost`
  blends). Same number + **different dates** = a different lot → a
  derived batch `{batch_no}-{grn_number}` is minted (never 422, never
  re-dates the original); repeat receipts find the derived sibling by
  `LIKE {no}-%` + exact-date match and top it up. Expired existing
  batch or past `expiry_date` → 422 `receiving_expired` unless
  `items.*.receive_expired` (the Receive-PO page confirms+resubmits).
  `grn_items.batch_no` stores the **resolved** number (incl. auto
  `GRN-{n}-{pid}`), which is what `ReceiptStockGuard`/delete reversal
  key on — auto-named items keep the conservative "any unbatched sale
  may have drawn from it" block.

## Credit enforcement on sale paths

`App\Support\CreditPolicy::assertCanExtend($customerId, $newDue,
$excludeSaleId, $previousDue)` runs inside the transaction wherever a
COMPLETED sale would carry `balance_due > 0` — `SaleController`
store/update/complete plus quotation and proforma `convert`. It locks the
customer row `FOR UPDATE` and compares `opening_balance + Σ COMPLETED
sales.balance_due` (company-wide, `withoutGlobalScopes` — exposure ignores
branch restriction) + the new due against `customers.credit_limit`.

- `credit_limit` NULL = unlimited (matches the customer reports).
- `customer_id` NULL + due > 0 → `422 customer_required` — anonymous
  receivables are not allowed.
- Over the ceiling → `422 credit_limit_exceeded` (message carries the
  remaining credit for the toast).
- Edits that keep or lower an already-over-limit due are allowed (a
  correction is not new credit).
- `customers.is_active = false` + a due *increase* → `422
  customer_inactive` — deactivation freezes credit. Even
  `sales.credit_override` cannot bypass it (reactivating is the
  permissioned, audited way back). Paid sales and due-lowering edits
  are unaffected.
- `sales.credit_override` is the deliberate bypass — **exact-match
  (F6): `sales.manage` does NOT imply it**; admins pass via the
  `isAdmin()` bypass. See *SoD override codes* below.

## Sales returns, store credit & exchanges

`Sale::LIVE_STATUSES` = `COMPLETED`, `PARTIALLY_RETURNED`,
`FULLY_RETURNED` — every "is this sale live" check (payments, credit
exposure, reports, editable-completed gates) uses it; literal
`'COMPLETED'` comparisons are for *return record* status only
(`sales_returns.status = 'COMPLETED'`).

**Return decision engine** (`SalesReturnService::processReturn`, inside
one transaction with the sale `lockForUpdate`):

```
netSale   = grand_total − return_total
position  = netSale − amount_paid
position > 0 → customer owes (new_due); < 0 → overpaid → refund
```

Refund `status`: CASH/CASH_UNLINKED/STORE_CREDIT settle `PAID` instantly
(cash needs an open drawer); BANK_TRANSFER/CHEQUE/MOBILE_MONEY stay
`PENDING` in **Refunds Payable** (`sale.refunds_payable`) until
`POST api/sale-refunds/{id}/mark-paid` posts the settlement journal
(`pos_sale_refund_settlement`).

**Return lifecycle on the sale:** `total_returned_amount` accrues →
`PARTIALLY_RETURNED`; covers `grand_total` → `FULLY_RETURNED`. Cancelling
walks it back. `update()` keeps the return status — a submitted
`'COMPLETED'` never downgrades it. Sales with returns can't be deleted /
made-draft / converted; returned *lines* can't be dropped or shrunk
below their returned qty (unreturned lines stay editable).

**Store credit** (`customers.credit_balance` +
`customer_credit_transactions` via `CustomerCreditService` — all
movements row-locked with `balance_after` snapshots):

- Issued by `refund_method=STORE_CREDIT` returns (GL: `tender.
  store_credit` → 2500 Customer Deposits) and exchange leftovers.
- Redeemed by the `STORE_CREDIT` payment method — walk-in or
  insufficient balance → 422; delete/deny restores it.
- Cancelling the issuing return revokes unspent credit; **spent** credit
  or a `PAID` non-cash refund blocks the cancel (settlement already
  posted).
- Surfaced at `api/customers/{id}/balance`, customer search, report
  summary, customer ledger, POS tile + payment modal.

**Exchanges** — `POST api/sale-exchanges` (`SaleExchangeService`, one
transaction): return leg (refund shaped as STORE_CREDIT/cash-credit) +
a fresh COMPLETED sale via `SaleController::store` + credit payment +
optional settlement payment. `Idempotent` keys are suffixed
(`{key}-sale/-credit/-settle`); keyless submissions get NO dedup key.
Outcome: `even` / `upsell` (difference charged) / `downsell` (leftover
→ credit_balance) / `return_only`.

**Sequence uniques are company-scoped** — `unique(company_id, col)` on
every `NumberSequence`/tenant-code column (migrations
`2026_12_19_010000` + `2026_12_19_010100`; earlier fix-migrations had
already covered deliveries, products.sku/barcode, departments,
employees, allowances, deductions, leave_types). The idempotent
`Schema::hasIndex` guard pattern in `010100` skips tables already
converted — reuse it for any new per-company unique.

## SoD override codes (deliberate bypasses)

These codes punch through segregation-of-duties or physical-safety
checks. They are exact-match where listed, and every one of them (or a
role containing one, plus any `*.manage`) triggers the F13
maker-checker queue on grant — a non-superadmin cannot hand them out
alone. Reserve them for manager-tier roles; never cashier/clerk roles.
Only `admin` holds them in the seeded data.

| Code | Bypasses | Exact-match (manage can't imply) | Hold for |
|---|---|---|---|
| `sales.cash_without_register` | cash movement with no open drawer | yes | manager/float holder |
| `sales.credit_override` | customer credit-limit ceiling | yes | credit manager |
| `sales.tax_override` | line tax-rate change off the product default | yes | finance/admin |
| `sales.edit_completed` | editing a COMPLETED sale | yes | admin/manager corrections |
| `stock_transfer.manage` | creator-receive + deviating unit costs | n/a — is a `.manage` | inventory manager |
| `stock_adjustment.manage` | posting own drafts | n/a — is a `.manage` | inventory manager |
| `expense.manage` | approve/pay/cancel own submissions | n/a — is a `.manage` | finance manager |

- The three `*.manage` bypasses are **bundled**: granting the manage
  confers the override with it (the seeded descriptions say so — the
  F13 approver sees the disclosure). There is no separate narrower
  code; splitting one is a deliberate future hardening.
- **No use-time approval** — these are synchronous point-of-action
  decisions (a credit override mid-checkout cannot wait). The controls
  are grant-side approval + the audit trail (every sale/expense/
  transfer/adjustment mutation writes an `AuditLog` row with actor +
  old/new values).
- Frontend must not OR-in `.manage` for the four sales codes — the
  backend rejects them, so the UI would offer a control that 422s.

## Audit writes are transaction-scoped (#22)

Every `logAudit` / `AuditLog::create` call site sits **inside** the
`DB::transaction` that performs the business write — never after it.
The guarantee runs both ways:

- A rolled-back change leaves **no** audit row (the audit rolls back
  with it).
- A failed audit write rolls back the change — no commit without an
  audit trail. For non-repudiation that fail-closed direction is
  deliberate; `DB::afterCommit` was rejected because an audit failure
  there silently loses the row while the operation stays committed.

Lone write+audit pairs (product/customer/supplier/lookup CRUD, status
flips like proforma sent/accepted, expense approve CAS) are wrapped in
their own `DB::transaction` — including the compare-and-set UPDATE, so
a journal/audit failure also rolls back the status flip. On
`Idempotent::run` create paths the audit is gated on
`wasRecentlyCreated` inside the closure: a duplicate-race loser rolls
back (its audit dies with it) and replays never double-log.

Note: `PurchaseOrderController`, `PurchasePaymentController`,
`GoodsReceivedNoteController` (create + delete), `PosRegisterController`
(open + close), and `TrashController` (restore + force-delete) now all
audit inside their mutation transactions — the force-delete snapshot
(record + items) is the only trace that survives a hard delete. Admin
controllers (roles/users/branches) were out of scope of this pass.

## Drawer attribution on payments (#21)

`register_id` records **whose drawer physically holds the cash**, never
who last touched the record — editor identity lives in the `AuditLog`
row (`user_id` + old/new snapshot) and `collected_by`.

- `sale_payments` has **no** `register_id` column; Z-report cash
  reconciles through `sale.register_id`. `SalePaymentController::update`
  never overwrites it, so a drawer-less manager correcting a teller's
  cash payment leaves the money attributed to the drawer that holds it.
- Payment **edit** asserts a drawer (`register_required` /
  `cash_without_register`) only when the *new* method is cash AND the
  sale is register-less — cash that would otherwise reconcile nowhere.
  Register-linked sales skip the check: demanding the editor have a
  drawer would block legitimate corrections.
- `purchase_payments` / `expense_payments` carry `register_id` on the
  row itself; their update re-asserts a drawer for cash and falls back
  to the existing link (`$drawer?->id ?? $payment->register_id`) — a
  drawer-less editor (override required) preserves the original drawer.

## Usage-checked deletes

Deletes that would silently strip a `nullOnDelete` FK are blocked with
422 + "Deactivate it instead" — never rely on the FK to clean up:

- **Customers** — blocked when `sales`, `quotations`, `proformas` or
  `sales_returns` rows (incl. trashed) reference them; the seeded
  **Walk-in** customer (`company`-scoped `name LIKE '%walk%'`, the
  anonymous-sale fold in customer reports) can never be deleted.
  Parked `pos_holds` don't count.
- **Suppliers** — blocked when `purchase_orders`,
  `goods_received_notes`, `expenses` (payee) or `products` (default
  supplier) reference them.
- **Product lookups** (categories, brands, units, warranties, tax
  rates) — blocked while any product references them (`withTrashed`
  counts); tax-group components and in-use expense categories too.
- Checks run at table level inside `destroy()` so soft-deleted
  documents still count — restoring one would resurrect the link.
- **Attribute values are deliberately unchecked** —
  `product_attribute_values` has no inbound references (variants are
  standalone products with the combo baked into the name as text);
  `is_active=false` retires a value from future combinations.

## Item-line rewrites & cascade guards

Update paths rebuild line items by `items()->delete()` + recreate
(PO, transfer, adjustment, proforma, quotation, opening-stock) — safe
because those item tables have **no inbound references**. Two tables
do, and both are `cascadeOnDelete`, so their delete legs are guarded:

- `sale_items` ← `sales_return_items.original_sale_item_id`. Sale
  `update()` is diff-based (submitted `items.*.id` update in place,
  leftover rows deleted) — deleting a line referenced by a return →
  422. `makeProforma`/`convertToQuotation` (which delete all items)
  422 when the sale has any returns, live or trashed.
- `purchase_order_items` ← `goods_received_note_items.po_item_id`.
  PO `update()` is blocked by `received_qty > 0` **or any GRN row** —
  a zero-qty receipt still pins lines.

Trash `forceDelete` guards the same cascades laterally: a sale with
returns (live or trashed) and a product referenced by any
item/movement/batch/stock table → 422.

## Verification commands

- **Tests:** `php artisan test`
- **Frontend build:** `npm run build`
- **Migrations:** `php artisan migrate`

## Config cache is required on XAMPP (Windows Apache)

phpdotenv is not thread-safe under Apache's threaded `mpm_winnt`: concurrent
requests intermittently boot with an empty environment → `production`, no
`APP_KEY`, generic 500 "Server Error" (`No application encryption key has been
specified` in the log). Keep the config cached:

- After any `.env` / `config/*` change: `php artisan config:cache` (a bare
  `config:clear` re-exposes the race — always re-cache afterwards).
- Never call `env()` outside config files — it returns null once cached.
  Module settings live in `Modules/<Name>/Config/config.php` merged via
  `mergeConfigFrom` (e.g. `backup.encryption_key`, `notifications.*`).
- `phpunit.xml` points `APP_CONFIG_CACHE` at a never-written file so tests
  ignore the cache — otherwise `RefreshDatabase` would run against MySQL.

## Capacitor / Android shell

- `capacitor.config.ts` loads the live app via `server.url`, driven by
  `CAP_SERVER_URL`: default is production `https://sehacore.com`; use
  `npm run cap:build:dev` for the LAN dev server (`http://192.168.77.66/pay`).
  `cleartext` is enabled automatically only for `http://` URLs.
  `pay/.htaccess` exempts that LAN host from the HTTPS redirect (WebViews
  reject the self-signed XAMPP cert).
- LAN hosts never get the Vite dev server: `AppServiceProvider` swaps the hot
  file for non-localhost requests and `app.blade.php` uses `@viteReactRefresh`
  — so run `npm run build` for the phone to see frontend changes.
- `npm run build` empties `public/build`; recreate the placeholder
  `public/build/index.html` before `npx cap sync`.
- Gradle 8.14.3 needs JDK ≤ 24: Android Studio Gradle JDK = `jbr-21`
  (`C:\Users\USER\.jdks\jbr-21.0.11`), not the bundled Java 25.
- Use `npm run cap:build` (build → `scripts/cap-placeholder.js` → `cap sync`,
  production URL) or `npm run cap:build:dev` (LAN dev URL). Loading
  `capacitor.config.ts` requires the `typescript` dev dependency — keep it
  installed.

## Mobile push (FCM)

- Notifications module channel `push` (template flag `auto_send_push`; reuses
  the in-app title/body; staff-only like `in_app`). Logs queue only for users
  with a row in `ntf_push_tokens` (one token = one device = one user;
  re-registering moves ownership; logout deletes it).
- Server sender: `Modules\Notifications\Support\FcmClient` (HTTP v1, RS256
  service-account JWT, token cached as `ntf:fcm:access_token`). Credentials:
  `notifications.fcm.credentials` → `FCM_CREDENTIALS`, default
  `storage/app/private/firebase-service-account.json` (gitignored — never
  commit or put under `public/`). Run `php artisan config:cache` after changes.
- App: `resources/js/native/pushNotifications.js` (`registerPush` on login,
  `unregisterPush` on logout; no-op outside Capacitor or when the module is
  off). Android channel `sehacore_alerts`; needs
  `android/app/google-services.json` (Firebase app `com.sehacore.app`).
- Pushes are delivered by the queue worker (`QUEUE_CONNECTION=database`).

## Permissions are fail-closed

- **Never treat `permissions: []` as unrestricted.** A loaded, empty permission
  array means *no access* — gate UI with `permissions.includes('<code>')` or
  `!item.permission || permissions.includes(...)`. The old
  `if (!permissions || permissions.length === 0) return true;` idiom is a
  fail-open bug — do not reintroduce it.
- **Login gate:** `POST /api/login` returns 403 (`login_denied` audit) for
  non-admin users whose role grants no active permissions — *except* the
  `employee` role, which is intentionally permissionless (self-service portal).
- **`api/user` and login responses include `is_admin`, `is_employee`, and
  `permissions`.** `app.jsx` shows a "No access" screen to a non-admin,
  non-employee user whose permissions load empty (mid-session revocation).
- Backend `User::hasPermission()` is already fail-closed and treats a
  `{ns}.manage` grant as covering `{ns}.*` children.

## Role-grant controls & audit chain (F8–F18)

- **`users.role` stores the role CODE only** — `User::resolvedRole()` has no
  numeric-id fallback (legacy rows were backfilled by
  `2026_12_09_000000_role_grant_controls_and_audit_chain`). Unknown/numeric
  values resolve to no role → no permissions. Renaming an in-use role's
  `code` is refused (it would silently orphan holders).
- **Time-boxed grants (F8):** `users.role_expires_at` — once past,
  `resolvedRole()`/`isAdmin()`/`permissionCodes()` all return nothing.
  Settable on create/edit via `role_expires_at`. Never test
  `$user->role === 'admin'` raw — it bypasses expiry; always
  `isAdmin()`/`isSuperadmin()` (BR7: the branches `index`/`switch`
  checks were the last raw holdouts).
- **Maker-checker on elevated grants (F13):** granting `admin` or any role
  holding an exact-match sensitive / platform-reserved / `*.manage` code
  by a non-superadmin queues `pending_role` (`pending_role_expires_at`,
  `role_change_requested_by/at`) instead of applying. The account's
  `users.role` sits on the `__pending__` sentinel (resolves to nothing).
  `POST api/users/{id}/approve-role` / `reject-role` (both need
  `users.edit`) — approver ≠ requester, re-passes `assertRoleAssignable`,
  applies under a `FOR UPDATE` row lock. Demotions/non-elevated changes
  apply directly. Approve/reject actions live in the User table's row menu.
  On update, `role` is `requiredIf(target not __pending__)` — a blank
  submission on a pending user preserves the queued grant (unrelated
  edits don't force a decision); a decided role can never be unset.
  `RoleController`'s "still assigned" checks match `users.role` **or**
  `users.pending_role` — a queued grant blocks the code rename/delete
  exactly like an applied one (name-only edits stay allowed).
- **Role list payload contract:** `GET api/roles` decorates each row with
  `is_writable` (the `isWritableBy` check — one `accessibleCompanies`
  fetch, not per-row), `is_system` (code ∈ `admin`/`employee`), and the
  owning `company {id,name}`. Management UIs must honor them: render
  read-only affordances on `is_writable === false` (Roles table shows
  *System role*/*Read-only*; the Assign dropdown labels and previews
  them with Save disabled) — the server guards are still the enforcer.
- **Role ownership changes are superadmin-only.** `RoleForm` shows an
  Owner select (Platform vs a company, from `api/companies/search`)
  only for `user.is_superadmin`; tenant saves omit `company_id` and the
  server resolves the owner (session company on create, immutable on
  update). `store` AND `update` both resolve the owner BEFORE
  validating `name` — the `unique(company_id,name)` rule must run
  against the scope the role is being created/re-owned INTO, or a
  superadmin re-own could mint a duplicate name in the destination
  company.
- **Login lockout (F5):** the login flow counts failed passwords in
  `failed_login_count` and sets `locked_until` at
  `security.lockout_threshold` (default 20 tries / 30 min) — the account
  refuses every attempt until expiry. Two admin unlock paths:
  `POST api/users/{id}/unlock` (`users.edit`, transaction + `unlocked`
  audit, 422 when not locked — "let them retry the same password") and
  any `update()` that sets `password` (clears both fields in-transaction
  before `SessionKiller` runs — a fresh credential never inherits a
  stale lock). The Users list shows a *locked until* Status badge +
  row action while `locked_until` is future.
- **Grant mutations are transactional (F14):** store/update/approve/reject
  wrap role+pivot+audit writes in `DB::transaction`; `destroy()` wraps
  delete+audit. `SessionKiller` stays outside the transaction.
- **Platform-reserved permissions (F18):** `config/security.php
  platform_permissions` (`backup.*`, `companies.create/delete`,
  `permissions.manage`) — `isAdmin()` bypass skips them,
  `permissionCodes()` filters them out, `permissions.index` hides them
  from non-superadmins, `assign()` rejects them for tenant actors, and
  the same veil strips them from nested `role.permissions` payloads
  (`roles` index/show, `assign` response). `permissions.show`'s
  holding-role list is `visibleTo`-scoped. Tenant
  admin ≠ platform owner; only `is_superadmin` exercises them.
- **Nav gates must never hinge on platform-reserved codes.** A sidebar
  `permission:` entry must list the codes a tenant actor can actually
  hold — e.g. Permissions gates on
  `['permissions.manage','permissions.assign','permissions.list']`, not
  `permissions.manage` alone (reserved → tenant-invisible → dead nav
  path while the tenant-usable APIs work). Tab/button gating must
  mirror the route map: `permissions.list` and `permissions.assign` are
  BOTH exact-match (`.manage` implies neither), so the Assign tab
  requires `assign + list + roles.view` together (catalog via
  `GET api/permissions`, role feed via `GET api/roles`) and List-tab
  mutations require `permissions.manage`. Frontend checks are
  affordance-hiding only — `CheckPermission` stays the enforcer.
- **SoD pairs are server-fed, never hardcoded in JS.** The Assign tab
  reads `GET api/permissions/sod-conflicts` (route registered BEFORE
  the apiResource — a literal segment would otherwise model-bind).
  Update `PermissionController::SOD_CONFLICTS` in one place; the UI
  marks pair-partnered checkboxes and blocks Save for non-superadmins
  (superadmin override is deliberate and still allowed).
- **Search endpoints (F10):** `api/roles/search` needs
  `roles.view|roles.manage|users.view|users.create|users.edit`;
  `api/users/search` stays tenant-scoped + authenticated but strips
  `email` for non-`users.view` callers and 403s permissionless sessions.
- **Party pickers are gated:** `api/customers/search` and
  `api/suppliers/search` accept ANY of a ROUTE_MAP array (map values may
  be code lists — the user needs one). Customers: `customers.*`,
  `sales.*`, `quotations.*`, `proforma.*`, `sales.return`,
  `pos_reports.sales/.product_sale/.sale_payment`. Suppliers:
  `suppliers.*`, `products.*`, `purchases.order.*`, `purchases.receive.*`,
  `purchases.completed.view`, `pos_reports.purchases/.product_purchase/
  .product/.purchase_payment`. Permissionless employees' weekly-plan
  customer pickers use `api/self/customers/search|{key}` (id/name/code
  only — no phone/email) via `CustomerSelect endpoint/resolveEndpoint`
  props.
- **403 bodies never include `required_permissions`** (F9) — in
  `CheckPermission` and every module's `Require*Permission` middleware.
- **Audit hash chain (F15a):** `audit_logs.prev_hash`/`row_hash` —
  `row_hash = sha256(prev_hash | canonical payload)`, computed in
  `AuditLog::creating` (key-canonicalized so JSON column reordering can't
  false-positive). `AuditLog::save()` wraps in a transaction and the
  prev-hash read is `lockForUpdate` so concurrent writers serialize.
  Verify with `php artisan audit:verify-chain` (exit 1 + first bad id on
  tamper). Pre-chain rows are `legacy` and skipped.
- **Impersonation attribution:** `audit_logs.impersonated_by` (nullable
  FK users) records the real platform actor. `AuditLog::creating`
  auto-stamps it from `session('impersonator_id')` — every audit row
  inside an impersonated session is tagged with no call-site changes.
  The Superadmin `impersonate()` captures the actor id BEFORE
  `Auth::login($target)` (afterwards `Auth::id()` is the tenant user);
  `impersonation/leave` stamps `impersonated_by` explicitly since the
  session key is pulled first. The audit-trail page shows a "via
  impersonation" marker via the `impersonator` relation.

## Company / branch scoping (business / location model)

Multi-tenancy follows the UltimatePOS dual-level model:
`company_id` = `business_id` (tenant isolation) and
`branch_id` = `location_id` (branch access inside a company).

- **Session keys:** `current_company_id` and `current_branch_id`. Set via
  `POST api/companies/{id}/switch`, `POST api/branch/switch/{id}`,
  `POST api/branch/clear`. `EnforceUserScope` (web middleware) auto-seeds the
  company (active-only for non-superadmins), drops suspended session
  companies (forget + 403), drops stale/cross-company branch selections, and
  auto-seeds `current_branch_id` when a user has exactly one accessible branch.
- **`BelongsToCompany` trait** applies two global scopes plus a `creating`
  hook:
  - company scope: `WHERE company_id = current_company_id` (fail-closed `1=0`
    when no company context outside console);
  - branch scope (only on tables that have `branch_id`): session branch →
    hard narrow; else company-level/admin users see everything; branch-only
    users see `branch_id IN (accessible) OR branch_id IS NULL`.
  - `creating`: fills `company_id` from session; fills `branch_id` from the
    session branch — or the user's single accessible branch — only when the
    attribute isn't set explicitly. Explicit `NULL` is respected and means
    **company-level record** (visible to all access levels).
- **User access:** `user->companies()` pivot = company-level ("access all
  locations"); `user->branches()` pivot (`branch_user`) = permitted
  locations. `User::hasCompanyAccess()` and `User::accessibleBranchIds()`
  (returns `null` = unrestricted, `[]` = none, array = those branches) are the
  equivalents of UltimatePOS `access_all_locations`/`permitted_locations()`.
- **Products are business-wide** (`products` has no `branch_id`); stock is
  per-location via `master_product_stocks.branch_id` (`NULL` = company-level,
  `branch_key` handles uniqueness). Child `*_items` tables have no
  `branch_id` — they inherit scope from their parent.
- **Product uniqueness:** `sku` is unique per `(company_id, sku)`; barcode
  via generated column `barcode_live` (barcode while live, NULL once
  soft-deleted) + unique `(company_id, barcode_live)` — trashed barcodes
  stay reusable. `ProductController::uniqueConflictResponse` maps either
  index's collision to a friendly 422 (never a raw 500).
- **POS registers require a location**: `pos-registers/open` returns
  `422 branch_required` when the company has active branches and no
  `current_branch_id` is selected; `PosTerminalPage` then shows a branch
  picker that calls `api/branch/switch/{id}` before opening.
- **Frontend:** the sidebar switcher (`Sidebar.jsx`) changes the *session*
  branch — every scoped query narrows instantly. Per-table filters use the
  shared `BRANCH_FILTER` / `ADDED_BY_FILTER` constants exported from
  `components/shared` (`api/branches/search` already limits options to the
  user's accessible branches) — add them to every DataTable `filters` array.
  Module `FilterDropdown variant="section"` pages send filter keys as API
  params, so their `index()` endpoints honor `branch_id` explicitly.
- **Tests:** `tests/Feature/BranchScopingTest.php` covers the access matrix.

## CSRF (axios) — never pin the token

- Do NOT set `axios.defaults.headers.common['X-CSRF-TOKEN']` from the
  `<meta>` tag. Laravel's `VerifyCsrfToken` reads `_token` → `X-CSRF-TOKEN`
  → and only then `X-XSRF-TOKEN`, so a pinned meta value beats the
  always-fresh `XSRF-TOKEN` cookie and goes stale on session expiry,
  server-side kills (force logout, `SessionKiller`, deactivation) or a
  login/logout in another tab → intermittent **419 on login**.
- Axios sends `X-XSRF-TOKEN` from the cookie automatically on same-origin
  requests (the Capacitor shell loads the remote URL, so it is same-origin).
- `resources/js/lib/csrfRecovery.js` → `installCsrfRecovery(axios)`
  (installed in `bootstrap.js` and the CRM `portal.jsx`): on a 419 it calls
  `GET /csrf-token` (guest-reachable, `throttle:30,1,csrf.`, outside
  `api/*`) once and retries the request. `window.refreshCsrfToken` now only
  syncs the meta tag for non-axios callers.
- Any endpoint that calls `session()->invalidate()`/`regenerateToken()`
  and returns must include `'csrf_token' => csrf_token()` in its JSON
  (login success/denials and logout already do).
- Feature tests skip CSRF verification (`runningUnitTests`) — verify CSRF
  changes end-to-end with curl against `https://localhost/pay` (local
  Apache redirects http→https; use `-k`).

## XSS / rich text — escaping is output-side, enforced by a guard test

- React escapes everything by default; plain text fields are stored
  verbatim (do NOT strip `<>` on input). The only raw-HTML sink is
  `dangerouslySetInnerHTML`, and every call site MUST route through
  `sanitizeHtml()` (`resources/js/components/shared/sanitizeHtml.js` —
  DOMPurify allowlist) or `DOMPurify.sanitize()` directly.
- `tests/Feature/HtmlSinkGuardTest.php` makes that structural: it scans
  `resources/js/**` and fails any file using `dangerouslySetInnerHTML`
  without a sanitizer call, and asserts the weekly-plan controllers still
  pipe rich-text fields through `App\Services\HtmlSanitizer::clean()`
  (HTMLPurifier) on write — server-side belt so a client bypass can't
  store hostile markup.
- `win.document.write` print windows and detached-node `tmp.innerHTML`
  (text extraction via `textContent`) are safe by inspection — content is
  already React-escaped / never DOM-attached.
- CSV exports are formula-injection-safe via `TableExport::csvSafe()`
  (apostrophe-prefixes `= + - @` leading cells); upload endpoints verify
  real MIME, not just extension.
- **CORS is deny-by-default** (`config/cors.php`): the SPA is same-origin
  so `allowed_origins` is empty — no `Access-Control-Allow-Origin` is
  emitted and preflights get nothing. A real cross-origin consumer would
  list exact origins in `CORS_ALLOWED_ORIGINS`; `supports_credentials`
  stays `false` so session cookies can never ride cross-origin.
- **Security headers ship from two layers**: the app
  (`App\Http\Middleware\SecurityHeaders` — HSTS, nosniff, X-Frame-Options,
  `X-XSS-Protection: 0` [the legacy auditor is dead/abusable], Referrer/
  Permissions-Policy, COOP/CORP `same-origin`, X-Permitted-Cross-Domain-Policies,
  CSP report-only→`CSP_ENFORCE=true`) and the root `.htaccess` — which repeats
  the same set so **static assets Apache serves directly** (build files,
  public uploads — Laravel never sees those requests) are covered too.
  Identical duplicates on dynamic responses are intentional. `X-Powered-By`
  needs BOTH `$response->headers->remove()` and `header_remove()` — the SAPI
  re-adds it after the Symfony bag is built when `expose_php=On`.
  Deploy-level (outside repo): `ServerTokens Prod` trims the `Server:` banner,
  `expose_php = Off` is the belt for the php.ini-able case.
- `SecurityHeadersTest` asserts the whole baseline set — a regression in
  the middleware fails the suite, not a scan report.
- Bare-curl `GET /api/*` without `Accept: application/json` can 500 with
  "Route [login] not defined" — the `auth` redirect fallback has no named
  login route. Cosmetic; browsers always send a JSON Accept via axios and
  get a proper 401.

## Plug-and-play modules

`App\Providers\ModuleServiceProvider` (registered in `bootstrap/providers.php`)
scans `Modules/<Name>/module.json` and registers each module's providers when
its name is truthy in `modules_statuses.json`. Classes autoload via the
`"Modules\\": "Modules/"` PSR-4 mapping in `composer.json` — run
`composer dump-autoload` after adding or removing a module folder.

- **Install:** drop the folder into `Modules/`, set `"<Name>": true` in
  `modules_statuses.json`, run `composer dump-autoload` + `php artisan migrate`
  + `php artisan db:seed --class="Modules\\<Name>\\Database\\Seeders\\<Name>Seeder"`.
- **Remove/disable:** delete the folder or set the status to `false` —
  routes, migrations, bindings and nav items unregister with no core edits.
- **Module JSON endpoints must NOT use the root `api/` prefix** — the global
  `CheckPermission` middleware fail-closes unmapped `api/*` routes. Use a
  module prefix like `accounting/api/*` and enforce permissions with the
  module's own route middleware (e.g. `accounting.permission:code[,code]`).
- **Numeric route throttles share ONE counter per prefix** — `throttle:N,M`
  keys its bucket on `sha1(user_id)` (or `domain|ip` for guests); the route
  URI is not in the signature, so unprefixed numeric throttles eat from the
  same bucket. Always pass a unique third arg as the bucket namespace:
  `throttle:10,60,reveal-credentials.`. `ApiRateLimit` covers core `api/*`
  AND module-prefixed endpoints (120/min reads, 60/min writes per user,
  authed only) but skips any route declaring its own `throttle:*` — an
  unprefixed module endpoint is NOT unthrottled, it rides the blanket.
  The blanket can't key **guests or non-`Auth` sessions**, so any public
  or portal route must declare its own limiter: `api/logout` (20/min),
  `crm/unsubscribe/{token}` (GET 30 / POST 10), `superadmin/api/register`
  + `register/options` + `packages/public`, and the CRM portal group
  (`crm-portal` 60/min + `crm-portal-pdf` 10/min, keyed on
  `crm_contact_id`). Only `/`, `/crm/portal` (static views) and `/up`
  stay unthrottled on purpose.
- **Web-group middleware must be registered on the HTTP Kernel**, not the
  Router — `Kernel::syncMiddlewareToRouter()` overwrites router-level
  group pushes every request. Use
  `$this->callAfterResolving(HttpKernel::class, fn ($k) => $k->appendMiddlewareToGroup('web', X::class))`
  in the module provider. If the middleware must precede `auth`, also call
  `addToMiddlewarePriorityBefore(AuthenticatesRequests::class, X::class)` —
  the priority list keys auth by the CONTRACT, not the concrete class.
- **Core ↔ module bridge:** core must never import module classes. Core posts
  journals through `App\Support\AccountingPoster` (`app(AccountingPoster::class)
  ->postX(...)`) which forwards to the `accounting.poster` container binding
  and no-ops when the module is absent. `AccountingPoster::available()`,
  `::paymentAccountRule()` and `::accountRule()` guard validation and eager
  loads. `belongsTo(\Modules\Accounting\Models\Account::class)` relations in
  core models are inert class strings — safe as long as nothing invokes them
  unguarded.
- **Frontend:** module pages register via `Modules/<Name>/Resources/assets/js/
  module.js` (`pages: { navKey: () => import(...) }`), picked up by
  `resources/js/moduleRegistry.js` through `import.meta.glob` — deleting the
  folder never breaks the build. Module code imports shared UI via the
  `@app`/`@shared` Vite aliases. Nav items tagged `module: '<Name>'` hide when
  `GET api/modules/enabled` doesn't list the module
  (`useEnabledModules()` in `resources/js/navigation/enabledModules.js`).
- **Module tests** run via explicit path (`php artisan test Modules/Accounting/Tests`)
  — never add a `Modules/` dir to `phpunit.xml` testsuites.
- **Module seeding convention:** `DatabaseSeeder` and `CompanyController`
  iterate `Modules::enabled()` and call
  `Modules\<Name>\Database\Seeders\<Name>Seeder` (plus its static
  `seedForCompany($companyId)` when present) — no per-module core edits.
- Existing module: `Modules/Crm` — leads/customers pipeline, follow-ups
  (incl. recurring + overdue-invoice auto-generation), proposals with
  merge-tag templates + PDF/email, queued email/SMS campaigns, client
  portal (`/crm/portal`, session auth via `crm_contact_logins`) and
  reports. Routes live under `crm/api/*` with `crm.permission:` middleware;
  schedules (`crm:dispatch-campaigns`, `crm:generate-overdue-followups`)
  are registered by the module provider so they vanish with the folder.
  `crm_*` tables are never dropped on removal.
  Proposal emails dispatch `Modules\Crm\Jobs\SendProposalEmail`.
  Branch/file boundaries: `Modules\Crm\Support\BranchGuard::check()`
  must run on every endpoint accepting `branch_id` (contact/
  follow-up/proposal creates + updates) — company-scoped `exists`
  rules alone let restricted users write foreign branches; explicit
  `null` means company-level and 403s restricted users. FK ids
  (`contact_id`, `sale_id`, `proforma_id`, `customer_id`) need a
  scoped-model `whereKey` check too — `exists` verifies company only.
  Raw `DB::table` report queries apply `BranchScope::constrain($join,
  '<alias>.branch_id', $request, includeSharedRows: true)` inside the
  join. Proposal attachments live on the PRIVATE disk under
  `crm/proposal-attachments/` (`Modules\Crm\Support\ProposalAttachment`
  is the single normalize/validate/disk-resolution point); upload is
  mimes-whitelisted, `attachments.*` must match its regex, downloads
  go through `crm/api/proposal-attachments/download` which requires a
  company-owned proposal/template reference, and `SendProposalEmail`
  only attaches normalized paths (private first, legacy public
  fallback).
  `QUEUE_CONNECTION=sync` (default dev setup) sends inline; in
  production set `database` — `routes/console.php` schedules
  `queue:work --stop-when-empty` every minute, so the Windows
  scheduled task `LaravelScheduler-Pay` (runs `php artisan
  schedule:run` every minute) drains it without a persistent worker.
  The same task also drives `crm:dispatch-campaigns`,
  `crm:generate-overdue-followups`, and `customers:send-statements`
  (1st of each month at 08:00 — emails a PDF account statement to
  every active customer with an email who had ledger activity in the
  previous month; `--month=YYYY-MM` for backfills, `--dry-run` to
  preview). Ledger data comes from `App\Services\POSbot\
  CustomerLedgerService` — shared with the CRM portal. The task launches
  `scheduler-run.vbs` via `wscript.exe` so PHP runs hidden (no
  console window flash); output is appended to
  `storage/logs/scheduler.log`. Recreate it with:
  `schtasks /create /tn "LaravelScheduler-Pay" /xml C:\xampp\htdocs\pay\scheduler-task.xml /f`

  IMPORTANT: do NOT recreate with `schtasks /create /sc minute /mo 1` —
  that defaults `DisallowStartIfOnBatteries`/`StopIfGoingOnBatteries` to
  true, so on a laptop the scheduler silently stops the moment the
  machine goes on battery (task shows "Ready", next-run advances,
  nothing fires). `scheduler-task.xml` disables both battery gates,
  sets `StartWhenAvailable` (catches up missed ticks after sleep), and
  caps execution at 10 minutes so a hung run can't block future ticks.
  (the proposal is still marked `sent` with an audit + "Proposal
  sent" follow-up entry at dispatch time).

## MySQL crash recovery (XAMPP)

If MySQL "shutdown unexpectedly" and won't restart, check
`C:\xampp\mysql\data\mysql_error.log`. Typical laptop sleep/power-loss
damage and fixes (server stopped):

- `Aria recovery failed ... delete all aria_log.######## files` → move
  `aria_log.*` + `aria_log_control` aside (keep them, rename
  `.corrupt-<date>`), then start `mysqld --console`. Aria rebuilds the
  logs and zerofills corrupt `mysql.*` system tables.
- Zerofilled `mysql.*` tables wipe DB users → restart with
  `--skip-grant-tables`, `REPAIR TABLE` any `mysql.*` tables reporting
  "wrong checksum", then `FLUSH PRIVILEGES` and recreate
  `root@localhost/127.0.0.1/::1` (empty password, `GRANT ALL ... WITH
  GRANT OPTION`) and `pma@localhost` (`USAGE`).
- `InnoDB: Unable to read page` (crashes on SHOW CREATE TABLE) →
  restart with `--innodb-force-recovery=1` (reads return errors instead
  of crashing), `mysqlcheck --databases pay` to find corrupt tables,
  `DROP TABLE` the bad one, recreate from the latest
  `storage/app/backups/*.sql.gz`, then restart normally.
- NOTE: every-minute `backup:auto` runs mysqldump which hits
  `SHOW CREATE TABLE` on every table — a corrupt table means a
  crash loop. Disable `LaravelScheduler-Pay` during repair.
- `backup:auto` scheduled but never runs / `schedule:list` shows
  "Has Mutex" → a crashed run left a stale `withoutOverlapping` lock in
  `pay.cache_locks` (NOT cleared by `cache:clear`). Fix:
  `DELETE FROM pay.cache_locks WHERE \`key\` LIKE '%schedule%';`
- Existing module: `Modules/Accounting` — chart of accounts, journals,
  payment accounts, transfers, reports, and the posting engine behind all
  POS/purchase/expense/payroll ledgers. Its `acc_*` tables are never dropped
  on removal, so reinstalling resumes with data intact; run
  `php artisan accounting:backfill` after reinstall to post any documents
  created while it was absent.

  Posting-failure posture (flagging, not blocking): `PostingService::safely`
  catches every posting exception, writes a durable flag to
  `acc_posting_failures` + a `posting_failed` audit_log entry (both inside
  the caller's transaction), and returns null so the operation still
  commits. The integrity screen (`accounting/api/accounting/integrity/
  unposted`) attaches each flag's `posting_error` to its issue row; a
  successful repost self-clears the flag. Set `ACCOUNTING_REQUIRED=true`
  (module config `accounting.required`) to invert: failures then throw a
  422 and roll the whole operation back. Source deletion goes through
  `voidSource` which posts mirror reversals — the original journal stays
  `voided` and linked via `reversed_by_journal_id`; journal rows are never
  deleted on cancel/delete. `accounting:repair` still cleans true orphans
  (posted journals whose source vanished while the module was off) but
  skips the voided/reversal trail unless `--include-voided` is passed.

- Existing module: `Modules/Repair` — device repair workshop. Job sheets
  (`rep_job_sheets`, encrypted `device_password`, status history via
  `rep_job_status_logs`), brands/models/checklists/statuses/settings, and
  parts allocation (`rep_job_parts`, `estimated|allocated|used` — no stock
  movement at intake). Billing converts a job sheet into a normal core
  `Sale` via `RepairInvoiceService::createFromJob` (linked one-way by the
  unique `rep_job_sheets.sale_id`; the sales table has no repair columns).
  Labor/diagnostic lines post to `service` products (`track_stock=false`);
  parts deduct via the atomic `subtractQuantityIfAvailable` guards. Status
  notifications are module-owned templates (`rep_settings.notify_*`)
  delivered through the `notifications.dispatcher` container binding —
  fire-and-forget, no-ops when Notifications is absent. Routes live under
  `repair/api/*` with `repair.permission:` middleware; `rep_*` tables are
  never dropped on removal, so historical repair invoices remain ordinary
  sales and reinstalling resumes data intact.

- Existing module: `Modules/Crm` — leads/pipeline, follow-ups, proposals
  (merge tags + private-disk attachments + queued `SendProposalEmail`),
  email/SMS campaigns (scheduler-dispatched `crm:dispatch-campaigns`,
  `marketable()`-only audiences, prefetch-safe `/crm/unsubscribe/{token}`),
  a session-guarded client portal (`crm_contact_logins` + `crm.portal`
  middleware — contacts, not users; `password_changed_at` invalidates
  sessions), and nightly `crm:anonymize-contacts` PII retention. Routes
  live under `crm/api/*` with `crm.permission:` middleware — it consults
  the `superadmin.gating` binding (package exclusion 403s server-side,
  before `isAdmin`), same convention as `repair.permission:`. Creates are
  idempotent (`client_request_id` + `Idempotent::run` on contacts,
  follow-ups, proposals, campaigns — recurrence materialization unsets
  the key on children). `crm.export`/`crm.portal.manage`/
  `crm.contacts.delete` are exact-match (F6); the frontend mirrors
  permission semantics via `Modules/Crm/.../permissions.js`
  (`canImplied`/`canExact`). Docs: `docs/crm/` (per-page PDFs +
  `crm-user-guide.pdf`).

- Existing module: `Modules/Notifications` — "Notification Center"
  messaging engine. Core reaches it only through the
  `notifications.dispatcher` container binding via
  `App\Support\NotificationDispatcher` — unbound ⇒ all calls no-op, so
  sales/payments/security alerts survive module removal. Per-company
  `ntf_templates` (one row per trigger; `auto_send_*` flags arm dispatch)
  + `ntf_settings` (gateway configs are `EncryptedJson` casts — masked on
  reads, masked echoes restore stored secrets, SSRF-guarded URLs) +
  `ntf_logs` (delivery ledger; branch-restricted viewers see own branches
  only) + `ntf_push_tokens` (user-scoped FCM devices). `notifications.*`
  routes gate on `notification.permission:` middleware (the global
  CheckPermission ROUTE_MAP never sees non-`api/*` paths).
  `notifications.override` is exact-match — manual sends without it must
  byte-match the template preview. `security_alert`/`completed_sale_edited`
  payloads flag `data.security` — the core bell refuses to delete them.
  Scheduled: hourly low-stock (per-company schedule + same-day dedupe) +
  daily summary (company-timezone report with chart PNG) + monthly
  statements + monthly log-body purge (`NTF_LOG_BODY_RETENTION_DAYS`, 365).
  Docs: `docs/notifications/` (+ `notifications-user-guide.pdf`).

  Uninstalling Module.
  composer dump-autoload
  php artisan route:clear
  php artisan config:clear
  php artisan cache:clear
  php artisan view:clear
  npm run build

  Installing Module.
  Reinstall later
  Paste the folder back → set "Accounting": true → composer dump-autoload → php artisan migrate → php artisan accounting:backfill (posts any documents created while absent) → npm run build. Everything resumes with data intact.

- Existing module: `Modules/Backup` — scheduled `mysqldump` snapshots
  (gzipped `.sql.gz`) stored privately in `storage/app/backups/`, plus
  interval/retention settings and a binlog status badge. Routes under
  `backup/api/*` gated by `backup.permission:` middleware
  (`backup.view` / `backup.manage`, seeded to the admin role).

  Commands: `php artisan backup:run` (immediate snapshot) and
  `php artisan backup:auto` (every-minute schedule tick — only dumps when
  the configured interval has elapsed). The schedule is registered by
  `BackupServiceProvider` via `callAfterResolving(Schedule::class)` so it
  disappears with the folder; it rides the existing
  `LaravelScheduler-Pay` task — no separate scheduler needed.

  Settings live in `backup_settings` (key/value: `enabled`,
  `interval_minutes` 5–1440, `retention_days` 1–365, optional
  `mysqldump_path` — auto-detects `C:\xampp\mysql\bin\mysqldump.exe`
  then PATH). Run metadata in `backup_runs`. Both tables survive module
  removal; retention pruning deletes files AND their run rows.
  Snapshots are sensitive — never copy `storage/app/backups` into
  `public/` (the dir ships a `.gitignore` excluding `*.sql*`).

  Snapshots are the only recovery point — binary logging is currently
  OFF. To enable point-in-time recovery optionally, add to
  `C:\xampp\mysql\bin\my.ini` `[mysqld]`: `log-bin=mysql-bin`,
  `binlog_format=ROW`, `expire_logs_days=7`, restart MySQL via XAMPP
  Control Panel, and verify `SHOW VARIABLES LIKE 'log_bin'`. Restore a
  `.sql.gz` snapshot with `gunzip < file.sql.gz | mysql -u root pay`;
  with binlog on, replay `C:\xampp\mysql\data\mysql-bin.*` via
  `mysqlbinlog --stop-datetime="..."` up to the target time. No
  restore-from-UI in v1 — restores stay CLI-only by design.

  Removal: delete `Modules/Backup` → `composer dump-autoload` → clear
  route/config/cache/view caches → `npm run build`. Routes, schedule,
  middleware alias and the Backups nav item all unregister; snapshot
  files in `storage/app/backups/` and the `backup_*` tables are kept.
  Reinstall: restore the folder → `"Backup": true` → dump-autoload →
  migrate → seed `BackupSeeder` → `npm run build`.

- Existing module: `Modules/Assets` — asset register, allocations,
  revocations and maintenance tracking (UltimatePOS-style workflow).
  Routes under `asset/api/*` gated by `asset.permission:` middleware
  (`asset.view`, `asset.create`, `asset.edit`, `asset.delete`,
  `asset.allocate`, `asset.maintenance`, `asset.manage` — seeded to
  admin). Tables `ast_categories`, `ast_assets`, `ast_allocations`,
  `ast_maintenances`, `ast_settings` survive module removal.

  Lifecycle (all in `Services/AssetService`, DB transactions):
  `unallocated → allocated → revoked → unallocated` and
  `unallocated → maintenance → completed → unallocated`. Partial
  quantity allocation keeps the asset `unallocated` until fully
  consumed. Codes auto-generate per company from `ast_settings`
  prefixes (AST/ALLC/RVK/MNT).

  Notifications: `AssetSentForMaintenanceNotification` (to configured
  recipients) and `AssetAssignedForMaintenanceNotification` (to the
  technician) — database + mail channels, honoring the company's
  `email_gateway_config` from/reply-to overrides. Optional coupling:
  when `create_expense_on_completion` is enabled, completing a
  maintenance with a cost creates a `DRAFT` core `Expense` under the
  configured (or seeded "Repair & Maintenance") category — module →
  core direction only, failure logged and never blocks completion.

  Frontend is a single tabbed page (`assets` nav key): All Assets /
  Allocated / Revoked / Maintenance / Categories / Settings. Images
  and maintenance attachments go to private `storage/app` — never
  `public/`.

- Existing module: `Modules/Labels` — barcode label printing
  (UltimatePOS-style). Routes under `labels/api/*` gated by
  `label.permission:` middleware (`label.view` / `label.manage`, seeded
  to admin). `label_settings` holds company-scoped paper presets
  (inches): sheet vs `is_continuous` thermal roll, sticker/paper dims,
  margins, row/col gaps, `stickers_in_one_row`, `barcode_type`
  (CODE128/EAN13/UPCA/CODE39), `is_default` (exclusive per company via
  `LabelSetting::setAsDefault()`). The table survives module removal.

  Frontend is a tabbed page at nav key `pos.labels` ("Print Labels" in
  the POS nav group): the workbench queues products (search by
  name/SKU/barcode, per-row label count + packing/expiry dates),
  information-to-show toggles, preset + symbology pickers, iframe
  preview (`srcDoc`) and a standalone print document built client-side
  (`lib/printDocument.js` → `window.open` + `document.write` +
  `@page` sizing; `lib/barcodes.js` wraps `jsbarcode` → SVG with a
  CODE128 fallback for invalid input). The symbology picker defaults
  to "Auto" — each sticker uses `products.barcode_type`, then the
  preset's `barcode_type`; picking a specific type batch-overrides.

  `products.barcode_type` is a CORE column (CODE128 default, validated
  in `ProductController` store/update) — product create/edit pages show
  a symbology select beside the barcode field. While Labels is enabled
  they fetch `labels/api/meta` for `barcode_types` +
  `default_barcode_type` (applied as the new-product default); when the
  module is absent they fall back to a static list — the field keeps
  working either way. Variant products inherit the form's
  `barcode_type` via the `...form` payload spread.

  Core integration points (all gated on `enabledModules.includes(
  'Labels')`, so they hide on removal): a "Print Labels" row action on
  All Products and buttons on the purchase-order/GRN view pages — they
  stash `sessionStorage['labels:queue']` (`{product_ids:[]}` /
  `{purchase_id}` / `{grn_id}`) and call `navigateTo('pos.labels')`
  (`resources/js/navigation/navigate.js` — pushState + popstate
  dispatch, picked up by Dashboard's popstate listener). The module
  page consumes and clears the queue on mount.

  POS scanning (core `PosTerminalPage`, works with or without the
  module): Enter on the search box runs an immediate exact barcode/SKU
  match (bypasses the 300ms debounce — USB wedge scanners send Enter),
  and a `ScanBarcode` button opens a camera scanner modal using
  `html5-qrcode` (already a dependency).

  Removal: delete `Modules/Labels` → `composer dump-autoload` → clear
  route/config caches → `npm run build`. The nav item, render guard,
  row actions and `labels/api/*` routes all disappear; the
  `label_settings` table is kept. Reinstall: restore folder →
  `"Labels": true` → dump-autoload → migrate → seed `LabelsSeeder` →
  `npm run build`.

- Existing module: `Modules/Notifications` — Notification Center: per-company
  templates (`ntf_templates`), delivery logs (`ntf_logs`) and gateway
  settings (`ntf_settings`) for email / SMS / WhatsApp / in-app alerts.
  Core fires triggers through `App\Support\NotificationDispatcher`
  (`app(NotificationDispatcher::class)->trigger('new_sale', $sale)`) which
  forwards to the `notifications.dispatcher` binding and no-ops when the
  module is absent. Wired triggers: `new_sale` (SaleController),
  `sale_payment_received` (SalePaymentController), `purchase_payment_paid`
  (PurchasePaymentController), `purchase_order` (PurchaseOrderController),
  `sale_return` (SalesReturnController), `proforma_sent`
  (ProformaController), `quotation_sent` (QuotationController); internal
  `low_stock_alert` / `daily_sales_summary` run via the module's scheduled
  commands (`notifications:low-stock`, `notifications:daily-summary` —
  hourly; per-company `low_stock_schedule`/`daily_summary_time` gate them).
  Routes live under `notifications/api/*` with `notification.permission:`
  middleware — it calls `superadmin.gating` `filterEnabled` first (a
  package-excluded tenant 403s even with stale grants or admin), then
  checks `notifications.center` view — deliberately NOT core's
  `notifications.view` which belongs to the bell page — plus
  `notifications.manage`, `notifications.send`, `notifications.logs`, and
  exact-match `notifications.override` (manual-send edits; `manage` does
  NOT imply it). Frontend uses the module `permissions.js`
  (`canImplied`/`canExact`) — same semantics as `User::hasPermission`.
  `SendNotificationJob` has `afterCommit` so in-transaction triggers never
  send phantoms on rollback. In-app delivery writes rows into the shared
  `notifications` table (bell picks them up; security-flagged rows are
  undeletable there). `SecurityAlertMap` maps security audit events to
  `security_alert`, deduped 60min/company/trigger so a delivery failure
  can't loop. The nav item "Notification Center" uses key
  `notifications.center` (bare `notifications` is the core bell page).
  Sales → row action "Send Notification" opens the shared
  `SendNotificationModal` (`preview` + `send` endpoints, `canOverride`
  prop locks recipient/subject/body) — hidden unless the module is enabled
  and the user has `notifications.send`.
  Removal: delete `Modules/Notifications` → `composer dump-autoload` →
  clear route/config caches → `npm run build`; `ntf_*` tables are kept.
  Reinstall: restore folder → `"Notifications": true` → dump-autoload →
  `php artisan migrate` → seed `NotificationsSeeder` → `npm run build`.

- Existing module: `Modules/Accounting` — double-entry GL: chart of
  accounts (`acc_accounts`), account mappings (`acc_account_mappings`),
  journals/lines (`acc_journals`/`acc_journal_lines`), periods
  (`acc_periods`), posting failures (`acc_posting_failures`),
  reconciliation + sub-types. Core code NEVER imports `PostingService`
  directly — it calls `app(AccountingPoster::class)->postX()` which
  forwards to the `accounting.poster` binding and no-ops when the module
  is absent (same bridge shape as `NotificationDispatcher`). Posting is
  source-idempotent via `source_type`+`source_id`; posted journals are
  immutable — corrections go through reverse/repost/void cascades
  (`voidSource`). `LedgerService::post` is the single choke point:
  balanced to 4dp, open period required, unmapped keys fall back to
  Suspense (5999). `PostingService::safely` records failures to
  `acc_posting_failures` and lets the operation commit;
  `ACCOUNTING_REQUIRED=true` flips to 422+rollback. Denormalized
  `acc_accounts.current_balance` is maintained per normal side; posted
  lines are truth (`accounting:verify`/`accounting:repair`). Integrity:
  `accounting:backfill` fills gaps; the `integrity/unposted` endpoint +
  monitor list unposted sources, suspense journals and drift; repost is
  company/branch-scoped. Payments carry `payment_account_id` (validated
  via `AccountingPoster::paymentAccountRule` — real rule only when the
  module is bound); registers link cash drawers to accounts. Payroll:
  approve advance needs an ACTIVE payroll period covering the requested
  month (422 otherwise); payslip accrual credits 2300 payable with net +
  advance recovery only — other deduction types credit 2350 Payroll
  Deductions Payable (`payroll.deductions_payable`, migration
  2026_12_15_000000 backfills it); payment then clears 2300 exactly.
  `tender.cash_unlinked` is deliberately UNSEEDED — CASH_UNLINKED tenders
  park in Suspense for the unlinked-payments queue; the key is in
  MAPPING_KEYS for tenants that want a dedicated account.
  Manual journals are maker-checker (draft → approve); exact-match SoD
  codes: `journals.approve`, `journals.void`, `accounting.mappings`,
  `accounting.manage` (manage does NOT imply mappings). Routes under
  `accounting/api/*` with `accounting.permission:` middleware — it runs
  `superadmin.gating` `filterEnabled` first (package-excluded tenant
  403s even with stale grants or admin), then any-of + admin bypass.
  Frontend uses module `permissions.js` (`canImplied`/`canExact`,
  mirroring `User::hasPermission`) — same convention as CRM/Repair/
  Notifications. Reports (TB/P&L/BS/GL/ageing/cash-flow/recon) read
  posted journals only and honor BranchScope; ageing buckets AR from
  unpaid COMPLETED sales / AP from received POs in PHP for DB
  portability. Seeding per company via `AccountingSeeder` (chart,
  system accounts, payment accounts 1010-1060, mappings, periods).
  Removal: delete `Modules/Accounting` → dump-autoload → caches →
  `npm run build`; `acc_*` tables + `payment_account_id` columns are
  kept and posting calls no-op. Reinstall: restore →
  `"Accounting": true` → dump-autoload → migrate →
  `AccountingSeeder::seedForCompany` → `accounting:backfill` → build.
  Docs: `docs/accounting/` (posting-map.md is the per-source
  debit/credit reference; findings-tracker.md is canonical).

## System Monitor module

- `Modules/SystemMonitor` — ops dashboard (nav key `system.monitor`,
  sidebar item module-tagged `'SystemMonitor'`). Owns `sm_user_presence`,
  `sm_system_metrics`, `sm_system_alerts`, `sm_known_devices`,
  `sm_blocked_ips`; reads `sessions`, `audit_logs`,
  `pos_registers`, `sales`, `jobs` read-only.
- Permissions: `system_monitor.view` (reads) / `system_monitor.manage`
  (force logout, alert ack/resolve, IP ban/unban — implies view). Routes
  under `system-monitor/api/*` with `system_monitor.permission:` — the global
  `CheckPermission` map only inspects `api/*` so the module gates itself.
  `POST …/pulse` is deliberately permission-free (throttled 20/min,
  `pulse.` bucket): the SPA heartbeats every authenticated user's
  `activeKey` every minute and on navigation — monitored users can't
  require a monitor grant.
- Liveness = `sessions.last_activity` inside `active_window_seconds`
  (5 min; `systemmonitor.*` config). Presence rows add page/company/branch/
  first_seen — the heartbeat upserts on `session_id`.
- Scoping: `ScopeCompanies` — superadmin all (+`?company_id=`), others the
  session company; `scopeBranchIds`/`applyBranchScope` intersect
  branch-restricted viewers (sessions without presence can't be
  branch-attributed → hidden from restricted viewers, fail closed).
- `TrackRequestMetrics` (response sampling) + `BlockBannedIp` (banned-IP
  403) are appended/prepended to the `web` group via
  `callAfterResolving(HttpKernel)` — router-level pushes are overwritten
  by `syncMiddlewareToRouter`, and `BlockBannedIp` needs a
  middlewarePriority slot before `AuthenticatesRequests` or auth's
  redirect/401 wins. `system-monitor:collect` runs everyMinute
  (provider-scheduled): server row + per-company rows →
  `sm_system_metrics`, evaluates alert rules (`cpu_high`, `disk_full`,
  `queue_backlog`, `failed_logins`, `register_idle`, `register_unclosed`,
  `ip_blocked`) → `sm_system_alerts` + `security_alert` notification
  trigger, auto-bans burst IPs, then prunes aged rows.
- `DetectNewDevice` listens on `Auth\Events\Login` — first login
  baselines silently into `sm_known_devices` (signature =
  normalized browser|OS hash, not raw UA), later unknown devices raise
  `new_device`; unknown **networks** (`sm_known_networks`, IPv4 /16 ·
  IPv6 /48 via `Support\NetworkKey`, every network kept — not just the
  last IP) raise `new_ip`. Phones (Android/iOS) skip network alerts unless
  `device_trust.mobile_ip_alerts`. Both notify via the `SecurityAlertMap`
  audit bridge.
- Mobile-safe IP blocking: `auto` bans are **guest-only** (signed-in users
  on a carrier-NAT IP keep working — `BlockBannedIp` runs after
  `StartSession`); `manual` bans are full. IPs that ≥3 different users
  signed in from in 24 h are "shared" — never auto-banned, a
  `shared_ip_burst` alert is raised instead. Allowlist takes CIDR ranges.
  Defaults: 20 fails / 10 min → 30-min ban.
- One OPEN alert row per (rule, company): re-breach refreshes, cleared
  breach auto-resolves. Host probes (load/memory) return null on Windows —
  UI shows `n/a`, never 500s.
- Removal: delete the folder → routes/schedule/middleware/page unregister;
  drop `sm_*` tables manually if desired. Docs: `docs/system-monitor/`.
- Tests: `php artisan test Modules/SystemMonitor` (15 feature tests).

## Release procedure & version tracking

Every APK release MUST bump the version and record what changed:

- `android/app/build.gradle` — increment `versionCode` (integer, required
  for in-place updates) and set `versionName` (user-facing, semver style).
- `package.json` `version` — keep in sync with `versionName`.
- `CHANGELOG.md` — add an entry: version, versionCode, and
  `Added / Changed / Fixed / Removed` sections (Keep a Changelog format).
- Optionally `git tag v<versionName>` after committing.

Checklist for an APK release:

1. Bump `versionCode` + `versionName` in `android/app/build.gradle` and
   `version` in `package.json`.
2. Write the `CHANGELOG.md` entry.
3. `npm run cap:build` (build → placeholder → `cap sync`).
4. `cd android && gradlew assembleRelease` with `JAVA_HOME` set to the
   jbr-21 JDK (`C:\Users\USER\.jdks\jbr-21.0.11`).
5. Copy `app-release.apk` to `public/downloads/sehacore.apk` and mirror
   `public/build` into `pay-deploy/public/build` (replace, not overlay —
   hashed assets go stale otherwise).
6. Commit + `git tag v<versionName>`.

The running app reports its own version: `getAppVersion()` in
`resources/js/native/appVersion.js` returns `versionName` on device
(@capacitor/app `getInfo()`) and the `package.json` version in browsers.
It powers the sidebar footer and the login page version badge.

## Icon sizing (lucide-react → FontAwesome shim)

`lucide-react` is aliased to `resources/js/lib/lucideFaShim.jsx`. Icons are
sized by INLINE width/height (FA's stylesheet would otherwise outrank
Tailwind classes). Resolution order in `faIcon`:

1. Explicit `size` prop (px).
2. `w-N` / `h-N` / `size-N` classes in `className` — `classSizePx()` maps
   Tailwind spacing to px and resolves responsive `sm:`–`2xl:` prefixes
   against the current viewport. A sizing class it can't parse (`w-full`,
   `h-auto`) defers to CSS rather than forcing a default.
3. 24px fallback for bare `<Icon />` (no className sizing).

Before this, `size` defaulted to 24 inline and every `w-3.5`/`w-4` class was
ignored — icons rendered 24px everywhere (visible as oversized icons in
form fields and filter dropdowns). When adding an icon, always give it a
`w-N h-N` class — don't rely on the 24px default.
