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

class AssistantCustomerToolsTest extends TestCase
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

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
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

    /** A completed sale + payment so ledger/transactions have real rows. */
    private function tradedWith(Customer $customer, User $actor): Sale
    {
        $sale = Sale::create([
            'invoice_no' => 'INV-' . uniqid(), 'customer_id' => $customer->id,
            'sale_date' => '2026-11-01', 'status' => 'COMPLETED', 'payment_status' => 'PARTIAL',
            'grand_total' => 500, 'amount_paid' => 200, 'balance_due' => 300,
            'created_by' => $actor->id,
        ]);
        SalePayment::create([
            'payment_no' => 'PAY-' . uniqid(), 'sale_id' => $sale->id,
            'payment_date' => '2026-11-05', 'amount' => 200, 'payment_method' => 'CASH',
            'created_by' => $actor->id,
        ]);
        return $sale;
    }

    // =====================================================================

    public function test_create_list_get_full_detail(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('create_customer', [
            'name' => 'AARONS CLINIC', 'type' => 'business',
            'email' => 'accounts@aarons.test', 'phone' => '+254700',
            'city' => 'Nairobi', 'payment_terms' => 'Net 30',
            'credit_limit' => 5000, 'opening_balance' => 1200, 'tax_number' => 'TAX-7',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, Customer::count());

        $done = ToolCatalog::execute('create_customer', [
            'name' => 'AARONS CLINIC', 'type' => 'business',
            'email' => 'accounts@aarons.test', 'phone' => '+254700',
            'city' => 'Nairobi', 'payment_terms' => 'Net 30',
            'credit_limit' => 5000, 'opening_balance' => 1200, 'tax_number' => 'TAX-7',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Created customer AARONS', $done['summary'], json_encode($done));
        $customer = Customer::firstOrFail();
        $this->assertMatchesRegularExpression('/^CU-/', $customer->code);
        $this->assertSame('business', $customer->type);
        $this->assertSame(5000.0, (float) $customer->credit_limit);

        $list = ToolCatalog::execute('list_customers', ['search' => 'AARONS'], $actor);
        $this->assertStringContainsString('1 customer', $list['summary'], json_encode($list));

        $get = ToolCatalog::execute('get_customer', ['customer' => 'AARONS'], $actor);
        $this->assertStringContainsString('AARONS', $get['summary']);
        $fields = collect($get['table']['rows'])->keyBy('field');
        $this->assertSame('Net 30', $fields['Payment terms']['value']);
        $this->assertSame('TAX-7', $fields['Tax number']['value']);
        $this->assertSame(1200.0, (float) $get['data']['money']['total_outstanding']); // opening balance
        $this->assertSame(5000.0, (float) $get['data']['money']['credit_limit']);
    }

    public function test_update_merges_and_deactivation_keeps_history_readable(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_customer', [
            'name' => 'City Pharmacy', 'type' => 'business', 'phone' => '111', 'credit_limit' => 1000,
        ], $actor);
        $customer = Customer::firstOrFail();

        $done = $this->confirm('update_customer', [
            'customer' => 'City Pharmacy', 'phone' => '222', 'credit_limit' => 2500,
        ], $actor);
        $this->assertStringContainsString('Updated City Pharmacy', $done['summary'], json_encode($done));
        $customer = $customer->fresh();
        $this->assertSame('222', $customer->phone);
        $this->assertSame(2500.0, (float) $customer->credit_limit);
        $this->assertSame('City Pharmacy', $customer->name); // untouched

        $done = $this->confirm('update_customer', ['customer' => 'City Pharmacy', 'active' => false], $actor);
        $this->assertStringContainsString('deactivated', $done['summary'], json_encode($done));
        $get = ToolCatalog::execute('get_customer', ['customer' => 'City Pharmacy'], $actor);
        $this->assertStringContainsString('deactivated', $get['summary'], json_encode($get));
    }

    public function test_delete_unused_customer_and_usage_checked_refusal(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_customer', ['name' => 'One-Off Buyer'], $actor);
        $free = Customer::firstOrFail();

        $done = $this->confirm('delete_customer', ['customer' => 'One-Off'], $actor);
        $this->assertStringContainsString('Deleted One-Off', $done['summary'], json_encode($done));
        $this->assertSoftDeleted('customers', ['id' => $free->id]);

        // Referenced by a sale → refused, blocker named.
        $this->confirm('create_customer', ['name' => 'Linked Buyer'], $actor);
        $linked = Customer::where('name', 'Linked Buyer')->firstOrFail();
        $this->tradedWith($linked, $actor);
        $res = ToolCatalog::execute('delete_customer', ['customer' => 'Linked'], $actor);
        $this->assertStringContainsString("can't be deleted", $res['summary'], json_encode($res));
        $this->assertStringContainsString('sales', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_walk_in_customer_can_never_be_deleted(): void
    {
        [$actor] = $this->context();
        $walkin = Customer::create([
            'name' => 'Walk-in Customer', 'code' => 'CU-WALKIN', 'is_active' => true,
        ]);
        $res = ToolCatalog::execute('delete_customer', ['customer' => 'walk'], $actor);
        $this->assertStringContainsString('can never be deleted', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_ledger_transactions_and_report_are_rich(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_customer', ['name' => 'AARONS CLINIC'], $actor);
        $customer = Customer::firstOrFail();
        $this->tradedWith($customer, $actor);

        $ledger = ToolCatalog::execute('customer_statement', ['customer' => 'AARONS'], $actor);
        $this->assertStringContainsString('CLOSING BALANCE', $ledger['summary'], json_encode($ledger));
        $this->assertSame(500.0, (float) $ledger['data']['total_debit']);
        $this->assertSame(200.0, (float) $ledger['data']['total_credit']);

        $tx = ToolCatalog::execute('customer_transactions', ['customer' => 'AARONS'], $actor);
        $this->assertStringContainsString('1 sale', $tx['summary'], json_encode($tx));
        $this->assertStringContainsString('1 payment', $tx['summary']);
        $this->assertSame(300.0, collect($tx['table_sales']['rows'])->first()['due']);
        $this->assertSame(200.0, collect($tx['table_payments']['rows'])->first()['amount']);

        $report = ToolCatalog::execute('customers_report', [], $actor);
        $this->assertStringContainsString('customer', $report['summary'], json_encode($report));
        $this->assertSame(500.0, (float) $report['data']['total_revenue']);
        $this->assertSame(300.0, (float) $report['data']['total_outstanding']);
    }

    public function test_resolution_ambiguous_and_missing(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_customer', ['name' => 'Clinic One'], $actor);
        $this->confirm('create_customer', ['name' => 'Clinic Two'], $actor);

        $miss = ToolCatalog::execute('get_customer', ['customer' => 'nonexistent'], $actor);
        $this->assertStringContainsString('No customer matching', $miss['summary']);

        $amb = ToolCatalog::execute('get_customer', ['customer' => 'Clinic'], $actor);
        $this->assertStringContainsString('Several customers match', $amb['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->confirm('create_customer', ['name' => 'AARONS'], $actor);

        $viewer = $this->scopedUser($company, ['customers.view']);
        $this->actingAs($viewer);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_customers', [], $viewer));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('get_customer', ['customer' => 'AARONS'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('customer_statement', ['customer' => 'AARONS'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('customers_report', [], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_customer', ['name' => 'X'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_customer', ['customer' => 'AARONS', 'phone' => '9'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_customer', ['customer' => 'AARONS'], $viewer));
    }

    public function test_pending_replays_verbatim_arguments(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('create_customer', [
            'name' => 'Pending Clinic', 'phone' => '555',
        ], $actor);
        $pending = ToolCatalog::pendingCustomerConfirmation($actor);
        $this->assertSame('create_customer', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
        $this->assertSame('Pending Clinic', $pending['arguments']['name']);
        $this->assertSame('555', $pending['arguments']['phone']);
    }

    public function test_invalid_input_fails_before_preview(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('create_customer', ['name' => 'Bad Co', 'email' => 'nope'], $actor);
        $this->assertStringContainsString('email', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        $res = ToolCatalog::execute('create_customer', ['name' => 'Bad Co', 'type' => 'alien'], $actor);
        $this->assertStringContainsString('individual or business', $res['summary']);
        $this->assertSame(0, Customer::count());
    }
}
