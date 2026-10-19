<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * BR1–BR3 — branch registry hardening: guarded/attended delete
 * (company-level gate, relocation counts, transaction-scoped audit),
 * per-company unique `code` validation, and verb-level nav/controls.
 */
class BranchManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Test Company', 'is_active' => true]);
        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'HQ',
            'code' => 'HQ',
            'is_active' => true,
        ]);
        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = [], ?int $companyId = null): Role
    {
        $role = Role::create([
            'name' => ucfirst($code) . '-' . ($companyId ?? $this->company->id),
            'code' => $code,
            'status' => 'active',
            'company_id' => $companyId ?? $this->company->id,
        ]);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(
                ['code' => $permCode],
                ['name' => $permCode, 'status' => 'active']
            );
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create([
            'password' => bcrypt('secret-pass-1'),
            'status' => 'active',
            ...$attrs,
        ]);
    }

    /** Company-level member — company_user row only, no branch pins. */
    private function companyMember(string $role): User
    {
        $user = $this->makeUser(['role' => $role]);
        $user->companies()->attach($this->company);
        return $user;
    }

    // ---------------------------------------------------------------
    // BR2 — per-company unique code → clean 422, not a 500
    // ---------------------------------------------------------------

    public function test_duplicate_code_is_a_fielded_422_on_create(): void
    {
        $this->makeRole('branch-mgr', ['branches.create']);
        $actor = $this->companyMember('branch-mgr');

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson('/api/branches', ['name' => 'Copycat', 'code' => 'HQ'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertSame(1, Branch::where('code', 'HQ')->count());
    }

    public function test_update_to_another_branchs_code_is_a_422(): void
    {
        $this->makeRole('branch-mgr', ['branches.edit']);
        $actor = $this->companyMember('branch-mgr');
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'East', 'code' => 'E1', 'is_active' => true]);

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/branches/{$other->id}", ['name' => 'East', 'code' => 'HQ'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_update_keeps_own_code(): void
    {
        $this->makeRole('branch-mgr', ['branches.edit']);
        $actor = $this->companyMember('branch-mgr');

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/branches/{$this->branch->id}", ['name' => 'HQ Renamed', 'code' => 'HQ'])
            ->assertOk();

        $this->assertSame('HQ Renamed', $this->branch->fresh()->name);
    }

    public function test_same_code_allowed_in_another_company(): void
    {
        $otherCompany = Company::create(['name' => 'OtherCo', 'is_active' => true]);
        // The role must be owned by the tenant it grants in — a
        // company-scoped role resolves to nothing across tenants. A
        // distinct code too: resolvedRole picks `first()` by code.
        $this->makeRole('branch-mgr-other', ['branches.create'], $otherCompany->id);
        $actor = $this->makeUser(['role' => 'branch-mgr-other']);
        $actor->companies()->attach($otherCompany);

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $otherCompany->id])
            ->postJson('/api/branches', ['name' => 'TheirHQ', 'code' => 'HQ'])
            ->assertCreated();
    }

    // ---------------------------------------------------------------
    // BR1 — delete is attended: company-level gate, relocation counts,
    // transaction-scoped audit; transfers + grants actually die
    // ---------------------------------------------------------------

    public function test_branch_restricted_user_cannot_delete_branch(): void
    {
        $this->makeRole('branch-mgr', ['branches.delete']);
        $user = $this->makeUser(['role' => 'branch-mgr']);
        $user->branches()->attach($this->branch);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/branches/{$this->branch->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('branches', ['id' => $this->branch->id]);
    }

    public function test_delete_relocates_rows_and_strips_grants(): void
    {
        $this->makeRole('branch-mgr', ['branches.delete']);
        $actor = $this->companyMember('branch-mgr');

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Cust',
            'code' => 'C-1',
            'is_active' => true,
        ]);
        $grantee = $this->makeUser();
        $grantee->branches()->attach($this->branch);

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/branches/{$this->branch->id}")
            ->assertOk();

        $this->assertDatabaseMissing('branches', ['id' => $this->branch->id]);
        // nullOnDelete — the row survives at company level.
        $this->assertNull($customer->fresh()->branch_id);
        // cascadeOnDelete — the grant is gone.
        $this->assertDatabaseMissing('branch_user', ['branch_id' => $this->branch->id]);
        // audit lands in the session company's stream.
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'deleted',
            'subject_type' => 'Branch',
            'subject_name' => 'HQ',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_delete_destroys_stock_transfers(): void
    {
        $this->makeRole('branch-mgr', ['branches.delete']);
        $actor = $this->companyMember('branch-mgr');
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'East', 'is_active' => true]);

        DB::table('stock_transfers')->insert([
            'company_id' => $this->company->id,
            'transfer_number' => 'T-' . uniqid(),
            'source_branch_id' => $this->branch->id,
            'destination_branch_id' => $other->id,
            'dispatch_date' => '2026-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/branches/{$this->branch->id}")
            ->assertOk();

        $this->assertDatabaseMissing('stock_transfers', ['source_branch_id' => $this->branch->id]);
        $this->assertDatabaseHas('branches', ['id' => $other->id]);
    }

    public function test_index_decorates_references_and_is_current(): void
    {
        $this->makeRole('branch-mgr', ['branches.view']);
        $actor = $this->companyMember('branch-mgr');

        Customer::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'name' => 'Cust',
            'code' => 'C-1',
            'is_active' => true,
        ]);
        $grantee = $this->makeUser();
        $grantee->branches()->attach($this->branch);

        $data = $this->actingAs($actor)
            ->withSession([
                'current_company_id' => $this->company->id,
                'current_branch_id' => $this->branch->id,
            ])
            ->getJson('/api/branches?page=1')
            ->assertOk()
            ->json('data');

        $row = collect($data)->firstWhere('id', $this->branch->id);
        $this->assertSame(1, $row['references']['customers']);
        $this->assertSame(1, $row['references']['grants']);
        $this->assertTrue($row['is_current']);
    }

    public function test_expired_admin_grant_gets_no_admin_bypass_on_switch(): void
    {
        // `role === 'admin'` + role_expires_at in the past must resolve
        // as non-admin (roleGrantExpired). `switch` is permission-null,
        // so it reached the raw role check directly — an expired grant
        // used to skip the accessibleBranchIds gate entirely.
        $expiredAdmin = $this->makeUser([
            'role' => 'admin',
            'role_expires_at' => now()->subDay(),
        ]);
        $expiredAdmin->branches()->attach($this->branch);
        $other = Branch::create(['company_id' => $this->company->id, 'name' => 'East', 'is_active' => true]);

        $this->actingAs($expiredAdmin)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/branch/switch/{$other->id}")
            ->assertForbidden();

        // Their own assigned branch still switches fine.
        $this->actingAs($expiredAdmin)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/branch/switch/{$this->branch->id}")
            ->assertOk();
    }

    // ---------------------------------------------------------------
    // BR3 — verb-level codes map to a usable surface
    // ---------------------------------------------------------------

    public function test_view_only_holder_lists_but_cannot_write(): void
    {
        $this->makeRole('branch-viewer', ['branches.view']);
        $actor = $this->companyMember('branch-viewer');

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/branches?page=1')
            ->assertOk();

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson('/api/branches', ['name' => 'Sneaky', 'code' => 'S1'])
            ->assertForbidden();

        $this->actingAs($actor)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/branches/{$this->branch->id}", ['name' => 'Sneaky'])
            ->assertForbidden();
    }
}
