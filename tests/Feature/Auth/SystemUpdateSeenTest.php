<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "What's new" acknowledgement — api/login and api/user expose
 * last_seen_update_version so the SPA can pop the newest published
 * update once; api/system-updates/seen stamps it on dismiss.
 */
class SystemUpdateSeenTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        $user = User::factory()->create([
            'role' => 'admin',
            'password' => bcrypt('C0r!pw1'),
        ]);

        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        return $user;
    }

    public function test_login_payload_carries_unseen_flag(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'C0r!pw1',
        ])->assertOk()
            ->assertJsonPath('user.last_seen_update_version', null);
    }

    public function test_seen_stamps_version_and_payloads_reflect_it(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/system-updates/seen', ['version' => '1.4.2'])
            ->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'last_seen_update_version' => '1.4.2',
        ]);

        $this->actingAs($user)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.last_seen_update_version', '1.4.2');
    }

    public function test_seen_requires_auth_and_a_version(): void
    {
        $this->postJson('/api/system-updates/seen', ['version' => '1.4.2'])
            ->assertUnauthorized();

        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/system-updates/seen', [])
            ->assertUnprocessable();
    }
}
