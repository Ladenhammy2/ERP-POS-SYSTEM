# Accounting — Documentation Index

`Modules/Accounting` — the financial ledger: chart of accounts, double-entry
journals, payment accounts, fund transfers, bank/mobile-money
reconciliation, period close, financial reports, and the posting engine
that turns every operational document (sales, GRNs, payments, expenses,
payroll, register drawers, repair invoices) into balanced journals.

## Two halves

| Half | Where | What |
|---|---|---|
| **Posting bridge** | `app/Support/AccountingPoster.php` | Core code's shim — every operational write calls it; forwards to the `accounting.poster` container binding, no-ops when the module is absent. |
| **Ledger engine** | `Modules/Accounting` | `PostingService` (event → journal translator), `LedgerService` (the single write choke point), the `acc_*` schema, `accounting/api/*` routes, 12 React pages. |

The decoupling is total: deleting the module breaks zero operational flows —
sales still sell, payments still pay, payroll still runs. They simply stop
leaving ledger journals (the same pattern `NotificationDispatcher` uses for
messages).

## Documents

| Doc | Scope |
|---|---|
| `module-lifecycle.md` | Plug-in/plug-out, `accounting.poster` binding, seeding, permissions, routes, removal/reinstall semantics |
| `ledger-engine.md` | `LedgerService` + `PostingService` internals: post/draft/approve/reverse/repost, idempotency, period gating, suspense fallback, balance maintenance, failure handling |
| `posting-map.md` | **Every event → journal**: per source_type — trigger point, debit/credit lines, edit/void behavior (the "how does posting happen from other pages" reference) |
| `chart-of-accounts.md` | Accounts, sub-types, system accounts, payment-account flag, seeded tree, event→account mappings |
| `journals-transfers.md` | Manual journals (maker-checker), approve/void/discard, fund transfers, deposits/withdrawals, opening balances |
| `payment-accounts.md` | Payment Accounts page, method defaults, unlinked payments, account linking |
| `reports.md` | Trial balance, P&L, balance sheet, general ledger, AR/AP ageing, cash flow, statement reconciliation |
| `periods-integrity.md` | Period close/reopen, integrity monitor (unposted/suspense/drift), `accounting:backfill|repair|verify`, posting-failure flow |
| `findings-tracker.md` | Consolidated findings |

## Permission codes (10, module-seeded)

| Code | Route scope | Notes |
|---|---|---|
| `accounting.view` | accounts, sub-types, payment-accounts read | implied by `accounting.manage` |
| `accounts.manage` | account + sub-type CRUD | — |
| `journals.view` | journal list/show, reconciliation list/show | — |
| `journals.create` | draft journals, transfers, deposits/withdrawals, recon writes, repost | — |
| `journals.approve` | approve drafts → post | **exact-match** — maker≠approver SoD |
| `journals.void` | void posted journals via reversal | **exact-match** |
| `payments.manage` | payment-account link, deposit, withdraw | — |
| `accounting.mappings` | event→account mapping config | **exact-match** — `accounting.manage` cannot imply it |
| `accounting.reports` | all reports + integrity read | implied by `accounting.manage` |
| `accounting.manage` | period close/reopen; implies `accounting.*` | **exact-match** itself |

Four namespaces on purpose: `accounting.*` (module surface),
`journals.*` (the SoD ladder view→create→approve→void), `accounts.*`
(CoA admin), `payments.*` (cash movement). There is **no**
`journals.manage` / `payments.view` / `accounts.view` code — grants are
intentionally granular.

## The 15 posting sources at a glance

| `source_type` | Operational event | Journal |
|---|---|---|
| `pos_sale` | sale completes | Dr tenders + AR · Cr revenue + tax · Dr COGS · Cr inventory |
| `pos_sale_payment` | later sale payment | Dr tender · Cr AR |
| `sales_return` | return completes | Dr returns + tax · Cr AR/tender · inventory↔COGS restore |
| `goods_received` | GRN posts | Dr inventory · Cr AP |
| `purchase_payment` | supplier payment | Dr AP · Cr tender |
| `expense` | expense approved | Dr operating exp · Cr expense payable |
| `expense_payment` | expense paid | Dr expense payable · Cr tender |
| `stock_adjustment` | adjustment posts | net inventory ↔ adjustment expense |
| `payslip_accrual` | payslip approved | Dr payroll exp (gross) · Cr payroll payable + tax |
| `payslip_payment` | payslip paid | Dr payroll payable · Cr tender + employee advances |
| `advance_salary` | advance disbursed | Dr employee advances · Cr tender |
| `pos_register_movement` | drawer cash in/out | Dr/Cr drawer account ↔ contra |
| `pos_register_variance` | drawer close variance | shortage→expense / overage→income |
| `repair_deposit` / `*_refund` | repair deposit held/refunded | Dr tender ↔ Cr customer deposits |
| `manual_journal`/`fund_transfer`/`deposit`/`withdrawal`/`opening_balances` | manual paths | draft → approve → posted |
| `journal_reversal` | any void | mirror-image reversal, `reversed_by_journal_id` link |
