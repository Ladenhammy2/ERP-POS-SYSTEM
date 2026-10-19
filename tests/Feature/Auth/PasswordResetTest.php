<?php

namespace Tests\Feature\Auth;

use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create([
            'email' => 'reset-me@example.com',
            'password' => bcrypt('OldPass123'),
            'status' => 'active',
        ]);
    }

    public function test_forgot_password_sends_reset_email_for_known_user(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'If that email belongs to an account, a reset link is on its way.');

        Mail::assertSent(PasswordResetLink::class, fn ($m) => $m->hasTo($user->email));

        $row = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($row);
        $this->assertNotSame('', (string) $row->token);
    }

    public function test_forgot_password_lies_for_unknown_email(): void
    {
        Mail::fake();

        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If that email belongs to an account, a reset link is on its way.');

        Mail::assertNothingSent();
    }

    public function test_forgot_password_lies_for_deactivated_user(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $user->forceFill(['status' => 'suspended'])->save();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        Mail::assertNothingSent();
        $this->assertNull(DB::table('password_reset_tokens')->where('email', $user->email)->first());
    }

    public function test_resend_within_60_seconds_does_not_regenerate_token(): void
    {
        Mail::fake();
        $user = $this->makeUser();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $first = DB::table('password_reset_tokens')->where('email', $user->email)->first();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $second = DB::table('password_reset_tokens')->where('email', $user->email)->first();

        $this->assertSame($first->token, $second->token);
        Mail::assertSent(PasswordResetLink::class, 1);
    }

    public function test_reset_with_valid_token_changes_password_and_unlocks(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $user->forceFill(['locked_until' => now()->addHour(), 'failed_login_count' => 25])->save();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        // Recover the plaintext token the email carried.
        $mail = Mail::sent(PasswordResetLink::class)->first();
        parse_str(parse_url($mail->resetUrl, PHP_URL_QUERY), $q);
        $token = $q['reset_token'];

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('NewPass456', $fresh->password));
        $this->assertNull($fresh->locked_until);
        $this->assertSame(0, (int) $fresh->failed_login_count);
        $this->assertNull(DB::table('password_reset_tokens')->where('email', $user->email)->first());
    }

    public function test_reset_rejects_bad_token_and_expired_token(): void
    {
        $user = $this->makeUser();

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('valid-token-'.str_repeat('a', 53)),
            'created_at' => now(),
        ]);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => str_repeat('x', 64),
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertStatus(422);

        DB::table('password_reset_tokens')->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(61)]);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => 'valid-token-'.str_repeat('a', 53),
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('OldPass123', $user->fresh()->password));
    }

    public function test_reset_revokes_existing_sessions(): void
    {
        if (config('session.driver') !== 'database') {
            $this->markTestSkipped('sessions table driver only');
        }
        Mail::fake();
        $user = $this->makeUser();
        DB::table('sessions')->insert([
            'id' => 'sess-1',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $mail = Mail::sent(PasswordResetLink::class)->first();
        parse_str(parse_url($mail->resetUrl, PHP_URL_QUERY), $q);

        $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $q['reset_token'],
            'password' => 'NewPass456',
            'password_confirmation' => 'NewPass456',
        ])->assertOk();

        $this->assertNull(DB::table('sessions')->where('user_id', $user->id)->first());
    }

    public function test_reset_rejects_weak_passwords(): void
    {
        $user = $this->makeUser();
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make(str_repeat('t', 64)),
            'created_at' => now(),
        ]);

        foreach (['lowercase1', 'NOUPPER1', 'NoDigitsHere'] as $weak) {
            $this->postJson('/api/reset-password', [
                'email' => $user->email,
                'token' => str_repeat('t', 64),
                'password' => $weak,
                'password_confirmation' => $weak,
            ])->assertStatus(422);
        }
    }
}
