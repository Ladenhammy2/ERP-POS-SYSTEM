<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\SalesReturn;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Cash-register enforcement — physical cash must move through an open
 * drawer. Reconciliation counts payments via sale.register_id and
 * sale_payments has no register column, so a register-less cash movement
 * is invisible to every Z-report.
 *
 * CASH and CASH_UNLINKED both require the actor's OPEN register, unless
 * the actor holds the deliberate `sales.cash_without_register` grant
 * (covered by `sales.manage` / admin).
 */
class CashRegisterRequiredTest extends TestCase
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
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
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

    private function makeCustomer(Company $company): int
    {
        return \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ])->id;
    }

    private function openRegister(User $user, Company $company): PosRegister
    {
        return PosRegister::create([
            'company_id' => $company->id,
            'register_no' => 'REG-' . uniqid(),
            'user_id' => $user->id,
            'status' => 'OPEN',
            'opened_at' => now(),
            'branch_id' => null,
            'opening_float' => 100,
            'created_by' => $user->id,
        ]);
    }

    private function salePayload(Product $product, array $payment): array
    {
        return [
            'customer_id' => null,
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

    public function test_cash_checkout_without_register_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $response = $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, Sale::count());
    }

    public function test_cash_unlinked_checkout_without_register_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $response = $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH_UNLINKED',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, Sale::count());
    }

    public function test_cash_checkout_with_open_register_links_the_sale(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);
        $register = $this->openRegister($cashier, $company);

        $response = $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]));

        $response->assertStatus(201);
        $this->assertSame($register->id, Sale::firstOrFail()->register_id);
    }

    public function test_non_cash_completed_sale_needs_no_register(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'BANK_TRANSFER',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]))->assertStatus(201);

        $this->assertSame(1, Sale::count());
    }

    public function test_unpaid_completed_sale_needs_no_register(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        // Credit needs an identity — walk-in due sales are blocked by the
        // credit policy, so this sale names a customer (no limit set).
        $payload = $this->salePayload($product, ['enabled' => false]);
        $payload['customer_id'] = $this->makeCustomer($company);

        $this->actingAs($cashier)->postJson('/api/sales', $payload)->assertStatus(201);

        $this->assertSame('UNPAID', Sale::firstOrFail()->payment_status);
    }

    public function test_cash_payment_endpoint_requires_register_and_stamps_sale(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.payment']);

        // Credit sale — allowed without a drawer (customer named for the
        // credit policy's identity requirement).
        $payload = $this->salePayload($product, ['enabled' => false]);
        $payload['customer_id'] = $this->makeCustomer($company);
        $this->actingAs($cashier)->postJson('/api/sales', $payload)->assertStatus(201);
        $sale = Sale::firstOrFail();
        $this->assertNull($sale->register_id);

        // Cash payment with no open drawer → rejected.
        $this->actingAs($cashier)->postJson("/api/sales/{$sale->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'CASH',
        ])->assertStatus(422)->assertJsonPath('register_required', true);

        $this->assertSame(0.0, (float) $sale->fresh()->amount_paid);

        // Open a drawer, replay the same payment → recorded AND the sale is
        // stamped so the Z-report counts it.
        $register = $this->openRegister($cashier, $company);
        $this->actingAs($cashier)->postJson("/api/sales/{$sale->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        $sale->refresh();
        $this->assertSame(20.0, (float) $sale->amount_paid);
        $this->assertSame($register->id, $sale->register_id);
    }

    public function test_cash_refund_requires_register(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.return']);

        // Bank-transfer sale (no drawer needed) owned by the cashier.
        $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'BANK_TRANSFER',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]))->assertStatus(201);
        $sale = Sale::firstOrFail();
        $saleItem = $sale->items()->firstOrFail();

        $response = $this->actingAs($cashier)->postJson('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 1,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, SalesReturn::count());
        $this->assertSame(0, SaleRefund::count());
    }

    public function test_cash_without_register_permission_is_the_deliberate_bypass(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $manager = $this->makeUser($company, 'manager', [
            'sales.view', 'sales.create', 'sales.cash_without_register',
        ]);

        $this->actingAs($manager)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]))->assertStatus(201);

        $this->assertSame(1, Sale::count());
    }

    public function test_payment_edit_to_cash_on_registerless_sale_needs_drawer(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.payment']);

        // Non-cash paid sale — no drawer needed, so register_id stays null.
        $this->actingAs($cashier)->postJson('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'BANK_TRANSFER',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]))->assertStatus(201);
        $sale = Sale::firstOrFail();
        $payment = $sale->payments()->firstOrFail();
        $this->assertNull($sale->register_id);

        // Switching the method to CASH with no open drawer → same rejection
        // as a cash payment at create.
        $this->actingAs($cashier)->putJson("/api/sales/{$sale->id}/payments/{$payment->id}", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'CASH',
        ])->assertStatus(422)->assertJsonPath('register_required', true);

        $this->assertSame('BANK_TRANSFER', $payment->fresh()->payment_method);
        $this->assertNull($sale->fresh()->register_id);

        // With an open drawer the edit succeeds and stamps the sale so the
        // cash reconciles on the editor's Z-report.
        $register = $this->openRegister($cashier, $company);
        $this->actingAs($cashier)->putJson("/api/sales/{$sale->id}/payments/{$payment->id}", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'CASH',
        ])->assertStatus(200);

        $this->assertSame('CASH', $payment->fresh()->payment_method);
        $this->assertSame($register->id, $sale->fresh()->register_id);
    }

    public function test_payment_edit_on_registerlinked_sale_keeps_teller_drawer(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'sales.payment']);
        $manager = $this->makeUser($company, 'manager', ['sales.view', 'sales.payment']);

        // Teller's cash sale stamps the sale with their drawer. The manager's
        // edit below trims the amount and raises balance_due — the sale needs
        // a credit identity for that.
        $register = $this->openRegister($cashier, $company);
        $payload = $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 20,
            'date' => now()->toDateString(),
        ]);
        $payload['customer_id'] = $this->makeCustomer($company);
        $this->actingAs($cashier)->postJson('/api/sales', $payload)->assertStatus(201);
        $sale = Sale::firstOrFail();
        $payment = $sale->payments()->firstOrFail();
        $this->assertSame($register->id, $sale->register_id);

        // A drawer-less manager corrects the amount — the cash still
        // physically sits in the teller's drawer, so the register link must
        // survive and no drawer is demanded of the editor.
        $this->actingAs($manager)->putJson("/api/sales/{$sale->id}/payments/{$payment->id}", [
            'payment_date' => now()->toDateString(),
            'amount' => 15,
            'payment_method' => 'CASH',
        ])->assertStatus(200);

        $this->assertSame(15.0, (float) $payment->fresh()->amount);
        $this->assertSame($register->id, $sale->fresh()->register_id);
    }
}
