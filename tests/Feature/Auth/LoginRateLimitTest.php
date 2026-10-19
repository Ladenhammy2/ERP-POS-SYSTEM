<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setupUser(): array
    {
        $user = User::factory()->create([
            'role' => 'admin',
            'email' => 'test@example.com',
            'password' => bcrypt('correct-password'),
        ]);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_login_allows_attempts_under_the_limit(): void
    {
        $this->setupUser();

        // 4 failed attempts should still be allowed (limit is 5 per minute).
        for ($i = 0; $i < 4; $i++) {
            $response = $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ]);
            $response->assertStatus(401);
        }
    }

    public function test_login_blocks_after_exceeding_the_limit(): void
    {
        $this->setupUser();

        // 5 attempts (the limit) — the 5th should be the last allowed.
        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ]);
            $response->assertStatus(401);
        }

        // 6th attempt should be throttled.
        $response = $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(429);
        $response->assertJsonPath('message', fn ($m) => str_contains($m, 'Too many login attempts'));
        $response->assertJsonStructure(['retry_after']);
    }

    public function test_login_throttle_returns_retry_after_header(): void
    {
        $this->setupUser();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ]);
        }

        $response = $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
    }

    public function test_failed_login_attempts_are_logged_to_audit_log(): void
    {
        [$user] = $this->setupUser();

        $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_failed',
            'user_id' => $user->id,
            'subject_name' => $user->name,
        ]);
    }

    /** Branch-only users have no company_user row — the audit must still resolve their company. */
    public function test_failed_login_for_branch_only_user_is_logged_to_branch_company(): void
    {
        $user = User::factory()->create([
            'role' => 'cashier',
            'email' => 'branch-only@example.com',
            'password' => bcrypt('correct-password'),
        ]);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $branch = \App\Models\Branch::create([
            'company_id' => $company->id,
            'name' => 'Only Branch',
            'is_active' => true,
        ]);
        $user->branches()->attach($branch); // branch-only — no company_user row

        $this->postJson('/api/login', [
            'email' => 'branch-only@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(401); // not a 500 from the audit insert

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_failed',
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]);
    }

    public function test_successful_login_is_not_throttled(): void
    {
        $this->setupUser();

        // A valid login should succeed even after a few failed attempts
        // (as long as we stay under the limit).
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ]);
        }

        $response = $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'correct-password',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('message', 'Login successful');
    }

    /** The SPA's 419 recovery endpoint: guest-reachable, returns the token
     *  and re-issues the XSRF-TOKEN cookie axios sends back automatically. */
    public function test_csrf_token_endpoint_returns_token_and_cookie(): void
    {
        $res = $this->getJson('/csrf-token');

        $res->assertOk()->assertJsonStructure(['csrf_token']);
        $res->assertCookie('XSRF-TOKEN');
        $this->assertNotEmpty($res->json('csrf_token'));
    }

    /** Denied logins invalidate the session — the response must carry the
     *  rotated token or the next attempt on the same screen 419s. */
    public function test_denied_login_returns_rotated_csrf_token(): void
    {
        [$user] = $this->setupUser();
        $user->forceFill(['status' => 'inactive'])->save();

        $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'correct-password',
        ])->assertStatus(403)->assertJsonStructure(['message', 'csrf_token']);
    }

    /** A real sign-in clears the email|ip bucket — mid-burst users don't
     *  inherit the attacker's (or their own typos') remaining penalty. The
     *  IP-wide bucket is intentionally left counting. */
    public function test_successful_login_clears_the_targeted_throttle_bucket(): void
    {
        $this->setupUser();

        // Burn 4 of the 5 per-minute attempts on the targeted bucket.
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        // Success clears the bucket — the failures below count fresh.
        $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'correct-password',
        ])->assertStatus(200);

        // Without the clear these are attempts 6-9 → all would 429.
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }
    }
}
