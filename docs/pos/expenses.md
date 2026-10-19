# Expenses

> Operating expenses with an approval workflow and payee payments —
> draft → submit → approve → pay. Categories are managed on a second tab.

**Status:** draft
**Navigation:** Sidebar → Expenses
**Key:** `pos.expenses` (+ `.create` `.edit` `.view`)
**Frontend:** `resources/js/modules/posbot/expenses/` —
`ExpensesPage.jsx` (list + KPIs) · `ExpenseFormPage.jsx` (create/edit) ·
`ViewExpensePage.jsx` · `ExpenseCategoriesPage.jsx` (tab)
**List endpoint:** `api/expenses` · summary `api/expenses/summary`
**Permissions:** `expense.manage` (nav) · `.view` `.create` `.edit`
`.delete` `.approve` `.cancel` `.pay` `.manage_categories`
**Scope:** Company + branch scoped.

---

## Purpose & Scope

**Purpose.** Record business expenses and pay them — with categories, an
approval workflow, register-linked payments and receipt attachments.

**In scope**

- The expense lifecycle (draft → submitted → approved → paid/cancelled)
  and its SoD gates
- The list page — columns, filters, statuses
- Create / edit expense — payee, category, amount, attachments
- The view page, status actions (submit/approve/reject/cancel), and
  recording payments
- The Categories tab — expense-category CRUD

**Out of scope**

- Buying inventory — [purchases.md](purchases.md)
- Expense analysis inside the financial reports — [reports-financial.md](reports-financial.md)

## Lifecycle

```
DRAFT ──submit──▶ SUBMITTED/PENDING_APPROVAL ──approve──▶ APPROVED
   │                            │                           │
   ├──edit──────────────────────┤                    Add Payment(s)
   └──submit (list/form)────────┘                UNPAID→PARTIAL→PAID
SUBMITTED/PENDING ──reject(+reason)──▶ REJECTED
non-cancelled ──cancel(+reason)──▶ CANCELLED
```

Status badges: Draft grey · Submitted/Pending amber · Approved green ·
Rejected/Cancelled red. Payment: Unpaid red · Partial amber · Paid green.

## List page

Two tabs — **All Expenses** (`expense.view`) and **Categories**
(`expense.manage_categories`, embeds `ExpenseCategoriesPage`).

**KPI strip** (`api/expenses/summary`, follows current filters + date
range): Today · This Week · This Month · Total Paid · Outstanding.

**Columns:** Expense # · Date · Category · Description (truncated) ·
**Payee** (`payee_name` or linked supplier name) · Amount · Status badge ·
payment-method chips · Payment badge.

**Filters:** Status · Payment Status · Category (async
`api/expense-categories/search`) · Branch — plus `DateRangePicker`
(`date_from`/`date_to`). Search: expense #, description, payee, reference.
Export `expenses`.

**Row actions:**

| Action | Permission | Status gate | Effect |
|---|---|---|---|
| View | `expense.view` | always | View page |
| Print | `expense.view` | always | opens `api/expenses/{id}/pdf` in a new tab |
| Edit | `expense.edit` | **DRAFT** | Edit form |
| Submit | `expense.edit` | **DRAFT** | `POST …/submit` → approval queue |
| Approve | `expense.approve` | SUBMITTED/PENDING | `POST …/approve` |
| Reject | `expense.approve` | SUBMITTED/PENDING | modal → `POST …/reject` with mandatory reason |
| Cancel | `expense.cancel` | not CANCELLED | modal → `POST …/cancel` with mandatory reason |
| View Payments | `expense.view` | `amount_paid > 0` | `PaymentViewModal` — list / edit `PUT …/payments/{pid}` / delete |
| **Add Payment** | `expense.pay` | **APPROVED + balance_due > 0** | shared `PaymentFormModal` → `POST api/expenses/{id}/payments` (idempotent `client_request_id`) |

## Create / Edit Expense

`ExpenseFormPage` — `POST/PUT api/expenses`; number preview
`api/expenses/next-number`.

- **General Information** — Expense # (ro) · **Expense Date\*** ·
  Category (`api/expense-categories/search`) · Payee (free text, or
  linked supplier) · **Description\*** · Reference No (invoice/receipt/
  cheque #).
- **Amount\*** — live formatted-currency hint under the field.
- **Attachments** — *existing expenses only*: upload receipts via
  `POST api/expenses/{id}/attachments` (multipart, multi-file), delete
  via `DELETE …/attachments/{id}`; new expenses must be saved first.
  File/row ordering is transaction-safe both ways: a rolled-back upload
  cleans up the stored file, and delete removes the file only after the
  row + `attachment_deleted` audit commit (`DB::afterCommit`).
- **Notes** free text.

**Buttons:** Cancel · **Create/Update Draft** (`DRAFT`) ·
**Create/Update Expense** (`SUBMITTED` — straight into the approval
queue). Idempotent `client_request_id`.

**Duplicate reference guard:** saving with a `reference_no` that already
exists returns a `duplicate_reference` flag — the UI asks "Submit
anyway?" and retries once with `confirm_duplicate_reference: true`
under the *same* request id.

## View Expense

Header badges (status + payment status) and the full workflow action
bar — Print, Edit + Submit (DRAFT), Approve + Reject (pending), **Add
Payment** (APPROVED with balance), Cancel — mirroring the list gates.
Sections: General Information, Description, Amount (amount / paid /
balance), **Payment History**, Attachments (download via
`…/attachments/{id}/download` + delete), and dedicated
Rejection/Cancellation reason cards when present, then Notes.

Payment methods supported: CASH · BANK_TRANSFER · CHEQUE ·
MOBILE_MONEY · CASH_UNLINKED · CARD · OTHER.

## Categories tab

`api/expense-categories` (sort `name` asc) — Name · Code · **Parent**
(hierarchical, picker excludes self) · Status. All three CRUD actions
sit behind the single `expense.manage_categories` permission. Filters:
Branch · Parent (async) · Status. Form: Name\* · Code · Parent · Status
· Description.

## Rules & edge cases

- **Nothing is payable until APPROVED** — Add Payment is hard-gated on
  status + `expense.pay`, and drafts can't be paid.
- Reject and Cancel both **require a reason** (textarea-gated buttons);
  the reasons are stored and shown on the view page.
- Expenses use a **synthesized payee** — free-text `payee_name` or an
  optional linked supplier — so the shared payment modals work
  identically to sales/purchases.
- Payments are idempotent (`client_request_id`); the duplicate
  reference flow reuses the same id so a confirmed retry is not a new
  request.
- Approved-but-unpaid expenses are the "Outstanding" KPI.

## Errors — Expenses

Every failure path across create/edit, the approval workflow,
payments, attachments and the Categories tab. Server errors surface as
`err.response.data.message` toasts.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Required fields | `expense_date`, `description` or `amount` blank | "Please fill in all required fields" |
| Payment amount | blank/non-positive in the payment modal | "Please enter a valid payment amount" |
| Rejection reason | blank | "Please enter a rejection reason" |
| Cancellation reason | blank | "Please enter a cancellation reason" |
| Category name | blank | "Category name is required" |

### 422 validation errors — expense

| Field | Rule → error |
|---|---|
| `expense_date` | required date + `BackdatePolicy` (`expense.backdate` permission) |
| `description` | required, ≤2000 |
| `amount` | required numeric, 0.01 – 99,999,999.9999 |
| `status` | required `DRAFT\|SUBMITTED` — can't create directly as approved |
| `category_id` / `supplier_id` | `TenantRule::exists` — foreign-tenant ids rejected |
| `initial_payment` | **always rejected**: "Payments can only be recorded after the expense is approved — use the payments endpoint." (enforces the approval gate + `expense.pay`) |
| `reference_no` | duplicate → 422 `duplicate_reference` "An expense with reference '…' already exists — confirm this is not a duplicate claim." — the UI re-prompts and retries with `confirm_duplicate_reference: true` |
| reject `rejection_reason` / cancel `cancellation_reason` | required, ≤1000 |

### 403 errors

| Message | Cause |
|---|---|
| "Only the creator may edit this expense." | `PUT` on another user's draft — `expense.manage` bypasses |
| "Only the creator may submit this expense." | `submit` on another user's draft — `expense.manage` bypasses |
| Generic `CheckPermission` 403 | `@expense` CRUD map + `expense.approve`, `expense.cancel`, `expense.pay`, `expense.manage_categories`, `expense.backdate` |

### 422 business-rule errors — workflow

| Message | Cause |
|---|---|
| "Only draft expenses can be edited" | `PUT` on non-DRAFT |
| "Only draft expenses can be submitted" | submit on non-DRAFT |
| "You cannot approve an expense you created." | segregation of duties on approve **and** reject; `expense.manage` bypasses |
| "Only submitted or pending expenses can be approved" | approve on wrong status — checked twice (gate + compare-and-set so two approvers can't post a double accrual) |
| "Expense is already cancelled" | cancel on CANCELLED — compare-and-set re-check |
| "Cannot cancel an expense with payments. Please reverse the payments first." | `amount_paid > 0` |
| "Attachments are locked once the expense is decided." | upload/delete attachment on approved/rejected/cancelled — `expense.manage` bypasses |
| 404 "File not found" | download of a deleted/missing attachment file |

### Payments (`api/expenses/{id}/payments`, `expense.pay`)

| Message | Cause |
|---|---|
| "Cannot add payments to a cancelled expense" | — |
| "Only approved expenses can receive payments" | payment before approval — no way to pre-pay |
| `amount` 422 "Payment amount exceeds the outstanding balance ({balance})." | overpayment — checked **under the expense `FOR UPDATE` lock**; on edit the cap is balance + the payment's own amount |
| `register_required` | cash-family methods need an open drawer (`PosRegister::assertDrawerForCash`) so the Z-report counts the payout |
| `backdate_denied` | `BackdatePolicy` on `payment_date` |
| 404 | payment id not belonging to the expense |
| "Cannot edit/delete payments on a cancelled expense" | — |

Validation: `payment_date` required date, `amount` 0.01–99,999,999.9999,
`payment_method` ∈ CASH/BANK_TRANSFER/CHEQUE/MOBILE_MONEY/CARD/OTHER/
CASH_UNLINKED, `payment_account_id` must be an active payment account.

### Categories tab (`expense.manage_categories`)

- `name` required; `status` required `active|inactive`; `parent_id`
  tenant-checked.
- "A category cannot be its own parent" — server-side (unlike product
  categories, this one *is* enforced).
- Delete blocked: "Cannot delete a category that is in use by expenses"
  and "…that has child categories".

### Non-error behaviors

- `POST` is idempotent (`replayed: true`).
- Edit recomputes `balance_due = amount − amount_paid` and re-derives
  `payment_status`.
- Approve posts the accrual journal exactly once via compare-and-set;
  cancel voids the expense journal; payment delete voids its journal.
- Expenses have **no delete** — CANCELLED is the terminal removal state.
- KPI strip failure silently zeroes the cards (`todayTotal`…).

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST api/expenses` · `GET/PUT api/expenses/{id}` | List + CRUD |
| `GET api/expenses/summary` | KPI strip (filter-aware) |
| `GET api/expenses/next-number` | Number preview |
| `POST api/expenses/{id}/submit` `…/approve` `…/reject` `…/cancel` | Workflow |
| `GET/POST/PUT/DELETE api/expenses/{id}/payments[/{pid}]` | Payments |
| `POST/DELETE api/expenses/{id}/attachments[/{aid}]` · `…/download` | Receipts |
| `GET api/expenses/{id}/pdf` | Printable voucher |
| `api/expense-categories[/…]` | Category CRUD + `/search` `/{id}/lookup` |

## Related pages

[Purchases](purchases.md) (supplier payments) ·
[Suppliers](suppliers.md) (linked payee) ·
[Sales](sales.md) / [POS Terminal](pos-terminal.md) (the revenue side).
