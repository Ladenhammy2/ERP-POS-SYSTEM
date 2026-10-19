# Accounting — Findings Tracker

Canonical tracker for `Modules/Accounting` + the `AccountingPoster`
bridge. Detailed context lives in each page doc's *Findings & gaps* /
callout sections.

## Open findings

*None — all four open findings (AC1–AC4) resolved this pass.*

## Informational notes

| ID | Area | Note |
|---|---|---|
| AC5 | permissions | Exact-match set is **deliberate SoD**: `journals.approve`, `journals.void`, `accounting.mappings`, `accounting.manage`. `accounting.manage` cannot imply `accounting.mappings` — steering postings is a separately granted privilege. No `journals.manage`/`payments.view`/`accounts.view` codes exist — the ladder is intentionally granular. |
| AC6 | deposits | The deposit machinery (`tender.deposit`, `sale.customer_deposits`, `postCustomerDeposit`, DEPOSIT-method payments) is exercised **only by Repair** today — no core customer-deposit feature creates them. |
| AC7 | mappings UI | Branch-override mappings resolve and store correctly backend-side, but `AccountMappingsPage` only edits company-level (`key|0`). Also `register.payin/payout/cash_short/cash_over` and `payroll.employee_advances` are seeded but absent from `MAPPING_KEYS` — they work, they just can't be re-pointed via UI (unlike AC1's completely unseeded key). |
| AC8 | inline payments | `postSale` excludes payments that already have posted `pos_sale_payment` journals — time-agnostic. The integrity monitor + backfill approximate "inline" by the 300-second window — payments recorded after that on a sale are expected to carry their own journal. The two heuristics agree in practice (real-time calls post immediately) but the monitor could flag an edge case that never existed as a gap. |
| AC9 | transfers | Inter-branch stock transfers post **nothing** — same-company inventory moves at identical valuation, net zero by design. A branch-level P&L view can't show transfer movements (branch journals only carry what posts). |
| AC10 | journals | `JournalController::destroy` writes the `draft_discarded` audit *before* calling `discardDraft` — a failed discard (non-draft target) leaves an audit row claiming a discard that never happened. |
| AC11 | GRN | Goods receipts are immutable — no update endpoint; the correction path is delete + re-receive, which the void cascade covers. Consistent with the append-only ledger. |
| AC12 | expenses | All expense categories collapse into the single `expense.operating`/`expense.payable` pair — category detail lives on the operational record only. Per-category ledger accounts would need mapping keys per category. |
| AC13 | scan caps | `unlinked` scans cap 500 rows per payment type; the integrity monitor caps 1000/source + 200 issues — high-volume tenants can have more gaps than shown; console commands see everything. Journal account picker + CoA index are 60s-cached. |

## Resolved

|| ID | Severity | Area | Resolution |
|---|---|---|---|
|| **AC14** | low | tests | `RegisterAdvanceConnectivityTest::test_advance_approval_posts_disbursement_journal` 422d — the test never seeded the active payroll period that `approve()` requires for the requested month. Test fixture fixed (period for `2026-10` created); journal assertion verified: Dr Employee Advances 600 / Cr payment account 600. Suite back to 129/129. |
|| **AC1** | medium | mappings | `tender.cash_unlinked` added to `MAPPING_KEYS` — re-pointable via the mappings UI. Deliberately NOT seeded: `CASH_UNLINKED` tenders park in Suspense by design so the unlinked-payments queue collects them (test-enforced). |
|| **AC2** | medium | payroll posting | `postPayslipAccrual` now credits 2300 with net + advance recovery only (matching the payment journal's debit exactly — 2300 clears per payslip) and credits new `2350` Payroll Deductions Payable with non-advance deductions. Seeded chart + `payroll.deductions_payable` mapping; migration `2026_12_15_000000` backfills existing tenants without touching user remaps. |
|| **AC3** | medium | frontend gating | New `Resources/assets/js/permissions.js` (`canImplied`/`canExact`, exact set = `journals.approve`/`journals.void`/`accounting.mappings`/`accounting.manage`/`export.view`) applied to every page; nav switched to any-of array over all 10 module codes. `accounting.manage`-only and `journals.*`-only holders now reach the module and its tabs. |
|| **AC4** | medium | middleware | `RequireAccountingPermission` consults `superadmin.gating` `filterEnabled` before permission checks — package-excluded tenants get 403 "The Accounting module is not enabled for this company." even with stale grants or admin role. |

## Status

**Open: 0** · **Info: 9** · **Resolved: 5**

Regression suites: `Modules/Accounting/Tests/Feature` — 12 test files
incl. `PostingIntegrityTest`, `SaleVoidCascadeTest`,
`PurchaseVoidCascadeTest`, `RegisterAdvanceConnectivityTest`,
`AgeingReportTest`, `CashFlowReportTest`, hardening A1–A23.
