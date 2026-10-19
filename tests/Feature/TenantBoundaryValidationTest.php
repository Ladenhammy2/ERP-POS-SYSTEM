<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cross-tenant validation boundaries — user-supplied foreign keys must
 * resolve inside the session company or fail (422 validation / 404),
 * never validate against another tenant's rows.
 */
class TenantBoundaryValidationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Company'): Company
    {
        return Company::create([
            'name' => $name,
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create([
            'company_id' => $company->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function makeCompanyUser(Company $company, array $branches = []): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }
        return $user;
    }

    private function makeForeignCustomer(Company $company): Customer
    {
        return Customer::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Foreign Customer',
            'code' => 'FC-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function makeForeignSupplier(Company $company): Supplier
    {
        return Supplier::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Foreign Supplier',
            'code' => 'FS-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function makeForeignProduct(Company $company): Product
    {
        return Product::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Foreign Product',
            'sku' => 'FP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------
    // customerProductPrice — was a read leak: foreign customer_id returned
    // that tenant's price history, invoice numbers and sale dates.
    // ------------------------------------------------------------------

    public function test_customer_price_history_rejects_foreign_customer(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $foreignCustomer = $this->makeForeignCustomer($companyB);

        $user = $this->makeCompanyUser($companyA);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->getJson("/api/sales/customer-product-price?customer_id={$foreignCustomer->id}&product_ids=1")
            ->assertStatus(422);
    }

    public function test_customer_price_history_accepts_own_customer(): void
    {
        $company = $this->makeCompany();
        $customer = $this->makeForeignCustomer($company); // same company

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson("/api/sales/customer-product-price?customer_id={$customer->id}&product_ids=1")
            ->assertOk();
    }

    // ------------------------------------------------------------------
    // supplierProductPrice — same leak class on the purchase side.
    // ------------------------------------------------------------------

    public function test_supplier_product_price_rejects_foreign_supplier(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $foreignSupplier = $this->makeForeignSupplier($companyB);

        $user = $this->makeCompanyUser($companyA);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->getJson("/api/purchase-orders/supplier-product-price?supplier_id={$foreignSupplier->id}&product_ids=1")
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // OpeningStockController — branch_id/product_id were stored raw onto
    // batches, stock movements and master stock.
    // ------------------------------------------------------------------

    public function test_opening_stock_rejects_foreign_branch(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $foreignBranch = $this->makeBranch($companyB, 'Foreign Branch');
        $product = $this->makeForeignProduct($companyA);

        $user = $this->makeCompanyUser($companyA);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson('/api/opening-stock', [
                'branch_id' => $foreignBranch->id,
                'product_id' => $product->id,
                'entry_date' => now()->toDateString(),
                'status' => 'draft',
                'items' => [['quantity' => 5, 'unit_cost' => 10]],
            ])
            ->assertStatus(422);
    }

    public function test_opening_stock_rejects_foreign_product(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $branch = $this->makeBranch($companyA, 'Main');
        $foreignProduct = $this->makeForeignProduct($companyB);

        $user = $this->makeCompanyUser($companyA);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson('/api/opening-stock', [
                'branch_id' => $branch->id,
                'product_id' => $foreignProduct->id,
                'entry_date' => now()->toDateString(),
                'status' => 'draft',
                'items' => [['quantity' => 5, 'unit_cost' => 10]],
            ])
            ->assertStatus(422);
    }

    public function test_opening_stock_requires_branch_for_restricted_user(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $product = $this->makeForeignProduct($company);

        // Two-branch restricted user — no auto-pin, must pick a location.
        $user = $this->makeCompanyUser($company, [$branchA, $branchB]);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/opening-stock', [
                'product_id' => $product->id,
                'entry_date' => now()->toDateString(),
                'status' => 'draft',
                'items' => [['quantity' => 5, 'unit_cost' => 10]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('branch_required', true);
    }

    public function test_opening_stock_posts_for_company_user(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeForeignProduct($company);

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson('/api/opening-stock', [
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'entry_date' => now()->toDateString(),
                'status' => 'draft',
                'items' => [['quantity' => 5, 'unit_cost' => 10]],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('opening_stock_headers', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
        ]);
    }

    // ------------------------------------------------------------------
    // TrashController — no session company previously skipped the check.
    // ------------------------------------------------------------------

    public function test_trash_restore_fails_without_company_context(): void
    {
        $company = $this->makeCompany();
        $customer = $this->makeForeignCustomer($company);
        $customer->delete();

        // User with NO company membership — EnforceUserScope cannot
        // auto-pin one, so session company stays empty and the
        // controller must fail closed instead of restoring.
        $user = User::factory()->create(['role' => 'cashier']);

        $res = $this->actingAs($user)
            ->postJson("/api/trash/customers/{$customer->id}/restore");

        // Permission middleware may 403 first; the invariant is the
        // record is never restored without a verified company context.
        $this->assertContains($res->status(), [403, 404]);
        $this->assertNotNull($customer->fresh()->deleted_at);
    }

    public function test_trash_restore_rejects_other_company_record(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $foreign = $this->makeForeignCustomer($companyB);
        $foreign->delete();

        $user = $this->makeCompanyUser($companyA);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson("/api/trash/customers/{$foreign->id}/restore")
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Payslip — employee_id / payroll_period_id were unscoped.
    // ------------------------------------------------------------------

    public function test_payslip_rejects_foreign_employee(): void
    {
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');

        $foreignEmployee = \App\Models\HRMbot\Employee::withoutGlobalScopes()->create([
            'company_id' => $companyB->id,
            'employee_number' => 'FE-' . uniqid(),
            'first_name' => 'Foreign',
            'last_name' => 'Employee',
            'email' => 'fe-' . uniqid() . '@test.local',
            'job_title' => 'Clerk',
            'salary_1' => 0,
            'currency_1' => 'USD',
            'status' => 'active',
        ]);

        $user = $this->makeCompanyUser($companyA);

        $period = \App\Models\HRMbot\PayrollPeriod::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'name' => 'P-' . uniqid(),
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ]);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $companyA->id])
            ->postJson('/api/payslips', [
                'employee_id' => $foreignEmployee->id,
                'payroll_period_id' => $period->id,
                'basic_salary' => 1000,
                'currency_code' => 'USD',
                'payment_method' => 'cash',
                'status' => 'draft',
                'pay_date' => now()->toDateString(),
            ])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Batch ↔ product/location mismatch — a sale may only deduct a batch
    // that belongs to the item's product at the sale's location.
    // ------------------------------------------------------------------

    private function makeProduct(Company $company, array $attrs = []): Product
    {
        return Product::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Product ' . uniqid(),
            'sku' => 'P-' . uniqid(),
            'selling_price' => 10,
            'cost_price' => 5,
            'track_stock' => true,
            'is_active' => true,
            ...$attrs,
        ]);
    }

    private function makeBatch(Company $company, ?Branch $branch, Product $product, float $qty = 100): \App\Models\POSbot\ProductBatch
    {
        return \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'product_id' => $product->id,
            'batch_number' => 'B-' . uniqid(),
            'initial_quantity' => $qty,
            'current_quantity' => $qty,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
    }

    private function makeStock(Company $company, ?Branch $branch, Product $product, float $qty = 100): void
    {
        \App\Models\POSbot\MasterProductStock::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'product_id' => $product->id,
            'quantity' => $qty,
            'reserved_quantity' => 0,
            'available_quantity' => $qty,
        ]);
    }

    private function salePayload(Product $product, ?int $batchId = null): array
    {
        return [
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => $batchId,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ];
    }

    public function test_sale_rejects_batch_of_another_product(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeProduct($company);
        $otherProduct = $this->makeProduct($company);
        $foreignBatch = $this->makeBatch($company, $branch, $otherProduct);
        $this->makeStock($company, $branch, $product);

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branch->id])
            ->postJson('/api/sales', $this->salePayload($product, $foreignBatch->id))
            ->assertStatus(422);

        // Foreign product's batch untouched.
        $this->assertSame(100.0, (float) $foreignBatch->fresh()->current_quantity);
    }

    public function test_sale_rejects_batch_of_another_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $product = $this->makeProduct($company);
        $branchBBatch = $this->makeBatch($company, $branchB, $product);
        $this->makeStock($company, $branchA, $product);

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/sales', $this->salePayload($product, $branchBBatch->id))
            ->assertStatus(422);
    }

    public function test_draft_completion_fefo_never_picks_other_branch_batch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $product = $this->makeProduct($company);

        // Stock only exists at branch B — its batch must not be used by a
        // sale completing at branch A.
        $batchB = $this->makeBatch($company, $branchB, $product);
        $this->makeStock($company, $branchA, $product);

        $sale = \App\Models\POSbot\Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'invoice_no' => 'DR-' . uniqid(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'gross_subtotal' => 10,
            'grand_total' => 10,
        ]);
        \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'line_total' => 10,
        ]);

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/sales/{$sale->id}/complete")
            ->assertOk();

        // No batch was assigned — branch B's batch is untouched.
        $this->assertNull($sale->items()->first()->batch_id);
        $this->assertSame(100.0, (float) $batchB->fresh()->current_quantity);
    }

    // ------------------------------------------------------------------
    // Expiry policy — expired stock never leaves the building.
    // ------------------------------------------------------------------

    public function test_sale_rejects_expired_batch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeProduct($company, ['lot_batch_tracking' => true]);
        $expiredBatch = \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'EXP-' . uniqid(),
            'expiry_date' => now()->subDays(5)->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $this->makeStock($company, $branch, $product);

        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branch->id])
            ->postJson('/api/sales', $this->salePayload($product, $expiredBatch->id))
            ->assertStatus(422);

        $this->assertSame(100.0, (float) $expiredBatch->fresh()->current_quantity);
    }

    private function makeDraftSale(Company $company, Branch $branch, Product $product, ?int $batchId = null): \App\Models\POSbot\Sale
    {
        $sale = \App\Models\POSbot\Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'invoice_no' => 'DR-' . uniqid(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'gross_subtotal' => 10,
            'grand_total' => 10,
        ]);
        \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'batch_id' => $batchId,
            'quantity' => 1,
            'unit_price' => 10,
            'line_total' => 10,
        ]);

        return $sale;
    }

    public function test_draft_completion_fefo_skips_expired_batch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeProduct($company, ['lot_batch_tracking' => true]);

        $expiredBatch = \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'EXP-' . uniqid(),
            'expiry_date' => now()->subDays(5)->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $freshBatch = \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'OK-' . uniqid(),
            'expiry_date' => now()->addYear()->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $this->makeStock($company, $branch, $product, 200);

        $sale = $this->makeDraftSale($company, $branch, $product);
        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/sales/{$sale->id}/complete")
            ->assertOk();

        // FEFO picked the sellable batch — expired batch untouched.
        $this->assertSame($freshBatch->id, (int) $sale->items()->first()->batch_id);
        $this->assertSame(100.0, (float) $expiredBatch->fresh()->current_quantity);
        $this->assertSame(99.0, (float) $freshBatch->fresh()->current_quantity);
    }

    public function test_draft_completion_rejects_expired_only_stock(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeProduct($company, ['lot_batch_tracking' => true]);

        \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'EXP-' . uniqid(),
            'expiry_date' => now()->subDays(5)->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $this->makeStock($company, $branch, $product);

        $sale = $this->makeDraftSale($company, $branch, $product);
        $user = $this->makeCompanyUser($company);

        // confirm_expired is gone — expired stock can never be completed out.
        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/sales/{$sale->id}/complete", ['confirm_expired' => true])
            ->assertStatus(422);

        $this->assertSame('DRAFT', $sale->fresh()->status);
    }

    public function test_draft_completion_reassigns_preassigned_expired_batch(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Main');
        $product = $this->makeProduct($company, ['lot_batch_tracking' => true]);

        $expiredBatch = \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'EXP-' . uniqid(),
            'expiry_date' => now()->subDays(1)->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $freshBatch = \App\Models\POSbot\ProductBatch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'OK-' . uniqid(),
            'expiry_date' => now()->addMonths(6)->toDateString(),
            'initial_quantity' => 100,
            'current_quantity' => 100,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ]);
        $this->makeStock($company, $branch, $product, 200);

        // Draft was created while the batch was still valid — it has since expired.
        $sale = $this->makeDraftSale($company, $branch, $product, $expiredBatch->id);
        $user = $this->makeCompanyUser($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->postJson("/api/sales/{$sale->id}/complete")
            ->assertOk();

        $this->assertSame($freshBatch->id, (int) $sale->items()->first()->batch_id);
        $this->assertSame(100.0, (float) $expiredBatch->fresh()->current_quantity);
    }
}
