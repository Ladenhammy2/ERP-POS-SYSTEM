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

class AssistantCompanyToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function superadmin(): User
    {
        $super = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $this->actingAs($super);
        return $super;
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_list_is_membership_scoped_and_decorated(): void
    {
        [$actor, $company] = $this->context();
        $other = Company::create(['name' => 'Second Co', 'is_active' => true]);
        $actor->companies()->attach($other);
        Company::create(['name' => 'Foreign Co', 'is_active' => true]);

        $res = ToolCatalog::execute('companies_list', [], $actor);
        $names = collect($res['table']['rows'])->pluck('name')->all();
        $this->assertContains('Home Co', $names);
        $this->assertContains('Second Co', $names);
        $this->assertNotContains('Foreign Co', $names);
        $home = collect($res['table']['rows'])->firstWhere('name', 'Home Co');
        $this->assertTrue($home['is_current']);
        $this->assertArrayHasKey('users', $home['references']);
        $this->assertSame($company->id, $res['data']['current_company_id']);

        $super = $this->superadmin();
        $all = ToolCatalog::execute('companies_list', [], $super);
        $this->assertContains('Foreign Co', collect($all['table']['rows'])->pluck('name')->all());

        $search = ToolCatalog::execute('companies_list', ['search' => 'second'], $actor);
        $this->assertSame(['Second Co'], collect($search['table']['rows'])->pluck('name')->all());
    }

    public function test_get_company_detail_and_flags(): void
    {
        [$actor, $company] = $this->context();
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);

        $res = ToolCatalog::execute('get_company', ['target_company_id' => $company->id], $actor);
        $this->assertTrue($res['data']['is_current']);
        $this->assertTrue($res['data']['editable_by_you']);
        $this->assertFalse($res['data']['switchable_to']); // already current
        $this->assertStringNotContainsString('api_key', json_encode($res['data']));

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_company', ['target_company_id' => $foreign->id], $actor));
        $byName = ToolCatalog::execute('get_company', ['name' => 'Home Co'], $actor);
        $this->assertSame($company->id, $byName['data']['id']);
    }

    public function test_switch_company_rules(): void
    {
        [$actor, $company] = $this->context();
        $other = Company::create(['name' => 'Second Co', 'is_active' => true]);
        $actor->companies()->attach($other);
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        Session::put('current_branch_id', $branch->id);

        // non-admin can never switch (member carries companies.view so the
        // handler — not the permission gate — produces the refusal, same as
        // the open api/company/switch endpoint's controller check)
        $memberRole = Role::create(['name' => 'Viewer', 'code' => 'viewer', 'status' => 'active', 'company_id' => $company->id]);
        $viewPerm = \App\Models\Permission::firstOrCreate(['code' => 'companies.view'], ['name' => 'Companies view', 'status' => 'active']);
        $memberRole->permissions()->attach($viewPerm->id);
        $member = User::factory()->create(['role' => 'viewer', 'status' => 'active']);
        $member->companies()->attach([$company->id, $other->id]);
        $this->assertStringContainsString('admin-only', ToolCatalog::execute('switch_company', ['target_company_id' => $other->id], $member)['error']);

        // already-current refused
        $this->assertStringContainsString('current company', ToolCatalog::execute('switch_company', ['target_company_id' => $company->id], $actor)['error']);
        // foreign refused
        $this->assertStringContainsString('memberships', ToolCatalog::execute('switch_company', ['target_company_id' => $foreign->id], $actor)['error']);

        // preview → confirm → session moved, branch reset
        $this->confirm('switch_company', ['target_company_id' => $other->id], $actor);
        $this->assertSame($other->id, (int) session('current_company_id'));
        $this->assertNull(session('current_branch_id'));
    }

    public function test_provision_and_delete_are_platform_owner_only(): void
    {
        [$actor] = $this->context();
        // Tenant admin never reaches the handlers — both codes are platform-reserved.
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_company', ['name' => 'X Co'], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_company', ['target_company_id' => 1, 'confirm_name' => 'x'], $actor));
    }

    public function test_create_company_confirm_gated_provisions(): void
    {
        $this->context();
        $super = $this->superadmin();

        $bad = ToolCatalog::execute('create_company', ['name' => 'New Co', 'fields' => ['logo' => 'x.png']], $super);
        $this->assertStringContainsString('logo', $bad['error']);

        $preview = ToolCatalog::execute('create_company', ['name' => 'New Co', 'fields' => ['country' => 'Kenya', 'timezone' => 'Africa/Nairobi']], $super);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertDatabaseMissing('companies', ['name' => 'New Co']);

        $done = ToolCatalog::execute('create_company', ['name' => 'New Co', 'fields' => ['country' => 'Kenya', 'timezone' => 'Africa/Nairobi'], 'confirm_token' => $preview['data']['confirm_token']], $super);
        $this->assertArrayNotHasKey('error', $done);
        $co = Company::where('name', 'New Co')->firstOrFail();
        $this->assertSame('Kenya', $co->country);
        $this->assertTrue($co->users->contains($super)); // creator membership attached atomically
        $this->assertDatabaseHas('audit_logs', ['module' => 'settings', 'subject_id' => $co->id, 'action' => 'created']);
    }

    public function test_delete_company_cascade_preview_and_name_gate(): void
    {
        $this->context();
        $super = $this->superadmin();
        $doomed = Company::create(['name' => 'Doomed Co', 'is_active' => true]);
        Branch::create(['company_id' => $doomed->id, 'name' => 'B1', 'is_active' => true]);
        $doomed->users()->attach($super->id);

        // session company refused
        $sessionId = (int) session('current_company_id');
        $this->assertStringContainsString('active company', ToolCatalog::execute('delete_company', ['target_company_id' => $sessionId, 'confirm_name' => 'Home Co'], $super)['error']);
        // wrong name refused
        $this->assertStringContainsString('exactly', ToolCatalog::execute('delete_company', ['target_company_id' => $doomed->id, 'confirm_name' => 'wrong'], $super)['error']);

        // preview lists the cascade counts
        $preview = ToolCatalog::execute('delete_company', ['target_company_id' => $doomed->id, 'confirm_name' => 'Doomed Co'], $super);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertStringContainsString('branches', $preview['summary']);
        $this->assertDatabaseHas('companies', ['id' => $doomed->id]);

        $done = ToolCatalog::execute('delete_company', ['target_company_id' => $doomed->id, 'confirm_name' => 'Doomed Co', 'confirm_token' => $preview['data']['confirm_token']], $super);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertDatabaseMissing('companies', ['id' => $doomed->id]);
    }

    public function test_pending_company_confirmation_surfaces(): void
    {
        [$actor] = $this->context();
        $other = Company::create(['name' => 'Second Co', 'is_active' => true]);
        $actor->companies()->attach($other);

        $preview = ToolCatalog::execute('switch_company', ['target_company_id' => $other->id], $actor);
        $pending = ToolCatalog::pendingCompanyConfirmation($actor);
        $this->assertSame('switch_company', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
    }

    public function test_companies_guide(): void
    {
        [$actor] = $this->context();
        $guide = ToolCatalog::execute('get_companies_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('Companies', $guide['action']['label']);
        $this->assertStringContainsString('cascade', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayNotHasKey('action', ToolCatalog::execute('get_companies_guide', [], $plain));
    }
}
