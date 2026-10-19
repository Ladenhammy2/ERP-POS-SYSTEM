<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * CO1–CO3 — company registry hardening: guarded tenant delete
 * (superadmin-only, session-company guard, transaction-scoped audit,
 * detached audit trail), enforced is_active suspension, and
 * superadmin-keyed UI affordances.
 */
class CompanyManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
        ]);
        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = [], ?int $companyId = null): Role
    {
        $role = Role::create([
            'name' => ucfirst($code) . '-' . ($companyId ?? 'p'),
            'code' => $code,
            'status' => 'active',
            'company_id' => $companyId,
        ]);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(
                ['code' => $permCode],
                ['name' => $permCode, 'status' => 'active']
            );
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = [], ?Company $company = null): User
    {
        $super = $attrs['is_superadmin'] ?? null;
        unset($attrs['is_superadmin']);

        $user = User::factory()->create([
            'password' => bcrypt('secret-pass-1'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        if ($company) {
            $user->companies()->attach($company);
        }

        return $user;
    }

    private function auditRow(int $companyId, int $userId, string $action = 'updated'): AuditLog
    {
        return AuditLog::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'module' => 'settings',
            'action' => $action,
            'subject_type' => 'Company',
            'subject_id' => $companyId,
            'subject_name' => 'x',
            'description' => 'seed row',
        ]);
    }

    // ---------------------------------------------------------------
    // CO1 — guarded tenant delete
    // ---------------------------------------------------------------

    public function test_non_superadmin_cannot_create_company(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $actor = $this->makeUser(['role' => 'biz-admin'], $this->company);

        $this->actingAs($actor)->postJson('/api/companies', ['name' => 'NewCo'])
            ->assertForbidden();
        $this->assertDatabaseMissing('companies', ['name' => 'NewCo']);
    }

    public function test_non_superadmin_cannot_delete_company(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $actor = $this->makeUser(['role' => 'biz-admin'], $this->company);

        $this->actingAs($actor)->deleteJson("/api/companies/{$this->company->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('companies', ['id' => $this->company->id]);
    }

    public function test_superadmin_deletes_empty_company_and_audit_lands(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $victim = Company::create(['name' => 'DeadCo', 'is_active' => true]);
        $other = Company::create(['name' => 'SurvivorCo', 'is_active' => true]);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $other->id])
            ->deleteJson("/api/companies/{$victim->id}")
            ->assertOk();

        $this->assertDatabaseMissing('companies', ['id' => $victim->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'deleted',
            'subject_name' => 'DeadCo',
            'company_id' => $other->id,
        ]);
    }

    public function test_cannot_delete_the_session_company(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/companies/{$this->company->id}")
            ->assertStatus(422);
        $this->assertDatabaseHas('companies', ['id' => $this->company->id]);
    }

    public function test_deleted_companys_audit_trail_detaches_not_dies(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $victim = Company::create(['name' => 'TrailCo', 'is_active' => true]);
        $row = $this->auditRow($victim->id, $super->id);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/companies/{$victim->id}")
            ->assertOk();

        // nullOnDelete — the trail detaches instead of being erased.
        $this->assertNull($row->fresh()->company_id);
        $this->assertDatabaseHas('audit_logs', ['id' => $row->id]);
    }

    public function test_delete_cascades_through_tenant_data(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $victim = Company::create(['name' => 'DataCo', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $victim->id, 'name' => 'HQ', 'is_active' => true]);
        $member = $this->makeUser([], $victim);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/companies/{$victim->id}")
            ->assertOk();

        $this->assertDatabaseMissing('companies', ['id' => $victim->id]);
        $this->assertDatabaseMissing('branches', ['id' => $branch->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $victim->id, 'user_id' => $member->id]);
    }

    public function test_index_decorates_references_and_is_current(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        Branch::create(['company_id' => $this->company->id, 'name' => 'B1', 'is_active' => true]);
        $this->makeUser([], $this->company);

        $data = $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies')
            ->assertOk()
            ->json('data');

        $row = collect($data)->firstWhere('id', $this->company->id);
        $this->assertSame(1, $row['references']['branches']);
        $this->assertSame(1, $row['references']['users']);
        $this->assertTrue($row['is_current']);
    }

    // ---------------------------------------------------------------
    // CO2 — is_active suspends the tenant
    // ---------------------------------------------------------------

    public function test_member_index_excludes_inactive_companies(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $inactive = Company::create(['name' => 'SuspendedCo', 'is_active' => false]);
        $member = $this->makeUser(['role' => 'biz-admin'], $this->company);
        $member->companies()->attach($inactive);

        $data = $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies')
            ->assertOk()
            ->json('data');

        $this->assertNotContains($inactive->id, collect($data)->pluck('id'));
    }

    public function test_member_cannot_switch_into_suspended_company(): void
    {
        $inactive = Company::create(['name' => 'SuspendedCo', 'is_active' => false]);
        $member = $this->makeUser([], $this->company);
        $member->companies()->attach($inactive);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/company/switch/{$inactive->id}")
            ->assertForbidden();
    }

    public function test_suspended_session_company_is_dropped_and_denied(): void
    {
        $member = $this->makeUser([], $this->company);
        $this->company->update(['is_active' => false]);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies')
            ->assertForbidden()
            ->assertJson(['message' => 'This business has been suspended.']);
    }

    public function test_superadmin_still_enters_suspended_company(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $this->company->update(['is_active' => false]);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies')
            ->assertOk();
    }

    public function test_member_cannot_edit_suspended_company(): void
    {
        $inactive = Company::create(['name' => 'SuspendedCo', 'is_active' => false]);
        $this->makeRole('biz-admin', ['companies.manage'], $inactive->id);
        $member = $this->makeUser(['role' => 'biz-admin'], $inactive);
        $member->companies()->attach($this->company);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/companies/{$inactive->id}", ['name' => 'Rename'])
            ->assertForbidden();
    }

    // ---------------------------------------------------------------
    // CO2/CO3 — is_active writes are platform-owned
    // ---------------------------------------------------------------

    public function test_member_edit_cannot_flip_is_active(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $member = $this->makeUser(['role' => 'biz-admin'], $this->company);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/companies/{$this->company->id}", [
                'name' => 'Renamed',
                'is_active' => false,
            ])
            ->assertOk();

        $fresh = $this->company->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertTrue((bool) $fresh->is_active);
    }

    public function test_superadmin_can_suspend_company(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/companies/{$this->company->id}", [
                'name' => 'Test Company',
                'is_active' => false,
            ])
            ->assertOk();

        $this->assertFalse((bool) $this->company->fresh()->is_active);
    }

    // ---------------------------------------------------------------
    // CO4 — companies.view is a usable read surface
    // ---------------------------------------------------------------

    public function test_view_only_holder_reads_but_cannot_edit(): void
    {
        $this->makeRole('biz-viewer', ['companies.view'], $this->company->id);
        $member = $this->makeUser(['role' => 'biz-viewer'], $this->company);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies')
            ->assertOk();

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/companies/{$this->company->id}", ['name' => 'Rename'])
            ->assertForbidden();
    }

    // ---------------------------------------------------------------
    // CO5 — write + audit are transaction-scoped
    // ---------------------------------------------------------------

    public function test_create_writes_created_audit_with_the_row(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson('/api/companies', ['name' => 'AuditCo'])
            ->assertCreated();

        $created = Company::where('name', 'AuditCo')->firstOrFail();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'created',
            'subject_type' => 'Company',
            'subject_id' => $created->id,
            'company_id' => $created->id,
        ]);
    }

    public function test_update_writes_updated_audit_with_the_row(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $member = $this->makeUser(['role' => 'biz-admin'], $this->company);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->putJson("/api/companies/{$this->company->id}", ['name' => 'Audited Rename'])
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'updated',
            'subject_type' => 'Company',
            'subject_id' => $this->company->id,
            'company_id' => $this->company->id,
        ]);
    }

    // ---------------------------------------------------------------
    // CO6 — switch is admin-only; create echoes no secrets; branding
    // files are unlinked on replace/delete; multipart edits map to edit
    // ---------------------------------------------------------------

    public function test_non_admin_member_cannot_switch_companies(): void
    {
        $other = Company::create(['name' => 'OtherCo', 'is_active' => true]);
        $member = $this->makeUser(['role' => 'manager'], $this->company);
        $member->companies()->attach($other);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/company/switch/{$other->id}")
            ->assertForbidden()
            ->assertJson(['message' => 'Only admins can switch companies.']);
    }

    public function test_admin_can_switch_between_accessible_companies(): void
    {
        $other = Company::create(['name' => 'OtherCo', 'is_active' => true]);
        $admin = $this->makeUser(['role' => 'admin'], $this->company);
        $admin->companies()->attach($other);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/company/switch/{$other->id}")
            ->assertOk()
            ->assertSessionHas('current_company_id', $other->id);
    }

    public function test_admin_cannot_switch_to_foreign_company(): void
    {
        $foreign = Company::create(['name' => 'ForeignCo', 'is_active' => true]);
        $admin = $this->makeUser(['role' => 'admin'], $this->company);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson("/api/company/switch/{$foreign->id}")
            ->assertForbidden();
    }

    public function test_search_can_switch_requires_admin(): void
    {
        $other = Company::create(['name' => 'OtherCo', 'is_active' => true]);

        $member = $this->makeUser(['role' => 'manager'], $this->company);
        $member->companies()->attach($other);
        $admin = $this->makeUser(['role' => 'admin'], $this->company);
        $admin->companies()->attach($other);

        $this->actingAs($member)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies/search')
            ->assertOk()
            ->assertJson(['can_switch' => false]);

        $this->actingAs($admin)
            ->withSession(['current_company_id' => $this->company->id])
            ->getJson('/api/companies/search')
            ->assertOk()
            ->assertJson(['can_switch' => true]);
    }

    public function test_create_response_strips_gateway_secrets(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);

        $res = $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->postJson('/api/companies', [
                'name' => 'SecretCo',
                'sms_gateway_config' => [
                    'endpoint' => 'https://sms.example.test/send',
                    'api_key' => 's3cr3t',
                    'sender_id' => 'SEHA',
                ],
            ])
            ->assertCreated();

        $config = $res->json('data.sms_gateway_config');
        $this->assertIsArray($config);
        $this->assertArrayNotHasKey('api_key', $config);
        // …but the secret is persisted server-side.
        $this->assertSame('s3cr3t', Company::where('name', 'SecretCo')->firstOrFail()
            ->sms_gateway_config['api_key'] ?? null);
    }

    public function test_member_multipart_edit_maps_to_edit_and_removes_old_logo(): void
    {
        $this->makeRole('biz-admin', ['companies.manage'], $this->company->id);
        $member = $this->makeUser(['role' => 'biz-admin'], $this->company);

        // The "old" logo — a file the company still points at.
        $oldName = 'old-' . uniqid() . '.png';
        $oldPath = public_path('logos/' . $oldName);
        @mkdir(public_path('logos'), 0777, true);
        file_put_contents($oldPath, 'fake');
        $this->company->forceFill(['logo_path' => 'logos/' . $oldName])->save();

        try {
            $res = $this->actingAs($member)
                ->withSession(['current_company_id' => $this->company->id])
                ->call('POST', "/api/companies/{$this->company->id}", [
                    '_method' => 'PUT',
                    'name' => 'Test Company',
                ], [], [
                    'logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png'),
                ]);
            $res->assertOk();

            // Old file unlinked; new file landed under public/logos.
            $this->assertFileDoesNotExist($oldPath);
            $newPath = $this->company->fresh()->getAttributes()['logo_path'];
            $this->assertStringStartsWith('logos/', $newPath);
            $this->assertFileExists(public_path($newPath));
        } finally {
            $newPath = $this->company->fresh()?->getAttributes()['logo_path'] ?? null;
            if ($newPath && is_file(public_path($newPath))) {
                @unlink(public_path($newPath));
            }
        }
    }

    public function test_destroy_removes_branding_files(): void
    {
        $super = $this->makeUser(['is_superadmin' => true]);
        $victim = Company::create(['name' => 'BrandingCo', 'is_active' => true]);

        @mkdir(public_path('logos'), 0777, true);
        @mkdir(public_path('letterheads'), 0777, true);
        $logo = 'lg-' . uniqid() . '.png';
        $head = 'lh-' . uniqid() . '.png';
        file_put_contents(public_path('logos/' . $logo), 'fake');
        file_put_contents(public_path('letterheads/' . $head), 'fake');
        $victim->forceFill([
            'logo_path' => 'logos/' . $logo,
            'letterhead_path' => 'letterheads/' . $head,
        ])->save();

        $this->actingAs($super)
            ->withSession(['current_company_id' => $this->company->id])
            ->deleteJson("/api/companies/{$victim->id}")
            ->assertOk();

        $this->assertFileDoesNotExist(public_path('logos/' . $logo));
        $this->assertFileDoesNotExist(public_path('letterheads/' . $head));
    }
}
