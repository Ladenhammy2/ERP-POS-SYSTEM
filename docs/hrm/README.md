# HRM Module

Human-resources management — employees, payroll, attendance, leave,
documents, planning and reporting.

## Pages

| Page | Doc | Status |
|---|---|---|
| HRM Dashboard | [hrm-dashboard.md](hrm-dashboard.md) | draft |
| Employees | [employees.md](employees.md) | draft |
| Departments | [departments.md](departments.md) | draft |
| Payslips | [payslips.md](payslips.md) | draft |
| Payroll Periods | [payroll-periods.md](payroll-periods.md) | draft |
| Allowances | [allowances.md](allowances.md) | draft |
| Deductions | [deductions.md](deductions.md) | draft |
| Advance Salary | [advance-salary.md](advance-salary.md) | draft |
| Leave Management | [leave-management.md](leave-management.md) | draft |
| Calendar | [calendar.md](calendar.md) | draft |
| Weekly Plan | [weekly-plan.md](weekly-plan.md) | draft |
| Deliveries | [deliveries.md](deliveries.md) | draft |
| Meetings | [meetings.md](meetings.md) | draft |
| Documents | [documents.md](documents.md) | draft |
| Activities | [activities.md](activities.md) | draft |
| Shifts (Attendance tabs) | [shifts.md](shifts.md) | draft |
| Attendance | [attendance.md](attendance.md) | draft |
| Reports & Audit Trail | [reports.md](reports.md) | draft |

**Working document:** [findings-tracker.md](findings-tracker.md) / [findings-tracker.pdf](findings-tracker.pdf) — every module's `Findings & gaps` section collected in one file (**0 open** — all resolved) for fix tracking. Not part of the combined user guide.

## Module rules (apply to every HRM page)

- **Scope:** every listing/detail is company-scoped through the
  `BelongsToCompany` trait; branch-restricted users are further limited to
  their assigned locations wherever records carry `branch_id` (leave
  requests, attendance, weekly plans). Restricted users union across
  assigned branches ("All Assigned Branches").
- **Money:** payroll amounts can exist in a primary and a secondary
  currency (`*_2` columns). Cards/tables render the secondary line only
  when a non-zero amount **and** a currency code exist.
- **Dates & times:** the default company date format and timezone apply;
  attendance times are company-local.
- **Permissions are fail-closed:** every page and endpoint is gated by a
  permission code; an empty permission list means no access.
