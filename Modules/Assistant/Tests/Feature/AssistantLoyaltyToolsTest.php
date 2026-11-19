<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\AssistantService;
use Modules\Assistant\Support\ToolCatalog;
use Modules\LoyaltyPromotions\Database\Seeders\LoyaltyPromotionsSeeder;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The assistant's loyalty surface: tool catalog gating (module + permission),
 * handler correctness against real rows, and the 120-tool budget keeping the
 * loyalty tools reachable for loyalty-phrased questions.
 */
class AssistantLoyaltyToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Loyalty Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        (new LoyaltyPromotionsSeeder())->run();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    public function test_loyalty_tools_advertised_to_permitted_user(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (['list_promotions', 'get_customer_loyalty', 'loyalty_program_summary', 'loyalty_liability_report', 'get_loyalty_guide'] as $tool) {
            $this->assertContains($tool, $names, "missing tool: {$tool}");
        }
    }

    public function test_list_promotions_and_guide(): void
    {
        [$actor, $company] = $this->context();
        LpPromotion::create([
            'company_id' => $company->id,
            'name' => 'Weekend Ten',
            'type' => 'PERCENTAGE_DISCOUNT',
            'status' => 'ACTIVE',
            'conditions_json' => ['min_spend' => 20],
            'effects_json' => ['percent' => 10],
        ]);

        $res = ToolCatalog::execute('list_promotions', ['status' => 'ACTIVE'], $actor);
        $this->assertArrayNotHasKey('error', $res);
        $names = collect($res['table']['rows'] ?? [])->pluck('name');
        $this->assertTrue($names->contains(fn ($n) => str_contains((string) $n, 'Weekend Ten')));

        $guide = ToolCatalog::execute('get_loyalty_guide', [], $actor);
        $this->assertArrayNotHasKey('error', $guide);
        $this->assertNotEmpty($guide['data']['promotion_types']);
        $this->assertNotEmpty($guide['data']['offline']);
    }

    public function test_customer_loyalty_and_reports(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create([
            'company_id' => $company->id,
            'name' => 'Assist Alice',
            'is_active' => true,
        ]);
        app('loyalty.service')->manualAdjust($customer->id, 500, 'Opening balance');

        $res = ToolCatalog::execute('get_customer_loyalty', ['customer' => 'Assist Alice'], $actor);
        $this->assertArrayNotHasKey('error', $res);
        $this->assertSame(500, $res['data']['balance']);
        $this->assertStringContainsString('Assist Alice', $res['summary']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_customer_loyalty', ['customer' => 'Nobody Here'], $actor));

        $summary = ToolCatalog::execute('loyalty_program_summary', [], $actor);
        $this->assertArrayNotHasKey('error', $summary);
        $this->assertArrayHasKey('earn_rate', $summary['data']);

        $liability = ToolCatalog::execute('loyalty_liability_report', [], $actor);
        $this->assertArrayNotHasKey('error', $liability);
        $this->assertSame(500, $liability['data']['outstanding_points']);
    }

    public function test_permission_gate(): void
    {
        [, $company] = $this->context();
        Role::create(['name' => 'Clerk', 'code' => 'clerk', 'status' => 'active', 'company_id' => $company->id]);
        $plain = User::factory()->create(['role' => 'clerk', 'status' => 'active']);
        $plain->companies()->attach($company);

        // Gated tools are neither advertised nor executable for this user.
        $names = collect(ToolCatalog::forUser($plain))->pluck('name');
        foreach (['list_promotions', 'get_customer_loyalty', 'loyalty_liability_report'] as $tool) {
            $this->assertNotContains($tool, $names);
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $plain));
        }
        // The guide is permission-free but still module-gated — present here.
        $this->assertContains('get_loyalty_guide', $names);
    }

    public function test_budget_surfaces_loyalty_tools_for_loyalty_questions(): void
    {
        [$actor] = $this->context();

        $service = new AssistantService(new class implements \Modules\Assistant\Support\ChatClient {
            public function configured(): bool { return false; }
            public function chat(array $messages, array $tools): array { return []; }
        });
        $m = new ReflectionMethod($service, 'fitToolBudget');
        $m->setAccessible(true);

        $tools = ToolCatalog::forUser($actor);
        $names = fn ($subset) => collect($subset)->pluck('name');

        // Direct wording
        $picked = $names($m->invoke($service, $tools, 'how many loyalty points does this customer have', [], $actor));
        $this->assertContains('get_customer_loyalty', $picked);
        $this->assertContains('loyalty_liability_report', $picked);

        // Synonym wording — vocabulary expansion should pull the tools in
        // even though the question never says "loyalty".
        $picked = $names($m->invoke($service, $tools, 'show me the active promotions and any coupon codes', [], $actor));
        $this->assertContains('list_promotions', $picked);
    }
}
