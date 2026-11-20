<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSystemUpdateToolsTest extends TestCase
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

    public function test_release_notes_list_detail_and_filters(): void
    {
        [$actor] = $this->context();

        $all = ToolCatalog::execute('system_updates', [], $actor);
        $this->assertArrayNotHasKey('error', $all);
        $versions = collect($all['data'])->pluck('version')->all();
        $this->assertSame(['1.7.1', '1.7.0', '1.6.0', '1.5.0', '1.4.2'], $versions); // newest first
        $this->assertStringContainsString('5 releases', $all['summary']);
        $tones = collect($all['data'])->flatMap(fn ($r) => collect($r['sections'])->pluck('tone'))->unique()->all();
        $this->assertContains('new', $tones); // 1.7.0 carries the 'New' section; 1.7.1 is fixed-only

        $one = ToolCatalog::execute('system_updates', ['version' => 'v1.5.0'], $actor);
        $this->assertSame('1.5.0', $one['data']['version']);
        $this->assertNotEmpty($one['data']['sections']);
        $this->assertStringContainsString('security sweep', $one['summary']);

        $secOnly = ToolCatalog::execute('system_updates', ['version' => '1.5.0', 'tone' => 'security'], $actor);
        $this->assertSame(['security'], collect($secOnly['data']['sections'])->pluck('tone')->all());

        $limited = ToolCatalog::execute('system_updates', ['limit' => 1], $actor);
        $this->assertCount(1, $limited['data']);
        $this->assertSame('1.7.1', $limited['data'][0]['version']);

        $this->assertStringContainsString('No release notes for version', ToolCatalog::execute('system_updates', ['version' => '9.9.9'], $actor)['error']);
    }

    public function test_version_status_and_mark_seen(): void
    {
        [$actor] = $this->context();

        $status = ToolCatalog::execute('system_version_status', [], $actor);
        $this->assertSame('1.7.1', $status['data']['published_app']['version']);
        $this->assertSame(13, $status['data']['published_app']['version_code']);
        $this->assertSame('1.7.1', $status['data']['latest_release_notes']);
        $this->assertTrue($status['data']['whats_new_pending_for_you']); // never stamped

        $res = ToolCatalog::execute('mark_system_updates_seen', [], $actor);
        $this->assertSame('1.7.1', $res['data']['last_seen_update_version']);
        $this->assertSame('1.7.1', $actor->fresh()->last_seen_update_version);

        $after = ToolCatalog::execute('system_version_status', [], $actor);
        $this->assertFalse($after['data']['whats_new_pending_for_you']);

        $explicit = ToolCatalog::execute('mark_system_updates_seen', ['version' => '1.4.2'], $actor);
        $this->assertSame('1.4.2', $explicit['data']['last_seen_update_version']);
    }

    public function test_guide_and_shared_source_of_truth(): void
    {
        [$actor] = $this->context();
        $guide = ToolCatalog::execute('get_system_updates_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('system.updates', $guide['action']['key']);
        $this->assertStringContainsString('versionCode', implode(' ', $guide['steps']));

        // The frontend must read the SAME JSON the tools read — one source.
        $js = file_get_contents(base_path('resources/js/modules/admin/systemUpdates.js'));
        $this->assertStringContainsString('data/system-updates.json', $js);
        $this->assertStringContainsString('SYSTEM_UPDATES_DATA', $js);
    }

    public function test_no_permission_required(): void
    {
        [$actor, $company] = $this->context();
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $plain->companies()->attach($company);
        $this->actingAs($plain);
        // Release notes are install-wide, not tenant data — every authed user reads them.
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('system_updates', [], $plain));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('system_version_status', [], $plain));
    }
}
