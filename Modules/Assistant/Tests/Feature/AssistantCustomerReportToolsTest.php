<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantCustomerReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actor->companies()->attach($company);
        $this->actingAs($this->actor);
        return [$this->actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    /**
     * Customer A (business, credit limit 100): a 300 sale paid 180 →
     * 120 outstanding = 120% utilization → Over Limit.
     * Customer B (individual): a fully-paid 100 sale.
     */
    private function seedPortfolio(): array
    {
        $a = Customer::create([
            'name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'type' => 'business',
            'is_active' => true, 'credit_limit' => 100, 'phone' => '0700001',
        ]);
        $b = Customer::create([
            'name' => 'BETTY WALKER', 'code' => 'CU-0002', 'type' => 'individual',
            'is_active' => true, 'phone' => '0700002',
        ]);
        Sale::create([
            'invoice_no' => 'INV-A1', 'customer_id' => $a->id,
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PARTIALLY_PAID',
            'grand_total' => 300, 'amount_paid' => 180, 'balance_due' => 120,
            'created_by' => $this->actor->id,
        ]);
        Sale::create([
            'invoice_no' => 'INV-B1', 'customer_id' => $b->id,
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'grand_total' => 100, 'amount_paid' => 100, 'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);
        return [$a, $b];
    }

    // =====================================================================

    public function test_report_kpis_charts_and_credit_analysis(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $res = ToolCatalog::execute('customers_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['total_customers']);
        $this->assertSame(2, $d['active_customers']);
        $this->assertSame(1, $d['business_customers']);
        $this->assertSame(1, $d['individual_customers']);
        $this->assertSame(100.0, (float) $d['total_credit_limit']);
        $this->assertSame(2, $d['total_orders']);
        $this->assertSame(400.0, (float) $d['total_revenue']);
        $this->assertSame(280.0, (float) $d['total_collected']);
        $this->assertSame(120.0, (float) $d['total_outstanding']);
        $this->assertSame(200.0, (float) $d['avg_order_value']);
        $this->assertSame(120.0, (float) $d['credit_utilization_pct']); // 120/100
        $this->assertSame(1, $d['customers_over_credit_limit']);

        // Pies + bars ride along.
        $types = collect($res['table_type_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $types['Business']['value']);
        $this->assertSame(1, $types['Individual']['value']);
        $this->assertSame(2, collect($res['table_status_distribution']['rows'])->keyBy('slice')['Active']['value']);
        $this->assertSame('AARONS CLINIC', $res['table_top_by_revenue']['rows'][0]['slice']);
        $this->assertSame(120.0, (float) $res['table_top_by_outstanding']['rows'][0]['value']);

        // The enriched tables.
        $this->assertSame('AARONS CLINIC', $res['table_top']['rows'][0]['customer']);
        $this->assertSame('over limit', $res['table_credit']['rows'][0]['status']);
    }

    public function test_trend_and_breakdowns(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $trend = ToolCatalog::execute('customers_report_trend', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $this->assertSame(400.0, (float) $trend['table']['rows'][0]['revenue']);

        $top = ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'top_customers'], $actor);
        $row = $top['table']['rows'][0];
        $this->assertSame('AARONS CLINIC', $row['name']);
        $this->assertSame(1, $row['orders']);
        $this->assertSame(300.0, (float) $row['revenue']);
        $this->assertSame(120.0, (float) $row['outstanding']);
        $this->assertSame('120%', $row['util']);

        $byType = ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'type'], $actor);
        $rows = collect($byType['table']['rows'])->keyBy('type');
        $this->assertSame(300.0, (float) $rows['Business']['revenue']);
        $this->assertSame(100.0, (float) $rows['Individual']['avg']);

        $byBranch = ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertSame(2, $byBranch['table']['rows'][0]['count']);

        $credit = ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'credit_analysis'], $actor);
        $this->assertCount(1, $credit['table']['rows']); // only the debtor
        $this->assertSame('over limit', $credit['table']['rows'][0]['status']);

        $bad = ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_search_sort_filters(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $res = ToolCatalog::execute('customers_report_details', [], $actor);
        $this->assertStringContainsString('2 customer', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('code');
        $this->assertSame(300.0, (float) $rows['CU-0001']['revenue']);
        $this->assertSame(120.0, (float) $rows['CU-0001']['outstanding']);
        $this->assertSame(0.0, (float) $rows['CU-0002']['outstanding']);

        // Search across row fields.
        $res = ToolCatalog::execute('customers_report_details', ['search' => '0700002'], $actor);
        $this->assertStringContainsString('1 customer', $res['summary']);
        $this->assertSame('BETTY WALKER', $res['table']['rows'][0]['name']);

        // Type + active + sort.
        $res = ToolCatalog::execute('customers_report_details', ['type' => 'business', 'sort' => 'total_outstanding', 'direction' => 'desc'], $actor);
        $this->assertStringContainsString('1 customer', $res['summary']);
        $this->assertSame('AARONS CLINIC', $res['table']['rows'][0]['name']);

        $bad = ToolCatalog::execute('customers_report_details', ['type' => 'alien'], $actor);
        $this->assertStringContainsString('business or individual', $bad['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $staff = $this->scopedUser($company, ['customers.view']);
        $this->actingAs($staff);
        foreach (['customers_report', 'customers_report_trend', 'customers_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny customers.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'type'], $staff));

        $reporter = $this->scopedUser($company, ['customers.reports']);
        $this->actingAs($reporter);
        foreach (['customers_report', 'customers_report_trend', 'customers_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied customers.reports");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('customers_report_breakdown', ['dimension' => 'type'], $reporter));
    }
}
