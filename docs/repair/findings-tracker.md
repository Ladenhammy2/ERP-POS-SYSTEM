# Repair Findings &amp; Gaps — Tracker

Every `Findings &amp; gaps` section from the module documentation,
collected for fix tracking. When an item is fixed: verify the behavior,
remove it from the source doc, regenerate that PDF and this tracker.

**Open: 0** · **Info: 4** (M3 lifecycle note, RP6–RP8 quirks) ·
**Resolved: 6** (RP1–RP5, M1/M2)

## Open

_None._

## Info

| # | Page | Finding |
|---|---|---|
| M3 | [module-lifecycle.md](module-lifecycle.md) | Page registry is build-time (`import.meta.glob`) — folder add/remove needs a rebuild; status-flag toggles are live |
| RP6 | [invoices.md](invoices.md) | Deposit quirks: oldest-first apply only; DEPOSIT payments outside core payment-method filters; `CASH_UNLINKED` server-side but absent from the billing UI; void restores at the movement's branch |
| RP7 | [catalog.md](catalog.md) | Brand/model uniqueness races 500 instead of 422 (app-check + unique index, no `TenantRule::unique`); models picker endpoint unpaginated |
| RP8 | [settings.md](settings.md) | 60 s lookup/status caches lag pickers; `imei-flags` GET readable by `job_sheets.manage` (masked); in-app "customer" notification targets the technician; status reorder is edit-only; `color` accepts CSS color words |

## Resolved

| # | Fix | Verified by |
|---|---|---|
| RP1 | `permissions={permissions}` forwarded into all four module `DataTable`s (job sheets, invoices, brands, models) — `export.view` holders now get the icons; the `repair.export` + masked-IMEI + `*_exported` audit path was already wired | `export requires permission masks imei and is audited` (server path); `npm run deploy:build` |
| RP2 + M1 + M2 | **M1** — `RequireRepairPermission` resolves the `superadmin.gating` binding every request and calls `filterEnabled([Repair], company_id)`; a package-excluded tenant gets `403 "The Repair module is not enabled for this company."` before the permission check — even for `admin` (gate precedes the `isAdmin` bypass) and even holding `repair.*` codes. **M2/RP2** — module-local `Resources/assets/js/permissions.js` (`canImplied`/`canExact`) mirrors `User::hasPermission`'s `repair.manage` implication + the backend `exact_match_permissions` list; every page/tab/site uses it — `repair.manage`-only holders now render nav + tabs (nav is the `['view','manage','repair.manage']` any-of array), and reveal/refund/void/archive no longer over-render for `.manage`. `isRepairManager` retained only for IMEI/serial *unmasking* — matching the exporter | `package excluded tenant cannot call repair api`, `package included tenant keeps access`; module suite green |
| RP3 | `rep_job_sheets.client_request_id` added (`unique(company_id)`); `POST job-sheets` runs `Idempotent::existing` → `Idempotent::run` + merge `Idempotent::attribute`, gated on `wasRecentlyCreated`; `JobSheetFormPage` sends the key via `useIdempotentSubmit` + `guard` re-entry lock. Replays return `200 {replayed:true}` with the original row — no duplicate ticket, no second audit | `job sheet create is idempotent`, `job sheet replay returns original row` |
| RP4 | `job_created` now logs inside the same `DB::transaction` as the create (a failed audit rolls the ticket back); `settings_updated`, `checklist_deleted`, `imei_flagged`, `imei_unflagged` wrapped in `DB::transaction` — every module audit is now fail-closed per #22 | `settings and status changes are audited`; module suite green |
| RP5 | New `GET repair/api/invoices/{sale}/print` (`repair.invoices.view`\|`manage`) — `assertRepairSale`-scoped (non-repair sales 404) then delegates to core `SaleController::pdf`; the row action calls it, so repair-only viewers print identical invoices without `sales.print` | `invoice print uses module permission not sales print` |
