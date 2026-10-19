<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Modules\Notifications\Database\Seeders\NotificationsSeeder;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfPushToken;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\DispatchService;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_A = 'fcm-token-aaaaaaaaaaaaaaaaaaaaaaaa:APA91b_test';
    private const TOKEN_B = 'fcm-token-bbbbbbbbbbbbbbbbbbbbbbbb:APA91b_test';

    private ?string $credentialsPath = null;

    protected function tearDown(): void
    {
        if ($this->credentialsPath) {
            @unlink($this->credentialsPath);
        }
        parent::tearDown();
    }

    private function company(): Company
    {
        return Company::create(['name' => 'Push Co', 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function admin(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function sale(Company $company): Sale
    {
        return Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => null, 'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'gross_subtotal' => 100, 'discount_total' => 0, 'net_subtotal' => 100, 'tax_total' => 0,
            'grand_total' => 100, 'amount_paid' => 100, 'balance_due' => 0,
        ]);
    }

    /** Throwaway service-account key so the real JWT/OAuth path is exercised. */
    private function fakeCredentials(): void
    {
        $cnf = ['private_key_bits' => 2048];
        $key = @openssl_pkey_new($cnf);
        if (! $key && is_file($path = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf')) {
            $cnf['config'] = $path;
            $key = openssl_pkey_new($cnf);
        }
        if (! $key) {
            $this->markTestSkipped('OpenSSL key generation unavailable.');
        }
        openssl_pkey_export($key, $pem, null, $cnf);

        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentialsPath, json_encode([
            'type' => 'service_account',
            'project_id' => 'demo-project',
            'client_email' => 'push@demo-project.iam.gserviceaccount.com',
            'private_key' => $pem,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['notifications.fcm.credentials' => $this->credentialsPath]);
        Cache::forget('ntf:fcm:access_token');
    }

    public function test_user_registers_own_device_and_reregistration_moves_ownership(): void
    {
        $company = $this->company();
        $alice = $this->admin($company);
        $bob = $this->admin($company);

        $this->actingAs($alice)->postJson('notifications/api/push-tokens', ['token' => self::TOKEN_A])->assertOk();
        $this->assertDatabaseHas('ntf_push_tokens', ['token' => self::TOKEN_A, 'user_id' => $alice->id]);

        // Bob signs in on the same phone — Alice must stop getting its pushes.
        $this->actingAs($bob)->postJson('notifications/api/push-tokens', ['token' => self::TOKEN_A])->assertOk();
        $this->assertSame(1, NtfPushToken::where('token', self::TOKEN_A)->count());
        $this->assertDatabaseHas('ntf_push_tokens', ['token' => self::TOKEN_A, 'user_id' => $bob->id]);

        // Alice can't unregister a device she no longer owns.
        $this->actingAs($alice)->deleteJson('notifications/api/push-tokens', ['token' => self::TOKEN_A])->assertOk();
        $this->assertDatabaseHas('ntf_push_tokens', ['token' => self::TOKEN_A, 'user_id' => $bob->id]);

        $this->actingAs($bob)->deleteJson('notifications/api/push-tokens', ['token' => self::TOKEN_A])->assertOk();
        $this->assertDatabaseMissing('ntf_push_tokens', ['token' => self::TOKEN_A]);
    }

    public function test_registration_requires_auth_and_a_well_formed_token(): void
    {
        $this->postJson('notifications/api/push-tokens', ['token' => self::TOKEN_A])->assertStatus(401);

        $user = $this->admin($this->company());
        $this->actingAs($user)->postJson('notifications/api/push-tokens', ['token' => '<script>x</script>'])->assertStatus(422);
        $this->actingAs($user)->postJson('notifications/api/push-tokens', ['token' => 'short'])->assertStatus(422);
    }

    public function test_push_queues_only_for_staff_with_registered_devices(): void
    {
        Queue::fake();
        $company = $this->company();
        $withDevice = $this->admin($company);
        $this->admin($company); // no device
        NotificationsSeeder::seedForCompany($company->id);
        NtfTemplate::withoutGlobalScopes()->where('company_id', $company->id)->where('template_for', 'new_sale')
            ->update(['is_active' => true, 'auto_send_push' => true, 'auto_send_in_app' => false, 'auto_send_email' => false]);
        NtfPushToken::create(['user_id' => $withDevice->id, 'token' => self::TOKEN_A]);

        app(DispatchService::class)->trigger('new_sale', $this->sale($company));

        $logs = NtfLog::withoutGlobalScopes()->where('channel', 'push')->get();
        $this->assertCount(1, $logs);
        $this->assertSame((string) $withDevice->id, $logs->first()->recipient_address);
        $this->assertNotEmpty($logs->first()->subject);
    }

    public function test_delivery_signs_oauth_assertion_and_sends_to_every_device(): void
    {
        $this->fakeCredentials();
        $company = $this->company();
        $user = $this->admin($company);
        NtfPushToken::create(['user_id' => $user->id, 'token' => self::TOKEN_A]);
        NtfPushToken::create(['user_id' => $user->id, 'token' => self::TOKEN_B]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo-project/messages/1']),
        ]);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'push', 'template_for' => 'security_alert',
            'recipient_address' => (string) $user->id, 'subject' => 'Alert', 'message_body' => '<b>Hello</b> world',
            'payload' => ['security' => true], 'status' => 'queued',
        ]);

        app(DispatchService::class)->deliver($log);

        $this->assertSame('sent', $log->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth2.googleapis.com')
            && $r['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && substr_count($r['assertion'], '.') === 2);
        Http::assertSent(function ($r) {
            $message = json_decode($r->body(), true)['message'] ?? [];

            return str_contains($r->url(), 'projects/demo-project/messages:send')
                && $r->hasHeader('Authorization', 'Bearer ya29.test')
                && $message['token'] === self::TOKEN_B
                && $message['notification']['body'] === 'Hello world'
                && $message['data']['security'] === '1'
                && $message['android']['notification']['visibility'] === 'PRIVATE';
        });
        $this->assertSame(2, NtfPushToken::whereNotNull('last_used_at')->count());
    }

    public function test_unregistered_tokens_are_pruned_and_log_fails_when_nothing_delivered(): void
    {
        $this->fakeCredentials();
        $company = $this->company();
        $user = $this->admin($company);
        NtfPushToken::create(['user_id' => $user->id, 'token' => self::TOKEN_A]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => Http::response(['error' => [
                'code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
            ]], 404),
        ]);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'push', 'template_for' => 'new_sale',
            'recipient_address' => (string) $user->id, 'subject' => 'Sale', 'message_body' => 'Body', 'status' => 'queued',
        ]);

        app(DispatchService::class)->deliver($log);

        $this->assertSame('failed', $log->fresh()->status);
        $this->assertDatabaseMissing('ntf_push_tokens', ['token' => self::TOKEN_A]);
    }

    public function test_missing_credentials_fail_the_log_without_calling_out(): void
    {
        config(['notifications.fcm.credentials' => storage_path('app/private/does-not-exist.json')]);
        Http::fake();
        $company = $this->company();
        $user = $this->admin($company);
        NtfPushToken::create(['user_id' => $user->id, 'token' => self::TOKEN_A]);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'push', 'template_for' => 'new_sale',
            'recipient_address' => (string) $user->id, 'subject' => 'Sale', 'message_body' => 'Body', 'status' => 'queued',
        ]);

        app(DispatchService::class)->deliver($log);

        $this->assertSame('failed', $log->fresh()->status);
        $this->assertStringContainsString('not configured', $log->fresh()->error_message);
        Http::assertNothingSent();
        $this->assertDatabaseHas('ntf_push_tokens', ['token' => self::TOKEN_A]);
    }
}
