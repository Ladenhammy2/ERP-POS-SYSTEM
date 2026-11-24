<?php

namespace App\Http\Middleware;

use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side subscription gate for core features that are not plug-in
 * modules (see Modules::CORE_MODULES). Plug-in modules own their route
 * files and attach their own middleware (e.g. Accounting's
 * `accounting.permission:` alias); core HRM routes are scattered across
 * routes/web.php, so they are matched here by URL prefix instead.
 *
 * A company whose package excludes the module gets a 403 on every listed
 * endpoint — even for users holding the underlying permissions, the same
 * contract RequireAccountingPermission enforces. Prefixes match on
 * segment boundaries only (`api/employees` and `api/employees/...`), so
 * look-alike paths are never swept up.
 */
class EnforceModuleAccess
{
    /**
     * Required module keyed by every API path prefix that serves it.
     * Verified against routes/web.php — keep in sync when HRM endpoints
     * are added. Employee self-service keeps its non-HRM paths (profile,
     * customers, sales) open by listing the HRM ones explicitly.
     *
     * @var array<string, list<string>>
     */
    private const MODULE_PATHS = [
        'HRM' => [
            // HRM dashboard widgets
            'api/dashboard/stats',
            'api/dashboard/payroll-overview',
            // People
            'api/employees',
            'api/departments',
            // Payroll & compensation
            'api/payroll-periods',
            'api/payslips',
            'api/payslip-reports',
            'api/advance-salary-requests',
            'api/allowances',
            'api/employee-allowances',
            'api/allowance-reports',
            'api/deductions',
            'api/employee-deductions',
            'api/deduction-reports',
            'api/salary-distribution-reports',
            // Leave
            'api/leave-types',
            'api/leave-balances',
            'api/leave-requests',
            'api/leave-reports',
            // Attendance
            'api/attendance',
            'api/shift-definitions',
            'api/shift-assignments',
            'api/holidays',
            'api/devices',
            // Planning & engagement
            'api/meetings',
            'api/weekly-plans',
            'api/weekly-plan-reports',
            'api/deliveries',
            'api/activities',
            'api/activity-participants',
            'api/activity-media',
            'api/activity-badges',
            // Documents
            'api/document-types',
            'api/documents',
            'api/document-audit-logs',
            // Employee self-service (HRM subset — profile/customers/sales stay open)
            'api/self/attendance',
            'api/self/payslips',
            'api/self/leave-balances',
            'api/self/leave-requests',
            'api/self/allowances',
            'api/self/deductions',
            'api/self/meetings',
            'api/self/advance-salary',
            'api/self/weekly-plans',
            'api/self/deliveries',
            'api/self/documents',
            'api/self/activities',
            'api/self/activity-badges',
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $module = $this->moduleFor($request->path());

        if ($module !== null && app()->bound('superadmin.gating')) {
            $enabled = Modules::cachedEnabledNamesFor(session('current_company_id'));

            if (! in_array($module, $enabled, true)) {
                return response()->json([
                    'message' => __('The :p1 module is not enabled for this company.', ['p1' => $module]),
                    'code' => 'module_disabled',
                    'module' => $module,
                ], 403);
            }
        }

        return $next($request);
    }

    private function moduleFor(string $path): ?string
    {
        $path = trim($path, '/');

        foreach (self::MODULE_PATHS as $module => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                    return $module;
                }
            }
        }

        return null;
    }
}
