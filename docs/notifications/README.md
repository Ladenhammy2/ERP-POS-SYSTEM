# Notification Center — Documentation

Full documentation for `Modules/Notifications` **and** the core bell inbox it
feeds. The module is the messaging engine (templates, gateways, dispatch,
delivery logs); the core `notifications` table + `/api/notifications/*`
endpoints are the per-user inbox that exists with or without the module.

## Document order (combined guide)

1. [module-lifecycle.md](module-lifecycle.md) — plug-in / plug-out mechanics, service binding, seeding, schedules, routes
2. [templates.md](templates.md) — trigger catalog, per-channel bodies, tag engine, audiences, editor UI
3. [delivery.md](delivery.md) — dispatch engine, five channels, queue job, delivery logs, resend rules, opt-outs
4. [settings.md](settings.md) — email/SMS/WhatsApp gateways, encrypted secrets, test email, internal recipients, schedules
5. [inbox.md](inbox.md) — the core bell: header dropdown, notifications page, mark read/unread, security-flagged alerts
6. [scheduled-alerts.md](scheduled-alerts.md) — low-stock, daily summary, customer statements, log-body purge
7. [security.md](security.md) — permission model, hardening, abuse surfaces, audit coverage

[findings-tracker.md](findings-tracker.md) — open findings, informational notes, resolved items (standalone artifact, not in the guide).

## At a glance

| Layer | Surface |
|---|---|
| Module prefix | `notifications/api/*` (web + auth + `notification.permission:`) |
| Core inbox | `/api/notifications*` (web + auth; user-scoped) |
| Core↔module bridge | `notifications.dispatcher` container binding → `App\Support\NotificationDispatcher` shim (no-ops when absent) |
| Frontend key | `notifications.center` (module) · `notifications` (core bell page) |
| Nav items | "Notification Center" (`notifications.center`, module-tagged) · "Notifications" (`notifications.view`, core) |
| Models | `NtfTemplate`, `NtfSetting`, `NtfLog`, `NtfPushToken` (+ core `notifications` table) |
| Controllers | TemplateController, SettingController, SendController, LogController, PushTokenController (+ core NotificationController) |
| Channels | email, sms, whatsapp, in_app, push |
| Scheduled | `notifications:low-stock` hourly · `notifications:daily-summary` hourly · `notifications:customer-statements` monthlyOn(1, 08:00) · `notifications:purge-logs` monthlyOn(1, 03:00) |
| Permissions | `notifications.center`, `notifications.manage`, `notifications.send`, `notifications.override` *(exact-match)*, `notifications.logs` · core: `notifications.view` |
| Tests | `NotificationsTest` (16) · `NotificationHardeningTest` (26) · `PushNotificationTest` (3+) |

## Trigger catalog (12 keys)

| Trigger | Audience | Fired by | Manual-send documents |
|---|---|---|---|
| `new_sale` | customer | `SaleController::store` + Repair invoice create | `sale` |
| `sale_payment_received` | customer | `SalePaymentController::store` + repair collect | `sale`, `sale_payment` |
| `sale_return` | customer | `SalesReturnController::store` | `sales_return` |
| `completed_sale_edited` | internal ⚠ security | `SaleController::update` on COMPLETED sale | `sale` |
| `proforma_sent` | customer | `ProformaController` send | `proforma` |
| `quotation_sent` | customer | `QuotationController` send | `quotation` |
| `statement_ledger` | customer | `notifications:customer-statements` (monthly) + manual | `customer` |
| `purchase_order` | supplier | `PurchaseOrderController::store` | `purchase_order` |
| `purchase_payment_paid` | supplier | `PurchasePaymentController::store` | `purchase_payment` |
| `low_stock_alert` | internal | `notifications:low-stock` (hourly, per-company schedule) | none |
| `expiry_alert` | internal | `notifications:expiry-alerts` (hourly, per-company schedule + window) | none |
| `daily_sales_summary` | internal → company | `notifications:daily-summary` (hourly at company time) | none |
| `security_alert` | internal ⚠ security | `SecurityAlertMap` on every high-risk `AuditLog::created` | none |

Plus the extension point: other modules call `sendManual($customKey, …)` with
full body/recipient overrides — Repair's `repair_status_update` works this way
without appearing in the catalog.
