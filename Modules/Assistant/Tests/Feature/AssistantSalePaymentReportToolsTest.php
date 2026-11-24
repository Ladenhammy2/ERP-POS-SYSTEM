<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSalePaymentReportToolsTest extends TestCase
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
     * One COMPLETED sale invoiced 10 days ago for 300, paid 180
     * (120 CASH + 60 BANK_TRANSFER today) → 120 outstanding,
     * PARTIALLY_PAID, debt in the 0-30 aging bucket.
     */
    private function seedPayments(Customer $customer): Sale
    {
        $sale = Sale::create([
            'invoice_no' => 'INV-T1', 'customer_id' => $customer->id,
            'sales_person_id' => $this->actor->id,
            'sale_date' => now()->subDays(10)->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PARTIALLY_PAID',
            'grand_total' => 300, 'amount_paid' => 180, 'balance_due' => 120,
            'created_by' => $this->actor->id,
        ]);
        SalePayment::create([
            'payment_no' => 'SP-001', 'sale_id' => $sale->id,
            'payment_date' => now()->toDateString(), 'amount' => 120,
            'payment_method' => 'CASH', 'reference_no' => 'RCPT-1',
            'created_by' => $this->actor->id, 'collected_by' => $this->actor->id,
        ]);
        SalePayment::create([
            'payment_no' => 'SP-002', 'sale_id' => $sale->id,
            'payment_date' => now()->toDateString(), 'amount' => 60,
            'payment_method' => 'BANK_TRANSFER', 'reference_no' => 'TXN-2',
            'created_by' => $this->actor->id, 'collected_by' => $this->actor->id,
        ]);
        return $sale;
    }

    // =====================================================================

    public function test_summary_payment_kpis_and_receivables_block(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $res = ToolCatalog::execute('sale_payments_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['total_payments']);
        $this->assertSame(180.0, (float) $d['total_collected']);
        $this->assertSame(90.0, (float) $d['avg_payment_value']);
        $this->assertSame(180.0, (float) $d['total_this_month']);
        // Receivables side.
        $this->assertSame(1, $d['total_invoices']);
        $this->assertSame(300.0, (float) $d['total_invoiced']);
        $this->assertSame(120.0, (float) $d['total_outstanding']);
        $this->assertSame(1, $d['partially_paid_count']);
        $this->assertSame(0, $d['unpaid_count']);

        // Method pie + aging + top-owed ride along.
        $pie = collect($res['table_method_distribution']['rows'])->keyBy('slice');
        $this->assertSame(120.0, (float) $pie['cash']['value']);
        $this->assertSame(60.0, (float) $pie['bank transfer']['value']);
        $this->assertSame('AARONS CLINIC', $res['table_top_customers']['rows'][0]['slice']);
        // Aging — sale is 10 days old → 0-30 bucket.
        $aging = collect($res['table_aging']['rows'])->keyBy('slice');
        $this->assertSame(120.0, (float) $aging['0-30 days']['value']);
        $this->assertSame(0.0, (float) $aging['90+ days']['value']);
    }

    public function test_trend_buckets_by_payment_date(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $res = ToolCatalog::execute('sale_payments_trend', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $this->assertSame(180.0, (float) $res['table']['rows'][0]['collected']);
    }

    public function test_breakdowns_cover_every_tab(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $byCustomer = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'customer'], $actor);
        $row = $byCustomer['table']['rows'][0];
        $this->assertSame('AARONS CLINIC', $row['name']);
        $this->assertSame(2, $row['count']);
        $this->assertSame(180.0, (float) $row['paid']);

        $byMethod = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'payment_method'], $actor);
        $rows = collect($byMethod['table']['rows'])->keyBy('method');
        $this->assertSame(120.0, (float) $rows['cash']['amount']);
        $this->assertSame('66.67%', $rows['cash']['share']); // 120/180

        $byPerson = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'sales_person'], $actor);
        $this->assertNotEmpty($byPerson['table']['rows']);
        $this->assertSame(180.0, (float) $byPerson['table']['rows'][0]['collected']);

        $byBranch = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertNotEmpty($byBranch['table']['rows']);

        $bad = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_outstanding_lists_open_invoices_with_aging(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $res = ToolCatalog::execute('sale_payments_outstanding', [], $actor);
        $row = $res['table']['rows'][0];
        $this->assertSame('INV-T1', $row['invoice']);
        $this->assertSame('AARONS CLINIC', $row['customer']);
        $this->assertSame(300.0, (float) $row['total']);
        $this->assertSame(120.0, (float) $row['due']);
        $this->assertSame('partially paid', $row['status']);
        $this->assertSame('0-30', $row['bucket']);
        $this->assertSame(10, $row['days']);
        $this->assertStringContainsString('120.00', $res['summary']);
    }

    public function test_details_grid_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $res = ToolCatalog::execute('sale_payments_details', [], $actor);
        $this->assertStringContainsString('2 payment', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('no');
        $this->assertSame('INV-T1', $rows['SP-001']['invoice']);
        $this->assertSame('AARONS CLINIC', $rows['SP-001']['customer']);
        $this->assertSame('RCPT-1', $rows['SP-001']['ref']);
        $this->assertSame('bank transfer', $rows['SP-002']['method']);

        // Method + customer filters resolve.
        $res = ToolCatalog::execute('sale_payments_details', ['payment_method' => 'bank', 'customer' => 'AARONS'], $actor);
        $this->assertStringContainsString('1 payment', $res['summary']);
        $this->assertSame('SP-002', $res['table']['rows'][0]['no']);

        // Bad filters fail early.
        $res = ToolCatalog::execute('sale_payments_details', ['payment_method' => 'bitcoin'], $actor);
        $this->assertStringContainsString('Payment method', $res['summary']);
        $res = ToolCatalog::execute('sale_payments_report', ['customer' => 'nobody'], $actor);
        $this->assertStringContainsString('No customer matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedPayments($customer);

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        foreach (['sale_payments_report', 'sale_payments_trend', 'sale_payments_outstanding', 'sale_payments_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny sales.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'customer'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.sale_payment']);
        $this->actingAs($reporter);
        foreach (['sale_payments_report', 'sale_payments_trend', 'sale_payments_outstanding', 'sale_payments_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.sale_payment");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'customer'], $reporter));
    }
}
