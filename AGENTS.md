# Project Notes

## Git workflow

The owner commits and pushes manually — agents make code changes and run
builds/tests, but MUST NOT `git commit`, `git push`, or `git tag`. Leave
release steps 6 (commit/tag) and any VCS actions to the owner.

## Caching

Four layers, different lifetimes:

- **Framework caches** (deploy-time, `bootstrap/cache/`): `config:cache`,
  `route:cache` (Laravel 11+ serializes closure routes — `routes/web.php`
  closures are fine, BUT the route file never executes under cache, so a
  closure can never call a function declared in web.php — global helpers
  like `pay_finalize_login`/`pay_audit_auth_event` live in
  `app/helpers.php`, required from `bootstrap/app.php`), `view:cache`,
  `event:cache`. Post-deploy sequence is
  in `DEPLOYMENT.md` §7 with the APP_KEY guard. Deliberately NOT run on the
  dev box — cached config hides `.env` edits and cached routes hide new
  endpoints during development. `optimize:clear` resets.
- **Application cache** — `CACHE_STORE=database` (`cache` table):
  - `lookup:*` picker searches — 60s, keyed company+branch+user+params
  - `modules:enabled:{companyId|none}` + `modules:manifests` — 5 min
    (module toggles are deploy events; self-heals, `cache:clear` forces)
  - `company:current:{id}` — 10 min, forgotten on `Company::saved`
    (booted hook in `Company` model); caches the **redacted** array so
    gateway secrets never enter the cache store
  - `user:perm:{userId}:{role}` — 60s; role in key auto-invalidates
    grants, TTL covers permission-set edits
- **Rule: never cache display/transactional endpoints** (lists, reports,
  dashboards, `api/pos/dashboard/*`) — page live-refresh exists to show
  fresh data; a server-side cache would silently fight it. Cache only
  near-static lookups whose staleness is invisible to users.
- **Browser** — `public/.htaccess` sends `Cache-Control: immutable,
  max-age=1y` for `/build/assets/*` (Vite content-hashed → safe). Shell
  HTML and `manifest.json` are never pinned.
- **OPcache** — php.ini level, commented out locally; enable on the
  production host via `zend_extension=opcache` + `opcache.validate_
  timestamps=0` (rely on deploy clears).

## Session-expiry & transient load failures

"Failed to load initial data" was never one bug — the toast is what any
mount-time `Promise.all` shows when ANY request fails. Root causes and
the handling now in place:

- **Dead session → 401s** (SESSION_LIFETIME=120 idle) — the dominant
  "sometimes". `installSessionRecovery` (lib/csrfRecovery.js) is a global
  axios response interceptor. It VERIFIES before ejecting: a 401 triggers a
  shared `api/user` probe and only a probe-401 dispatches
  `app:session-expired` → `app.jsx` drops to the login screen (resets the
  URL too). A lone transient 401 keeps the session and just rejects the
  request. The handler no-ops logged-out, so `api/login`'s own 401s and
  the mount `api/user` probe are harmless. The "is this the probe itself"
  check is an **exact** `api/user` match — `api/users/search` /
  `api/users/{id}/lookup` are ordinary endpoints (a prefix match used to
  eject on their transient 401s with no second opinion). The transient
  401s themselves were the threaded-SAPI env leak — see *APP_KEY* below.
  No named `login` route exists —
  `bootstrap/app.php` sets `redirectGuestsTo('/')` so non-Ajax hits on
  authed routes redirect to the SPA shell instead of
  `RouteNotFoundException` 500s.
- **Session cookie name is fixed: `sehacore_session`** (config/session.php
  `cookie` default; SESSION_COOKIE env still wins). Stock `APP_NAME=Laravel`
  derives `laravel-session` — shared by EVERY Laravel app on the host, so
  on dev (htdocs has several) the apps clobber each other's cookie →
  mid-session guest 401s → "logs out by itself". The verify-probe above is
  the second line of defence; never revert to the slug-derived default.
- **`.env` mid-write → MissingAppKeyException bursts** — the index.php
  boot guard now injects the parsed `APP_KEY` into `$_SERVER`/`$_ENV`/
  `putenv`, so Dotenv's own `safeLoad()` catching a truncated read an
  instant later still resolves `config('app.key')`. Console/queue/scheduler
  boots bypass index.php entirely — the OS-level APP_KEY env var (below)
  remains the only full coverage.
- **429 rate-limit bursts** (`throttle:api-read` 120/min per user across
  every `api/*` + `<module>/api/*` GET — live-refresh adds ~32 req/min on
  the POS dashboard alone at a 15s interval). Deliberate ceiling
  (BlanketApiThrottleTest pins it) — the fix is honest messaging:
  `lib/loadError.js` `toastLoadError(toast, err, fallback)` stays silent
  on 401 (interceptor handles UX), surfaces the server's own message for
  other 4xx (429 "Too many requests"), keeps the generic fallback for
  5xx/network. Used by the six "Failed to load initial data" create
  pages — reuse it for any new mount-time fetch.

## Batch expiry policy (sell paths)

`App\Support\BatchExpiryPolicy` is the single rule: **expired stock never
reaches the client**. `scopeSellable` filters `product_batches` in
`api/sales/search-products` (sale form AND POS terminal), FEFO skips
expired batches, `assertSellable` 422s explicit expired picks, and
`assertNotOnlyExpiredStock` 422s a sale only coverable by expired units
(write-off via stock adjustment is the escape hatch). "Expired" =
expiry_date < today in the **company timezone** (`today()` resolves it —
client-side `new Date()` checks use the browser clock, fine for warnings,
never authoritative).

Consequence: frontend checks for `expiry < today` on `row.batches` are
dead code — the payload can't contain one. What the client CAN show is
the **short-expiry warning**: `lib/shortExpiry.js#shortExpiryItems(rows)`
flags batches the sale will draw that expire within `SHORT_EXPIRY_DAYS`
(30 — same window as `api/pos/dashboard/expiry-alerts`). Explicit picks
check their batch; "Auto (FEFO)" rows walk the ordered list consuming
until the row qty is covered. Wired on CreateSalePage save-COMPLETED and
POS checkout/save-as-due via the amber Short-Expiry modal (confirm to
proceed — it warns, it doesn't block; blocking stays backend's job).

## Double-fetch on mount (fixed)

Async defaults resolving *after* the first request used to make every page
fetch twice — skeleton flash + a discarded request. Guardrails now:

- `useServerTable` defers its first `load` one macrotask (pending timer is
  cancelled if deps change first), so mount-time filter auto-selects land
  in the same request; and it waits for `api/company/current` when the
  caller didn't pin `defaultPageSize` — `default_pagination` no longer
  supersedes the fallback-size first fetch.
- `FilterDropdown`'s `branch_id → 'all'` emit runs at mount (never async)
  — combined with the deferral above, table + emit = ONE request.
- Pages that seed their own filter state must start with the filter's
  deterministic default (`{ branch_id: 'all' }`) or the mount emit
  re-fires their fetch — done in `PosHomePage`, `CustomerLedgerView`,
  `SupplierLedgerView`, `TaxReportPage`. Same rule for any new
  `ContextFilterStrip`/branch-filtered page.
- Residual, by design: non-branch `autoSelectCurrent` emits need the
  options' `meta.currentId`, so those filters still emit post-load — rare
  and the second fetch is semantically required.

## Offline POS (terminal only)

Scope: **only the POS terminal sells offline** — every other page stays
online-only. Layers, in order of trust:

- **PWA shell** (`vite-plugin-pwa`, `main.jsx` → `lib/serviceWorker.js`):
  precaches the build, `NetworkFirst` on navigations (fresh shell online,
  last-cached offline). API responses are never SW-cached — IndexedDB is
  the data path. Registration is manual, NOT `virtual:pwa-register` — that
  helper resolves `./sw.js` against the PAGE url (`/pay/sw.js` → SPA
  fallback HTML → silent registration failure). `import.meta.url` inside
  the bundle resolves the real `/build/sw.js` at any mount path, with the
  app-root scope — which only works because `public/.htaccess` sends
  `Service-Worker-Allowed: /` on the `build/sw.js` response; a scope
  above the script's directory is rejected without it. Update flow
  replicates `autoUpdate`: SKIP_WAITING on install + reload on activate.
  Sibling guard: `lib/chunkReloadGuard.js` reloads once on
  `vite:preloadError` / lazy-import fetch failures — a page open across
  a `vite build` (emptyOutDir) or deploy otherwise dies on its next
  navigation (sessionStorage cooldown prevents reload loops).
- **Heartbeat** (`lib/offlineConnectivity.js`): `api/ping` every 15s (5s
  while down). `navigator.onLine` is never trusted — a dead API behind
  live Wi-Fi is offline here. Sub-500 responses count as reachable (a 401
  is a dead session, not a dead network).
- **Snapshot** (`GET api/pos/offline-catalog` → Dexie `pos_offline`):
  sellable products in the exact `search-products` shape (branch-pinned
  FEFO batches, expired lots excluded), customers, tax rates, payment
  accounts/defaults, active register. Every row carries a
  `c{company}:b{branch}:u{user}` scope — a tenant/branch/user switch never
  reads another scope's data. Point-in-time copy; the server re-validates
  everything at sync.
- **Adapter** (`lib/posApi.js`): the terminal's axios calls route through
  it — online = pass-through (cacheable GETs mirrored into IDB); offline =
  local reads + outbox writes. Unmapped actions (quotations, proformas,
  branch switch, customer create) reject `OfflineBlocked`. Offline tenders
  are CASH/CASH_UNLINKED only; the page coerces the selection on drop.
- **Outbox** (`lib/offlineOutbox.js`): append-only `PENDING → SYNCED |
  FAILED | VOIDED` queue; `client_request_id` rides `Idempotent` so
  retries can't double-post. Local stock drawdown keeps this device's
  snapshot honest (restored on void). Deleting a local hold voids its
  queued create. `occurred_local_date` carries the cashier's calendar day —
  a UTC substring would post near-midnight sales on the wrong date.
- **Sync** (`POST api/offline/sync`, ≤200 items): FIFO replay through the
  SAME controllers via `Request::create` (the `SaleExchangeService`
  pattern) — every policy (expiry, credit, pricing, branch scope,
  idempotency) applies identically. Provenance arrives as envelope fields
  injected by the controller — the payload can never smuggle
  `offline_ref`/`occurred_at`/`register_id`. `sale_date`/`payment.date`
  come from `occurred_local_date`. Provisional `OFF-{device}-{n}` refs map
  to real `INV-` at sync (returned per-item); they never touch the
  sequence.
- **Server authority** (`SaleController::store`): the `offline_sync`
  Symfony attribute unlocks the deltas — HTTP clients can't forge it:
  `register_id` verified user+company+branch (drawer may be closed by
  replay time — linkage still lands on the right Z-report), backdate
  relaxed ≤ `OFFLINE_BACKDATE_DAYS` (7) from `occurred_at` with an
  `offline_sync` audit row, availability failures become `offline_warnings`
  + `subtractQuantityUnchecked` (signed columns — oversell posts negative
  for review, the sale physically happened). **Expired stock still hard-
  rejects** — availability is negotiable, expiry is not. Per-item
  permission map mirrors ROUTE_MAP (`hold` → pos_holds.manage OR
  pos_terminal.view, register ops → pos_register.manage).
- **Boot fallbacks**: `app.jsx` and `CompanySettingsProvider` cache
  `boot:user`/`boot:company` in IDB — an offline reload boots into the
  cached identity/settings (network-error only, never for real 401s).
  Terminal unlock verifies `api/auth/verify-password` online and stores a
  device+user+password SHA-256 for offline re-unlock.
- **Known limits**: holds created offline are device-local until synced;
  quotations/proformas/customer-create are online-only; offline receipts
  are provisional client-rendered copies (reprint the server copy after
  sync); `has_variants` products sell base-product-only offline.

## Per-company module gating

Two layers — code presence never implies availability:

- **Global toggle** — `modules_statuses.json` maps module name → bool.
  `App\Support\Modules::enabled()` boots only truthy manifests
  (routes/providers/views/bindings). Per-installation, same for all
  companies.
- **Per-company allowlist** — `sa_packages.enabled_modules` (JSON,
  `null` = all). `SubscriptionGate::filterEnabled` intersects the
  global list with the package of the subscription that **governs**
  the company (`SubscriptionService::governingFor` = newest
  `sa_subscriptions` row that is NOT `pending` — a pending checkout
  is an in-flight payment request, never billing state; `currentFor`
  = newest row by id is kept only for display so the billing page can
  show the awaiting-review payment). `Superadmin` is always appended.
  Companies with NO non-pending subscription get everything —
  restriction requires an assigned package.
- **Enforcement is server-side**, not nav-hiding: `api/modules/enabled`
  (5-min cache `modules:enabled:{companyId}`) feeds the SPA's
  `useEnabledModules`, but `RequireAccountingPermission` re-checks
  `filterEnabled` on every `accounting/api/*` request BEFORE the
  permission check — a gated company's admin gets 403 even holding
  `accounting.*` codes. Other modules must repeat this pattern in
  their route middleware.
- **HRM is a virtual core module** — it lives outside `Modules/` (core
  code: `app/Http/Controllers/HRMbot`, `resources/js/modules/hrmbot`),
  so `Modules::CORE_MODULES` registers it for gating: `enabledNames()`
  and `ModuleController::manifests()` merge it in (always "installed"
  globally; packages allowlist it per company). `Modules::enabled()`
  stays plug-in-only — seeders/providers iterate it, don't merge.
  Server-side enforcement is `EnforceModuleAccess` (web group, after
  `EnsureEmailVerified`, before `ApiRateLimit`): `MODULE_PATHS` maps
  every HRM `api/*` prefix — incl. the `api/self/*` HRM subset —
  segment-boundary matched → 403 `module_disabled` when the session
  company's package excludes HRM (resolved via the shared
  `Modules::cachedEnabledNamesFor`, same cache key the assign flow
  busts). Frontend: `adminNavigation` stamps `module: 'HRM'` on every
  `hrmSections` item + portal items (Sidebar/`isModuleItemVisible`
  hides them), `isHrmKey()`/`isPortalHrmKey` render-guard sub-page
  keys (`employee.add`, `portal_weekly_plans.new`, …) to
  `ModuleUnavailable` — non-HRM `reports.audit_trail`,
  `portal_profile`, `portal_sales` stay open.
- **Management UI** (superadmin only): Packages tab edits each
  package's module checklist (all-checked = `null`, auto-grants
  future modules); Businesses tab "Assign package" creates an ACTIVE
  subscription directly — no payment — via
  `POST superadmin/api/businesses/{company}/assign-package`
  (`package_id`, optional `ends_at`; NULL = permanent, never
  write-locks). Assignment busts `modules:enabled:{id}` so the new
  allowlist bites immediately.
- **Expired = full lockout, not read-only** (`EnforceSubscription`,
  `web` group): once `SubscriptionGate::writable` is false and the
  effective status isn't `pending`, EVERY `api/*` call — reads
  included — gets 402 `subscription_expired` until payment. Escape
  hatches: `ALWAYS_ALLOWED` paths (login/logout/`api/user`/switches/
  change-password/`superadmin/api/*`/`api/modules`/`api/company/
  current`/`api/companies/search`) plus non-XHR page loads (the SPA
  must boot to render the lock screen). `pending` keeps the
  read-only shape (writes 402 `subscription_pending`, reads open) —
  but a pending row only *blocks* a company whose governing plan is
  already dead (expired/never-paid); a **live** tenant mid-upgrade
  keeps full access until the payment is decided. Rejecting a
  payment cancels its pending subscription when a prior plan exists
  to resurface (`rejectPayment`) — it stays pending only when it's
  the company's sole row (cancelling that would read as a legacy
  no-subscription install = unrestricted). No-subscription
  companies stay unrestricted (legacy). Frontend: `api/company/current`
  appends a live (uncached) `subscription` block — `SubscriptionGate`
  in `app.jsx` wraps Dashboard + EmployeePortal, shows the lock screen
  (`company.subscription.status === 'expired'`) with the embedded
  `my.subscription` billing page for owners and a contact-the-owner
  message for employees; superadmins are never locked.
- **Canonical plans** — exactly Starter / Standard / Premium are
  seeded. `seedPackages` also prunes any package outside that list
  that has NO subscriptions (in-use extras are kept — never orphan
  a subscription). `SuperadminSeeder::seedDefaultSubscription` then
  gives the **seeded tenant** (SEHACORE LIMITED, resolved rename-safely
  like `seedAccounts`) a permanent ACTIVE Starter subscription —
  ends_at NULL, price_paid 0 — so fresh installs exercise the gated
  path like a real free tenant. It only seeds when the company has NO
  subscription at all: reseeding never clobbers an assigned/upgraded
  plan, and companies registered later still flow through their own
  trial/checkout.
- **No such thing as a permanent trial** — `startTrial` always writes a
  concrete `trial_ends_at` (`now() + max(0, trial_days)`). `trial_days
  = 0` means "no free period": the trial ends at signup, the tenant
  gets only the package's `grace_days` to pay, then locks like any
  expired subscription. `isLive()` fails closed on TRIAL rows with
  NULL `trial_ends_at` (data anomaly, swept to `expired` by
  `expireOverdue`) — NULL-means-permanent applies ONLY to
  `ends_at` on ACTIVE subscriptions (assign-package, seeded Starter).

## Superadmin console security (SA-01…SA-09)

The `superadmin` module is the platform-owner console
(`superadmin/api/*`, `is_superadmin` flag, `superadmin` middleware).
Cross-cutting rules added by the audit remediation:

- **Every console WRITE needs `password.confirm`** — packages,
  businesses (suspend/activate/impersonate/assign-package), payment
  approve/reject, settings, coupons, affiliates, commissions/pay, and
  communicator/send all require a session `auth.password_confirmed_at`
  newer than `AUTH_PASSWORD_TIMEOUT` (env, default **300s** — the old
  Laravel default was 3h). `POST api/auth/verify-password` mints the
  marker (throttle:password-change, failure + success both audited);
  **login never sets it**. A missing/stale marker → **423**;
  `lib/passwordConfirm.js` intercepts 423 globally, raises
  `PasswordConfirmGate` (mounted in `app.jsx`), shares one modal across a
  burst of queued 423s, and replays the original request. Reads stay
  confirm-free. `superadmin` runs before `password.confirm`, so a
  non-superadmin still gets 403, not a password prompt.
- **All console mutations write `audit_logs`** via
  `Modules\Superadmin\Support\SaAudit::write()` — payment reviews,
  package/coupon/affiliate CRUD, commission mark-paid, settings changes,
  broadcasts (subject + recipient scope, never bodies/addresses), and the
  existing business actions. `company_id` is nullable on `audit_logs`
  (preserved-on-delete); tenant actions pass the affected company,
  platform rows may be NULL or the actor's session company. Payment
  reviews write inside their `lockForUpdate` transaction.
- **Coupons are ledgered and atomic** — `consumeCoupon()` (inside the
  checkout tx) does a conditional `used_count < max_uses` UPDATE and a
  `sa_coupon_redemptions` insert (`unique(coupon_id, company_id)` — one
  redemption per tenant per code, atomic). `cancelPending()` /
  `releaseCoupon()` return the use + delete the ledger row when a pending
  attempt is rejected or superseded, so only standing redemptions count
  and declined tenants can retry. `coupons/apply` never consumes and
  answers "already redeemed" when a live ledger row exists. Deleting a
  redeemed coupon is refused (deactivate instead).
- **State guards** — suspend/activate refuse no-op transitions (422, no
  phantom audit row); `assign-package` 422s while a payment review is
  pending for that company; `commissions/{id}/pay` row-locks and requires
  `status=pending`.
- **Bulk mail bound** — `communicator/send` carries
  `throttle:10,1` per operator on top of `password.confirm`.
- **CSP is enforced in production** — `CSP_ENFORCE=true` in
  `.env.production`; `SecurityHeaders` swaps Report-Only → enforce.
  `report-uri /api/csp-report` keeps collecting after enforcement; dev
  stays Report-Only and Vite-hot relaxes script/connect-src only while
  `vite --hot` runs.
- **Every numeric/date input is bounded** (SA-10) — package price/
  limits/sort_order, coupon amount/max_uses/expires_at (future, ≤20y),
  assign-package `ends_at` (not past, ≤50y), affiliate commission_rate
  0–100. Server stays authoritative on price (checkout uses the
  package's stored price, never a submitted total).
- **Payment proofs have a lifecycle** (SA-11) — `uploadProof` deletes
  the file it replaces; `streamProof` serves with `CSP: sandbox` +
  `nosniff` (user-uploaded content can't script the app origin);
  `MySubscriptionController::deleteProofFile` is the single delete
  path (both disks, `..` guard). Daily `superadmin:purge-payment-proofs`
  (`--days=90`) removes rejected-payment proofs past retention —
  `updated_at` keyed since superseded rows are rejected WITHOUT a
  review — plus any `sa_payment_proofs/` file no row references.
  **Approved-payment proofs are never purged** — they're the audit
  trail for money received.
- **Package limits are enforced per-resource, not per-path** (SA-12) —
  `SubscriptionGate::limitHeadroom(companyId, resource)` returns
  remaining slots (NULL = uncapped). `EnforceSubscription::LIMIT_ROUTES`
  is regex-matched (exact-path maps silently miss `quotations/{id}/
  convert`, `proformas/{id}/convert`, `products/import`) — adding a new
  create endpoint for a limited resource (branch/user/product/invoice)
  means extending the map AND checking bulk/headroom paths.
  **Offline sync bypasses all middleware** — `OfflineSyncController`
  replays items via direct controller calls, so it bounds sale items
  against invoice headroom itself and decrements per synced sale.
  `ProductImportController` refuses files larger than remaining product
  headroom (402 `package_limit_reached`).

## Page live refresh

`companies.page_live_refresh_seconds` (0/NULL = off) is the company-scoped
auto-refresh interval, set on the General Settings page. Flow:
`api/company/current` → `CompanySettingsProvider.liveRefreshSeconds` →
`LiveRefreshProvider` (mounted in `app.jsx` around both Dashboard and
EmployeePortal). Each tick bumps a context value AND dispatches a window
`app:live-refresh` event; ticks are skipped while the tab is hidden.

- `useServerTable` subscribes internally — every DataTable page silently
  re-fetches in place (silent = no loading flash, failed background ticks
  keep existing rows; page/filters/search/sort preserved). Form input is
  never touched.
- Non-`useServerTable` display pages subscribe with
  `useLiveRefresh(() => fetchX({ silent: true }))` — fetch functions take a
  `{ silent }` option that skips `setLoading` and error toasts. Already
  wired: `PosHomePage`, Dashboard.jsx widgets, all report pages (incl.
  Tax/CustomerDetail/SupplierDetail/ledgers/LeaveReport), the View* detail
  pages (sale/PO/GRN/transfer/return/quotation/proforma/expense/adjustment/
  product/payslip/delivery/weekly-plan/meeting/activity/document +
  customer/supplier detail + both ledger views), config lists (currencies,
  roles, permissions, companies), every portal list + view page, and module
  display pages (CRM dashboard/reports, chart of accounts,
  payment accounts, periods, sub-types, asset categories, backups,
  reconciliation, superadmin dashboard, my subscription).
- Deliberately NOT wired: form/action pages (create/edit, POS terminal,
  template editor — refreshing would clobber input) and SystemMonitor
  online/terminals tabs (own polling). A plain
  `window.addEventListener('app:live-refresh', fn)` also works — prefer it
  in high-level components (e.g. `Dashboard` widgets) so context ticks
  don't re-render the whole page tree.
- Module seeders: `DatabaseSeeder` calls each enabled module's
  `Modules\<Name>\Database\Seeders\<Name>Seeder` — the class must match the
  module's `name` in `module.json` exactly (e.g. Assets → `AssetsSeeder`),
  or the `class_exists` guard silently skips it.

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

cd C:\xampp\htdocs\pay

git status                     # see what changed
git add -A                     # stage everything (gitignore blocks .env, keys, etc.)
git commit -m "Short description of the change"
git push                       # uploads to ERP-POS-SYSTEM



php artisan queue:work database --stop-when-empty
php artisan tinker --execute='App\Models\User::where("email","superadmin@pay.com")->first()->forceFill(["password"=>"YOUR_NEW_PASSWORD","force_password_change"=>false])->save();'

unzip -p backup.zip | mysql -h 127.0.0.1 -u u137213770_sehacore -p u137213770_sehacore
```
unzip pay-deploy.zip -d pay-deploy

Then clear browser cookies (or open in incognito) to drop stale session IDs.

This prevents:
- "No application encryption key has been specified" (stale config cache)
- "Table 'pay.sessions' doesn't exist" (missing sessions table)
- "Access denied for user 'root'@'localhost'" (stale cached DB credentials)

## APP_KEY / "No application encryption key has been specified"

That error means `config('app.key')` was NULL at request time — for these
requests `.env` contributed nothing (the `production.ERROR` log prefix is the
fingerprint: `APP_ENV=local` in `.env`, so `production` is the hardcoded
fallback in `config/app.php`). Three causes:

- **Threaded-SAPI env leak (the real culprit on XAMPP — FIXED)** — Apache
  mpm_winnt + PHP TS run every concurrent request in one process sharing
  one environment. Laravel's default putenv adapter wrote `.env` values
  there; PHP removes them when *that* request ends. A concurrent request
  whose Dotenv saw `APP_KEY` "already set" (immutable repo → skipped its
  own `$_ENV` write) then resolved it as null a moment later. Symptom:
  under parallel bursts (every page mount) random requests 500
  (MissingAppKey, often **unlogged** — logging config was gone too) or
  **401 on a perfectly valid session** while siblings in the same second
  succeed; the SPA then "logs out" but a reload is logged in. Fix:
  `Env::disablePutenv()` at the top of `bootstrap/app.php` (env lives in
  per-request `$_ENV`/`$_SERVER` only) and `public/index.php`'s guard
  reads `$_SERVER['APP_KEY']`, never `getenv()`, and no longer `putenv()`s
  the parsed key. Reproduced 12/180 failures → 0/450 after. Keep it: any
  code that `putenv()`s per request re-opens the race.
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
  raw `companies` relation. For superadmins it still returns every
  company, but `company_user` rows (name-ordered) come first — the
  pivot is what pins the landing company at login
  (`pay_finalize_login` picks `->first()`), so it survives renames
  that would otherwise reshuffle alphabetical order.
- The seeded default tenant is resolved **durably** in
  `CompanyUserSeeder`/`SuperadminSeeder` — canonical name →
  `legal_name` → `email` → oldest company, and the row is created only
  when nothing resolves — so renaming `SEHACORE LIMITED` in production
  can never orphan the association or spawn a duplicate tenant.
  `CompanyUserSeeder` and `SuperadminSeeder` both attach
  `superadmin@pay.com` + `admin@pay.com` to it idempotently.
- **Seeded platform owner — known default, forced rotation (SA-01).**
  `seedAccounts` sets the superadmin password from
  `SUPERADMIN_SEED_PASSWORD` or falls back to the fixed default
  `12345678` and flags `users.force_password_change` — the default is
  only safe because it can never survive past first login; reseeds
  re-flag accounts still on a known default (`password`/`12345678`).
  `ForcePasswordChange` (web group, after `EnforceModuleAccess`)
  403s every `*/api/*` path for flagged accounts except
  `api/user`/`api/logout`/`api/csrf-token`/`api/csp-report`/
  `api/auth/change-password`; the SPA's `ForcePasswordChangeScreen`
  handles rotation and the endpoint clears the flag. Safety nets:
  reseeding flags a `superadmin@pay.com` still matching `'password'`,
  and `pay_finalize_login` flags it lazily at login — existing
  unrotated installs pick up the gate without a reseed.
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
- **Tenant-drift guard (R2):** `company_id` stays fillable on tenant
  models (services stamp it), so `BelongsToCompany` enforces the request's
  resolved company on writes — a `creating` with a mismatched `company_id`
  is normalized to the context company (logged), an `updating` that
  re-dirties `company_id` is reverted to the row's own (logged). Exempt:
  no context company (portal/device/registration), no authenticated user,
  and the superadmin. `branch_id` remains a legitimate input — its
  validation is `assertWritable`/`writableBranchId` per controller.
- **Console/queue scope declaration (R4):** global scopes are inert under
  `runningInConsole()` — every command/job chooses its boundary explicitly.
  `tests/Feature/ConsoleScopeLintTest.php` fails any file under
  `app/Console`, `app/Jobs`, `Modules/*/Console`, `Modules/*/Jobs` that
  touches models/`DB::` without referencing `company` or carrying a
  `// scope-exempt: <reason>` marker. Per-row-keyed workers (job payloads
  carrying ids) and platform workers (backup, metrics, mailers) take the
  marker; anything else must pin `company_id`/`branch_id` in code.
- **Private media (R3):** employee photos (`employee-photos/`) and
  activity media (`activity-media/`) live on the `local` disk and are
  served ONLY through scoped endpoints — `GET api/employees/{e}/photo`
  (employees.view) and `GET api/activity-media/{m}/file` (auth+scope;
  ROUTE_MAP GET override — participants lack `activities.manage`). Stored
  values are raw local keys; `Employee::photo_url` / `ActivityMedia::
  file_url` accessors resolve them to the endpoints; legacy public paths
  (`storage/employees/*`, `/storage/activity-media/*`) are migrated to
  private storage lazily on first serve. Never write media back to
  `public`.
- **Notification bell (R1):** `notifications.company_id` is a real
  column — a `NotificationSent` listener stamps it from
  `data.company_id` (payload authority) or the acting session company.
  `NotificationController::scopeToCompany` filters on the column with a
  `data->company_id` fallback for legacy rows; NULL in both = user-level
  alert, visible in every company.
- `Customer::balance` (R6) reports **company-wide** exposure
  (`total_outstanding` = opening + all unpaid sales across branches) —
  credit exposure is owed to the company, not one location. The branch
  slice survives as `branch_outstanding`/`branch_sales_balance`.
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
  - `assertUserInScope` is company-AND-slice gated (AC4): a shared
    company admits the target only when the actor is unrestricted in
    that company OR the target holds ≥1 of the actor's accessible
    branches — restricted managers can't touch foreign-branch-only
    users or company-level members (covers show/lookup/update/destroy/
    unlock/approveRole/rejectRole).
  - The employee re-link on `update` runs `withoutGlobalScopes` +
    `company_id` pin (AC5) — a foreign-branch `employees.user_id` link
    must not survive as an invisible dual-link.
  - Pivot eager-loads are actor-scoped via `scopedUserLoads()` (AC6):
    `companies` resolves session-company membership only; `branches`
    resolves session-company grants narrowed to `accessibleBranchIds`
    for restricted actors — foreign-tenant grant topology never ships
    in user payloads, matching merge-preserve's "can never notice".
- **Admin-section write gates (AC1–AC3):**
  - `CompanyController::update` requires `hasCompanyAccess` —
    branch-derived membership alone can't edit company-wide config.
  - `BranchController::store` requires `assertCanViewCompanyLevel`
    (a restricted user's new branch is invisible to themselves);
    `update` adds `assertCanAccess($branch)` + `is_head_office`/
    `is_active` changes require `assertCanViewCompanyLevel` (the HO
    CAS clears siblings company-wide, deactivate kills the location).
  - `Role::isWritableBy` requires `hasCompanyAccess` (AC7) — role
    definitions are tenant-wide config; restricted actors keep
    `visibleTo` reads but can't create/edit/delete/assign. `store`
    for tenant actors requires `assertCanViewCompanyLevel`.
  - `PermissionController::index` `roles_count` is `visibleTo`-scoped
    (AC8) — foreign-tenant usage never leaks even as a bare number.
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
  companies), `EnforceUserScope` 403s `company_suspended` when the
  session company is suspended (JSON) and serves the
  `superadmin::suspended` view on non-XHR page loads — identity/
  logout/switch paths stay open. The session pointer is dropped only
  when the user has a healthy company to land on (multi-company
  escape); single-company suspended members keep it so every request
  re-renders the suspended screen. `is_active` is stripped from
  non-superadmin update payloads — suspension is a superadmin lever.
  Superadmins retain full access to suspended tenants.
  `EnforceSubscription`'s suspended branch is the same contract,
  reached only when the scope middleware passed first.

- **`users.role = 'admin'` is NOT a membership test.** `users.role` is
  global per user — every tenant's company admin carries it, and
  `hasPermission()`/`isAdmin()` pass for all of them. Any query picking
  users for a company (assignee pools, report rows, recipient lists) must
  gate on membership — `company_user` for that company OR `branch_user`
  on one of its branches — never `role = admin` (CRM auto-assign and the
  follow-up matrix leaked other tenants' admins this way;
  `CrmBoundaryTest` covers both).
- **`api/devices/events` trusts `_device_id` only from `device.auth`.**
  Session users pass that middleware untouched, so `DeviceEventController`
  drops any client-supplied `_device_id` when `Auth::check()` — a session
  caller must prove the device with its `api_key`. Otherwise a user could
  name another tenant's device id and write punches into that company
  (`DeviceIngestTenantTest`).
- **Branch-scoped caches must key on the caller's accessible set**, not
  just `company_id` — a warm company-level entry served an all-branches
  payload to restricted users (Repair `lookup/customers` + statuses; both
  now key `BranchScope::accessibleIds()`). `rep_statuses` itself is
  **company-level — it has no `branch_id` column**; keep it on
  `TenantRule::exists()` and treat the extra key component as harmless.
  Read endpoints must not call `getOrCreateForProduct` with a null
  branch — `repair lookup/products` sums `available_quantity` over the
  scoped union instead of minting a ghost company-level stock row.
- **Employee-owned HRM rows carry the employee's `branch_id`, never the
  actor's session branch.** Every create path (attendance clock-in/out/
  breaks + sync replay, `DeviceEventIngestor`, `AttendanceCalculation-
  Engine`, `AnomalyDetector`, `TimesheetAggregator`, corrections,
  allowances/deductions, shift assignments, leave balances, payslip
  items, deliveries + tracking, advance-salary deductions, weekly plans,
  employee documents) stamps
  `Employee::withoutGlobalScopes()->whereKey($id)->value('branch_id')` —
  the scope-free read is correct ONLY after `existsForBranch`/scoped
  validation already proved the employee is in the caller's company.
  The pattern must survive an unrestricted actor pinned to another
  branch: a scoped `Employee::find` returns null there and would stamp
  NULL, hiding the row from the employee's own branch. All 11 models +
  `payroll_periods`/`shift_definitions`/`allowances`/`deductions` list
  `branch_id` in `$fillable` so explicit stamps actually persist
  (controllers always `create($validated)`, so request `branch_id`
  values can't slip through unvalidated).
- **`existsForBranch` covers every branch-tagged reference table**, not
  just employees/departments: `payroll_periods`, `leave_types`,
  `shift_definitions`, `allowances`, `deductions`, `attendance_
  locations`, `expense_categories`, `warranty_policies`,
  `document_types`, `activity_badges`, `holidays`, `rep_brands`,
  `customers`, `suppliers` on every write path (sales, POs, quotations,
  proformas, job sheets, weekly plans, product supplier/expense
  supplier, GRN, sale exchanges, POS holds). Company-only tables like
  `rep_statuses` keep `exists()`.
- **Account-mapping writes are branch-gated**: every submitted
  `mappings.*.branch_id` runs `assertCanAccess` (positive id) or
  `assertCanViewCompanyLevel` (NULL/absent) before `updateOrCreate`, and
  the audit writes one row **per affected branch** — a bulk save can
  span locations. `PostingService` failure audits stamp `branch_id`
  NULL (company-level system event — the actor's session says nothing
  about which document failed).
- **Journal writes resolve through `writableBranchId($request,
  session('current_branch_id'))`** on store, opening-balances and
  transfers: 0 → company-level gated by `assertCanViewCompanyLevel`,
  positive → `assertCanAccess`, and a restricted caller with no resolved
  branch gets a 422 instead of minting a NULL draft they cannot see.
  The `branch_id` validation rule is `['nullable','integer','min:0']` —
  shape only; `exists('branches')` would reject the `0` company-level
  convention before the authorization layer runs (POS convention).
- **Accounting branch contract (A-series):**
  - `LedgerService::post/draft` resolve `branch_id` via
    `array_key_exists` — an explicit `null` means company-level and must
    NEVER fall back to `session('current_branch_id')` (a NULL-branch
    source document would otherwise be stamped wherever the actor sits).
  - `LedgerService::reverse` calls `assertJournalBranchAccess` like
    `approve`/`discardDraft` — Journal keeps shared-row visibility, so
    without the gate a restricted user could void a company-level
    posted journal.
  - `createLines` blocks a branch-tagged account whose `branch_id`
    differs from the journal's — a branch-A draft may only move
    company-level (NULL) or branch-A accounts.
  - Deposit/withdraw (`PaymentAccountController::post`) derives the
    journal branch from the payment ACCOUNT's branch (assertCanAccess
    when tagged), falling to `writableBranchId` for company-level
    accounts — restricted users can't touch foreign payment accounts.
  - `linkSuspense` asserts the suspense journal's branch; the
    `unlinked` list and integrity `suspenseIssues` are sliced by
    `accessibleIds`.
  - Recon statements derive their branch from the payment ACCOUNT
    (tagged → `assertCanAccess`, company-level → `writableBranchId`,
    restricted users can never mint NULL); match candidates and claims
    are sliced by `accessibleIds` — a journal line on a foreign-branch
    journal is 403, and `acc_recon_matches.journal_line_id` carries a
    UNIQUE index so a claim is global and race-safe.
  - Company-wide levers are unrestricted-only: acc-period close/reopen,
    account update/destroy on NULL-branch accounts, and all
    account-sub-type mutations call `assertCanViewCompanyLevel`.
  - Posting-failure alerts (`PostingService::notifyFailure`) go only to
    `accessibleBranchIds() === null` members — a branch-restricted
    admin must not see company-wide failure details.
- **CRM proposal attachments are tenant-bound by path**: uploads land in
  `crm/proposal-attachments/{company_id}/`; attach/send accept only a
  path under the session company's prefix OR one already referenced by
  a company-owned proposal/template (legacy flat files), else 422 —
  `ProposalAttachment::assertAccessible`.
- **CRM slice rules (C9–C14):**
  - Company-wide *detection* is fine, but preview payloads are
    slice-scoped — `findDuplicates` returns null PII for contacts the
    caller can't see; `proposal-templates/render` resolves the contact
    through the scoped query (foreign-branch ids 404).
  - Proposals honor a submitted `branch_id` (validated company-branch
    `exists` + `BranchGuard`); explicit `null` = company-level.
  - The assigned-only tier covers WRITES too —
    `FollowupController::{update,updateStatus,destroy}` require
    `crm.view_all` OR follow-up ownership (assigned_to/created_by).
  - `crm_campaigns` is deliberately branchless: the audience resolves
    company-wide, so every campaign write needs
    `assertCanViewCompanyLevel` (reads stay on `crm.view`).
  - CRM audit `branch_id` attribution: subject's own `branch_id`
    verbatim (NULL stays NULL), contact's branch for portal-login
    writes, NULL for all company-level config/campaign/export events —
    never the actor's session branch.
- **Repair slice rules (RP9–RP14):**
  - `rep_job_sheets` accepts `branch_id` at intake (`min:0`, `0` =
    company-level) resolved via `BranchScope::writableBranchId`;
    restricted users resolving to NULL get `422 {branch_required}` —
    the model hard-narrows, so a NULL ticket would be invisible to its
    creator. `branch_id` is `prohibited` on update (re-branching would
    strand part reservations).
  - In-use guards on shared masters are scope-free: brand/model
    deactivation, status terminal/release changes + deletes, and
    checklist deletes check `RepJobSheet::withoutGlobalScopes()`
    pinned to `company_id` — a pinned session or restricted slice
    can't hide foreign-branch usage.
  - Every repair `payment_account_id` (invoice payments, collectPayment,
    deposit receive/refund) also passes
    `AccountingPoster::paymentAccountBranchRule($subjectBranch)` —
    the account's `branch_id` must equal the money's branch or be NULL
    (same contract `LedgerService::createLines` enforces at posting;
    now a validation error, not a mid-tx 422).
  - `repair.settings.manage`/`repair.brands.manage` writes (settings,
    statuses, checklists, IMEI flags, brands, models) require
    `assertCanViewCompanyLevel` — company-level objects aren't mutable
    by a branch-restricted holder.
  - `RepairAudit::log` stamps the subject's `branch_id` verbatim —
    NULL stays NULL, never the actor's session branch.
- **GRN-number resolution pins `company_id`** — `GRN-2026-0001` exists
  in every tenant; unscoped `whereIn('grn_number', …)` let a foreign
  company's colliding GRN shadow the related-PO column (stock movement
  + stock/product report lookups).
- **The notification bell is company-filtered** — `api/notifications`
  lists only rows whose `data.company_id` matches the session company
  (or is absent — user-level/security alerts always show), and
  `unread_count` + `read-all` follow the same filter (`read-all` clears
  only the session company's visible set). **Every producer that writes
  bell rows MUST embed `company_id` in `data`** — `InAppChannel` and the
  four `App\Notifications` classes do; an untagged row reads as
  user-level and leaks into every company the user belongs to.
- **Notifications module slice rules (N14–N19):**
  - `logs/{log}/resend` gates on `in_array(log.branch_id,
    accessibleIds, strict)` — NULL-branch (company-level) sends are
    outside a restricted slice (403); foreign-branch logs 404 at
    binding. The `BelongsToCompany` scope alone is not the check —
    `ntf_logs` shares NULL rows by design.
  - `notifications.manage` writes to company-level config — settings
    update, test-email, template upserts — require
    `assertCanViewCompanyLevel`; reads stay open.
  - `internal_recipient_ids` (stored) AND the fallback pool both filter
    to `accessibleBranchIds() === null` — scheduled internal alerts
    carry all-branch figures. Manual `user_ids` sends stay
    membership-checked only (a direct message, not a bulk alert).
  - `NtfAudit::log` takes the subject's `branchId` — NULL default for
    company-level module acts; send/resend pass the log/model branch.
  - **Gateway URLs are SSRF targets — `Support\SafeGatewayUrl` is the
    single rule.** It resolves the host (A+AAAA, IPv4-mapped IPv6
    unwrapped, `localhost` named) and refuses link-local/metadata
    (`169.254.0.0/16`, `0.0.0.0/8`, `100.100.100.200`,
    `metadata.google.internal`) while allowing RFC1918/LAN http and
    requiring https for public or unresolvable hosts. `SettingController`
    calls it at save; `SmsChannel`/`WhatsAppChannel` call
    `httpRequest()` at SEND time (`withoutRedirecting` — a 302 must
    never re-open the target) and `EmailChannel` runs `assertSafeHost`
    on `smtp_config.host`. Never validate a gateway URL string-only —
    DNS resolves at request time.
  - **Secret handling has two single-sourced helpers.** `SecretMasker`
    (`••••••••` API echo / `***` audit) masks every leaf of
    `headers`/`extra_params` plus a widened key list — `masked()`
    output must round-trip through `restoreMasked` unchanged.
    `ErrorScrubber::clean()` bounds and strips credential-shaped
    fragments (incl. JSON `"k":"v"`) before gateway errors reach
    `ntf_logs.error_message`.
  - **`deliver()` claims `queued → sending` atomically** — a second
    deliverer (resend racing the job) loses the conditional UPDATE and
    returns; `resend()` refuses in-flight rows, the job's `failed()`
    frees crashed `sending` rows. Never dispatch straight at a row a
    queue worker might already hold.
  - **`password.confirm` guards the send-capable writes** — template
    upserts, settings updates, test-email, manual send and log resend
    all require a fresh `auth.password_confirmed_at`. When adding
    notification endpoints, ask "can this redirect or fire messages?"
    — if yes, it needs the confirm middleware too.
  - **`test-email` is self-only for tenant users** (superadmin may hit
    foreign addresses); **`email_from_address` on the platform mailer
    must share `mail.from.address`'s domain** — custom mode is exempt
    only when an SMTP host is actually configured.
  - **`DocumentPdf::asset()` is folder-confined** — DB logo/letterhead
    paths must stay under `logos/`/`letterheads/` with no `..` and a
    `realpath` check under the public/storage roots. Upload handlers
    keep server-minting names; the consumer never trusts the column.
- **Scheduled internal alerts are unrestricted-member only** —
  `DispatchService::internalUsers` fallback filters
  `accessibleBranchIds() === null` (company-wide P&L/stock figures must
  not reach a branch-restricted slice), and stored
  `internal_recipient_ids` are re-checked against company membership at
  send time so removed users stop receiving alerts.
- **`/api/branch/switch` has no admin bypass** — `isAdmin()` is global;
  only `hasCompanyAccess()`/superadmin skip the accessible-set check.
- **HRM slice rules (H1–H5):**
  - Payroll-period `branch_id` is a validated field resolved via
    `writableBranchId` (`0` = company-level, unrestricted-gated); a
    restricted user resolving to NULL gets 422 `branch_required`, and
    update/close on a NULL-branch period requires
    `assertCanViewCompanyLevel` — a NULL period covers every branch.
  - `payment_account_id` on payslip store/update/mark-paid and
    advance-salary approve runs `paymentAccountBranchRule($subjectBranch)`
    — the till's branch must equal the money's branch or be NULL
    (field-level 422, not a mid-transaction posting failure).
  - HRM company-level masters — leave types, holidays, shift
    definitions, attendance locations, attendance devices (incl.
    `regenerate-key`), document types, activity badges — gate writes on
    `assertCanViewCompanyLevel` and stamp `branch_id = NULL` on create;
    their engines apply them company-wide regardless, so a session
    stamp would lie. Departments stay branch-ownable
    (`exists`+`assertCanAccess`); payroll periods follow their own
    contract above.
  - `AuditLog::creating` derives `branch_id` from the subject's
    `new_values`/`old_values` `branch_id` whenever the caller didn't set
    an explicit value — audits attribute the SUBJECT's branch, not the
    actor's session (NULL stays honest for branch-less subjects).
- **POS slice rules (P1–P6):**
  - `BranchScope::assertWritable(?int $branchId)` is the shared write
    gate — NULL (company-level) → `assertCanViewCompanyLevel`, real id →
    `assertCanAccess`. Use it on `update`/`destroy` of any shared-NULL
    master so restricted users can't mutate company-level rows.
  - Expenses and pos-holds resolve `branch_id` via `writableBranchId`
    (`0` = company-level, unrestricted-gated) and 422 `branch_required`
    for restricted users resolving NULL — both models hard-narrow, so a
    NULL stamp would mint an invisible row.
  - `payment_account_id` on every POS money endpoint pairs
    `paymentAccountRule()` with `paymentAccountBranchRule($subjectBranch)`
    (validation-time) or `assertPaymentAccountForBranch` (post-resolution,
    e.g. register open / return / exchange where the subject branch is
    computed mid-method): sale/expense/PO/refund/register branch match or
    NULL account. `sale_items`-keyed flows resolve the sale's branch
    before asserting.
  - Shared-NULL catalog masters — products, customers, suppliers, brands,
    categories, units, attributes, tax rates, warranty policies, expense
    categories — accept `branch_id` on create via `writableBranchId`
    (restricted-NULL → 403) and gate `update`/`destroy` via
    `assertWritable`; `branch_id` is create-only on customers/suppliers/
    products (re-branching strands stock/credit rows). Attribute values
    always stamp the attribute's branch. Catalog in-use delete checks run
    `withoutGlobalScopes` + company pin — a session pin must not hide
    foreign-branch products still using the master.
  - `SalesReturnService` + `CustomerCreditService` stamp the SUBJECT
    document's branch verbatim (sale/refund), never `?: session` — a
    company-level document's restock/credit lands at NULL, not the
    actor's current pin. Credit callers pass the source branch via the
    `?int $branchId` parameter.
- **Document-branch movements**: every `StockMovement::log` call passes
  the record's own `branch_id` (quotation/proforma convert included) —
  the log's session-branch fallback stamps movements onto whatever the
  user happens to be viewing, not where the document lives.
- **Assets module `branch_id` filters AND writes** call
  `assertCanAccess` / `assertCanViewCompanyLevel` (`'none'` company-level
  filter) — a foreign id 403s instead of returning an empty list, and a
  restricted user can't write assets/categories into another branch.
- **`api/dashboard/stats` leave summary follows `applyContext`** — the
  `?company_id=` picker company, not the session company.

## Tenant-safe validation

Never use plain `exists:table,id` for company-owned tables — it validates
against every tenant. Use `App\Support\TenantRule`:

- `TenantRule::exists('customers')` — tables with a `company_id` column.
- `TenantRule::existsForBranch('employees')` — company pin PLUS the
  caller's branch slice: restricted users may only reference rows at an
  accessible branch or company-level (NULL). Unrestricted users get the
  plain exists rule. REQUIRED whenever a request `employee_id`/`department_id`
  is written without loading the row through the global branch scope —
  applied to every `employees`/`departments` reference (attendance punches
  + sync, corrections, deliveries, allowances/deductions, leave
  requests/balances, payslip store/generate, shift assignments, weekly
  plans, dept head, activity audiences, user↔employee/dept links).
  `attendance_daily`/`attendance_exceptions` carry no `branch_id` — pin
  them via `->where('employee_id', …)` to the already-checked employee.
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
writes to a global catalog hit every tenant. Reads are split:
`GET api/currencies` + `GET api/currencies/{x}` map to the grantable
`currencies.view` (tenant roles may browse the list; the page shows
no Actions column or Add button unless `user.is_superadmin`), and
`CurrencyController::assertSuperadmin()` 403s store/update/destroy
for every non-superadmin regardless of the map. The ROUTE_MAP
ordering matters — `GET|api/currencies/search => null` must stay
AFTER `GET|api/currencies/{x}` so the open picker feed isn't
swallowed by the `{x}` wildcard (same-depth method rules resolve
last-in-map). Write-side consumers
validate via `TenantRule::currencyCode($grandfathered)` —
`exists:currencies,code` + `is_active` (own unchanged code
grandfathered on update, `assertActive` convention). Any new
consumer storing a currency code MUST use it, never a bare
`size:3`. `AsyncSelect` pickers for such code-valued fields
must use `valueKey="code"` — its `resolveEndpoint` only fires for
`valueKey='id'`, so passing a `/lookup` resolver there is dead code
unless binding switches to `{currency:code}`.

**Money display uses the ISO code, not `currency.symbol`.**
`CompanySettingsProvider.currencySymbol` resolves to
`default_currency_code` first (symbol is only a no-code fallback):
stored symbols are ambiguous across currencies ("Sh" is shared by
KES/UGX/TZS, "£" by GBP/EGP/SDG/SSP, "$"/"¥"/"Fr" by dozens), so every
amount renders like `KES 1,500.00`. `formatCurrency(val, code)` honors a
caller-passed code over the company default so foreign-currency rows
never wear the company's label. The `symbol` column remains reference
data shown on the Currency admin page only.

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
  (`batchSplits()->delete()` before re-deduct), on `complete()`, and on
  `revertToDraft` (drafts carry no attribution).
- **Per-portion stock movements** — every sale stock-out path logs one
  `StockMovement` per consumed portion via
  `SaleItemBatch::movementPayloads($splits, $qty, $masterAfter, $fields)`:
  FEFO order, each row carrying its own `batch_id`/`quantity_delta`/
  running `new_qty`, unbatched remainder last (`batch_id` null). Never a
  single line row stamped with the first batch — that misattributes
  multi-lot draws. Applied on store/update/complete/quotation+proforma
  convert/trash restore. `TrashController::reDeductSaleStock` likewise
  re-deducts **per split portion** (guarded decrement per lot), falling
  back to `batch_id` for legacy unsplit items — draining the whole line
  from the first batch corrupted multi-lot restores.
- Draft `store()` validates a submitted `batch_id` structurally (must
  belong to the product and the sale branch) even though drafts reserve
  nothing — expiry/quantity checks stay gated on COMPLETED.
- **GRN batch resolution** — identity is `(product, batch_number,
  branch)`; dates are attributes, not matchers. Matching number +
  matching dates → top-up (`current`+`initial` qty grow, `unit_cost`
  blends). Same number + **different dates** = a different lot → a
  derived batch `{batch_no}-{grn_number}` is minted (never 422, never
  re-dates the original); repeat receipts find the derived sibling by
  `LIKE {no}-%` + exact-date match and top it up. Expired existing
  batch or past `expiry_date` → **hard 422 `expired_expiry_date`** — a
  GRN never lands expired stock; there is no confirm/override (the old
  `receive_expired` flag is gone; the Receive-PO page floors the picker
  at today and pre-validates). "Expired" = strictly before
  `BatchExpiryPolicy::today()` (company TZ) — expiring today receives.
  Opening Stock keeps its own confirm gate (it books historical stock).
  `grn_items.batch_no` stores the **resolved** number (incl. auto
  `GRN-{n}-{pid}`), which is what `ReceiptStockGuard`/delete reversal
  key on — auto-named items keep the conservative "any unbatched sale
  may have drawn from it" block.
- **Stock-adjustment valuation** — items expose `unit_cost`
  (`batch.unit_cost` when a batch is named, else `product.cost_price`)
  and `line_value` (`adjusted_quantity × unit_cost`) as appended
  accessors; headers append `value_added` / `value_written_off` /
  `net_value` / `total_value` (Σ line values by direction). Same cost
  basis the P&L applies to adjustments — entry form, view page, list
  column, quick-view modal and the PDF all read these. `product-stock`
  returns `cost_price` + per-batch `unit_cost` so the form values rows
  live. Index eager-loads `items.product:…,cost_price` +
  `items.batch:id,unit_cost` — keep those selects when touching the
  query or values serialise as 0 / N+1.

## Credit enforcement on sale paths

`App\Support\CreditPolicy::assertCanExtend($customerId, $newDue,
$excludeSaleId, $previousDue)` runs inside the transaction wherever a
COMPLETED sale would carry `balance_due > 0` — `SaleController`
store/update/complete plus quotation and proforma `convert`, repair
invoicing, and sale-exchange (replays through `store`). Payment
`update`/`destroy` also run it: shrinking or deleting a payment
re-extends the receivable, so the restored due must fit the ceiling too.
It locks the customer row `FOR UPDATE` and compares `opening_balance +
Σ live-status sales.balance_due` (company-wide, `withoutGlobalScopes` —
exposure ignores branch restriction) + the new due against
`customers.credit_limit`.

- `credit_limit` NULL = unlimited (matches the customer reports).
- `customer_id` NULL + due > 0 → `422 customer_required` — anonymous
  receivables are not allowed.
- Over the ceiling → `422 credit_limit_exceeded` (message carries the
  remaining credit for the toast).
- Edits that keep or lower an already-over-limit due are allowed (a
  correction is not new credit).
- `customers.is_active = false` + a due *increase* → `422
  customer_inactive` — deactivation freezes credit (reactivating is
  the permissioned, audited way back). Paid sales and due-lowering
  edits are unaffected.
- **The limit is a hard ceiling for every account — admin and
  superadmin included; no permission bypasses it.** The former
  `sales.credit_override` grant was removed (seeder, exact-match list,
  live rows): the admin blanket made the ceiling decorative for the
  very accounts doing the selling. The sanctioned override is raising
  `customers.credit_limit` — an audited master-data change.

## Price & discount authority (SEC-001)

`items.*.unit_price`, `items.*.discount_*` and `invoice_discount_*` are
client input — never trusted. `App\Support\PricingPolicy::assert($items,
$priceType, $existingItems, $actor, $document)` runs on every sale-facing
write path (`SaleController` store/update, `QuotationController`
store/update, `ProformaController` store/update) before totals are
computed:

- Below the catalog price for the document's `price_type`
  (`selling_price` / `wholesale_price`) or below `cost_price` → 403
  `pricing_override_required` unless the actor holds
  `sales.price_override` (exact-match; `sales.manage` never implies it).
- Line and invoice discounts above `companies.pos_max_discount_percent`
  require `sales.discount_override`; NULL/≥100 = uncapped. Discount
  percentages are measured against the post-line base for the invoice
  level, per-line base otherwise; FIXED values convert to % of base.
- Update-path exemption is content-based — a resubmitted line identical
  to a stored item (same product/price/discount) is exempt so quantity
  edits don't re-gate a manager-set price (quotation/proforma update
  deletes + recreates items, so id-matching would never exempt).
- New permissions are seeded in `PermissionSeeder` and listed in
  `security.exact_match_permissions`. The POS terminal floors the
  item-edit price input at the catalog price for non-override users
  (`catalog_price` rides on the cart row) — advisory only.
- `GeneralSettingsPage` exposes `pos_max_discount_percent` +
  `attendance_geofence_required` under "POS & Attendance Controls".

## Security hardening notes (SEC-002 … SEC-009)

- **PII at rest (SEC-002):** `employees.national_id`, `bank_account`,
  `tax_id` and `suppliers.bank_account` carry the `encrypted` cast;
  `2026_10_21_010000` widened them to TEXT and re-encrypts plaintext
  rows idempotently (values that decrypt are skipped). Audit rows store
  ciphertext via `getAttributes()` — never log accessor reads.
- **Attendance integrity (SEC-006):** web self-punches
  (`api/self/attendance/*`) only accept `verification_method ∈
  {GPS, MANUAL}` — a browser cannot claim RFID/FINGERPRINT. When
  `companies.attendance_geofence_required` is set AND the company has
  active `attendance_locations`, a punch without coordinates or outside
  every radius is 422-refused (and audit-logged `geofence_refused`);
  the anomaly flagger still catches the unenforced companies.
- **Gateway error bodies (SEC-007):** `SmsChannel`, `WhatsAppChannel`
  and `CampaignDispatchService` strip `token|key|password|secret|…`
  patterns and cap upstream response bodies at 200 chars before they
  reach `ntf_logs.error_message` / thrown exceptions.
- **Session hardening (SEC-008):** `session.secure` defaults to true
  when `APP_ENV=production` (env-overridable); `.env.example` carries
  the deploy checklist (APP_DEBUG off, SESSION_ENCRYPT, SECURE_COOKIE,
  CSP_ENFORCE).
- **Proxy trust (deploy-gated):** `bootstrap/app.php` calls
  `trustProxies` ONLY when `TRUSTED_PROXIES` is set — blank (default)
  = direct connections, spoofed `X-Forwarded-*` ignored so clients
  can't rotate per-IP buckets or poison audit IPs. Set it to the
  nginx/LB CIDRs (comma-separated) behind a proxy or every visitor
  shares one rate-limit bucket; `*` only when the edge guarantees
  proxy-only ingress (Cloudflare-locked origin). Header mask trusts
  FOR/HOST/PROTO/PORT/PREFIX — FOR for `request->ip()`, HOST+PROTO so
  TLS-terminating proxies mint correct https signed URLs. **Verify at
  deploy:** the feature does nothing unless the env value names your
  actual proxy addresses.
- **Self-registration (SEC-004/009):** `superadmin/api/register` is
  capped at **20 provisions/day/IP** (`register-daily:` bucket) on top of
  the 10/min throttle — deliberately loose for carrier-grade NAT pools;
  the scarce resource is the verified inbox (one token = one inbox =
  one account, `users.email` UNIQUE), not the IP. **Proof-of-inbox
  happens BEFORE provisioning** —
  `register` requires a `verification_token` minted by
  `register/verify-code`: `register/send-code` mails a 6-digit code
  (cache `reg-otp:{sha256(email)}`, HMAC-SHA256'd with the app key —
  a cache-store reader can't brute the 6-digit space — 10-min TTL,
  3 sends/hr/email, **6/day/email**, **25/day/IP**, non-enumerating —
  taken addresses get the same
  notice mail as register), a correct code deletes the OTP and stores
  `reg-token:{random48} → email` (1h). `register` `Cache::pull`s the
  token — single-use, bound to the address — and provisions the owner
  **unverified** (`email_verified_at` null, `email_verification_required`
  set — NO session is created). The OTP is **bound to the requesting
  session** (`sid` in the cache payload): `verify-code` refuses guesses
  from any other session BEFORE the attempt counter, so a stranger who
  knows the address can neither burn nor brute-force the victim's code
  (send-code also won't clobber a <2-min-old OTP — a foreign resend
  can't rotate the binding). Within the owning session 5 wrong codes
  still burns the OTP — self-inflicted only, caps guessing at 5/1M.
  Email rules
  on send-code AND register: `email:rfc,dns` (MX/A must resolve — catches
  `x@fake-domain` and null-MX domains like `*.test`/`example.com`) +
  `NotDisposableEmail` (denylist of ~45 throwaway providers — OTP alone
  can't catch "real inbox, throwaway owner"). `package_id` is **required**
  and must point at an active package — no silent default plan, every
  provisioned tenant starts a trial on the plan it picked. Emails are
  stored lowercased end-to-end (same canonical form the token/limiter
  keys use) so identity survives a case-sensitive collation. The
  email/username `exists()` pre-check is TOCTOU — the real arbiter is
  the DB's unique indexes (`users_email_unique`,
  `users_username_unique`); a raced insert's
  `UniqueConstraintViolationException` converts to the SAME
  non-enumerating 201 as the pre-check path.
- **Activation link (the second gate):** after `register` succeeds the
  owner can't sign in — `api/login` 403s `email_unverified` — until the
  mailed "Activate Account" link is clicked AND confirmed. **Two hops**
  so mail-scanner prefetches can't activate accounts: the emailed GET
  `sa.verify-email` (signed, `sha1(email)`-pinned, **10-minute** expiry
  via `sendLink`) never mutates — it mints a second signed URL for
  POST `sa.verify-email-confirm` inheriting the same `expires`, then
  redirects to `/?activate_url=…`. The SPA's activation panel fires the
  POST only on a human click (Safe Links/Gmail can't POST + have no
  XSRF cookie → doubly blocked). `confirm()` does the real work:
  `email_verified_at` set, flag cleared, `email_verified` audit row.
  Expired GET → `/?verify_error=1`; expired confirm URL → 403 → the
  panel shows "request a new one". Resend via public
  `superadmin/api/email/resend` (non-enumerating, shares the 3/hr
  per-user limiter with the authed resend). The wizard's success screen
  tells the user to check their inbox instead of auto-logging them in.
  The mailed link renders as an
  "Activate Account" button in an HTML mail (`SendEmail`'s optional
  `$htmlBody`), lands on `/?verified=1` (success banner) or
  `/?verify_error=1` (tampered/expired — `InvalidSignatureException` is
  caught in `bootstrap/app.php`). Any session holding an unverified
  flagged user still reaches the resend-capable verify screen: the
  `web`-group `EnsureEmailVerified` middleware 403s other `api/*` calls
  while `api/user` returns `email_unverified`. **Trial clock starts at
  activation, not registration:** `confirm()` rebases a single-user
  self-registered tenant's never-paid subscription (`ends_at` null) —
  `trial` OR `expired` status → fresh `trial` with `starts_at`/`trial_
  ends_at` = now + package trial_days. The owner/single-member guards
  (sa_company_meta.owner_user_id, users count = 1) keep it from touching
  admin-built companies whose running trial other users rely on.
  **Daily sweep** — `superadmin:purge-unverified-tenants` (provider
  schedule, `--days=7`): force-deletes `email_verification_required`
  users older than the window (incl. already-trashed rows that still
  occupy the unique email index), then deletes any company left with
  zero members — tenant tables cascade on `companies`, audit rows
  survive via SET NULL for forensics. Resend:
  `superadmin/api/email/resend-verification` (auth, 3/hour/user) for
  live sessions, `superadmin/api/email/resend` (public, non-enumerating,
  shares the same per-user limiter + per-IP throttle) for logged-out
  owners. **Registration answers duplicate emails/usernames with the
  identical 201** — nothing is provisioned and the existing owner gets
  a throttled notice mail instead (no enumeration oracle). **`register`
  order of operations:** normalize email → clear session tenant scope →
  20/day per-IP cap → package lookup → duplicate email/username check →
  only then `Cache::pull` the verification token — abuse checks run
  BEFORE the single-use token is consumed so a dup/429 retry can't
  burn it (the duplicate path returns the same `trial` payload shape as
  a real provision). The optional logo is moved to `public/logos`
  BEFORE the transaction (filesystem can't roll back) and only its DB
  reference writes inside — a failed provision deletes the file, so
  nothing is orphaned either way. `currency_code` validates against
  `currencies.is_active` — a deactivated currency can't be registered
  with. The controller also clears the session's tenant
  scope before provisioning so the drift guard can't rewrite seed
  rows to a stale company. **Everything the tenant needs is atomic:**
  `DB::transaction` covers company, branch, owner, meta, module seed
  rows, `startTrial` AND the referral row — a company with no
  subscription is unrestricted-forever under module gating, so a
  subscription write failing post-commit used to orphan a plan-less
  tenant. Only queued mail (activation link, welcome) dispatches
  post-commit — jobs inside a tx could fire before the rows land or
  mail about a rolled-back tenant. A `tenant_registered` audit row
  (module `auth`, subject the new Company, request IP + user agent)
  lands inside the same transaction — the only forensic record tying
  a tenant to its signup origin.
- **Self-referral is never commissionable:** registration skips the
  `sa_referrals` row (silently — identical response) when the affiliate's
  account is the new owner, matches the owner email, or is the signed-in
  requester; `SubscriptionController::creditReferrer` re-checks at payout
  and withholds the commission if the affiliate's account is a member of
  the paying tenant or its email is the tenant's registration email —
  covers rows written before the guard or by other paths.
- **Validation bounds convention:** every typed rule carries a ceiling —
  `string` gets `max:` (255 short / 500 addresses / 2000 notes / 65535
  TEXT bodies), `numeric` gets `max:`/`between:` (lat `-90..90`, lng
  `-180..180`, money `max:999999999999`), `integer` gets `min:0|1`,
  `array` gets an element `max:`. **Exception: `branch_id` rules use
  `min:0`, never `min:1`** — `0` is the Head Office sentinel honored by
  `resolvedBranchId`/`writableBranchId`/`constrain`; a `min:1` 422s the
  documented `?branch_id=0` convention. Write endpoints that only take
  a route-bound `{id}` need no validation — tenancy + permission
  middleware own those.

## Upload pipeline (SecureUpload)

Every uploaded file flows through `App\Support\SecureUpload` —
`SecureUpload::image($file, $preset, $ctx)` or `::file()`. **Never** call
`->store()`/`->storeAs()`/`->move()`/`file_put_contents()` in controllers:
the pipeline does byte-level MIME sniffing (extension lies), image
re-encode via `intervention/image` (strips payloads/metadata), the preset
allowlist (`config/uploads.php`), the storage quota check, and the ledger
credit in one pass. New upload surfaces get a preset + a `ctx` with
`'dir'` + `'field'` (so 422s map to `{message, errors:{field:[…]}}` for
the forms' per-field display) + `'company_id'` when the row exists.

- **Private disk only.** `dir` keys land on the `local` disk
  (`storage/app/private`) — nothing upload-derived lives under `public/`
  or `storage/app/public` (that disk is deny-all `.htaccess` + legacy
  reads only). Product/company/employee images are served through
  `GET /api/media/{folder}/{file}` → `MediaController` (auth + per-key
  tenant resolution + byte-sniffed `image/*` gate + `nosniff` +
  `Cache-Control: private`); attachments stream from scoped controller
  endpoints that resolve the owning model — never `Storage::url()` or
  `public_path` for uploads. Byte-serving endpoints that emit tenant
  files use `Storage::response` with `private` cache + `nosniff` +
  finfo-sniffed `Content-Type` — `response()->file` stamps
  `Cache-Control: public`.
- **Usage ledger is mandatory.** `storage_files` (disk+path unique, with
  company_id + bytes) + `company_storage_usage.used_bytes` must mirror
  the disk. `SecureUpload` credits on store; deletes go through
  `StorageUsage::release($disk,$path,$companyId)` which unlinks + drops
  the row + debits (owner from the row, param is the fallback). A raw
  `Storage::delete`/`@unlink` on a ledgered path is a bug — drift self-
  heals nightly via `uploads:reconcile-storage` (daily 03:00), but new
  code must not create it. Rows written inside a rolled-back tx are
  rolled back AND the file unlinked by `SecureUpload`'s tx listener —
  don't manually delete in a catch that rethrows into the tx.
- **Quota.** `sa_packages.storage_limit_mb` (NULL = uncapped) is enforced
  at `SecureUpload` store time → 402 `package_limit_reached`/
  `resource=storage`, the same envelope `EnforceSubscription` emits.
- **Rate limit.** Every route that accepts a file carries
  `throttle:upload` (10/min + 100/day, file-aware — file-free requests on
  mixed routes return `Limit::none()`). New upload/import endpoints must
  add it.
- **Payload inspection (pass-through files).** Non-image payloads aren't
  re-encoded, so `SecureUpload::inspectPayload` inspects the container
  instead: OOXML part-name denylist (macros/OLE/ActiveX/externalLink/
  webExtensions) + `.rels` `TargetMode="External"` scan, PDF action-key
  byte scan (`/JavaScript`, `/Launch`, `/EmbeddedFiles`…), legacy-CFB
  VBA markers. An extension missing from `EXT_MIMES` can't be
  content-verified → hard-rejected even if a ctx/preset allows it;
  `DocumentType.allowed_extensions` is admin-clamped to
  `config('uploads.document_extensions')` at save.
- **Imports.** Import uploads bypass the pipeline (parse-and-discard) —
  `ImportFileGuard::assertSafe($file)` MUST run at the top of any new
  import service's row-read (zip entry/bytes/ratio caps before
  PhpSpreadsheet decompresses), `assertRowLimit` after parsing (10k).
  Both throw RuntimeException → generic 422 via the controller's catch.
- **Rejection telemetry.** Every `SecureUpload::reject`, import-guard
  refuse, and scanner verdict logs to the `security` channel
  (`storage/logs/security-*.log`, 30d) — reason, preset/ext/sniffed
  mime/sha256, user/company/ip. Spikes = someone probing the surface.
- **Signed alternates.** Attachment GETs have a `signed`-middleware
  twin (`*.signedDownload`/`signedStream`) for expiring share links; both
  hit the same tenant-gated action — a valid signature can't cross
  companies. `auth` runs first, so signed links still need a session.
- **GC.** `uploads:gc` (weekly Sun 04:30) backfills ledger rows for live
  pre-ledger files and reaps orphans past `--days=7`: unledgered orphans
  are deleted, ledgered-but-unreferenced files are `release()`d so the
  counter is returned. The age floor protects in-flight uploads whose
  ledger row hasn't committed.
- **Scanner.** `UPLOAD_SCANNER` (env) = FQCN with
  `scan(string $path): void` — `App\Support\UploadScanners\ClamAvScanner`
  speaks clamd INSTREAM over `CLAMAV_HOST:PORT`; hits 422, daemon down
  fails closed with 503.
- **Registration/company-create caveat:** logo/branding uploads run
  before the tenant row exists → ledger row gets `company_id=null`, then
  `StorageUsage::assignCompany()` after create; the catch unlinks the
  file (pre-ledger rows have no owner to release). Same pattern for any
  upload-before-row flow.
- **Remote-URL file fields are banned** — a URL field round-tripping an
  emitted `/api/media/…` URL back into the column was a real bug class
  (product `image`). Stored columns hold disk keys; accessors emit
  serving URLs.
- Maintenance commands: `uploads:migrate-public` (one-shot public→private
  mover + column rewrite), `uploads:reconcile-storage` (drift repair,
  `--check` read-only), `uploads:gc` (dry-run default, `--apply`).
  Deploy order is `DEPLOYMENT.md` §11.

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

**`next-*` preview endpoints must NEVER allocate** — form-mount
"next number" fetches (`api/sales/next-invoice-no`, `next-draft-no`,
`customers/next-code`, `products/next-sku`, `suppliers/next-code`,
`opening-stock|stock-adjustments/next-reference`, `expenses/
next-number`, `grns/next-grn-number`, `quotations/next-quote-no`,
`proformas/next-proforma-no`, `stock-transfers/next-transfer-no`,
`purchase-orders/next-po-number`) all use the `peek*` variants
(`NumberSequence::peekForColumn` / model `peek*No()`), which read the
counter without bumping it. Calling the real `generate*`/`nextForColumn`
from a preview permanently burns a slot per page open — that was the
invoice-number gap bug (0002 → 0008 → 0013…). Real allocation happens
only inside the create/update `DB::transaction` so rollbacks return the
number (nested savepoint). When adding a new numbered document: write
the `generate*` allocator for writes AND a `peek*` for the preview
endpoint — keep key/prefix/column identical between them.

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

## Native printing (Android)

- `window.print()`/`iframe.print()` are silent no-ops in the WebView;
  `window.open` returns null (no multi-window support). All printing funnels
  through `cordova-plugin-printer` (vendored into
  `android/capacitor-cordova-android-plugins/.../printer/`) via
  `resources/js/native/print.js` — installed by `installNativePrintShim()` in
  `main.jsx`, which patches `Window.prototype.print`.
- **JS call-site rule**: URL documents (PDF/HTML endpoints) use
  `printUrl(url)` from `lib/printDoc.js` (fetches + hands base64/HTML to the
  plugin); page prints use `window.print()` → serialized via
  `printableHtmlFor()` — pages with large DOMs should expose the
  `thermal-receipt-print-root` id so only the print subtree is shipped
  (whole-SPA serialization is what OOM-killed the app originally).
- **Java rule**: every failure must invoke the `OnPrintFinishCallback`
  (`false`) — the JS promise awaits it, a swallowed failure hangs the caller
  invisibly. `Log.e("Printer", ...)` carries the real reason to logcat.
- No system print service (`getSystemService(PRINT_SERVICE)` null — common
  on stripped-down OEM ROMs) → `PrintManager.openExternally` writes the
  document to `cacheDir/print/` and fires `ACTION_VIEW`/`ACTION_SEND` through
  the existing `FileProvider` (`cache-path` in `file_paths.xml` covers it),
  so the user still gets the document in a PDF viewer/browser.
- JS-side: `printHtml`/`printUrlNative` alert once-per-session on failure
  (`nativePrintFailed`/`nativePrintUnavailable`) — never leave a print tap
  with zero user feedback.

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

## Employee self-service portal (`/api/self/*`)

- **Two identity gates.** Employee-keyed endpoints resolve
  `Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())`
  under the session-company scope — a record in another tenant is a
  404, never data. User-keyed endpoints (meetings, activities, badges,
  sales) keep the `assertEmployeeActiveIfExists` gate: an employee
  record that exists must be `active`, non-employee users (organizers,
  admins) are unaffected. `employees.status != 'active'` = FULL portal
  lockout (403 on every surface) even while `users.status` stays active.
- **Owned reads bypass the `'branch'` scope (SCOPE-002/004).** Every
  `/api/self/*` query pinned to the resolved employee / `Auth::id()`
  applies `withoutGlobalScope('branch')` — company scope stays; the
  ownership pin is strictly narrower than any branch slice, so history
  stamped under a previous `branch_id` (branch transfer) or a legacy
  NULL-branch `employees` row can't blackout its owner's data. The two
  cross-row reads stay scoped: `employees/search` (directory) and
  `api/self/customers/*` (shared masters pickers).
- **Activities/meetings are company-social rows (SCOPE-001).** All
  activity-domain models (`Activity`, `ActivityParticipant`,
  `ActivityFeedback`, `ActivityMedia`, `ActivityUserPoint`,
  `ActivityUserBadge`) return `branchScopeIncludesSharedRows()=true`
  and `branch_id` is stamped NULL — targeting lives in
  `target_audience` + attendee lists, never a branch stamp. Never write
  `session('current_branch_id')` onto these rows. Migration
  `2026_12_25_000000` backfilled existing rows.
- **Punches are a server-side state machine** — no double clock-in, no
  orphan clock-out/break-end, 60 s same-type debounce, refusal on
  approved-leave days, all inside `Employee::lockForUpdate()` in the
  company timezone. `CalculateAttendanceJob` dispatches post-commit.
- **Engagement points dedupe by event.** `activity_point_events`
  (`unique(user_id, activity_id, event)`) is written via
  `insertOrIgnore` before the `activity_user_points` upsert — every
  `awardPoints` call site passes its event key (`rsvp_attending`,
  `feedback`, `media`, `check_in`, `badge_award`); repeats no-op.
  Activity capacity consumes `1 + plus_ones` per attendee under a
  row lock; waitlist promotion (`promoteNextWaitlisted`) fits the
  first candidate that fits remaining seats.
- **Activity audience is enforced, not decorative:**
  `Activity::isAudienceMember` = existing participant row OR empty
  `target_audience.departments` OR `users.department_id` targeted —
  non-members 404 on list/show/RSVP/feedback/media (never confirms
  existence). `rsvp_deadline` 422s late RSVPs.
- **Portal media is moderated.** Self-service uploads land
  `is_approved=false`: invisible to other attendees, `GET
  api/activity-media/{m}/file` 404s for anyone but the uploader and
  `activities.manage` holders. Admins review via the activity media
  tab (`?include_pending=1` on the index + approve/delete).
- **Payload minimalism:** activity show ships counts + the caller's
  `my_participant` (own `ticket_hash` for the QR — never the roster's);
  meeting attendees serialize `id,name` only; payslip reads gate
  `status IN (approved, paid)`; `api/employees/search` mirrors the
  `api/users/search` permission gate and never ships `email`.
- **Corrections bound:** 90-day lookback, max 5 pending per employee,
  refused against closed (soft-deleted) payroll periods. Advance
  `requested_month` is bounded to the current + next-3 months.
- **Every list paginates** (`per_page` ≤ 200, `all` capped); every
  date/status filter is `date`/`in`-validated — array probes 422.
- **Picker resolves are open like their searches** —
  `api/leave-types/{id}/lookup` joined the `null`-permission lookup
  family (SCOPE-003; `MyLeave` resolves selected labels through it,
  never `show()` which requires `leave.view`).
- **`users.department_id` hygiene (SCOPE-005):** `UserController::update`
  clears the tag when the department's company leaves the user's
  accessible set — a stale foreign-company tag would silently
  mis-target activity audiences.
- **Regression suite:** `tests/Feature/HRMbot/PortalSecurityTest.php`
  (PORTAL-001…019 + SCOPE-001…005, 26 tests, two-tenant setup).

## Company / branch scoping (business / location model)

Multi-tenancy follows the UltimatePOS dual-level model:
`company_id` = `business_id` (tenant isolation) and
`branch_id` = `location_id` (branch access inside a company).

- **Session keys:** `current_company_id` and `current_branch_id`. Set via
  `POST api/companies/{id}/switch`, `POST api/branch/switch/{id}`,
  `POST api/branch/clear`. `EnforceUserScope` (web middleware) auto-seeds the
  company (active-only for non-superadmins), 403s suspended session
  companies (dropping the pointer only when a healthy tenant exists to
  land on), drops stale/cross-company branch selections, and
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
- `Page ... log sequence number N is in the future!` (space=0, i.e.
  ibdata1) — torn write from disk-full/power-loss where data pages got
  a higher LSN than the redo log checkpoint. NON-FATAL: InnoDB logs the
  error per page but still boots; fix the Aria/mysql.* failure that
  actually aborts startup. Verify with
  `mysqlcheck --check --all-databases`; if any table fails CHECK, go the
  dump→reinit→restore route below, otherwise the warnings are cosmetic
  and fade as the LSN advances. Full silencing requires reinit:
  `mysqldump --all-databases --routines --events` → stop → wipe
  `data\` (keep a copy) → `mysql_install_db` → restart → restore dump.
- NOTE: every-minute `backup:auto` runs mysqldump which hits
  `SHOW CREATE TABLE` on every table — a corrupt table means a
  crash loop. Disable `LaravelScheduler-Pay` during repair.
- Prevention: the 2026-12-01 crash was caused by C: hitting 0 bytes
  free mid-write (deploy staging fills htdocs, same volume as
  `mysql\data`). Keep disk headroom (`scripts\cleanup-disk.ps1`) and
  run MySQL as a Windows service (XAMPP panel → Svc checkbox, admin)
  so shutdowns are graceful instead of a hard kill.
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

  Scope: all `ast_*` models carry `BelongsToCompany`; `branch_id NULL`
  is the shared company-level row (default `includesSharedRows`).
  **Every write** runs `BranchScope::assertWritable` — on the submitted
  `branch_id` for creates AND on the bound subject's branch for
  update/destroy/allocate/send-to-maintenance/revoke/complete —
  so restricted holders can own branch-level assets but never touch
  company-level ones (AS1). `asset/api/settings` writes are
  `assertCanViewCompanyLevel` — prefixes + `create_expense_on_completion`
  are company config (AS2). `meta`'s branch list filters on
  `hasCompanyAccess`, never the raw `role` string (AS3). Docs:
  `docs/assets/`.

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
  (`acc_periods`), posting failures (`acc_posting_failures`), and
  account sub-types. Core code NEVER imports `PostingService`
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
  Payslip lifecycle is draft → approved → paid (+ cancelled): approve
  posts `payslip_accrual`, mark-paid posts `payslip_payment`,
  `return-to-draft` (approved only, `payslip.approve` + same generator≠
  approver SoD) voids the accrual via reversal and clears the
  approval-stamped `fx_rate`; cancel voids whichever journals exist.
  `tender.cash_unlinked` is deliberately UNSEEDED — CASH_UNLINKED tenders
  park in Suspense for the unlinked-payments queue; the key is in
  MAPPING_KEYS for tenants that want a dedicated account. Sale discounts
  post contra: `postSale` debits `discount_total +
  invoice_discount_amount` to 4300 Sales Discounts (`sale.discounts`)
  and credits 4100 at the pre-discount figure — net revenue identical,
  P&L shows gross less discounts. Purchase receipts post LANDED cost:
  `GoodsReceivedNoteController::receiptLineFinancials` is the single
  computation (shared by the pre-lock payment cap and the item writer)
  — billed net + exclusive line tax + the line's billed-value-weighted
  share of `invoice_discount_amount`/`order_tax_amount`/
  `shipping_charges` lands in `grn_items.net_unit_cost` (→ WAC, batch
  cost, COGS); the shares are stored per item for audit. A FIXED line
  discount is prorated by received ratio — it belongs to the ordered
  line once. `total_net_amount` therefore equals the payable slice and
  `PurchaseOrder::receivedMetricsForIds` applies the matching
  `grand_total/Σline_total` factor to `received_grand_total` — AP zeroes
  when the PO is paid and discounted POs can reach PAID.
  Manual journals are maker-checker (draft → approve); exact-match SoD
  codes: `journals.approve`, `journals.void`, `accounting.mappings`,
  `accounting.manage` (manage does NOT imply mappings). Routes under
  `accounting/api/*` with `accounting.permission:` middleware — it runs
  `superadmin.gating` `filterEnabled` first (package-excluded tenant
  403s even with stale grants or admin), then any-of + admin bypass.
  Frontend uses module `permissions.js` (`canImplied`/`canExact`,
  mirroring `User::hasPermission`) — same convention as CRM/Repair/
  Notifications. Statement reconciliation (`acc_recon_statements`/
  `acc_recon_lines`/`acc_recon_matches`, Odoo-style): paste-CSV or
  structured line import deduped by `import_hash`; each statement line
  is resolved by attaching a SET of posted journal lines (one bank
  movement ↔ many ledger payments via the matches pivot — a journal
  line is claimed once globally, UNIQUE-indexed, and claims are
  direction-checked: inflows take debits, outflows take credits) or
  by write-off, which drafts a journal through `LedgerService`
  (`source_type='recon_line'`, maker-checker applies, `unbook`
  discards it). Confirm requires `opening + Σlines = closing` AND
  every line resolved; booked lines can't be deleted while they own a
  journal (unbook/void first — same for deleting the statement);
  voiding a booked journal releases the claim on OPEN statements via
  `JournalController::releaseReconClaims` (confirmed statements keep
  the booked trail pointing at the voided journal).
  Reports (TB/P&L/BS/GL/ageing/cash-flow/
  recon) read posted journals only and honor BranchScope; ageing
  buckets AR from unpaid COMPLETED sales / AP from received POs in PHP
  for DB portability. Seeding per company via `AccountingSeeder` (chart,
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
  (force logout on in-scope sessions, tenant-alert ack/resolve — implies
  view). **IP ban/unban is superadmin-only**: enforcement is global and
  pre-auth (`BlockBannedIp` middleware), so a tenant grant must not place
  or lift platform-wide blocks (SM1 — cross-tenant DoS / self-lockout
  vector). Server-level alerts (`company_id NULL`) are readable by tenant
  viewers but mutable only by superadmin (SM2). Presence kills are
  branch-sliced for restricted managers (SM3). Blocklist `index` returns
  the box-wide list to all viewers but hides `company_name`/`created_by`
  attribution from tenants. Routes under `system-monitor/api/*` with
  `system_monitor.permission:` — the global `CheckPermission` map only
  inspects `api/*` so the module gates itself.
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
- `resources/js/modules/admin/systemUpdates.js` — add the matching
  user-facing entry (version, date, title, `New / Improved / Fixed /
  Security` highlights). This is what the sidebar's System Updates page
  renders — plain-language bullets, not the dev-level changelog detail.
  The newest entry also drives the "what's new" modal (`WhatsNewModal`):
  `api/login`/`api/user` carry `users.last_seen_update_version`, and
  whenever it differs from `SYSTEM_UPDATES[0].version` the modal pops
  over the dashboard/portal after sign-in — once per user per release,
  since dismissing it posts `api/system-updates/seen` and stamps the
  column. Skipped versions never show; only the latest published update
  is ever modal'd.
- Optionally `git tag v<versionName>` after committing.

Checklist for an APK release:

1. Bump `versionCode` + `versionName` in `android/app/build.gradle` and
   `version` in `package.json`.
2. Write the `CHANGELOG.md` entry.
3. `npm run cap:build` (build → placeholder → `cap sync`).
4. `cd android && gradlew assembleRelease` with `JAVA_HOME` set to the
   jbr-21 JDK (`C:\Users\USER\.jdks\jbr-21.0.11`).
5. Copy `app-release.apk` to `public/downloads/sehacore.apk`.
6. Commit + `git tag v<versionName>`.

The in-app update prompt consumes `public/app-version.json`
(`native/appUpdate.js` → `AppUpdatePrompt` over the dashboard after
sign-in): installed `versionCode` < manifest → "Update now" opens the
`apkUrl` in the system browser, "Update later" re-prompts next login;
`minVersionCode` above the installed build forces the update. The file
is regenerated by `build-deploy.ps1` from `package.json` + `build.gradle`
on every package — never edit it by hand, and NEVER ship a manifest
whose `versionCode` exceeds the APK actually in `public/downloads/`
(step 5 keeps them in lockstep; a stale APK under a bumped manifest
nags users to install a build that doesn't change anything).

The running app reports its own version: `getAppVersion()` in
`resources/js/native/appVersion.js` returns `versionName` on device
(@capacitor/app `getInfo()`) and the `package.json` version in browsers.
It powers the sidebar footer and the login page version badge.

## Documentation page (user guides)

The sidebar's Documentation item renders `DocumentationPage.jsx`, which
walks topics defined in `modules/admin/docs/documentationContent.js` —
one entry per screen: intro, per-section bullets, and annotated
screenshots imported from `docs/<topic>/`. To add or refresh a guide's
screenshots on a dev box:

1. `php scripts/seed-docs-demo.php` — creates the **Demo Pharmacy Ltd**
   company + `docs.demo@sehacore.test` user and writes
   `scripts/.docs-demo.json` (gitignored; contains the password).
   This is a real dev-DB tenant — delete it manually if unwanted; it is
   not seed data and never ships to production.
2. `node scripts/docs-screenshot.mjs` — drives the demo company through
   real API transactions (POs → GRNs with batches → sales), waits for
   populated widgets, and writes annotated PNGs (rose highlight around
   the explained section) into `resources/js/modules/admin/docs/pos/`.
   `--shots` skips transaction seeding when data already exists.
3. `node scripts/docs-screenshot-products.mjs` — annotated PNGs for the
   All Products listing (`/pos.products.all`) into
   `resources/js/modules/admin/docs/products/`. Uses the same demo
   manifest; no extra seeding needed. Row-action menus are opened via
   DOM `el.click()` inside `page.evaluate` — coordinate clicks are
   intercepted by the sticky table header/body and silently miss.
4. `php scripts/seed-docs-form-refs.php` — picker/reference rows for the
   demo company (brands, units, tax rates, attribute+values, warranty
   policies) so the Create Product form shows populated selects and a
   live 2×2 variant matrix. Idempotent.
5. `node scripts/docs-screenshot-create-product.mjs` — numbered-field
   PNGs for the Create Product form (`/pos.products.create`) into
   `resources/js/modules/admin/docs/create-product/` — one clip per
   FormSection, every field circled with a badge numbered 1–36. IMPORTANT:
   the SPA scrolls inside `<main class="overflow-y-auto">` (window.scrollY
   stays 0) — overlays must be `position:fixed` and clips measured in
   viewport coordinates; document-coordinate capture lands on the wrong
   region.
6. `node scripts/docs-screenshot-opening-stock.mjs` — numbered-field PNGs
   (badges 1–26) for the Opening Stock entry page into
   `resources/js/modules/admin/docs/opening-stock/`. Seeds a DRAFT +
   POSTED entry for Amoxicillin (id 5) first so Existing-entries chips and
   a populated table show; reaches the page via All Products → row
   Actions → Opening Stock. Gotchas: (a) the shared `DateChooser` has no
   aria-labels — navigate it via year header → year grid → month grid →
   day; (b) the app footer bar overlays the bottom ~48px of `<main>` —
   page-bottom elements (the action row) must be exposed by hiding the
   `footer` before clipping, or rings land on top of footer links; (c)
   scope modal annotation to `.fixed.inset-0.z-50` or `byText` matches the
   page's own identically-labeled buttons (e.g. Cancel).
7. `node scripts/docs-screenshot-print-labels.mjs` — numbered-field PNGs
   (badges 1–41) for Print Labels (`/pos.labels`, both tabs incl. the
   preset form) into `resources/js/modules/admin/docs/print-labels/`.
   Queues products via the `labels:queue` sessionStorage handoff before
   goto; needs ≥1 `label_settings` preset and product `barcode` values
   (seeded once via tinker for demo company 2). Gotchas: the Print tab's
   Preview section is the last element — <main> can't scroll it into view
   (and scrollTop can reset on re-render), so the script temporarily
   enlarges the viewport to 1440×1500 for that shot; tab clicks and the
   `tab`/`h2` finders must scope to `div.border-b nav` or the sidebar's
   own <nav> wins.
8. `node scripts/docs-screenshot-product-details.mjs` — numbered-field
   PNGs for the SEVEN product detail tabs into
   `resources/js/modules/admin/docs/product-details/` — Categories,
   Brands, Variations, Units, Warranties, Tax Rates get list/form/delete
   shots each (badges restart per page: 1–7 shared chrome, 8+ form
   fields); Import Products gets page + results shots (badges 1–13).
   Deep-links per tab (`/pos.products.category`, `.brand`, `.variation`,
   `.units`, `.warranty`, `.tax`, `.import`). Gotchas: (a) `waitRows`
   must require a REAL row (action button or expected cell text) —
   `tbody tr` alone matches skeleton rows and the Actions badge lands on
   an empty cell; (b) scope the toolbar finder to the page content —
   `input[type=search]`/`[placeholder*=Search]` unscoped matches the
   sidebar's "Search menu…" and its parentElement walk escapes to the app
   root; (c) two buttons can share a label ("Import Products" tab vs
   submit) — the `btn` finder supports `last: true` to pick the latter;
   (d) the Created-Products results table only renders after a REAL
   import (dry-run never populates `created_products`), so the script
   clicks the actual Import Products button on a fixture CSV, then
   cleans up via `tinker --execute` forceDelete — the API DELETE is a
   SOFT delete that leaves SKU/name on the unique index and breaks
   re-runs; (e) `scripts/.docs-import-products.csv` fixture rows must use
   collision-free names/SKUs (check `products` incl. trashed rows first).
9. `node scripts/docs-screenshot-sales.mjs` — numbered-field PNGs for the
   sales area into `resources/js/modules/admin/docs/sales/` — Sales tab
   (list, actions menu, payment modal, payment-records modal, delete),
   Create Sale (meta, lines, edit-item modal, discount/tax, shipping,
   notes/payment, summary), Drafts tab + Create Draft, Proforma tab +
   Create Proforma, Quotations + Create Quotation, Sales Returns tab +
   view + two-step create wizard — 33 shots, badges restart per page.
   It seeds a draft, quotation, proforma, and return via the real APIs
   when counts are 0 (idempotent; left in place as demo data). Gotchas:
   (a) wait for `main label` count on create forms — the product-search
   input can exist during "Loading sale form…" and raced the meta card;
   (b) modals animate in — annotate after ~1.5s or rings are measured
   mid-slide (offset/stretched); (c) CartTable's empty state renders a
   `tbody tr`, so count rows via `button[title*="Click to edit"]`
   instead; (d) `api/sales/search-products` returns `[]` on an empty
   search — pass a term; (e) `sales-returns` items require `condition`
   (RESALABLE/…) and `reason` is an enum; (f) 'Discount Value' in the
   Edit Item modal renders only when a non-NONE discount type is picked;
   (g) the Returns tab's "New Return" button is inside the embedded
   page, not the Sales header.
10. `node scripts/docs-screenshot-purchases.mjs` — numbered-field PNGs for
   the purchases area into `resources/js/modules/admin/docs/purchases/` —
   Purchase Orders tab (list, actions menu, quick-view modal, delete),
   View Purchase Order page, Create Purchase Order (meta, lines,
   discount/tax, shipping, notes/summary/footer), Receive Purchase GRN
   form (PO picker, receiving grid, from-PO terms, payment toggle +
   fields, summary), Completed Purchases tab (list, actions menu, add-
   payment modal, payment-records modal, quick-view modal, delete),
   Completed Purchase view page, GRN register + GRN detail — 25 shots.
   It seeds one ORDERED purchase order via the real API when none exists
   (idempotent; left in place as demo data — also powers the Receive row
   action and the GRN picker). Gotchas: (a) view pages have no "Cancel"
   button — badge the bottom `div.border-t` action row (`actionrow`
   kind), not the `footer` finder; (b) `payment_status` is a column key
   but NOT a query param on `api/purchase-orders` — fetch the completed
   set and filter `payment_status` client-side; (c) the receive form's
   Exp Date is a `DateChooser` button in the last `td` (placeholder
   'Required' only when the product is expiry-tracked — use
   `td:last-child button`, not an input placeholder selector); (d)
   purchases cart rows are inline inputs — count `tbody tr` rows
   containing `input, select`, the `title*="Click to edit"` convention
   is sales-form-only; (e) the GRN page (`pos.grns`) has no nav item —
   it is a deep-link-only page rendered by Dashboard.
11. `node scripts/docs-screenshot-ops.mjs` — numbered-field PNGs for six
   operations areas: `docs/stock-transfers/` (list, actions, receive /
   cancel / delete modals, view page, create form — 9), `docs/stock-
   adjustments/` (list, actions, post/delete confirms, view, create —
   8), `docs/expenses/` (KPIs, list, actions, add-payment + payment-
   records + cancel + reject modals, create form, view, categories tab —
   11), `docs/suppliers/` (list, actions, delete, 3-shot create form,
   import tab + results — 8), `docs/customers/` (same shape — 8), and
   `docs/recycle-bin/` (page, restore + permanent-delete modals,
   expenses type tab — 4) = 48 shots. It seeds via real APIs when
   missing: two branches (Wau/Bentiu via `POST /api/branches`), one
   draft + one in-transit stock transfer, expenses across the workflow,
   and a trashed customer/supplier/transfer (expense trashed via tinker
   — the model is `App\Models\POSbot\Expense`, and NO `DELETE
   /api/expenses` route exists by design; cancel-only). Gotchas:
   (a) `api/branches/search` always prepends a synthetic Head Office row
   `id=0` — never use it as a transfer destination (source=
   destination=0 silently 422s); (b) AsyncSelect opens on
   `input.focus()`/wrapper click — `el.click()` alone never opens the
   dropdown; (c) `addRowLabel` on the create-page `CartTable` is a DEAD
   prop (never rendered) — there is no "add row" button to find;
   (d) row-action menus are `div.absolute.right-0` panels, one open at a
   time — use an `ensureMenuOpen` toggle helper, not blind clicks;
   (e) Recycle Bin's page title is `h1` (every other list page is
   `h2`), its default tab is `sales` — click the wanted type tab AFTER
   tabs mount, and target the tab buttons (the whole page wrapper also
   text-matches); (f) the import submit button ("Import Suppliers" /
   "Import Customers") shares its text with the tab-strip button — pick
   the match AFTER the import tab is active; (g) SEVEN dead-action prop
   bugs were fixed while capturing — `DeleteConfirmation`/`Modal` were
   passed nothing/`open=` where the shared components require `isOpen`
   (stock-transfers list, stock-adjustments list + view, proformas,
   quotations, expense cancel/reject) — deletes/cancels silently did
   nothing; (h) the PWA service worker can serve a stale docs chunk
   right after `npm run build` — if a just-built guide's nav items are
   missing in a headless run, reload once / re-run; it self-heals.
12. `node scripts/docs-screenshot-reports.mjs` — numbered-field PNGs for
   the POS Reports guide: `docs/reports/rep-shell` (the 17-tab strip) +
   `<tab>-top` / `<tab>-bottom` per report = 36 shots, all seventeen
   tabs. It seeds two pos_registers (closed + open) via tinker when the
   table is empty. Gotchas: (a) `/pos.reports` lazy-mounts — wait for the
   tab-strip buttons before clicking, not a fixed sleep; (b) badge kinds
   are structural (pagetitle = h1 → h2 fallback, hdrctrl = strict sibling
   of the title row, filterstrip = the 'Filters' section incl. active-
   count badge `Filters2`, kpigrid/chartgrid by grid shape, subpills =
   the SECOND `div.border-b nav`, tablecard = first table's rounded
   card, pagination = the 'Showing' span INSIDE that same card);
   (c) P&L has NO heading — badge 1 is the datebar card; (d) bottom
   shots shrink EVERY 'Records per page' select to 5 first (native
   setter + change event) so pills+table+pagination fit the viewport;
   (e) Dead Stock filters are AsyncSelects inside the section-variant
   FilterDropdown — expand 'Filters' first, focus the labelled input,
   pick '30 Days' so demo rows appear; (f) badges that would collide at
   the same corner are auto-offset so every number stays readable;
   (g) registry/payment expected-cash and margin formulas live in
   `PosRegisterController::computeRegisterSummary` + the *ReportController
   classes under `app/Http/Controllers/POSbot/` — the docs bullets quote
   them verbatim.

Screenshots are captured in light mode against `https://localhost/pay`
(self-signed cert; puppeteer-core + installed Chrome/Edge). The highlight
renderer and per-section selectors live in `scripts/docs-screenshot.mjs`.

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

## Assistant notification inbox

- Core `notifications` / employee `portal_notifications` are the personal bell
  inbox, NOT the optional `notifications.center` sending/templates/logs module.
- `NotificationController::inboxQuery` is shared by page, badge, mutations and
  Assistant tools: recipient first, authoritative company column with legacy
  JSON fallback, then declared branch metadata against access/pin. Branchless
  legacy personal notices remain visible; no company context shows only global
  account notices. Laravel's polymorphic notification model is not a tenant model.
- Inbox listing/detail never mark read. Read/unread/all-read/delete require a
  preview plus one-time actor/company/branch/target/state-bound confirmation.
  Bulk read confirms a snapshot; security-alert deletion is always refused.
- Notification confirmation pointers live for ten minutes in actor/company cache
  keys so a later user reply can resolve them without exposing record text in the
  system prompt. Tokens minted during a turn cannot execute during that turn.
- `get_notification_guide` explains actual UI behavior, including its current
  paginated-JSON export limitation. Tool payloads allowlist displayed/event fields,
  reject unsafe links and explicitly flag message/item truncation.
- Verify: `php artisan test Modules/Assistant/Tests/Feature/AssistantModuleTest.php`,
  `php artisan test tests/Feature --filter="notification|bell"`, `npm run build`.