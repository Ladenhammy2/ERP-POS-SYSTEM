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
use Tests\TestCase;

class AssistantDocumentationToolsTest extends TestCase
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

    public function test_topics_list_mirrors_the_guides_rail(): void
    {
        [$actor] = $this->context();
        $res = ToolCatalog::execute('documentation_topics', [], $actor);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertCount(15, $res['data']);
        $ids = collect($res['data'])->pluck('id')->all();
        foreach (['pos-dashboard', 'all-products', 'sales', 'pos-reports', 'recycle-bin'] as $id) {
            $this->assertContains($id, $ids);
        }
        $sales = collect($res['data'])->firstWhere('id', 'sales');
        $this->assertSame(35, $sales['sections']);
        $this->assertStringContainsString('POS', $sales['menu_path']);
    }

    public function test_get_topic_full_and_section_slice(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('get_documentation_topic', ['topic' => 'sales'], $actor);
        $this->assertSame('Sales', $res['data']['title']);
        $this->assertCount(35, $res['data']['sections']);
        $this->assertNotEmpty($res['data']['intro']);
        $this->assertNotEmpty($res['data']['footer']['items']);
        $sec = collect($res['data']['sections'])->firstWhere('id', 'sl-list');
        $this->assertNotNull($sec);
        $this->assertNotEmpty($sec['screenshot']); // caption text carried through

        // Nav-label lookup and section slicing.
        $byNav = ToolCatalog::execute('get_documentation_topic', ['topic' => 'Print Labels'], $actor);
        $this->assertSame('print-labels', $byNav['data']['id']);

        $slice = ToolCatalog::execute('get_documentation_topic', ['topic' => 'pos-dashboard', 'section' => 'expiry'], $actor);
        $this->assertCount(1, $slice['data']['sections']);
        $this->assertSame('expiry-alerts', $slice['data']['sections'][0]['id']);

        $this->assertStringContainsString('No guide', ToolCatalog::execute('get_documentation_topic', ['topic' => 'nonsense'], $actor)['error']);
        $this->assertStringContainsString('No section matching', ToolCatalog::execute('get_documentation_topic', ['topic' => 'sales', 'section' => 'zzz'], $actor)['error']);
    }

    public function test_search_documentation_ranks_hits(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('search_documentation', ['query' => 'opening float register'], $actor);
        $this->assertNotEmpty($res['data']);
        $top = $res['data'][0];
        $this->assertSame('pos-reports', $top['topic_id']);
        $this->assertStringContainsString('Regist', $top['section']); // Registry/Register report

        $void = ToolCatalog::execute('search_documentation', ['query' => 'delete sale payment'], $actor);
        $topics = collect($void['data'])->pluck('topic_id')->all();
        $this->assertContains('sales', $topics); // sale delete/payment sections found
        $withBullets = collect($void['data'])->firstWhere('topic_id', 'sales');
        $this->assertNotEmpty($withBullets['bullets']); // only matching bullets returned

        $none = ToolCatalog::execute('search_documentation', ['query' => 'teleportation flux'], $actor);
        $this->assertEmpty($none['data']);
        $this->assertStringContainsString('Nothing in the published guides', $none['summary']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('search_documentation', ['query' => 'x'], $actor));
    }

    public function test_permission_gate_and_guide(): void
    {
        [$actor, $company] = $this->context();
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $plain->companies()->attach($company);
        $this->actingAs($plain);

        $this->assertArrayHasKey('error', ToolCatalog::execute('documentation_topics', [], $plain));
        $this->assertArrayHasKey('error', ToolCatalog::execute('search_documentation', ['query' => 'sales'], $plain));

        // Guide stays open; nav button only appears WITH the page permission.
        $guide = ToolCatalog::execute('get_documentation_guide', [], $plain);
        $this->assertNotEmpty($guide['steps']);
        $this->assertArrayNotHasKey('action', $guide);

        $role = Role::create(['name' => 'Doc', 'code' => 'doc', 'status' => 'active', 'company_id' => $company->id]);
        $role->permissions()->attach(Permission::firstOrCreate(['code' => 'documentation.view'], ['name' => 'Doc', 'status' => 'active'])->id);
        $reader = User::factory()->create(['role' => 'doc', 'status' => 'active']);
        $reader->companies()->attach($company);
        $this->actingAs($reader);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('documentation_topics', [], $reader));
        $withNav = ToolCatalog::execute('get_documentation_guide', [], $reader);
        $this->assertSame('documentation', $withNav['action']['key']);
    }

    public function test_shared_source_of_truth_and_image_resolution(): void
    {
        // The frontend must read the SAME JSON the tools read — one source.
        $js = file_get_contents(base_path('resources/js/modules/admin/docs/documentationContent.js'));
        $this->assertStringContainsString('data/documentation.json', $js);
        $this->assertStringContainsString('DOC_IMAGES', $js);

        // Every image path + icon name in the JSON must resolve in the JS maps.
        $data = json_decode(file_get_contents(base_path('resources/data/documentation.json')), true);
        $images = $icons = [];
        foreach ($data as $t) {
            if ($t['icon'] ?? null) $icons[$t['icon']] = true;
            if ($t['hero']['image'] ?? null) $images[$t['hero']['image']] = true;
            foreach ($t['sections'] ?? [] as $s) {
                if ($s['icon'] ?? null) $icons[$s['icon']] = true;
                if ($s['image'] ?? null) $images[$s['image']] = true;
            }
        }
        foreach (array_keys($images) as $p) {
            $this->assertStringContainsString('"'.$p.'"', $js, "unresolved image: {$p}");
            $this->assertFileExists(base_path("resources/js/modules/admin/docs/{$p}"), "missing screenshot: {$p}");
        }
        foreach (array_keys($icons) as $i) {
            $this->assertStringContainsString('"'.$i.'"', $js, "unresolved icon: {$i}");
        }
    }
}
