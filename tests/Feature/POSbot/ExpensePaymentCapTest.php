<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpensePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * E3 — the payment balance cap must be enforced under the expense row lock.
 *
 * Before: store() read balance_due BEFORE opening the transaction, so two
 * concurrent payments each saw the full balance and both committed. And
 * update() never re-validated amount at all — a $10 payment could be PUT
 * to $50,000, inflating the journal and clamping balance_due to 0. The cap
 * now lives inside lockForUpdate() on both paths; update's cap is
 * balance_due + the payment's own existing amount. The old +0.01 overpay
 * epsilon is also gone (0.0001 precision compare).
 */
class ExpensePaymentCapTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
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

    private function approvedExpense(Company $company, User $actor, float $amount = 100): Expense
    {
        return Expense::create([
            'company_id' => $company->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => '2026-10-28',
            'description' => 'Office supplies',
            'amount' => $amount,
            'amount_paid' => 0,
            'balance_due' => $amount,
            'status' => 'APPROVED',
            'payment_status' => 'UNPAID',
            'created_by' => $actor->id,
        ]);
    }

    private function makePayment(Expense $expense, User $actor, float $amount): ExpensePayment
    {
        $payment = ExpensePayment::create([
            'company_id' => $expense->company_id,
            'payment_no' => ExpensePayment::generatePaymentNo(),
            'expense_id' => $expense->id,
            'payment_date' => '2026-10-28',
            'amount' => $amount,
            'payment_method' => 'BANK_TRANSFER',
            'created_by' => $actor->id,
        ]);

        $expense->recomputePaymentStatus();

        return $payment;
    }

    private function paymentPayload(float $amount): array
    {
        return [
            'payment_date' => '2026-10-28',
            'amount' => $amount,
            'payment_method' => 'BANK_TRANSFER',
        ];
    }

    public function test_store_rejects_amount_over_balance(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);

        $this->actingAs($user)
            ->postJson("/api/expenses/{$expense->id}/payments", $this->paymentPayload(150))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, ExpensePayment::count());
        $this->assertSame(100.0, (float) $expense->fresh()->balance_due);
    }

    public function test_store_rejects_penny_overpay_epsilon(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);

        // Old code allowed amount <= balance + 0.01 — a creeping overpay.
        $this->actingAs($user)
            ->postJson("/api/expenses/{$expense->id}/payments", $this->paymentPayload(100.005))
            ->assertStatus(422);

        $this->assertSame(0, ExpensePayment::count());
    }

    public function test_store_accepts_exact_balance_payment(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);

        $this->actingAs($user)
            ->postJson("/api/expenses/{$expense->id}/payments", $this->paymentPayload(100))
            ->assertStatus(201);

        $expense = $expense->fresh();
        $this->assertSame('PAID', $expense->payment_status);
        $this->assertSame(0.0, (float) $expense->balance_due);
    }

    public function test_update_rejects_inflation_beyond_cap(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);
        $payment = $this->makePayment($expense, $user, 10);

        // Cap = balance_due (90) + payment's own amount (10) = 100.
        $this->actingAs($user)
            ->putJson("/api/expenses/{$expense->id}/payments/{$payment->id}", $this->paymentPayload(50000))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(10.0, (float) $payment->fresh()->amount);
        $this->assertSame(90.0, (float) $expense->fresh()->balance_due);
        $this->assertSame('PARTIALLY_PAID', $expense->fresh()->payment_status);
    }

    public function test_update_accepts_amount_within_cap(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);
        $payment = $this->makePayment($expense, $user, 10);

        $this->actingAs($user)
            ->putJson("/api/expenses/{$expense->id}/payments/{$payment->id}", $this->paymentPayload(60))
            ->assertStatus(200);

        $expense = $expense->fresh();
        $this->assertSame(60.0, (float) $expense->amount_paid);
        $this->assertSame(40.0, (float) $expense->balance_due);
    }

    public function test_update_can_top_up_to_full_balance(): void
    {
        [$user, $company] = $this->setupScope();
        $expense = $this->approvedExpense($company, $user, 100);
        $payment = $this->makePayment($expense, $user, 10);

        // Exactly at the cap — the payment settles the full expense.
        $this->actingAs($user)
            ->putJson("/api/expenses/{$expense->id}/payments/{$payment->id}", $this->paymentPayload(100))
            ->assertStatus(200);

        $this->assertSame('PAID', $expense->fresh()->payment_status);
    }
}
