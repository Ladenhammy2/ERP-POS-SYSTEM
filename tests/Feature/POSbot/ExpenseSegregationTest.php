<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Branch;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * E1 — an inline `initial_payment` on expense creation used to bypass both
 * the approval gate and the dedicated `expense.pay` permission (money left
 * the till on an unapproved document). The field is now rejected outright;
 * payments only exist via POST /api/expenses/{id}/payments on APPROVED
 * expenses.
 *
 * E2 — `approve()`/`reject()` had no segregation-of-duties check, so any
 * `expense.approve` holder could approve their own submission. The actor
 * must now differ from `created_by` unless they hold `expense.manage`.
 */
class ExpenseSegregationTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);

        return [$company, $branch];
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

    private function expensePayload(array $overrides = []): array
    {
        return array_merge([
            'expense_date' => now()->toDateString(),
            'description' => 'Office supplies',
            'amount' => 100,
            'status' => 'SUBMITTED',
        ], $overrides);
    }

    private function submittedExpense(User $creator): Expense
    {
        $this->actingAs($creator)
            ->postJson('/api/expenses', $this->expensePayload())
            ->assertStatus(201);

        return Expense::latest('id')->firstOrFail();
    }

    // ---- E1 -----------------------------------------------------------------

    public function test_initial_payment_is_rejected_and_creates_nothing(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);

        $response = $this->actingAs($creator)->postJson('/api/expenses', $this->expensePayload([
            'initial_payment' => [
                'amount' => 50,
                'payment_method' => 'CASH',
                'payment_date' => now()->toDateString(),
            ],
        ]));

        $response->assertStatus(422);
        $this->assertSame(0, Expense::count());
        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_initial_payment_rejected_even_with_pay_permission(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.pay']);

        $response = $this->actingAs($creator)->postJson('/api/expenses', $this->expensePayload([
            'initial_payment' => ['amount' => 50, 'payment_method' => 'CASH'],
        ]));

        $response->assertStatus(422);
        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_expense_creation_without_initial_payment_still_works(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);

        $response = $this->actingAs($creator)->postJson('/api/expenses', $this->expensePayload());

        $response->assertStatus(201);
        $expense = Expense::firstOrFail();
        $this->assertSame('SUBMITTED', $expense->status);
        $this->assertSame('UNPAID', $expense->payment_status);
        $this->assertSame(0, ExpensePayment::count());
    }

    // ---- E2 -----------------------------------------------------------------

    public function test_approver_cannot_approve_own_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.approve']);
        $expense = $this->submittedExpense($creator);

        $this->actingAs($creator)
            ->postJson("/api/expenses/{$expense->id}/approve")
            ->assertStatus(422);

        $this->assertSame('SUBMITTED', $expense->fresh()->status);
        $this->assertNull($expense->fresh()->approved_by);
    }

    public function test_approver_cannot_reject_own_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.approve']);
        $expense = $this->submittedExpense($creator);

        $this->actingAs($creator)
            ->postJson("/api/expenses/{$expense->id}/reject", ['rejection_reason' => 'bad'])
            ->assertStatus(422);

        $this->assertSame('SUBMITTED', $expense->fresh()->status);
    }

    public function test_approver_can_approve_another_users_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $approver = $this->makeUser($company, 'manager', ['expense.approve']);
        $expense = $this->submittedExpense($creator);

        $this->actingAs($approver)
            ->postJson("/api/expenses/{$expense->id}/approve")
            ->assertStatus(200);

        $expense = $expense->fresh();
        $this->assertSame('APPROVED', $expense->status);
        $this->assertSame($approver->id, $expense->approved_by);
    }

    public function test_approver_can_reject_another_users_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $approver = $this->makeUser($company, 'manager', ['expense.approve']);
        $expense = $this->submittedExpense($creator);

        $this->actingAs($approver)
            ->postJson("/api/expenses/{$expense->id}/reject", ['rejection_reason' => 'No receipt'])
            ->assertStatus(200);

        $this->assertSame('REJECTED', $expense->fresh()->status);
    }

    public function test_manager_can_approve_own_expense(): void
    {
        [$company] = $this->setupScope();
        $manager = $this->makeUser($company, 'manager', ['expense.create', 'expense.manage']);
        $expense = $this->submittedExpense($manager);

        $this->actingAs($manager)
            ->postJson("/api/expenses/{$expense->id}/approve")
            ->assertStatus(200);

        $this->assertSame('APPROVED', $expense->fresh()->status);
    }
}
