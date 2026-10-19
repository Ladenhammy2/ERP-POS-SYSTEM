<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * X4 — POST /api/auth/verify-password backs the POS terminal lock screen.
 *
 * It must verify only the signed-in user's password, be rate-limited like
 * password-change, and audit failed unlock attempts.
 */
class VerifyPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_correct_password_verifies(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)
            ->postJson('/api/auth/verify-password', ['password' => 'password'])
            ->assertStatus(200);
    }

    public function test_wrong_password_is_rejected_and_audited(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)
            ->postJson('/api/auth/verify-password', ['password' => 'wrong'])
            ->assertStatus(422);

        $audit = AuditLog::where('action', 'terminal_unlock_failed')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($user->id, $audit->user_id);
        $this->assertSame('auth', $audit->module);
    }

    public function test_verify_is_rate_limited(): void
    {
        [$user] = $this->setupCompanyScope();

        // password-change limiter: 3 attempts per minute per user.
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)
                ->postJson('/api/auth/verify-password', ['password' => 'wrong']);
        }

        $this->actingAs($user)
            ->postJson('/api/auth/verify-password', ['password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/auth/verify-password', ['password' => 'password'])
            ->assertStatus(401);
    }
}
