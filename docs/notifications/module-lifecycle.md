# Module Lifecycle — Plug-In / Plug-Out

How `Modules/Notifications` attaches to and detaches from the application.
The module owns everything messaging-related **except** the per-user inbox
(`notifications` table + `/api/notifications/*` + bell UI), which is core and
works standalone (meeting reminders, any future core writes).

## Manifest & registration

- `Modules/Notifications/module.json` — name `Notifications`, alias
  `notifications`, title **"Notification Center"**, provider
  `Modules\Notifications\Providers\NotificationsServiceProvider`.
- `modules_statuses.json` → `"Notifications": true`. `Modules::enabled()`
  filters; `ModuleServiceProvider` registers only enabled providers.
- Provider `register()` binds the **`notifications.dispatcher` singleton**
  (`DispatchService`) and merges `notifications` config
  (`log_body_retention_days` = `NTF_LOG_BODY_RETENTION_DAYS` default **365**,
  `fcm.credentials` = `FCM_CREDENTIALS` default
  `storage/app/private/firebase-service-account.json`,
  `fcm.android_channel` = `FCM_ANDROID_CHANNEL` default `sehacore_alerts`).
- Provider `boot()` loads module migrations, `Routes/web.php`, aliases the
  `notification.permission` middleware, registers 4 console commands
  (console only), and schedules 4 commands via `callAfterResolving(Schedule)`
  — so the schedule entries exist only while the module does.

## The dispatcher contract (how core stays module-free)

Core never imports `DispatchService` — it calls
`app(App\Support\NotificationDispatcher)::trigger($key, $model, $extra)` /
`triggerSystem($key, $companyId, $extra)`. The shim resolves the
`notifications.dispatcher` binding; **unbound ⇒ every call returns null** —
sales, payments, returns, security alerts all keep working with the module
uninstalled. `available()` lets callers check.

| Core/module call site | Trigger | Where |
|---|---|---|
| `SaleController::store` | `new_sale` | sale completed |
| `SaleController::update` | `completed_sale_edited` | COMPLETED sale edited (extra: reason, previous/new totals, editor) |
| `SalePaymentController::store` | `sale_payment_received` | payment captured |
| `SalesReturnController::store` | `sale_return` | return processed |
| `ProformaController` (send) | `proforma_sent` | proforma marked sent |
| `QuotationController` (send) | `quotation_sent` | quotation marked sent |
| `PurchaseOrderController::store` | `purchase_order` | PO created |
| `PurchasePaymentController::store` | `purchase_payment_paid` | supplier payment recorded |
| `SecurityAlertMap::dispatch` | `security_alert` | `AuditLog::created` observer for high-risk events |
| `RepairInvoiceService` / `RepairInvoiceController` | `new_sale`, `sale_payment_received`, `sendManual` | repair billing + receipts |
| `RepairNotifier::statusChanged` | `sendManual('repair_status_update', …)` | job status change — extension trigger, body/recipients fully supplied by caller |
| Module commands | `low_stock_alert`, `expiry_alert`, `daily_sales_summary`, `statement_ledger` | scheduled sweeps |

## Seeding

- `DatabaseSeeder` iterates `Modules::enabled()` and calls
  `Modules\<Name>\Database\Seeders\<Name>Seeder` — `NotificationsSeeder::run`
  → `seedPermissions()` + `seedForCompany()` for every company.
- `CompanyController::store` reflection-calls `seedForCompany($id)` — a new
  tenant gets settings + all 13 templates idempotently.
- **Permissions seeded (5)**: `notifications.center`, `notifications.manage`,
  `notifications.send`, `notifications.override`, `notifications.logs` —
  upserted and `syncWithoutDetaching` onto the `admin` role.
  `notifications.override` is in `config/security.php`
  `exact_match_permissions` — `notifications.manage` can never imply it.
- **`notifications.view` is core-seeded** (PermissionSeeder) — the bell page
  predates the module and stays live without it.
- **Templates seeded per company** (all `is_active`):
  - External channels default **off**; `in_app`+`push` default **on** for the
    staff alerts (`low_stock_alert`, `expiry_alert`, `daily_sales_summary`, `security_alert`,
    `completed_sale_edited`); `statement_ledger` also defaults
    `auto_send_email` **on** (it replaced the legacy always-on statement
    mailer — off-by-default would silently kill a live feature).

## Routes

```
notifications/api/templates                GET  notification.permission:notifications.center
notifications/api/templates/{trigger}      PUT  notification.permission:notifications.manage
notifications/api/settings                 GET  notification.permission:notifications.center
notifications/api/settings                 PUT  notification.permission:notifications.manage
notifications/api/settings/test-email      POST notification.permission:notifications.manage
notifications/api/logs                     GET  notification.permission:notifications.logs
notifications/api/logs/{log}/resend        POST notification.permission:notifications.manage
notifications/api/preview                  POST notification.permission:notifications.send
notifications/api/send                     POST notification.permission:notifications.send
notifications/api/push-tokens              POST auth + throttle:20,1,push-tokens. (own device)
notifications/api/push-tokens              DELETE auth + throttle:20,1,push-tokens. (own device)
```

All under `web`+`auth`. The global `CheckPermission` ROUTE_MAP only inspects
`api/*` paths, so `notification.permission:` is the module's own gate —
`$user->hasPermission($codes)` any-of, admin/superadmin bypass inside
`hasPermission`. `{trigger}` is a string key (template_for), not a model
binding; `{log}` is a scoped `NtfLog` binding (company scope via
`BelongsToCompany`; branch scope includes shared rows by design).

`RequireNotificationPermission` consults `superadmin.gating` before any
permission logic — a package-excluded tenant 403s even with stale grants or
admin role (same contract `ModuleController::enabled` uses).

## Scheduled commands

| Command | Schedule | Scope | Guards |
|---|---|---|---|
| `notifications:low-stock` | hourly, withoutOverlapping | per company with active `low_stock_alert` template | `low_stock_schedule` hourly/daily/weekly/off + same-day dedupe hash |
| `notifications:expiry-alerts` | hourly, withoutOverlapping | per company with active `expiry_alert` template | `expiry_alert_schedule` hourly/daily/weekly/off + `expiry_alert_days` window + same-day dedupe hash |
| `notifications:daily-summary` | hourly, withoutOverlapping | per company with active template | fires when current hour == `daily_summary_time` hour; `--force` bypasses |
| `notifications:customer-statements` | monthlyOn(1, 08:00) | all active companies | `--month`, `--company`, `--dry-run`; per-customer `hasActivity` check |
| `notifications:purge-logs` | monthlyOn(1, 03:00) | global | strips `message_body`+`payload` older than retention; `--days` override |

## Frontend mounting

- `module.js` registers page key **`notifications.center`** → `index.js`
  → `NotificationsTabbedPage` (namedLazy via `modulePages` glob).
- Nav item `{ label:'Notification Center', key:'notifications.center',
  permission:['notifications.center','notifications.manage','notifications.logs'],
  module:'Notifications' }` — hidden when `api/modules/enabled` omits the
  module or the user lacks every code (any-of match; `notifications.manage`
  reaches the page since the server implies the read codes from it).
- `Dashboard.jsx` renders `<ModuleUnavailable />` when the module is missing
  or disabled.
- `resources/js/native/pushNotifications.js` (Capacitor shell only) registers
  the device token via `notifications/api/push-tokens` on every launch and
  deletes it on logout; it first checks `getEnabledModules()` so a removed
  module can't be hit. Push arrival dispatches `app:notifications-refresh`;
  tapping dispatches `app:notifications-open`.
- `SendNotificationModal` (shared) is mounted by `SalesPage` — parents must
  gate it on `enabledModules` (its endpoints 404 without the module) and
  pass `canOverride` (`permissions.includes('notifications.override')`) so
  non-override senders get locked recipient/subject/body fields.

## Plug-out behavior

Removing the folder or setting `"Notifications": false`:

- All `notifications/api/*` routes 404; nav item + `notifications.center`
  page disappear; the five schedules vanish.
- **The dispatcher binding disappears** → every `NotificationDispatcher`
  call no-ops — sales, repairs, security alerts continue silently.
- `pushNotifications.js` stops registering (module check).
- **Nothing is deleted**: `ntf_templates`, `ntf_settings`, `ntf_logs`,
  `ntf_push_tokens`, the added `customers/suppliers.notification_opt_out`
  column, all `notifications.*` permission grants, existing bell rows, and
  already-queued `SendNotificationJob` rows persist (jobs no-op: log row
  lookup still works but `DispatchService` class won't exist if the folder
  is gone — a queued job dispatched before removal then run after removal
  fails the class autoload and lands in `failed_jobs`).
- Reinstall + `php artisan migrate` + `npm run deploy:build` resumes exactly.

## Plug-in steps

1. Folder present + `"Notifications": true` in `modules_statuses.json`.
2. `composer dump-autoload` (if the folder was added), `php artisan migrate`
   (creates `ntf_*`, adds `auto_send_push`, `notification_opt_out`, encrypts
   existing gateway configs), `db:seed` or per-company `seedForCompany`.
3. `npm run deploy:build` — `import.meta.glob` picks up `module.js`.
4. For push: place the FCM service-account JSON at `FCM_CREDENTIALS`
   (outside `public/`, out of git) — `FcmClient::configured()` gates.

## Residual notes

- The core inbox (`/api/notifications`, bell dropdown, `notifications`
  table, `notifications.view` nav) is **not** module-gated — it stays live
  on plug-out; other writers (meetings) keep populating it.
- `repair_status_update` works only while BOTH modules are enabled — Repair
  no-ops when the binding is absent; Templates UI never shows it because the
  index maps the fixed `TRIGGERS` catalog.
