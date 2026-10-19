# Scheduled Alerts — The Five Commands

All five are registered by `NotificationsServiceProvider::boot` via
`callAfterResolving(Schedule::class)` — they exist on the scheduler only
while the module is enabled, and all run `withoutOverlapping()`.

## `notifications:low-stock` — hourly

Per-company internal stock alert. For each company whose `low_stock_alert`
template is active:

1. `shouldRun()` gates on `low_stock_schedule`:
   `hourly` ⇒ every run · `daily` ⇒ only when the current hour equals
   `daily_summary_time`'s hour · `weekly` ⇒ Mondays at that hour ·
   `off` ⇒ never.
2. Query: active, `track_stock`, `reorder_level > 0` products where
   `SUM(master_product_stocks.quantity) <= reorder_level` — capped at 50.
3. **Fatigue control**: on the hourly schedule, an unchanged SKU set
   re-alerts at most **once per day** — `low_stock_state = {hash: md5(sorted
   skus), sent_at}` persists the last set; same hash + same day ⇒ skip. A
   *changed* set (new low item, resolved item) always sends — so the alert
   stays quiet about stale news but never hides a new one.
4. `triggerSystem('low_stock_alert', $companyId, …)` with extras
   `product_count`, `products_list` (plain-text lines), `products_table`
   (HTML table), `items` (`{name, qty=on_hand, total=reorder_level}` — the
   inbox modal renders this table).

## `notifications:expiry-alerts` — hourly

Per-company internal **batch-expiry** alert. For each company whose
`expiry_alert` template is active:

1. `shouldRun()` gates on `expiry_alert_schedule` (`hourly` | `daily` |
   `weekly` | `off`, default **daily** at `daily_summary_time`'s hour —
   same cadence gate as low-stock).
2. Query: `product_batches` with `expiry_date <= today + expiry_alert_days`
   (default **30**, configurable 1–365) and `current_quantity > 0` —
   **includes already-expired batches still holding stock** (write-off
   candidates), capped at 50, ordered soonest-expiry first. Computed in
   the **company timezone**.
3. **Fatigue control**: identical dedupe to low-stock —
   `expiry_alert_state = {hash: md5(sorted batch ids + count), sent_at}`;
   unchanged set re-alerts at most once/day, a changed set (new batch in
   window, batch sold out / written off) always sends.
4. `triggerSystem('expiry_alert', …)` extras: `batch_count`,
   `expired_count`, `expiry_days`, `batches_list` (plain text),
   `batches_table` (HTML: product / batch / branch / expiry / qty /
   days-left badge — `EXPIRED`/`today`/`Nd`), `items`.
5. Template tags: `{batch_count}` `{expired_count}` `{expiry_days}`
   `{batches_table}` `{batches_list}` — in-app + push are on by default
   (staff alert), email/SMS/WhatsApp off until configured.

## `notifications:daily-summary` — hourly (+`--force`)

Per-company business-day report. Fires only in the hour matching
`daily_summary_time` (`HH` compare — the minute is ignored; `--force`
skips the clock check entirely).

Builds the report in the **company's timezone** and formats money at the
company's `default_currency_code`/`default_currency_precision` and dates at
`date_format`:

- Sales totals for `sale_date = today` (COMPLETED, not deleted): count,
  `grand_total`, `balance_due`, `shipping`.
- `payments_total` — `sale_payments` summed on `payment_date`.
- **Hourly chart spec** — 24 buckets of Paid / Partially-paid / Due by
  `created_at` hour *converted into the company timezone*; stored on the log
  payload so a resend reproduces the identical graph (`LineChartPng` renders
  it at send time into `cid:daily-chart`).
- **P&L** mirroring `ProfitLossReportController`: `net_revenue =
  Σ sale_items.net_base`, `cogs = Σ qty×unit_cost`,
  `revenue_subtotal = net_revenue + shipping`, `gross_profit`, expenses
  (non-cancelled/rejected, grouped by category), `net_profit`, margins.
- Top-5 items by quantity.
- Extras: `summary_date`, `sales_total`/`payments_total`
  (pre-formatted at company precision), `sales_count`, `top_items` (text),
  `email_html` (the fully rendered KPI+chart+P&L email — bypasses tag
  parsing *and* the sanitizer since it's server-generated), `chart`.
- `deliver_to: company` on the trigger means external channels mail the
  **company's own address**, not staff inboxes; in-app/push still hit staff.

## `notifications:customer-statements` — monthlyOn(1, 08:00)

Monthly statement-of-account dispatch — replaced the old
`customers:send-statements` command + dedicated job.

- Options: `--month=YYYY-MM` (defaults to last month), `--company=`,
  `--dry-run`.
- For each **active** company with an active `statement_ledger` template:
  every active customer with a non-empty email *and* ledger activity in the
  period (`CustomerLedgerService::hasActivity`) gets
  `trigger('statement_ledger', $customer, {statement_from, statement_to})`.
- The ledger service supplies `{opening_balance}`, `{closing_balance}`,
  `{total_debit}`, `{total_credit}`, `{balance_due}`, `{statement_period}`
  (`M Y`); `statement_from/to/period` are stashed on the log payload so
  `DocumentPdf::customerStatement` can re-render the same
  `reports.customer-ledger` PDF when the email actually sends — the
  attachment always matches the declared period.
- Writes one audit row per company (`module=customers, action=sent`) with
  the count, attributed to the company's first admin (audit `user_id` is
  NOT NULL; skipped silently if none exists).

## `notifications:purge-logs` — monthlyOn(1, 03:00)

Data minimization, not deletion:

- Strips `message_body` + `payload` from `ntf_logs` older than
  `notifications.log_body_retention_days` (`NTF_LOG_BODY_RETENTION_DAYS`,
  default **365**; `--days` overrides).
- **Metadata is retained** — channel, recipient, trigger, status, error,
  timestamps, actor. The audit/ledger value survives; customer PII and
  message content don't need the same retention.
- Purged rows still list in the log UI (empty body).

## Console & ops notes

- All four short-circuit when their tables are absent (`Schema::hasTable`
  guards) — a fresh migrate order or partial install can't crash the
  scheduler.
- `--force` on daily-summary is the manual fire button for a missed window.
- Hour-granularity quirk for `daily_summary_time` — see N7 in
  settings.md.
