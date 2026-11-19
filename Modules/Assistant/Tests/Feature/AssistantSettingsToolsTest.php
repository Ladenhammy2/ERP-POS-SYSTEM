<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSettingsToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create([
            'name' => 'Settings Co', 'is_active' => true, 'default_currency_code' => 'USD',
            'timezone' => 'Africa/Nairobi', 'date_format' => 'd/m/Y', 'default_pagination' => 10,
            'pos_idle_lock_minutes' => 5, 'receipt_settings' => ['mode' => 'a4', 'copies' => 1],
            'sms_gateway_config' => ['endpoint' => 'https://sms.example.com', 'api_key' => 'SECRET-KEY', 'sender_id' => 'SHOP'],
            'email_gateway_config' => ['from_address' => 'shop@example.com', 'from_name' => 'Shop', 'reply_to' => null],
        ]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_settings_are_grouped_by_tab_and_never_leak_secrets(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('get_company_settings', [], $actor);

        $this->assertTrue($res['data']['writable_by_you']);
        $this->assertSame('Africa/Nairobi', $res['data']['tabs']['company']['preferences']['timezone']);
        $this->assertSame('https://sms.example.com', $res['data']['tabs']['gateways']['sms_gateway_config']['endpoint']);
        $this->assertTrue($res['data']['tabs']['gateways']['sms_api_key_set']);
        $this->assertStringNotContainsString('SECRET-KEY', json_encode($res)); // write-only secret never echoed
        $this->assertSame('Shop', $res['data']['tabs']['gateways']['email_gateway_config']['from_name']);

        $generalOnly = ToolCatalog::execute('get_company_settings', ['tab' => 'gateways'], $actor);
        $this->assertArrayHasKey('gateways', $generalOnly['data']['tabs']);
        $this->assertArrayNotHasKey('company', $generalOnly['data']['tabs']);
    }

    public function test_read_and_write_are_permission_and_scope_gated(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'West', 'is_active' => true]);
        $limited = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $limited->branches()->attach($branch->id); // branch-only membership → company-level access fails
        $this->actingAs($limited);

        $read = ToolCatalog::execute('get_company_settings', [], $limited);
        $this->assertFalse($read['data']['writable_by_you']);

        $write = ToolCatalog::execute('update_company_settings', ['changes' => ['phone' => '+100']], $limited);
        $this->assertStringContainsString('branch-restricted', $write['error']);

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_company_settings', [], $plain));
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_company_settings', ['changes' => ['phone' => '1']], $plain));
    }

    public function test_update_is_confirmation_gated_and_audited(): void
    {
        [$actor, $company] = $this->context();

        $preview = ToolCatalog::execute('update_company_settings', ['changes' => [
            'phone' => '+254 700 000', 'pos_idle_lock_minutes' => 15,
            'receipt_settings' => ['copies' => 2, 'footer_text' => 'Karibu'],
        ]], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertSame(['from' => null, 'to' => '+254 700 000'], $preview['data']['changes']['phone']);
        $this->assertSame(['from' => 5, 'to' => 15], $preview['data']['changes']['pos_idle_lock_minutes']);
        $this->assertSame('Karibu', $preview['data']['changes']['receipt_settings.footer_text']['to']);
        $this->assertSame(5, $company->fresh()->pos_idle_lock_minutes); // preview changed nothing

        $done = ToolCatalog::execute('update_company_settings', ['changes' => [
            'phone' => '+254 700 000', 'pos_idle_lock_minutes' => 15,
            'receipt_settings' => ['copies' => 2, 'footer_text' => 'Karibu'],
        ], 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);

        $fresh = $company->fresh();
        $this->assertSame('+254 700 000', $fresh->phone);
        $this->assertSame(15, $fresh->pos_idle_lock_minutes);
        $this->assertSame(2, $fresh->receipt_settings['copies']);
        $this->assertDatabaseHas('audit_logs', ['module' => 'settings', 'subject_id' => $company->id, 'action' => 'updated']);
    }

    public function test_update_refusals(): void
    {
        [$actor] = $this->context();

        // unknown / file / non-settings keys
        $this->assertStringContainsString('logo', ToolCatalog::execute('update_company_settings', ['changes' => ['logo' => 'x.png']], $actor)['error']);
        $this->assertStringContainsString('not_a_setting', ToolCatalog::execute('update_company_settings', ['changes' => ['not_a_setting' => 1]], $actor)['error'] ?? 'no-error');
        // gateway secrets never through chat
        $secret = ToolCatalog::execute('update_company_settings', ['changes' => ['sms_gateway_config' => ['api_key' => 'new-secret']]], $actor);
        $this->assertStringContainsString('never travel through chat', $secret['error']);
        // is_active is platform-owner only
        $this->assertStringContainsString('platform-owner', ToolCatalog::execute('update_company_settings', ['changes' => ['is_active' => true]], $actor)['error']);
        // invalid currency code rejected by the real rules
        $bad = ToolCatalog::execute('update_company_settings', ['changes' => ['default_currency_code' => 'ZZZ']], $actor);
        $this->assertStringContainsString('invalid', mb_strtolower($bad['error']));
        // no-op refused
        $this->assertStringContainsString('No actual changes', ToolCatalog::execute('update_company_settings', ['changes' => ['default_pagination' => 10]], $actor)['error']);
    }

    public function test_superadmin_cannot_suspend_their_session_company(): void
    {
        $this->context();
        $super = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $this->actingAs($super);

        $res = ToolCatalog::execute('update_company_settings', ['changes' => ['is_active' => false]], $super);
        $this->assertStringContainsString('active company', $res['error']);
    }

    public function test_pending_settings_confirmation_surfaces_for_next_turn(): void
    {
        [$actor] = $this->context();
        $preview = ToolCatalog::execute('update_company_settings', ['changes' => ['phone' => '123']], $actor);
        $pending = ToolCatalog::pendingSettingsConfirmation($actor);
        $this->assertSame('update_company_settings', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
    }

    public function test_field_dictionary_and_guide(): void
    {
        [$actor] = $this->context();

        $dict = ToolCatalog::execute('settings_field_dictionary', [], $actor);
        $this->assertArrayHasKey('company', $dict['data']['tabs']);
        $this->assertArrayHasKey('gateways', $dict['data']['tabs']);
        $this->assertStringContainsString('money code', $dict['data']['tabs']['company']['default_currency_code']['importance']);

        $field = ToolCatalog::execute('settings_field_dictionary', ['field' => 'pos_max_discount_percent'], $actor);
        $this->assertSame('general', $field['data']['tab']);
        $this->assertStringContainsString('discount_override', $field['data']['importance']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('settings_field_dictionary', ['field' => 'nonexistent_xyz'], $actor));

        $guide = ToolCatalog::execute('get_settings_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('Settings', $guide['action']['label']);
        $this->assertStringContainsString('lifecycle', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayNotHasKey('action', ToolCatalog::execute('get_settings_guide', [], $plain));
    }
}
