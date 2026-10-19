<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class AgeingReportTest extends TestCase
{
    use RefreshDatabase;

    private const AS_OF = '2026-09-21';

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

    private function customer(Company $company, string $name = 'Acme Corp'): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => $name,
            'code' => 'CUST-' . uniqid(),
        ]);
    }

    private function supplier(Company $company, string $name = 'Global Supplies'): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => $name,
            'code' => 'SUP-' . uniqid(),
        ]);
    }

    private function sale(Company $company, array $attrs = []): Sale
    {
        return Sale::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-08-01',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
        ], $attrs));
    }

    private function purchaseOrder(Company $company, Supplier $supplier, array $attrs = []): PurchaseOrder
    {
        return PurchaseOrder::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED',
            'order_date' => '2026-08-01',
            'grand_total' => 100,
            'payment_status' => 'UNPAID',
            'total_paid' => 0,
            'balance_due' => 100,
        ], $attrs));
    }

    /** received_qty drives the received_grand_total used for AP balances. */
    private function poItem(PurchaseOrder $po, Company $company, float $ordered, float $received, float $lineTotal): void
    {
        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Item ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'track_stock' => false,
        ]);

        DB::table('purchase_order_items')->insert([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => $ordered,
            'received_qty' => $received,
            'unit_cost' => $ordered > 0 ? $lineTotal / $ordered : 0,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_cost' => $lineTotal,
            'line_total' => $lineTotal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ── AR ───────────────────────────────────────────────────────────────

    public function test_receivable_summary_buckets_outstanding_by_age(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        // Due in future → current (not yet due)
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-09-30', 'balance_due' => 10]);
        // 30 days overdue → 1–30 bucket
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-08-22', 'balance_due' => 20]);
        // 60 days overdue → 31–60
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-07-23', 'balance_due' => 30]);
        // 90 days overdue → 61–90
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-06-23', 'balance_due' => 40]);
        // 100 days overdue → 90+
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-06-13', 'balance_due' => 50]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=summary');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('contact_id', $customer->id);
        $this->assertNotNull($row);
        $this->assertEquals(10.0, $row['buckets']['current']);
        $this->assertEquals(20.0, $row['buckets']['range_0']);
        $this->assertEquals(30.0, $row['buckets']['range_1']);
        $this->assertEquals(40.0, $row['buckets']['range_2']);
        $this->assertEquals(50.0, $row['buckets']['over']);
        $this->assertEquals(150.0, $row['total_due']);
        $this->assertEquals(150.0, $res->json('totals.total_due'));
    }

    public function test_receivable_details_returns_rows_with_age_and_bucket(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        $sale = $this->sale($company, [
            'customer_id' => $customer->id,
            'due_date' => '2026-08-22', // 30 days overdue
            'grand_total' => 200,
            'amount_paid' => 50,
            'balance_due' => 150,
            'payment_status' => 'PARTIALLY_PAID',
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=details');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $sale->invoice_no);
        $this->assertNotNull($row);
        $this->assertEquals(30, $row['days_overdue']);
        $this->assertEquals('range_0', $row['bucket']);
        $this->assertEquals('1 – 30 Days', $row['bucket_label']);
        $this->assertEquals(200.0, $row['amount']);
        $this->assertEquals(50.0, $row['paid']);
        $this->assertEquals(150.0, $row['balance']);
        $this->assertEquals(150.0, $res->json('totals.balance'));
    }

    public function test_receivable_excludes_paid_cancelled_and_draft_sales(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        $this->sale($company, ['customer_id' => $customer->id, 'payment_status' => 'PAID', 'balance_due' => 0]);
        $this->sale($company, ['customer_id' => $customer->id, 'status' => 'CANCELLED']);
        $this->sale($company, ['customer_id' => $customer->id, 'status' => 'DRAFT']);
        $this->sale($company, ['customer_id' => $customer->id, 'balance_due' => 0]); // zero balance

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF);

        $res->assertOk();
        $this->assertCount(0, $res->json('data'));
    }

    public function test_receivable_groups_walk_in_sales_without_customer(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->sale($company, ['customer_id' => null, 'due_date' => '2026-08-22', 'balance_due' => 75]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF);

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('contact_id', 0);
        $this->assertNotNull($row);
        $this->assertEquals('Walk-in Customer', $row['contact_name']);
        $this->assertEquals(75.0, $row['total_due']);
    }

    public function test_receivable_falls_back_to_sale_date_when_no_due_date(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        // No due_date → due on sale_date; sale on 2026-08-22 → 30 days overdue
        $sale = $this->sale($company, [
            'customer_id' => $customer->id,
            'sale_date' => '2026-08-22',
            'due_date' => null,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=details');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $sale->invoice_no);
        $this->assertEquals('2026-08-22', $row['due_date']);
        $this->assertEquals(30, $row['days_overdue']);
    }

    public function test_receivable_filters_by_contact(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->customer($company, 'Alpha');
        $b = $this->customer($company, 'Beta');

        $this->sale($company, ['customer_id' => $a->id, 'balance_due' => 10]);
        $this->sale($company, ['customer_id' => $b->id, 'balance_due' => 20]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&contact_id=' . $a->id);

        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals('Alpha', $res->json('data.0.contact_name'));
    }

    // ── AP ───────────────────────────────────────────────────────────────

    public function test_payable_summary_uses_received_balance_not_full_po_total(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->supplier($company);

        // PO for 100, only half received → payable = 50 (received value)
        $po = $this->purchaseOrder($company, $supplier, [
            'grand_total' => 100,
            'due_date' => '2026-08-22', // 30 days overdue
        ]);
        $this->poItem($po, $company, ordered: 10, received: 5, lineTotal: 100);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-payable?as_of=' . self::AS_OF . '&view=details');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $po->po_number);
        $this->assertNotNull($row);
        $this->assertEquals(50.0, $row['amount']);   // received value, not 100
        $this->assertEquals(50.0, $row['balance']);
        $this->assertEquals('range_0', $row['bucket']);
    }

    public function test_payable_nets_payments_against_received_value(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->supplier($company);

        $po = $this->purchaseOrder($company, $supplier, [
            'grand_total' => 200,
            'total_paid' => 60,
            'payment_status' => 'PARTIALLY_PAID',
            'balance_due' => 140,
            'due_date' => '2026-07-23', // 60 days overdue
        ]);
        $this->poItem($po, $company, ordered: 4, received: 4, lineTotal: 200);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-payable?as_of=' . self::AS_OF . '&view=details');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $po->po_number);
        $this->assertEquals(200.0, $row['amount']);
        $this->assertEquals(60.0, $row['paid']);
        $this->assertEquals(140.0, $row['balance']);
        $this->assertEquals('range_1', $row['bucket']); // 31–60
    }

    public function test_payable_excludes_unreceived_and_fully_paid_pos(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->supplier($company);

        // Unreceived — not yet payable
        $pending = $this->purchaseOrder($company, $supplier, ['status' => 'ORDERED']);
        $this->poItem($pending, $company, ordered: 5, received: 0, lineTotal: 100);

        // Fully paid against received value
        $paid = $this->purchaseOrder($company, $supplier, [
            'status' => 'FULLY_RECEIVED',
            'grand_total' => 100,
            'total_paid' => 100,
            'payment_status' => 'PAID',
            'balance_due' => 0,
        ]);
        $this->poItem($paid, $company, ordered: 5, received: 5, lineTotal: 100);

        // Cancelled
        $this->purchaseOrder($company, $supplier, ['status' => 'CANCELLED']);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-payable?as_of=' . self::AS_OF);

        $res->assertOk();
        $this->assertCount(0, $res->json('data'));
    }

    public function test_payable_falls_back_to_order_date_when_no_due_date(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->supplier($company);

        $po = $this->purchaseOrder($company, $supplier, [
            'order_date' => '2026-06-13', // 100 days overdue
            'due_date' => null,
        ]);
        $this->poItem($po, $company, ordered: 2, received: 2, lineTotal: 100);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-payable?as_of=' . self::AS_OF . '&view=details');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $po->po_number);
        $this->assertEquals('2026-06-13', $row['due_date']);
        $this->assertEquals(100, $row['days_overdue']);
        $this->assertEquals('over', $row['bucket']);
        $this->assertEquals('> 90 Days', $row['bucket_label']);
    }

    // ── shared behaviour ─────────────────────────────────────────────────

    public function test_reports_are_company_scoped(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);
        $this->sale($company, ['customer_id' => $customer->id, 'balance_due' => 100]);

        // Another company's data must not leak in.
        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $otherCustomer = Customer::create(['company_id' => $otherCompany->id, 'branch_id' => null, 'name' => 'Other Cust', 'code' => 'OC-1']);
        Sale::create([
            'company_id' => $otherCompany->id,
            'branch_id' => null,
            'invoice_no' => 'INV-OTHER-1',
            'customer_id' => $otherCustomer->id,
            'sale_date' => '2026-08-01',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 999,
            'amount_paid' => 0,
            'balance_due' => 999,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF);

        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals($customer->id, $res->json('data.0.contact_id'));
        $this->assertEquals(100.0, $res->json('totals.total_due'));
    }

    public function test_summary_totals_match_detail_rows(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-08-22', 'balance_due' => 60]);
        $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-06-13', 'balance_due' => 40]);

        $summary = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=summary');
        $details = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=details');

        $this->assertEquals(
            $summary->json('totals.total_due'),
            $details->json('totals.balance')
        );
        $this->assertCount(2, $details->json('data'));
    }

    public function test_custom_bucket_days_rebuckets_rows(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $customer = $this->customer($company);

        // 30 days overdue with bucket_days=15 → third range (31–45)
        $sale = $this->sale($company, ['customer_id' => $customer->id, 'due_date' => '2026-08-22', 'balance_due' => 100]);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/reports/ageing-receivable?as_of=' . self::AS_OF . '&view=details&bucket_days=15');

        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('ref', $sale->invoice_no);
        $this->assertEquals('range_1', $row['bucket']);
        $this->assertEquals('16 – 30 Days', $row['bucket_label']);
        $this->assertEquals('> 45 Days', collect($res->json('buckets'))->firstWhere('key', 'over')['label']);
    }
}
