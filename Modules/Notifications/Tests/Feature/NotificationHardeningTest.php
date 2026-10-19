<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Notifications\Database\Seeders\NotificationsSeeder;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Support\TagParser;
use Tests\TestCase;

/**
 * Regression suite for the notification-security hardening batch:
 * XSS escaping, override gating, rate limits, audit trail, secret
 * masking/encryption, SSRF guards, resend bounds, security alerts,
 * opt-out enforcement and branch-scoped logs.
 */
class NotificationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Co'): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeAdmin(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function makeRestrictedUser(Company $company, array $permissionCodes, ?Branch $branch = null): User
    {
        $role = Role::create(['name' => 'Staff ' . uniqid(), 'code' => 'staff_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        if ($branch) {
            $user->branches()->attach($branch);
        }
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function makeSale(Company $company, ?Customer $customer = null): Sale
    {
        return Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'customer_id' => $customer?->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'gross_subtotal' => 100,
            'discount_total' => 0,
            'net_subtotal' => 100,
            'tax_total' => 0,
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'total_returned_amount' => 0,
        ]);
    }

    private function makeCustomer(Company $company, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'company_id' => $company->id, 'name' => 'Jane', 'code' => 'C' . uniqid(),
            'is_active' => true, 'email' => 'jane@example.com', 'phone' => '+255700000009',
        ], $overrides));
    }

    // ─── N1: XSS ─────────────────────────────────────────────────────

    public function test_tag_parser_escapes_scalar_values_for_html(): void
    {
        $out = TagParser::parse('Hi {contact_name}', [
            'contact' => ['name' => 'Jane <img src=x onerror=alert(1)>'],
        ], true);

        $this->assertStringNotContainsString('<img', $out);
        $this->assertStringContainsString('&lt;img', $out);
    }

    public function test_tag_parser_keeps_items_table_raw_but_escapes_cells(): void
    {
        $out = TagParser::parse('{items_table}', [
            'items' => [['name' => 'Widget<script>', 'qty' => 1, 'total' => 10]],
        ], true);

        $this->assertStringContainsString('<table', $out);
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringContainsString('Widget&lt;script&gt;', $out);
    }

    public function test_template_update_sanitizes_email_body_and_audits(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('notifications/api/templates/new_sale', [
            'email_body' => '<p>Hi</p><script>alert(1)</script><a href="javascript:evil()">x</a>',
        ])->assertOk();

        $tpl = NtfTemplate::forTrigger($company->id, 'new_sale');
        $this->assertStringNotContainsString('<script', $tpl->email_body);
        $this->assertStringNotContainsString('javascript:', $tpl->email_body);
        $this->assertStringContainsString('<p>Hi</p>', $tpl->email_body);

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'notifications',
            'action' => 'template_created',
            'subject_name' => 'new_sale',
        ]);
    }

    public function test_email_body_override_is_sanitized_on_send(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        $sale = $this->makeSale($company, $this->makeCustomer($company));

        $this->actingAs($admin)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
            'bodies' => ['email' => '<p>Pay now</p><img src=x onerror=alert(1)>'],
        ])->assertOk();

        $log = NtfLog::withoutGlobalScopes()->where('channel', 'email')->first();
        $this->assertStringNotContainsString('onerror', (string) $log->message_body);
    }

    // ─── N2: override gating ─────────────────────────────────────────

    public function test_send_rejects_recipient_override_without_permission(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, ['notifications.send']);
        NotificationsSeeder::seedForCompany($company->id);
        $sale = $this->makeSale($company, $this->makeCustomer($company));

        $this->actingAs($user)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
            'email' => 'attacker@evil.com',
        ])->assertForbidden();

        $this->assertSame(0, NtfLog::withoutGlobalScopes()->count());
    }

    public function test_send_allows_override_with_permission_and_audits(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, ['notifications.send', 'notifications.override']);
        NotificationsSeeder::seedForCompany($company->id);
        $sale = $this->makeSale($company, $this->makeCustomer($company));

        $this->actingAs($user)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
            'email' => 'alt@example.com',
        ])->assertOk();

        $log = NtfLog::withoutGlobalScopes()->where('channel', 'email')->first();
        $this->assertSame('alt@example.com', $log->recipient_address);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'notifications',
            'action' => 'manual_sent',
        ]);
    }

    public function test_send_without_overrides_passes_for_plain_sender(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, ['notifications.send']);
        NotificationsSeeder::seedForCompany($company->id);
        $sale = $this->makeSale($company, $this->makeCustomer($company));

        $this->actingAs($user)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['in_app'],
            'user_ids' => [$user->id],
        ])->assertForbidden(); // user_ids is an override

        // Plain send to the document's own contact is fine.
        $this->actingAs($user)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
        ])->assertOk();
    }

    // ─── N3: rate limits + trigger/doc map ───────────────────────────

    public function test_send_is_rate_limited(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        $sale = $this->makeSale($company, $this->makeCustomer($company));

        $payload = [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['in_app'],
        ];

        $last = null;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->actingAs($admin)->postJson('notifications/api/send', $payload);
        }

        $last->assertStatus(429);
    }

    public function test_trigger_document_mismatch_is_rejected(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $sale = $this->makeSale($company);

        $this->actingAs($admin)->postJson('notifications/api/send', [
            'trigger' => 'statement_ledger', // customer trigger, not sale
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
        ])->assertStatus(422);
    }

    // ─── N5/N6/N16: secrets, SSRF, encryption at rest ────────────────

    public function test_deep_nested_secrets_are_masked(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NtfSetting::forCompany($company->id)->update([
            'sms_config' => [
                'url' => 'https://gw.example.com/send',
                'headers' => ['Authorization' => 'Bearer sk-live-123', 'X-Other' => 'ok'],
            ],
        ]);

        $masked = NtfSetting::forCompany($company->id)->masked();

        $this->assertSame('••••••••', $masked['sms_config']['headers']['Authorization']);
        $this->assertSame('ok', $masked['sms_config']['headers']['X-Other']);
    }

    public function test_masked_secrets_echoed_back_are_preserved_recursively(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NtfSetting::forCompany($company->id)->update([
            'sms_config' => [
                'url' => 'https://gw.example.com/send',
                'headers' => ['Authorization' => 'Bearer sk-live-123'],
            ],
        ]);

        $masked = NtfSetting::forCompany($company->id)->masked();

        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'sms_config' => $masked['sms_config'],
        ])->assertOk();

        $stored = NtfSetting::forCompany($company->id);
        $this->assertSame('Bearer sk-live-123', $stored->sms_config['headers']['Authorization']);
    }

    public function test_gateway_configs_are_encrypted_at_rest(): void
    {
        $company = $this->makeCompany();
        $this->makeAdmin($company);

        NtfSetting::forCompany($company->id)->update([
            'sms_config' => ['url' => 'https://gw.example.com', 'api_key' => 'sk-live-xyz'],
        ]);

        $raw = DB::table('ntf_settings')->where('company_id', $company->id)->value('sms_config');

        $this->assertStringNotContainsString('sk-live-xyz', (string) $raw);
        // But the cast decrypts transparently.
        $this->assertSame('sk-live-xyz', NtfSetting::forCompany($company->id)->sms_config['api_key']);
    }

    public function test_public_http_gateway_url_is_rejected(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'sms_config' => ['url' => 'http://evil.example.com/hook'],
        ])->assertStatus(422);

        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'sms_config' => ['url' => 'https://169.254.169.254/latest/meta-data'],
        ])->assertStatus(422);
    }

    public function test_non_whitelisted_config_keys_are_dropped(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'sms_config' => ['url' => 'https://gw.example.com', 'callback_url' => 'https://evil.com'],
        ])->assertOk();

        $this->assertArrayNotHasKey('callback_url', NtfSetting::forCompany($company->id)->sms_config ?? []);
    }

    public function test_settings_update_writes_audit_row_with_masked_secrets(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'smtp_config' => ['host' => 'smtp.example.com', 'password' => 'real-secret'],
        ])->assertOk();

        $audit = AuditLog::withoutGlobalScopes()
            ->where('module', 'notifications')->where('action', 'settings_updated')->latest('id')->first();

        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('real-secret', json_encode($audit->new_values));
    }

    public function test_test_email_only_goes_to_own_address_without_override(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, ['notifications.manage']);
        $user->update(['email' => 'me@example.com']);

        $this->actingAs($user)->postJson('notifications/api/settings/test-email', [
            'email' => 'victim@example.com',
        ])->assertForbidden();
    }

    // ─── N12: resend bounds ──────────────────────────────────────────

    public function test_recently_sent_log_cannot_be_resent(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'email', 'template_for' => 'new_sale',
            'recipient_address' => 'a@b.com', 'message_body' => 'x', 'status' => 'sent',
        ]);

        $this->actingAs($admin)->postJson("notifications/api/logs/{$log->id}/resend")
            ->assertStatus(422);
    }

    public function test_failed_log_resends_and_counts_attempts(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'in_app', 'template_for' => 'new_sale',
            'recipient_address' => '1', 'message_body' => 'x', 'status' => 'failed',
        ]);

        $this->actingAs($admin)->postJson("notifications/api/logs/{$log->id}/resend")
            ->assertOk();

        $this->assertSame(1, (int) $log->fresh()->resend_count);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'notifications', 'action' => 'log_resent',
        ]);
    }

    public function test_resend_limit_is_enforced(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'channel' => 'in_app', 'template_for' => 'new_sale',
            'recipient_address' => '1', 'message_body' => 'x', 'status' => 'failed',
            'resend_count' => 3,
        ]);

        $this->actingAs($admin)->postJson("notifications/api/logs/{$log->id}/resend")
            ->assertStatus(422);
    }

    // ─── N7: security alerts ─────────────────────────────────────────

    private function seedSecurityAlert(Company $company, User $admin): void
    {
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update(['internal_recipient_ids' => [$admin->id]]);
    }

    public function test_high_risk_audit_event_dispatches_security_alert(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $admin->id,
            'module' => 'role',
            'action' => 'updated',
            'subject_name' => 'Manager',
            'description' => 'Role permissions changed',
        ]);

        $log = NtfLog::withoutGlobalScopes()
            ->where('template_for', 'security_alert')->where('channel', 'in_app')->first();

        $this->assertNotNull($log);
        $this->assertSame('sent', $log->status);
        $this->assertSame((string) $admin->id, $log->recipient_address);
        $this->assertStringContainsString('Role permissions changed', $log->message_body);

        // The bell row is flagged non-deletable.
        $bell = DB::table('notifications')->where('notifiable_id', $admin->id)->latest('created_at')->first();
        $this->assertNotNull($bell);
        $this->assertTrue((bool) data_get(json_decode($bell->data, true), 'security'));
    }

    public function test_security_alert_cannot_be_deleted_by_recipient(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $admin->id,
            'module' => 'role',
            'action' => 'deleted',
            'subject_name' => 'Manager',
        ]);

        $bell = DB::table('notifications')->where('notifiable_id', $admin->id)->latest('created_at')->first();

        $this->actingAs($admin)->deleteJson("api/notifications/{$bell->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('notifications', ['id' => $bell->id]);
    }

    public function test_single_failed_login_does_not_alert_but_burst_does(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        for ($i = 0; $i < 4; $i++) {
            AuditLog::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'user_id' => $admin->id,
                'module' => 'auth', 'action' => 'login_failed', 'subject_id' => 999,
            ]);
        }

        $this->assertSame(0, NtfLog::withoutGlobalScopes()->where('template_for', 'security_alert')->count());

        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'user_id' => $admin->id,
            'module' => 'auth', 'action' => 'login_failed', 'subject_id' => 999,
        ]);

        $this->assertSame(1, NtfLog::withoutGlobalScopes()->where('template_for', 'security_alert')->count());
    }

    public function test_benign_audit_event_does_not_alert(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'user_id' => $admin->id,
            'module' => 'sale', 'action' => 'created', 'subject_name' => 'INV-1',
        ]);

        $this->assertSame(0, NtfLog::withoutGlobalScopes()->where('template_for', 'security_alert')->count());
    }

    // ─── N10: branch-scoped logs ─────────────────────────────────────

    public function test_restricted_user_only_sees_own_branch_logs(): void
    {
        $company = $this->makeCompany();
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);
        $user = $this->makeRestrictedUser($company, ['notifications.logs'], $branchA);

        NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branchA->id, 'channel' => 'email',
            'template_for' => 'new_sale', 'recipient_address' => 'a@x.com',
            'message_body' => 'x', 'status' => 'sent',
        ]);
        NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branchB->id, 'channel' => 'email',
            'template_for' => 'new_sale', 'recipient_address' => 'b@x.com',
            'message_body' => 'x', 'status' => 'sent',
        ]);

        $response = $this->actingAs($user)->getJson('notifications/api/logs');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('a@x.com', $response->json('data.0.recipient_address'));
    }

    public function test_restricted_user_cannot_resend_foreign_branch_log(): void
    {
        $company = $this->makeCompany();
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);
        $user = $this->makeRestrictedUser($company, ['notifications.manage'], $branchA);

        $log = NtfLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branchB->id, 'channel' => 'email',
            'template_for' => 'new_sale', 'recipient_address' => 'b@x.com',
            'message_body' => 'x', 'status' => 'failed',
        ]);

        // The global branch scope hides the foreign-branch row at route
        // binding — the controller's explicit check is defense-in-depth.
        $this->actingAs($user)->postJson("notifications/api/logs/{$log->id}/resend")
            ->assertNotFound();
    }

    // ─── N11: opt-out ────────────────────────────────────────────────

    public function test_opted_out_customer_receives_no_external_channel(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        $customer = $this->makeCustomer($company, ['notification_opt_out' => true]);
        $sale = $this->makeSale($company, $customer);

        $response = $this->actingAs($admin)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
        ]);

        $response->assertStatus(422); // nothing to send — recipient suppressed
        $this->assertSame(0, NtfLog::withoutGlobalScopes()->count());
    }

    // ─── N9: low-stock dedupe ────────────────────────────────────────

    public function test_low_stock_hourly_dedupes_same_product_set_same_day(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update([
            'low_stock_schedule' => 'hourly',
            'internal_recipient_ids' => [$admin->id],
        ]);

        DB::table('products')->insert([
            'company_id' => $company->id, 'name' => 'Low Item', 'sku' => 'LOW-1',
            'track_stock' => true, 'is_active' => true,
            'reorder_level' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('notifications:low-stock')->assertSuccessful();
        $this->artisan('notifications:low-stock')->assertSuccessful();

        $this->assertSame(1, NtfLog::withoutGlobalScopes()->where('template_for', 'low_stock_alert')->count());
    }

    // ─── N10: expiry alert dispatch + dedupe ───────────────────────────

    public function test_expiry_alert_dispatches_and_dedupes_same_day(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update([
            'expiry_alert_schedule' => 'hourly',
            'internal_recipient_ids' => [$admin->id],
        ]);

        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'name' => 'Exp Item', 'sku' => 'EXP-1',
            'track_stock' => true, 'is_active' => true,
            'expiry_tracking' => true, 'lot_batch_tracking' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_batches')->insert([
            'company_id' => $company->id, 'branch_id' => null,
            'product_id' => $productId, 'batch_number' => 'B-EXP-1',
            'expiry_date' => now()->addDays(10)->toDateString(),
            'initial_quantity' => 10, 'current_quantity' => 10,
            'unit_cost' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('notifications:expiry-alerts')->assertSuccessful();
        $this->artisan('notifications:expiry-alerts')->assertSuccessful();

        // Same unchanged set alerts once — the dedupe hash suppresses the
        // second run within the day.
        $this->assertSame(1, NtfLog::withoutGlobalScopes()->where('template_for', 'expiry_alert')->count());

        // A newly-expiring batch changes the set — the next run re-alerts.
        DB::table('product_batches')->insert([
            'company_id' => $company->id, 'branch_id' => null,
            'product_id' => $productId, 'batch_number' => 'B-EXP-2',
            'expiry_date' => now()->addDays(5)->toDateString(),
            'initial_quantity' => 3, 'current_quantity' => 3,
            'unit_cost' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->artisan('notifications:expiry-alerts')->assertSuccessful();
        $this->assertSame(2, NtfLog::withoutGlobalScopes()->where('template_for', 'expiry_alert')->count());
    }

    public function test_expiry_alert_off_sends_nothing(): void
    {
        $company = $this->makeCompany();
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update(['expiry_alert_schedule' => 'off']);

        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'name' => 'Exp Item 2', 'sku' => 'EXP-2',
            'track_stock' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_batches')->insert([
            'company_id' => $company->id, 'branch_id' => null,
            'product_id' => $productId, 'batch_number' => 'B-EXP-9',
            'expiry_date' => now()->subDay()->toDateString(),
            'initial_quantity' => 5, 'current_quantity' => 5,
            'unit_cost' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('notifications:expiry-alerts')->assertSuccessful();
        $this->assertSame(0, NtfLog::withoutGlobalScopes()->where('template_for', 'expiry_alert')->count());
    }

    // ─── N1: server-side package gating ──────────────────────────────

    public function test_package_excluded_tenant_cannot_call_notifications_api(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeRestrictedUser($company, ['notifications.center']);

        // N1 — the Superadmin bridge filters the nav/enabled list, but
        // granted notifications.* codes still resolved server-side. The
        // middleware now consults the same binding (filterEnabled contract).
        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return array_values(array_diff($names, ['Notifications']));
            }
        });

        $this->actingAs($viewer)->getJson('notifications/api/templates')
            ->assertForbidden()
            ->assertJsonPath('message', 'The Notifications module is not enabled for this company.');

        // Tenant-level exclusion applies to admins too — the gate runs
        // before the isAdmin() permission bypass.
        $admin = $this->makeAdmin($company);
        $this->actingAs($admin)->getJson('notifications/api/templates')->assertForbidden();
    }

    public function test_package_included_tenant_keeps_access(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeRestrictedUser($company, ['notifications.center']);

        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return $names; // Notifications included in the package
            }
        });

        $this->actingAs($viewer)->getJson('notifications/api/templates')->assertOk();
    }

    // ─── N4: delivery-failure escalation dedupe ──────────────────────

    private function deliveryFailureAudit(Company $company, User $admin): void
    {
        // Mirrors DispatchService::auditDeliveryFailure's row.
        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $admin->id,
            'module' => 'notifications',
            'action' => 'security_delivery_failed',
            'subject_type' => 'NtfLog',
            'subject_id' => 1,
            'subject_name' => 'security_alert',
            'description' => 'Security notification #1 (security_alert) failed to deliver via sms',
            'new_values' => ['channel' => 'sms', 'recipient' => '+255700000000'],
        ]);
    }

    public function test_delivery_failure_realert_dedupes_within_cooldown(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        // First failure in the window escalates (re-signals the broken
        // channel); a second failure of the same trigger is still audited
        // but not re-dispatched — no self-sustaining loop.
        $this->deliveryFailureAudit($company, $admin);
        $this->deliveryFailureAudit($company, $admin);

        $alerts = NtfLog::withoutGlobalScopes()
            ->where('template_for', 'security_alert')->where('channel', 'in_app')->count();
        $this->assertSame(1, $alerts);

        // Both failures are still on the audit record.
        $this->assertSame(2, AuditLog::withoutGlobalScopes()
            ->where('action', 'security_delivery_failed')->count());

        // After the cooldown the next failure escalates once more.
        $this->travel(61)->minutes();
        $this->deliveryFailureAudit($company, $admin);

        $this->assertSame(2, NtfLog::withoutGlobalScopes()
            ->where('template_for', 'security_alert')->where('channel', 'in_app')->count());
    }

    public function test_delivery_failure_of_a_different_trigger_still_alerts(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $this->seedSecurityAlert($company, $admin);

        $this->deliveryFailureAudit($company, $admin);

        // A different security trigger's failure is a separate incident —
        // dedupe keys on company + trigger, not company alone.
        AuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'user_id' => $admin->id,
            'module' => 'notifications',
            'action' => 'security_delivery_failed',
            'subject_type' => 'NtfLog',
            'subject_id' => 2,
            'subject_name' => 'completed_sale_edited',
            'description' => 'Security notification #2 (completed_sale_edited) failed via sms',
        ]);

        $this->assertSame(2, NtfLog::withoutGlobalScopes()
            ->where('template_for', 'security_alert')->where('channel', 'in_app')->count());
    }
}
