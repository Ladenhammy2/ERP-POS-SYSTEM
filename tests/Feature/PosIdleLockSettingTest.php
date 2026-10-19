<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * The POS terminal idle-lock timeout is a per-company setting
 * (companies.pos_idle_lock_minutes) — it must be exposed on
 * api/company/current for the frontend and bounded on write.
 */
class PosIdleLockSettingTest extends TestCase
{
    use RefreshDatabase;

    private function adminIn(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company->id);
        $this->actingAs($user);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    public function test_current_company_exposes_idle_lock_minutes(): void
    {
        $company = Company::create([
            'name' => 'Lock Co',
            'is_active' => true,
            'pos_idle_lock_minutes' => 12,
        ]);
        $this->adminIn($company);

        $this->getJson('api/company/current')
            ->assertOk()
            ->assertJsonPath('data.pos_idle_lock_minutes', 12);
    }

    public function test_idle_lock_minutes_defaults_to_five(): void
    {
        $company = Company::create(['name' => 'Default Co', 'is_active' => true]);
        $this->adminIn($company);

        $this->getJson('api/company/current')
            ->assertOk()
            ->assertJsonPath('data.pos_idle_lock_minutes', 5);
    }

    public function test_idle_lock_minutes_is_validated_and_persisted(): void
    {
        $company = Company::create(['name' => 'Bounds Co', 'is_active' => true]);
        $this->adminIn($company);

        $payload = fn (int $minutes) => ['name' => $company->name, 'pos_idle_lock_minutes' => $minutes];

        $this->putJson("api/companies/{$company->id}", $payload(0))->assertStatus(422);
        $this->putJson("api/companies/{$company->id}", $payload(481))->assertStatus(422);

        $this->putJson("api/companies/{$company->id}", $payload(15))->assertOk();
        $this->assertSame(15, (int) $company->fresh()->pos_idle_lock_minutes);
    }
}
