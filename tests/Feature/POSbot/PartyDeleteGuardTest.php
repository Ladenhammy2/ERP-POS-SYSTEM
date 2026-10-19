<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Expense;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Deleting a customer/supplier must not silently detach documents —
 * every transaction FK is nullOnDelete, so a delete used to strip the
 * reference in place. Linked parties now get a 422 telling the user to
 * deactivate instead, and the seeded Walk-in customer (the anonymous-
 * sale fold in customer reports) is never deletable.
 */
class PartyDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branch->id);

        return [$admin, $company, $branch];
    }

    private function makeCustomer(Company $company, string $name = 'Customer '): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => $name . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function makeSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    public function test_customer_with_a_sale_cannot_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $customer = $this->makeCustomer($company);

        $sale = Sale::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-10-30',
            'status' => 'COMPLETED',
            'grand_total' => 10,
            'created_by' => $admin->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => Product::create([
                'company_id' => $company->id, 'name' => 'W', 'sku' => 'SKU-' . uniqid(),
                'type' => 'service', 'cost_price' => 1, 'selling_price' => 1,
            ])->id,
            'quantity' => 1,
            'unit_price' => 10,
        ]);

        $response = $this->actingAs($admin)->deleteJson("/api/customers/{$customer->id}");

        $response->assertStatus(422);
        $this->assertStringContainsString('sales', $response->json('message'));
        $this->assertNull($customer->fresh()->deleted_at);
    }

    public function test_customer_with_only_a_trashed_sale_still_cannot_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $customer = $this->makeCustomer($company);

        $sale = Sale::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-10-30',
            'status' => 'COMPLETED',
            'grand_total' => 10,
            'created_by' => $admin->id,
        ]);
        $sale->delete(); // trashed — a restore would resurrect the link

        $this->actingAs($admin)->deleteJson("/api/customers/{$customer->id}")
            ->assertStatus(422);
        $this->assertNull($customer->fresh()->deleted_at);
    }

    public function test_walk_in_customer_cannot_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $walkIn = Customer::create([
            'company_id' => $company->id,
            'name' => 'Walk-in Customer',
            'code' => 'CU-0001',
            'type' => 'individual',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->deleteJson("/api/customers/{$walkIn->id}");

        $response->assertStatus(422);
        $this->assertStringContainsString('Walk-in', $response->json('message'));
        $this->assertNull($walkIn->fresh()->deleted_at);
    }

    public function test_clean_customer_can_still_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $customer = $this->makeCustomer($company);

        $this->actingAs($admin)->deleteJson("/api/customers/{$customer->id}")
            ->assertStatus(200);
        $this->assertNotNull($customer->fresh()->deleted_at);
    }

    public function test_supplier_with_purchase_order_cannot_be_deleted(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $supplier = $this->makeSupplier($company);

        PurchaseOrder::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'po_number' => 'PO-' . uniqid(),
            'order_date' => '2026-10-30',
            'status' => 'ORDERED',
            'grand_total' => 50,
            'created_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->deleteJson("/api/suppliers/{$supplier->id}");

        $response->assertStatus(422);
        $this->assertStringContainsString('purchase orders', $response->json('message'));
        $this->assertNull($supplier->fresh()->deleted_at);
    }

    public function test_supplier_referenced_by_product_cannot_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $supplier = $this->makeSupplier($company);

        Product::create([
            'company_id' => $company->id,
            'supplier_id' => $supplier->id,
            'name' => 'W', 'sku' => 'SKU-' . uniqid(),
            'type' => 'service', 'cost_price' => 1, 'selling_price' => 1,
        ]);

        $this->actingAs($admin)->deleteJson("/api/suppliers/{$supplier->id}")
            ->assertStatus(422);
        $this->assertNull($supplier->fresh()->deleted_at);
    }

    public function test_clean_supplier_can_still_be_deleted(): void
    {
        [$admin, $company] = $this->setupScope();
        $supplier = $this->makeSupplier($company);

        $this->actingAs($admin)->deleteJson("/api/suppliers/{$supplier->id}")
            ->assertStatus(200);
        $this->assertNotNull($supplier->fresh()->deleted_at);
    }
}
