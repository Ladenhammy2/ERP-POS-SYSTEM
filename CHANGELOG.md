# Changelog

All notable changes to the SEHA CORE application are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com);
versions follow the Android `versionName` / `versionCode` in
`android/app/build.gradle` (mirrored in `package.json`).

## [Unreleased]

### Security — upload hardening (phases 1–6)
- **Pipeline** (`App\Support\SecureUpload`): every upload now flows
  through byte-cap → extension allowlist → finfo magic-MIME + dangerous
  denylist → pixel cap → Intervention re-encode (EXIF/GPS stripped,
  polyglots destroyed) → optional malware scan → random-named private
  store. Rejections are generic 422s in Laravel's errors envelope.
- **Containment**: `public/{product-images,logos,letterheads}` retired —
  bytes moved to `storage/app/private` behind the authenticated,
  tenant-bound `/api/media/{folder}/{file}` gate; Apache 404s the old
  URLs before PHP boots. `uploads:migrate-public --apply` performs the
  one-time move + column rewrite.
- **Limits & abuse**: `throttle:upload` (10/min + 100/day, file-aware so
  plain JSON writes aren't counted) on every upload route;
  `sa_packages.storage_limit_mb` per-tenant byte quota (402
  `package_limit_reached`/`resource=storage`) backed by a `storage_files`
  ledger + `company_storage_usage` counter; `uploads:reconcile-storage`
  repairs drift nightly; files stored inside rolled-back transactions
  are unlinked.
- **Signed URLs**: every byte-serving attachment endpoint has a
  `signed`-middleware alternate (`*.signedDownload`/`signedFile`/
  `signedStream`/`signedProof`/`signedAttachment`) — expiring,
  integrity-bound links for tool/assistant use.
- **Remote-URL image field dropped**: `products.image` is written only
  by `image_file` through the pipeline — a pasted URL is ignored;
  `remove_image=true` on update explicitly clears the stored image.
- **HTTPS generation**: `URL::forceScheme('https')` whenever
  `config('app.force_https')` (defaults ON in production) — generated
  media/signed/mail links can never come out `http://` behind TLS
  termination.
- **GC + scanner**: `uploads:gc` (weekly 04:30 Sun) backfills ledger rows
  for live pre-ledger files and reaps unreferenced orphans past the age
  floor; `App\Support\UploadScanners\ClamAvScanner` wires clamd INSTREAM
  scanning via `UPLOAD_SCANNER` — fails closed on daemon outage.
- **Housekeeping**: `MySubscriptionController::uploadProof` migrated off
  its raw `->store()`; `DocumentController::destroy` deletes files
  post-commit; 28 duplicated branding methods collapsed into
  `App\Support\CompanyBranding`.

## [1.8.8] — versionCode 21

Full release — new APK ships (versionCode 20 → 21), so installed apps
update via the in-app prompt as well as page refresh.

### Added
- **Scientific calculator in the header** — a new `ScientificCalculator`
  popover sits between the date/time panel and the notification bell.
  Expression entry with a hand-rolled recursive-descent evaluator (no
  `eval`): correct precedence, right-associative `^`, unary minus,
  postfix `!`/`%`, implicit multiplication (`2π`, `(2)3`, `3sin(`),
  sin/cos/tan + inverses, ln/log/eˣ/|x|/√/x²/xʸ/1/x, π and e constants,
  a DEG/RAD toggle, a live result preview that auto-closes open parens,
  `=` chaining off the last answer, and full keyboard entry while open
  (Enter = equals, Backspace, Escape closes). The pad is `dir="ltr"` so
  it doesn't mirror under Arabic RTL; dark-mode styled. Exported from
  `@shared`; `Delete` (faDeleteLeft) added to the lucide→FontAwesome
  shim for the ⌫ key.

### Fixed
- **Product images broken on other devices** — `ProductController`
  stored `asset('product-images/…')`, baking the upload-time host
  (`http://localhost/pay/…`) into `products.image`; other computers and
  phones resolve `localhost` to themselves. Store/update now save the
  portable relative path, and a new `Product::localImageFilename()` +
  `image` accessor re-roots any local product-images path to the
  CURRENT request host at read time (healing legacy rows on the fly —
  no data migration). External URLs pass through; only files present on
  disk are rewritten. The update path compares raw attributes so the
  accessor can't be mistaken for an image change, and
  `deleteProductImageFile` accepts both storage forms.
- **Header dropdowns overflowed off the screen's right edge** — the
  `sm:end-0 sm:right-auto` combo put `right:auto` later in the
  stylesheet, overriding `inset-inline-end:0` so panels anchored to
  their static position and ran off-screen. Both the calculator and
  notification popovers now use `sm:start-auto sm:end-0` (pure logical
  properties — no physical-property conflict, mirrors correctly in RTL).
- **Dead footer links removed** — Privacy Policy / Terms of Service /
  Support were `href="#"` placeholders; the footer now shows just the
  copyright and the module version badge.

## [1.8.7] — versionCode 20

Full release — new APK ships (versionCode 19 → 20), so installed apps
update via the in-app prompt as well as page refresh.

### Changed
- **Opening Balances now accumulate instead of replacing** —
  `JournalController::openingBalances` switched `LedgerService::repost`
  for `post` and dropped the `source_id` sentinel, so every save from
  the Chart of Accounts modal posts a NEW journal and previously posted
  opening journals stay intact (saving cash no longer unwinds bank).
  A duplicate-account guard 422s any account that already has a posted
  `opening_balances` line — correcting a posted opening goes through a
  manual journal against Opening Balance Equity. `client_request_id` +
  `Idempotent::existing`/`Idempotent::run` added for retry safety
  (`useIdempotentSubmit` on the frontend sends it). The assistant's
  `post_opening_balances` preview now lists already-opened accounts and
  conflicts up front.

### Added
- **Payslip "Return to Draft"** — `POST api/payslips/{id}/return-to-draft`
  moves an `approved` payslip back to `draft`: the `payslip_accrual`
  journal is voided via `AccountingPoster::voidSource` (mirror reversal —
  the original stays `voided` and linked, so Payroll Expense / Payroll
  Payable / Tax Payable / Deductions Payable unwind with a preserved
  audit trail), the approval-stamped `fx_rate` is cleared so re-approval
  re-resolves the rate, and the same maker-checker SoD as approve applies
  (generator cannot un-approve their own payslip; `payslip.manage`
  bypasses). `paid` payslips are refused — Cancel remains the path once
  money moved. Row action + confirm dialog on the payslips table.

### Fixed
- **Document logos missing on several PDFs** — `logo_path` resolution
  standardized across 7 PDF controllers (Payslip, Quotation, Proforma,
  EmployeeSale, StockTransfer, StockAdjustment, Expense) on
  `loadBrandingAsset` + `normalizeBrandingAssetPath`; StockTransfer,
  StockAdjustment and Expense previously resolved against storage/app
  only so logos never rendered.
- **Sales Returns pages crashed with a ReferenceError** — missing
  `useT` imports added to `SalesReturnsPage` and
  `CreateSalesReturnPage`.
- **Guest sign-in prefetch logged a spurious 401** — unhandled-rejection
  noise on the guest `api/company/current` prefetch is suppressed while
  real consumers still see the rejection.

## [1.8.6] — versionCode 19

Full release — new APK ships (versionCode 18 → 19), so installed apps
update via the in-app prompt as well as page refresh.

### Added
- **KPI trend deltas on both dashboards** — `DashboardController::stats`
  and `PosDashboardController::buildStats` now measure each KPI over the
  immediately-preceding window of equal length (default month → last
  month, today → yesterday, explicit range → equal prior range) and
  return `deltas` percent changes. `KpiCard` renders them as colored
  up/down trends with a `goodWhenDown` flag (returns, credit, expenses
  color green when falling), plus colored icon chips matching the card's
  accent bar. A zero baseline yields `null` and the card hides the delta
  rather than showing an invented percentage.
- **Upcoming Meetings widget on the main dashboard** — lists the next 5
  meetings (type badge, date/time, organizer) with click-through to the
  meeting view; Leave Summary is now compact stat cards with a "View all"
  link to the Leave page.
- **Foreign-currency tender on the Create Sale form** — a payment
  currency picker (base + every configured secondary currency) lets the
  amount be entered in the tender currency and converts to base at the
  stored rate; the payment payload carries `currency_code` +
  `foreign_amount`, and change due displays in the tender currency.
  Same contract as the POS terminal checkout.

### Fixed
- **Duplicate same-type deduction/allowance assignments refused** — the
  `EmployeeDeduction`/`EmployeeAllowance` `saving` backstop still threw
  "already has an overlapping assignment" after the controller check was
  removed; both guards are gone so an employee can hold e.g. two
  installments of one category in overlapping windows (each produces its
  own payslip line). Assistant prompt, tool descriptions, tests and
  evaluation docs updated to match.
- **Draft/cancelled payslips were printable** — the Print row action,
  the detail-view Print button, and `api/payslips/{id}/pdf` (also the
  assistant's signed `payslip_pdf_link` target) are now gated on
  `approved`/`paid`; the endpoint 422s otherwise.
- **Meeting notification opened nothing** — dashboard notification
  clicks used page key `meeting.view`; corrected to `meetings.view`.
- **Foreign tender leaked into the next POS sale** — the terminal now
  resets tender currency/amount to base when checkout opens.

## [1.8.5] — versionCode 18

Full release — new APK ships (versionCode 16 → 18), so installed apps
update via the in-app prompt as well as page refresh. The shell's
baked-in server URL is `pos.hayatpharmassd.com` — an earlier build of
this release pointed at `sehacore.com` (a stale v1.7.1 deployment
without the Localization module), which hid the language switcher and
served the pre-1.8.0 codebase.

### Added
- **Shared `KpiCard` component** — the dashboard stat card (icon chip,
  label, formatted value, subtitle) is now a shared component
  (`components/shared/KpiCard.jsx`, exported from the shared barrel),
  replacing seven bespoke card implementations: Payslip, Allowance,
  Deduction, Leave, Salary Distribution, Weekly Plan and Stock
  Movement reports all render the same card now.
- **`useDateFormatter.toEndOfMonthInputValue()`** — new shared helper
  (`endOfMonthInputValue`) returning the last calendar day of the
  value's month **in the company timezone**, so report end-dates can
  default to month-end instead of today.
- **`DualCurrencyAccountingTest`** — feature suite pinning the
  dual-currency posting invariants (leg conversion, payable clearing,
  tender split) so regressions fail loudly.

### Changed
- **Accounting Reports default range covers the whole current month** —
  the reports `To` date and the `asOf` snapshot both default to the
  last day of the current month (was `new Date()` = today), so
  transactions dated later in the current month — e.g. a payslip
  whose `pay_date` is a few days ahead — are visible without widening
  the picker. Same fix on the Dead Stock report's `asOf`.
- **Dashboard payroll widgets are period-aware and currency-tagged** —
  `DashboardController::stats`/`payrollOverview` bucket by the
  requested period with qualified columns, return `payslips_count`,
  and tag multi-currency trend series; payroll processing and tax
  figures aggregate both currency legs at the stored fx rate.
- **Payslip report understands dual-currency payslips** —
  `PayslipReportController` reports gross/deductions/tax/net per
  currency slot (currency 1 + currency 2) across all five endpoints;
  `PayslipReportPage` shows a TotalsBanner breakdown instead of a
  silently-mixed single number.
- **Allowance & Deduction reports sum executed amounts** — both
  controllers report `executed_amounts` KPIs, bucket by the requested
  period, and tag series with their currency; the
  `backfill_assignment_company_ids` migration repairs historical
  allowance/deduction assignment rows missing `company_id`.

### Fixed
- **"The selected branch id is invalid" on a company with no
  branches** — `api/branches/search` prepends a pseudo Head-Office
  location (`id: 0`); the employee/department/opening-stock forms
  submit it, but `TenantRule::exists('branches')` rejected `0` as not
  a real row. New `BranchScope::normalizeBranchField()` converts `0` →
  `NULL` (company-level) before validation, gated by
  `assertCanViewCompanyLevel`; applied in `EmployeeController`,
  `DepartmentController` and `OpeningStockController` store+update.
- **Payslip approval fails closed on missing FX** — approving a
  payslip whose salary leg uses a currency with no configured
  exchange rate previously froze `fx_rate = 1.0` onto the payslip and
  the ledger booked the raw foreign amount as base currency (a USD
  500 + SSP 500,000 slip posted as USD 500,500). `approve()` now 422s
  ("exchange rate for X is not configured — set it before approving")
  and also blocks payslips carrying two distinct non-base legs, which
  a single `fx_rate` cannot describe.
- **Financial Integrity screen no longer flags legitimate zero-value
  sources** — `AccountingIntegrityController::sources()` mirrors each
  poster's zero-condition: payslip accruals require non-zero gross in
  either leg, payments require non-zero net or an advance-salary
  recovery, goods-received requires positive net, expenses a positive
  amount. The "unposted" rows that were actually zero-amount no-ops
  disappeared; real gaps still surface.
- **Payslip posting leg-2 detection** (`hasLeg2`) — previously keyed
  on gross_2/tax_2/deductions_2, so a payslip whose ONLY leg-2
  component was a deduction or tax (zero gross/tax/deduction totals
  on leg 2 itself) silently dropped leg 2 from the journal and posted
  a wrongly-balanced entry. Now detects ANY leg-2 amount
  (gross/tax/deductions/net) and an unbalanced journal still throws
  rather than posting garbage.
- **Legacy Payroll Journals — one-time repost command** —
  `php artisan accounting:repost-payroll` (optionally `--payslip=N` /
  `--company=C` / `--dry-run`) re-derives every payroll journal from
  payslip source data and replaces the old entries inside a
  transaction — idempotent, refreshes `entry_date` from `pay_date`,
  picks up the dual-currency and missing-accrual fixes above, and
  clears payroll Payable where a paid payslip had a dangling accrual.

## [1.8.4] — versionCode 16

Web-only release — no APK rebuild (versionCode unchanged; installed 1.8.x
apps update by page refresh, not the in-app prompt).

### Added
- **Shared Multi-Currency Exchange Rates:**
  - New `Exchange Rates (Multi-Currency)` management section in `General Settings` with live inverse rate computation and direct `AsyncSelect` currency search across all 166 system currencies.
  - New migration adding `exchange_rates` to `companies` table.
  - Global `CompanySettingsProvider` helpers (`exchangeRates`, `convertToBase`, `convertFromBase`, `convertCurrency`) with offline caching in IndexedDB.
- **Accurate Dual-Currency Payslip Accounting & Dual Payment Accounts:**
  - New migration adding `fx_rate` and `payment_account_id_2` to `payslips`.
  - `PostingService::postPayslipAccrual`: translates foreign salary legs into company functional base currency, posting full combined gross to `payroll.expense` and net to `payroll.payable`.
  - `PostingService::postPayslipPayment`: clears `payroll.payable` to 0.00 while supporting dual payment accounts (Leg 1 account + Leg 2 account).
  - Payslip "Mark as Paid" modal with individual account pickers for Currency 1 and Currency 2.
  - Currency-scoped advance salary recoveries in `PostingService::advanceRecoveryAmount()`.
- **POS & Sales Multi-Currency Tender:**
  - In `PosTerminalPage`, checkout modal adds payment currency toggle for secondary currencies (e.g. SSP) with live converted total due, tender amount input, and change preview in both currencies.
  - In `PaymentFormModal`, added currency selection and live conversion for invoice and purchase order payments.
- **HRM Employee Terminated Status:**
  - Migration adding `terminated` status to `employees` with `termination_date` and `termination_reason`.
  - Colored badges in Employee table (Active=green, Inactive=grey, Terminated=red) and filter option.
  - Active-only processing guards (422) across manual payslip creation, leave requests, shift assignments, allowances, deductions, and leave balances.

### Changed
- **Slimmer Sidebar:** Desktop width reduced 300px → 248px, collapsed rail 88px → 72px, mobile drawer 320px → 288px.
- **Responsive Landing Page:** Viewport-tiered scaling (81.25% on phones, 87.5% on tablets, 112.5% on laptops, 125% on desktop).
- **Currency Picker:** `CurrencyController::search` max limit increased to 250, and `lookup` resolves by either numeric ID or ISO code. `AsyncSelect` supports custom `valueKey="code"`.

### Fixed
- **Arabic Number Formatting:** Added missing `intlLocale` dependency to `useCurrencyFormatter`'s `useCallback` so numbers switch to Arabic digits immediately without requiring page reload.

## [1.8.3] — versionCode 16

Web-only release — no APK rebuild (versionCode unchanged; installed 1.8.x
apps update by page refresh, not the in-app prompt).

### Added
- `api/pos/dashboard` — single aggregate endpoint returning all eight
  dashboard widgets (stats, recent sales, recent purchases, monthly
  trend, reorder alerts, expiry alerts, top customers, top suppliers)
  in one payload.

### Changed
- **POS dashboard: 8 requests → 1.** `PosHomePage` consumes the aggregate
  endpoint — the page paints and every live-refresh tick costs a single
  call (was 8 calls per tick, ~32 req/min of the `throttle:api-read`
  120/min budget on its own). Backend: each endpoint refactored into a
  shared `build*` method with per-request schema/company caches, and the
  stats builder collapsed ~10 cloned sum/count queries per section into
  one conditional-aggregation pass; purchases reuse
  `PurchaseOrder::receivedMetricsForQuery` + one header query.
- **Faster boot.** `app.jsx` now prefetches `api/company/current` and
  `api/modules/enabled` in parallel with `api/user` (new
  `lib/bootPrefetch.js` shared-promise singleton consumed by
  `CompanySettingsProvider`), and the splash minimum dropped 3s → 1.5s.
- **Locale dictionary streams raw.** `lang/api/dictionary/{locale}`
  releases the session lock up front, then serves the JSON file
  byte-identically — no decode→encode round-trip or DB cache blob for a
  ~1.5MB payload, and the large transfer no longer serializes other
  same-session requests behind it.
- **Client-side dictionary caching** (`LocaleProvider`): in-memory map +
  in-flight dedup + localStorage snapshot so a reload paints the saved
  locale on the first frame instead of flashing English; silent
  background revalidation keeps the snapshot fresh; idle-prefetch of the
  other supported locales makes the first manual switch a cache hit;
  the two boot probes (`locales` + `locale` preference) now run in
  parallel. Persistence POSTs are fire-and-forget so a slow session-held
  write can't stall the visible switch.
- `enabledModules` singleton resets on `app:login` — a guest-boot 401
  result or the previous session/company's list can no longer leak into
  the next session.

## [1.8.2] — versionCode 16

### Changed
- **Android app now connects to `pos.hayatpharmassd.com`.** The Capacitor
  shell's baked-in server URL moved off `sehacore.com`; installs update
  via the in-app prompt, then read all data from the new host.

## [1.8.1] — versionCode 15

### Fixed
- **App boot crash — `ReferenceError: t is not defined`.** The 1.8.0
  localization sweep wrapped label literals inside module-scope constant
  objects/arrays with `t()`, which executes at module load where no `t`
  binding exists — a white screen on every page that shipped those
  constants (74 files across POS, HRM, portal and shared components).
  The constants now hold the raw English keys again; the shared
  consumers (`DataTable`, `FilterDropdown`, column filters) already
  translate string labels at render, and badge render sites that read
  `meta.label` directly got explicit `t()` wraps. Verified with an AST
  scope analysis — zero unbound `t()` references in the compiled bundle.

## [1.8.0] — versionCode 14

### Added
- **Full bilingual support — English / العربية.** New `Modules/Localization`
  module: per-user locale (persisted on the profile, guest sessions via the
  language switcher), `LocalesController` (`api/locales`, `api/locale`),
  and the `lang:extract` artisan command that scans every `t()`/`__()`/
  `trans()` call into the English-as-key dictionaries. Frontend plumbing:
  `LocaleProvider` + `useT()`/`t()`, standalone `translate.js` for
  non-React code, `WhatsNewModal`/system-updates feed integration.
  **Every surface is localized**: all 12 `Modules/*` (Accounting, Assets,
  Assistant, Backup, CRM, Labels, LoyaltyPromotions, Notifications,
  Repair, Superadmin, SystemMonitor, Localization), the entire core app —
  POS (posbot), HRM (hrmbot), employee portal, admin, settings, shared
  components — all `app/` PHP (JSON messages, export columns, console
  output, notification mail lines, exceptions), and every PDF/receipt/
  email blade (`{{ __('') }}`). `ar.json` ships ~11,000 Arabic entries,
  `en.json` ~10,400 keys; `lang:extract --missing=ar` reports 0.
- **Assistant tools across every module** — ~56 new tool domains with
  matching test suites: accounting admin (chart of accounts, sub-types,
  mappings, periods, opening balances), journals (draft → approve →
  void), payment accounts & transfers, reconciliation workbench, all
  financial reports, activities, adjustments, assets & custody,
  attendance, CRM campaigns/proposals/contacts/settings, batch-expiry
  reports and more — reads plus preview→`confirm_token` writes, each
  gated on the same permission codes as the pages. Rich payloads
  (tables, actions, flows, diagrams) are localized at the controller
  boundary (`localizeRichPayload`) so answers render in the user's
  language while stored metadata stays English.
- `find_person` universal people search for the assistant.
- Assistant user administration — create users and reset account
  passwords through the preview→`confirm_token` flow
  (`users/create-confirm`, `users/password-reset-confirm`).
- Assistant awareness of the loyalty↔accounting bridge and full
  accounting tool set.

### Changed
- ~700 files touched for i18n wrapping (English-as-key extraction
  source-of-truth); seeded plan pricing updated — Starter $15,
  Standard $30, Premium $45; assistant answer budget raised to
  `ASSISTANT_MAX_TOKENS` (default 4096, was a fixed 1500) so large
  tool-call arguments no longer truncate replies.

### Fixed
- Unbalanced journals on loyalty-redemption sales.
- Loyalty point redemption now shows on sale view pages.
- Stale company name in the sidebar after switching companies.
- Assistant runtime strings (chat errors, flow titles, table/action
  labels) now honor the active locale, including on reopened chats.

### Security
- Assistant read/write tools audited per module — HRM and POS assistant
  security audit reports (`HRM_MODULE_ASSISTANT_SECURITY_AUDIT.md`,
  `POS_MODULE_ASSISTANT_SECURITY_AUDIT.md`); every tool enforces the
  same company/branch scope and permission codes as its page.

## [1.7.1] — versionCode 13

### Fixed
- **Android self-update downloads actually start.** "Update now" in the
  update prompt used `window.open`, which is a silent no-op inside the
  Capacitor WebView — the modal closed and nothing downloaded, leaving no
  path to the new APK on devices that can't hard-refresh. It now hands
  the APK URL to `@capacitor/browser` (a Chrome Custom Tab) where
  Android's download → install flow takes over; a failed open keeps the
  modal up with the direct link instead of swallowing the error.
- **Company switch now refreshes company settings immediately.** The
  shared `CompanySettingsProvider` only fetched once at mount, so
  currency, decimal precision, symbol position, timezone and date/time
  formats kept the previous company's values until a reload — impossible
  on mobile. Switching companies now re-pulls `api/company/current`
  (which also re-mirrors the offline `boot:company` snapshot), so every
  `useCurrencyFormatter`/settings consumer renders the new company's
  formats without a refresh.

## [1.7.0] — versionCode 12

### Added
- **Customer Loyalty & Promotions engine** (`Modules/LoyaltyPromotions`).
  Multi-tier programs with earn multipliers; an append-only points
  ledger (earn / redeem / expire / refund-reversal / manual adjustment)
  where a balance is always a sum, never an edited field; FIFO redemption;
  scheduled expiry written as ledger rows; refund restoring both points
  directions. Six promotion types — discounts, BOGO, bundles, spend
  promos, happy hours and promo codes — with stacking/exclusive/time-window
  rules, code caps and bulk export. Deterministic PHP/JS pricing parity,
  golden-tested. Offline POS redeems against the synced catalog and
  flags anomalies for audit on revalidation. Back-office admin page
  (7 tabs) plus POS terminal integration — promo code box, points
  redemption modal, cart breakdown and receipt lines.
- **AI Assistant** (`Modules/Assistant`). Gemini-backed tool-calling
  scoped to the signed-in user's role and permissions, with audited
  tool runs and a discoverable tool catalog — loyalty lookups included.
- **17 public feature detail pages** on the landing site — one deep-dive
  per capability (assistant, inventory, purchases, expiry alerts, CRM,
  notifications, repairs, assets, HRM, platform, recycle bin, offline
  POS, backups, monitor, loyalty, labels, accounting). Hash-addressable
  (`#inventory`, `#loyalty`, …), each grounded in the real routes,
  models, permissions and limits of the module it describes.

### Changed
- **Landing site redesigned to plain text.** Feature grid, pillars,
  pricing, steps, about, contact and every detail page dropped card
  chrome for flat text sections — icons inline with titles, hairline
  separators on mobile, `STEP nn` labels instead of ghost numbers.
- **Mobile-first pass.** Thumb-sized tap targets, full-width stacked
  CTAs, tighter section padding and full-width tappable feature rows
  on phones.

### Fixed
- **PWA manifest paths** — icons, scope and start URL now resolve
  relative to the `/pay` mount instead of the domain root
  (`pwa-192.png` 404 on install).
- **Labels detail page rendered blank** — a stray out-of-scope variable
  in the mock crashed the overlay.
- CSP report URI and asset links pointed at the domain root instead of
  the mounted app path.

## [1.6.0] — versionCode 11

### Added
- **Mobile dashboard summary hero.** On screens below `lg` the POS
  dashboard opens with an edge-to-edge light-blue hero
  (`sky-400 → sky-500 → blue-600`, deeper blues in dark mode) that wraps
  the page title, the filter card and a "Today's Summary" 2×2 tile grid —
  Sales, Paid Sales, Credit Sales and Sale Return. Values come from the
  already-fetched `stats` payload (company currency + precision via the
  shared formatter, company date format) and follow the branch/date
  filters; the title flips to "Summary" with the range when a date range
  is applied. Desktop is pixel-identical to before — the wrapper resets
  at `lg` and the overview keeps the same four metrics on the shared
  `KpiCard` grid.
- **Dashboard-themed filter card.** `ContextFilterStrip` gains a `hero`
  prop: below `lg` the collapsible card becomes a frosted
  `bg-white/10` panel on the hero (white labels/dividers, themed
  AsyncSelect inputs and DateRangePicker button via their class-override
  props), and every element reverts to the stock classes at `lg`. Only
  the dashboard passes it — every other caller keeps the standard card.
- **Public landing page.** Web guests now land on a single-page
  marketing site (`resources/js/landing/`) — hero with real product
  screenshots, pillar cards, stats band, feature grid, store types,
  live pricing from `sa_packages` (`GET superadmin/api/packages/public`),
  a real contact form and a dark footer. Login/register/forgot all open
  the existing `Login` component in a full-screen overlay (new
  `initialMode` prop); reset/verification deep links auto-open it.
  The native shell skips the page and goes straight to Login.
- **Contact endpoint.** `POST superadmin/api/contact` validates the
  landing form (honeypot `website` field gets a fake success), is
  throttled per-IP (`contact.` limiter, 5/min), resolves the recipient
  from `SaSetting support_email` (fallback `mail.from.address`) and
  dispatches the queued `SendEmail` job. `GET superadmin/api/contact-info`
  exposes the public support email/phone beside the form.
- **In-app update prompt.** On sign-in (and session restore), native
  builds compare the installed `versionCode` (`App.getInfo().build`)
  against `public/app-version.json` — regenerated on every deploy by
  `build-deploy.ps1` from `package.json` + `build.gradle`, so the
  manifest can never disagree with the release being packaged. An
  outdated shell gets `AppUpdatePrompt`: "Update now" opens
  `downloads/sehacore.apk` in the system browser (same-keystore APK →
  in-place update), "Update later" dismisses until the next login.
  `minVersionCode` above the installed build makes the prompt
  mandatory — no Later, no overlay/back dismiss. Web and offline
  sessions are unaffected; the check fails closed.
- **Today-scoped purchase metrics.** `PosDashboardController::stats`
  returns `today_credit_purchases` (received value of orders with
  `balance_due > 0`), `today_paid_purchases` (`total_paid`) and
  `today_purchase_return` — scoped to the selected `date_from`/`date_to`
  or the company-timezone "today" like the existing `today_*` sales
  fields, with the same company + `BranchScope` filtering.

### Changed
- **Filter cards now collapse by default, system-wide.** Both
  `ContextFilterStrip` and `FilterDropdown variant="section"` initialize
  closed on every page — dashboard, all 24 POS report pages and ledger
  views — and still persist the user's choice per `storageKey`. The
  localStorage namespace moved `filters-section:` → `filters-open:`:
  the old key auto-wrote `'1'` on every mount, so every existing client
  had "open" saved and a flipped default under the same key could never
  take effect.
- **Dashboard KPI consolidation.** The all-time Net Sales / Credit
  Sales / Paid Sales cards and the standalone Purchases section were
  removed. The former purchases row now shows the today-scoped purchase
  metrics — Today's Purchases (with order count), Today's Paid
  Purchases, Today's Credit Purchases, Today's Purchase Return — with
  titles that drop the "Today's" prefix when a date range is active, and
  no section heading.
- **`activeCount` union fix in `ContextFilterStrip`.** `branch_id: 'all'`
  (the unfiltered union the strip emits on mount) no longer counts as an
  active filter — the badge only appears for real selections, and the
  `activeCount > 0` auto-open can no longer re-expand the collapsed card
  on mount. The `section` variant already excluded union values.

## [1.5.0] — versionCode 10

### Added
- **"What's new" login modal.** On the first successful sign-in after an
  update is published (the newest `systemUpdates.js` entry), the release
  notes pop over the dashboard/portal — same tone-chipped sections as
  the System Updates page. Dismissal posts `api/system-updates/seen`,
  stamping `users.last_seen_update_version` so each update shows exactly
  once per user; only the latest published update is ever modal'd.
- **POS report-page accent strips.** All 24 pages under
  `modules/posbot/reports` now carry the blue `h-1` top strip on every
  section card: 21 `overflow-hidden` section/tab containers get the
  clipped strip, and 76 padded cards (every chart/graph card, the P&L
  statement card, the report placeholder) get the negative-margin bleed
  strip (`-mt-{pad} -mx-{pad} rounded-t-xl`). The 67 DataTables nested
  inside those containers were flattened to `card={false}` — the wrapper
  now owns the single strip at the section's top edge instead of a
  floating strip mid-card (same convention as the dashboard and ledger
  views); standalone report tables keep card mode and their own strip.
- **DateRangePicker brand-teal restyle.** The last indigo surface moves
  to the brand palette: start/end day cells are solid `#00b4a0`,
  in-range cells use a `bg-[#00b4a0]/10` tint (teal-700 text light /
  teal-300 dark for legibility), preset rows and mobile preset chips
  hover the sidebar's `#e6fffb` wash, Apply is `#00b4a0` → `#009d8b`,
  and the trigger's Calendar icon is teal. The in-panel theme toggle is
  unchanged — it intentionally mirrors the app's `theme` key.
- **Filter-section card restyle.** The collapsible "Filters" cards —
  `ContextFilterStrip` (dashboards) and `FilterDropdown variant="section"`
  (page headers) — now match the app's section chrome: white/dark
  rounded-xl card with the blue `h-1` top strip (strip carries
  `rounded-t-xl`, no `overflow-hidden`, so the AsyncSelect popovers still
  escape). The Funnel icon and active-count badge move from off-palette
  indigo to the brand teal `#00b4a0`.
- **Sidebar active-item indicator.** The active nav entry keeps its teal
  wash and now also shows a rounded teal pill on its left edge
  (`before:` pseudo-element — no markup, no layout shift). Applies to
  leaf items, parent/child rows, the POS and HRM category headers, and
  the collapsed icon rail where the wash alone was hard to read.
- **KPI card semantic accent bar.** `KpiCard` now activates its `color`
  prop visually: a 4px bar down the left edge in the card's semantic
  colour (indigo/green/blue/purple/red/amber/teal/slate/cyan/orange),
  rendered in both loaded and loading-skeleton states. Applies
  system-wide — dashboard, reports, HRM analytics, portal.
- **Dashboard accent strips.** The POS dashboard's section cards (Top 5
  Customers/Suppliers, Recent Sales/Purchases, Reorder/Expiry alerts,
  Monthly Sales Trend) carry the same `h-1 bg-blue-500` top strip the
  shared `DataTable` card mode renders — the dashboard tables pass
  `card={false}` inside their own wrappers, so the strip lives on the
  wrappers.
- **POS terminal card-size selector.** A Small / Medium / Large segmented
  control sits at the right end of the category-chips row; the choice is a
  per-device preference persisted in `localStorage`
  (`pos_terminal_card_size`, default Medium — identical to the previous
  fixed layout). Small packs up to 12 columns for dense catalogs, Large
  drops to 2–6 with bigger type and image. Cards scale padding, name,
  price, and placeholder icon together; stock/expiry badges unchanged.
  Added `Grid2x2`/`Grid3x3`/`LayoutGrid` to the `lucideFaShim` export list
  (FontAwesome `faTableCellsLarge` / `faTableCells` / `faGrip`). The cart
  panel is now a fixed side-rail (`lg:w-[42rem] xl:w-[48rem]`) instead of
  `max-w-5xl`, leaving the grid a guaranteed share on every screen.
- **Product image file upload.** The create/edit product "Product Image URL"
  text field is now a file chooser with an inline thumbnail preview, a
  Change/Remove affordance, and a client-side guard (image MIME, ≤4MB).
  Uploads post as multipart `image_file` to `api/products` (edit uses POST
  + `_method=PUT` — PHP cannot parse multipart PUT); the backend validates
  `image|mimes:jpeg,jpg,png,webp,gif|max:4096`, stores under
  `public/product-images/` (hashed filename, same convention as company
  logos), and persists the `asset()` URL so `<img src>` consumers — All
  Products, POS terminal, product view, offline catalog — need no change.
  The remote-URL `image` field remains accepted for API/back-compat, and a
  file wins when both are sent. Edit without a new file preserves the
  stored image; replacing or explicitly clearing it unlinks the old file —
  only when it resolves under this install's own `product-images/` dir
  (basename + strict filename whitelist, so external URLs and foreign
  paths are never touched). Soft-deleted products keep their file for
  restore. Cross-company updates stay 404 via the scoped route binding.

### Fixed
- **Sidebar showed Home, POS, and POS Dashboard all active at once.** The
  "POS Dashboard" item shared the literal key `home` with the top-level
  "Home" entry (both render `PosHomePage`), so every `activeKey === 'home'`
  match lit both items — and the POS section header via `isPosActive`.
  POS Dashboard now has its own key `pos.home` rendering the same page:
  Home lights only on `home`, POS Dashboard only on `pos.home`, and the
  POS section header only when a real POS item is active. The terminal's
  onBack now lands on `pos.home` so the correct owner stays lit.
- **Receipt logos rendered left-aligned in the app.** Both receipt blades
  relied on `text-align: center` to center the logo — but the receipt
  HTML is injected into the SPA DOM (`thermal-receipt-print-root`) where
  Tailwind's preflight forces `img { display: block }`, defeating
  `text-align`. `.logo` (thermal) and `.co-logo` (payment voucher) now
  use `display: block; margin: 0 auto` — centered in standalone, DOM
  preview, and print-iframe contexts alike.
- **Mobile print preview never opened (invoices, packing slips, all
  documents).** The earlier anti-crash wrap made every native print
  failure a silent dead-end: `PrintManager.printAdapter()` caught the
  throw and never invoked the finish callback, so the JS promise hung
  forever — no crash, no preview, no message. Three more paths did the
  same: `getPrintService()` returning null on devices with no print
  service, `printPdf`'s bare `return` on a null stream, and the hidden
  print WebView when `onPageFinished` never fires. Now every failure
  invokes the JS callback (`false`), logs the real exception to logcat,
  and — when the device has no usable print path at all — the document
  is written to the app cache and opened externally via the existing
  FileProvider (`ACTION_VIEW`/`ACTION_SEND`) so users can still view,
  share, or print it from another app. The hidden WebView gets a 20s
  watchdog, and `resources/js/native/print.js` surfaces a once-per-
  session alert ("check Settings → Printing") whenever native print
  reports failure instead of failing invisibly.
- **Stale test fixtures after the credit/backdate hardening.** 41 tests
  across 13 files failed on the deliberately tightened policies, not real
  bugs: unpaid walk-in fixtures tripped `CreditPolicy::assertCanExtend`
  (completed sale with `balance_due` now requires a named customer), and
  incidental historical dates (`2026-08/09/10`) tripped
  `BackdatePolicy::assert` for non-admin actors before the register check
  under test could run. Fixtures now name a customer with no credit limit
  where unpaid credit is incidental, and incidental dates use `now()` so
  `register_required`, attribution, segregation and expiry assertions
  reach the check they mean to exercise. No production code changed;
  `tests/Feature/POSbot` + `Modules/Accounting/Tests/Feature` are fully
  green (568 tests).
- **Discounts invisible in the ledger + purchase AP never reconciled.**
  Sale journals netted both discount types inside the revenue credit
  (`grand_total − tax`), so nothing showed what discounts were granted;
  and the purchase side was worse — GRN `net_unit_cost` ignored the PO's
  invoice discount, order tax, shipping and even line tax, so
  `Dr Inventory / Cr AP` never equalled the payable slice while
  `received_grand_total` (the `balance_due`/PAID basis) summed only
  `line_total × ratio`. A discounted or taxed PO could never reach PAID
  and fully-paid POs left a phantom AP residue. Now: new 4300 "Sales
  Discounts" contra-revenue account + `sale.discounts` mapping — the
  sale journal debits `discount_total + invoice_discount_amount` there
  and credits 4100 at the pre-discount figure (net revenue unchanged,
  P&L shows gross less discounts). `GoodsReceivedNoteItem` gains
  `invoice_discount_share`/`order_tax_share`/`shipping_share`, and the
  shared `receiptLineFinancials` computes the landed cost (billed net +
  line tax + weighted share of header charges) that flows into
  `net_unit_cost`, WAC, batch cost and `total_net_amount` — so
  Σ GRN total_net == `received_grand_total` == the payable, and AP
  zeroes on full payment. A FIXED line discount is now prorated by
  received ratio instead of being applied in full on every partial
  receipt. `Modules/Accounting/Tests/Feature/DiscountLandedCostTest`
  pins all of it.
- **Invoice discount missing from every item-level report.** The discount
  is stored on the document header (`sales.invoice_discount_amount` /
  `purchase_orders.invoice_discount_amount`) but item aggregates summed
  `sale_items.net_base` / `discount_amount` — so a sale made with only an
  invoice discount showed zero discount in the sales report and its
  revenue/profit was overstated. New `App\Support\InvoiceDiscount` shares
  the header discount across items proportional to `net_base`/`net_cost`
  (same rule `SalesReturnService` uses for `invoice_discount_share`), and
  every consumer was updated: sales report KPI (`line_discounts` +
  `invoice_discounts`), sale details table + export (new Discount column
  + `total_discount`), by-product/category/brand/branch breakdowns,
  revenue/profit trend charts, product sale report (per-row
  `invoice_discount_share` column + aggregates), product report, product
  trend report, profit & loss (revenue, monthly and per-branch), purchase
  report + product purchase report (discounts/net_cost/line_total net of
  share, prorated by received ratio), and the Sales list page (new
  Discount column showing `discount_total + invoice_discount_amount`).
  Accounting journals were already correct (`grand_total − tax` nets the
  discount).
- **Quotation/proforma invoice discount and order tax were never saved.**
  Both create pages already computed an invoice-level discount and order
  tax into the displayed grand total, but `buildPayload` never sent them,
  the controllers never validated them, and the tables had no columns —
  so every saved document's `grand_total` silently ignored both, and
  `convertToSale`/`convertToQuotation`/`makeProforma` dropped the invoice
  discount entirely. New columns `invoice_discount_*` + `order_tax_*` on
  `quotations` and `proformas`; store/update validate, enforce the
  `PricingPolicy` discount cap on the document-level discount, compute
  `grand_total = Σ line_total − invoice_discount + order_tax`, and fall
  back to stored values when an edit omits the fields. Both `convertToSale`
  paths and both sale→document conversions now carry the fields through;
  view pages and PDFs show the breakdown, and the edit form restores the
  saved values.
- **`SaleController::update` orphaned receivables on omitted customer_id.**
  The write used `$validated['customer_id'] ?? null`, so an edit that did
  not resend the customer silently converted a credit sale into a
  walk-in (then hit the credit guard, or lost the receivable's owner).
  An omitted field now keeps the stored customer — an explicit `null`
  still clears deliberately — matching the stored-value fallback the
  STORE_CREDIT guard already used.

### Security
- **SA-01 — no more shipped superadmin credential.** The seeder no longer
  assigns `password` to `superadmin@pay.com`: it uses
  `SUPERADMIN_SEED_PASSWORD` when set, otherwise generates a random
  password printed once to the console. New `users.force_password_change`
  flag + `ForcePasswordChange` middleware API-lock a flagged account
  (every `*/api/*` path except user/logout/change-password/csrf/csp) until
  it rotates via `api/auth/change-password`, which clears the flag. A
  superadmin still holding the literal default is flagged at login and at
  reseed — no deploy step needed to pick up protection on existing
  installs. SPA renders a full-screen forced-change page
  (`app.jsx` → `ForcePasswordChangeScreen`).
- **SA-02 — pending checkouts can't shadow a live plan.** New
  `SubscriptionService::governingFor()` (latest NON-pending row) now backs
  `writable()`, `effectiveStatus()`, module filtering and package-limit
  checks: a pending upgrade no longer read-locks a paying tenant nor
  pre-grants the target package's module set/limits. `rejectPayment()`
  cancels the failed attempt's pending subscription so the prior plan
  resurfaces — except when it's the company's only row (cancelling would
  read as a legacy no-subscription install = unrestricted).
  `api/company/current` reports the governing package.
- **SA-03 — coupon redemption is atomic.** The old
  `isUsable()`-then-`increment()` pair was a TOCTOU: two racing checkouts
  could both consume a `max_uses=1` code, and a use burned the moment a
  pending payment was created — rejected or superseded attempts kept it.
  `SubscriptionService::consumeCoupon()` is a single conditional UPDATE
  inside the checkout transaction; `cancelPending()`/`releaseCoupon()`
  return the use when an attempt is rejected or superseded, so only a
  *standing* redemption counts. Coupon preview (`coupons/apply`) never
  consumes.
- **SA-04 — every console mutation is audited.** New
  `Modules\Superadmin\Support\SaAudit` writer; payment approve/reject,
  package/coupon/affiliate create+update+delete, commission mark-paid,
  settings update, and communicator sends now write `audit_logs` rows
  (actor, subject, old/new values, IP, UA). Payment reviews audit inside
  their row-lock transaction so action and trail can't diverge; broadcast
  rows record subject + recipient scope, never bodies or addresses.
- **SA-05 — sensitive writes need a fresh password.** Every mutating
  `superadmin` route now carries `password.confirm`: the session needs an
  `auth.password_confirmed_at` marker fresher than `AUTH_PASSWORD_TIMEOUT`
  (new env, default 300s). `api/auth/verify-password` mints the marker
  (throttled, failures audited, success audited) — login itself does NOT
  grant it. A 423 answers missing/stale markers; the SPA's axios
  interceptor (`lib/passwordConfirm.js`) raises the global
  `PasswordConfirmGate` modal, shares one confirmation across a burst of
  423s, and replays the original request transparently. Non-superadmins
  still 403 before the confirm check.
- **SA-06 — CSP enforced in production.** `.env.production` now sets
  `CSP_ENFORCE=true` (was Report-Only); the policy is `'self'` everywhere
  with `object-src 'none'`/`base-uri`/`frame-ancestors`, Vite-hot loosening
  confined to dev, and `report-uri /api/csp-report` keeps collecting even
  under enforcement.
- **SA-07 — console state guards.** Deleting a redeemed coupon is refused
  (deactivate instead — `used_count`/ledger history); suspend/activate
  refuse no-op transitions instead of minting fake audit rows; package
  assignment refuses while a payment review is pending;
  `commissions/{id}/pay` row-locks and 422s a non-pending commission so a
  double-click can't pay twice.
- **SA-08 — one redemption per company per coupon.** New
  `sa_coupon_redemptions` ledger (`unique(coupon_id, company_id)`, bound
  to the subscription) written inside `consumeCoupon` — a tenant can't
  re-enter the same code next billing cycle, and a released redemption
  (reject/supersede) frees the company to retry. Preview warns early.
- **SA-09 — bulk mail rate-limited.** `communicator/send` is throttled
  10/min per operator on top of `password.confirm` — a hijacked or
  careless session can't turn the console into a spam relay.
- **SA-10 — all console inputs bounded.** Package `price`/limits/
  `sort_order`, coupon `amount`/`max_uses`/`expires_at` (must be future,
  ≤20y), `assign-package` `ends_at` (not past, ≤50y) now carry hard
  bounds — no negative, overflow, or absurd-precision values reach the
  schema; `commission_rate` was already `0–100`, and upload fields keep
  their mime/size caps.
- **SA-11 — payment-proof garbage collection.** `uploadProof` deletes
  the replaced file; proofs stream with `Content-Security-Policy:
  sandbox` + `nosniff` (uploaded content can't script the app origin);
  new daily `superadmin:purge-payment-proofs` clears rejected-payment
  proofs past a retention window (`--days=90`, keyed on `updated_at` so
  never-reviewed superseded rows expire too) and sweeps files no row
  references. Approved-payment proofs are kept forever — they're the
  audit trail for money received.
- **SA-12 — package limits cover every creation path.** `SubscriptionGate::
  limitHeadroom()` exposes remaining slots (NULL = uncapped);
  `EnforceSubscription::LIMIT_ROUTES` is now regex-matched and also
  covers `api/products/import` plus quotation/proforma `convert`
  endpoints that mint invoices without touching `api/sales`. Offline
  sync replays bypass middleware entirely (direct controller dispatch),
  so `OfflineSyncController` bounds each `sale` item against invoice
  headroom and decrements per synced sale — a capped tenant's queued
  offline sales fail per-item instead of silently minting over-limit
  invoices; `ProductImportController` rejects a bulk file larger than
  the plan's remaining product slots.
- **Final sweep fixes.** `impersonation_ended` audit rows no longer
  fabricate `company_id = 1` when no tenant resolves (platform-level
  NULL instead); `SendEmail` declares `tries = 3`/`backoff = 60` so a
  dead mailer can't hold a communicator blast hostage forever.
- **NTF-01 — notification gateway SSRF closed end-to-end.** The old
  save-time check only inspected the URL *string* — DNS resolved at
  REQUEST time (decimal/hex IP literals, `*.nip.io` metadata names,
  rebound hostnames all passed) and Guzzle followed redirects into
  whatever it approved. New `Support\SafeGatewayUrl` resolves the host
  (A + AAAA, IPv4-mapped IPv6 unwrapped, `localhost` named explicitly)
  and aborts on link-local/metadata space — `169.254.0.0/16`,
  `0.0.0.0/8`, `100.100.100.200`, `metadata.google.internal` — while
  still allowing RFC1918/LAN gateways over http and requiring https for
  anything public or unresolvable. `SmsChannel`/`WhatsAppChannel` re-run
  it at SEND time and disable redirects (`withoutRedirecting`), so a
  post-save DNS flip can't slide through; `EmailChannel` applies the
  same resolved-host check to `smtp_config.host`; `SettingController`
  validates save-time for early errors. The `encryption=none` SMTP rule
  now requires *proven* private resolution (not just a private-looking
  hostname).
- **NTF-02 — secret masking is structure-aware.** Key-name regex alone
  let credentials stored as `extra_params.sig`/`.hmac`/`.pass` reach
  `GET settings` and `audit_logs.new_values` in clear. New
  `Support\SecretMasker` masks EVERY leaf inside `headers`/`extra_params`
  (opaque credential maps) plus a widened key list (`sig|hmac|pass|pwd|
  private|cert|salt|bearer|jwt|pin|seed`); `NtfSetting::masked()` and
  `NtfAudit::maskSecrets()` both delegate — `••••••••` echoes restore on
  save as before, audit rows write `***`.
- **NTF-03 — JSON-shaped gateway errors are scrubbed.** The error
  excerpt regex needed a bare `=`/`:`/space after the keyword, so
  `{"token":"sk-…"}` replies persisted secrets verbatim into
  `ntf_logs.error_message`. New `Support\ErrorScrubber` matches
  quoted/whitespace separators (`"key" : "value"`, `'key':`) and all
  three copies (`DispatchService::scrubError`, `SmsChannel::excerpt`,
  `WhatsAppChannel::excerpt`) delegate to it.
- **NTF-04 — one delivery claimant per log row.** `DispatchService::
  deliver()` now claims `queued → sending` with an atomic conditional
  update before touching a channel — a resend racing the original job,
  or two resends, can never double-deliver the same message.
  `resend()` refuses in-flight rows (`queued`/`sending`), the job's
  `failed()` marks crashed `sending` rows `failed` (no stuck state), and
  the log viewer gains a `Sending` status chip.
- **NTF-05 — test emails go to self only.** `settings/test-email` used to
  let any admin hit an arbitrary address through the tenant's configured
  gateway and sender identity — a bounded phishing relay. Only a
  superadmin may test against a foreign address now; tenant users
  (admins included) can only receive the test at their own email.
- **NTF-06 — system-mail sender domain pinned.** `email_from_address`
  on the PLATFORM mailer (system mode, or custom mode without an SMTP
  host) must share `mail.from.address`'s domain — a tenant can no longer
  send `ceo@someone-else.com` with the app's sender reputation. Custom
  mode with a configured host stays unrestricted (the tenant's own
  relay). The effective-mailer check also catches flipping to
  system/custom-no-host while a foreign sender sits in storage.
- **NTF-07 — PDF branding is folder-confined.** `DocumentPdf::asset()`
  now rejects `..` segments, requires the path to live under the
  designated `logos`/`letterheads` folder, and verifies containment via
  `realpath` under both `public/` and `storage/app/public/` roots — a
  crafted `logo_path` can no longer smuggle arbitrary files into
  outbound PDFs (latent; upload handlers already server-mint paths).
- **NTF-08 — notification writes need a fresh password.** `password.confirm`
  now guards `PUT templates/{trigger}`, `PUT settings`,
  `POST settings/test-email`, `POST send`, and `POST logs/{log}/resend`
  — the gateway-redirect and send-capable actions. The app-wide 423
  interceptor raises the re-auth modal and retries automatically.
- **NTF-09 — `{batches_table}` renders in expiry-alert emails.** Added to
  `TagParser::RAW_HTML_TAGS` (cells are `e()`-escaped upstream) — the
  seeded `expiry_alert` body no longer ships literal `&lt;table&gt;`
  markup to recipients.
- **NTF-10/11 — small correctness + least-privilege.** `restoreMasked`
  now matches the exact 8-bullet sentinel (a credential literally set to
  bullets stores as itself); `GET settings` only returns the
  `internal_users` directory to `notifications.manage` holders/admins —
  view-tier gets an empty list.

## [1.4.2] — versionCode 9

### Fixed
- App closed instantly when tapping **Print** in the thermal receipt
  preview (and could still die on other page prints): the native print
  shim serialized the **entire app DOM** — POS product grid, every
  modal, the preview itself — into one multi-megabyte string across
  the Cordova bridge, which the plugin's second hidden WebView then
  re-parsed; the memory spike let Android kill the process before the
  system print sheet could ever open. The shim now builds the smallest
  printable document instead: when a marked print root exists
  (`#thermal-receipt-print-root`, as rendered by the receipt modal) it
  sends just that subtree plus the page's `<style>` blocks; other pages
  keep whole-document behaviour.
- Native print failures can no longer take the app down at all —
  `cordova-plugin-printer`'s `Printer.execute` now builds
  `PrintManager` on `cordova.getActivity()` (guaranteed `Activity`, so
  the plugin's `(Activity) context` casts can't throw) and wraps the
  whole `pm.print(...)` dispatch in try/catch that reports
  `completed=false`; `PrintManager.printAdapter` also guards the
  `PrintManager.print()` call itself, covering PDF, HTML-WebView and
  image paths uniformly. Worst case now degrades to a silent no-print
  instead of a process kill.

## [1.4.1] — versionCode 8

### Fixed
- App closed instantly when printing invoices and every other PDF
  document — `cordova-plugin-printer`'s `printPdf` invoked Android
  `PrintManager.print()` on the Cordova exec thread; it is now posted to
  the UI thread like `printWebView` already was (HTML receipts never
  crashed because that path was already main-threaded).

## [1.4.0] — versionCode 7

### Added
- Native document printing via `cordova-plugin-printer` — documents are
  handed to Android `PrintManager`; invoices, receipts, delivery notes,
  packing slips, proformas, quotations, sales returns, stock
  adjustments/transfers, payment receipts, payslips, and table exports
  all print from inside the app.
- `native/print.js` — `installNativePrintShim` patches
  `Window.prototype.print` on native so every existing
  `window.print()`, `iframe.contentWindow.print()`, and popup
  `win.print()` prints that window's own document through the plugin;
  `@media print` styles still apply.
- `lib/printDoc.js` `printUrl(url, jobName)` — fetches server document
  endpoints directly (WebViews cannot render PDFs in iframes — the root
  cause of documents "not populating"), detects PDF vs HTML by magic
  bytes, and hands `base64://…` or markup to the plugin; browsers keep
  the original hidden-iframe flow.
- Popup-print fallbacks in `DataTable` print export and `PayslipView` —
  `window.open('')` returns null in a WebView, so the same markup now
  routes to the native bridge.
- "Update the app" alert when printing is invoked on a build without the
  plugin bundled.
- User-facing alert when a document cannot be fetched for printing.

### Changed
- `cordova-plugin-printer` sources patched to AndroidX
  (`androidx.annotation.*`, `androidx.print.PrintHelper`,
  `androidx.print:print:1.0.0` framework dep) — the plugin predates
  AndroidX but Capacitor 8 builds are AndroidX-only.
- `android.enableJetifier=true` for the plugin's legacy support deps.
- Thermal receipt preview: printer machine pinned to the top of the
  screen (paper feeds downward instead of re-centering), white dialog
  chrome removed, long receipts scrollable inside the strip, machine
  body widened to overhang the roll like a real printer.

## [1.3.2] — versionCode 6

### Added
- Branded notification small icon (`ic_stat_notify` in all densities) —
  the shade glyph now shows the hexagon logo silhouette tinted on the
  brand indigo circle instead of the crushed launcher icon.
- FCM manifest defaults (`default_notification_icon`,
  `default_notification_color`) plus `icon`/`color` in the HTTP v1
  `android.notification` payload.
- `scripts/gen-notify-icons.php` — regenerates the notification glyph
  from `public/app-logo.png` (hexagon → white silhouette, inner artwork
  knocked out transparent).

## [1.3.1] — versionCode 5

### Changed
- New application icon (dark hexagon with silver bars + gold dot):
  regenerated all launcher densities, adaptive-icon foreground
  (transparent, inside the mask safe zone), native splash artwork, and
  `public/app-logo.png`.
- Boot splash minimum display time raised to 3 seconds.

## [1.3.0] — versionCode 4

### Added
- Branded boot splash screen (app name, logo, animated loading bar) shown
  on every cold start, fading into the login page or dashboard.
- `@capacitor/splash-screen` — the native launch splash now stays up until
  the branded splash is painted; no gap between them.
- Page chunks (Dashboard, Employee Portal, register) preload during the
  splash so content appears instantly.
- Mobile drawer redesign: 84vw width with rounded edge, user profile
  header (avatar, name, email), swipe-left-to-close, blurred backdrop,
  safe-area padding, larger touch targets.
- Hardware/gesture back closes overlays first (drawer and all shared
  modals, LIFO) via `registerBackInterceptor`.
- Live app version displayed in the sidebar footer (replaces hardcoded
  `v2.0`) and bottom-right of the login page.
- `CHANGELOG.md` and release procedure for version tracking.

### Fixed
- Dark screen flash on Android 12+ cold start — `windowSplashScreenBackground`
  pinned to white, WebView `backgroundColor` set.
- Double "Loading…" flash after the splash (chunk preloading).
- Sidebar drawer could open icon-only at 88px on mobile when the desktop
  collapsed state leaked through — `collapsed` is now desktop-only.

### Removed
- Social-login buttons from the login page (Google, Facebook, GitHub,
  LinkedIn) — they were non-functional placeholders.

## [1.2.0] — versionCode 3

### Added
- `@capacitor/app` hardware back handler: back button / back swipe gesture
  navigates within the app via `history.back()`; exits only at the root.

## [1.1.0] — versionCode 2

### Added
- Full mobile-responsive redesign across all pages:
  - `DataTable` card mode on phones (rows → cards)
  - `MobileTabBar` bottom navigation (Home · Sales · POS · Purchases · Menu)
  - Bottom-sheet modals, compact pagination, mobile filter dropdowns
  - `CartTable` card-mode line items (qty/tax fields fully visible)
  - Mobile-friendly charts, KPI cards with auto-fit one-line values
  - Date pickers as full-width bottom sheets on phones
- `@capacitor/keyboard` (inputs stay above the keyboard) and
  `@capacitor/status-bar` (header-matched status bar) native plugins.
- In-app back arrow in the shared header on all non-root pages.

### Fixed
- Column-visibility dropdown clipped off-screen on mobile.
- Notification bell dropdown clipped on narrow screens.
- Form sections squeezed into half-width columns (FormSection only-child
  now spans full width).
- Mobile drawer overlapped by the tab bar — bar now hides while open.

## [1.0.0] — versionCode 1

### Added
- Initial release: Laravel + React POS & business-management platform in a
  Capacitor Android shell loading `https://sehacore.com`.
- Firebase Cloud Messaging push notifications (`@capacitor/push-notifications`,
  `sehacore_alerts` channel).
- Signed release APK distributed via `/downloads/sehacore.apk`.
