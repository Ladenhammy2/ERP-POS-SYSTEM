<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces role permissions on API routes.
 *
 * Two modes:
 *  - Route middleware:  ->middleware('permission:sales.view,sales.manage')
 *    (the user needs ANY of the listed codes)
 *  - Global (web group): resolves the required permission from ROUTE_MAP,
 *    a URI-prefix -> permission map covering every /api/* endpoint.
 *
 * Map values:
 *  - 'perm.code'   -> that permission is required
 *  - [a, b, ...]   -> ANY of the listed codes (picker endpoints with several consumers)
 *  - '@namespace'  -> derives {ns}.view/.create/.edit/.delete from the HTTP method
 *  - null          -> any authenticated user may call it (self-scoped/picker endpoints)
 *
 * An authenticated /api/* request matching no map entry is DENIED (fail closed)
 * and logged — new routes must be mapped here or given an explicit
 * 'permission:' middleware.
 */
class CheckPermission
{
    /**
     * URI-prefix -> required permission. '{x}' matches any single path segment.
     * A 'METHOD|' prefix restricts the rule to that HTTP method.
     */
    private const ROUTE_MAP = [
        // ── Auth/session/common (any authenticated user) ──────────────
        'api/login' => null,
        'api/logout' => null,
        'api/csp-report' => null,              // browser CSP violation sink — no token, throttled
        'api/user' => null,
        'api/auth' => null,
        'api/system-updates/seen' => null,   // self-stamped release-notes acknowledgement
        'api/notifications' => null,
        'api/branch' => null,
        'api/company/current' => null,
        'api/company/switch' => null,
        'api/companies/search' => null,
        'api/self' => null,                    // employee self-service portal (self-scoped)
        'api/media' => null,                   // scoped file gate — MediaController enforces ownership
        'api/modules/enabled' => null,         // enabled plug-in modules (drives module nav/pickers)
        'api/modules' => null,                 // enabled module manifests (name/version — footer display)

        // Search/picker endpoints used across modules — authenticated users only.
        'api/users/search' => null,
        'api/employees/search' => null,
        'api/departments/search' => null,
        'api/payroll-periods/search' => null,
        'api/payroll-periods/{x}/lookup' => null,
        'api/users/{x}/lookup' => null,          // in-scope check inside lookup()
        'api/departments/{x}/lookup' => null,
        'api/employees/{x}/lookup' => null,
        'api/roles/search' => null,
        'api/roles/{x}/lookup' => null,          // route middleware is authoritative (F10)
        'api/branches/accessible' => null,
        'api/branches/search' => null,
        'GET|api/branches/{x}' => null,
        // Party pickers expose names/codes/phones — not safe for every
        // staff login. Open only to roles whose features actually consume
        // them (array value = ANY of these codes). Employee weekly-plan
        // pickers use the minimal api/self/customers endpoints instead.
        'api/customers/search' => [
            'customers.view', 'customers.create', 'customers.edit', 'customers.reports',
            'sales.view', 'sales.create', 'sales.edit', 'sales.return',
            'quotations.view', 'quotations.create', 'quotations.edit',
            'proforma.view', 'proforma.create', 'proforma.edit',
            'pos_reports.sales', 'pos_reports.product_sale', 'pos_reports.sale_payment',
        ],
        'api/suppliers/search' => [
            'suppliers.view', 'suppliers.create', 'suppliers.edit', 'suppliers.reports',
            'products.view', 'products.create', 'products.edit',
            'purchases.order.view', 'purchases.order.create', 'purchases.order.edit',
            'purchases.receive.view', 'purchases.completed.view',
            'pos_reports.purchases', 'pos_reports.product_purchase',
            'pos_reports.product', 'pos_reports.purchase_payment',
        ],
        'api/products/search' => null,
        'api/product-categories/search' => null,
        'api/product-brands/search' => null,
        'api/product-units/search' => null,
        'api/product-categories/{x}/lookup' => null,
        'api/product-brands/{x}/lookup' => null,
        'api/product-units/{x}/lookup' => null,
        'api/product-attributes/options' => null,
        'api/expense-categories/search' => null,
        'api/expense-categories/{x}/lookup' => null,
        'api/allowances/search' => null,
        'api/deductions/search' => null,
        'api/leave-types/search' => null,
        'api/leave-types/{x}/lookup' => null,
        'api/shift-definitions/search' => null,
        'api/attendance/locations/search' => null,
        'api/currencies/search' => null,
        'api/currencies/{x}/lookup' => null,
        'api/warranty-policies/search' => null,
        'api/warranty-policies/{x}/lookup' => null,
        'api/tax-rates/search' => null,
        'api/activity-badges/my-badges' => null,

        // ── Dashboards ────────────────────────────────────────────────
        'api/dashboard' => 'dashboard.view',
        'api/pos/dashboard' => 'pos_dashboard.view',

        // ── Administration / settings ─────────────────────────────────
        // F13 — role-grant approval/rejection needs user-edit rights; the
        // maker≠checker rule lives in the controller.
        'api/users/{x}/approve-role' => 'users.edit',
        'api/users/{x}/reject-role' => 'users.edit',
        'api/users/{x}/unlock' => 'users.edit',
        'api/users' => '@users',
        'api/roles' => '@roles',
        'api/permissions/assign' => 'permissions.assign',
        'GET|api/permissions' => 'permissions.list',
        'api/permissions' => 'permissions.manage',
        'api/departments' => '@departments',
        'api/branches' => '@branches',
        'api/companies' => '@companies',
        'api/currencies' => 'currencies.manage',
        // Reads are tenant-visible (view code is grantable; the admin
        // bypass covers it) — writes stay platform-reserved via the
        // generic rule + the controller's superadmin guard.
        'GET|api/currencies' => 'currencies.view',
        'GET|api/currencies/{x}' => 'currencies.view',
        // Same-depth method rules resolve last-in-map — keeps the open
        // picker feed out from under the {x} wildcard.
        'GET|api/currencies/search' => null,
        'api/audit-logs' => 'reports.audit_trail',
        'api/trash/{x}/{x}/restore' => 'recycle_bin.restore',
        'DELETE|api/trash/{x}/{x}' => 'recycle_bin.delete',
        'api/trash' => 'recycle_bin.view',

        // ── HRM ───────────────────────────────────────────────────────
        'api/employees' => '@employee',
        'api/payroll-periods' => '@payroll_period',
        'api/payslips/generate' => 'payslip.create',
        'api/payslips/regenerate' => 'payslip.create',
        'api/payslips/{x}/approve' => 'payslip.approve',
        'api/payslips/{x}/mark-paid' => 'payslip.pay',
        'api/payslips/{x}/cancel' => 'payslip.cancel',
        // Un-approving reverses the posted accrual — same authority as approving.
        'api/payslips/{x}/return-to-draft' => 'payslip.approve',
        'api/payslips/{x}/edit' => 'payslip.edit',
        'api/payslips/{x}/pdf' => 'payslip.print',
        'api/payslips' => '@payslip',
        'api/allowances' => '@allowance',
        'GET|api/employee-allowances/employee/{x}' => ['allowance.view', 'allowance.assign', 'payslip.create'],
        'GET|api/employee-allowances' => ['allowance.view', 'allowance.assign'],
        'POST|api/employee-allowances' => 'allowance.assign',
        'PUT|api/employee-allowances/{x}' => 'allowance.assign',
        'PATCH|api/employee-allowances/{x}' => 'allowance.assign',
        'DELETE|api/employee-allowances/{x}' => 'allowance.assign',
        'api/deductions' => '@deduction',
        'GET|api/employee-deductions/employee/{x}' => ['deduction.view', 'deduction.assign', 'payslip.create'],
        'GET|api/employee-deductions' => ['deduction.view', 'deduction.assign'],
        'POST|api/employee-deductions' => 'deduction.assign',
        'PUT|api/employee-deductions/{x}' => 'deduction.assign',
        'PATCH|api/employee-deductions/{x}' => 'deduction.assign',
        'DELETE|api/employee-deductions/{x}' => 'deduction.assign',
        'api/leave-types' => '@leave',
        // The request form's balance check — readable by anyone who can
        // allocate, submit, or view (same shape as the payslip-create
        // autoload on employee-allowances).
        'GET|api/leave-balances/employee/{x}' => ['leave.assign', 'leave.request', 'leave.view'],
        'GET|api/leave-balances' => ['leave.assign', 'leave.view'],
        'api/leave-balances' => 'leave.assign',
        'api/leave-requests/{x}/approve' => 'leave.approve',
        'api/leave-requests/{x}/reject' => 'leave.approve',
        'api/leave-requests/{x}/cancel' => 'leave.approve',
        // The form's live day counter — anyone who can submit or view
        // requests. Longest-prefix match beats the generic GET rule.
        'GET|api/leave-requests/working-days' => ['leave.view', 'leave.request'],
        'POST|api/leave-requests' => 'leave.request',
        // The Calendar page reads the same feed — its nav code opens
        // the read the module's .view grants (list, show, analytics).
        'GET|api/leave-requests' => ['leave.view', 'calendar.view'],
        'api/leave-requests' => 'leave.manage',
        'api/weekly-plans/{x}/approve-day' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/approve-execution' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/approve-plan' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/reject-day' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/reject-execution' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/reject-plan' => 'weekly_plan.approve',
        'api/weekly-plans/{x}/changes' => 'weekly_plan.view',
        'api/weekly-plans/{x}/submit-review' => 'weekly_plan.edit',
        'api/weekly-plans' => '@weekly_plan',
        // Same widening for the calendar's meeting feed.
        'GET|api/meetings' => ['meetings.view', 'calendar.view'],
        // Lifecycle transitions — the form no longer writes status directly;
        // they share the edit grant (the old status-select privilege).
        'api/meetings/{x}/postpone' => 'meetings.edit',
        'api/meetings/{x}/resume' => 'meetings.edit',
        'api/meetings/{x}/cancel' => 'meetings.edit',
        'api/meetings/{x}/complete' => 'meetings.edit',
        'api/meetings' => '@meetings',
        'api/advance-salary-requests/{x}/approve' => 'advance_salary.approve',
        'api/advance-salary-requests/{x}/reject' => 'advance_salary.approve',
        'api/advance-salary-requests/{x}/stall' => 'advance_salary.approve',
        // No advance_salary.delete code exists — queue cleanup is part of
        // the processing grant, same as approve/reject/stall.
        'DELETE|api/advance-salary-requests/{x}' => 'advance_salary.approve',
        'api/advance-salary-requests' => '@advance_salary',
        'api/deliveries/{x}/submit-approval' => 'delivery.edit',
        'api/deliveries/{x}/approve' => 'delivery.approve',
        'api/deliveries/{x}/reject' => 'delivery.approve',
        'api/deliveries/{x}/dispatch' => 'delivery.fulfill',
        'api/deliveries/{x}/complete' => 'delivery.fulfill',
        'api/deliveries/{x}/mark-delivered' => 'delivery.fulfill',
        'api/deliveries/{x}/cancel' => 'delivery.cancel',
        'api/deliveries/{x}/tracking' => 'delivery.view',
        'api/deliveries' => '@delivery',
        'api/document-types' => 'document_type.manage',
        'api/document-audit-logs' => 'document.audit',
        'api/documents/dashboard' => 'document.view',
        'api/documents/versions/{x}/download' => 'document.download',
        'api/documents/versions/{x}/stream' => 'document.download',
        'api/documents/{x}/approve' => 'document.approve',
        'api/documents/{x}/reject' => 'document.reject',
        'api/documents/{x}/request-changes' => 'document.reject',
        'api/documents/{x}/archive' => 'document.manage',
        'POST|api/documents' => 'document.upload',
        'PUT|api/documents/{x}' => 'document.manage',
        'PATCH|api/documents/{x}' => 'document.manage',
        'DELETE|api/documents/{x}' => 'document.delete',
        'api/documents' => 'document.view',

        // ── Attendance ────────────────────────────────────────────────
        // Admin punch (on behalf of any employee) is a manage action — the
        // self code is for the employee's own portal punches (api/self/*).
        'api/attendance/clock-in' => 'attendance.manage',
        'api/attendance/clock-out' => 'attendance.manage',
        'api/attendance/break' => 'attendance.manage',
        'api/attendance/offline-queue' => 'attendance.sync',
        'api/attendance/daily/recalculate' => 'attendance.recalculate',
        'PUT|api/attendance/daily/{x}' => 'attendance.manage',
        'PATCH|api/attendance/daily/{x}' => 'attendance.manage',
        'api/attendance/daily' => 'attendance.view',
        'PUT|api/attendance/events/{x}' => 'attendance.manage',
        'PATCH|api/attendance/events/{x}' => 'attendance.manage',
        'DELETE|api/attendance/events/{x}' => 'attendance.manage',
        'api/attendance/events' => 'attendance.view',
        'api/attendance/exceptions/{x}/resolve' => 'attendance.exception.resolve',
        'api/attendance/exceptions/{x}/ignore' => 'attendance.exception.resolve',
        'api/attendance/exceptions' => 'attendance.exception.view',
        'api/attendance/corrections/{x}/approve' => 'attendance.correction.approve',
        'api/attendance/corrections/{x}/reject' => 'attendance.correction.approve',
        'POST|api/attendance/corrections' => 'attendance.correction.create',
        'PUT|api/attendance/corrections/{x}' => 'attendance.correction.approve',
        'PATCH|api/attendance/corrections/{x}' => 'attendance.correction.approve',
        'api/attendance/corrections' => 'attendance.correction.view',
        'GET|api/attendance/locations' => ['attendance.view', 'attendance.location.manage'],
        'api/attendance/locations' => 'attendance.location.manage',
        'GET|api/attendance/devices' => ['attendance.view', 'attendance.device.manage'],
        'api/attendance/devices' => 'attendance.device.manage',
        'api/attendance/sync' => 'attendance.sync',
        'api/attendance/timesheets/export' => 'attendance.timesheet.export',
        'api/attendance/timesheets/generate' => 'attendance.timesheet.generate',
        'api/attendance/timesheets/{x}/lock' => 'attendance.timesheet.lock',
        'api/attendance/timesheets/{x}/unlock' => 'attendance.timesheet.lock',
        'api/attendance/timesheets' => 'attendance.timesheet.view',
        'GET|api/holidays' => ['attendance.view', 'attendance.holiday.manage'],
        'api/holidays' => 'attendance.holiday.manage',
        // Reads open to attendance.view so view-only roles can load the
        // tabs; the generic rules below keep writes on the manage codes.
        'GET|api/shift-definitions' => ['attendance.view', 'attendance.shift.manage', 'attendance.assignment.manage'],
        'GET|api/shift-assignments' => ['attendance.view', 'attendance.assignment.manage'],
        'api/shift-definitions' => 'attendance.shift.manage',
        'api/shift-assignments' => 'attendance.assignment.manage',
        'api/devices/events' => 'attendance.device.ingest',

        // ── Activities ────────────────────────────────────────────────
        'api/activities/analytics' => 'activities.view',
        'api/activities/{x}/award-badge' => 'activities.badges.manage',
        'api/activities/{x}/cancel' => 'activities.manage',
        'api/activities/{x}/manual-check-in' => 'activities.manage',
        'api/activities/{x}/promote-waitlist' => 'activities.manage',
        'api/activities/{x}/publish' => 'activities.edit',
        // Door staff get the dedicated check_in grant (activities.manage
        // satisfies it via {ns}.manage expansion); activities.edit stays
        // accepted so existing roles keep working.
        'api/activities/{x}/check-in' => ['activities.edit', 'activities.check_in'],
        // Self-service actions on the caller's own rows — RSVP and
        // feedback write the user's own participant/feedback record, not
        // activity content, so the create grant was mislabeled.
        'POST|api/activities/{x}/rsvp' => 'activities.view',
        'POST|api/activities/{x}/feedback' => 'activities.view',
        'POST|api/activities/{x}/media' => 'activities.manage',
        'api/activities' => '@activities',
        'GET|api/activity-badges' => ['activities.view', 'activities.badges.manage'],
        'api/activity-badges' => 'activities.badges.manage',
        // R3 — file bytes are ACL'd by model scope (company+branch on
        // ActivityMedia); participants view media without manage rights.
        'GET|api/activity-media/{x}/file' => null,
        'api/activity-media' => 'activities.manage',
        'api/activity-participants' => 'activities.manage',

        // ── POS core ──────────────────────────────────────────────────
        // Holds are a terminal feature — parking/resuming carts is a core
        // cashier op, not management (cross-user deletes are owner-guarded
        // in the controller anyway). Reads take the pos_holds.view grant
        // (.manage satisfies it via expansion); writes stay on .manage.
        'GET|api/pos-holds' => ['pos_holds.view', 'pos_terminal.view'],
        'api/pos-holds' => ['pos_holds.manage', 'pos_terminal.view'],
        // Register reads: the Z/registry report viewers and the terminal's
        // own drawer checks only need read — open/close/movements stay on
        // .manage via the generic prefix.
        'GET|api/pos-registers' => ['pos_register.view', 'pos_reports.registry', 'pos_terminal.view'],
        'api/pos-registers' => 'pos_register.manage',

        // ── Offline POS ──────────────────────────────────────────────
        'api/ping' => null,                    // connectivity heartbeat — auth only
        'api/pos/offline-catalog' => 'sales.create',
        'api/offline/sync' => 'sales.create',  // per-item perms enforced inside

        // ── Catalog ───────────────────────────────────────────────────
        'api/product-categories/tree' => 'product_categories.view',
        'api/product-categories' => '@product_categories',
        'api/product-brands' => '@product_brands',
        'api/product-units' => '@product_units',
        'api/product-attributes/{x}/duplicate' => 'product_variations.create',
        'api/product-attributes' => '@product_variations',
        'api/warranty-policies' => '@product_warranties',
        'api/tax-rates' => '@tax_rates',
        'api/tax-reports' => 'pos_reports.tax',
        'api/products/import' => 'products.import',
        'api/products/import-preview' => 'products.import',
        'api/products/import-template' => 'products.import',
        'api/products/next-sku' => 'products.create',
        'api/products/locations' => 'products.view',
        'api/products' => '@products',
        // The whole opening-stock feature (read + write) sits behind its
        // dedicated grant — products.manage still satisfies it via the
        // {ns}.manage expansion. Mapping writes to products.manage would
        // leave opening_stock holders with a page that always 403s.
        'api/opening-stock/next-reference' => 'products.opening_stock',
        'GET|api/opening-stock' => 'products.opening_stock',
        'api/opening-stock' => 'products.opening_stock',
        'api/stock-movements' => 'products.stock_movement',

        // ── Customers / suppliers ─────────────────────────────────────
        'api/customers/import' => 'customers.import',
        'api/customers/import-preview' => 'customers.import',
        'api/customers/import-template' => 'customers.import',
        'api/customers/next-code' => 'customers.create',
        'api/customers/{x}/balance' => 'customers.view',
        'api/customers' => '@customers',
        'api/customer-reports' => 'customers.reports',
        'api/suppliers/import' => 'suppliers.import',
        'api/suppliers/import-preview' => 'suppliers.import',
        'api/suppliers/import-template' => 'suppliers.import',
        'api/suppliers/next-code' => 'suppliers.create',
        'api/suppliers' => '@suppliers',
        'api/supplier-reports' => 'suppliers.reports',

        // ── Purchases / stock ops ─────────────────────────────────────
        'api/purchase-orders/next-po-number' => 'purchases.order.create',
        'api/purchase-orders/supplier-product-price' => 'purchases.order.create',
        'api/purchase-orders/{x}/payments' => 'purchases.order.payment',
        'api/purchase-orders' => '@purchases.order',
        'api/grns/next-grn-number' => 'purchases.receive.create',
        'api/grns/po-for-receiving/{x}' => 'purchases.receive.view',
        'GET|api/grns' => 'purchases.completed.view',
        'POST|api/grns' => 'purchases.receive.create',
        'PUT|api/grns/{x}' => 'purchases.completed.edit',
        'PATCH|api/grns/{x}' => 'purchases.completed.edit',
        'DELETE|api/grns/{x}' => 'purchases.completed.delete',
        'api/grns' => 'purchases.completed.view',
        'api/stock-transfers/branches' => 'stock_transfer.create',
        'api/stock-transfers/next-transfer-no' => 'stock_transfer.create',
        'api/stock-transfers/search-products' => 'stock_transfer.create',
        'api/stock-transfers/{x}/dispatch' => 'stock_transfer.dispatch',
        'api/stock-transfers/{x}/receive' => 'stock_transfer.receive',
        'api/stock-transfers/{x}/cancel' => 'stock_transfer.cancel',
        'api/stock-transfers/{x}/pdf' => 'stock_transfer.print',
        'api/stock-transfers' => '@stock_transfer',
        'api/stock-adjustments/next-reference' => 'stock_adjustment.create',
        'api/stock-adjustments/product-stock' => 'stock_adjustment.create',
        'api/stock-adjustments/{x}/post' => 'stock_adjustment.post',
        'api/stock-adjustments/{x}/cancel' => 'stock_adjustment.cancel',
        'api/stock-adjustments/{x}/pdf' => 'stock_adjustment.print',
        'api/stock-adjustments' => '@stock_adjustment',

        // ── Sales ─────────────────────────────────────────────────────
        'api/sales/next-draft-no' => 'sales.create',
        'api/sales/next-invoice-no' => 'sales.create',
        'api/sales/search-products' => 'sales.create',
        'api/sales/customer-product-price' => 'sales.create',
        'api/sales/{x}/payments' => 'sales.payment',
        'api/sales/{x}/delivery-note' => 'sales.print',
        'api/sales/{x}/packing-slip' => 'sales.print',
        'api/sales/{x}/pdf' => 'sales.print',
        'api/sales/{x}/returnable' => ['sales.return', 'sales_returns.manage'],
        'api/sales/{x}/complete' => 'sales.edit',
        'api/sales/{x}/make-draft' => 'sales.edit_completed',
        'api/sales/{x}/make-proforma' => 'sales.edit',
        'api/sales/{x}/convert-to-quotation' => 'sales.edit',
        'api/sales' => '@sales',
        'api/sales-returns/{x}/cancel' => 'sales_returns.manage',
        'api/sale-refunds/{x}/mark-paid' => 'sales_returns.manage',
        'api/sale-exchanges' => ['sales.return', 'sales_returns.manage'],
        // Manage is a true superset of the clerk grant — a returns manager
        // must be able to view/create/print the records they govern.
        'api/sales-returns/{x}/pdf' => ['sales.return', 'sales_returns.manage'],
        'PUT|api/sales-returns/{x}' => 'sales_returns.manage',
        'PATCH|api/sales-returns/{x}' => 'sales_returns.manage',
        'DELETE|api/sales-returns/{x}' => 'sales_returns.manage',
        'api/sales-returns' => ['sales.return', 'sales_returns.manage'],
        'api/proformas/next-proforma-no' => 'proforma.create',
        'api/proformas/search-products' => 'proforma.create',
        'api/proformas/{x}/accept' => 'proforma.edit',
        'api/proformas/{x}/reject' => 'proforma.edit',
        'api/proformas/{x}/send' => 'proforma.edit',
        'api/proformas/{x}/convert' => 'proforma.edit',
        'api/proformas/{x}/pdf' => 'proforma.view',
        'api/proformas' => '@proforma',
        'api/quotations/next-quote-no' => 'quotations.create',
        'api/quotations/search-products' => 'quotations.create',
        'api/quotations/{x}/convert' => 'quotations.edit',
        'api/quotations/{x}/send' => 'quotations.edit',
        'api/quotations/{x}/pdf' => 'quotations.view',
        'api/quotations' => '@quotations',

        // ── Expenses ──────────────────────────────────────────────────
        'api/expense-categories' => 'expense.manage_categories',
        'api/expenses/next-number' => 'expense.create',
        'api/expenses/{x}/approve' => 'expense.approve',
        'api/expenses/{x}/reject' => 'expense.approve',
        'api/expenses/{x}/cancel' => 'expense.cancel',
        'api/expenses/{x}/submit' => 'expense.edit',
        'GET|api/expenses/{x}/payments' => 'expense.view',
        'api/expenses/{x}/payments' => 'expense.pay',
        'GET|api/expenses/{x}/attachments' => 'expense.view',
        'api/expenses/{x}/attachments' => 'expense.edit',
        'api/expenses/{x}/pdf' => 'expense.view',
        'api/expenses' => '@expense',

        // ── Reports ───────────────────────────────────────────────────
        'api/payslip-reports' => 'reports.payslips',
        'api/leave-reports' => 'reports.leave',
        'api/weekly-plan-reports' => 'reports.weekly_plan',
        'api/allowance-reports' => 'reports.allowance',
        'api/deduction-reports' => 'reports.deduction',
        'api/salary-distribution-reports' => 'reports.salary_distribution',
        'api/sales-reports' => 'pos_reports.sales',
        'api/purchase-reports' => 'pos_reports.purchases',
        'api/batch-expiry-reports' => 'pos_reports.batch_expiry',
        'api/purchase-payment-reports' => 'pos_reports.purchase_payment',
        'api/sale-payment-reports' => 'pos_reports.sale_payment',
        'api/adjustment-reports' => 'pos_reports.adjustment',
        'api/product-sale-reports' => 'pos_reports.product_sale',
        'api/product-trend-reports' => 'pos_reports.product_trend',
        'api/product-purchase-reports' => 'pos_reports.product_purchase',
        'api/product-reports' => 'pos_reports.product',
        'api/stock-reports' => 'pos_reports.stock',
        'api/dead-stock-reports' => 'pos_reports.dead_stock',
        'api/profit-loss-reports' => 'pos_reports.profit_loss',

        // Accounting endpoints moved to Modules/Accounting under the
        // accounting/api/* prefix — gated by its own permission middleware.
    ];

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if (!str_starts_with($request->path(), 'api/')) {
            return $next($request);
        }

        $user = Auth::user();

        if (!$user) {
            // Unauthenticated — the route's auth middleware (or device.auth)
            // handles rejection.
            return $next($request);
        }

        $required = $permissions !== []
            ? array_values($permissions)
            : $this->requiredPermissions($request);

        if ($required === null) {
            // Mapped as open to any authenticated user.
            return $next($request);
        }

        if ($required === []) {
            Log::warning('CheckPermission: no permission mapping for API route, denying.', [
                'method' => $request->method(),
                'path' => $request->path(),
                'user_id' => $user->id,
            ]);

            return response()->json(['message' => __('Forbidden.')], 403);
        }

        if ($user->hasPermission($required)) {
            return $next($request);
        }

        // F9 — the 403 body intentionally omits which codes were required;
        // echoing them back maps the permission topology for an attacker.
        return response()->json([
            'message' => __('You do not have permission to perform this action.'),
        ], 403);
    }

    /**
     * Resolve the required permission code(s) for a request from ROUTE_MAP.
     * Returns null for "any authenticated user", [] when unmapped, or a
     * non-empty list of acceptable codes.
     *
     * @return list<string>|null
     */
    protected function requiredPermissions(Request $request): ?array
    {
        $path = $request->path();
        $method = $request->method();

        $bestGeneric = null;
        $bestMethod = null;
        $bestGenericLen = -1;
        $bestMethodLen = -1;

        foreach (self::ROUTE_MAP as $pattern => $value) {
            $ruleMethod = null;
            $rulePath = $pattern;

            if (str_contains($pattern, '|')) {
                [$ruleMethod, $rulePath] = explode('|', $pattern, 2);
            }

            if (!self::pathMatches($rulePath, $path)) {
                continue;
            }

            $len = substr_count($rulePath, '/');

            if ($ruleMethod !== null && $ruleMethod === $method) {
                if ($len >= $bestMethodLen) {
                    $bestMethodLen = $len;
                    $bestMethod = $value;
                }
            } elseif ($ruleMethod === null) {
                if ($len >= $bestGenericLen) {
                    $bestGenericLen = $len;
                    $bestGeneric = $value;
                }
            }
        }

        // Longest match wins; a method-specific rule wins ties.
        $value = $bestMethodLen >= $bestGenericLen ? $bestMethod : $bestGeneric;

        if ($bestMethodLen < 0 && $bestGenericLen < 0) {
            return [];
        }

        if ($value === null) {
            return null;
        }

        if (is_string($value) && str_starts_with($value, '@')) {
            return [substr($value, 1) . '.' . self::methodAction($method)];
        }

        return is_array($value) ? $value : [$value];
    }

    /**
     * Segment-wise prefix match: every pattern segment must equal the
     * corresponding path segment, except '{x}' which matches anything.
     */
    private static function pathMatches(string $pattern, string $path): bool
    {
        $pSegs = explode('/', $pattern);
        $uSegs = explode('/', $path);

        if (count($pSegs) > count($uSegs)) {
            return false;
        }

        foreach ($pSegs as $i => $seg) {
            if ($seg !== '{x}' && $seg !== $uSegs[$i]) {
                return false;
            }
        }

        return true;
    }

    private static function methodAction(string $method): string
    {
        return match ($method) {
            'POST' => 'create',
            'PUT', 'PATCH' => 'edit',
            'DELETE' => 'delete',
            default => 'view',
        };
    }
}
