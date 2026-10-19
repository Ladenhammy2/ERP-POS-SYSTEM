# Notifications — Findings Tracker

Canonical tracker for the Notification Center module + core inbox. Detailed
context lives in each page doc's *Findings & gaps* section.

## Open findings

_None — all findings resolved._

## Informational notes

| ID | Area | Note |
|---|---|---|
| N6 | auditing | `NtfAudit` swallows audit failures (try/catch) and module writes aren't transaction-scoped with their audit rows — a deliberate departure from the #22 fail-closed convention ("auditing must never break the operation"), since these are config/message paths, not financial writes. |
| N7 | schedules | `daily_summary_time` stores `H:i` but only the **hour** is compared — `21:45` fires at the first hourly tick of hour 21. |
| N10 | inbox scoping | The bell inbox is user-global, not company-scoped — multi-company users see all tenants' alerts in one list. By design (follows the person); noted for multi-tenant privacy awareness. |
| N12 | money format | `TagParser::money` formats `number_format(…, 2)` — fixed 2dp regardless of company `default_currency_precision`. Scheduled-report extras pre-format at company precision, so it only bites on document-trigger bodies in >2dp currencies. |
| N13 | `_test` rows | Test emails write `template_for='_test'` log rows — appear in the delivery log and export; harmless, not part of the catalog. |

## Resolved

| ID | Severity | Summary | Fix |
|---|---|---|---|
| **N1** | medium | `RequireNotificationPermission` ignored `superadmin.gating` — package-excluded tenants with stale grants could call the API | Middleware now calls `filterEnabled` before the permission check — excluded tenant 403s even for admins. Tests: `package_excluded_tenant_cannot_call_notifications_api`, `package_included_tenant_keeps_access`. |
| **N2** | medium | Literal `includes('notifications.center'/'logs')` on tabs + nav — `notifications.manage`-only holders had full API access but zero UI | New `permissions.js` (`canImplied`/`canExact` mirroring `User::hasPermission`); tab filter + `canManage` on all three pages use `canImplied`; nav takes any-of `['center','manage','logs']`. |
| **N3** | low | `LogsPage` `exportable` without `permissions` — export icons never rendered | `permissions={permissions}` forwarded to `DataTable`; `export.view` holders get icons, server `maybeExport` + `data_export` audit engage. |
| **N4** | medium | `security_delivery_failed` re-fires `security_alert` — all-channels-broken meant a self-sustaining alert loop | `SecurityAlertMap::dispatch` dedupes re-alerts: audit row still written every failure, but re-dispatch only once per company + trigger per 60 min (`DELIVERY_FAILURE_ALERT_COOLDOWN_MINUTES`). Tests: `delivery_failure_realert_dedupes_within_cooldown`, `delivery_failure_of_a_different_trigger_still_alerts`. |
| **N5** | low | `purchase_return` trigger seeded/editable but dormant — no table, model, controller, or call site exists | Removed from `TRIGGERS`, `TRIGGER_DOCUMENTS`, `availableTags`, and seeder defaults — 12-trigger catalog. Existing seeded rows stay inert in the DB. |
| **N8** | info→fixed | `push` missing from `LogsPage` channel filter/labels | Added to `CHANNEL_OPTIONS` + `CHANNEL_LABELS`. |
| **N9** | info→fixed | Send modal rendered override fields editable for non-override users (any edit 403d) | Modal takes `canOverride`; recipient/subject/body inputs `disabled` without it. `SalesPage` passes `permissions.includes('notifications.override')` — literal, correct for an exact-match code. |
| **N11** | low | Security-alert delete 422 surfaced as generic toast | Catch now renders `e.response.data.message` — the audit-trail explanation reaches the user. |

## Status

**Open: 0** · **Info: 5** (N6, N7, N10, N12, N13) · **Resolved: 8**

Regression suite: `Modules/Notifications/Tests/Feature` — **57 tests**,
including the four new package-gating + dedupe cases.
