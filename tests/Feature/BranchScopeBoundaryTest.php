<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\StockMovement;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;
use Tests\TestCase;

/**
 * Branch-scope boundary regressions — B1..B7 of the tenant-isolation audit.
 * Each test reproduces a leak that existed when a request id, cache key or
 * fallback audience ignored the caller's branch slice.
 */
class BranchScopeBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Co'): Company
    {
        return Company::create([
            'name' => $name,
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create([
            'company_id' => $company->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function makeEmployee(Company $company, ?Branch $branch): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'emp.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
    }

    /** User attached to the company AND to specific branches → restricted. */
    private function makeRestrictedUser(Company $company, array $branches, array $permissionCodes = [], string $roleCode = 'accounts'): User
    {
        $role = Role::create(['name' => ucfirst($roleCode) . ' ' . uniqid(), 'code' => $roleCode . '_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        $user->branches()->attach(collect($branches)->pluck('id'));

        return $user;
    }

    /** Company-level member (unrestricted): company_user, no branch rows. */
    private function makeCompanyUser(Company $company, string $roleCode = 'admin'): User
    {
        $user = User::factory()->create(['role' => $roleCode]);
        $user->companies()->attach($company);

        return $user;
    }

    // ── B1 — request employee_id must be branch-checked on writes ─────────

    public function test_restricted_user_cannot_clock_in_foreign_branch_employee(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $employeeA = $this->makeEmployee($company, $branchA);
        $employeeB = $this->makeEmployee($company, $branchB);

        $user = $this->makeRestrictedUser($company, [$branchA], ['attendance.manage']);

        // Foreign-branch employee → 422 (was: accepted, writing punches
        // into a branch the user cannot even see).
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/attendance/clock-in', [
                'employee_id' => $employeeB->id,
                'timezone' => 'UTC',
                'source' => 'MANUAL',
            ])->assertStatus(422);

        $this->assertDatabaseMissing('attendance_events', ['employee_id' => $employeeB->id]);

        // Own-branch employee still works.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/attendance/clock-in', [
                'employee_id' => $employeeA->id,
                'timezone' => 'UTC',
                'source' => 'MANUAL',
            ])->assertStatus(201);
    }

    // ── B2 — repair lookup cache must key on the caller's branch slice ────

    public function test_repair_customer_lookup_cache_cannot_leak_across_branches(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        Customer::create(['company_id' => $company->id, 'branch_id' => $branchA->id, 'name' => 'AlphaCust', 'code' => 'C1-' . uniqid(), 'is_active' => true]);
        $foreign = Customer::create(['company_id' => $company->id, 'branch_id' => $branchB->id, 'name' => 'BetaCust', 'code' => 'C2-' . uniqid(), 'is_active' => true]);

        // Unrestricted user warms the cache with an all-branches payload.
        $admin = $this->makeCompanyUser($company);
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/repair/api/lookup/customers?search=')
            ->assertOk();

        // Restricted user must get a scoped query, not the warm company-wide
        // entry — B's customer must not appear.
        $restricted = $this->makeRestrictedUser($company, [$branchA], ['repair.job_sheets.view'], 'technician');
        $response = $this->actingAs($restricted)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson('/repair/api/lookup/customers?search=')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($foreign->id));
    }

    // ── B3 — internal alert audience ─────────────────────────────────────

    private function seedInternalAlert(Company $company, ?array $recipientIds): void
    {
        NtfSetting::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $company->id],
            ['internal_recipient_ids' => $recipientIds]
        );
        NtfTemplate::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'template_for' => 'low_stock_alert',
            'label' => 'Low Stock Alert',
            'audience' => 'internal',
            'in_app_title' => 'Low stock',
            'in_app_body' => 'Stock is low',
            'auto_send_in_app' => true,
            'is_active' => true,
        ]);
    }

    public function test_internal_alert_recipients_are_membership_checked(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $memberA = $this->makeCompanyUser($companyA);
        $foreignB = $this->makeCompanyUser($companyB);

        // A stale/foreign id in the stored recipient list must not deliver.
        $this->seedInternalAlert($companyA, [$memberA->id, $foreignB->id]);
        (new DispatchService)->triggerSystem('low_stock_alert', $companyA->id);

        $addresses = NtfLog::withoutGlobalScopes()
            ->where('company_id', $companyA->id)->where('channel', 'in_app')
            ->pluck('recipient_address');
        $this->assertTrue($addresses->contains((string) $memberA->id));
        $this->assertFalse($addresses->contains((string) $foreignB->id));
    }

    public function test_internal_alert_fallback_excludes_branch_restricted_users(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $admin = $this->makeCompanyUser($company, 'admin');
        $restricted = $this->makeRestrictedUser($company, [$branchA], ['notifications.manage']);

        // No configured recipients → fallback audience: unrestricted admins /
        // notifications.manage holders. The restricted user's slice must not
        // receive all-branch figures.
        $this->seedInternalAlert($company, null);
        (new DispatchService)->triggerSystem('low_stock_alert', $company->id);

        $addresses = NtfLog::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('channel', 'in_app')
            ->pluck('recipient_address');
        $this->assertTrue($addresses->contains((string) $admin->id));
        $this->assertFalse($addresses->contains((string) $restricted->id));
    }

    // ── B4 — conversions stamp movements with the document branch ────────

    public function test_quotation_convert_logs_movements_on_document_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $admin = $this->makeCompanyUser($company);

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Tracked ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'product',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'reserved_quantity' => 0,
            'available_quantity' => 10,
        ]);
        $customer = Customer::create([
            'company_id' => $company->id,
            'name' => 'Cust ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);

        // Session has NO branch pin ("all branches") — the quotation lives
        // at branch A, so its stock movements must land on A. Previously the
        // movement payload carried no branch_id and StockMovement::log fell
        // back to the session branch → NULL.
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/quotations', [
                'customer_id' => $customer->id,
                'branch_id' => $branchA->id,
                'quote_date' => '2026-10-28',
                'valid_until' => '2026-11-28',
                'status' => 'SENT',
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 10,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                    'tax_rate' => 0,
                ]],
            ])->assertStatus(201);
        // Scoped find would miss the row — the session sits on branch B
        // while the quotation lives on A. Read it scope-free.
        $quotation = Quotation::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/quotations/{$quotation->id}/convert")
            ->assertStatus(201);

        $movements = StockMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)->get();
        $this->assertNotEmpty($movements);
        foreach ($movements as $m) {
            $this->assertSame($branchA->id, $m->branch_id);
        }
    }

    // ── B5 — dashboard leave summary follows the ?company_id context ─────

    public function test_dashboard_leave_summary_uses_request_company(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $admin = $this->makeCompanyUser($companyA);
        $admin->companies()->attach($companyB);   // member of both

        $leaveTypeB = LeaveType::create([
            'company_id' => $companyB->id,
            'name' => 'Annual',
            'code' => 'ANN',
            'default_days' => 20,
            'status' => 'active',
        ]);
        $employeeB = $this->makeEmployee($companyB, null);
        LeaveRequest::create([
            'company_id' => $companyB->id,
            'employee_id' => $employeeB->id,
            'leave_type_id' => $leaveTypeB->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-03',
            'total_days' => 3,
            'status' => 'approved',
        ]);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $companyA->id])
            ->getJson("/api/dashboard/stats?company_id={$companyB->id}")
            ->assertOk()
            ->assertJsonPath('data.leave_summary.approved.count', 1);
    }

    // ── B6 — asset branch filter/write must be access-checked ────────────

    public function test_asset_branch_filter_403s_foreign_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->makeRestrictedUser($company, [$branchA], ['asset.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson("/asset/api/assets?branch_id={$branchB->id}")
            ->assertStatus(403);
    }

    // ── B7 — branch switch has no admin bypass ───────────────────────────

    public function test_restricted_admin_cannot_switch_to_foreign_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        // role=admin but branch-restricted — hasCompanyAccess is false, so
        // the accessible-set check must apply like any restricted user.
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        $user->branches()->attach([$branchA->id]);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/branch/switch/{$branchB->id}")
            ->assertStatus(403);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/branch/switch/{$branchA->id}")
            ->assertOk();
    }

    // ── D1 — employee-owned rows carry the employee's branch ─────────────

    public function test_clock_in_stamps_employee_branch_not_session(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $employeeA = $this->makeEmployee($company, $branchA);
        $admin = $this->makeCompanyUser($company);

        // Company-wide actor pinned to branch B clocks in an A employee —
        // the punch belongs at A, not at the actor's session pin.
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchB->id])
            ->postJson('/api/attendance/clock-in', [
                'employee_id' => $employeeA->id,
                'timezone' => 'UTC',
                'source' => 'MANUAL',
            ])->assertStatus(201);

        $event = \App\Models\HRMbot\AttendanceEvent::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($branchA->id, $event->branch_id);

        // A restricted branch-A user can actually see the punch (previously
        // NULL/session-stamped rows were invisible to branch HR).
        $restricted = $this->makeRestrictedUser($company, [$branchA], ['attendance.view']);
        $response = $this->actingAs($restricted)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson('/api/attendance/events')
            ->assertOk();

        $this->assertTrue(collect($response->json('data.data') ?? $response->json('data'))
            ->contains('id', $event->id));
    }

    public function test_device_ingested_punch_carries_employee_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $employeeA = $this->makeEmployee($company, $branchA);

        $device = \App\Models\HRMbot\AttendanceDevice::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Kiosk A',
            'device_type' => 'KIOSK',
            'api_key' => 'dev-key-' . uniqid(),
            'is_active' => true,
        ]);

        $res = $this->withHeaders(['X-Device-Key' => $device->api_key])
            ->postJson('/api/devices/events', [
                'device_type' => 'KIOSK',
                'events' => [[
                    'employee_id' => $employeeA->id,
                    'event_type' => 'CLOCK_IN',
                ]],
            ]);

        $res->assertOk();
        $this->assertSame(1, (int) $res->json('ingested'));

        $event = \App\Models\HRMbot\AttendanceEvent::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($branchA->id, $event->branch_id);
    }

    // ── D2 — branch-tagged reference tables validated at branch level ────

    public function test_restricted_user_cannot_generate_into_foreign_payroll_period(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        $periodB = \App\Models\HRMbot\PayrollPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'name' => 'Nov B',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'status' => 'active',
        ]);

        $user = $this->makeRestrictedUser($company, [$branchA], ['payslip.create']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/payslips/generate', ['payroll_period_id' => $periodB->id])
            ->assertStatus(422);

        $this->assertDatabaseMissing('payslips', ['payroll_period_id' => $periodB->id]);
    }

    public function test_restricted_user_cannot_sell_to_foreign_branch_customer(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'P ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'product',
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
        $foreignCustomer = Customer::create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'name' => 'Foreign Cust',
            'code' => 'FC-' . uniqid(),
            'is_active' => true,
        ]);
        // Company-level (shared) customer stays usable for everyone.
        $sharedCustomer = Customer::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Shared Cust',
            'code' => 'SC-' . uniqid(),
            'is_active' => true,
        ]);

        $user = $this->makeRestrictedUser($company, [$branchA], ['sales.create']);

        $payload = fn ($customerId) => [
            'customer_id' => $customerId,
            'branch_id' => $branchA->id,
            'sale_date' => '2026-11-05',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ];

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/sales', $payload($foreignCustomer->id))
            ->assertStatus(422);

        $this->assertDatabaseMissing('sales', ['customer_id' => $foreignCustomer->id]);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/sales', $payload($sharedCustomer->id))
            ->assertStatus(201);
    }

    public function test_account_mapping_write_requires_branch_access(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->makeRestrictedUser($company, [$branchA], ['accounting.mappings']);

        $account = \Modules\Accounting\Models\Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'account_number' => '9' . random_int(100, 999),
            'name' => 'Cash ' . uniqid(),
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_active' => true,
        ]);

        $mapping = fn ($branchId) => [[
            'key' => 'sale.revenue',
            'account_id' => $account->id,
            'branch_id' => $branchId,
        ]];

        // Foreign branch → 403.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->putJson('/accounting/api/account-mappings', ['mappings' => $mapping($branchB->id)])
            ->assertStatus(403);

        // Company-level mapping → 403 for restricted users.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->putJson('/accounting/api/account-mappings', ['mappings' => $mapping(null)])
            ->assertStatus(403);

        // Own branch → allowed.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->putJson('/accounting/api/account-mappings', ['mappings' => $mapping($branchA->id)])
            ->assertOk();

        $this->assertDatabaseHas('acc_account_mappings', [
            'key' => 'sale.revenue',
            'branch_id' => $branchA->id,
            'account_id' => $account->id,
        ]);
        $this->assertDatabaseMissing('acc_account_mappings', [
            'key' => 'sale.revenue',
            'branch_id' => $branchB->id,
        ]);
    }

    // ── D3 — journal writes resolve a writable branch ────────────────────

    public function test_restricted_user_cannot_draft_journal_without_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        // Two accessible branches — EnforceUserScope only auto-pins a
        // single-branch user, so with [A, C] and no session pin there is
        // no working location and a branch must be submitted explicitly.
        $branchC = $this->makeBranch($company, 'C');
        $user = $this->makeRestrictedUser($company, [$branchA, $branchC], ['journals.create']);

        $account = fn ($num, $type = 'asset', $sub = 'cash') => \Modules\Accounting\Models\Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'account_number' => $num,
            'name' => 'Acc ' . $num,
            'account_type' => $type,
            'account_sub_type' => $sub,
            'is_active' => true,
        ]);
        // Credit-normal account on the credit line so the sufficiency
        // check passes (crediting a zero-balance asset goes negative).
        [$a1, $a2] = [$account('8001'), $account('8002', 'liability', 'accounts_payable')];

        $payload = fn ($extra = []) => array_merge([
            'entry_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $a1->id, 'debit' => 100],
                ['account_id' => $a2->id, 'credit' => 100],
            ],
        ], $extra);

        // No session pin, no branch field → 422 (was: NULL draft they
        // could neither see nor approve).
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/accounting/api/journals', $payload())
            ->assertStatus(422);

        // Explicit foreign branch → 403.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/accounting/api/journals', $payload(['branch_id' => $branchB->id]))
            ->assertStatus(403);

        // Own branch → draft lands on branch A.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/accounting/api/journals', $payload(['branch_id' => $branchA->id]))
            ->assertStatus(201);

        $journal = \Modules\Accounting\Models\Journal::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($branchA->id, $journal->branch_id);
    }

    // ── Bell — company-scoped notifications only surface in their company ──

    public function test_notification_bell_hides_other_company_rows(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeCompanyUser($companyA);
        $user->companies()->attach($companyB);

        $insert = fn (int $companyId, string $title) => \Illuminate\Support\Facades\DB::table('notifications')->insert([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'type' => 'App\\Notifications\\Test',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => $user->id,
            'data' => json_encode(['company_id' => $companyId, 'title' => $title]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $insert($companyA->id, 'A alert');
        $insert($companyB->id, 'B alert');
        // User-level alert (no company_id) must always show.
        \Illuminate\Support\Facades\DB::table('notifications')->insert([
            'id' => \Illuminate\Support\Str::uuid()->toString(),
            'type' => 'App\\Notifications\\Security',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => $user->id,
            'data' => json_encode(['title' => 'Security alert', 'security' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->getJson('/api/notifications')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('data.title');
        $this->assertTrue($titles->contains('A alert'));
        $this->assertTrue($titles->contains('Security alert'));
        $this->assertFalse($titles->contains('B alert'));
        $this->assertSame(2, $response->json('unread_count'));
    }
}
