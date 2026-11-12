<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\CustomerCreditTransaction;
use App\Models\POSbot\Expense;
use App\Models\POSbot\PosHold;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Tests\TestCase;

/**
 * P-series — POS company/branch scoping.
 *
 *  P1  expense store: restricted unpinned must not mint invisible NULL rows
 *  P2  pos-hold store: same — a held cart at NULL vanishes for its cashier
 *  P3  payment_account_id must match the money subject's branch
 *  P4  company-level catalog rows are unrestricted-write; create resolves
 *      the branch through writableBranchId
 *  P5  returns stamp the SALE's branch verbatim (NULL stays NULL)
 *  P6  credit ledger rows stamp the source document's branch
 */
class PosBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'POS Co', 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    /** company-level user (no branch rows) */
    private function companyUser(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);

        return $user;
    }

    /** branch-restricted user: membership + assigned branch rows */
    private function branchUser(Company $company, Branch ...$branches): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        $user->branches()->attach(collect($branches)->pluck('id'));

        return $user;
    }

    private function sessionFor(Company $company, ?int $branchId = null): array
    {
        return ['current_company_id' => $company->id, 'current_branch_id' => $branchId];
    }

    // ---------------- P1: expenses ----------------

    public function test_restricted_unpinned_user_cannot_create_invisible_expense(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->branchUser($company, $branchA, $branchB);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('/api/expenses', [
                'expense_date' => '2026-10-28',
                'description' => 'Unpinned expense',
                'amount' => 50,
                'status' => 'DRAFT',
            ])->assertStatus(422)
            ->assertJson(['branch_required' => true]);

        $this->assertSame(0, Expense::withoutGlobalScopes()->count());
    }

    public function test_pinned_restricted_user_creates_expense_at_their_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $user = $this->branchUser($company, $branchA);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/expenses', [
                'expense_date' => '2026-10-28',
                'description' => 'Pinned expense',
                'amount' => 50,
                'status' => 'DRAFT',
            ])->assertCreated();

        $expense = Expense::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame($branchA->id, $expense->branch_id);
    }

    public function test_restricted_user_cannot_submit_foreign_branch_expense(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->branchUser($company, $branchA);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/expenses', [
                'expense_date' => '2026-10-28',
                'description' => 'Foreign branch expense',
                'amount' => 50,
                'status' => 'DRAFT',
                'branch_id' => $branchB->id,
            ])->assertForbidden();
    }

    // ---------------- P2: pos holds ----------------

    public function test_restricted_unpinned_user_cannot_park_invisible_hold(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->branchUser($company, $branchA, $branchB);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company))
            ->postJson('/api/pos-holds', [
                'sale_date' => '2026-10-28',
                'cart_payload' => ['items' => [['quantity' => 1, 'unit_price' => 10]]],
            ])->assertStatus(422)
            ->assertJson(['branch_required' => true]);

        $this->assertSame(0, PosHold::withoutGlobalScopes()->count());
    }

    public function test_pinned_restricted_user_parks_hold_at_their_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $user = $this->branchUser($company, $branchA);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/pos-holds', [
                'sale_date' => '2026-10-28',
                'cart_payload' => ['items' => [['quantity' => 1, 'unit_price' => 10]]],
            ])->assertCreated();

        $this->assertSame($branchA->id, PosHold::withoutGlobalScopes()->latest('id')->value('branch_id'));
    }

    // ---------------- P3: payment-account branch compat ----------------

    public function test_expense_payment_rejects_account_at_another_branch(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->companyUser($company);

        $expense = Expense::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => '2026-10-28',
            'description' => 'Branch A expense',
            'amount' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'status' => 'APPROVED',
            'payment_status' => 'UNPAID',
        ]);

        $foreignTill = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'account_number' => 'T' . random_int(10000, 99999),
            'name' => 'B Till',
            'account_type' => 'asset',
            'account_sub_type' => 'cash',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson("/api/expenses/{$expense->id}/payments", [
                'payment_date' => '2026-10-28',
                'amount' => 10,
                'payment_method' => 'CASH',
                'payment_account_id' => $foreignTill->id,
            ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_account_id');
    }

    // ---------------- P4: company-level catalog writes ----------------

    public function test_restricted_user_cannot_write_company_level_brand(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'A');
        $user = $this->branchUser($company, $branch);

        $brand = ProductBrand::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Shared Brand',
            'slug' => 'shared-brand-' . uniqid(),
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->putJson("/api/product-brands/{$brand->id}", [
                'name' => 'Hijacked Brand',
            ])->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->sessionFor($company, $branch->id))
            ->deleteJson("/api/product-brands/{$brand->id}")
            ->assertForbidden();

        $this->assertSame('Shared Brand', $brand->fresh()->name);
    }

    public function test_catalog_create_resolves_branch_contract(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');

        // Unpinned multi-branch restricted → NULL = company-level write → 403.
        $multi = $this->branchUser($company, $branchA, $branchB);
        $this->actingAs($multi)
            ->withSession($this->sessionFor($company))
            ->postJson('/api/product-brands', ['name' => 'Null Brand'])
            ->assertForbidden();

        // Pinned restricted → stamps the pin.
        $this->actingAs($multi)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/product-brands', ['name' => 'Branch A Brand'])
            ->assertCreated();
        $this->assertSame($branchA->id, ProductBrand::withoutGlobalScopes()->where('name', 'Branch A Brand')->value('branch_id'));

        // Foreign branch submission → 403.
        $single = $this->branchUser($company, $branchA);
        $this->actingAs($single)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/product-brands', ['name' => 'Foreign Brand', 'branch_id' => $branchB->id])
            ->assertForbidden();

        // Unrestricted '0' → company-level row.
        $admin = $this->companyUser($company);
        $this->actingAs($admin)
            ->withSession($this->sessionFor($company, $branchA->id))
            ->postJson('/api/product-brands', ['name' => 'Company Brand', 'branch_id' => 0])
            ->assertCreated();
        $this->assertNull(ProductBrand::withoutGlobalScopes()->where('name', 'Company Brand')->value('branch_id'));
    }

    // ---------------- P5: return branch attribution ----------------

    public function test_return_on_company_level_sale_stamps_null_not_session(): void
    {
        $company = $this->makeCompany();
        $this->makeBranch($company, 'A');
        $admin = $this->companyUser($company);

        $product = Product::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Svc ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'service',
            'track_stock' => false,
            'selling_price' => 10,
            'is_active' => true,
        ]);

        $sale = Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null, // company-level sale
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-10-28',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'gross_subtotal' => 10,
            'discount_total' => 0,
            'net_subtotal' => 10,
            'tax_total' => 0,
            'grand_total' => 10,
            'amount_paid' => 0,
            'balance_due' => 10,
            'total_returned_amount' => 0,
        ]);

        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 10,
            'line_total' => 10,
        ]);

        // Unpinned admin ("All Branches") returning a company-level sale —
        // the return + its stock/restock rows must stamp NULL, inheriting
        // the sale's location verbatim, never the actor's session pin.
        $this->actingAs($admin)
            ->withSession($this->sessionFor($company))
            ->postJson('/api/sales-returns', [
                'sale_id' => $sale->id,
                'return_date' => '2026-10-29',
                'items' => [[
                    'sale_item_id' => $item->id,
                    'quantity' => 1,
                    'condition' => 'DAMAGED',
                ]],
                'reason' => 'DEFECTIVE',
                'refund_method' => 'CASH_UNLINKED',
            ])->assertCreated();

        $return = SalesReturn::withoutGlobalScopes()->latest('id')->first();
        $this->assertNull($return->branch_id);
    }

    // ---------------- P6: credit ledger attribution ----------------

    public function test_credit_issue_stamps_source_branch_not_session(): void
    {
        $company = $this->makeCompany();
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $admin = $this->companyUser($company);

        $customer = Customer::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'name' => 'Credit Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'credit_balance' => 0,
            'is_active' => true,
        ]);

        // Session pinned to A, source document at B → ledger stamps B.
        $this->actingAs($admin);
        session(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id]);

        app(\App\Services\POSbot\CustomerCreditService::class)->issue(
            $customer,
            25,
            'test',
            null,
            'issued at B',
            $branchB->id
        );

        $tx = CustomerCreditTransaction::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame($branchB->id, $tx->branch_id);
    }
}
