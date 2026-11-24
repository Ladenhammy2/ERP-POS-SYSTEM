<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;
use App\Models\POSbot\ExpensePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantExpenseToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    private function scopedUser(Company $company, array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    /** Approved expense through the real lifecycle: create(submitted) → approve. */
    private function approvedExpense(User $actor, array $extra = []): Expense
    {
        $res = $this->confirm('create_expense', array_merge([
            'description' => 'October electricity bill',
            'amount' => 200,
            'status' => 'submitted',
        ], $extra), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $e = Expense::latest('id')->firstOrFail();
        $res2 = $this->confirm('approve_expense', ['expense' => $e->expense_number], $actor);
        $this->assertArrayNotHasKey('error', $res2, json_encode($res2));
        return $e->fresh();
    }

    // =====================================================================

    public function test_category_crud_full_cycle(): void
    {
        [$actor, $company] = $this->context();

        // Create — preview writes nothing.
        $preview = ToolCatalog::execute('create_expense_category', [
            'name' => 'Utilities', 'code' => 'UTL', 'description' => 'Power, water, internet',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, ExpenseCategory::count());

        $done = ToolCatalog::execute('create_expense_category', [
            'name' => 'Utilities', 'code' => 'UTL', 'description' => 'Power, water, internet',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $cat = ExpenseCategory::firstOrFail();
        $this->assertSame('Utilities', $cat->name);
        $this->assertSame('UTL', $cat->code);
        $this->assertSame('active', $cat->status);

        // Sub-category under it.
        $this->confirm('create_expense_category', ['name' => 'Electricity', 'parent' => 'Utilities'], $actor);
        $this->assertSame($cat->id, ExpenseCategory::where('name', 'Electricity')->first()->parent_id);

        // Duplicate name refused early.
        $dupe = ToolCatalog::execute('create_expense_category', ['name' => 'utilities'], $actor);
        $this->assertStringContainsStringIgnoringCase('already exists', $dupe['summary']);

        // Get — full data incl. children.
        $get = ToolCatalog::execute('get_expense_category', ['category' => 'UTL'], $actor);
        $this->assertStringContainsString('Utilities', $get['summary']);
        $this->assertSame(['Electricity'], $get['data']['children']);

        // Update — merged fields.
        $upd = $this->confirm('update_expense_category', [
            'category' => 'Utilities', 'description' => 'Utility bills', 'status' => 'inactive',
        ], $actor);
        $this->assertArrayNotHasKey('error', $upd, json_encode($upd));
        $this->assertSame('inactive', $cat->fresh()->status);
        $this->assertSame('Utility bills', $cat->fresh()->description);

        // Delete refused while the child exists; then clean delete.
        $blocked = ToolCatalog::execute('delete_expense_category', ['category' => 'Utilities'], $actor);
        $this->assertStringContainsStringIgnoringCase('child', $blocked['summary']);
        $this->confirm('delete_expense_category', ['category' => 'Electricity'], $actor);
        $this->confirm('delete_expense_category', ['category' => 'Utilities'], $actor);
        $this->assertSame(0, ExpenseCategory::count());
    }

    public function test_category_delete_refused_when_expense_uses_it(): void
    {
        [$actor, $company] = $this->context();
        $this->confirm('create_expense_category', ['name' => 'Rent'], $actor);
        $this->confirm('create_expense', ['description' => 'Shop rent', 'amount' => 500, 'category' => 'Rent'], $actor);

        $res = ToolCatalog::execute('delete_expense_category', ['category' => 'Rent'], $actor);
        $this->assertStringContainsStringIgnoringCase('expense', $res['summary']);
        $this->assertStringContainsStringIgnoringCase('Cannot delete', $res['summary']);
    }

    public function test_expense_lifecycle_and_analytics(): void
    {
        [$actor, $company] = $this->context();
        $this->confirm('create_expense_category', ['name' => 'Utilities', 'code' => 'UTL'], $actor);

        // Create as draft — preview writes nothing.
        $preview = ToolCatalog::execute('create_expense', [
            'description' => 'October electricity bill', 'amount' => 145.50,
            'category' => 'UTL', 'payee' => 'Power Corp', 'reference_no' => 'INV-778',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, Expense::count());

        $done = ToolCatalog::execute('create_expense', [
            'description' => 'October electricity bill', 'amount' => 145.50,
            'category' => 'UTL', 'payee' => 'Power Corp', 'reference_no' => 'INV-778',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $e = Expense::firstOrFail();
        $this->assertSame('DRAFT', $e->status);
        $this->assertSame(ExpenseCategory::where('name', 'Utilities')->first()->id, $e->category_id);
        $this->assertSame(145.5, (float) $e->amount);
        $this->assertSame('UNPAID', $e->payment_status);

        // Duplicate reference is flagged — the message names the guard.
        $dup = ToolCatalog::execute('create_expense', [
            'description' => 'Another', 'amount' => 10, 'reference_no' => 'INV-778',
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('already exists', $dup['summary']);

        // Update the draft — merged.
        $upd = $this->confirm('update_expense', [
            'expense' => $e->expense_number, 'amount' => 150, 'notes' => 'meter 44',
        ], $actor);
        $this->assertArrayNotHasKey('error', $upd, json_encode($upd));
        $this->assertSame(150.0, (float) $e->fresh()->amount);

        // Submit → approve.
        $sub = $this->confirm('submit_expense', ['expense' => $e->expense_number], $actor);
        $this->assertSame('SUBMITTED', $e->fresh()->status);
        $app = $this->confirm('approve_expense', ['expense' => $e->expense_number], $actor);
        $this->assertArrayNotHasKey('error', $app, json_encode($app));
        $this->assertSame('APPROVED', $e->fresh()->status);

        // Pay it — non-cash avoids the drawer requirement.
        $pay = $this->confirm('record_expense_payment', [
            'expense' => $e->expense_number, 'amount' => 150, 'method' => 'bank transfer',
        ], $actor);
        $this->assertArrayNotHasKey('error', $pay, json_encode($pay));
        $e = $e->fresh();
        $this->assertSame('PAID', $e->payment_status);
        $this->assertSame(150.0, (float) $e->amount_paid);
        $this->assertNotNull($pay['data']['payment_no'] ?? null);

        // Reads.
        $list = ToolCatalog::execute('list_expenses', ['category' => 'Utilities'], $actor);
        $this->assertSame(1, count($list['table']['rows']));
        $this->assertSame(150.0, (float) $list['table']['rows'][0]['amount']);

        $get = ToolCatalog::execute('get_expense', ['expense' => $e->expense_number], $actor);
        $this->assertStringContainsString('paid', $get['summary']);
        $this->assertSame(1, count($get['data']['payments']));

        $pays = ToolCatalog::execute('list_expense_payments', ['expense' => $e->expense_number], $actor);
        $this->assertSame(1, count($pays['table']['rows']));

        $sum = ToolCatalog::execute('expenses_summary', [], $actor);
        $this->assertSame(150.0, (float) $sum['data']['totalPaid']);

        $break = ToolCatalog::execute('expense_breakdown', [], $actor);
        $this->assertSame(150.0, (float) $break['table']['rows'][0]['amount']);
        $this->assertSame('Utilities', $break['table']['rows'][0]['category']);
    }

    public function test_payment_update_delete_and_cancel_guards(): void
    {
        [$actor, $company] = $this->context();
        $e = $this->approvedExpense($actor);

        // Overpay refused at preview.
        $over = ToolCatalog::execute('record_expense_payment', [
            'expense' => $e->expense_number, 'amount' => 250, 'method' => 'bank transfer',
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('exceeds', $over['summary']);
        $this->assertSame(0, ExpensePayment::count());

        $pay = $this->confirm('record_expense_payment', [
            'expense' => $e->expense_number, 'amount' => 80, 'method' => 'bank transfer',
        ], $actor);
        $pNo = $pay['data']['payment_no'];
        $this->assertSame('PARTIALLY_PAID', $e->fresh()->payment_status);

        // Edit the payment — bump to the full balance.
        $upd = $this->confirm('update_expense_payment', [
            'expense' => $e->expense_number, 'payment' => $pNo, 'amount' => 200,
        ], $actor);
        $this->assertArrayNotHasKey('error', $upd, json_encode($upd));
        $this->assertSame('PAID', $e->fresh()->payment_status);

        // Delete re-opens the balance.
        $del = $this->confirm('delete_expense_payment', [
            'expense' => $e->expense_number, 'payment' => $pNo,
        ], $actor);
        $this->assertArrayNotHasKey('error', $del, json_encode($del));
        $this->assertSame('UNPAID', $e->fresh()->payment_status);
        $this->assertSame(0, ExpensePayment::count());

        // Now cancellable — with a reason, then it drops out of spend totals.
        $missing = ToolCatalog::execute('cancel_expense', ['expense' => $e->expense_number], $actor);
        $this->assertStringContainsStringIgnoringCase('reason', $missing['summary']);
        $can = $this->confirm('cancel_expense', ['expense' => $e->expense_number, 'reason' => 'entered twice'], $actor);
        $this->assertSame('CANCELLED', $e->fresh()->status);
        $sum = ToolCatalog::execute('expenses_summary', [], $actor);
        $this->assertSame(0.0, (float) $sum['data']['totalOutstanding']);
    }

    public function test_approve_reject_segregation_of_duties(): void
    {
        [$actor, $company] = $this->context();

        // A creator WITHOUT expense.manage cannot approve their own claim.
        $creator = $this->scopedUser($company, ['expense.create', 'expense.edit', 'expense.approve']);
        $this->actingAs($creator);
        $res = $this->confirm('create_expense', [
            'description' => 'Fuel for delivery', 'amount' => 60, 'status' => 'submitted',
        ], $creator);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $e = Expense::latest('id')->firstOrFail();
        $this->assertSame('SUBMITTED', $e->status);

        $self = ToolCatalog::execute('approve_expense', ['expense' => $e->expense_number], $creator);
        $this->assertStringContainsStringIgnoringCase('cannot approve', $self['summary']);
        $this->assertSame('SUBMITTED', $e->fresh()->status);

        // A different approver can — and can also reject with a reason.
        $approver = $this->scopedUser($company, ['expense.approve']);
        $this->actingAs($approver);
        $rej = $this->confirm('reject_expense', [
            'expense' => $e->expense_number, 'reason' => 'no receipt attached',
        ], $approver);
        $this->assertArrayNotHasKey('error', $rej, json_encode($rej));
        $this->assertSame('REJECTED', $e->fresh()->status);
        $this->assertSame('no receipt attached', $e->fresh()->rejection_reason);
    }

    public function test_edit_other_users_draft_refused(): void
    {
        [$actor, $company] = $this->context();
        $owner = $this->scopedUser($company, ['expense.create', 'expense.edit']);
        $this->actingAs($owner);
        $res = $this->confirm('create_expense', ['description' => 'Office tea', 'amount' => 15], $owner);
        $e = Expense::latest('id')->firstOrFail();

        $other = $this->scopedUser($company, ['expense.edit']);
        $this->actingAs($other);
        $res2 = ToolCatalog::execute('update_expense', [
            'expense' => $e->expense_number, 'amount' => 99,
        ], $other);
        $this->assertStringContainsStringIgnoringCase('creator', $res2['summary']);
        $this->assertSame(15.0, (float) $e->fresh()->amount);
    }

    public function test_permissions_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $e = $this->approvedExpense($actor);

        $viewer = $this->scopedUser($company, ['expense.view']);
        $read = ToolCatalog::execute('list_expenses', [], $viewer);
        $this->assertArrayHasKey('table', $read);

        foreach ([
            'create_expense' => ['description' => 'x', 'amount' => 1],
            'update_expense' => ['expense' => $e->expense_number, 'amount' => 1],
            'approve_expense' => ['expense' => $e->expense_number],
            'reject_expense' => ['expense' => $e->expense_number, 'reason' => 'x'],
            'cancel_expense' => ['expense' => $e->expense_number, 'reason' => 'x'],
            'record_expense_payment' => ['expense' => $e->expense_number, 'amount' => 1],
            'create_expense_category' => ['name' => 'X'],
            'update_expense_category' => ['category' => 'X', 'name' => 'Y'],
            'delete_expense_category' => ['category' => 'X'],
        ] as $tool => $args) {
            $res = ToolCatalog::execute($tool, $args, $viewer);
            $this->assertArrayHasKey('error', $res, "{$tool} should be denied for a view-only user");
        }
        // Even the category READ needs manage_categories (mirrors the page).
        $catRead = ToolCatalog::execute('list_expense_categories', [], $viewer);
        $this->assertArrayHasKey('error', $catRead);
    }

    public function test_pending_confirmation_carries_resubmit_arguments(): void
    {
        [$actor, $company] = $this->context();
        ToolCatalog::execute('create_expense_category', ['name' => 'Travel'], $actor);
        $pending = ToolCatalog::pendingExpenseConfirmation($actor);
        $this->assertSame('create_expense_category', $pending['tool']);
        $this->assertSame($pending['confirm_token'], $pending['arguments']['confirm_token']);

        $done = ToolCatalog::execute($pending['tool'], $pending['arguments'], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame(1, ExpenseCategory::count());
    }

    public function test_idempotent_expense_create_does_not_duplicate(): void
    {
        [$actor, $company] = $this->context();
        $args = ['description' => 'Printer ink', 'amount' => 45, 'client_request_id' => 'retry-ink'];
        $first = $this->confirm('create_expense', $args, $actor);
        $this->assertArrayNotHasKey('error', $first, json_encode($first));

        $preview2 = ToolCatalog::execute('create_expense', $args, $actor);
        $done2 = ToolCatalog::execute('create_expense', $args + ['confirm_token' => $preview2['data']['confirm_token']], $actor);
        $this->assertTrue($done2['data']['replayed'] ?? false);
        $this->assertSame(1, Expense::count());
    }
}
