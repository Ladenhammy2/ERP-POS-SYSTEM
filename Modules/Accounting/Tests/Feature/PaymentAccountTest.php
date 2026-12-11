<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use App\Models\Company;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class PaymentAccountTest extends TestCase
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

    private function paymentAccount(Company $company, array $attrs = []): Account
    {
        return Account::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'account_number' => '9' . random_int(100, 999), // above seeded chart (5999)
            'name' => 'Second Bank ' . uniqid(),
            'account_type' => 'asset',
            'account_sub_type' => 'bank',
            'is_payment_account' => true,
            'is_active' => true,
        ], $attrs));
    }

    private function sale(Company $company, array $attrs = []): Sale
    {
        return Sale::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 500,
            'amount_paid' => 0,
            'balance_due' => 500,
        ], $attrs));
    }

    // ── index ────────────────────────────────────────────────────────────

    public function test_index_lists_only_flagged_accounts_with_total_liquidity(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $extra = $this->paymentAccount($company);
        $extra->update(['current_balance' => 250]);

        $res = $this->actingAs($user)->getJson('accounting/api/payment-accounts');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('id');
        $this->assertContains($extra->id, $ids);

        // Unflagged accounts must not appear.
        $nonPayment = Account::where('company_id', $company->id)
            ->where('is_payment_account', false)->first();
        if ($nonPayment) {
            $this->assertNotContains($nonPayment->id, $ids);
        }

        // Seeded tender accounts are flagged.
        $this->assertEquals(
            (float) Account::where('company_id', $company->id)->where('is_payment_account', true)->where('is_active', true)->sum('current_balance'),
            (float) $res->json('total_liquidity')
        );
    }

    public function test_index_is_company_scoped(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreign = Account::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'account_number' => '1010',
            'name' => 'Foreign Cash',
            'account_type' => 'asset',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/payment-accounts');

        $res->assertOk();
        $this->assertNotContains($foreign->id, collect($res->json('data'))->pluck('id'));
    }

    // ── deposit / withdraw ───────────────────────────────────────────────

    public function test_deposit_posts_balanced_journal_and_increases_balance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        // Leaf equity account — the 3000 group is rejected by validation.
        $contra = Account::where('company_id', $company->id)
            ->where('account_number', '3100')->firstOrFail();

        $res = $this->actingAs($user)->postJson('accounting/api/payment-accounts/deposit', [
            'account_id' => $account->id,
            'credit_account_id' => $contra->id,
            'amount' => 400,
            'entry_date' => '2026-09-20',
            'memo' => 'Capital injection',
        ]);

        $res->assertCreated();
        // Maker-checker: the entry lands as a draft — balances unchanged
        // until a second user approves it.
        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));
        $this->assertEquals('deposit', $journal->source_type);
        $this->assertEquals('draft', $journal->status);
        $this->assertEquals(0.0, (float) $account->fresh()->current_balance);

        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/approve")->assertOk();

        $this->assertEquals(400.0, (float) $account->fresh()->current_balance);
        $journal = $journal->fresh(['lines']);
        $debit = $journal->lines->firstWhere('account_id', $account->id);
        $credit = $journal->lines->firstWhere('account_id', $contra->id);
        $this->assertEquals(400.0, (float) $debit->debit);
        $this->assertEquals(400.0, (float) $credit->credit);
    }

    public function test_withdraw_posts_journal_and_decreases_balance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $account->update(['current_balance' => 500]);
        $contra = Account::where('company_id', $company->id)
            ->where('account_number', '5200')->firstOrFail();

        $res = $this->actingAs($user)->postJson('accounting/api/payment-accounts/withdraw', [
            'account_id' => $account->id,
            'debit_account_id' => $contra->id,
            'amount' => 200,
            'entry_date' => '2026-09-20',
        ]);

        $res->assertCreated();
        $journal = Journal::withoutGlobalScopes()->find($res->json('data.id'));
        $this->assertEquals('draft', $journal->status);

        $this->actingAs($user)->postJson("accounting/api/journals/{$journal->id}/approve")->assertOk();
        $this->assertEquals(300.0, (float) $account->fresh()->current_balance);
    }

    public function test_withdraw_rejected_when_balance_insufficient(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company); // zero balance
        $contra = Account::where('company_id', $company->id)
            ->where('account_number', '5200')->firstOrFail();

        $res = $this->actingAs($user)->postJson('accounting/api/payment-accounts/withdraw', [
            'account_id' => $account->id,
            'debit_account_id' => $contra->id,
            'amount' => 50,
            'entry_date' => '2026-09-20',
        ]);

        $res->assertUnprocessable();
        $this->assertEquals(0, Journal::withoutGlobalScopes()->where('source_type', 'withdrawal')->count());
    }

    // ── payment posting ──────────────────────────────────────────────────

    public function test_sale_payment_posts_debit_to_explicit_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'payment_no' => 'SP-T-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 120,
            'payment_method' => 'CASH',
            'payment_account_id' => $account->id,
            'created_by' => $user->id,
        ]);

        $journal = app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);

        $this->assertNotNull($journal);
        $debit = $journal->lines->firstWhere('account_id', $account->id);
        $this->assertNotNull($debit);
        $this->assertEquals(120.0, (float) $debit->debit);
    }

    public function test_sale_payment_falls_back_to_tender_mapping(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = Account::where('company_id', $company->id)
            ->where('account_number', '1010')->first();
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'payment_no' => 'SP-T-2',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 80,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);

        $journal = app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);

        $this->assertNotNull($journal);
        $debit = $journal->lines->firstWhere('account_id', $cash->id);
        $this->assertNotNull($debit, 'Expected fallback to tender.cash account 1010');
        $this->assertEquals(80.0, (float) $debit->debit);
    }

    public function test_cash_unlinked_posts_to_suspense_not_cash_on_hand(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = Account::where('company_id', $company->id)->where('account_number', '1010')->first();
        $suspense = Account::where('company_id', $company->id)->where('account_sub_type', 'suspense')->first();
        $this->assertNotNull($suspense);
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-CU-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 90,
            'payment_method' => 'CASH_UNLINKED',
            'created_by' => $user->id,
        ]);

        $journal = app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);

        $this->assertNotNull($journal);
        $this->assertEquals(90.0, (float) $journal->lines->firstWhere('account_id', $suspense->id)?->debit);
        $this->assertNull($journal->lines->firstWhere('account_id', $cash->id), 'Cash Unlinked must not touch Cash on Hand');
    }

    public function test_cash_unlinked_is_accepted_by_payment_endpoint(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);

        $res = $this->actingAs($user)->postJson("api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-20',
            'amount' => 50,
            'payment_method' => 'CASH_UNLINKED',
        ]);

        $res->assertCreated();
        $this->assertEquals('CASH_UNLINKED', SalePayment::where('sale_id', $sale->id)->first()->payment_method);
    }

    public function test_cash_unlinked_shows_in_unlinked_list_and_links(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $cash = Account::where('company_id', $company->id)->where('account_number', '1010')->first();
        $suspense = Account::where('company_id', $company->id)->where('account_sub_type', 'suspense')->first();
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-CU-2',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 45,
            'payment_method' => 'CASH_UNLINKED',
            'created_by' => $user->id,
        ]);
        app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);

        $res = $this->actingAs($user)->getJson('accounting/api/payment-accounts/unlinked');
        $res->assertOk();
        $row = collect($res->json('data'))->firstWhere('source_id', $payment->id);
        $this->assertNotNull($row, 'Cash Unlinked payment missing from the unlinked list');
        $this->assertEquals('CASH_UNLINKED', $row['payment_method']);
        $this->assertEquals('Suspense', $row['current_account']);

        // Link it to a real payment account — the journal must move off Suspense.
        $res = $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $payment->id,
            'account_id' => $account->id,
        ]);

        $res->assertOk();
        $reposted = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_sale_payment')
            ->where('source_id', $payment->id)
            ->where('status', 'posted')
            ->first();
        $this->assertEquals(45.0, (float) $reposted->lines->firstWhere('account_id', $account->id)?->debit);
        $this->assertNull($reposted->lines->firstWhere('account_id', $suspense->id));
        $this->assertNull($reposted->lines->firstWhere('account_id', $cash->id));
    }

    public function test_deleting_payment_reverses_journal_and_preserves_trail(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $account->update(['current_balance' => 1000]);
        // Deleting the payment raises balance_due — a walk-in due sale
        // fails the credit check, so the fixture names a customer.
        $customer = \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);
        $sale = $this->sale($company, ['customer_id' => $customer->id]);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-D-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 120,
            'payment_method' => 'CASH',
            'payment_account_id' => $account->id,
            'created_by' => $user->id,
        ]);
        $journal = app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);
        $this->assertEquals(1120.0, (float) $account->fresh()->current_balance);

        $res = $this->actingAs($user)->deleteJson("api/sales/{$sale->id}/payments/{$payment->id}");

        $res->assertOk();
        // Reversal trail: the original journal stays in the ledger marked
        // 'voided', linked to a posted mirror journal.
        $original = $journal->fresh();
        $this->assertEquals('voided', $original->status);
        $reversal = Journal::withoutGlobalScopes()
            ->where('source_type', 'journal_reversal')->where('source_id', $journal->id)
            ->where('status', 'posted')->first();
        $this->assertNotNull($reversal, 'Expected a posted mirror-reversal journal');
        $this->assertEquals($reversal->id, $original->reversed_by_journal_id);
        // Reversal lines mirror the original (debit/credit swapped).
        $this->assertEquals(120.0, (float) $reversal->lines->firstWhere('account_id', $account->id)->credit);
        // The account balance is unwound as if the payment never posted.
        $this->assertEquals(1000.0, (float) $account->fresh()->current_balance);
    }

    // ── validation ───────────────────────────────────────────────────────

    public function test_sale_payment_endpoint_rejects_non_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $notPayment = Account::where('company_id', $company->id)
            ->where('is_payment_account', false)
            ->where('is_active', true)
            ->first();
        $this->assertNotNull($notPayment);

        $res = $this->actingAs($user)->postJson("api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-20',
            'amount' => 50,
            'payment_method' => 'CASH',
            'payment_account_id' => $notPayment->id,
        ]);

        $res->assertUnprocessable();
        $this->assertEquals(0, SalePayment::where('sale_id', $sale->id)->count());
    }

    public function test_sale_payment_endpoint_rejects_foreign_company_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);

        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreign = Account::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'account_number' => '1010',
            'name' => 'Foreign Cash',
            'account_type' => 'asset',
            'is_payment_account' => true,
            'is_active' => true,
        ]);

        $res = $this->actingAs($user)->postJson("api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-20',
            'amount' => 50,
            'payment_method' => 'CASH',
            'payment_account_id' => $foreign->id,
        ]);

        $res->assertUnprocessable();
    }

    public function test_sale_payment_endpoint_accepts_flagged_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $sale = $this->sale($company);

        $res = $this->actingAs($user)->postJson("api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-20',
            'amount' => 50,
            'payment_method' => 'CASH',
            'payment_account_id' => $account->id,
        ]);

        $res->assertCreated();
        $this->assertEquals($account->id, SalePayment::where('sale_id', $sale->id)->first()->payment_account_id);
    }

    public function test_accounts_endpoint_payment_only_filter(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $extra = $this->paymentAccount($company);

        $res = $this->actingAs($user)->getJson('accounting/api/accounts?payment_only=1');

        $res->assertOk();
        $rows = collect($res->json('data'));
        $this->assertTrue($rows->every(fn ($a) => (bool) $a['is_payment_account']));
        $this->assertContains($extra->id, $rows->pluck('id'));
    }

    // ── method defaults + linking ────────────────────────────────────────

    public function test_method_defaults_resolve_tender_mappings(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cash = Account::where('company_id', $company->id)->where('account_number', '1010')->first();

        $res = $this->actingAs($user)->getJson('accounting/api/payment-accounts/method-defaults');

        $res->assertOk();
        $this->assertEquals($cash->id, $res->json('data.CASH'));
    }

    public function test_unlinked_lists_payments_without_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);

        $unlinked = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-U-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 60,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);
        $linked = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-U-2',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 40,
            'payment_method' => 'CASH',
            'payment_account_id' => $this->paymentAccount($company)->id,
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->getJson('accounting/api/payment-accounts/unlinked');

        $res->assertOk();
        $ids = collect($res->json('data'))->pluck('source_id');
        $this->assertContains($unlinked->id, $ids);
        $this->assertNotContains($linked->id, $ids);
        $this->assertEquals($res->json('count'), count($res->json('data')));
    }

    public function test_link_assigns_account_and_reposts_journal(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = $this->paymentAccount($company);
        $cash = Account::where('company_id', $company->id)->where('account_number', '1010')->first();
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-L-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 75,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);
        $original = app(\Modules\Accounting\Services\PostingService::class)->postSalePayment($payment);
        $this->assertNotNull($original->lines->firstWhere('account_id', $cash->id));

        $res = $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $payment->id,
            'account_id' => $account->id,
        ]);

        $res->assertOk();
        $this->assertTrue($res->json('data.journal_posted'));
        $this->assertEquals($account->id, $payment->fresh()->payment_account_id);

        // The superseded journal stays on the books as voided — reposts
        // leave a voided original + posted reversal pair (ACC-003).
        $this->assertSame('voided', $original->fresh()->status);

        $reposted = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_sale_payment')
            ->where('source_id', $payment->id)
            ->where('status', 'posted')
            ->first();
        $this->assertNotNull($reposted);
        $this->assertNotNull($reposted->lines->firstWhere('account_id', $account->id));
        $this->assertNull($reposted->lines->firstWhere('account_id', $cash->id));
    }

    public function test_link_rejects_non_payment_account(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $notPayment = Account::where('company_id', $company->id)
            ->where('is_payment_account', false)->where('is_active', true)->first();

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-L-2',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 25,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $payment->id,
            'account_id' => $notPayment->id,
        ]);

        $res->assertUnprocessable();
        $this->assertNull($payment->fresh()->payment_account_id);
    }

    public function test_link_rejects_payment_from_another_company(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreignPayment = SalePayment::withoutGlobalScopes()->create([
            'company_id' => $other->id,
            'payment_no' => 'SP-F-1',
            'sale_id' => $this->sale($other)->id,
            'payment_date' => '2026-09-20',
            'amount' => 25,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);

        $res = $this->actingAs($user)->patchJson('accounting/api/payment-accounts/link', [
            'source_type' => 'pos_sale_payment',
            'source_id' => $foreignPayment->id,
            'account_id' => $this->paymentAccount($company)->id,
        ]);

        $res->assertNotFound();
        $this->assertNull($foreignPayment->fresh()->payment_account_id);
    }
}
