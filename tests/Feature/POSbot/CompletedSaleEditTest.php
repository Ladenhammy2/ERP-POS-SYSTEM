<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F3 remediation — completed-sale rewrites are gated.
 *
 *  - sales.edit covers DRAFT edits only.
 *  - COMPLETED edits require sales.edit_completed + a mandatory edit_reason.
 *  - Every rewrite writes a dedicated completed_sale_edited audit row with
 *    the reason and totals delta; the paid-floor guard still applies.
 */
class CompletedSaleEditTest extends TestCase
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

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'service',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    private function makeUser(Company $company, string $roleCode, array $permissionCodes): User
    {
        $role = Role::create(['name' => ucfirst($roleCode), 'code' => $roleCode, 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $roleCode]);
        $user->companies()->attach($company);

        return $user;
    }

    private function createCompletedSale(User $user, Product $product, ?int $customerId = null): Sale
    {
        $this->actingAs($user)->post('/api/sales', [
            'customer_id' => $customerId,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 20,
                'date' => now()->toDateString(),
            ],
        ])->assertStatus(201);

        return Sale::query()->firstOrFail();
    }

    private function editPayload(Sale $sale, Product $product, array $overrides = []): array
    {
        $item = $sale->items->first();

        return array_merge([
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'quantity' => 3,          // legitimate qty correction
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ], $overrides);
    }

    public function test_cashier_cannot_edit_completed_sale(): void
    {
        [, $company] = $this->setupCompanyScope();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $product = $this->makeProduct($company);
        $sale = $this->createCompletedSale($admin, $product);

        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.edit']);

        $response = $this->actingAs($cashier)
            ->putJson("/api/sales/{$sale->id}", $this->editPayload($sale, $product, ['edit_reason' => 'Fixing a typo']));

        $response->assertStatus(403);
        $this->assertStringContainsString('sales.edit_completed', $response->json('message'));

        // The sale is untouched.
        $this->assertSame(20.0, (float) $sale->fresh()->grand_total);
    }

    public function test_cashier_can_still_edit_draft_sale(): void
    {
        [, $company] = $this->setupCompanyScope();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        $product = $this->makeProduct($company);

        $this->actingAs($admin)->post('/api/sales', [
            'customer_id' => null,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201);
        $sale = Sale::query()->firstOrFail();

        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.edit']);

        $payload = $this->editPayload($sale, $product);
        $payload['status'] = 'DRAFT';

        $this->actingAs($cashier)->putJson("/api/sales/{$sale->id}", $payload)->assertStatus(200);
        $this->assertSame(30.0, (float) $sale->fresh()->grand_total);
    }

    public function test_completed_edit_requires_reason(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $sale = $this->createCompletedSale($admin, $product);

        $response = $this->actingAs($admin)
            ->putJson("/api/sales/{$sale->id}", $this->editPayload($sale, $product));

        $response->assertStatus(422);
        $this->assertArrayHasKey('edit_reason', $response->json('errors') ?? []);
        $this->assertSame(20.0, (float) $sale->fresh()->grand_total);
    }

    public function test_completed_edit_with_reason_succeeds_and_is_audited(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        // The edit raises the total above the paid floor → the new due
        // needs an owned receivable (walk-in credit is hard-rejected).
        $customer = \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Credit Customer',
            'credit_limit' => 1000000,
            'is_active' => true,
        ]);
        $sale = $this->createCompletedSale($admin, $product, $customer->id);

        $response = $this->actingAs($admin)->putJson("/api/sales/{$sale->id}",
            $this->editPayload($sale, $product, ['edit_reason' => 'Customer returned one unit at the till']));

        $response->assertStatus(200);
        $this->assertSame(30.0, (float) $sale->fresh()->grand_total);

        $audit = AuditLog::where('action', 'completed_sale_edited')->latest('id')->first();
        $this->assertNotNull($audit);
        $meta = $audit->new_values['_completed_sale_edit'] ?? null;
        $this->assertNotNull($meta);
        $this->assertSame('Customer returned one unit at the till', $meta['reason']);
        $this->assertEqualsWithDelta(20.0, (float) $meta['previous_total'], 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) $meta['new_total'], 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $meta['amount_paid'], 0.0001);
        $this->assertFalse($meta['total_reduced']);
    }

    public function test_shrink_below_paid_amount_still_blocked_for_privileged_user(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $sale = $this->createCompletedSale($admin, $product); // paid 20

        // Shrink to $10 total while $20 was collected → the floor still fires.
        $item = $sale->items->first();
        $response = $this->actingAs($admin)->putJson("/api/sales/{$sale->id}", [
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'edit_reason' => 'Shrinking below paid amount',
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ]);

        $response->assertStatus(422);
        $this->assertSame(20.0, (float) $sale->fresh()->grand_total);
    }
}
