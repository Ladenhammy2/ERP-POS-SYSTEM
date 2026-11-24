<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\TaxRate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantTaxReportToolsTest extends TestCase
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
     * One COMPLETED taxed sale — item tax 16 under VAT 16% + order-level
     * tax 4 under the same rate (output 20 total) — plus one
     * FULLY_RECEIVED taxed PO — item tax 8 + order-level tax 2
     * (input 10 total). Expected: output 20, input 10, net payable 10.
     * A DRAFT sale (99) and an ORDERED PO (77) must be invisible.
     */
    private function seedTaxedDocuments(TaxRate $rate, Product $product, Supplier $supplier): array
    {
        $sale = Sale::create([
            'invoice_no' => 'INV-T1', 'branch_id' => null,
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'gross_subtotal' => 100, 'net_subtotal' => 100,
            'tax_total' => 16, 'order_tax_rate_id' => $rate->id, 'order_tax_amount' => 4,
            'grand_total' => 120, 'amount_paid' => 120, 'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);
        $saleItem = SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 100,
            'tax_rate' => 16, 'tax_rate_id' => $rate->id, 'tax_amount' => 16,
            'net_base' => 100, 'line_total' => 116,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-T1', 'supplier_id' => $supplier->id, 'branch_id' => null,
            'order_date' => now()->toDateString(), 'status' => 'FULLY_RECEIVED',
            'gross_subtotal' => 50, 'net_subtotal' => 50,
            'tax_total' => 8, 'order_tax_rate_id' => $rate->id, 'order_tax_amount' => 2,
            'grand_total' => 60, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id,
            'ordered_qty' => 1, 'received_qty' => 1, 'unit_cost' => 50,
            'tax_rate' => 16, 'tax_rate_id' => $rate->id, 'tax_amount' => 8,
            'net_cost' => 50, 'line_total' => 58,
        ]);

        // Invisible to the report: a draft sale and an unreceived PO.
        $draft = Sale::create([
            'invoice_no' => 'DRAFT-T1', 'branch_id' => null,
            'sale_date' => now()->toDateString(), 'status' => 'DRAFT',
            'tax_total' => 99, 'grand_total' => 99,
            'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $draft->id, 'product_id' => $product->id,
            'quantity' => 1, 'unit_price' => 99, 'tax_rate_id' => $rate->id, 'tax_amount' => 99,
            'net_base' => 99, 'line_total' => 198,
        ]);
        $ordered = PurchaseOrder::create([
            'po_number' => 'PO-T2', 'supplier_id' => $supplier->id, 'branch_id' => null,
            'order_date' => now()->toDateString(), 'status' => 'ORDERED',
            'tax_total' => 77, 'grand_total' => 77,
            'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $ordered->id, 'product_id' => $product->id,
            'ordered_qty' => 1, 'unit_cost' => 77, 'tax_rate_id' => $rate->id, 'tax_amount' => 77,
            'net_cost' => 77, 'line_total' => 154,
        ]);

        return [$sale, $saleItem, $po];
    }

    // =====================================================================

    public function test_output_input_and_net_payable_math(): void
    {
        [$actor, $company] = $this->context();
        $rate = TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedTaxedDocuments($rate, $product, $supplier);

        $res = ToolCatalog::execute('tax_report', [], $actor);
        $s = $res['data']['summary'];

        $this->assertSame(16.0, (float) $s['output_item_tax']);
        $this->assertSame(4.0, (float) $s['output_order_tax']);
        $this->assertSame(0.0, (float) $s['returned_tax']);
        $this->assertSame(20.0, (float) $s['output_tax']);
        $this->assertSame(8.0, (float) $s['input_item_tax']);
        $this->assertSame(2.0, (float) $s['input_order_tax']);
        $this->assertSame(10.0, (float) $s['input_tax']);
        $this->assertSame(10.0, (float) $s['net_payable']);
        $this->assertSame(1, $s['sales_count']);
        $this->assertSame(1, $s['purchase_count']);

        // Per-rate breakdown — everything under VAT 16%.
        $row = $res['table_by_rate']['rows'][0];
        $this->assertSame('VAT 16%', $row['rate_name']);
        $this->assertSame('16%', $row['rate']);
        $this->assertSame(20.0, (float) $row['output']);
        $this->assertSame(10.0, (float) $row['input']);
        $this->assertSame(10.0, (float) $row['net']);

        $this->assertStringContainsString('net payable 10.00', $res['summary']);
    }

    public function test_completed_return_reduces_output_tax(): void
    {
        [$actor, $company] = $this->context();
        $rate = TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        [$sale, $saleItem] = $this->seedTaxedDocuments($rate, $product, $supplier);

        // COMPLETED return of 5 tax against the sale → output drops to 15.
        $return = SalesReturn::create([
            'return_number' => 'RET-T1', 'original_sale_id' => $sale->id,
            'return_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'tax_total' => 5, 'return_total' => 30, 'branch_id' => null,
            'created_by' => $this->actor->id,
        ]);
        SalesReturnItem::create([
            'sales_return_id' => $return->id, 'original_sale_item_id' => $saleItem->id,
            'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 30,
            'tax_rate_id' => $rate->id, 'tax_amount' => 5,
            'net_base' => 25, 'line_total' => 30,
        ]);

        $res = ToolCatalog::execute('tax_report', [], $actor);
        $s = $res['data']['summary'];
        $this->assertSame(5.0, (float) $s['returned_tax']);
        $this->assertSame(15.0, (float) $s['output_tax']);   // 16 + 4 − 5
        $this->assertSame(5.0, (float) $s['net_payable']);   // 15 − 10

        $row = $res['table_by_rate']['rows'][0];
        $this->assertSame(15.0, (float) $row['output']);
        $this->assertSame(5.0, (float) $row['net']);
    }

    public function test_date_range_and_location_filters(): void
    {
        [$actor, $company] = $this->context();
        $rate = TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedTaxedDocuments($rate, $product, $supplier);

        // A range that ends yesterday excludes today's documents.
        $res = ToolCatalog::execute('tax_report', [
            'date_from' => now()->subDays(10)->toDateString(),
            'date_to' => now()->subDay()->toDateString(),
        ], $actor);
        $this->assertSame(0.0, (float) $res['data']['summary']['output_tax']);
        $this->assertSame(0.0, (float) $res['data']['summary']['input_tax']);
        $this->assertSame(0.0, (float) $res['data']['summary']['net_payable']);

        // Branch-scoped sale — only the branch's tax lands under that location.
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'BR-DT', 'is_active' => true]);
        Sale::create([
            'invoice_no' => 'INV-B1', 'branch_id' => $branch->id,
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'tax_total' => 6, 'grand_total' => 40,
            'created_by' => $this->actor->id,
        ]);

        $res = ToolCatalog::execute('tax_report', ['location' => 'Downtown'], $actor);
        $this->assertSame(6.0, (float) $res['data']['summary']['output_tax']);
        $this->assertSame(0.0, (float) $res['data']['summary']['input_tax']); // PO sits at head office
        $this->assertSame(1, $res['data']['summary']['sales_count']);

        // "head office" = the NULL-branch (company-level) drawer/documents.
        $res = ToolCatalog::execute('tax_report', ['location' => 'head office'], $actor);
        $this->assertSame(20.0, (float) $res['data']['summary']['output_tax']);
        $this->assertSame(10.0, (float) $res['data']['summary']['input_tax']);

        // Unresolvable location fails early with a friendly summary.
        $res = ToolCatalog::execute('tax_report', ['location' => 'nowhere'], $actor);
        $this->assertStringContainsString('No active location matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $rate = TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedTaxedDocuments($rate, $product, $supplier);

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        $this->assertArrayHasKey('error', ToolCatalog::execute('tax_report', [], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.tax']);
        $this->actingAs($reporter);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('tax_report', [], $reporter));
    }
}
