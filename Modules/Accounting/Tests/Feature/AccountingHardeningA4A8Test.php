<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * A4: account-mapping changes write an audit row with old/new account ids.
 * A5: fund transfers are audited.
 * A6: period close/reopen is audited; reopen requires a reason and keeps
 *     the close evidence instead of wiping it.
 * A7: maker-checker — manual journals/transfers/deposits/withdrawals land
 *     as drafts and only post once a second user approves; group/inactive
 *     accounts are rejected; deposit contra is restricted to equity/liability.
 * A8: payment-account linking and the unlinked list enforce branch access.
 */
class AccountingHardeningA4A8Test extends TestCase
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
        AccountingSeeder::seedForCompany($company->id);

        return [$user, $company];
    }

    private function restrictedUser(Company $company, ?Branch $assigned, array $permissions): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped' . uniqid(), 'status' => 'active']);
        $role->permissions()->attach(
            collect($permissions)->map(fn ($code) =>
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            )
        );

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);
        if ($assigned) {
            $user->branches()->attach($assigned->id);
        }

        return $user;
    }

    private function leafAccount(Company $company, string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    // ── A4 ───────────────────────────────────────────────────────────────

    public function test_mapping_update_writes_audit_with_old_and_new_values(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $bank = $this->leafAccount($company, '1020');

        $before = AccountMapping::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('key', 'tender.cash')->first();

        $this->actingAs($user)->putJson('accounting/api/account-mappings', [
            'mappings' => [
                ['key' => 'tender.cash', 'account_id' => $bank->id, 'branch_id' => null],
            ],
        ])->assertOk();

        $audit = AuditLog::where('module', 'account_mapping')->latest('id')->first();
        $this->assertNotNull($audit, 'Mapping change must be audited');
        $this->assertSame($before->account_id, $audit->old_values['tender.cash']);
        $this->assertSame($bank->id, $audit->new_values['tender.cash']);
        $this->assertSame($user->id, $audit->user_id);
    }

    public function test_mapping_rejects_group_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $group = $this->leafAccount($company, '1000'); // asset_group

        $this->actingAs($user)->putJson('accounting/api/account-mappings', [
            'mappings' => [
                ['key' => 'tender.cash', 'account_id' => $group->id, 'branch_id' => null],
            ],
        ])->assertUnprocessable();
    }

    // ── A5 ───────────────────────────────────────────────────────────────

    public function test_transfer_is_drafted_and_audited(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');
        $bank = $this->leafAccount($company, '1020');
        $cash->update(['current_balance' => 1000]);

        $this->actingAs($user)->postJson('accounting/api/account-transfers', [
            'from_account_id' => $cash->id,
            'to_account_id' => $bank->id,
            'amount' => 250,
            'entry_date' => '2026-09-20',
            'memo' => 'Banking the float',
        ])->assertCreated();

        $journal = Journal::withoutGlobalScopes()->where('source_type', 'fund_transfer')->latest('id')->first();
        $this->assertSame('draft', $journal->status, 'Transfers must land as drafts pending approval');
        $this->assertSame(1000.0, (float) $cash->fresh()->current_balance, 'Drafts must not move balances');

        $audit = AuditLog::where('module', 'accounting_journal')
            ->where('action', 'fund_transfer_drafted')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(250.0, (float) $audit->new_values['amount']);
        $this->assertSame($cash->id, $audit->new_values['from_account_id']);
        $this->assertSame($bank->id, $audit->new_values['to_account_id']);
    }

    // ── A6 ───────────────────────────────────────────────────────────────

    public function test_period_close_and_reopen_are_audited_with_reason(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('accounting/api/accounting-periods/close', [
            'year' => 2026, 'month' => 8,
        ])->assertOk();

        $closeAudit = AuditLog::where('module', 'acc_period')->where('action', 'closed')->latest('id')->first();
        $this->assertNotNull($closeAudit, 'Closing a period must be audited');
        $this->assertSame('2026-8', $closeAudit->subject_name);
        $this->assertSame($user->id, $closeAudit->user_id);

        // Reopen without a reason is rejected — the reason is the control.
        $this->actingAs($user)->postJson('accounting/api/accounting-periods/reopen', [
            'year' => 2026, 'month' => 8,
        ])->assertUnprocessable();

        $this->actingAs($user)->postJson('accounting/api/accounting-periods/reopen', [
            'year' => 2026, 'month' => 8,
            'reason' => 'Audit adjustment required for invoice correction',
        ])->assertOk();

        $period = AccPeriod::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $this->assertNotNull($period->closed_at, 'Reopen must NOT erase the close evidence');
        $this->assertNotNull($period->reopened_at);
        $this->assertSame($user->id, $period->reopened_by);
        $this->assertSame('Audit adjustment required for invoice correction', $period->reopen_reason);
        $this->assertFalse($period->isClosed());

        $reopenAudit = AuditLog::where('module', 'acc_period')->where('action', 'reopened')->latest('id')->first();
        $this->assertNotNull($reopenAudit);
        $this->assertStringContainsString('Audit adjustment', $reopenAudit->description);
        $this->assertSame($user->id, $reopenAudit->user_id);
    }

    public function test_reopened_period_accepts_postings_again(): void
    {
        [, $company] = $this->setupCompanyScope();

        AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'year' => 2026, 'month' => 7,
            'closed_at' => now()->subDay(), 'closed_by' => 1,
            'reopened_at' => now(), 'reopened_by' => 1, 'reopen_reason' => 'Late invoice',
        ]);

        $ledger = app(LedgerService::class);
        $journal = $ledger->post([
            'company_id' => $company->id,
            'entry_date' => '2026-07-15',
            'lines' => [
                ['account_id' => $this->leafAccount($company, '1010')->id, 'debit' => 10],
                ['account_id' => $this->leafAccount($company, '3100')->id, 'credit' => 10],
            ],
        ]);

        $this->assertSame('posted', $journal->status);
    }

    // ── A7 ───────────────────────────────────────────────────────────────

    private function draftManualJournal(User $user, Company $company, array $overrides = [])
    {
        $cash = $this->leafAccount($company, '1010');
        $revenue = $this->leafAccount($company, '4100');

        return $this->actingAs($user)->postJson('accounting/api/journals', array_merge([
            'entry_date' => '2026-09-20',
            'memo' => 'Adjustment',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100],
                ['account_id' => $revenue->id, 'credit' => 100],
            ],
        ], $overrides));
    }

    public function test_manual_journal_lands_as_draft_and_approves_to_posted(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');

        $res = $this->draftManualJournal($user, $company);
        $res->assertCreated();

        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));
        $this->assertSame('draft', $journal->status);
        $this->assertSame(0.0, (float) $cash->fresh()->current_balance, 'Draft must not touch balances');

        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/approve")->assertOk();

        $journal = $journal->fresh();
        $this->assertSame('posted', $journal->status);
        $this->assertSame($user->id, $journal->approved_by);
        $this->assertSame(100.0, (float) $cash->fresh()->current_balance);

        // Draft→approved is audited.
        $this->assertNotNull(AuditLog::where('module', 'accounting_journal')
            ->where('action', 'approved')->where('subject_id', $journal->id)->first());
    }

    public function test_non_admin_cannot_self_approve(): void
    {
        [, $company] = $this->setupCompanyScope();
        $maker = $this->restrictedUser($company, null, ['journals.create', 'journals.approve']);

        $res = $this->draftManualJournal($maker, $company);
        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));
        $this->assertSame('draft', $journal->status);

        $this->actingAs($maker)->postJson("accounting/api/journals/{$journal->id}/approve")
            ->assertForbidden();

        $this->assertSame('draft', $journal->fresh()->status);
    }

    public function test_approver_without_permission_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $maker = $this->restrictedUser($company, null, ['journals.create']);
        $approver = $this->restrictedUser($company, null, ['journals.view']);

        $res = $this->draftManualJournal($maker, $company);
        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));

        $this->actingAs($approver)->postJson("accounting/api/journals/{$journal->id}/approve")
            ->assertForbidden();
    }

    public function test_draft_is_excluded_from_reports_and_can_be_discarded(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');

        $res = $this->draftManualJournal($admin, $company);
        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));

        // Trial balance only counts posted lines.
        $tb = collect($this->actingAs($admin)
            ->getJson('accounting/api/accounting/reports/trial-balance')->json('data'));
        $this->assertSame(0.0, (float) ($tb->firstWhere('account_number', '1010')['total_debit'] ?? 0));

        // Discard removes the draft entirely — it never touched the ledger.
        $this->actingAs($admin)->deleteJson("accounting/api/journals/{$journal->id}")->assertOk();
        $this->assertNull(Journal::withoutGlobalScopes()->find($journal->id));
        $this->assertNotNull(AuditLog::where('module', 'accounting_journal')
            ->where('action', 'draft_discarded')->first());
    }

    public function test_posted_journal_cannot_be_deleted(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $journal = app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => '2026-09-20',
            'lines' => [
                ['account_id' => $this->leafAccount($company, '1010')->id, 'debit' => 50],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 50],
            ],
        ]);

        $this->actingAs($admin)->deleteJson("accounting/api/journals/{$journal->id}")
            ->assertUnprocessable();
        $this->assertNotNull($journal->fresh());
    }

    public function test_manual_journal_rejects_group_and_inactive_accounts(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $group = $this->leafAccount($company, '1000');
        $cash = $this->leafAccount($company, '1010');

        $this->draftManualJournal($user, $company, [
            'lines' => [
                ['account_id' => $group->id, 'debit' => 100],
                ['account_id' => $cash->id, 'credit' => 100],
            ],
        ])->assertUnprocessable();

        $inactive = $this->leafAccount($company, '1060');
        $inactive->update(['is_active' => false]);
        $this->draftManualJournal($user, $company, [
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100],
                ['account_id' => $inactive->id, 'credit' => 100],
            ],
        ])->assertUnprocessable();
    }

    public function test_deposit_rejects_income_contra_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'account_number' => '9100',
            'name' => 'Till Bank', 'account_type' => 'asset', 'account_sub_type' => 'bank',
            'is_payment_account' => true, 'is_active' => true,
        ]);
        $income = $this->leafAccount($company, '4100');

        $this->actingAs($user)->postJson('accounting/api/payment-accounts/deposit', [
            'account_id' => $account->id,
            'credit_account_id' => $income->id,
            'amount' => 500,
            'entry_date' => '2026-09-20',
        ])->assertUnprocessable();
    }

    public function test_deposit_requires_payments_manage_permission(): void
    {
        [, $company] = $this->setupCompanyScope();
        $user = $this->restrictedUser($company, null, ['journals.create']); // no payments.manage
        $account = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'account_number' => '9101',
            'name' => 'Till Bank', 'account_type' => 'asset', 'account_sub_type' => 'bank',
            'is_payment_account' => true, 'is_active' => true,
        ]);

        $this->actingAs($user)->postJson('accounting/api/payment-accounts/deposit', [
            'account_id' => $account->id,
            'credit_account_id' => $this->leafAccount($company, '3100')->id,
            'amount' => 10,
            'entry_date' => '2026-09-20',
        ])->assertForbidden();
    }

    // ── A8 ───────────────────────────────────────────────────────────────

    public function test_link_rejects_payment_in_unassigned_branch(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $assigned = Branch::create(['company_id' => $company->id, 'name' => 'Mine', 'is_active' => true]);
        $foreign = Branch::create(['company_id' => $company->id, 'name' => 'Theirs', 'is_active' => true]);
        $user = $this->restrictedUser($company, $assigned, ['payments.manage']);

        $sale = Sale::create([
            'company_id' => $company->id, 'branch_id' => $foreign->id,
            'invoice_no' => 'INV-' . uniqid(), 'sale_date' => '2026-09-20',
            'status' => 'COMPLETED', 'payment_status' => 'UNPAID',
            'grand_total' => 100, 'amount_paid' => 0, 'balance_due' => 100,
        ]);
        $payment = SalePayment::create([
            'company_id' => $company->id, 'branch_id' => $foreign->id,
            'payment_no' => 'SP-' . uniqid(), 'sale_id' => $sale->id,
            'payment_date' => '2026-09-20', 'amount' => 100, 'payment_method' => 'CASH',
        ]);

        $account = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'account_number' => '9102',
            'name' => 'Till', 'account_type' => 'asset', 'account_sub_type' => 'bank',
            'is_payment_account' => true, 'is_active' => true,
        ]);

        $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $payment->id,
            'account_id' => $account->id,
        ])->assertForbidden();

        // The unlinked list must also hide foreign-branch payments.
        $rows = collect($this->actingAs($user)
            ->getJson('accounting/api/payment-accounts/unlinked')->json('data'));
        $this->assertNotContains($payment->id, $rows->pluck('source_id'));
    }

    // ── A9 ───────────────────────────────────────────────────────────────

    public function test_account_type_cannot_change_with_journal_history(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');

        app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => '2026-09-20',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 50],
                ['account_id' => $this->leafAccount($company, '4100')->id, 'credit' => 50],
            ],
        ]);

        // Reclassifying asset → income would reinterpret every historical
        // balance — must be refused.
        $this->actingAs($user)->putJson("accounting/api/accounts/{$cash->id}", [
            'account_number' => '1010',
            'name' => $cash->name,
            'account_type' => 'income',
        ])->assertUnprocessable();

        $this->assertSame('asset', $cash->fresh()->account_type);

        // Renames are still fine — only semantics are frozen.
        $this->actingAs($user)->putJson("accounting/api/accounts/{$cash->id}", [
            'account_number' => '1010',
            'name' => 'Cash on Hand (Main)',
            'account_type' => 'asset',
        ])->assertOk();
    }

    public function test_account_type_changes_freely_without_history(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'account_number' => '9200',
            'name' => 'Fresh', 'account_type' => 'expense',
            'account_sub_type' => 'operating', 'is_active' => true,
        ]);

        $this->actingAs($user)->putJson("accounting/api/accounts/{$account->id}", [
            'account_number' => '9200',
            'name' => 'Fresh',
            'account_type' => 'asset',
        ])->assertOk();
    }

    // ── A10 ──────────────────────────────────────────────────────────────

    public function test_purchase_payment_journal_branch_backfill_sql(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Depot', 'is_active' => true]);

        $supplier = \App\Models\POSbot\Supplier::create(['company_id' => $company->id, 'name' => 'S', 'code' => 'S' . uniqid()]);
        $po = \App\Models\POSbot\PurchaseOrder::create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'po_number' => 'PO-' . uniqid(), 'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED', 'order_date' => '2026-08-01',
            'grand_total' => 100, 'payment_status' => 'UNPAID', 'total_paid' => 0, 'balance_due' => 100,
        ]);
        $payment = \App\Models\POSbot\PurchasePayment::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'payment_no' => 'PAY-' . uniqid(), 'purchase_order_id' => $po->id,
            'payment_date' => '2026-08-02', 'amount' => 100, 'payment_method' => 'CASH',
        ]);

        // Simulate a legacy journal posted before purchase_payments had branch_id.
        $journal = app(LedgerService::class)->post([
            'company_id' => $company->id,
            'entry_date' => '2026-08-02',
            'source_type' => 'purchase_payment',
            'source_id' => $payment->id,
            'lines' => [
                ['account_id' => $this->leafAccount($company, '2100')->id, 'debit' => 100],
                ['account_id' => $this->leafAccount($company, '1010')->id, 'credit' => 100],
            ],
        ]);
        $journal->update(['branch_id' => null]);

        // Re-run the migration's backfill statement (portable correlated update).
        \Illuminate\Support\Facades\DB::table('acc_journals as j')
            ->where('j.source_type', 'purchase_payment')
            ->whereNull('j.branch_id')
            ->whereExists(fn ($q) => $q->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('purchase_payments as p')
                ->whereColumn('p.id', 'j.source_id')
                ->whereNotNull('p.branch_id'))
            ->update(['branch_id' => \Illuminate\Support\Facades\DB::raw('(SELECT p2.branch_id FROM purchase_payments p2 WHERE p2.id = j.source_id)')]);

        $this->assertSame($branch->id, $journal->fresh()->branch_id);
    }

    // ── A11 ──────────────────────────────────────────────────────────────

    public function test_manual_journal_replay_returns_same_draft(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');
        $revenue = $this->leafAccount($company, '4100');

        $payload = [
            'entry_date' => '2026-09-20',
            'client_request_id' => 'req-test-' . uniqid(),
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 75],
                ['account_id' => $revenue->id, 'credit' => 75],
            ],
        ];

        $first = $this->actingAs($user)->postJson('accounting/api/journals', $payload);
        $first->assertCreated();

        // A retried submission — same client_request_id — returns the
        // original draft instead of booking a second one.
        $second = $this->actingAs($user)->postJson('accounting/api/journals', $payload);
        $second->assertOk();
        $this->assertTrue($second->json('deduplicated'));
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Journal::withoutGlobalScopes()
            ->where('source_type', 'manual_journal')->count());
    }

    public function test_transfer_replay_is_deduplicated(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');
        $bank = $this->leafAccount($company, '1020');
        $cash->update(['current_balance' => 500]);

        $payload = [
            'from_account_id' => $cash->id,
            'to_account_id' => $bank->id,
            'amount' => 100,
            'entry_date' => '2026-09-20',
            'client_request_id' => 'req-transfer-' . uniqid(),
        ];

        $this->actingAs($user)->postJson('accounting/api/account-transfers', $payload)->assertCreated();
        $second = $this->actingAs($user)->postJson('accounting/api/account-transfers', $payload);

        $second->assertOk();
        $this->assertTrue($second->json('deduplicated'));
        $this->assertSame(1, Journal::withoutGlobalScopes()
            ->where('source_type', 'fund_transfer')->count());
    }

    // ── A12 ──────────────────────────────────────────────────────────────

    public function test_manual_journal_rejects_future_and_preclose_dates(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = $this->leafAccount($company, '1010');
        $revenue = $this->leafAccount($company, '4100');
        $lines = [
            ['account_id' => $cash->id, 'debit' => 10],
            ['account_id' => $revenue->id, 'credit' => 10],
        ];

        // Future-dated manual entries are refused outright.
        $this->actingAs($user)->postJson('accounting/api/journals', [
            'entry_date' => now()->addMonth()->toDateString(),
            'lines' => $lines,
        ])->assertUnprocessable();

        // Once a period is closed, entries cannot predate the close boundary.
        AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'year' => 2026, 'month' => 2,
            'closed_at' => now(), 'closed_by' => $user->id,
        ]);

        $this->actingAs($user)->postJson('accounting/api/journals', [
            'entry_date' => '2026-01-15',
            'lines' => $lines,
        ])->assertUnprocessable();

        // Inside the closed period itself → also refused (period guard).
        $this->actingAs($user)->postJson('accounting/api/journals', [
            'entry_date' => '2026-02-15',
            'lines' => $lines,
        ])->assertUnprocessable();
    }

    // ── A8 ───────────────────────────────────────────────────────────────

    public function test_link_succeeds_for_assigned_branch_payment(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $assigned = Branch::create(['company_id' => $company->id, 'name' => 'Mine', 'is_active' => true]);
        $user = $this->restrictedUser($company, $assigned, ['payments.manage']);
        Session::put('current_branch_id', $assigned->id);

        $sale = Sale::create([
            'company_id' => $company->id, 'branch_id' => $assigned->id,
            'invoice_no' => 'INV-' . uniqid(), 'sale_date' => '2026-09-20',
            'status' => 'COMPLETED', 'payment_status' => 'UNPAID',
            'grand_total' => 60, 'amount_paid' => 0, 'balance_due' => 60,
        ]);
        $payment = SalePayment::create([
            'company_id' => $company->id, 'branch_id' => $assigned->id,
            'payment_no' => 'SP-' . uniqid(), 'sale_id' => $sale->id,
            'payment_date' => '2026-09-20', 'amount' => 60, 'payment_method' => 'CASH',
        ]);

        $account = Account::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $assigned->id, 'account_number' => '9103',
            'name' => 'Branch Till', 'account_type' => 'asset', 'account_sub_type' => 'bank',
            'is_payment_account' => true, 'is_active' => true,
        ]);

        $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $payment->id,
            'account_id' => $account->id,
        ])->assertOk();

        $this->assertSame($account->id, $payment->fresh()->payment_account_id);
    }
}
