<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseAttachment;
use App\Models\POSbot\ExpensePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * E4 — edit/submit used to require only `expense.edit`, letting a clerk
 * rewrite the amount or payee on a colleague's draft before submission.
 * Both endpoints now require created_by === actor (or expense.manage).
 *
 * E5 — attachments were writable on APPROVED/CANCELLED expenses, so a
 * receipt could be swapped or deleted after the money decision. Upload and
 * delete now require DRAFT/SUBMITTED status (or expense.manage).
 *
 * E6 — `payment_deleted` logged a ghost row with no payment snapshot and
 * `payment_updated` had no old_values. Both now carry the before-state.
 *
 * E7 — `expense_date` and `payment_date` were client-controlled, letting a
 * user shift spend into a closed period. Both now go through
 * BackdatePolicy under the new `expense.backdate` grant.
 */
class ExpenseWorkflowGuardTest extends TestCase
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

    private function makeExpense(Company $company, User $creator, string $status = 'DRAFT'): Expense
    {
        return Expense::create([
            'company_id' => $company->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Office supplies',
            'amount' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'status' => $status,
            'payment_status' => 'UNPAID',
            'created_by' => $creator->id,
        ]);
    }

    private function editPayload(): array
    {
        return [
            'expense_date' => now()->toDateString(),
            'description' => 'Tampered description',
            'amount' => 999,
        ];
    }

    // ---- E4 -----------------------------------------------------------------

    public function test_non_creator_cannot_edit_anothers_draft(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $editor = $this->makeUser($company, 'editor', ['expense.edit']);
        $expense = $this->makeExpense($company, $creator);

        $this->actingAs($editor)
            ->putJson("/api/expenses/{$expense->id}", $this->editPayload())
            ->assertStatus(403);

        $this->assertSame(100.0, (float) $expense->fresh()->amount);
        $this->assertSame('Office supplies', $expense->fresh()->description);
    }

    public function test_non_creator_cannot_submit_anothers_draft(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $editor = $this->makeUser($company, 'editor', ['expense.edit']);
        $expense = $this->makeExpense($company, $creator);

        $this->actingAs($editor)
            ->postJson("/api/expenses/{$expense->id}/submit")
            ->assertStatus(403);

        $this->assertSame('DRAFT', $expense->fresh()->status);
    }

    public function test_creator_can_edit_own_draft(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $creator);

        $this->actingAs($creator)
            ->putJson("/api/expenses/{$expense->id}", $this->editPayload())
            ->assertStatus(200);

        $this->assertSame(999.0, (float) $expense->fresh()->amount);
    }

    public function test_manager_can_edit_anothers_draft(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $manager = $this->makeUser($company, 'manager', ['expense.manage']);
        $expense = $this->makeExpense($company, $creator);

        $this->actingAs($manager)
            ->putJson("/api/expenses/{$expense->id}", $this->editPayload())
            ->assertStatus(200);
    }

    // ---- E5 -----------------------------------------------------------------

    private function makeAttachment(Expense $expense, User $uploader): ExpenseAttachment
    {
        return ExpenseAttachment::create([
            'expense_id' => $expense->id,
            'file_name' => 'receipt.png',
            'file_path' => "expenses/{$expense->id}/fake.png",
            'file_type' => 'image/png',
            'file_size' => 1024,
            'uploaded_by' => $uploader->id,
        ]);
    }

    public function test_attachment_upload_locked_on_approved_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $creator, 'APPROVED');

        $this->actingAs($creator)
            ->postJson("/api/expenses/{$expense->id}/attachments", [
                'file' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertStatus(422);

        $this->assertSame(0, ExpenseAttachment::count());
    }

    public function test_attachment_delete_locked_on_approved_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $creator, 'APPROVED');
        $attachment = $this->makeAttachment($expense, $creator);

        $this->actingAs($creator)
            ->deleteJson("/api/expenses/{$expense->id}/attachments/{$attachment->id}")
            ->assertStatus(422);

        $this->assertSame(1, ExpenseAttachment::count());
    }

    public function test_attachment_upload_allowed_while_submitted(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $creator, 'SUBMITTED');

        $this->actingAs($creator)
            ->postJson("/api/expenses/{$expense->id}/attachments", [
                'file' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertStatus(201);
    }

    public function test_manager_can_still_attach_to_approved_expense(): void
    {
        [$company] = $this->setupScope();
        $creator = $this->makeUser($company, 'clerk', ['expense.create']);
        $manager = $this->makeUser($company, 'manager', ['expense.manage']);
        $expense = $this->makeExpense($company, $creator, 'APPROVED');

        $this->actingAs($manager)
            ->postJson("/api/expenses/{$expense->id}/attachments", [
                'file' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertStatus(201);
    }

    // ---- E6 -----------------------------------------------------------------

    private function makePayment(Expense $expense, User $actor, float $amount): ExpensePayment
    {
        $payment = ExpensePayment::create([
            'company_id' => $expense->company_id,
            'payment_no' => ExpensePayment::generatePaymentNo(),
            'expense_id' => $expense->id,
            'payment_date' => now()->toDateString(),
            'amount' => $amount,
            'payment_method' => 'BANK_TRANSFER',
            'created_by' => $actor->id,
        ]);

        $expense->recomputePaymentStatus();

        return $payment;
    }

    public function test_payment_delete_audit_carries_the_payment_snapshot(): void
    {
        [$company] = $this->setupScope();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $expense = $this->makeExpense($company, $admin, 'APPROVED');
        $payment = $this->makePayment($expense, $admin, 40);

        $this->actingAs($admin)
            ->deleteJson("/api/expenses/{$expense->id}/payments/{$payment->id}")
            ->assertStatus(200);

        $audit = AuditLog::where('action', 'payment_deleted')->latest('id')->firstOrFail();
        $old = $audit->old_values;
        $this->assertIsArray($old);
        $this->assertSame($payment->id, $old['id']);
        $this->assertSame(40.0, (float) $old['amount']);
        $this->assertSame($payment->id, $audit->new_values['id']);
    }

    public function test_payment_update_audit_carries_old_values(): void
    {
        [$company] = $this->setupScope();
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $expense = $this->makeExpense($company, $admin, 'APPROVED');
        $payment = $this->makePayment($expense, $admin, 40);

        $this->actingAs($admin)
            ->putJson("/api/expenses/{$expense->id}/payments/{$payment->id}", [
                'payment_date' => now()->toDateString(),
                'amount' => 55,
                'payment_method' => 'BANK_TRANSFER',
            ])
            ->assertStatus(200);

        $audit = AuditLog::where('action', 'payment_updated')->latest('id')->firstOrFail();
        $this->assertSame(40.0, (float) $audit->old_values['amount']);
        $this->assertSame(55.0, (float) $audit->new_values['amount']);
    }

    // ---- E7 -----------------------------------------------------------------

    public function test_backdated_expense_requires_permission(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create']);

        $response = $this->actingAs($clerk)->postJson('/api/expenses', [
            'expense_date' => now()->subDays(5)->toDateString(),
            'description' => 'Old receipt',
            'amount' => 30,
            'status' => 'DRAFT',
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('backdate_denied'));
        $this->assertSame(0, Expense::count());
    }

    public function test_backdated_expense_allowed_with_permission(): void
    {
        [$company] = $this->setupScope();
        $manager = $this->makeUser($company, 'manager', ['expense.create', 'expense.backdate']);

        $this->actingAs($manager)->postJson('/api/expenses', [
            'expense_date' => now()->subDays(5)->toDateString(),
            'description' => 'Old receipt',
            'amount' => 30,
            'status' => 'DRAFT',
        ])->assertStatus(201);
    }

    public function test_backdated_expense_update_requires_permission(): void
    {
        [$company] = $this->setupScope();
        $clerk = $this->makeUser($company, 'clerk', ['expense.create', 'expense.edit']);
        $expense = $this->makeExpense($company, $clerk);

        $payload = $this->editPayload();
        $payload['expense_date'] = now()->subDays(10)->toDateString();

        $this->actingAs($clerk)
            ->putJson("/api/expenses/{$expense->id}", $payload)
            ->assertStatus(422);

        $this->assertSame(now()->toDateString(), $expense->fresh()->expense_date->toDateString());
    }

    public function test_backdated_payment_requires_permission(): void
    {
        [$company] = $this->setupScope();
        $payer = $this->makeUser($company, 'payer', ['expense.pay']);
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $expense = $this->makeExpense($company, $admin, 'APPROVED');

        $response = $this->actingAs($payer)->postJson("/api/expenses/{$expense->id}/payments", [
            'payment_date' => now()->subDays(5)->toDateString(),
            'amount' => 30,
            'payment_method' => 'BANK_TRANSFER',
        ]);

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('backdate_denied'));
        $this->assertSame(0, ExpensePayment::count());
    }
}
