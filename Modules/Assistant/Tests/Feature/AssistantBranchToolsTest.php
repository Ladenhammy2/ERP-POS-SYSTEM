<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantBranchToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function branch(Company $company, string $name, array $extra = []): Branch
    {
        return Branch::create(array_merge(['company_id' => $company->id, 'name' => $name, 'is_active' => true], $extra));
    }

    private function restrictedUser(Company $company, array $permCodes, Branch ...$branches): User
    {
        $role = Role::create(['name' => 'Scoped', 'code' => 'scoped', 'status' => 'active', 'company_id' => $company->id]);
        foreach ($permCodes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => 'scoped', 'status' => 'active']);
        $user->companies()->attach($company);
        $user->branches()->attach(collect($branches)->pluck('id'));
        return $user;
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_list_is_company_scoped_and_restricted_sliced(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->branch($company, 'Alpha', ['is_head_office' => true, 'code' => 'A1']);
        $b = $this->branch($company, 'Beta', ['code' => 'B1', 'city' => 'Nakuru']);
        $this->branch($company, 'Retired', ['is_active' => false]);
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        $this->branch($foreign, 'Foreign Branch');

        $res = ToolCatalog::execute('branches_list', [], $actor);
        $names = collect($res['table']['rows'])->pluck('name')->all();
        $this->assertSame(['Alpha', 'Beta', 'Retired'], $names); // head office first, then name — inactive still listed
        $this->assertNotContains('Foreign Branch', $names);
        $alpha = collect($res['table']['rows'])->firstWhere('name', 'Alpha');
        $this->assertTrue($alpha['is_head_office']);
        $this->assertArrayHasKey('employees', $alpha['references']);

        $search = ToolCatalog::execute('branches_list', ['search' => 'Nakuru'], $actor);
        $this->assertSame(['Beta'], collect($search['table']['rows'])->pluck('name')->all());

        $activeOnly = ToolCatalog::execute('branches_list', ['status' => 'active'], $actor);
        $this->assertSame(['Alpha', 'Beta'], collect($activeOnly['table']['rows'])->pluck('name')->all());

        // Restricted holder of branches.view sees only their assigned ACTIVE slice.
        $limited = $this->restrictedUser($company, ['branches.view'], $a);
        $this->actingAs($limited);
        $slice = ToolCatalog::execute('branches_list', [], $limited);
        $this->assertSame(['Alpha'], collect($slice['table']['rows'])->pluck('name')->all());
        $this->assertStringContainsString('restricted', $slice['summary']);
    }

    public function test_get_branch_detail_current_and_slice_gate(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->branch($company, 'Alpha', ['code' => 'A1']);
        $b = $this->branch($company, 'Beta');

        $none = ToolCatalog::execute('get_branch', [], $actor);
        $this->assertStringContainsString('No branch is pinned', $none['summary']);

        Session::put('current_branch_id', $a->id);
        $res = ToolCatalog::execute('get_branch', [], $actor);
        $this->assertTrue($res['data']['is_current']);
        $this->assertTrue($res['data']['editable_by_you']);
        $this->assertFalse($res['data']['switchable_to']);
        $this->assertFalse($res['data']['deletable_by_you']); // current branch never deletable

        $byName = ToolCatalog::execute('get_branch', ['name' => 'Beta'], $actor);
        $this->assertSame($b->id, $byName['data']['id']);
        $this->assertTrue($byName['data']['deletable_by_you']); // admin + company-level + not current

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_branch', ['target_branch_id' => 9999], $actor));

        // Restricted user cannot read a branch outside their slice.
        $limited = $this->restrictedUser($company, ['branches.view'], $a);
        $this->actingAs($limited);
        $denied = ToolCatalog::execute('get_branch', ['target_branch_id' => $b->id], $limited);
        $this->assertStringContainsString('access', $denied['error']);
    }

    public function test_switch_and_clear_branch(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->branch($company, 'Alpha');
        $b = $this->branch($company, 'Beta');
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        $fb = $this->branch($foreign, 'Foreign Branch');

        // Restricted user CAN switch — but only inside their own slice.
        $limited = $this->restrictedUser($company, [], $a);
        $this->actingAs($limited);
        $outside = ToolCatalog::execute('switch_branch', ['target_branch_id' => $b->id], $limited);
        $this->assertStringContainsString('assigned', $outside['error']);
        $cross = ToolCatalog::execute('switch_branch', ['target_branch_id' => $fb->id], $limited);
        $this->assertArrayHasKey('error', $cross);

        // Confirm-gated switch for the admin.
        $this->actingAs($actor);
        $preview = ToolCatalog::execute('switch_branch', ['target_branch_id' => $a->id], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertNull(session('current_branch_id'));
        $done = ToolCatalog::execute('switch_branch', ['target_branch_id' => $a->id, 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertSame($a->id, (int) session('current_branch_id'));
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'Branch', 'subject_id' => $a->id]);

        $same = ToolCatalog::execute('switch_branch', ['target_branch_id' => $a->id], $actor);
        $this->assertStringContainsString('current', $same['error']);

        $cleared = ToolCatalog::execute('clear_branch', [], $actor);
        $this->assertArrayNotHasKey('error', $cleared);
        $this->assertNull(session('current_branch_id'));
    }

    public function test_create_branch_confirm_gated_and_head_office_cas(): void
    {
        [$actor, $company] = $this->context();
        $ho = $this->branch($company, 'Old HQ', ['is_head_office' => true]);

        // Restricted user is refused before any preview — controller would 403.
        $limited = $this->restrictedUser($company, ['branches.create'], $ho);
        $this->actingAs($limited);
        $denied = ToolCatalog::execute('create_branch', ['name' => 'Sneaky'], $limited);
        $this->assertStringContainsString('company-level', $denied['error']);

        // Plain employee without the permission code never reaches the handler.
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $plain->companies()->attach($company);
        $this->actingAs($plain);
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_branch', ['name' => 'Sneaky'], $plain));
        $this->actingAs($actor);

        $bad = ToolCatalog::execute('create_branch', ['name' => 'X', 'fields' => ['company_id' => 9]], $actor);
        $this->assertStringContainsString('Not branch fields', $bad['error']);

        $preview = ToolCatalog::execute('create_branch', ['name' => 'New HQ', 'fields' => ['code' => 'NH', 'is_head_office' => true, 'city' => 'Nairobi']], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertStringContainsString('unseats', $preview['summary']);
        $this->assertDatabaseMissing('branches', ['name' => 'New HQ']);

        $done = ToolCatalog::execute('create_branch', ['name' => 'New HQ', 'fields' => ['code' => 'NH', 'is_head_office' => true, 'city' => 'Nairobi'], 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $new = Branch::where('name', 'New HQ')->firstOrFail();
        $this->assertTrue($new->is_head_office);
        $this->assertFalse($ho->fresh()->is_head_office); // CAS cleared the sibling
        $this->assertDatabaseHas('audit_logs', ['module' => 'settings', 'subject_type' => 'Branch', 'action' => 'created']);
    }

    public function test_update_branch_diff_and_restricted_rules(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->branch($company, 'Alpha', ['city' => 'Eldoret']);
        $b = $this->branch($company, 'Beta');

        $noop = ToolCatalog::execute('update_branch', ['target_branch_id' => $a->id, 'changes' => ['city' => 'Eldoret']], $actor);
        $this->assertStringContainsString('Nothing would change', $noop['error']);
        $bad = ToolCatalog::execute('update_branch', ['target_branch_id' => $a->id, 'changes' => ['company_id' => 2]], $actor);
        $this->assertStringContainsString('can never change', $bad['error']);

        // Restricted editor: descriptive fields OK on own branch, lifecycle refused, foreign branch refused.
        $editor = $this->restrictedUser($company, ['branches.edit'], $a);
        $this->actingAs($editor);
        $lifecycle = ToolCatalog::execute('update_branch', ['target_branch_id' => $a->id, 'changes' => ['is_active' => false]], $editor);
        $this->assertStringContainsString('company-level', $lifecycle['error']);
        $foreign = ToolCatalog::execute('update_branch', ['target_branch_id' => $b->id, 'changes' => ['city' => 'x']], $editor);
        $this->assertArrayHasKey('error', $foreign);
        $own = $this->confirm('update_branch', ['target_branch_id' => $a->id, 'changes' => ['city' => 'Kitale']], $editor);
        $this->assertArrayNotHasKey('error', $own);
        $this->assertSame('Kitale', $a->fresh()->city);

        // Admin full update with audit.
        $this->actingAs($actor);
        $done = $this->confirm('update_branch', ['target_branch_id' => $b->id, 'changes' => ['city' => 'Nakuru', 'is_active' => false]], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $b = $b->fresh();
        $this->assertSame('Nakuru', $b->city);
        $this->assertFalse($b->is_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'settings', 'subject_type' => 'Branch', 'subject_id' => $b->id, 'action' => 'updated']);
    }

    public function test_delete_branch_relocates_records_and_name_gate(): void
    {
        [$actor, $company] = $this->context();
        $current = $this->branch($company, 'Current');
        $doomed = $this->branch($company, 'Doomed');
        Session::put('current_branch_id', $current->id);

        // References: a department (relocates to NULL) + a user grant (destroyed).
        DB::table('departments')->insert(['company_id' => $company->id, 'branch_id' => $doomed->id, 'name' => 'Dept', 'code' => 'D1', 'created_at' => now(), 'updated_at' => now()]);
        $grantee = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $grantee->branches()->attach($doomed->id);

        // Restricted user refused before preview.
        $limited = $this->restrictedUser($company, ['branches.delete'], $current);
        $this->actingAs($limited);
        $this->assertStringContainsString('company-level', ToolCatalog::execute('delete_branch', ['target_branch_id' => $doomed->id, 'confirm_name' => 'Doomed'], $limited)['error']);
        $this->actingAs($actor);

        // Current-branch refusal + exact-name gate.
        $this->assertStringContainsString('pinned', ToolCatalog::execute('delete_branch', ['target_branch_id' => $current->id, 'confirm_name' => 'Current'], $actor)['error']);
        $this->assertStringContainsString('exactly', ToolCatalog::execute('delete_branch', ['target_branch_id' => $doomed->id, 'confirm_name' => 'wrong'], $actor)['error']);

        $preview = ToolCatalog::execute('delete_branch', ['target_branch_id' => $doomed->id, 'confirm_name' => 'Doomed'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertStringContainsString('company level', $preview['summary']);
        $this->assertSame(1, $preview['data']['references']['departments']);
        $this->assertSame(1, $preview['data']['references']['grants']);
        $this->assertDatabaseHas('branches', ['id' => $doomed->id]);

        $done = ToolCatalog::execute('delete_branch', ['target_branch_id' => $doomed->id, 'confirm_name' => 'Doomed', 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertDatabaseMissing('branches', ['id' => $doomed->id]);
        $this->assertNull(DB::table('departments')->where('code', 'D1')->value('branch_id')); // relocated, not destroyed
        $this->assertDatabaseMissing('branch_user', ['branch_id' => $doomed->id]);           // grants cascade
        $this->assertDatabaseHas('audit_logs', ['module' => 'settings', 'subject_type' => 'Branch', 'action' => 'deleted']);
    }

    public function test_pending_branch_confirmation_surfaces(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->branch($company, 'Alpha');
        $preview = ToolCatalog::execute('switch_branch', ['target_branch_id' => $a->id], $actor);
        $pending = ToolCatalog::pendingBranchConfirmation($actor);
        $this->assertSame('switch_branch', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
    }

    public function test_branches_guide(): void
    {
        [$actor, $company] = $this->context();
        $guide = ToolCatalog::execute('get_branches_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('Branches', $guide['action']['label']);
        $this->assertSame('branches', $guide['action']['key']);
        $this->assertStringContainsString('relocat', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->assertArrayNotHasKey('action', ToolCatalog::execute('get_branches_guide', [], $plain));
    }
}
