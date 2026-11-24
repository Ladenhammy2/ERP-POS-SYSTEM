<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Crm\Database\Seeders\CrmSeeder;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmContactLogin;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmFollowupCategory;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmSetting;
use Modules\Crm\Models\CrmSource;
use Tests\TestCase;

/**
 * Settings + portal tier — picklist CRUD (sources, stages, categories),
 * company settings, and contact portal logins. Two permission grants,
 * every write previews first (records nothing) and needs a one-time
 * confirm_token; secrets never surface — generated passwords appear
 * exactly once post-confirm. Responses stay plain English.
 */
class AssistantCrmSettingsToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const SETTINGS_TOOLS = [
        'crm_settings', 'update_crm_settings',
        'create_crm_source', 'update_crm_source', 'delete_crm_source',
        'create_crm_stage', 'update_crm_stage', 'delete_crm_stage',
        'create_crm_category', 'update_crm_category', 'delete_crm_category',
    ];
    private const PORTAL_TOOLS = [
        'crm_contact_logins', 'create_crm_contact_login',
        'update_crm_contact_login', 'delete_crm_contact_login',
    ];

    private const BANNED = [
        'source_id', 'life_stage_id', 'contact_id', 'contact_login_id',
        'company_id', 'created_by', 'assigned_to', 'default_lead_source_id',
        'default_life_stage_id', 'auto_assign_leads', 'assignment_mode',
        'contact_retention_days', 'email_gateway_config', 'sms_gateway_config',
        'crm_sources', 'crm_life_stages', 'crm_followup_categories',
        'crm_settings', 'crm_contact_logins', 'crm_leads_and_customers',
        'round_robin', 'least_loaded', 'password_changed_at', 'last_login_at',
        'failed_attempts', 'locked_until', 'generate_password', 'is_active',
        'api_key', 'api_secret', 'password_hash',
    ];

    private function context(): array
    {
        $this->company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $this->company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        CrmSeeder::seedPermissions();
        CrmSeeder::seedForCompany($this->company->id);
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active', 'name' => 'Alice Admin']);
        $this->actor->companies()->attach($this->company);
        $this->actingAs($this->actor);
        return [$this->actor, $this->company];
    }

    private function scopedUser(array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $this->company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($this->company);
        return $user;
    }

    private function execAs(string $tool, array $args, User $user): array
    {
        $this->actingAs($user);
        return ToolCatalog::execute($tool, $args, $user);
    }

    private function confirmed(string $tool, array $args, User $user): array
    {
        $preview = $this->execAs($tool, $args, $user);
        $this->assertArrayHasKey('confirm_token', $preview, "expected a preview from {$tool}: " . ($preview['summary'] ?? 'no summary'));
        return $this->execAs($tool, $args + ['confirm_token' => $preview['confirm_token']], $user);
    }

    private function contact(array $over = []): CrmContact
    {
        static $n = 0;
        $n++;
        return CrmContact::create(array_merge([
            'company_id' => $this->company->id,
            'type' => 'lead',
            'contact_status' => 'active',
            'first_name' => 'Portal',
            'last_name' => "User{$n}",
            'email' => "portal{$n}@example.com",
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ], $over));
    }

    private function assertEnglish(array $result): void
    {
        $flat = strtolower(json_encode($result));
        foreach (self::BANNED as $token) {
            $this->assertStringNotContainsString($token, $flat, "banned token '{$token}' leaked in: " . substr($flat, 0, 300));
        }
    }

    public function test_registered_and_permission_matrix(): void
    {
        [$actor] = $this->context();
        $defs = collect(ToolCatalog::forUser($actor));

        $admin = User::where('id', $actor->id)->first();
        $settingsUser = $this->scopedUser(['crm.view', 'crm.view_all', 'crm.settings.manage']);
        $portalUser = $this->scopedUser(['crm.view', 'crm.view_all', 'crm.portal.manage']);
        $viewOnly = $this->scopedUser(['crm.view', 'crm.view_all']);
        $none = $this->scopedUser([]);

        $adminDefs = collect(ToolCatalog::forUser($admin))->pluck('name');
        $settingsDefs = collect(ToolCatalog::forUser($settingsUser))->pluck('name');
        $portalDefs = collect(ToolCatalog::forUser($portalUser))->pluck('name');
        $viewDefs = collect(ToolCatalog::forUser($viewOnly))->pluck('name');
        $noneDefs = collect(ToolCatalog::forUser($none))->pluck('name');

        foreach (self::SETTINGS_TOOLS as $t) {
            $this->assertContains($t, $adminDefs);
            $this->assertContains($t, $settingsDefs, "{$t} missing for settings grant");
            $this->assertNotContains($t, $portalDefs, "{$t} leaked to portal-only grant");
            $this->assertNotContains($t, $viewDefs);
            $this->assertNotContains($t, $noneDefs);
        }
        foreach (self::PORTAL_TOOLS as $t) {
            $this->assertContains($t, $adminDefs);
            $this->assertContains($t, $portalDefs, "{$t} missing for portal grant");
            $this->assertNotContains($t, $settingsDefs, "{$t} leaked to settings-only grant");
            $this->assertNotContains($t, $viewDefs);
            $this->assertNotContains($t, $noneDefs);
        }

        // fail-closed execute path too
        $res = $this->execAs('create_crm_source', ['name' => 'X'], $viewOnly);
        $this->assertStringContainsStringIgnoringCase('permission', $res['summary'] ?? json_encode($res));
    }

    public function test_settings_read_is_english(): void
    {
        [$actor] = $this->context();
        $res = $this->execAs('crm_settings', [], $actor);
        $this->assertStringContainsString('default source', $res['summary']);
        $this->assertStringContainsString('round robin', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_source_crud_and_usage_guard(): void
    {
        [$actor] = $this->context();
        // preview records nothing
        $preview = $this->execAs('create_crm_source', ['name' => 'WordOfMouthSrc', 'description' => 'Word of mouth'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertEquals(0, CrmSource::where('name', 'WordOfMouthSrc')->count());
        $this->assertStringContainsString('WordOfMouthSrc', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_source', ['name' => 'WordOfMouthSrc', 'description' => 'Word of mouth', 'confirm_token' => $preview['confirm_token']], $actor);
        $this->assertStringContainsString('Added', $res['summary']);
        $this->assertEquals(1, CrmSource::where('name', 'WordOfMouthSrc')->count());
        $this->assertEnglish($res);

        // update (merge — description kept when only name given)
        $res = $this->confirmed('update_crm_source', ['source' => 'WordOfMouthSrc', 'name' => 'Referred'], $actor);
        $this->assertStringContainsString('Updated', $res['summary']);
        $this->assertEquals('Referred', CrmSource::where('name', 'Referred')->first()->name);

        // in-use refuses before a token
        $this->contact(['source_id' => CrmSource::where('name', 'Referred')->value('id')]);
        $res = $this->execAs('delete_crm_source', ['source' => 'Referred'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('refuses', $res['summary']);
        $this->assertEquals(1, CrmSource::where('name', 'Referred')->count());
        $this->assertEnglish($res);
    }

    public function test_stage_crud_default_and_guards(): void
    {
        [$actor] = $this->context();
        $res = $this->confirmed('create_crm_stage', ['name' => 'Deal Review', 'order' => 9, 'default' => true], $actor);
        $this->assertStringContainsString('Added', $res['summary']);
        $stage = CrmLifeStage::where('name', 'Deal Review')->first();
        $this->assertTrue((bool) $stage->is_default);
        // it cleared the seeded default
        $this->assertEquals(1, CrmLifeStage::where('is_default', true)->count());
        $this->assertEnglish($res);

        // default refuses delete before token
        $res = $this->execAs('delete_crm_stage', ['stage' => 'Deal Review'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('default', $res['summary']);

        // move default away then delete works
        $this->confirmed('update_crm_stage', ['stage' => 'Deal Review', 'default' => false, 'order' => 5], $actor);
        $stage->refresh();
        $this->assertFalse((bool) $stage->is_default);
        $res = $this->confirmed('delete_crm_stage', ['stage' => 'Deal Review'], $actor);
        $this->assertStringContainsString('Deleted', $res['summary']);
        $this->assertNull(CrmLifeStage::where('name', 'Deal Review')->first());
        $this->assertEnglish($res);
    }

    public function test_stage_in_use_refuses(): void
    {
        [$actor] = $this->context();
        $stage = CrmLifeStage::where('name', 'Qualified')->first();
        $this->contact(['life_stage_id' => $stage->id]);
        $res = $this->execAs('delete_crm_stage', ['stage' => $stage->name], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('contact', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_category_crud_color_validation_and_guard(): void
    {
        [$actor] = $this->context();
        // bad color refused in English, no token
        $res = $this->execAs('create_crm_category', ['name' => 'Site visit', 'color' => 'blue'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('hex color', $res['summary']);
        $this->assertEnglish($res);

        $res = $this->confirmed('create_crm_category', ['name' => 'Site visit', 'color' => '#22AA55'], $actor);
        $this->assertStringContainsString('Added', $res['summary']);
        $cat = CrmFollowupCategory::where('name', 'Site visit')->first();
        $this->assertEquals('#22AA55', $cat->color_code);

        $res = $this->confirmed('update_crm_category', ['category' => 'Site visit', 'color' => '#112233'], $actor);
        $this->assertEquals('#112233', $cat->fresh()->color_code);

        // in-use refuses
        $this->contact();
        CrmFollowup::create([
            'company_id' => $this->company->id,
            'contact_id' => CrmContact::first()->id,
            'category_id' => $cat->id,
            'title' => 'Check in',
            'type' => 'call',
            'status' => 'scheduled',
            'start_datetime' => now()->addDay(),
            'assigned_to' => $this->actor->id,
            'created_by' => $this->actor->id,
        ]);
        $res = $this->execAs('delete_crm_category', ['category' => 'Site visit'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('follow-up', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_update_crm_settings_previews_then_saves(): void
    {
        [$actor] = $this->context();
        $src = CrmSource::where('name', 'Walk-in')->first();
        $preview = $this->execAs('update_crm_settings', [
            'default source' => 'Walk-in', 'auto assign' => true,
            'assignment mode' => 'least loaded', 'retention days' => '90',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('default source', $preview['summary']);
        $this->assertStringContainsString('least loaded', $preview['summary']);
        $this->assertNull(CrmSetting::forCompany($this->company->id)->contact_retention_days);
        $this->assertEnglish($preview);

        $res = $this->execAs('update_crm_settings', [
            'default source' => 'Walk-in', 'auto assign' => true,
            'assignment mode' => 'least loaded', 'retention days' => '90',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('saved', $res['summary']);
        $settings = CrmSetting::forCompany($this->company->id);
        $this->assertEquals($src->id, $settings->default_lead_source_id);
        $this->assertTrue((bool) $settings->auto_assign_leads);
        $this->assertEquals(90, $settings->contact_retention_days);
        $this->assertEnglish($res);
    }

    public function test_update_crm_settings_validation_english(): void
    {
        [$actor] = $this->context();
        $res = $this->execAs('update_crm_settings', ['assignment mode' => 'random'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('Unknown assignment mode', $res['summary']);

        $res = $this->execAs('update_crm_settings', ['retention days' => '5'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('30 days or more', $res['summary']);

        $res = $this->execAs('update_crm_settings', [], $actor);
        $this->assertStringContainsString('Nothing to change', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_portal_login_list_and_create_generated_password_once(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['first_name' => 'Portal Person']);

        $res = $this->execAs('crm_contact_logins', [], $actor);
        $this->assertStringContainsString('No portal logins', $res['summary']);
        $this->assertEnglish($res);

        // empty password → generated, preview warns it's shown once, never leaks a password
        $preview = $this->execAs('create_crm_contact_login', ['contact' => 'Portal Person', 'username' => 'portal.person'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('shown exactly once', $preview['summary']);
        $this->assertEquals(0, CrmContactLogin::count());
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_contact_login', ['contact' => 'Portal Person', 'username' => 'portal.person', 'confirm_token' => $preview['confirm_token']], $actor);
        $this->assertStringContainsString('SHOWN ONLY THIS ONCE', $res['summary']);
        $this->assertMatchesRegularExpression('/generated password: \S+/', $res['summary']);
        $login = CrmContactLogin::first();
        $this->assertEquals('portal.person', $login->username);
        $this->assertTrue((bool) $login->is_active);
        $this->assertNotEmpty($login->password_changed_at);
        $this->assertEnglish($res);
    }

    public function test_portal_login_update_reset_and_disable(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['first_name' => 'Reset Person']);
        $login = CrmContactLogin::create([
            'contact_id' => $contact->id, 'username' => 'reset.person',
            'password' => 'Initial-pass-123', 'is_active' => true,
        ]);

        // reset → generated password shown once; preview never echoes a password
        $preview = $this->execAs('update_crm_contact_login', ['login' => 'reset.person', 'reset password' => true], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('shown once', $preview['summary']);
        $this->assertEnglish($preview);

        $res = $this->execAs('update_crm_contact_login', ['login' => 'reset.person', 'reset password' => true, 'confirm_token' => $preview['confirm_token']], $actor);
        $this->assertMatchesRegularExpression('/generated password: \S+/', $res['summary']);
        $this->assertNotEquals($login->password, $login->fresh()->password); // hash rotated
        $this->assertEnglish($res);

        // disable
        $res = $this->confirmed('update_crm_contact_login', ['login' => 'reset.person', 'active' => false], $actor);
        $this->assertFalse((bool) $login->fresh()->is_active);
        $this->assertEnglish($res);
    }

    public function test_portal_login_provided_password_masked_in_replay(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['first_name' => 'Secret Person']);
        $preview = $this->execAs('create_crm_contact_login', [
            'contact' => 'Secret Person', 'username' => 'secret.person', 'password' => 'My-strong-pass-42',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        // the displayed replay must mask the password, not echo it
        $this->assertStringNotContainsString('My-strong-pass-42', json_encode($preview['replay'] ?? []));
        $this->assertEnglish($preview);

        $res = $this->execAs('create_crm_contact_login', [
            'contact' => 'Secret Person', 'username' => 'secret.person', 'password' => 'My-strong-pass-42',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('created', $res['summary']);
        $this->assertStringNotContainsString('My-strong-pass-42', $res['summary']);
        $this->assertEnglish($res);
    }

    public function test_portal_login_duplicate_and_delete(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['first_name' => 'Dup Person']);
        CrmContactLogin::create(['contact_id' => $contact->id, 'username' => 'dup.person', 'password' => 'Pass-123456', 'is_active' => true]);

        // second login for same contact refuses before token
        $res = $this->execAs('create_crm_contact_login', ['contact' => 'Dup Person', 'username' => 'dup2.person'], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('already has a portal login', $res['summary']);
        $this->assertEnglish($res);

        // delete revokes
        $res = $this->confirmed('delete_crm_contact_login', ['login' => 'dup.person'], $actor);
        $this->assertStringContainsString('removed', $res['summary']);
        $this->assertEquals(0, CrmContactLogin::count());
        $this->assertEnglish($res);
    }

    public function test_portal_login_resolve_by_contact_name(): void
    {
        [$actor] = $this->context();
        $contact = $this->contact(['first_name' => 'Findable', 'last_name' => 'Contact']);
        CrmContactLogin::create(['contact_id' => $contact->id, 'username' => 'findable.person', 'password' => 'Pass-123456', 'is_active' => true]);
        $res = $this->confirmed('delete_crm_contact_login', ['login' => 'Findable Contact'], $actor);
        $this->assertStringContainsString('removed', $res['summary']);
    }

    public function test_confirm_token_one_time_and_target_bound(): void
    {
        [$actor] = $this->context();
        $preview = $this->execAs('create_crm_source', ['name' => 'Once'], $actor);
        $token = $preview['confirm_token'];
        $res = $this->execAs('create_crm_source', ['name' => 'Once', 'confirm_token' => $token], $actor);
        $this->assertStringContainsString('Added', $res['summary']);
        // reusing the consumed token re-previews instead of double-writing
        $res = $this->execAs('create_crm_source', ['name' => 'Once', 'confirm_token' => $token], $actor);
        $this->assertArrayHasKey('confirm_token', $res);
        $this->assertNotEquals($token, $res['confirm_token']);
        $this->assertEquals(1, CrmSource::where('name', 'Once')->count());

        // a token minted for a source doesn't cross-apply to a stage
        $preview2 = $this->execAs('create_crm_source', ['name' => 'Bound'], $actor);
        $res = $this->execAs('create_crm_stage', ['name' => 'Bound', 'confirm_token' => $preview2['confirm_token']], $actor);
        $this->assertArrayHasKey('confirm_token', $res); // re-previewed, not executed
        $this->assertEquals(0, CrmLifeStage::where('name', 'Bound')->count());
    }

    public function test_english_sweep_on_all_new_tools(): void
    {
        [$actor] = $this->context();
        $cat = CrmFollowupCategory::create(['company_id' => $this->company->id, 'name' => 'Sweep Cat', 'color_code' => '#AABBCC']);
        $contact = $this->contact(['first_name' => 'Sweep Person']);
        CrmContactLogin::create(['contact_id' => $contact->id, 'username' => 'sweep.person', 'password' => 'Pass-123456', 'is_active' => true]);

        foreach ([
            ['crm_settings', []],
            ['crm_contact_logins', []],
            ['create_crm_source', ['name' => 'Sweep Src']],
            ['update_crm_stage', ['stage' => CrmLifeStage::first()->name, 'name' => 'Renamed stage']],
            ['update_crm_category', ['category' => 'Sweep Cat', 'color' => '#010101']],
            ['update_crm_settings', ['auto assign' => true]],
            ['create_crm_contact_login', ['contact' => 'Sweep Person', 'username' => 'new.sweep']],
            ['update_crm_contact_login', ['login' => 'sweep.person', 'active' => false]],
            ['delete_crm_contact_login', ['login' => 'sweep.person']],
        ] as [$tool, $args]) {
            $res = $this->execAs($tool, $args, $actor);
            $this->assertEnglish($res);
        }
    }
}
