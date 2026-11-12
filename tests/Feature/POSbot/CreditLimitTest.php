<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Branch;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Credit enforcement at checkout — a COMPLETED sale carrying
 * balance_due > 0 extends credit against the customer's ceiling
 * (opening_balance + Σ unpaid balance_due of completed sales).
 *
 * The customer row is locked FOR UPDATE inside the sale transaction, so
 * concurrent checkouts serialize on the same available credit. Walk-in
 * (customer_id = null) due sales are blocked — credit needs an identity.
 * The limit is a hard ceiling for every account — no permission bypasses
 * it (the old sales.credit_override grant was removed). Deactivated
 * customers get no new credit at all.
 */
class CreditLimitTest extends TestCase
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

    private function makeCustomer(Company $company, ?float $creditLimit = null, float $openingBalance = 0): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'credit_limit' => $creditLimit,
            'opening_balance' => $openingBalance,
            'is_active' => true,
        ]);
    }

    private function salePayload(Product $product, ?int $customerId, array $payment): array
    {
        return [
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
            'payment' => $payment,
        ];
    }

    // --- Walk-in (anonymous) credit ----------------------------------------

    public function test_unpaid_walk_in_sale_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, null, ['enabled' => false]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('customer_required'));
        $this->assertSame(0, Sale::count());
    }

    public function test_partially_paid_walk_in_sale_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // Bank transfer — no register needed; the due still needs an owner.
        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, null, [
                'enabled' => true,
                'method' => 'BANK_TRANSFER',
                'amount' => 10,
                'date' => now()->toDateString(),
            ]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('customer_required'));
        $this->assertSame(0, Sale::count());
    }

    public function test_fully_paid_walk_in_sale_is_allowed(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, null, [
                'enabled' => true,
                'method' => 'BANK_TRANSFER',
                'amount' => 20,
                'date' => now()->toDateString(),
            ]))->assertStatus(201);

        $this->assertSame('PAID', Sale::firstOrFail()->payment_status);
    }

    // --- Ceiling -------------------------------------------------------------

    public function test_unpaid_sale_within_credit_limit_succeeds(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(201);

        $this->assertEqualsWithDelta(20.0, (float) Sale::firstOrFail()->balance_due, 0.0001);
    }

    public function test_unpaid_sale_exceeding_credit_limit_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 15);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('credit_limit_exceeded'));
        $this->assertSame(0, Sale::count());
    }

    public function test_existing_unpaid_due_counts_against_limit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // First credit sale: due 80 — fits.
        $this->actingAs($cashier)->postJson('/api/sales', array_merge(
            $this->salePayload($product, $customer->id, ['enabled' => false]),
            ['items' => [[
                'product_id' => $product->id, 'quantity' => 8, 'unit_price' => 10,
                'discount_type' => 'NONE', 'discount_value' => 0, 'tax_rate' => 0,
            ]]]
        ))->assertStatus(201);

        // Second: due 20 → outstanding 80 + 20 = 100 ≤ limit — at ceiling, allowed.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(201);

        // Third: due 20 → 120 > 100 — over the ceiling, blocked.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        $this->assertSame(2, Sale::count());
    }

    public function test_partially_paid_sale_counts_only_the_due(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 25);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // Total 20, paid 10 → due 10 ≤ 25 — allowed.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, [
                'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 10, 'date' => now()->toDateString(),
            ]))->assertStatus(201);

        // Same again: outstanding 10 + new due 10 = 20 ≤ 25 — allowed.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, [
                'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 10, 'date' => now()->toDateString(),
            ]))->assertStatus(201);

        // A third pushes outstanding to 30 > 25 — blocked.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, [
                'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 10, 'date' => now()->toDateString(),
            ]))->assertStatus(422);
    }

    public function test_paid_sales_and_drafts_do_not_count_toward_exposure(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // A fully paid sale — contributes nothing.
        $this->actingAs($admin)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, [
                'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 20, 'date' => now()->toDateString(),
            ]))->assertStatus(201);

        // A draft — contributes nothing.
        $draftPayload = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $draftPayload['status'] = 'DRAFT';
        $this->actingAs($admin)->postJson('/api/sales', $draftPayload)->assertStatus(201);

        // Credit sale of 95 still fits — only real receivables count.
        $bigDue = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $bigDue['items'][0]['quantity'] = 9.5;
        $this->actingAs($cashier)->postJson('/api/sales', $bigDue)->assertStatus(201);
    }

    public function test_payment_frees_available_credit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 50);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.payment']);

        // Due 40 against limit 50.
        $first = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $first['items'][0]['quantity'] = 4;
        $this->actingAs($cashier)->postJson('/api/sales', $first)->assertStatus(201);
        $sale = Sale::firstOrFail();

        // Another 20 → 60 > 50 — blocked.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422);

        // Paying 20 down frees 20 of headroom (non-cash → no drawer needed).
        $this->actingAs($cashier)->postJson("/api/sales/{$sale->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);

        // Now due 20 fits exactly: outstanding 20 + 20 = 40 ≤ 50.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(201);
    }

    public function test_payment_delete_cannot_over_extend_credit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 50);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.payment']);

        // Sale 1: due 40 then fully paid — receivable cleared.
        $first = $this->salePayload($product, $customer->id, [
            'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 40, 'date' => now()->toDateString(),
        ]);
        $first['items'][0]['quantity'] = 4;
        $this->actingAs($cashier)->postJson('/api/sales', $first)->assertStatus(201);
        $sale = Sale::firstOrFail();
        $payment = $sale->payments()->firstOrFail();

        // Sale 2: due 40 — customer now owes 40 of their 50 ceiling.
        $second = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $second['items'][0]['quantity'] = 4;
        $this->actingAs($cashier)->postJson('/api/sales', $second)->assertStatus(201);

        // Deleting sale 1's payment restores its 40 due → 40 + 40 = 80 > 50.
        $this->actingAs($cashier)->deleteJson("/api/sales/{$sale->id}/payments/{$payment->id}")
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        // The payment survived — the delete is all-or-nothing.
        $this->assertNotNull($payment->fresh());
    }

    public function test_opening_balance_counts_toward_limit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 100, openingBalance: 90);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);
    }

    public function test_null_credit_limit_is_unlimited(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: null);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $payload = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $payload['items'][0]['quantity'] = 5000;

        $this->actingAs($cashier)->postJson('/api/sales', $payload)->assertStatus(201);
    }

    public function test_credit_limit_blocks_admin_and_superadmin_too(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 5);

        // The tenant admin gets no blanket bypass — the ceiling is real.
        $this->actingAs($admin)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        // Nor the platform superadmin.
        $superadmin = User::factory()->create(['role' => 'superadmin', 'is_superadmin' => true]);
        $this->actingAs($superadmin)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        $this->assertSame(0, Sale::count());
    }

    public function test_branch_restricted_cashier_sees_company_wide_exposure(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 80);

        // Admin rings an 80-due sale at branch A — fills the ceiling.
        $bigDue = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $bigDue['items'][0]['quantity'] = 8;
        $bigDue['branch_id'] = $branchA->id;
        $this->actingAs($admin)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->postJson('/api/sales', $bigDue)
            ->assertStatus(201);

        // Cashier restricted to branch B must still see branch A's due —
        // exposure is company-wide, not per-branch.
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);
        $cashier->branches()->attach($branchB->id);

        $this->actingAs($cashier)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchB->id])
            ->postJson('/api/sales', $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);
    }

    // --- Other credit-extension paths ----------------------------------------

    public function test_completing_draft_enforces_limit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 10);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.edit']);

        $draftPayload = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $draftPayload['status'] = 'DRAFT';
        $this->actingAs($cashier)->postJson('/api/sales', $draftPayload)->assertStatus(201);
        $sale = Sale::firstOrFail();

        $this->actingAs($cashier)->postJson("/api/sales/{$sale->id}/complete")
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        $this->assertSame('DRAFT', $sale->fresh()->status);
    }

    public function test_draft_to_completed_update_enforces_limit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 10);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.edit']);

        $draftPayload = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $draftPayload['status'] = 'DRAFT';
        $this->actingAs($cashier)->postJson('/api/sales', $draftPayload)->assertStatus(201);
        $sale = Sale::firstOrFail();
        $item = $sale->items()->firstOrFail();

        $this->actingAs($cashier)->putJson("/api/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(422)->assertJsonPath('credit_limit_exceeded', true);

        $this->assertSame('DRAFT', $sale->fresh()->status);
    }

    public function test_lowering_due_for_over_limit_customer_is_allowed(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 150);

        // A 100-due sale inside the 150 ceiling, then the limit is cut to
        // 50 — the customer is now over-limit through no sale's fault.
        $bigDue = $this->salePayload($product, $customer->id, ['enabled' => false]);
        $bigDue['items'][0]['quantity'] = 10;
        $this->actingAs($admin)->postJson('/api/sales', $bigDue)->assertStatus(201);
        $customer->update(['credit_limit' => 50]);
        $sale = Sale::firstOrFail();
        $item = $sale->items()->firstOrFail();

        // A correction that LOWERS the due to 40 is not new credit — a
        // non-privileged editor must not be locked out of fixing it.
        $editor = $this->makeUser($company, 'manager', ['sales.view', 'sales.edit', 'sales.edit_completed']);

        $this->actingAs($editor)->putJson("/api/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'edit_reason' => 'Correcting quantity',
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'quantity' => 4,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(200);

        $this->assertEqualsWithDelta(40.0, (float) $sale->fresh()->balance_due, 0.0001);
    }

    public function test_quotation_convert_enforces_limit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 10);
        $cashier = $this->makeUser($company, 'cashier', ['quotations.view', 'quotations.create', 'quotations.edit']);

        $this->actingAs($cashier)->postJson('/api/quotations', [
            'customer_id' => $customer->id,
            'quote_date' => now()->toDateString(),
            'valid_until' => now()->addMonth()->toDateString(),
            'status' => 'SENT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201);
        $quotation = Quotation::firstOrFail();

        $this->actingAs($cashier)->postJson("/api/quotations/{$quotation->id}/convert")
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);

        $this->assertSame('SENT', $quotation->fresh()->status);
        $this->assertSame(0, Sale::count());
    }

    // --- Inactive customers cannot take on new credit --------------------

    public function test_inactive_customer_cannot_take_new_credit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        // NULL limit = unlimited — the block is a status gate, not a limit.
        $customer = $this->makeCustomer($company);
        $customer->update(['is_active' => false]);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('customer_inactive'));
        $this->assertSame(0, Sale::count());
    }

    public function test_inactive_customer_can_still_check_out_fully_paid(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company);
        $customer->update(['is_active' => false]);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // Due = 0 — no credit is extended, so the status gate stays out.
        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, [
                'enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 20, 'date' => now()->toDateString(),
            ]))->assertStatus(201);
    }

    public function test_no_grant_bypasses_the_inactive_customer_freeze(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company);
        $customer->update(['is_active' => false]);
        // Even an account holding every sales permission stays frozen out.
        $manager = $this->makeUser($company, 'creditmgr', ['sales.manage']);

        $response = $this->actingAs($manager)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('customer_inactive'));
    }

    public function test_due_lowering_edit_on_inactive_customers_sale_is_allowed(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company, creditLimit: 100);
        $editor = $this->makeUser($company, 'editor',
            ['sales.view', 'sales.create', 'sales.edit', 'sales.edit_completed']);

        // Active customer takes a due of 20 (2 × 10).
        $this->actingAs($editor)->postJson('/api/sales',
            $this->salePayload($product, $customer->id, ['enabled' => false]))
            ->assertStatus(201);
        $sale = Sale::firstOrFail();
        $item = $sale->items()->firstOrFail();

        // Account is frozen afterwards — bookkeeping corrections must
        // still be possible on the receivable that already exists.
        $customer->update(['is_active' => false]);

        $this->actingAs($editor)->putJson("/api/sales/{$sale->id}", [
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'edit_reason' => 'Correcting quantity after recount',
            'customer_id' => $customer->id,
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'quantity' => 1,        // due 20 → 10, strictly lower
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(200);
    }
}
