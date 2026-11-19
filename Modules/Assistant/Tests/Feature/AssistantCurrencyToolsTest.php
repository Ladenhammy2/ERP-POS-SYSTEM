<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantCurrencyToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $default = 'USD'): array
    {
        $company = Company::create(['name' => 'Retail Co', 'is_active' => true, 'default_currency_code' => $default]);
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

    private function currency(string $code = 'USD', bool $active = true): Currency
    {
        return Currency::create(['code' => $code, 'name' => "{$code} Currency", 'symbol' => '$', 'country' => 'Somewhere', 'is_active' => $active]);
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_list_mirrors_page_and_marks_company_default(): void
    {
        [$actor] = $this->context('USD');
        $usd = $this->currency('USD');
        $this->currency('EUR');
        $this->currency('JPY', false);

        $res = ToolCatalog::execute('currencies_list', [], $actor);
        $rows = collect($res['table']['rows']);
        $this->assertSame('USD', $res['data']['your_company_default']);
        $usdRow = $rows->firstWhere('code', 'USD');
        $this->assertTrue($usdRow['is_your_company_default']);
        $this->assertEquals(1, $usdRow['references_count']); // the company default itself

        $inactive = ToolCatalog::execute('currencies_list', ['status' => 'inactive'], $actor);
        $this->assertSame(['JPY'], collect($inactive['table']['rows'])->pluck('code')->all());

        $search = ToolCatalog::execute('currencies_list', ['search' => 'eur'], $actor);
        $this->assertSame(['EUR'], collect($search['table']['rows'])->pluck('code')->all());
    }

    public function test_reads_require_currencies_view(): void
    {
        $this->context();
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $this->actingAs($plain);
        $this->assertArrayHasKey('error', ToolCatalog::execute('currencies_list', [], $plain));
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_currency', ['code' => 'USD'], $plain));
    }

    public function test_get_currency_breakdown_and_flags(): void
    {
        [$actor] = $this->context('USD');
        $usd = $this->currency('USD');
        $unused = $this->currency('GBP');

        $res = ToolCatalog::execute('get_currency', ['code' => 'USD'], $actor);
        $this->assertTrue($res['data']['is_your_company_default']);
        $this->assertFalse($res['data']['deletable']);
        $this->assertStringContainsString('company default', implode(',', $res['data']['reference_breakdown']));

        $res2 = ToolCatalog::execute('get_currency', ['currency_id' => $unused->id], $actor);
        $this->assertTrue($res2['data']['deletable']);
        $this->assertTrue($res2['data']['assignable_to_new_records']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_currency', [], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_currency', ['code' => 'ZZZ'], $actor));
    }

    public function test_writes_are_platform_owner_only(): void
    {
        [$actor] = $this->context();
        $this->currency('USD');

        // Tenant admin never reaches the handler — currencies.manage is
        // platform-reserved, stripped from permissionCodes().
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_currency', ['code' => 'EUR', 'name' => 'Euro'], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_currency', ['currency_id' => 1, 'changes' => ['name' => 'X']], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_currency', ['currency_id' => 1, 'confirm_code' => 'USD'], $actor));
    }

    public function test_create_update_delete_currency_with_confirmation(): void
    {
        [$actor, $company] = $this->context('USD');
        $usd = $this->currency('USD');
        $this->currency('AUD');
        $super = $this->superadmin();

        // create
        $preview = ToolCatalog::execute('create_currency', ['code' => 'eur', 'name' => 'Euro', 'symbol' => '€'], $super);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertDatabaseMissing('currencies', ['code' => 'EUR']);
        $done = ToolCatalog::execute('create_currency', ['code' => 'eur', 'name' => 'Euro', 'symbol' => '€', 'confirm_token' => $preview['data']['confirm_token']], $super);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertDatabaseHas('currencies', ['code' => 'EUR', 'name' => 'Euro']);
        $eur = Currency::where('code', 'EUR')->firstOrFail();

        // code is immutable — refused outright, no token
        $rename = ToolCatalog::execute('update_currency', ['currency_id' => $eur->id, 'changes' => ['code' => 'EUX']], $super);
        $this->assertArrayHasKey('error', $rename);
        // no-op diff refused
        $noop = ToolCatalog::execute('update_currency', ['currency_id' => $eur->id, 'changes' => ['name' => 'Euro']], $super);
        $this->assertArrayHasKey('error', $noop);
        // deactivate the session company's own default is refused
        $deactivate = ToolCatalog::execute('update_currency', ['currency_id' => $usd->id, 'changes' => ['is_active' => false]], $super);
        $this->assertStringContainsString('default', $deactivate['error']);
        // real update needs the token
        $done = $this->confirm('update_currency', ['currency_id' => $eur->id, 'changes' => ['name' => 'Eurozone Euro', 'country' => 'EU']], $super);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertDatabaseHas('currencies', ['id' => $eur->id, 'name' => 'Eurozone Euro', 'code' => 'EUR']);

        // delete: confirm_code must match
        $bad = ToolCatalog::execute('delete_currency', ['currency_id' => $eur->id, 'confirm_code' => 'XXX'], $super);
        $this->assertArrayHasKey('error', $bad);
        // in-use delete refused with the breakdown, before any token
        $inUse = ToolCatalog::execute('delete_currency', ['currency_id' => $usd->id, 'confirm_code' => 'USD'], $super);
        $this->assertStringContainsString('referenced', $inUse['error']);
        $this->assertArrayNotHasKey('confirm_token', $inUse['data'] ?? []);
        // unused delete needs the token
        $done = $this->confirm('delete_currency', ['currency_id' => $eur->id, 'confirm_code' => 'EUR'], $super);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertDatabaseMissing('currencies', ['code' => 'EUR']);
    }

    public function test_pending_confirmation_surfaces_for_next_turn(): void
    {
        $this->context();
        $super = $this->superadmin();

        $preview = ToolCatalog::execute('create_currency', ['code' => 'CHF', 'name' => 'Swiss Franc'], $super);
        $pending = ToolCatalog::pendingCurrencyConfirmation($super);
        $this->assertSame('create_currency', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
    }

    public function test_currencies_guide(): void
    {
        [$actor] = $this->context();
        $guide = ToolCatalog::execute('get_currencies_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('Currency', $guide['action']['label']);
        $this->assertSame('currency', $guide['action']['key']);
        $this->assertStringContainsString('exchange rate', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $noNav = ToolCatalog::execute('get_currencies_guide', [], $plain);
        $this->assertArrayNotHasKey('action', $noNav); // no currencies.view → no nav button
    }
}
