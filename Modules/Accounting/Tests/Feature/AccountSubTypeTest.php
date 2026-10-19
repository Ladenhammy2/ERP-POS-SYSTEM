<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountSubType;
use App\Models\Company;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class AccountSubTypeTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_index_lists_seeded_sub_types(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        AccountingSeeder::seedForCompany($company->id);

        $response = $this->actingAs($user)->getJson('accounting/api/account-sub-types');

        $response->assertOk();
        $codes = collect($response->json('data'))->pluck('code');
        $this->assertContains('suspense', $codes);
        $this->assertContains('cash', $codes);
        // 'payroll' legitimately exists under both liability and expense.
        $payrollRows = collect($response->json('data'))->where('code', 'payroll');
        $this->assertCount(2, $payrollRows);
    }

    public function test_store_creates_sub_type_with_generated_code(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $response = $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Fixed Assets',
            'account_type' => 'asset',
            'description' => 'Property and equipment',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('acc_account_sub_types', [
            'company_id' => $company->id,
            'code' => 'fixed_assets',
            'name' => 'Fixed Assets',
            'account_type' => 'asset',
            'is_system' => false,
        ]);
    }

    public function test_store_rejects_invalid_account_type(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Whatever',
            'account_type' => 'banana',
        ])->assertUnprocessable();
    }

    public function test_same_code_allowed_under_different_types(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Petty Cash',
            'account_type' => 'asset',
        ])->assertCreated();

        $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Petty Cash',
            'account_type' => 'expense',
        ])->assertCreated();
    }

    public function test_update_renames_but_keeps_code(): void
    {
        [$user] = $this->setupCompanyScope();

        $id = $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Fixed Assets',
            'account_type' => 'asset',
        ])->json('data.id');

        $this->actingAs($user)->putJson("accounting/api/account-sub-types/{$id}", [
            'name' => 'Plant & Equipment',
            'account_type' => 'asset',
        ])->assertOk();

        $this->assertDatabaseHas('acc_account_sub_types', [
            'id' => $id,
            'name' => 'Plant & Equipment',
            'code' => 'fixed_assets',
        ]);
    }

    public function test_destroy_blocked_when_assigned_to_accounts(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        AccountingSeeder::seedForCompany($company->id);

        $cash = AccountSubType::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_type', 'asset')
            ->where('code', 'cash')
            ->first();

        $this->actingAs($user)->deleteJson("accounting/api/account-sub-types/{$cash->id}")
            ->assertUnprocessable();
    }

    public function test_destroy_blocked_for_system_sub_type(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        AccountingSeeder::seedForCompany($company->id);

        // 'suspense' is used by account 5999 anyway; find an unused system row.
        $unused = AccountSubType::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_system', true)
            ->where('code', 'asset_group')
            ->first();

        $this->actingAs($user)->deleteJson("accounting/api/account-sub-types/{$unused->id}")
            ->assertUnprocessable();
    }

    public function test_destroy_allows_unused_custom_sub_type(): void
    {
        [$user] = $this->setupCompanyScope();

        $id = $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Custom Bucket',
            'account_type' => 'asset',
        ])->json('data.id');

        $this->actingAs($user)->deleteJson("accounting/api/account-sub-types/{$id}")->assertOk();
        $this->assertDatabaseMissing('acc_account_sub_types', ['id' => $id]);
    }

    public function test_toggle_active_on_custom_sub_type(): void
    {
        [$user] = $this->setupCompanyScope();

        $id = $this->actingAs($user)->postJson('accounting/api/account-sub-types', [
            'name' => 'Custom Bucket',
            'account_type' => 'asset',
        ])->json('data.id');

        $this->actingAs($user)->putJson("accounting/api/account-sub-types/{$id}", [
            'name' => 'Custom Bucket',
            'account_type' => 'asset',
            'is_active' => false,
        ])->assertOk();

        $this->assertDatabaseHas('acc_account_sub_types', ['id' => $id, 'is_active' => false]);
    }

    public function test_system_sub_type_cannot_be_deactivated(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        AccountingSeeder::seedForCompany($company->id);

        $cash = AccountSubType::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_type', 'asset')
            ->where('code', 'cash')
            ->first();

        $this->actingAs($user)->putJson("accounting/api/account-sub-types/{$cash->id}", [
            'name' => $cash->name,
            'account_type' => 'asset',
            'is_active' => false,
        ])->assertUnprocessable();
    }

    public function test_company_scoping_blocks_cross_company_access(): void
    {
        [$user] = $this->setupCompanyScope();

        $otherCompany = Company::create(['name' => 'Other', 'is_active' => true]);
        $otherSubType = AccountSubType::withoutGlobalScopes()->create([
            'company_id' => $otherCompany->id,
            'code' => 'secret',
            'name' => 'Secret',
            'account_type' => 'asset',
        ]);

        $this->actingAs($user)->deleteJson("accounting/api/account-sub-types/{$otherSubType->id}")
            ->assertNotFound();
    }
}
