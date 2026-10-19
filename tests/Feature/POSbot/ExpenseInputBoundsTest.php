<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * E9 — monetary and text inputs had no ceilings: an oversized `amount`
 * overflowed the decimal column into a raw 500, and description/notes/
 * reasons accepted unbounded strings. All are now bounded (422).
 *
 * E10 — `reference_no` was never deduplicated, so the same supplier
 * receipt could back two expense claims. A duplicate now hard-warns with
 * `duplicate_reference: true` unless the request carries
 * `confirm_duplicate_reference` — deliberate reuse stays possible.
 */
class ExpenseInputBoundsTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);

        return [$company];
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
            'status' => 'DRAFT',
        ], $overrides);
    }

    private function makeExpense(Company $company, User $creator, array $overrides = []): Expense
    {
        return Expense::create(array_merge([
            'company_id' => $company->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Office supplies',
            'amount' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'created_by' => $creator->id,
        ], $overrides));
    }

    // ---- E9 -----------------------------------------------------------------

    public function test_amount_over_ceiling_rejected_on_create(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);

        $this->actingAs($clerk)
            ->postJson('/api/expenses', $this->expensePayload(['amount' => 99999999999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, Expense::count());
    }

    public function test_oversized_description_and_notes_rejected(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);

        $this->actingAs($clerk)
            ->postJson('/api/expenses', $this->expensePayload([
                'description' => str_repeat('x', 2001),
                'notes' => str_repeat('y', 2001),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['description', 'notes']);
    }

    public function test_payment_amount_over_ceiling_rejected(): void
    {
        [$company] = $this->setupScope();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $expense = $this->makeExpense($company, $admin, ['status' => 'APPROVED']);

        $this->actingAs($admin)
            ->postJson("/api/expenses/{$expense->id}/payments", [
                'payment_date' => now()->toDateString(),
                'amount' => 99999999999,
                'payment_method' => 'BANK_TRANSFER',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_oversized_rejection_reason_rejected(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $approver = $this->makeUser($company, 'manager', ['expense.approve']);
        $expense = $this->makeExpense($company, $creator, ['status' => 'SUBMITTED']);

        $this->actingAs($approver)
            ->postJson("/api/expenses/{$expense->id}/reject", [
                'rejection_reason' => str_repeat('x', 1001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rejection_reason');
    }

    // ---- E10 ----------------------------------------------------------------

    public function test_duplicate_reference_warns_without_confirmation(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);
        $this->makeExpense($company, $clerk, ['reference_no' => 'INV-001']);

        $response = $this->actingAs($clerk)
            ->postJson('/api/expenses', $this->expensePayload(['reference_no' => 'INV-001']));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('duplicate_reference'));
        $this->assertSame(1, Expense::count());
    }

    public function test_duplicate_reference_allowed_with_confirmation(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);
        $this->makeExpense($company, $clerk, ['reference_no' => 'INV-001']);

        $this->actingAs($clerk)
            ->postJson('/api/expenses', $this->expensePayload([
                'reference_no' => 'INV-001',
                'confirm_duplicate_reference' => true,
            ]))
            ->assertStatus(201);

        $this->assertSame(2, Expense::count());
    }

    public function test_update_to_anothers_reference_warns(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $this->makeExpense($company, $clerk, ['reference_no' => 'INV-001']);
        $other = $this->makeExpense($company, $clerk, ['reference_no' => 'INV-002']);

        $this->actingAs($clerk)
            ->putJson("/api/expenses/{$other->id}", [
                'expense_date' => now()->toDateString(),
                'description' => 'Office supplies',
                'amount' => 100,
                'reference_no' => 'INV-001',
            ])
            ->assertStatus(422);

        $this->assertSame('INV-002', $other->fresh()->reference_no);
    }

    public function test_update_keeping_own_reference_is_fine(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $clerk, ['reference_no' => 'INV-001']);

        $this->actingAs($clerk)
            ->putJson("/api/expenses/{$expense->id}", [
                'expense_date' => now()->toDateString(),
                'description' => 'Office supplies',
                'amount' => 100,
                'reference_no' => 'INV-001',
            ])
            ->assertStatus(200);
    }
}
