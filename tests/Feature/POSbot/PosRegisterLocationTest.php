<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\PosRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosRegisterLocationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    private function companyUser(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);

        return $user;
    }

    /** Branch-restricted user: company membership + assigned branch rows. */
    private function branchUser(Company $company, Branch ...$branches): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        foreach ($branches as $branch) {
            $user->branches()->attach($branch->id);
        }

        return $user;
    }

    private function sessionFor(Company $company, ?int $branchId = null): array
    {
        return ['current_company_id' => $company->id, 'current_branch_id' => $branchId];
    }

    private function registers()
    {
        return PosRegister::withoutGlobalScopes();
    }

    public function test_company_level_user_opens_head_office_register_with_no_session_branch(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'Sanitas');
        $user = $this->companyUser($company);

        $res = $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('api/pos-registers/open', ['opening_float' => 100]);

        $res->assertCreated();
        $this->assertNull($this->registers()->first()->branch_id);
    }

    public function test_company_level_user_opens_head_office_register_explicitly(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->companyUser($company);

        $res = $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->postJson('api/pos-registers/open', [
                'opening_float' => 100,
                'branch_id' => 0,
            ]);

        $res->assertCreated();
        $this->assertNull($this->registers()->first()->branch_id);
    }

    public function test_single_branch_user_is_auto_pinned_to_their_branch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->branchUser($company, $branch);

        // EnforceUserScope auto-pins a single permitted location — no 422.
        $res = $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('api/pos-registers/open', ['opening_float' => 100]);

        $res->assertCreated();
        $this->assertEquals($branch->id, $this->registers()->first()->branch_id);
    }

    public function test_multi_branch_restricted_user_must_pin_a_location(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'Sanitas');
        $branchB = $this->makeBranch($company, 'Downtown');
        $user = $this->branchUser($company, $branchA, $branchB);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('api/pos-registers/open', ['opening_float' => 100])
            ->assertStatus(422)
            ->assertJson(['branch_required' => true]);

        $this->assertEquals(0, $this->registers()->count());
    }

    public function test_restricted_user_cannot_open_head_office_register(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->branchUser($company, $branch);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->postJson('api/pos-registers/open', ['opening_float' => 100, 'branch_id' => 0])
            ->assertForbidden();

        $this->assertEquals(0, $this->registers()->count());
    }

    public function test_user_can_hold_a_register_per_location(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->companyUser($company);

        // Open the branch drawer while pinned to the branch.
        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->postJson('api/pos-registers/open', ['opening_float' => 100])
            ->assertCreated();

        // Same location again → rejected.
        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->postJson('api/pos-registers/open', ['opening_float' => 100])
            ->assertStatus(422);

        // Switch to "All Branches" → Head Office drawer opens alongside it.
        $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('api/pos-registers/open', ['opening_float' => 50])
            ->assertCreated();

        $this->assertEquals(2, $this->registers()->count());
        $this->assertEquals(
            [$branch->id, null],
            $this->registers()->orderBy('id')->pluck('branch_id')->all()
        );
    }

    public function test_active_register_matches_the_current_location(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Sanitas');
        $user = $this->companyUser($company);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->postJson('api/pos-registers/open', ['opening_float' => 100])->assertCreated();
        $branchRegister = $this->registers()->first();

        $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('api/pos-registers/open', ['opening_float' => 50])->assertCreated();
        $headOfficeRegister = $this->registers()->orderByDesc('id')->first();

        // All Branches → the Head Office drawer, not the branch drawer.
        $res = $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->getJson('api/pos-registers/active');
        $res->assertOk();
        $this->assertEquals($headOfficeRegister->id, $res->json('data.id'));

        // Pinned to the branch → its drawer.
        $res = $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->getJson('api/pos-registers/active');
        $this->assertEquals($branchRegister->id, $res->json('data.id'));
    }
}
