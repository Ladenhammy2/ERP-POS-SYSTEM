<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantAuditTrailToolsTest extends TestCase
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

    private function auditRow(array $attrs): AuditLog
    {
        return AuditLog::create(array_merge([
            'module' => 'employee', 'action' => 'created',
            'subject_type' => 'Employee', 'subject_name' => 'Someone',
            'description' => 'did a thing', 'ip_address' => '10.0.0.1',
        ], $attrs));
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

    public function test_audit_trail_company_scoped_and_shared_rows_visible(): void
    {
        [$actor, $company] = $this->context();
        $a = Branch::create(['company_id' => $company->id, 'name' => 'Alpha', 'is_active' => true]);
        $b = Branch::create(['company_id' => $company->id, 'name' => 'Beta', 'is_active' => true]);

        $own = $this->auditRow(['branch_id' => $a->id, 'subject_name' => 'A-Row']);
        $shared = $this->auditRow(['branch_id' => null, 'module' => 'auth', 'action' => 'login', 'subject_name' => 'Login-Row']);

        // Foreign-company row — create under the foreign session pin so the
        // tenant-normalization guard doesn't rewrite it.
        Session::put('current_company_id', Company::create(['name' => 'Foreign', 'is_active' => true])->id);
        $this->auditRow(['subject_name' => 'Foreign-Row']);
        Session::put('current_company_id', $company->id);

        $res = ToolCatalog::execute('audit_trail', [], $actor);
        $names = collect($res['table']['rows'])->pluck('subject_name')->all();
        $this->assertContains('A-Row', $names);
        $this->assertContains('Login-Row', $names);
        $this->assertNotContains('Foreign-Row', $names);
        $this->assertArrayHasKey('module_values', $res['data']);

        // Restricted viewer: own branch slice + NULL-branch shared rows only.
        $this->auditRow(['branch_id' => $b->id, 'subject_name' => 'B-Row']);
        $limited = $this->restrictedUser($company, ['reports.audit_trail'], $a);
        $this->actingAs($limited);
        $slice = ToolCatalog::execute('audit_trail', [], $limited);
        $sliceNames = collect($slice['table']['rows'])->pluck('subject_name')->all();
        $this->assertContains('A-Row', $sliceNames);
        $this->assertContains('Login-Row', $sliceNames); // company-level stays visible
        $this->assertNotContains('B-Row', $sliceNames);  // foreign branch hidden
    }

    public function test_audit_trail_filters_and_search(): void
    {
        [$actor, $company] = $this->context();
        $other = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->auditRow(['module' => 'payslip', 'action' => 'approved', 'subject_name' => 'PS-1', 'user_id' => $actor->id]);
        $this->auditRow(['module' => 'settings', 'action' => 'updated', 'subject_name' => 'Set-1', 'user_id' => $other->id]);

        $byModule = ToolCatalog::execute('audit_trail', ['module' => 'payslip'], $actor);
        $this->assertSame(['PS-1'], collect($byModule['table']['rows'])->pluck('subject_name')->all());

        $byUser = ToolCatalog::execute('audit_trail', ['user_id' => $other->id], $actor);
        $this->assertSame(['Set-1'], collect($byUser['table']['rows'])->pluck('subject_name')->all());

        $search = ToolCatalog::execute('audit_trail', ['search' => 'PS-1'], $actor);
        $this->assertSame(['PS-1'], collect($search['table']['rows'])->pluck('subject_name')->all());

        $future = ToolCatalog::execute('audit_trail', ['from' => now()->addDay()->toDateString()], $actor);
        $this->assertSame(0, $future['data']['total']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('audit_trail', [
            'from' => now()->toDateString(), 'to' => now()->subDay()->toDateString()], $actor));
    }

    public function test_get_audit_entry_detail_scope_and_seal(): void
    {
        [$actor, $company] = $this->context();
        $owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $log = $this->auditRow([
            'user_id' => $actor->id,
            'old_values' => ['city' => 'Eldoret'],
            'new_values' => ['city' => 'Nakuru'],
            'user_agent' => 'PHPUnit',
        ]);

        $res = ToolCatalog::execute('get_audit_entry', ['audit_id' => $log->id], $actor);
        $this->assertSame('Nakuru', $res['data']['new_values']['city']);
        $this->assertSame('Eldoret', $res['data']['old_values']['city']);
        $this->assertSame('PHPUnit', $res['data']['user_agent']);
        $this->assertTrue($res['data']['sealed_in_chain']);
        $this->assertFalse($res['data']['via_impersonation']);
        $this->assertArrayNotHasKey('row_hash', $res['data']); // internals not leaked

        // Impersonation attribution surfaces as the badge the page shows.
        Session::put('impersonator_id', $owner->id);
        $imp = $this->auditRow(['user_id' => $actor->id]);
        Session::forget('impersonator_id');
        $impRes = ToolCatalog::execute('get_audit_entry', ['audit_id' => $imp->id], $actor);
        $this->assertTrue($impRes['data']['via_impersonation']);
        $this->assertStringContainsString('via impersonation', $impRes['summary']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_audit_entry', ['audit_id' => 99999], $actor));

        // Out-of-slice row does not resolve for a restricted viewer.
        $a = Branch::create(['company_id' => $company->id, 'name' => 'Alpha', 'is_active' => true]);
        $b = Branch::create(['company_id' => $company->id, 'name' => 'Beta', 'is_active' => true]);
        $foreign = $this->auditRow(['branch_id' => $b->id]);
        $limited = $this->restrictedUser($company, ['reports.audit_trail'], $a);
        $this->actingAs($limited);
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_audit_entry', ['audit_id' => $foreign->id], $limited));
        $shared = $this->auditRow(['branch_id' => null, 'module' => 'auth', 'action' => 'login']);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('get_audit_entry', ['audit_id' => $shared->id], $limited));
    }

    public function test_verify_audit_chain_intact_and_broken(): void
    {
        [$actor, $company] = $this->context();
        $one = $this->auditRow(['subject_name' => 'One']);
        $this->auditRow(['subject_name' => 'Two']);

        $ok = ToolCatalog::execute('verify_audit_chain', [], $actor);
        $this->assertTrue($ok['data']['ok']);
        $this->assertSame(2, $ok['data']['checked']);
        $this->assertStringContainsString('intact', $ok['summary']);

        // Direct SQL mutation bypasses the model — the seal no longer matches.
        DB::table('audit_logs')->where('id', $one->id)->update(['description' => 'tampered']);
        $broken = ToolCatalog::execute('verify_audit_chain', [], $actor);
        $this->assertFalse($broken['data']['ok']);
        $this->assertSame($one->id, $broken['data']['first_bad_id']);
        $this->assertStringContainsString('BROKEN', $broken['summary']);
    }

    public function test_permission_gate_and_guide(): void
    {
        [$actor, $company] = $this->context();
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $plain->companies()->attach($company);
        $this->actingAs($plain);
        $this->assertArrayHasKey('error', ToolCatalog::execute('audit_trail', [], $plain));
        $this->assertArrayHasKey('error', ToolCatalog::execute('verify_audit_chain', [], $plain));

        $guide = ToolCatalog::execute('get_audit_trail_guide', [], $plain);
        $this->assertNotEmpty($guide['steps']);
        $this->assertArrayNotHasKey('action', $guide); // no nav without reports.audit_trail

        $this->actingAs($actor);
        $adminGuide = ToolCatalog::execute('get_audit_trail_guide', [], $actor);
        $this->assertSame('reports.audit_trail', $adminGuide['action']['key']);
        $this->assertStringContainsString('hash chain', implode(' ', $adminGuide['steps']));
    }
}
