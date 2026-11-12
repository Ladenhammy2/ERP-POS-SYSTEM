<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * P4 — outbound cash must move through the actor's open drawer, the same
 * rule F7 put on the sales side. A CASH/CASH_UNLINKED supplier or expense
 * payment recorded with no register was cash leaving the building that no
 * Z-report ever counted.
 *
 * The bypass grant is the shared deliberate override
 * `sales.cash_without_register` (covered by `sales.manage` / admin).
 */
class CashPayoutRequiredTest extends TestCase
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

    private function makeSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    /** An ORDERED PO with qty already received — so balance due exists. */
    private function makeReceivableOrder(Company $company, User $actor): PurchaseOrder
    {
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);

        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PARTIALLY_RECEIVED',
            'payment_status' => 'UNPAID',
            'total_amount' => 100,
            'grand_total' => 100,
            'total_paid' => 0,
            'balance_due' => 100,
            'created_by' => $actor->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => 10,
            'received_qty' => 10,
            'unit_cost' => 10,
            'line_total' => 100,
        ]);

        return $po;
    }

    private function makeApprovedExpense(Company $company, User $actor): Expense
    {
        return Expense::create([
            'company_id' => $company->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Office supplies',
            'amount' => 50,
            'amount_paid' => 0,
            'balance_due' => 50,
            'status' => 'APPROVED',
            'payment_status' => 'UNPAID',
            'created_by' => $actor->id,
        ]);
    }

    public function test_cash_purchase_payment_without_register_is_rejected(): void
    {
        [$owner, $company] = $this->setupCompanyScope();
        $buyer = $this->makeUser($company, 'buyer', ['purchases.order.view', 'purchases.order.payment']);
        $po = $this->makeReceivableOrder($company, $owner); // F5 — payer must differ from PO creator

        $response = $this->actingAs($buyer)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'CASH',
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, PurchasePayment::count());
    }

    public function test_cash_unlinked_purchase_payment_without_register_is_rejected(): void
    {
        [$owner, $company] = $this->setupCompanyScope();
        $buyer = $this->makeUser($company, 'buyer', ['purchases.order.payment']);
        $po = $this->makeReceivableOrder($company, $owner);

        $this->actingAs($buyer)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'CASH_UNLINKED',
        ])->assertStatus(422)->assertJsonPath('register_required', true);

        $this->assertSame(0, PurchasePayment::count());
    }

    public function test_non_cash_purchase_payment_needs_no_register(): void
    {
        [$owner, $company] = $this->setupCompanyScope();
        $buyer = $this->makeUser($company, 'buyer', ['purchases.order.payment']);
        $po = $this->makeReceivableOrder($company, $owner);

        $this->actingAs($buyer)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);

        $payment = PurchasePayment::firstOrFail();
        $this->assertNull($payment->register_id);
    }

    public function test_cash_purchase_payment_with_register_stamps_drawer(): void
    {
        [$owner, $company] = $this->setupCompanyScope();
        $buyer = $this->makeUser($company, 'buyer', ['purchases.order.payment']);
        $register = $this->openRegister($buyer, $company);
        $po = $this->makeReceivableOrder($company, $owner);

        $this->actingAs($buyer)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        $this->assertSame($register->id, PurchasePayment::firstOrFail()->register_id);
    }

    public function test_cash_expense_payment_without_register_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.pay']);
        $expense = $this->makeApprovedExpense($company, $clerk);

        $response = $this->actingAs($clerk)->postJson("/api/expenses/{$expense->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 50,
            'payment_method' => 'CASH',
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_cash_expense_payment_with_register_stamps_drawer(): void
    {
        [, $company] = $this->setupCompanyScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.pay']);
        $register = $this->openRegister($clerk, $company);
        $expense = $this->makeApprovedExpense($company, $clerk);

        $this->actingAs($clerk)->postJson("/api/expenses/{$expense->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 50,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        $this->assertSame($register->id, ExpensePayment::firstOrFail()->register_id);
    }

    public function test_expense_initial_cash_payment_without_register_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);

        // Inline initial payments no longer exist — any payment on creation
        // is rejected; only the dedicated payments endpoint records cash.
        $response = $this->actingAs($clerk)->postJson('/api/expenses', [
            'expense_date' => now()->toDateString(),
            'description' => 'Fuel',
            'amount' => 30,
            'status' => 'DRAFT',
            'initial_payment' => [
                'amount' => 30,
                'payment_method' => 'CASH',
            ],
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Expense::count());
        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_grn_inline_cash_payment_without_register_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $receiver = $this->makeUser($company, 'receiver', ['purchases.receive.create']);
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);

        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'ORDERED',
            'payment_status' => 'UNPAID',
            'total_amount' => 100,
            'grand_total' => 100,
            'total_paid' => 0,
            'balance_due' => 100,
            'created_by' => $receiver->id,
        ]);
        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => 10,
            'received_qty' => 0,
            'unit_cost' => 10,
            'line_total' => 100,
        ]);

        $response = $this->actingAs($receiver)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => now()->toDateString(),
            'items' => [[
                'po_item_id' => $item->id,
                'product_id' => $product->id,
                'receiving_now' => 10,
                'gross_unit_cost' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 100,
                'date' => now()->toDateString(),
            ],
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('register_required'));
        $this->assertSame(0, PurchasePayment::count());
    }

    public function test_cash_payout_bypass_permission(): void
    {
        [$owner, $company] = $this->setupCompanyScope();
        $manager = $this->makeUser($company, 'manager', [
            'purchases.order.payment', 'sales.cash_without_register',
        ]);
        $po = $this->makeReceivableOrder($company, $owner);

        $this->actingAs($manager)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        $this->assertNull(PurchasePayment::firstOrFail()->register_id);
    }
}
