<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use App\Http\Controllers\HRMbot\DepartmentController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\HRMbot\EmployeeController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\HRMbot\PayrollPeriodController;
use App\Http\Controllers\HRMbot\PayslipController;
use App\Http\Controllers\HRMbot\AllowanceController;
use App\Http\Controllers\HRMbot\EmployeeAllowanceController;
use App\Http\Controllers\HRMbot\DeductionController;
use App\Http\Controllers\HRMbot\EmployeeDeductionController;
use App\Http\Controllers\HRMbot\LeaveTypeController;
use App\Http\Controllers\HRMbot\LeaveBalanceController;
use App\Http\Controllers\HRMbot\LeaveRequestController;
use App\Http\Controllers\HRMbot\WeeklyPlanController;
use App\Http\Controllers\HRMbot\EmployeeWeeklyPlanController;
use App\Http\Controllers\HRMbot\DeliveryController;
use App\Http\Controllers\HRMbot\EmployeeDeliveryController;
use App\Http\Controllers\HRMbot\EmployeeSelfServiceController;
use App\Http\Controllers\HRMbot\DocumentTypeController;
use App\Http\Controllers\HRMbot\DocumentController;
use App\Http\Controllers\HRMbot\EmployeeDocumentController;
use App\Http\Controllers\HRMbot\DocumentAuditLogController;
use App\Http\Controllers\HRMbot\AuditLogController;
use App\Http\Controllers\HRMbot\AttendanceEventController;
use App\Http\Controllers\HRMbot\AttendanceDailyController;
use App\Http\Controllers\HRMbot\AttendanceOfflineQueueController;
use App\Http\Controllers\HRMbot\EmployeeAttendanceController;
use App\Http\Controllers\HRMbot\ShiftDefinitionController;
use App\Http\Controllers\HRMbot\EmployeeShiftAssignmentController;
use App\Http\Controllers\HRMbot\HolidayController;
use App\Http\Controllers\HRMbot\AttendanceExceptionController;
use App\Http\Controllers\HRMbot\AttendanceCorrectionController;
use App\Http\Controllers\HRMbot\EmployeeAttendanceCorrectionController;
use App\Http\Controllers\HRMbot\AttendanceLocationController;
use App\Http\Controllers\HRMbot\DeviceEventController;
use App\Http\Controllers\HRMbot\AttendanceTimesheetController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HRMbot\PayslipReportController;
use App\Http\Controllers\HRMbot\LeaveReportController;
use App\Http\Controllers\HRMbot\MeetingController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\HRMbot\AdvanceSalaryRequestController;
use App\Http\Controllers\HRMbot\WeeklyPlanReportController;
use App\Http\Controllers\HRMbot\AllowanceReportController;
use App\Http\Controllers\HRMbot\DeductionReportController;
use App\Http\Controllers\HRMbot\SalaryDistributionReportController;
use App\Http\Controllers\HRMbot\ActivityController;
use App\Http\Controllers\HRMbot\ActivityParticipantController;
use App\Http\Controllers\HRMbot\ActivityMediaController;
use App\Http\Controllers\HRMbot\ActivityFeedbackController;
use App\Http\Controllers\HRMbot\ActivityBadgeController;
use App\Http\Controllers\POSbot\ProductCategoryController;
use App\Http\Controllers\POSbot\ProductBrandController;
use App\Http\Controllers\POSbot\ProductUnitController;
use App\Http\Controllers\POSbot\ProductAttributeController;
use App\Http\Controllers\POSbot\WarrantyPolicyController;
use App\Http\Controllers\POSbot\TaxRateController;
use App\Http\Controllers\POSbot\TaxReportController;
use App\Http\Controllers\POSbot\PosDashboardController;
use App\Http\Controllers\POSbot\CustomerController;
use App\Http\Controllers\POSbot\CustomerImportController;
use App\Http\Controllers\POSbot\SupplierController;
use App\Http\Controllers\POSbot\SupplierImportController;
use App\Http\Controllers\POSbot\ProductController;
use App\Http\Controllers\POSbot\ProductImportController;
use App\Http\Controllers\POSbot\OpeningStockController;
use App\Http\Controllers\POSbot\StockAdjustmentController;
use App\Http\Controllers\POSbot\StockMovementController;
use App\Http\Controllers\POSbot\ExpenseController;
use App\Http\Controllers\POSbot\ExpensePaymentController;
use App\Http\Controllers\POSbot\ExpenseCategoryController;
use App\Http\Controllers\POSbot\PurchaseOrderController;
use App\Http\Controllers\POSbot\GoodsReceivedNoteController;
use App\Http\Controllers\POSbot\PurchasePaymentController;
use App\Http\Controllers\POSbot\SaleController;
use App\Http\Controllers\POSbot\SalePaymentController;
use App\Http\Controllers\POSbot\SalesReturnController;
use App\Http\Controllers\POSbot\OfflineSyncController;
use App\Http\Controllers\POSbot\PosHoldController;
use App\Http\Controllers\POSbot\PosRegisterController;
use App\Http\Controllers\POSbot\TrashController;
use App\Http\Controllers\POSbot\SaleReportController;
use App\Http\Controllers\POSbot\PurchaseReportController;
use App\Http\Controllers\POSbot\BatchExpiryReportController;
use App\Http\Controllers\POSbot\AdjustmentReportController;
use App\Http\Controllers\POSbot\ProductSaleReportController;
use App\Http\Controllers\POSbot\ProductTrendReportController;
use App\Http\Controllers\POSbot\ProductPurchaseReportController;
use App\Http\Controllers\POSbot\ProductReportController;
use App\Http\Controllers\POSbot\StockReportController;
use App\Http\Controllers\POSbot\DeadStockReportController;
use App\Http\Controllers\POSbot\SalePaymentReportController;
use App\Http\Controllers\POSbot\PurchasePaymentReportController;
use App\Http\Controllers\POSbot\CustomerReportController;
use App\Http\Controllers\POSbot\SupplierReportController;
use App\Http\Controllers\POSbot\ProfitLossReportController;
use App\Http\Controllers\POSbot\EmployeeSaleController;
use App\Http\Controllers\POSbot\QuotationController;
use App\Http\Controllers\POSbot\ProformaController;
use App\Http\Controllers\POSbot\StockTransferController;
use App\Models\Role;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;

Route::get('/api/company/current', [CompanyController::class, 'current'])->middleware(['web', 'auth']);
Route::get('/api/companies/search', [CompanyController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/modules/enabled', [\App\Http\Controllers\ModuleController::class, 'enabled'])->middleware(['web', 'auth']);
Route::get('/api/modules', [\App\Http\Controllers\ModuleController::class, 'manifests'])->middleware(['web', 'auth']);

// Dashboard Stats
Route::get('/api/dashboard/stats', [DashboardController::class, 'stats'])->middleware(['web', 'auth']);
Route::get('/api/dashboard/payroll-overview', [DashboardController::class, 'payrollOverview'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard', [PosDashboardController::class, 'dashboard'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/stats', [PosDashboardController::class, 'stats'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/monthly-sales-trend', [PosDashboardController::class, 'monthlySalesTrend'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/stock-reorder-alerts', [PosDashboardController::class, 'stockReorderAlerts'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/expiry-alerts', [PosDashboardController::class, 'expiryAlerts'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/recent-sales', [PosDashboardController::class, 'recentSales'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/recent-purchases', [PosDashboardController::class, 'recentPurchases'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/top-customers', [PosDashboardController::class, 'topCustomers'])->middleware(['web', 'auth']);
Route::get('/api/pos/dashboard/top-suppliers', [PosDashboardController::class, 'topSuppliers'])->middleware(['web', 'auth']);

// Payslip Reports
Route::get('/api/payslip-reports/summary', [PayslipReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/payslip-reports/charts', [PayslipReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/payslip-reports/department-cost', [PayslipReportController::class, 'departmentCost'])->middleware(['web', 'auth']);
Route::get('/api/payslip-reports/employee-details', [PayslipReportController::class, 'employeeDetails'])->middleware(['web', 'auth']);
Route::get('/api/payslip-reports/top-earners', [PayslipReportController::class, 'topEarners'])->middleware(['web', 'auth']);

// Leave Reports
Route::get('/api/leave-reports/charts', [LeaveReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/leave-reports/balance-summary', [LeaveReportController::class, 'leaveBalanceSummary'])->middleware(['web', 'auth']);
Route::get('/api/leave-reports/request-statistics', [LeaveReportController::class, 'leaveRequestStatistics'])->middleware(['web', 'auth']);
Route::get('/api/leave-reports/top-leave-users', [LeaveReportController::class, 'topLeaveUsers'])->middleware(['web', 'auth']);

// Weekly Plan Reports
Route::get('/api/weekly-plan-reports/summary', [WeeklyPlanReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/charts', [WeeklyPlanReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/by-employee', [WeeklyPlanReportController::class, 'byEmployee'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/by-department', [WeeklyPlanReportController::class, 'byDepartment'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/change-logs', [WeeklyPlanReportController::class, 'changeLogs'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/top-completers', [WeeklyPlanReportController::class, 'topCompleters'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plan-reports/all-plans', [WeeklyPlanReportController::class, 'allPlans'])->middleware(['web', 'auth']);

// Allowance Reports
Route::get('/api/allowance-reports/summary', [AllowanceReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/charts', [AllowanceReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/by-type', [AllowanceReportController::class, 'byType'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/by-department', [AllowanceReportController::class, 'byDepartment'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/all-assignments', [AllowanceReportController::class, 'allAssignments'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/payslip-execution', [AllowanceReportController::class, 'payslipExecution'])->middleware(['web', 'auth']);
Route::get('/api/allowance-reports/top-employees', [AllowanceReportController::class, 'topEmployees'])->middleware(['web', 'auth']);

// Deduction Reports
Route::get('/api/deduction-reports/summary', [DeductionReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/charts', [DeductionReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/by-type', [DeductionReportController::class, 'byType'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/by-department', [DeductionReportController::class, 'byDepartment'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/all-assignments', [DeductionReportController::class, 'allAssignments'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/payslip-execution', [DeductionReportController::class, 'payslipExecution'])->middleware(['web', 'auth']);
Route::get('/api/deduction-reports/top-employees', [DeductionReportController::class, 'topEmployees'])->middleware(['web', 'auth']);

// Salary Distribution Reports
Route::get('/api/salary-distribution-reports/summary', [SalaryDistributionReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/charts', [SalaryDistributionReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/by-department', [SalaryDistributionReportController::class, 'byDepartment'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/by-job-title', [SalaryDistributionReportController::class, 'byJobTitle'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/by-employment-type', [SalaryDistributionReportController::class, 'byEmploymentType'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/all-employees', [SalaryDistributionReportController::class, 'allEmployees'])->middleware(['web', 'auth']);
Route::get('/api/salary-distribution-reports/top-earners', [SalaryDistributionReportController::class, 'topEarners'])->middleware(['web', 'auth']);
Route::post('/api/company/switch/{id}', [CompanyController::class, 'switch'])->middleware(['web', 'auth']);
Route::get('/api/companies', [CompanyController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/companies', [CompanyController::class, 'create'])->middleware(['web', 'auth', 'throttle:upload']);
Route::put('/api/companies/{id}', [CompanyController::class, 'update'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/companies/{id}', [CompanyController::class, 'update'])->middleware(['web', 'auth', 'throttle:upload']);
Route::delete('/api/companies/{id}', [CompanyController::class, 'destroy'])->middleware(['web', 'auth']);

// Branch routes
Route::get('/api/branch/current', [BranchController::class, 'current'])->middleware(['web', 'auth']);
Route::post('/api/branch/switch/{id}', [BranchController::class, 'switch'])->middleware(['web', 'auth']);
Route::post('/api/branch/clear', [BranchController::class, 'clear'])->middleware(['web', 'auth']);
Route::get('/api/branches', [BranchController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/branches/accessible', [BranchController::class, 'accessible'])->middleware(['web', 'auth']);
Route::get('/api/branches/search', [BranchController::class, 'search'])->middleware(['web', 'auth']);
Route::post('/api/branches', [BranchController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/branches/{id}', [BranchController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/branches/{id}', [BranchController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/branches/{id}', [BranchController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/branches/{id}', [BranchController::class, 'show'])->middleware(['web', 'auth'])->whereNumber('id');

Route::get('/', function () {
    return view('app');
});

// CSRF recovery — the SPA's 419 interceptor calls this, then retries the
// failed request once. The response also re-issues the XSRF-TOKEN cookie
// (VerifyCsrfToken adds it to every web response), which axios sends back
// automatically. Outside api/* so CheckPermission/ApiRateLimit don't apply;
// guest-reachable by design (an expired session is the whole point).
Route::get('/csrf-token', fn () => response()->json(['csrf_token' => csrf_token()]))
    ->middleware('throttle:30,1,csrf.');

// CSP violation sink for the Report-Only header — browsers POST here with
// no CSRF token (excepted in bootstrap/app.php); throttled so a noisy page
// can't flood the log. Body is capped before logging.
Route::post('/api/csp-report', function (Request $request) {
    $report = $request->json('csp-report');
    if (is_array($report)) {
        \Illuminate\Support\Facades\Log::warning('csp.violation', [
            'document' => mb_substr((string) ($report['document-uri'] ?? ''), 0, 200),
            'directive' => mb_substr((string) ($report['violated-directive'] ?? $report['effective-directive'] ?? ''), 0, 120),
            'blocked' => mb_substr((string) ($report['blocked-uri'] ?? ''), 0, 200),
            'source' => mb_substr((string) ($report['source-file'] ?? ''), 0, 200),
            'ip' => $request->ip(),
        ]);
    }

    return response()->noContent();
})->middleware('throttle:60,1,csp-report.');

Route::post('/api/login', function (Request $request) {
    $credentials = $request->validate([
        'email' => ['required', 'email'],
        'password' => ['required'],
    ]);

    // U8 — cumulative account lockout. The per-minute throttle alone still
    // allows ~7,200 tries/day on one account; repeated failures lock it.
    // The lock is enforced AFTER Auth::attempt so a locked account gets the
    // same timeboxed "Invalid credentials" as a bad password — announcing
    // the lock would confirm the account exists (enumeration via lockout).
    $loginUser = \App\Models\User::where('email', $credentials['email'])->first();
    $isLocked = $loginUser && $loginUser->locked_until?->isFuture();

    if (!Auth::attempt($credentials)) {
        // Log failed login attempts for attack visibility.
        // Only log when the email matches a real user with a resolvable
        // company — accessibleCompanies() covers branch-only users who have
        // no company_user row, and audit_logs.company_id is NOT NULL.
        $failedUser = $loginUser;

        // U8 — count failures on real accounts; trip the lock at the
        // configured threshold and audit the lockout itself. Attempts
        // against an already-locked account do NOT count — otherwise an
        // attacker could keep tripping the lock and hold it indefinitely.
        if ($failedUser && !$isLocked) {
            $failedUser->increment('failed_login_count');

            if ($failedUser->failed_login_count >= (int) config('security.lockout_threshold', 20)) {
                // U8 — escalating window: each repeat trip doubles the base
                // duration (30 → 60 → 120 min, capped at 4× base) so an
                // attacker who waits out one lock pays progressively more
                // for the next. lockout_count survives past locked_until —
                // it's cleared only by a real sign-in or an admin unlock.
                $lockoutCount = ((int) $failedUser->lockout_count) + 1;
                $minutes = (int) config('security.lockout_minutes', 30)
                    * min(2 ** ($lockoutCount - 1), 4);

                $failedUser->forceFill([
                    'locked_until' => now()->addMinutes($minutes),
                    'failed_login_count' => 0,
                    'lockout_count' => $lockoutCount,
                ])->save();

                pay_audit_auth_event($failedUser, $request, 'account_locked',
                    "Account \"{$failedUser->name}\" locked for {$minutes} minutes"
                    . " after repeated failed logins (lock #{$lockoutCount})");
            }
        }

        $failedCompany = $failedUser?->accessibleCompanies()->first();
        if ($failedUser && $failedCompany) {
            AuditLog::create([
                'company_id' => $failedCompany?->id,
                'user_id' => $failedUser->id,
                'module' => 'auth',
                'action' => 'login_failed',
                'subject_type' => 'User',
                'subject_id' => $failedUser->id,
                'subject_name' => $failedUser->name,
                'description' => 'Failed login attempt for "' . $request->input('email') . '"',
                'old_values' => null,
                'new_values' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json(['message' => 'Invalid credentials'], 401);
    }

    $user = Auth::user();

    // U8 — correct password on a locked account still refuses, but with the
    // identical 401 the failure path returns: the response (and Auth::attempt's
    // timebox) is indistinguishable from "wrong password on any email", so the
    // lock state can't confirm account existence. The denial is still audited.
    if ($isLocked) {
        pay_audit_auth_event($user, $request, 'login_denied',
            "Login denied for \"{$user->name}\" — account locked until {$user->locked_until->format('H:i')}");

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Invalid credentials',
            'csrf_token' => csrf_token(),
        ], 401);
    }

    // U1 — deactivated accounts never get a session. Auth::attempt only
    // verifies the password; without this gate a suspended/ex-employee
    // logs in fully.
    if (($user->status ?? 'active') !== 'active') {
        $deniedCompanyId = $user->accessibleCompanies()->first()?->id;
        if ($deniedCompanyId) {
            AuditLog::create([
                'company_id' => $deniedCompanyId,
                'user_id' => $user->id,
                'module' => 'auth',
                'action' => 'login_denied',
                'subject_type' => 'User',
                'subject_id' => $user->id,
                'subject_name' => $user->name,
                'description' => "Login denied for \"{$user->name}\" — account is deactivated",
                'old_values' => null,
                'new_values' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The session (and its token) was just rotated — hand the new token
        // back so the login screen's next attempt doesn't 419.
        return response()->json([
            'message' => 'This account has been deactivated. Contact an administrator.',
            'csrf_token' => csrf_token(),
        ], 403);
    }

    // Self-registered owners must verify their email before they get a
    // session at all — the flag is only set on public-registration
    // accounts, so admin-created users are unaffected.
    if ($user->email_verification_required && $user->email_verified_at === null) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Email not verified — please verify your email before logging in.',
            'code' => 'email_unverified',
            'csrf_token' => csrf_token(),
        ], 403);
    }

    $request->session()->regenerate();

    return pay_finalize_login($request, $user);
})->middleware(['web', 'throttle:login']);

// Password self-service: request a reset link, then consume it. The
// request endpoint ALWAYS answers 200 with the same message — no
// account enumeration. Tokens are single-use, hashed, and expire in 60
// minutes; a consumed token revokes every live session for that user.
Route::post('/api/forgot-password', function (Request $request) {
    $data = $request->validate(['email' => ['required', 'email']]);

    $user = \App\Models\User::where('email', $data['email'])->first();
    if ($user && ($user->status ?? 'active') === 'active') {
        // Resend debounce — a token <60s old isn't replaced, so repeated
        // requests can't spam the inbox even though the response lies.
        $existing = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $user->email)->first();

        if (! $existing || now()->diffInSeconds(\Carbon\Carbon::parse($existing->created_at)) > 60) {
            $token = \Illuminate\Support\Str::random(64);
            \Illuminate\Support\Facades\DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                ['token' => \Illuminate\Support\Facades\Hash::make($token), 'created_at' => now()]
            );

            $resetUrl = rtrim(config('app.url'), '/').'/?reset_token='.$token.'&email='.urlencode($user->email);
            \Illuminate\Support\Facades\Mail::to($user->email)->send(
                new \App\Mail\PasswordResetLink($user->name, $resetUrl, 60)
            );

            pay_audit_auth_event($user, $request, 'password_reset_requested',
                "Password reset link requested for \"{$user->name}\"");
        }
    }

    return response()->json([
        'message' => 'If that email belongs to an account, a reset link is on its way.',
    ]);
})->middleware(['web', 'throttle:password-reset']);

Route::post('/api/reset-password', function (Request $request) {
    $data = $request->validate([
        'email' => ['required', 'email'],
        'token' => ['required', 'string', 'size:64'],
        'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::default(), 'confirmed'],
    ]);

    $row = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
        ->where('email', $data['email'])->first();

    $valid = $row
        && \Carbon\Carbon::parse($row->created_at)->addMinutes(60)->isFuture()
        && \Illuminate\Support\Facades\Hash::check($data['token'], $row->token);

    if (! $valid) {
        return response()->json([
            'message' => 'This reset link is invalid or has expired. Request a new one.',
        ], 422);
    }

    $user = \App\Models\User::where('email', $data['email'])->first();
    if (! $user) {
        return response()->json(['message' => 'This reset link is invalid or has expired. Request a new one.'], 422);
    }

    \Illuminate\Support\Facades\DB::transaction(function () use ($user, $data, $request) {
        $user->forceFill([
            'password' => $data['password'],
            'failed_login_count' => 0,
            'locked_until' => null,
            'lockout_count' => 0,
        ])->save();

        \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $user->email)->delete();

        // Kill every live session — whoever was inside on the old
        // password is out immediately.
        if (config('session.driver') === 'database') {
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        pay_audit_auth_event($user, $request, 'password_reset',
            "Password reset via email link for \"{$user->name}\"");
    });

    return response()->json(['message' => 'Password reset. You can sign in with the new password.']);
})->middleware(['web', 'throttle:password-reset']);

// pay_finalize_login() and pay_audit_auth_event() live in app/helpers.php
// (required from bootstrap/app.php). Functions declared in THIS file do not
// exist under `php artisan route:cache` — the route file never executes and
// the serialized closures then fatally call undefined functions.

Route::post('/api/logout', function (Request $request) {
    $user = Auth::user();

    if ($user) {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => $user->id,
            'module' => 'auth',
            'action' => 'logout',
            'subject_type' => 'User',
            'subject_id' => $user->id,
            'subject_name' => $user->name,
            'description' => "User \"{$user->name}\" logged out",
            'old_values' => null,
            'new_values' => null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return response()->json([
        'message' => 'Logged out',
        'csrf_token' => csrf_token(),
    ]);
// Deliberately guest-reachable (an expired session still gets a fresh CSRF
// token back) — the throttle caps session invalidate/regenerate churn.
})->middleware('throttle:20,1,logout.');

Route::post('/api/auth/change-password', function (Request $request) {
    $request->validate([
        'current_password' => ['required'],
        'new_password' => ['required', 'string', \Illuminate\Validation\Rules\Password::default(), 'confirmed'],
    ]);

    $user = $request->user();

    if (!Hash::check($request->current_password, $user->password)) {
        return response()->json(['message' => 'Current password is incorrect.'], 422);
    }

    $user->forceFill([
        'password' => $request->new_password,
        // SA-01 — rotation satisfied; the ForcePasswordChange gate lifts.
        'force_password_change' => false,
    ])->save();

    // U6 — a password change invalidates every OTHER session: an attacker
    // who was inside (or the user's own forgotten terminals) loses access.
    \App\Support\SessionKiller::forUser($user->id, $request->session()->getId());
    $user->setRememberToken(Str::random(60));

    AuditLog::create([
        'company_id' => session('current_company_id'),
        'user_id' => $user->id,
        'module' => 'auth',
        'action' => 'password_change',
        'subject_type' => 'User',
        'subject_id' => $user->id,
        'subject_name' => $user->name,
        'description' => "User \"{$user->name}\" changed their password",
        'old_values' => null,
        'new_values' => null,
        'ip_address' => $request->ip(),
        'user_agent' => $request->userAgent(),
    ]);

    return response()->json(['message' => 'Password changed successfully.']);
})->middleware(['web', 'auth', 'throttle:password-change']);

// POS terminal lock — re-authenticates the signed-in user to unlock an
// idle terminal. Throttled like password-change; failures are audited so
// someone rattling an unattended drawer leaves a trace.
Route::post('/api/auth/verify-password', function (Request $request) {
    $request->validate([
        'password' => ['required', 'string'],
    ]);

    $user = $request->user();

    if (! Hash::check($request->password, $user->password)) {
        $companyId = session('current_company_id')
            ?? $user->accessibleCompanies()->first()?->id;
        if ($companyId) {
            AuditLog::create([
                'company_id' => $companyId,
                'user_id' => $user->id,
                'module' => 'auth',
                'action' => 'terminal_unlock_failed',
                'subject_type' => 'User',
                'subject_id' => $user->id,
                'subject_name' => $user->name,
                'description' => "Failed terminal unlock attempt for \"{$user->name}\"",
                'old_values' => null,
                'new_values' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json(['message' => 'Incorrect password.'], 422);
    }

    // SA-05 — the password.confirm middleware keys off this timestamp;
    // auth.password_timeout bounds how long one confirmation authorizes
    // sensitive actions. Login itself does not set it: a fresh session is
    // NOT a recent re-authentication.
    $request->session()->put('auth.password_confirmed_at', time());
    pay_audit_auth_event($user, $request, 'password_confirmed',
        "Password re-confirmed for \"{$user->name}\" (terminal unlock / sensitive-action gate)");

    return response()->json(['message' => 'Verified']);
})->middleware(['web', 'auth', 'throttle:password-change']);

Route::get('/api/user', function (Request $request) {
    if (!Auth::check()) {
        return response()->json(['user' => null], 401);
    }

    $user = $request->user();
    $userData = $user->only('id', 'name', 'email', 'role');
    // Role resolution + permission eager-load is ~3 queries; role in the key
    // self-invalidates role grants, the TTL covers permission-set edits.
    $userData['permissions'] = \Illuminate\Support\Facades\Cache::remember(
        "user:perm:{$user->id}:{$user->role}", now()->addSeconds(60),
        fn () => $user->permissionCodes()
    );
    $userData['is_admin'] = $user->isAdmin();
    $userData['is_superadmin'] = $user->isSuperadmin();
    $userData['impersonated_by'] = $request->session()->get('impersonator_id');
    $userData['role_expires_at'] = $user->role_expires_at;
    $userData['pending_role'] = $user->pending_role;
    // Self-registration gate — the SPA shows the verify-email screen
    // while this is set; EnsureEmailVerified blocks every other api/*.
    $userData['email_unverified'] = (bool) ($user->email_verification_required && $user->email_verified_at === null);
    $userData['force_password_change'] = (bool) $user->force_password_change;
    $userData['last_seen_update_version'] = $user->last_seen_update_version;

    $isEmployee = $user->role === 'employee';
    $userData['is_employee'] = $isEmployee;

    $employee = \App\Models\HRMbot\Employee::where('user_id', $user->id)->first();
    $userData['employee_id'] = $employee?->id;

    if ($isEmployee && $employee) {
        $userData['companies'] = collect([$employee->company])->filter()->values();
        $userData['current_company_id'] = $employee->company_id;
    } else {
        $userData['companies'] = $user->accessibleCompanies();
        $userData['current_company_id'] = session('current_company_id');
    }

    return response()->json([
        'user' => $userData,
    ]);
})->middleware(['web', 'auth']);

// "What's new" acknowledgement — the SPA posts the version of the release
// notes it just displayed, so the login modal surfaces each published
// update once per user. The client compares this column against the
// newest entry in modules/admin/systemUpdates.js; the server just stores
// the stamp (a user can only suppress the modal for themselves).
Route::post('/api/system-updates/seen', function (Request $request) {
    $data = $request->validate(['version' => ['required', 'string', 'max:40']]);

    $request->user()->forceFill(['last_seen_update_version' => $data['version']])->save();

    return response()->json(['message' => 'Update noted.']);
})->middleware(['web', 'auth']);

Route::get('/api/auth/profile', function (Request $request) {
    $user = $request->user()->load(['department', 'companies', 'branches']);
    $role = $user->resolvedRole();

    $data = $user->only('id', 'name', 'email', 'phone', 'role', 'role_expires_at', 'pending_role', 'status', 'department_id', 'created_at', 'last_login_at', 'last_login_ip');
    $data['department'] = $user->department;
    $data['companies'] = $user->accessibleCompanies();
    $data['branches'] = $user->branches;
    $data['role_name'] = $role?->name;
    $data['is_admin'] = $user->isAdmin();
    $data['is_superadmin'] = $user->isSuperadmin();
    $data['permissions'] = $user->permissionCodes();

    return response()->json(['data' => $data]);
})->middleware(['web', 'auth']);


Route::get('/api/users/search', [UserController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/users/{user}/lookup', [UserController::class, 'lookup'])->middleware(['web', 'auth']);
// F13 — maker-checker endpoints for queued elevated role grants.
Route::post('/api/users/{user}/approve-role', [UserController::class, 'approveRole'])->middleware(['web', 'auth']);
Route::post('/api/users/{user}/reject-role', [UserController::class, 'rejectRole'])->middleware(['web', 'auth']);
Route::post('/api/users/{user}/unlock', [UserController::class, 'unlock'])->middleware(['web', 'auth']);
Route::apiResource('/api/users', UserController::class)->middleware(['web', 'auth']);
Route::get('/api/departments/search', [DepartmentController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/departments/{department}/lookup', [DepartmentController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/departments', DepartmentController::class)->middleware(['web', 'auth']);
Route::get('/api/payroll-periods/search', [PayrollPeriodController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/payroll-periods/{payrollPeriod}/lookup', [PayrollPeriodController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/payroll-periods', PayrollPeriodController::class)->middleware(['web', 'auth']);
// F10 — the role catalog reveals the permission topology; it is only
// consulted by user/role management screens, so it requires one of the
// management permissions rather than mere authentication.
Route::get('/api/roles/search', [RoleController::class, 'search'])
    ->middleware(['web', 'auth', 'permission:roles.view,roles.manage,users.view,users.create,users.edit']);
// Same grant set as search — a label resolve is still role-catalog access.
Route::get('/api/roles/{role}/lookup', [RoleController::class, 'lookup'])
    ->middleware(['web', 'auth', 'permission:roles.view,roles.manage,users.view,users.create,users.edit']);
Route::apiResource('/api/roles', RoleController::class)->middleware(['web', 'auth']);
Route::post('/api/permissions/assign', [PermissionController::class, 'assign'])->middleware(['web', 'auth']);
// Must precede the apiResource — the literal segment would otherwise
// route-model-bind as {permission}. Serves the SoD pair list assign()
// enforces, so the Assign tab can mark conflicts before save.
Route::get('/api/permissions/sod-conflicts', [PermissionController::class, 'sodConflicts'])
    ->middleware(['web', 'auth', 'permission:permissions.assign']);
Route::apiResource('/api/permissions', PermissionController::class)->middleware(['web', 'auth']);
Route::get('/api/employees/search', [EmployeeController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/employees/{employee}/lookup', [EmployeeController::class, 'lookup'])->middleware(['web', 'auth']);
// R3 — private-disk photo, scoped by model binding (@employee →
// employees.view via ROUTE_MAP, same as the employee row itself).
Route::get('/api/employees/{employee}/photo', [EmployeeController::class, 'photo'])->middleware(['web', 'auth']);
Route::apiResource('/api/employees', EmployeeController::class)->middleware(['web', 'auth', 'throttle:upload']);
Route::get('/api/currencies/search', [CurrencyController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/currencies/{currency}/lookup', [CurrencyController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/currencies', CurrencyController::class)->middleware(['web', 'auth']);
Route::post('/api/meetings/{meeting}/postpone', [MeetingController::class, 'postpone'])->middleware(['web', 'auth']);
Route::post('/api/meetings/{meeting}/resume', [MeetingController::class, 'resume'])->middleware(['web', 'auth']);
Route::post('/api/meetings/{meeting}/cancel', [MeetingController::class, 'cancel'])->middleware(['web', 'auth']);
Route::post('/api/meetings/{meeting}/complete', [MeetingController::class, 'complete'])->middleware(['web', 'auth']);
Route::apiResource('/api/meetings', MeetingController::class)->middleware(['web', 'auth']);

Route::get('/api/notifications', [NotificationController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->middleware(['web', 'auth']);
Route::post('/api/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->middleware(['web', 'auth']);
Route::post('/api/notifications/{id}/unread', [NotificationController::class, 'markAsUnread'])->middleware(['web', 'auth']);
Route::delete('/api/notifications/{id}', [NotificationController::class, 'destroy'])->middleware(['web', 'auth']);

// Advance Salary Requests (admin)
Route::get('/api/advance-salary-requests', [AdvanceSalaryRequestController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/advance-salary-requests/{advanceSalaryRequest}', [AdvanceSalaryRequestController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/advance-salary-requests/{advanceSalaryRequest}/approve', [AdvanceSalaryRequestController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/advance-salary-requests/{advanceSalaryRequest}/reject', [AdvanceSalaryRequestController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/advance-salary-requests/{advanceSalaryRequest}/stall', [AdvanceSalaryRequestController::class, 'stall'])->middleware(['web', 'auth']);
Route::delete('/api/advance-salary-requests/{advanceSalaryRequest}', [AdvanceSalaryRequestController::class, 'destroy'])->middleware(['web', 'auth']);

Route::get('/api/payslips', [PayslipController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/payslips', [PayslipController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/payslips/{payslip}/pdf', [PayslipController::class, 'pdf'])->middleware(['web', 'auth']);
Route::post('/api/payslips/generate', [PayslipController::class, 'generate'])->middleware(['web', 'auth']);
Route::post('/api/payslips/regenerate', [PayslipController::class, 'regenerate'])->middleware(['web', 'auth']);
Route::get('/api/payslips/{payslip}', [PayslipController::class, 'show'])->middleware(['web', 'auth']);
Route::get('/api/payslips/{payslip}/edit', [PayslipController::class, 'edit'])->middleware(['web', 'auth']);
Route::put('/api/payslips/{payslip}', [PayslipController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/payslips/{payslip}', [PayslipController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/payslips/{payslip}', [PayslipController::class, 'destroy'])->middleware(['web', 'auth']);
Route::post('/api/payslips/{payslip}/approve', [PayslipController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/payslips/{payslip}/mark-paid', [PayslipController::class, 'markPaid'])->middleware(['web', 'auth']);
Route::post('/api/payslips/{payslip}/cancel', [PayslipController::class, 'cancel'])->middleware(['web', 'auth']);
Route::post('/api/payslips/{payslip}/return-to-draft', [PayslipController::class, 'returnToDraft'])->middleware(['web', 'auth']);

Route::get('/api/allowances/search', [AllowanceController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/allowances/analytics', [AllowanceController::class, 'analytics'])->middleware(['web', 'auth']);
Route::apiResource('/api/allowances', AllowanceController::class)->middleware(['web', 'auth']);
Route::get('/api/employee-allowances/employee/{employee}', [EmployeeAllowanceController::class, 'forEmployee'])->middleware(['web', 'auth']);
Route::apiResource('/api/employee-allowances', EmployeeAllowanceController::class)->middleware(['web', 'auth']);
Route::get('/api/deductions/search', [DeductionController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/deductions/analytics', [DeductionController::class, 'analytics'])->middleware(['web', 'auth']);
Route::apiResource('/api/deductions', DeductionController::class)->middleware(['web', 'auth']);
Route::get('/api/employee-deductions/employee/{employee}', [EmployeeDeductionController::class, 'forEmployee'])->middleware(['web', 'auth']);
Route::apiResource('/api/employee-deductions', EmployeeDeductionController::class)->middleware(['web', 'auth']);
Route::get('/api/leave-types/search', [LeaveTypeController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/leave-types/{leaveType}/lookup', [LeaveTypeController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/leave-types', LeaveTypeController::class)->middleware(['web', 'auth']);
Route::get('/api/leave-balances/employee/{employee}', [LeaveBalanceController::class, 'employeeBalances'])->middleware(['web', 'auth']);
Route::apiResource('/api/leave-balances', LeaveBalanceController::class)->middleware(['web', 'auth']);
Route::post('/api/leave-balances/bulk-allocate', [LeaveBalanceController::class, 'bulkAllocate'])->middleware(['web', 'auth']);
Route::get('/api/leave-requests/analytics', [LeaveRequestController::class, 'analytics'])->middleware(['web', 'auth']);
Route::get('/api/leave-requests/working-days', [LeaveRequestController::class, 'workingDays'])->middleware(['web', 'auth']);
Route::apiResource('/api/leave-requests', LeaveRequestController::class)->middleware(['web', 'auth']);
Route::post('/api/leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/leave-requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])->middleware(['web', 'auth']);

// Weekly Plans (admin)
Route::apiResource('/api/weekly-plans', WeeklyPlanController::class)->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/submit-review', [WeeklyPlanController::class, 'submitForReview'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/approve-plan', [WeeklyPlanController::class, 'approvePlan'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/reject-plan', [WeeklyPlanController::class, 'rejectPlan'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/approve-execution', [WeeklyPlanController::class, 'approveExecution'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/reject-execution', [WeeklyPlanController::class, 'rejectExecution'])->middleware(['web', 'auth']);
Route::get('/api/weekly-plans/{weeklyPlan}/changes', [WeeklyPlanController::class, 'changes'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/approve-day', [WeeklyPlanController::class, 'approveDay'])->middleware(['web', 'auth']);
Route::post('/api/weekly-plans/{weeklyPlan}/reject-day', [WeeklyPlanController::class, 'rejectDay'])->middleware(['web', 'auth']);

// Deliveries (admin)
Route::apiResource('/api/deliveries', DeliveryController::class)->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/submit-approval', [DeliveryController::class, 'submitForApproval'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/approve', [DeliveryController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/reject', [DeliveryController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/confirm-contact', [DeliveryController::class, 'confirmContact'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/dispatch', [DeliveryController::class, 'dispatch'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/mark-delivered', [DeliveryController::class, 'markDelivered'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/complete', [DeliveryController::class, 'complete'])->middleware(['web', 'auth']);
Route::post('/api/deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel'])->middleware(['web', 'auth']);
Route::get('/api/deliveries/{delivery}/tracking', [DeliveryController::class, 'tracking'])->middleware(['web', 'auth']);

// Employee Self-Service Portal
Route::get('/api/self/profile', [EmployeeSelfServiceController::class, 'profile'])->middleware(['web', 'auth']);
Route::get('/api/self/payslips', [EmployeeSelfServiceController::class, 'payslips'])->middleware(['web', 'auth']);
Route::get('/api/self/payslips/{id}', [EmployeeSelfServiceController::class, 'payslipShow'])->middleware(['web', 'auth']);
Route::get('/api/self/leave-balances', [EmployeeSelfServiceController::class, 'leaveBalances'])->middleware(['web', 'auth']);
Route::get('/api/self/leave-requests', [EmployeeSelfServiceController::class, 'leaveRequests'])->middleware(['web', 'auth']);
Route::get('/api/self/leave-requests/working-days', [EmployeeSelfServiceController::class, 'leaveRequestWorkingDays'])->middleware(['web', 'auth']);
Route::post('/api/self/leave-requests', [EmployeeSelfServiceController::class, 'storeLeaveRequest'])->middleware(['web', 'auth']);
Route::get('/api/self/allowances', [EmployeeSelfServiceController::class, 'allowances'])->middleware(['web', 'auth']);
Route::get('/api/self/deductions', [EmployeeSelfServiceController::class, 'deductions'])->middleware(['web', 'auth']);

// Employee Self-Service Meetings
Route::get('/api/self/meetings', [EmployeeSelfServiceController::class, 'meetings'])->middleware(['web', 'auth']);
Route::get('/api/self/meetings/{id}', [EmployeeSelfServiceController::class, 'meetingShow'])->middleware(['web', 'auth']);
Route::post('/api/self/meetings/{id}/rsvp', [EmployeeSelfServiceController::class, 'meetingRsvp'])->middleware(['web', 'auth']);

// Employee Self-Service Advance Salary
Route::get('/api/self/advance-salary', [EmployeeSelfServiceController::class, 'advanceSalaryRequests'])->middleware(['web', 'auth']);
Route::post('/api/self/advance-salary', [EmployeeSelfServiceController::class, 'storeAdvanceSalaryRequest'])->middleware(['web', 'auth']);

// Employee Self-Service Weekly Plans
Route::get('/api/self/weekly-plans', [EmployeeWeeklyPlanController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/self/weekly-plans/{id}', [EmployeeWeeklyPlanController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans', [EmployeeWeeklyPlanController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/self/weekly-plans/{id}', [EmployeeWeeklyPlanController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/save-day-plan', [EmployeeWeeklyPlanController::class, 'saveDayPlan'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/save-day-execution', [EmployeeWeeklyPlanController::class, 'saveDayExecution'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/submit-review', [EmployeeWeeklyPlanController::class, 'submitForReview'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/withdraw-submission', [EmployeeWeeklyPlanController::class, 'withdrawSubmission'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/save-review', [EmployeeWeeklyPlanController::class, 'saveReview'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/carry-over', [EmployeeWeeklyPlanController::class, 'carryOver'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/submit-execution', [EmployeeWeeklyPlanController::class, 'submitExecution'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/withdraw-execution', [EmployeeWeeklyPlanController::class, 'withdrawExecution'])->middleware(['web', 'auth']);
Route::delete('/api/self/weekly-plans/{id}', [EmployeeWeeklyPlanController::class, 'destroy'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/submit-day', [EmployeeWeeklyPlanController::class, 'submitDayForApproval'])->middleware(['web', 'auth']);
Route::post('/api/self/weekly-plans/{id}/withdraw-day', [EmployeeWeeklyPlanController::class, 'withdrawDaySubmission'])->middleware(['web', 'auth']);

// Minimal customer picker for self-service weekly plans — name/code only,
// no contact data (api/customers/search requires POS-facing permissions).
Route::get('/api/self/customers/search', [EmployeeWeeklyPlanController::class, 'customers'])->middleware(['web', 'auth']);
Route::get('/api/self/customers/{key}', [EmployeeWeeklyPlanController::class, 'customer'])->middleware(['web', 'auth']);

// Employee Self-Service Deliveries
Route::get('/api/self/deliveries', [EmployeeDeliveryController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/self/deliveries/{id}', [EmployeeDeliveryController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/self/deliveries', [EmployeeDeliveryController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/self/deliveries/{id}', [EmployeeDeliveryController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/self/deliveries/{id}/submit-approval', [EmployeeDeliveryController::class, 'submitForApproval'])->middleware(['web', 'auth']);
Route::post('/api/self/deliveries/{id}/cancel', [EmployeeDeliveryController::class, 'cancel'])->middleware(['web', 'auth']);
Route::delete('/api/self/deliveries/{id}', [EmployeeDeliveryController::class, 'destroy'])->middleware(['web', 'auth']);

// Employee Self-Service Sales (read-only, scoped to sales_person_id = Auth::id())
Route::get('/api/self/sales', [EmployeeSaleController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/self/sales/{id}', [EmployeeSaleController::class, 'show'])->middleware(['web', 'auth']);
Route::get('/api/self/sales/{id}/pdf', [EmployeeSaleController::class, 'pdf'])->middleware(['web', 'auth']);

// Document Types (admin)
Route::apiResource('/api/document-types', DocumentTypeController::class)->middleware(['web', 'auth']);

// Documents (admin/HR)
Route::get('/api/documents/dashboard', [DocumentController::class, 'dashboard'])->middleware(['web', 'auth']);
Route::get('/api/documents', [DocumentController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/documents/{id}', [DocumentController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/documents/{id}/approve', [DocumentController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/documents/{id}/reject', [DocumentController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/documents/{id}/request-changes', [DocumentController::class, 'requestChanges'])->middleware(['web', 'auth']);
Route::post('/api/documents/{id}/archive', [DocumentController::class, 'archive'])->middleware(['web', 'auth']);
Route::delete('/api/documents/{id}', [DocumentController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/documents/versions/{versionId}/download', [DocumentController::class, 'download'])->middleware(['web', 'auth']);
Route::get('/api/documents/versions/{versionId}/stream', [DocumentController::class, 'stream'])->middleware(['web', 'auth']);
// Short-lived signed download URL (assistant links) — same audited action,
// additionally gated by the signature expiry.
Route::get('/api/documents/versions/{versionId}/signed-download', [DocumentController::class, 'download'])->middleware(['web', 'auth', 'signed'])->name('documents.signedDownload');
Route::get('/api/documents/versions/{versionId}/signed-stream', [DocumentController::class, 'stream'])->middleware(['web', 'auth', 'signed'])->name('documents.signedStream');

// Document Audit Logs (admin)
Route::get('/api/document-audit-logs', [DocumentAuditLogController::class, 'index'])->middleware(['web', 'auth']);

// General Audit Logs
Route::get('/api/audit-logs', [AuditLogController::class, 'index'])->middleware(['web', 'auth']);

// Employee Self-Service Documents
Route::get('/api/self/documents/required', [EmployeeDocumentController::class, 'requiredDocuments'])->middleware(['web', 'auth']);
Route::get('/api/self/documents', [EmployeeDocumentController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/self/documents/{id}', [EmployeeDocumentController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/self/documents', [EmployeeDocumentController::class, 'store'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/self/documents/{id}/replace', [EmployeeDocumentController::class, 'replace'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/self/documents/{id}/withdraw', [EmployeeDocumentController::class, 'withdraw'])->middleware(['web', 'auth']);
Route::get('/api/self/documents/versions/{versionId}/download', [EmployeeDocumentController::class, 'download'])->middleware(['web', 'auth']);
Route::get('/api/self/documents/versions/{versionId}/signed-download', [EmployeeDocumentController::class, 'download'])->middleware(['web', 'auth', 'signed'])->name('self.documents.signedDownload');

// Admin Attendance
Route::post('/api/attendance/clock-in', [AttendanceEventController::class, 'clockIn'])->middleware(['web', 'auth']);
Route::post('/api/attendance/clock-out', [AttendanceEventController::class, 'clockOut'])->middleware(['web', 'auth']);
Route::post('/api/attendance/break/start', [AttendanceEventController::class, 'breakStart'])->middleware(['web', 'auth']);
Route::post('/api/attendance/break/end', [AttendanceEventController::class, 'breakEnd'])->middleware(['web', 'auth']);
Route::get('/api/attendance/events', [AttendanceEventController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/attendance/events/{attendanceEvent}', [AttendanceEventController::class, 'show'])->middleware(['web', 'auth']);
Route::get('/api/attendance/daily', [AttendanceDailyController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/attendance/daily/dashboard', [AttendanceDailyController::class, 'dashboard'])->middleware(['web', 'auth']);
Route::get('/api/attendance/daily/{attendanceDaily}', [AttendanceDailyController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/attendance/daily/{attendanceDaily}', [AttendanceDailyController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/attendance/daily/recalculate', [AttendanceDailyController::class, 'recalculate'])->middleware(['web', 'auth']);
Route::get('/api/attendance/offline-queue', [AttendanceOfflineQueueController::class, 'index'])->middleware(['web', 'auth']);

// Employee Self-Service Attendance
Route::post('/api/self/attendance/clock-in', [EmployeeAttendanceController::class, 'clockIn'])->middleware(['web', 'auth']);
Route::post('/api/self/attendance/clock-out', [EmployeeAttendanceController::class, 'clockOut'])->middleware(['web', 'auth']);
Route::post('/api/self/attendance/break/start', [EmployeeAttendanceController::class, 'breakStart'])->middleware(['web', 'auth']);
Route::post('/api/self/attendance/break/end', [EmployeeAttendanceController::class, 'breakEnd'])->middleware(['web', 'auth']);
Route::get('/api/self/attendance/my-summary', [EmployeeAttendanceController::class, 'mySummary'])->middleware(['web', 'auth']);
Route::get('/api/self/attendance/history', [EmployeeAttendanceController::class, 'history'])->middleware(['web', 'auth']);

// Shift Definitions
Route::get('/api/shift-definitions/search', [ShiftDefinitionController::class, 'search'])->middleware(['web', 'auth']);
Route::apiResource('/api/shift-definitions', ShiftDefinitionController::class)->middleware(['web', 'auth']);

// Employee Shift Assignments
Route::apiResource('/api/shift-assignments', EmployeeShiftAssignmentController::class)->middleware(['web', 'auth']);

// Holidays
Route::apiResource('/api/holidays', HolidayController::class)->middleware(['web', 'auth']);
Route::post('/api/holidays/{holiday}/withdraw', [HolidayController::class, 'withdraw'])->middleware(['web', 'auth']);

// Personal ICS feed — the token IS the credential (unguessable, per-user,
// revocable by rotating); read-only and own-scoped.
Route::get('/calendar/feed/{token}.ics', [\App\Http\Controllers\HRMbot\CalendarFeedController::class, 'ics']);

// Attendance Exceptions
Route::get('/api/attendance/exceptions', [AttendanceExceptionController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/attendance/exceptions/{attendanceException}', [AttendanceExceptionController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/attendance/exceptions/{attendanceException}/resolve', [AttendanceExceptionController::class, 'resolve'])->middleware(['web', 'auth']);
Route::post('/api/attendance/exceptions/{attendanceException}/ignore', [AttendanceExceptionController::class, 'ignore'])->middleware(['web', 'auth']);

// Attendance Corrections (admin)
Route::get('/api/attendance/corrections', [AttendanceCorrectionController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/attendance/corrections', [AttendanceCorrectionController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/attendance/corrections/{attendanceCorrection}', [AttendanceCorrectionController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/attendance/corrections/{attendanceCorrection}/approve', [AttendanceCorrectionController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/attendance/corrections/{attendanceCorrection}/reject', [AttendanceCorrectionController::class, 'reject'])->middleware(['web', 'auth']);

// Employee Self-Service Corrections
Route::get('/api/self/attendance/corrections', [EmployeeAttendanceCorrectionController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/self/attendance/corrections', [EmployeeAttendanceCorrectionController::class, 'store'])->middleware(['web', 'auth']);

// Attendance Locations (Geofencing)
Route::get('/api/attendance/locations/search', [AttendanceLocationController::class, 'search'])->middleware(['web', 'auth']);
Route::apiResource('/api/attendance/locations', AttendanceLocationController::class)->middleware(['web', 'auth']);

// Offline Sync
Route::post('/api/attendance/sync', [AttendanceEventController::class, 'sync'])->middleware(['web', 'auth']);

// Hardware Devices
Route::post('/api/devices/events', [DeviceEventController::class, 'ingest'])->middleware(['web', 'throttle:device', 'device.auth']);
Route::get('/api/attendance/devices', [DeviceEventController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/attendance/devices', [DeviceEventController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/attendance/devices/{attendanceDevice}', [DeviceEventController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/attendance/devices/{attendanceDevice}/regenerate-key', [DeviceEventController::class, 'regenerateKey'])->middleware(['web', 'auth']);
Route::delete('/api/attendance/devices/{attendanceDevice}', [DeviceEventController::class, 'destroy'])->middleware(['web', 'auth']);
Route::post('/api/attendance/devices/{attendanceDevice}/heartbeat', [DeviceEventController::class, 'heartbeat'])->middleware(['web', 'auth']);

// Timesheets & Payroll Lock
Route::get('/api/attendance/timesheets', [AttendanceTimesheetController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/attendance/timesheets/generate', [AttendanceTimesheetController::class, 'generate'])->middleware(['web', 'auth']);
Route::post('/api/attendance/timesheets/{attendanceTimesheet}/lock', [AttendanceTimesheetController::class, 'lock'])->middleware(['web', 'auth']);
Route::post('/api/attendance/timesheets/{attendanceTimesheet}/unlock', [AttendanceTimesheetController::class, 'unlock'])->middleware(['web', 'auth']);
Route::post('/api/attendance/timesheets/export', [AttendanceTimesheetController::class, 'export'])->middleware(['web', 'auth']);

// Activities (admin/HR)
Route::apiResource('/api/activities', ActivityController::class)->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/publish', [ActivityController::class, 'publish'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/cancel', [ActivityController::class, 'cancel'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/check-in', [ActivityController::class, 'checkIn'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/manual-check-in', [ActivityController::class, 'manualCheckIn'])->middleware(['web', 'auth']);
Route::get('/api/activities/analytics', [ActivityController::class, 'analytics'])->middleware(['web', 'auth']);
Route::get('/api/activities/{activity}/participants', [ActivityParticipantController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/rsvp', [ActivityParticipantController::class, 'rsvp'])->middleware(['web', 'auth']);
Route::put('/api/activity-participants/{participant}/rsvp', [ActivityParticipantController::class, 'updateRsvp'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/promote-waitlist', [ActivityParticipantController::class, 'promoteFromWaitlist'])->middleware(['web', 'auth']);

// Activity Media
Route::get('/api/activities/{activity}/media', [ActivityMediaController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/media', [ActivityMediaController::class, 'store'])->middleware(['web', 'auth', 'throttle:upload']);
// R3 — scoped media bytes (auth + company/branch binding is the gate;
// participants reach it without activities.manage — ROUTE_MAP GET override).
Route::get('/api/activity-media/{medium}/file', [ActivityMediaController::class, 'file'])->middleware(['web', 'auth']);
Route::get('/api/activity-media/{medium}/signed-file', [ActivityMediaController::class, 'file'])->middleware(['web', 'auth', 'signed'])->name('activityMedia.signedFile');

// Scoped gate for upload keys that used to live in the web root
// (product-images / logos / letterheads — MediaController resolves the
// owning model and enforces company membership; everything else 404s).
Route::get('/api/media/{folder}/{file}', [\App\Http\Controllers\MediaController::class, 'show'])->middleware(['web', 'auth']);

// Public upload dirs were retired — their URLs must NOT fall through to
// the SPA shell (which would answer 200 + HTML for a missing image).
Route::any('/product-images/{any}', fn () => abort(404))->where('any', '.*');
Route::any('/logos/{any}', fn () => abort(404))->where('any', '.*');
Route::any('/letterheads/{any}', fn () => abort(404))->where('any', '.*');
Route::delete('/api/activity-media/{medium}', [ActivityMediaController::class, 'destroy'])->middleware(['web', 'auth']);
Route::post('/api/activity-media/{medium}/approve', [ActivityMediaController::class, 'approve'])->middleware(['web', 'auth']);

// Activity Feedback
Route::get('/api/activities/{activity}/feedback', [ActivityFeedbackController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/feedback', [ActivityFeedbackController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/activities/{activity}/feedback/summary', [ActivityFeedbackController::class, 'summary'])->middleware(['web', 'auth']);

// Activity Badges
Route::get('/api/activity-badges/search', [ActivityBadgeController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/activity-badges/my-badges', [ActivityBadgeController::class, 'myBadges'])->middleware(['web', 'auth']);
Route::apiResource('/api/activity-badges', ActivityBadgeController::class)->middleware(['web', 'auth']);
Route::post('/api/activities/{activity}/award-badge', [ActivityBadgeController::class, 'award'])->middleware(['web', 'auth']);

// Employee Self-Service Activities
Route::get('/api/self/activities', [EmployeeSelfServiceController::class, 'activities'])->middleware(['web', 'auth']);
Route::get('/api/self/activities/{id}', [EmployeeSelfServiceController::class, 'activityShow'])->middleware(['web', 'auth']);
Route::post('/api/self/activities/{id}/rsvp', [EmployeeSelfServiceController::class, 'activityRsvp'])->middleware(['web', 'auth']);
Route::post('/api/self/activities/{id}/feedback', [EmployeeSelfServiceController::class, 'activityFeedback'])->middleware(['web', 'auth']);
Route::post('/api/self/activities/{id}/media', [EmployeeSelfServiceController::class, 'activityMediaUpload'])->middleware(['web', 'auth', 'throttle:upload']);
Route::get('/api/self/activity-badges', [EmployeeSelfServiceController::class, 'activityBadges'])->middleware(['web', 'auth']);

// Product Categories
Route::get('/api/product-categories/tree', [ProductCategoryController::class, 'tree'])->middleware(['web', 'auth']);
Route::get('/api/product-categories/search', [ProductCategoryController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/product-categories/{productCategory}/lookup', [ProductCategoryController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/product-categories', ProductCategoryController::class)->middleware(['web', 'auth']);

// Product Brands
Route::get('/api/product-brands/search', [ProductBrandController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/product-brands/{productBrand}/lookup', [ProductBrandController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/product-brands', ProductBrandController::class)->middleware(['web', 'auth']);

// Product Units
Route::get('/api/product-units/search', [ProductUnitController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/product-units/{productUnit}/lookup', [ProductUnitController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/product-units', ProductUnitController::class)->middleware(['web', 'auth']);

// Product Attributes (Variations)
Route::get('/api/product-attributes/options', [ProductAttributeController::class, 'options'])->middleware(['web', 'auth']);
Route::post('/api/product-attributes/{productAttribute}/duplicate', [ProductAttributeController::class, 'duplicate'])->middleware(['web', 'auth']);
Route::apiResource('/api/product-attributes', ProductAttributeController::class)->middleware(['web', 'auth']);

// Warranty Policies
Route::get('/api/warranty-policies/search', [WarrantyPolicyController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/warranty-policies/{warrantyPolicy}/lookup', [WarrantyPolicyController::class, 'lookup'])->middleware(['web', 'auth']);
Route::apiResource('/api/warranty-policies', WarrantyPolicyController::class)->middleware(['web', 'auth']);

// Tax rates & groups (company-level configuration, feeds checkout tax)
Route::get('/api/tax-rates/search', [TaxRateController::class, 'search'])->middleware(['web', 'auth']);
Route::apiResource('/api/tax-rates', TaxRateController::class)->middleware(['web', 'auth']);

// Tax liability report (output vs input tax)
Route::get('/api/tax-reports', [TaxReportController::class, 'index'])->middleware(['web', 'auth']);

// Customers
Route::get('/api/customers/import-template', [CustomerImportController::class, 'template'])->middleware(['web', 'auth']);
Route::post('/api/customers/import-preview', [CustomerImportController::class, 'preview'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/customers/import', [CustomerImportController::class, 'import'])->middleware(['web', 'auth', 'throttle:upload']);
Route::get('/api/customers/next-code', [CustomerController::class, 'nextCode'])->middleware(['web', 'auth']);
Route::get('/api/customers/search', [CustomerController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/customers/{customer}/balance', [CustomerController::class, 'balance'])->middleware(['web', 'auth']);
Route::apiResource('/api/customers', CustomerController::class)->middleware(['web', 'auth']);

// Products
Route::get('/api/products/import-template', [ProductImportController::class, 'template'])->middleware(['web', 'auth']);
Route::post('/api/products/import-preview', [ProductImportController::class, 'preview'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/products/import', [ProductImportController::class, 'import'])->middleware(['web', 'auth', 'throttle:upload']);
Route::get('/api/products/next-sku', [ProductController::class, 'nextSku'])->middleware(['web', 'auth']);
Route::get('/api/products/locations', [ProductController::class, 'getLocations'])->middleware(['web', 'auth']);
Route::get('/api/products/search', [ProductController::class, 'search'])->middleware(['web', 'auth']);
Route::apiResource('/api/products', ProductController::class)->middleware(['web', 'auth', 'throttle:upload']);

// Opening Stock
Route::get('/api/opening-stock/next-reference', [OpeningStockController::class, 'nextReference'])->middleware(['web', 'auth']);
Route::get('/api/opening-stock', [OpeningStockController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/opening-stock', [OpeningStockController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/opening-stock/{openingStockHeader}', [OpeningStockController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/opening-stock/{openingStockHeader}', [OpeningStockController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/opening-stock/{openingStockHeader}', [OpeningStockController::class, 'destroy'])->middleware(['web', 'auth']);

// Stock Adjustment
Route::get('/api/stock-adjustments/next-reference', [StockAdjustmentController::class, 'nextReference'])->middleware(['web', 'auth']);
Route::get('/api/stock-adjustments/product-stock', [StockAdjustmentController::class, 'productStock'])->middleware(['web', 'auth']);
Route::get('/api/stock-adjustments', [StockAdjustmentController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/stock-adjustments', [StockAdjustmentController::class, 'store'])->middleware(['web', 'auth']);
Route::post('/api/stock-adjustments/{stockAdjustmentHeader}/post', [StockAdjustmentController::class, 'post'])->middleware(['web', 'auth']);
Route::post('/api/stock-adjustments/{stockAdjustmentHeader}/cancel', [StockAdjustmentController::class, 'cancel'])->middleware(['web', 'auth']);
Route::get('/api/stock-adjustments/{stockAdjustmentHeader}/pdf', [StockAdjustmentController::class, 'pdf'])->middleware(['web', 'auth']);
Route::get('/api/stock-adjustments/{stockAdjustmentHeader}', [StockAdjustmentController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/stock-adjustments/{stockAdjustmentHeader}', [StockAdjustmentController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/stock-adjustments/{stockAdjustmentHeader}', [StockAdjustmentController::class, 'destroy'])->middleware(['web', 'auth']);

// Expense Categories
Route::get('/api/expense-categories/search', [ExpenseCategoryController::class, 'search'])->middleware(['web', 'auth']);
Route::get('/api/expense-categories/{expenseCategory}/lookup', [ExpenseCategoryController::class, 'lookup'])->middleware(['web', 'auth']);
Route::get('/api/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'show'])->middleware(['web', 'auth']);
Route::get('/api/expense-categories', [ExpenseCategoryController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/expense-categories', [ExpenseCategoryController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy'])->middleware(['web', 'auth']);

// Expenses
Route::get('/api/expenses/next-number', [ExpenseController::class, 'nextExpenseNo'])->middleware(['web', 'auth']);
Route::get('/api/expenses', [ExpenseController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/expenses/summary', [ExpenseController::class, 'summary'])->middleware(['web', 'auth']);
Route::post('/api/expenses', [ExpenseController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/expenses/{expense}', [ExpenseController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/expenses/{expense}', [ExpenseController::class, 'update'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/submit', [ExpenseController::class, 'submit'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/approve', [ExpenseController::class, 'approve'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/reject', [ExpenseController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])->middleware(['web', 'auth']);
Route::get('/api/expenses/{expense}/pdf', [ExpenseController::class, 'pdf'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/attachments', [ExpenseController::class, 'uploadAttachment'])->middleware(['web', 'auth', 'throttle:upload']);
Route::delete('/api/expenses/{expense}/attachments/{attachment}', [ExpenseController::class, 'deleteAttachment'])->middleware(['web', 'auth']);
Route::get('/api/expenses/{expense}/attachments/{attachment}/download', [ExpenseController::class, 'downloadAttachment'])->middleware(['web', 'auth']);
Route::get('/api/expenses/{expense}/attachments/{attachment}/signed-download', [ExpenseController::class, 'downloadAttachment'])->middleware(['web', 'auth', 'signed'])->name('expenses.attachments.signedDownload');

// Expense Payments
Route::get('/api/expenses/{expense}/payments', [ExpensePaymentController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/expenses/{expense}/payments', [ExpensePaymentController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/expenses/{expense}/payments/{payment}', [ExpensePaymentController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/expenses/{expense}/payments/{payment}', [ExpensePaymentController::class, 'destroy'])->middleware(['web', 'auth']);

// Stock Movements
Route::get('/api/stock-movements', [StockMovementController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/stock-movements/locations', [StockMovementController::class, 'getLocations'])->middleware(['web', 'auth']);
Route::get('/api/stock-movements/summary', [StockMovementController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/stock-movements/export', [StockMovementController::class, 'exportCsv'])->middleware(['web', 'auth']);
Route::get('/api/stock-movements/{stockMovement}', [StockMovementController::class, 'show'])->middleware(['web', 'auth']);

// Suppliers
Route::get('/api/suppliers/import-template', [SupplierImportController::class, 'template'])->middleware(['web', 'auth']);
Route::post('/api/suppliers/import-preview', [SupplierImportController::class, 'preview'])->middleware(['web', 'auth', 'throttle:upload']);
Route::post('/api/suppliers/import', [SupplierImportController::class, 'import'])->middleware(['web', 'auth', 'throttle:upload']);
Route::get('/api/suppliers/next-code', [SupplierController::class, 'nextCode'])->middleware(['web', 'auth']);
Route::get('/api/suppliers/search', [SupplierController::class, 'search'])->middleware(['web', 'auth']);
Route::apiResource('/api/suppliers', SupplierController::class)->middleware(['web', 'auth']);

// Purchase Orders
Route::get('/api/purchase-orders/next-po-number', [PurchaseOrderController::class, 'nextPoNumber'])->middleware(['web', 'auth']);
Route::get('/api/purchase-orders/supplier-product-price', [PurchaseOrderController::class, 'supplierProductPrice'])->middleware(['web', 'auth']);
Route::get('/api/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/purchase-orders', [PurchaseOrderController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'destroy'])->middleware(['web', 'auth']);

// Goods Received Notes (GRN)
Route::get('/api/grns/next-grn-number', [GoodsReceivedNoteController::class, 'nextGrnNumber'])->middleware(['web', 'auth']);
Route::get('/api/grns/po-for-receiving/{purchaseOrder}', [GoodsReceivedNoteController::class, 'poForReceiving'])->middleware(['web', 'auth']);
Route::get('/api/grns', [GoodsReceivedNoteController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/grns', [GoodsReceivedNoteController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/grns/{goodsReceivedNote}', [GoodsReceivedNoteController::class, 'show'])->middleware(['web', 'auth']);
Route::delete('/api/grns/{goodsReceivedNote}', [GoodsReceivedNoteController::class, 'destroy'])->middleware(['web', 'auth']);

// Purchase Payments
Route::get('/api/purchase-orders/{purchaseOrder}/payments', [PurchasePaymentController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/purchase-orders/{purchaseOrder}/payments', [PurchasePaymentController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/purchase-orders/{purchaseOrder}/payments/{payment}', [PurchasePaymentController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/purchase-orders/{purchaseOrder}/payments/{payment}', [PurchasePaymentController::class, 'destroy'])->middleware(['web', 'auth']);

// Sales
Route::get('/api/sales/next-invoice-no', [SaleController::class, 'nextInvoiceNo'])->middleware(['web', 'auth']);
Route::get('/api/sales/next-draft-no', [SaleController::class, 'nextDraftNo'])->middleware(['web', 'auth']);
Route::get('/api/sales/search-products', [SaleController::class, 'searchProducts'])->middleware(['web', 'auth']);
Route::get('/api/sales/customer-product-price', [SaleController::class, 'customerProductPrice'])->middleware(['web', 'auth']);
Route::get('/api/pos-holds', [PosHoldController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/pos-holds/count', [PosHoldController::class, 'count'])->middleware(['web', 'auth']);
Route::post('/api/pos-holds', [PosHoldController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/pos-holds/{posHold}', [PosHoldController::class, 'show'])->middleware(['web', 'auth']);
Route::delete('/api/pos-holds/{posHold}', [PosHoldController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/pos-registers', [PosRegisterController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/pos-registers/active', [PosRegisterController::class, 'active'])->middleware(['web', 'auth']);
Route::get('/api/pos-registers/summary', [PosRegisterController::class, 'summary'])->middleware(['web', 'auth']);
Route::post('/api/pos-registers/open', [PosRegisterController::class, 'open'])->middleware(['web', 'auth']);
Route::get('/api/pos-registers/{posRegister}', [PosRegisterController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/pos-registers/{posRegister}/close', [PosRegisterController::class, 'close'])->middleware(['web', 'auth']);
Route::post('/api/pos-registers/{posRegister}/movements', [PosRegisterController::class, 'addMovement'])->middleware(['web', 'auth']);

// ── Offline POS ──────────────────────────────────────────────────────
// api/ping is the connectivity heartbeat the terminal uses instead of
// trusting navigator.onLine; it must be an authed, permission-open hit.
Route::get('/api/ping', fn () => response()->json(['data' => ['ok' => true, 'server_time' => now()->toIso8601String()]]))
    ->middleware(['web', 'auth']);
Route::get('/api/pos/offline-catalog', [OfflineSyncController::class, 'catalog'])->middleware(['web', 'auth']);
Route::post('/api/offline/sync', [OfflineSyncController::class, 'sync'])->middleware(['web', 'auth']);

// Recycle Bin (Trash)
Route::get('/api/trash', [TrashController::class, 'index'])->middleware(['web', 'auth']);
Route::get('/api/trash/counts', [TrashController::class, 'counts'])->middleware(['web', 'auth']);
Route::post('/api/trash/{type}/{id}/restore', [TrashController::class, 'restore'])->middleware(['web', 'auth']);
Route::delete('/api/trash/{type}/{id}', [TrashController::class, 'forceDelete'])->middleware(['web', 'auth']);

Route::get('/api/sales', [SaleController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/sales', [SaleController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}', [SaleController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/sales/{sale}', [SaleController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/sales/{sale}', [SaleController::class, 'destroy'])->middleware(['web', 'auth']);
Route::post('/api/sales/{sale}/convert-to-quotation', [SaleController::class, 'convertToQuotation'])->middleware(['web', 'auth']);
Route::post('/api/sales/{sale}/complete', [SaleController::class, 'complete'])->middleware(['web', 'auth']);
Route::post('/api/sales/{sale}/make-draft', [SaleController::class, 'makeDraft'])->middleware(['web', 'auth']);
Route::post('/api/sales/{sale}/make-proforma', [SaleController::class, 'makeProforma'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/pdf', [SaleController::class, 'pdf'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/receipt', [SaleController::class, 'receipt'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/packing-slip', [SaleController::class, 'packingSlip'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/delivery-note', [SaleController::class, 'deliveryNote'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/returnable', [SalesReturnController::class, 'returnable'])->middleware(['web', 'auth']);

// Sales Returns
Route::get('/api/sales-returns', [SalesReturnController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/sales-returns', [SalesReturnController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/sales-returns/{salesReturn}', [SalesReturnController::class, 'show'])->middleware(['web', 'auth']);
Route::post('/api/sales-returns/{salesReturn}/cancel', [SalesReturnController::class, 'cancel'])->middleware(['web', 'auth']);
Route::post('/api/sale-refunds/{saleRefund}/mark-paid', [SalesReturnController::class, 'markRefundPaid'])->middleware(['web', 'auth']);
Route::post('/api/sale-exchanges', [\App\Http\Controllers\POSbot\SaleExchangeController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/sales-returns/{salesReturn}/pdf', [SalesReturnController::class, 'pdf'])->middleware(['web', 'auth']);

// Sale Payments
Route::get('/api/sales/{sale}/payments', [SalePaymentController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/sales/{sale}/payments', [SalePaymentController::class, 'store'])->middleware(['web', 'auth']);
Route::put('/api/sales/{sale}/payments/{payment}', [SalePaymentController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/sales/{sale}/payments/{payment}', [SalePaymentController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/sales/{sale}/payments/{payment}/pdf', [SalePaymentController::class, 'pdf'])->middleware(['web', 'auth']);

// Sales Reports
Route::get('/api/sales-reports/summary', [SaleReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/charts', [SaleReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-customer', [SaleReportController::class, 'byCustomer'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-sales-person', [SaleReportController::class, 'bySalesPerson'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-branch', [SaleReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-payment-method', [SaleReportController::class, 'byPaymentMethod'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-product', [SaleReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-category', [SaleReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/by-brand', [SaleReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/sales-reports/details', [SaleReportController::class, 'details'])->middleware(['web', 'auth']);

// Purchase Reports
Route::get('/api/purchase-reports/summary', [PurchaseReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/charts', [PurchaseReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/by-supplier', [PurchaseReportController::class, 'bySupplier'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/by-branch', [PurchaseReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/by-payment-method', [PurchaseReportController::class, 'byPaymentMethod'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/by-product', [PurchaseReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/by-buyer', [PurchaseReportController::class, 'byBuyer'])->middleware(['web', 'auth']);
Route::get('/api/purchase-reports/details', [PurchaseReportController::class, 'details'])->middleware(['web', 'auth']);

// Batch & Expiry Reports
Route::get('/api/batch-expiry-reports/summary', [BatchExpiryReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/batch-expiry-reports/charts', [BatchExpiryReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/batch-expiry-reports/by-product', [BatchExpiryReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/batch-expiry-reports/by-branch', [BatchExpiryReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/batch-expiry-reports/details', [BatchExpiryReportController::class, 'details'])->middleware(['web', 'auth']);

// Adjustment Reports
Route::get('/api/adjustment-reports/summary', [AdjustmentReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/adjustment-reports/charts', [AdjustmentReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/adjustment-reports/by-reason', [AdjustmentReportController::class, 'byReason'])->middleware(['web', 'auth']);
Route::get('/api/adjustment-reports/by-branch', [AdjustmentReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/adjustment-reports/by-product', [AdjustmentReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/adjustment-reports/details', [AdjustmentReportController::class, 'details'])->middleware(['web', 'auth']);

// Product Sale Reports
Route::get('/api/product-sale-reports/summary', [ProductSaleReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/charts', [ProductSaleReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/by-product', [ProductSaleReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/by-category', [ProductSaleReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/by-brand', [ProductSaleReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/by-branch', [ProductSaleReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/product-sale-reports/details', [ProductSaleReportController::class, 'details'])->middleware(['web', 'auth']);
Route::get('/api/product-trend-reports/summary', [ProductTrendReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/product-trend-reports/charts', [ProductTrendReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/product-trend-reports/items', [ProductTrendReportController::class, 'items'])->middleware(['web', 'auth']);
Route::get('/api/product-trend-reports/by-category', [ProductTrendReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/product-trend-reports/by-brand', [ProductTrendReportController::class, 'byBrand'])->middleware(['web', 'auth']);

// Product Purchase Reports
Route::get('/api/product-purchase-reports/summary', [ProductPurchaseReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/charts', [ProductPurchaseReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/by-product', [ProductPurchaseReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/by-category', [ProductPurchaseReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/by-brand', [ProductPurchaseReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/by-supplier', [ProductPurchaseReportController::class, 'bySupplier'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/by-branch', [ProductPurchaseReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/product-purchase-reports/details', [ProductPurchaseReportController::class, 'details'])->middleware(['web', 'auth']);

// Product Reports (combined performance summary)
Route::get('/api/product-reports/summary', [ProductReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/charts', [ProductReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/by-product', [ProductReportController::class, 'byProduct'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/by-category', [ProductReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/by-brand', [ProductReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/by-branch', [ProductReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/movements', [ProductReportController::class, 'movements'])->middleware(['web', 'auth']);
Route::get('/api/product-reports/details', [ProductReportController::class, 'details'])->middleware(['web', 'auth']);

// Stock Reports
Route::get('/api/stock-reports/summary', [StockReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/charts', [StockReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/stock-levels', [StockReportController::class, 'stockLevels'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/by-branch', [StockReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/by-category', [StockReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/by-brand', [StockReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/movements', [StockReportController::class, 'movements'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/transfers', [StockReportController::class, 'transfers'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/low-stock', [StockReportController::class, 'lowStock'])->middleware(['web', 'auth']);
Route::get('/api/stock-reports/valuation-detail', [StockReportController::class, 'valuationDetail'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/summary', [DeadStockReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/charts', [DeadStockReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/items', [DeadStockReportController::class, 'items'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/by-category', [DeadStockReportController::class, 'byCategory'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/by-brand', [DeadStockReportController::class, 'byBrand'])->middleware(['web', 'auth']);
Route::get('/api/dead-stock-reports/by-branch', [DeadStockReportController::class, 'byBranch'])->middleware(['web', 'auth']);

// Sale Payment Reports
Route::get('/api/sale-payment-reports/summary', [SalePaymentReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/charts', [SalePaymentReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/by-customer', [SalePaymentReportController::class, 'byCustomer'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/by-payment-method', [SalePaymentReportController::class, 'byPaymentMethod'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/by-sales-person', [SalePaymentReportController::class, 'bySalesPerson'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/by-branch', [SalePaymentReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/outstanding', [SalePaymentReportController::class, 'outstanding'])->middleware(['web', 'auth']);
Route::get('/api/sale-payment-reports/details', [SalePaymentReportController::class, 'details'])->middleware(['web', 'auth']);

// Purchase Payment Reports
Route::get('/api/purchase-payment-reports/summary', [PurchasePaymentReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/charts', [PurchasePaymentReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/by-supplier', [PurchasePaymentReportController::class, 'bySupplier'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/by-payment-method', [PurchasePaymentReportController::class, 'byPaymentMethod'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/by-buyer', [PurchasePaymentReportController::class, 'byBuyer'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/by-branch', [PurchasePaymentReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/outstanding', [PurchasePaymentReportController::class, 'outstanding'])->middleware(['web', 'auth']);
Route::get('/api/purchase-payment-reports/details', [PurchasePaymentReportController::class, 'details'])->middleware(['web', 'auth']);

// Customer Reports
Route::get('/api/customer-reports/summary', [CustomerReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/charts', [CustomerReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/top-customers', [CustomerReportController::class, 'topCustomers'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/by-branch', [CustomerReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/by-type', [CustomerReportController::class, 'byType'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/credit-analysis', [CustomerReportController::class, 'creditAnalysis'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/details', [CustomerReportController::class, 'details'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/{customer}/transactions', [CustomerReportController::class, 'transactions'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/{customer}/ledger', [CustomerReportController::class, 'ledger'])->middleware(['web', 'auth']);
Route::get('/api/customer-reports/{customer}/ledger/pdf', [CustomerReportController::class, 'ledgerPdf'])->middleware(['web', 'auth']);

// Supplier Reports
Route::get('/api/supplier-reports/summary', [SupplierReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/charts', [SupplierReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/top-suppliers', [SupplierReportController::class, 'topSuppliers'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/by-branch', [SupplierReportController::class, 'byBranch'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/by-type', [SupplierReportController::class, 'byType'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/payment-analysis', [SupplierReportController::class, 'paymentAnalysis'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/details', [SupplierReportController::class, 'details'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/{supplier}/transactions', [SupplierReportController::class, 'transactions'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/{supplier}/ledger', [SupplierReportController::class, 'ledger'])->middleware(['web', 'auth']);
Route::get('/api/supplier-reports/{supplier}/ledger/pdf', [SupplierReportController::class, 'ledgerPdf'])->middleware(['web', 'auth']);

// Profit & Loss Reports
Route::get('/api/profit-loss-reports/summary', [ProfitLossReportController::class, 'summary'])->middleware(['web', 'auth']);
Route::get('/api/profit-loss-reports/charts', [ProfitLossReportController::class, 'charts'])->middleware(['web', 'auth']);
Route::get('/api/profit-loss-reports/expense-breakdown', [ProfitLossReportController::class, 'expenseBreakdown'])->middleware(['web', 'auth']);
Route::get('/api/profit-loss-reports/branch-comparison', [ProfitLossReportController::class, 'branchComparison'])->middleware(['web', 'auth']);
Route::get('/api/profit-loss-reports/stock-valuation', [ProfitLossReportController::class, 'stockValuation'])->middleware(['web', 'auth']);

// Quotations
Route::get('/api/quotations/next-quote-no', [QuotationController::class, 'nextQuoteNo'])->middleware(['web', 'auth']);
Route::get('/api/quotations/search-products', [QuotationController::class, 'searchProducts'])->middleware(['web', 'auth']);
Route::get('/api/quotations', [QuotationController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/quotations', [QuotationController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/quotations/{quotation}', [QuotationController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/quotations/{quotation}', [QuotationController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/quotations/{quotation}', [QuotationController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/quotations/{quotation}/pdf', [QuotationController::class, 'pdf'])->middleware(['web', 'auth']);
Route::post('/api/quotations/{quotation}/send', [QuotationController::class, 'send'])->middleware(['web', 'auth']);
Route::post('/api/quotations/{quotation}/convert', [QuotationController::class, 'convertToSale'])->middleware(['web', 'auth']);

// Proformas
Route::get('/api/proformas/next-proforma-no', [ProformaController::class, 'nextProformaNo'])->middleware(['web', 'auth']);
Route::get('/api/proformas/search-products', [ProformaController::class, 'searchProducts'])->middleware(['web', 'auth']);
Route::get('/api/proformas', [ProformaController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/proformas', [ProformaController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/proformas/{proforma}', [ProformaController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/proformas/{proforma}', [ProformaController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/proformas/{proforma}', [ProformaController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/proformas/{proforma}/pdf', [ProformaController::class, 'pdf'])->middleware(['web', 'auth']);
Route::post('/api/proformas/{proforma}/send', [ProformaController::class, 'send'])->middleware(['web', 'auth']);
Route::post('/api/proformas/{proforma}/accept', [ProformaController::class, 'accept'])->middleware(['web', 'auth']);
Route::post('/api/proformas/{proforma}/reject', [ProformaController::class, 'reject'])->middleware(['web', 'auth']);
Route::post('/api/proformas/{proforma}/convert', [ProformaController::class, 'convertToSale'])->middleware(['web', 'auth']);

// Stock Transfers
Route::get('/api/stock-transfers/next-transfer-no', [StockTransferController::class, 'nextTransferNo'])->middleware(['web', 'auth']);
Route::get('/api/stock-transfers/branches', [StockTransferController::class, 'getBranches'])->middleware(['web', 'auth']);
Route::get('/api/stock-transfers/search-products', [StockTransferController::class, 'searchProducts'])->middleware(['web', 'auth']);
Route::get('/api/stock-transfers', [StockTransferController::class, 'index'])->middleware(['web', 'auth']);
Route::post('/api/stock-transfers', [StockTransferController::class, 'store'])->middleware(['web', 'auth']);
Route::get('/api/stock-transfers/{stockTransfer}', [StockTransferController::class, 'show'])->middleware(['web', 'auth']);
Route::put('/api/stock-transfers/{stockTransfer}', [StockTransferController::class, 'update'])->middleware(['web', 'auth']);
Route::delete('/api/stock-transfers/{stockTransfer}', [StockTransferController::class, 'destroy'])->middleware(['web', 'auth']);
Route::get('/api/stock-transfers/{stockTransfer}/pdf', [StockTransferController::class, 'pdf'])->middleware(['web', 'auth']);
Route::post('/api/stock-transfers/{stockTransfer}/dispatch', [StockTransferController::class, 'dispatch'])->middleware(['web', 'auth']);
Route::post('/api/stock-transfers/{stockTransfer}/receive', [StockTransferController::class, 'receive'])->middleware(['web', 'auth']);
Route::post('/api/stock-transfers/{stockTransfer}/cancel', [StockTransferController::class, 'cancel'])->middleware(['web', 'auth']);

// Accounting routes live in Modules/Accounting/Routes/web.php under the
// accounting/api/* prefix — registered only while the module is enabled.

// SPA deep-link fallback — the React app uses path-based navigation
// (e.g. /pos.sales). Serve the app shell for any unmatched GET request so
// refreshes and new tabs work; real routes always win over this fallback.
Route::fallback(function (Request $request) {
    if (!$request->isMethod('GET') || str_starts_with($request->path(), 'api')) {
        abort(404);
    }

    return view('app');
});

