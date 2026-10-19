<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Expense;
use App\Models\POSbot\PosRegister;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class BranchScopingTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Company'): Company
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

    private function makeCustomer(array $attrs = []): Customer
    {
        return Customer::create([
            'name' => 'Cust ' . uniqid(),
            'code' => 'C-' . uniqid(),
            'is_active' => true,
            ...$attrs,
        ]);
    }

    /** Branch-only user sees their assigned branch + company-level (NULL) rows. */
    public function test_branch_only_user_sees_assigned_branch_and_company_level_records(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Branch A');
        $branchB = $this->makeBranch($company, 'Branch B');

        Session::put('current_company_id', $company->id);

        $inA = $this->makeCustomer(['branch_id' => $branchA->id]);
        $inB = $this->makeCustomer(['branch_id' => $branchB->id]);
        $companyLevel = $this->makeCustomer(['branch_id' => null]);

        $user = User::factory()->create(['role' => 'cashier']);
        $user->branches()->attach($branchA);
        $this->actingAs($user);

        $visible = Customer::query()->pluck('id');

        $this->assertTrue($visible->contains($inA->id));
        $this->assertTrue($visible->contains($companyLevel->id));
        $this->assertFalse($visible->contains($inB->id));
    }

    /** A user restricted to exactly one branch lands on it automatically. */
    public function test_single_branch_user_is_auto_scoped_by_middleware(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only Branch');

        $user = User::factory()->create(['role' => 'cashier']);
        $user->branches()->attach($branch);

        $this->actingAs($user)
            ->getJson('/api/branch/current')
            ->assertOk()
            ->assertJsonPath('data.id', $branch->id);
    }

    /** Company-level users are NOT auto-scoped — they keep "all branches" view. */
    public function test_company_level_user_keeps_all_branches_view(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'Branch A');

        $user = User::factory()->create(['role' => 'cashier']);
        $user->companies()->attach($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/branch/current')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    /** A register always runs at a location — restricted users must pin one. */
    public function test_pos_register_requires_branch_when_company_has_branches(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Branch A');
        $branchB = $this->makeBranch($company, 'Branch B');

        // Restricted to two branches — no single-branch auto-pin, so the
        // union view can't open a register without picking a location.
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        $user->branches()->attach([$branchA->id, $branchB->id]);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/pos-registers/open', [])
            ->assertStatus(422)
            ->assertJsonPath('branch_required', true);
    }

    /** Company-level users may open a Head Office register (branch_id NULL). */
    public function test_pos_register_opens_at_head_office_for_company_level_user(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'Branch A');

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/pos-registers/open', [])
            ->assertStatus(201);

        $this->assertDatabaseHas('pos_registers', [
            'company_id' => $company->id,
            'branch_id' => null,
            'status' => 'OPEN',
        ]);
    }

    /** Companies with zero branches still open a company-level register. */
    public function test_pos_register_opens_without_branch_when_company_has_none(): void
    {
        $company = $this->makeCompany();

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/pos-registers/open', [])
            ->assertStatus(201);

        $this->assertDatabaseHas('pos_registers', [
            'company_id' => $company->id,
            'branch_id' => null,
            'status' => 'OPEN',
        ]);
    }

    /** Register open succeeds when a branch is selected in session. */
    public function test_pos_register_opens_at_selected_branch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Branch A');

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $this->actingAs($admin)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branch->id,
            ])
            ->postJson('/api/pos-registers/open', [])
            ->assertStatus(201);

        $this->assertDatabaseHas('pos_registers', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'OPEN',
        ]);
    }

    /** Branch switching rejects branches outside the session company. */
    public function test_cannot_switch_to_branch_of_another_company(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $foreignBranch = $this->makeBranch($companyB, 'Foreign Branch');

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($companyA);
        $admin->companies()->attach($companyB);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson("/api/branch/switch/{$foreignBranch->id}")
            ->assertStatus(403);
    }

    /** ?company_id=all returns branches across companies for the tree picker. */
    public function test_branches_all_returns_branches_across_companies(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $branchA = $this->makeBranch($companyA, 'A1');
        $branchB = $this->makeBranch($companyB, 'B1');

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);

        $res = $this->actingAs($admin)
            ->getJson('/api/branches?company_id=all')
            ->assertOk();

        $data = collect($res->json('data'));
        $this->assertTrue($data->pluck('id')->contains($branchA->id));
        $this->assertTrue($data->pluck('id')->contains($branchB->id));
        $this->assertSame('Company A', $data->firstWhere('id', $branchA->id)['company']['name']);
    }

    /** Records created by a single-branch user stamp that branch, not NULL. */
    public function test_single_branch_user_creates_records_stamped_with_branch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only Branch');

        $user = User::factory()->create(['role' => 'cashier']);
        $user->branches()->attach($branch);
        $this->actingAs($user);

        Session::put('current_company_id', $company->id);
        // Deliberately NO current_branch_id in session.

        $customer = $this->makeCustomer();
        $this->assertSame($branch->id, $customer->branch_id);
    }

    /** Company-level users can still create company-level (NULL) records. */
    public function test_company_level_user_can_create_company_wide_records(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'Branch A');
        $this->makeBranch($company, 'Branch B');

        $user = User::factory()->create(['role' => 'cashier']);
        $user->companies()->attach($company);
        $this->actingAs($user);

        Session::put('current_company_id', $company->id);

        $customer = $this->makeCustomer();
        $this->assertNull($customer->branch_id);
    }

    // ------------------------------------------------------------------
    // Restrictive branch semantics — company membership + branch rows =
    // restricted to the assigned branches (UltimatePOS permitted locations).
    // ------------------------------------------------------------------

    private function makeExpense(Company $company, ?int $branchId): Expense
    {
        return Expense::create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Test expense',
            'amount' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'status' => 'APPROVED',
            'payment_status' => 'UNPAID',
        ]);
    }

    private function makeRestrictedUser(Company $company, array $branches, array $permissionCodes = []): User
    {
        $role = Role::create(['name' => 'Accounts', 'code' => 'accounts', 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => 'accounts']);
        $user->companies()->attach($company);
        $user->branches()->attach(collect($branches)->pluck('id'));

        return $user;
    }

    /** A company member with branch rows is restricted to those branches —
     *  the scenario: accounts user attached to the company AND Sanitas. */
    public function test_company_member_with_branch_rows_is_restricted(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Other Branch');

        Session::put('current_company_id', $company->id);

        $expA = $this->makeExpense($company, $branchA->id);
        $expB = $this->makeExpense($company, $branchB->id);
        $expShared = $this->makeExpense($company, null);

        $user = $this->makeRestrictedUser($company, [$branchA]);
        $this->actingAs($user);

        $this->assertSame([$branchA->id], $user->accessibleBranchIds($company->id));
        $this->assertFalse($user->hasCompanyAccess($company->id));

        $visible = Expense::query()->pluck('id');
        $this->assertTrue($visible->contains($expA->id));
        $this->assertFalse($visible->contains($expB->id));
        // Strict (transactional) models hide company-level NULL rows too.
        $this->assertFalse($visible->contains($expShared->id));
    }

    /** Multi-branch restricted user sees the union of assigned branches. */
    public function test_multi_branch_user_sees_union_of_assigned_branches(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');
        $branchC = $this->makeBranch($company, 'Foreign');

        Session::put('current_company_id', $company->id);

        $expA = $this->makeExpense($company, $branchA->id);
        $expB = $this->makeExpense($company, $branchB->id);
        $expC = $this->makeExpense($company, $branchC->id);
        $expShared = $this->makeExpense($company, null);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB]);
        $this->actingAs($user);

        $visible = Expense::query()->pluck('id');
        $this->assertTrue($visible->contains($expA->id));
        $this->assertTrue($visible->contains($expB->id));
        $this->assertFalse($visible->contains($expC->id));
        $this->assertFalse($visible->contains($expShared->id));
    }

    /** A session branch narrows the union view to that single branch. */
    public function test_session_branch_narrows_union_view(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branchA->id);

        $expA = $this->makeExpense($company, $branchA->id);
        $expB = $this->makeExpense($company, $branchB->id);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB]);
        $this->actingAs($user);

        $visible = Expense::query()->pluck('id');
        $this->assertTrue($visible->contains($expA->id));
        $this->assertFalse($visible->contains($expB->id));
    }

    /** A pinned session branch must not hide shared masters (NULL branch_id). */
    public function test_pinned_session_branch_still_sees_shared_masters(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branchA->id);

        $shared = $this->makeCustomer(['branch_id' => null]);
        $inA = $this->makeCustomer(['branch_id' => $branchA->id]);
        $inB = $this->makeCustomer(['branch_id' => $branchB->id]);

        // Single-branch user auto-pinned by EnforceUserScope — exactly the
        // real-world cashier context that was losing shared masters.
        $user = $this->makeRestrictedUser($company, [$branchA], ['customers.view']);
        $this->actingAs($user);

        $visible = Customer::query()->pluck('id');
        $this->assertTrue($visible->contains($shared->id), 'shared (NULL) master hidden');
        $this->assertTrue($visible->contains($inA->id));
        $this->assertFalse($visible->contains($inB->id));
    }

    /** /api/branches returns only assigned branches for restricted users. */
    public function test_branches_index_lists_only_assigned_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeBranch($company, 'Other Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['branches.view']);

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/branches')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id');
        $this->assertSame([$branchA->id], $ids->values()->all());
    }

    /** /api/branches/accessible marks the user restricted + lists assigned. */
    public function test_accessible_endpoint_reports_restricted_access(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeBranch($company, 'Other Branch');

        $user = $this->makeRestrictedUser($company, [$branchA]);

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/branches/accessible')
            ->assertOk()
            ->assertJsonPath('has_company_access', false);

        $ids = collect($res->json('data'))->pluck('id');
        $this->assertSame([$branchA->id], $ids->values()->all());
    }

    /** ?company_id=all must not leak unassigned branches of the same company. */
    public function test_branches_all_does_not_leak_unassigned_branches(): void
    {
        $company = $this->makeCompany('Seha Core');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeBranch($company, 'HQ Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['branches.view']);

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/branches?company_id=all')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id');
        $this->assertSame([$branchA->id], $ids->values()->all());
    }

    /** A restricted user can filter to one of their assigned branches. */
    public function test_restricted_user_can_filter_to_assigned_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['products.stock_movement']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/stock-movements?branch_id={$branchA->id}")
            ->assertOk();
    }

    /** A same-company branch outside the user's set is rejected. */
    public function test_foreign_same_company_branch_filter_is_rejected(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Other Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['products.stock_movement']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/stock-movements?branch_id={$branchB->id}")
            ->assertStatus(403);
    }

    /** A branch from another company is rejected outright. */
    public function test_other_company_branch_filter_is_rejected(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Company');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $foreign = $this->makeBranch($other, 'Foreign Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['products.stock_movement']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/stock-movements?branch_id={$foreign->id}")
            ->assertStatus(403);
    }

    /** Admins still see every branch + company-level rows. */
    public function test_admin_sees_all_branches_and_shared_rows(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Other');

        Session::put('current_company_id', $company->id);

        $expA = $this->makeExpense($company, $branchA->id);
        $expB = $this->makeExpense($company, $branchB->id);
        $expShared = $this->makeExpense($company, null);

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);
        $this->actingAs($admin);

        $visible = Expense::query()->pluck('id');
        $this->assertTrue($visible->contains($expA->id));
        $this->assertTrue($visible->contains($expB->id));
        $this->assertTrue($visible->contains($expShared->id));
    }

    /** Branch search returns scope context so filters can mirror the sidebar. */
    public function test_branch_search_returns_context_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->makeRestrictedUser($company, [$branch], ['products.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/branches/search')
            ->assertOk()
            ->assertJsonPath('has_company_access', false)
            ->assertJsonPath('current_id', $branch->id)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Sanitas');
    }

    /** Multi-branch restricted user: no auto-selected current branch. */
    public function test_branch_search_multi_branch_has_no_current(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'West');
        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['products.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/branches/search')
            ->assertOk()
            ->assertJsonPath('has_company_access', false)
            ->assertJsonPath('current_id', null)
            ->assertJsonCount(2, 'data');
    }

    /** Admin/company-level search reports company access + all branches. */
    public function test_branch_search_reports_company_access_for_admin(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'Sanitas');
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/branches/search')
            ->assertOk()
            ->assertJsonPath('has_company_access', true)
            // Head Office pseudo-location (id 0) is prepended for
            // company-level users, then the real branch.
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 0)
            ->assertJsonPath('data.0.code', 'HO')
            ->assertJsonPath('data.1.name', 'Sanitas');
    }

    /** Company search returns accessible companies + the session company. */
    public function test_company_search_returns_accessible_and_current(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->makeRestrictedUser($company, [$branch], ['products.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/companies/search')
            ->assertOk()
            ->assertJsonPath('current_id', $company->id)
            ->assertJsonPath('can_switch', false)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $company->id);
    }

    /** Only admins may switch the active company. */
    public function test_company_switch_is_admin_only(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->makeRestrictedUser($company, [$branch], ['products.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("api/company/switch/{$other->id}")
            ->assertStatus(403);

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);
        $this->actingAs($admin)
            ->postJson("api/company/switch/{$other->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $other->id);
    }

    /** Branch-only user (no company_user row) still sees their branch's company. */
    public function test_company_search_includes_branch_derived_company(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');

        $role = Role::create(['name' => 'Accounts', 'code' => 'accounts', 'status' => 'active']);
        $role->permissions()->attach(
            Permission::create(['name' => 'products.view', 'code' => 'products.view', 'status' => 'active'])
        );
        $user = User::factory()->create(['role' => 'accounts']);
        $user->branches()->attach($branch->id); // branch only — no company pivot

        $this->actingAs($user)
            ->getJson('api/companies/search')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $company->id)
            ->assertJsonPath('can_switch', false)
            ->assertJsonPath('current_id', $company->id); // middleware auto-selected
    }

    /** Admin company search reports switch permission + all companies. */
    public function test_company_search_admin_can_switch(): void
    {
        $company = $this->makeCompany();
        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/companies/search')
            ->assertOk()
            ->assertJsonPath('can_switch', true)
            ->assertJsonPath('current_id', $company->id);
    }

    private function makeSale(Company $company, ?int $branchId, float $total = 100): void
    {
        \App\Models\POSbot\Sale::create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'invoice_no' => 'INV-' . uniqid(),
            'customer_id' => null,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'gross_subtotal' => $total,
            'discount_total' => 0,
            'net_subtotal' => $total,
            'tax_total' => 0,
            'grand_total' => $total,
            'amount_paid' => 0,
            'balance_due' => $total,
            'total_returned_amount' => 0,
            'created_by' => null,
        ]);
    }

    /** Dashboard stats honor ?branch_id= as a request filter (no switch). */
    public function test_dashboard_stats_filters_by_branch_param(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, $branchA->id, 100);
        $this->makeSale($company, $branchB->id, 250);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['pos_dashboard.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?branch_id={$branchA->id}")
            ->assertOk()
            ->assertJsonPath('data.today_sales', 100)
            ->assertJsonPath('data.today_sales_count', 1);
    }

    /** ?branch_id=all selects the accessible union (ignores session branch). */
    public function test_dashboard_stats_branch_all_returns_union(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, $branchA->id, 100);
        $this->makeSale($company, $branchB->id, 250);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['pos_dashboard.view']);

        $this->actingAs($user)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branchA->id, // session narrow — 'all' must override it
            ])
            ->getJson('/api/pos/dashboard/stats?branch_id=all')
            ->assertOk()
            ->assertJsonPath('data.today_sales', 350)
            ->assertJsonPath('data.today_sales_count', 2);
    }

    /** A foreign same-company branch param is rejected on the dashboard. */
    public function test_dashboard_stats_foreign_branch_param_rejected(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Other Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['pos_dashboard.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?branch_id={$branchB->id}")
            ->assertStatus(403);
    }

    /** ?company_id= filters to another accessible company — no session change. */
    public function test_dashboard_stats_company_param_filters_without_session_change(): void
    {
        $company = $this->makeCompany('Home Co');
        $other = $this->makeCompany('Other Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchOther = $this->makeBranch($other, 'Other Branch');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, $branchA->id, 100);
        $this->makeSale($other, $branchOther->id, 500);

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);

        // Filter to the other company → its data only.
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?company_id={$other->id}")
            ->assertOk()
            ->assertJsonPath('data.today_sales', 500);

        // A follow-up request without the param still resolves the session
        // company — the filter must not have mutated session state.
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/pos/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('data.today_sales', 100);
    }

    /** A company the user cannot access is rejected as a filter param. */
    public function test_dashboard_stats_inaccessible_company_param_rejected(): void
    {
        $company = $this->makeCompany();
        $other = $this->makeCompany('Other Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeBranch($other, 'Foreign Branch');

        $user = $this->makeRestrictedUser($company, [$branchA], ['pos_dashboard.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?company_id={$other->id}")
            ->assertStatus(403);
    }

    /** branches/search honors ?company_id= so the branch filter reloads. */
    public function test_branch_search_honors_company_param(): void
    {
        $company = $this->makeCompany('Home Co');
        $other = $this->makeCompany('Other Co');
        $this->makeBranch($company, 'Sanitas');
        $branchOther = $this->makeBranch($other, 'Other Branch');

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("api/branches/search?company_id={$other->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 0) // Head Office pseudo-location
            ->assertJsonPath('data.1.id', $branchOther->id)
            ->assertJsonPath('current_id', null); // session branch belongs to Home Co

        // Restricted user gets 403 for a company outside their access.
        $branchA = $this->makeBranch($company, 'Assigned');
        $user = $this->makeRestrictedUser($company, [$branchA], ['products.view']);
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("api/branches/search?company_id={$other->id}")
            ->assertStatus(403);
    }

    /** A tenant admin is NOT a platform admin — ?company_id= must not cross tenants. */
    public function test_tenant_admin_cannot_filter_into_foreign_company(): void
    {
        $company = $this->makeCompany('Home Co');
        $other = $this->makeCompany('Other Co');

        $admin = User::factory()->create(['role' => 'admin', 'is_superadmin' => false]);
        $admin->companies()->attach($company);

        // Own company filter passes; a foreign company is rejected.
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?company_id={$company->id}")
            ->assertOk();

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/pos/dashboard/stats?company_id={$other->id}")
            ->assertStatus(403);
    }

    /** ?branch_id= on the customers grid keeps shared (NULL) masters visible. */
    public function test_customers_branch_filter_includes_shared_rows(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        $shared = $this->makeCustomer(['branch_id' => null, 'company_id' => $company->id]);
        $inA = $this->makeCustomer(['branch_id' => $branchA->id, 'company_id' => $company->id]);
        $inB = $this->makeCustomer(['branch_id' => $branchB->id, 'company_id' => $company->id]);

        $user = $this->makeRestrictedUser($company, [$branchA], ['customers.view']);

        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson("/api/customers?page=1&branch_id={$branchA->id}")
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($shared->id), 'shared customer filtered out');
        $this->assertTrue($ids->contains($inA->id));
        $this->assertFalse($ids->contains($inB->id));
    }

    /** ?branch_id=0 narrows a listing to company-level (NULL branch) rows. */
    public function test_branch_id_zero_filters_to_company_level_rows(): void
    {
        $company = $this->makeCompany('Home Co');
        $branch = $this->makeBranch($company, 'Sanitas');

        $this->makeSale($company, null, 100);        // company-level
        $this->makeSale($company, $branch->id, 250); // branch row

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $res = $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/sales?branch_id=0')
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertNull($res->json('data.0.branch_id'));
        $this->assertEquals(100, (float) $res->json('data.0.grand_total'));
    }

    /** ?branch_id=0 is off-limits for branch-restricted users. */
    public function test_branch_id_zero_rejected_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeSale($company, null, 100);

        $user = $this->makeRestrictedUser($company, [$branchA], ['sales.manage']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson('/api/sales?branch_id=0')
            ->assertStatus(403);
    }

    /** branches/search surfaces the Head Office pseudo-location only to
     *  company-level users — restricted users keep their assigned list. */
    public function test_branch_search_head_office_option_respects_access(): void
    {
        $company = $this->makeCompany('Home Co');
        $branchA = $this->makeBranch($company, 'Sanitas');

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/branches/search')
            ->assertOk()
            ->assertJsonPath('data.0.id', 0)
            ->assertJsonPath('data.0.code', 'HO')
            ->assertJsonPath('data.1.id', $branchA->id);

        $user = $this->makeRestrictedUser($company, [$branchA], ['sales.manage']);
        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('api/branches/search')
            ->assertOk()
            ->assertJsonPath('has_company_access', false);

        $this->assertFalse(
            collect($res->json('data'))->contains('id', 0),
            'restricted user must not see the Head Office option'
        );
    }

    /** ?branch_id=0 (Head Office) on the dashboard shows NULL-branch sales —
     *  the reported "zero data" regression. */
    public function test_dashboard_stats_branch_id_zero_returns_company_level_sales(): void
    {
        $company = $this->makeCompany('Home Co');
        $branchA = $this->makeBranch($company, 'Sanitas');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, null, 400);        // company-level
        $this->makeSale($company, $branchA->id, 250); // branch row

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/pos/dashboard/stats?branch_id=0')
            ->assertOk()
            ->assertJsonPath('data.total_sales', 400)
            ->assertJsonPath('data.total_sales_count', 1);
    }

    /** ?branch_id=0 on the dashboard is off-limits for branch-restricted users. */
    public function test_dashboard_stats_branch_id_zero_rejected_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $this->makeSale($company, null, 400);

        $user = $this->makeRestrictedUser($company, [$branchA], ['pos_dashboard.view']);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/pos/dashboard/stats?branch_id=0')
            ->assertStatus(403);
    }

    /** Monthly sales trend honors ?branch_id=0 — one Head Office series
     *  carrying only company-level (NULL branch) sales. */
    public function test_dashboard_monthly_trend_branch_id_zero(): void
    {
        $company = $this->makeCompany('Home Co');
        $branchA = $this->makeBranch($company, 'Sanitas');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, null, 400);
        $this->makeSale($company, $branchA->id, 250);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $res = $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/pos/dashboard/monthly-sales-trend?branch_id=0')
            ->assertOk();

        $series = collect($res->json('data.series'));
        $this->assertCount(1, $series);
        $this->assertStringContainsString('Head Office', $series->first()['name']);
        $this->assertEquals(400, collect($series->first()['data'])->sum('value'));
    }

    /** A branch-restricted user must pick a working location — a sale with no
     *  branch would be an unattributed company-level record they can't see. */
    public function test_restricted_user_cannot_create_sale_without_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        $product = \App\Models\POSbot\Product::create([
            'company_id' => $company->id,
            'name' => 'Widget',
            'sku' => 'W-' . uniqid(),
            'track_stock' => false,
            'is_active' => true,
        ]);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['sales.manage']);

        // Two accessible branches → no auto-pin → session branch stays null.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/sales', [
                'sale_date' => now()->toDateString(),
                'status' => 'DRAFT',
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => 10,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                    'tax_rate' => 0,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('branch_required', true);
    }

    /** With a working location selected, the same user can create the sale. */
    public function test_restricted_user_creates_sale_at_selected_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        $product = \App\Models\POSbot\Product::create([
            'company_id' => $company->id,
            'name' => 'Widget',
            'sku' => 'W-' . uniqid(),
            'track_stock' => false,
            'is_active' => true,
        ]);

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['sales.manage']);

        $this->actingAs($user)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branchA->id,
            ])
            ->postJson('/api/sales', [
                'sale_date' => now()->toDateString(),
                'status' => 'DRAFT',
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => 10,
                    'discount_type' => 'NONE',
                    'discount_value' => 0,
                    'tax_rate' => 0,
                ]],
            ])
            ->assertCreated();

        $this->assertDatabaseHas('sales', [
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'status' => 'DRAFT',
        ]);
    }

    /** ?branch_id=all on a listing returns the union and overrides a
     *  session-pinned branch — the "All Branches" filter option. */
    public function test_branch_id_all_returns_union_for_company_user(): void
    {
        $company = $this->makeCompany('Home Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        $this->makeSale($company, null, 100);        // company-level
        $this->makeSale($company, $branchA->id, 200);
        $this->makeSale($company, $branchB->id, 300);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $res = $this->actingAs($admin)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branchA->id, // 'all' must override this narrow
            ])
            ->getJson('/api/sales?branch_id=all')
            ->assertOk();

        $this->assertCount(3, $res->json('data'));
    }

    /** Restricted users get the union of their assigned branches — never
     *  company-level rows or unassigned branches. */
    public function test_branch_id_all_restricted_user_sees_assigned_union(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');
        $branchC = $this->makeBranch($company, 'Off-limits');

        $this->makeSale($company, null, 100);         // company-level — hidden
        $this->makeSale($company, $branchA->id, 200);
        $this->makeSale($company, $branchB->id, 300);
        $this->makeSale($company, $branchC->id, 400); // not assigned — hidden

        $user = $this->makeRestrictedUser($company, [$branchA, $branchB], ['sales.manage']);

        $res = $this->actingAs($user)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branchA->id, // 'all' overrides the pinned branch
            ])
            ->getJson('/api/sales?branch_id=all')
            ->assertOk();

        $this->assertCount(2, $res->json('data'));
        $this->assertFalse(
            collect($res->json('data'))->contains(
                fn ($r) => (float) $r['grand_total'] === 400.0 || $r['branch_id'] === null
            ),
            'restricted union must exclude unassigned branches and company-level rows'
        );
    }

    /** ?branch_id=all never leaks another company's rows. */
    public function test_branch_id_all_never_crosses_company(): void
    {
        $company = $this->makeCompany('Home Co');
        $other = $this->makeCompany('Other Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchOther = $this->makeBranch($other, 'Foreign');

        $this->makeSale($company, $branchA->id, 200);
        $this->makeSale($other, $branchOther->id, 500);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $res = $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/sales?branch_id=all')
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertEquals(200, (float) $res->json('data.0.grand_total'));
    }

    /** Recent-sales widget must return rows for branch_id=all — even with a
     *  session-pinned branch — and include the branch label per row. */
    public function test_recent_sales_all_branches_returns_rows(): void
    {
        $company = $this->makeCompany('Home Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);
        $this->makeSale($company, null, 100);
        $this->makeSale($company, $branchA->id, 200);
        $this->makeSale($company, $branchB->id, 300);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);

        $res = $this->actingAs($admin)
            ->withSession([
                'current_company_id' => $company->id,
                'current_branch_id' => $branchA->id, // pinned — 'all' must override
            ])
            ->getJson('/api/pos/dashboard/recent-sales?branch_id=all')
            ->assertOk();

        $this->assertCount(3, $res->json('data'));
        $this->assertNotEmpty($res->json('data.0.branch'));
        // Client-side BRANCH_FILTER matches on branch_id — it must ship in
        // the payload or every row resolves to the '0' fallback.
        $this->assertEqualsCanonicalizing(
            [null, $branchA->id, $branchB->id],
            array_column($res->json('data'), 'branch_id')
        );
    }

    /** Reorder/expiry widgets ship the branch fields their filters match on. */
    public function test_alert_widgets_ship_branch_fields_for_filters(): void
    {
        $company = $this->makeCompany('Widget Co');
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Riverside');

        Session::put('current_company_id', $company->id);

        $product = \App\Models\POSbot\Product::create([
            'company_id' => $company->id,
            'name' => 'Alert Product',
            'sku' => 'ALT-' . uniqid(),
            'track_stock' => true,
            'is_active' => true,
            'reorder_level' => 5,
        ]);

        // Stock in two branches (below reorder level) + a company-level row.
        foreach ([$branchA->id, $branchB->id, null] as $bid) {
            \App\Models\POSbot\MasterProductStock::create([
                'company_id' => $company->id,
                'branch_id' => $bid,
                'product_id' => $product->id,
                'quantity' => 1,
                'reserved_quantity' => 0,
                'available_quantity' => 1,
            ]);
        }

        \App\Models\POSbot\ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'batch_number' => 'B-' . uniqid(),
            'expiry_date' => now()->addDays(10)->toDateString(),
            'initial_quantity' => 10,
            'current_quantity' => 10,
            'unit_cost' => 1,
            'status' => 'ACTIVE',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company->id);
        $session = ['current_company_id' => $company->id];

        $reorder = $this->actingAs($admin)->withSession($session)
            ->getJson('/api/pos/dashboard/stock-reorder-alerts?branch_id=all')
            ->assertOk();
        $row = collect($reorder->json('data'))->firstWhere('id', $product->id);
        $this->assertNotNull($row);
        // Reorder rows carry the id set their comma-joined branch column
        // describes — the client-side filter matches membership in it.
        $this->assertEqualsCanonicalizing(
            [$branchA->id, $branchB->id, null],
            $row['branch_ids']
        );

        $expiry = $this->actingAs($admin)->withSession($session)
            ->getJson('/api/pos/dashboard/expiry-alerts?branch_id=all')
            ->assertOk();
        $batch = collect($expiry->json('data'))->firstWhere('product_name', 'Alert Product');
        $this->assertNotNull($batch);
        $this->assertSame($branchA->id, $batch['branch_id']);
    }
}
