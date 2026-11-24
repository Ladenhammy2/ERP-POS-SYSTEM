<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\PurchasePayment;
use Tests\TestCase;

/**
 * Accounting → Payment accounts & transfers — the not-linked list, method
 * defaults, fund transfers, deposits/withdrawals, payment linking and
 * suspense reclassification — replayed through the real controllers.
 * Responses must be plain English — no raw codes or field names.
 */
class AssistantAccountingPaymentToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const PAY_TOOLS = [
        'unlinked_payments', 'payment_method_defaults',
        'account_transfer', 'deposit_funds', 'withdraw_funds',
        'link_payment_account', 'reclassify_suspense',
    ];

    private const BANNED = [
        'source_type', 'source_id', 'journal_id', 'account_id', 'branch_id',
        'payment_account_id', 'pos_sale_payment', 'purchase_payment',
        'expense_payment', 'sales_return', 'from_account_id', 'to_account_id',
        'credit_account_id', 'debit_account_id', 'acc_journal', 'acc_account',
        'fund_transfer', 'suspense_correction', 'BANK_TRANSFER', 'MOBILE_MONEY',
        'CASH_UNLINKED', 'company_id', 'created_by', 'is_payment_account',
        'bank_account_number', 'payment_date', 'refund_amount', 'return_number',
    ];

    private function context(): array
    {
        $this->company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $this->company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        AccountingSeeder::seedForCompany($this->company->id);
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actor->companies()->attach($this->company);
        $this->actingAs($this->actor);
        return [$this->actor, $this->company];
    }

    private function scopedUser(array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $this->company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($this->company);
        return $user;
    }

    private function execAs(string $tool, array $args, User $user): array
    {
        $this->actingAs($user);
        return ToolCatalog::execute($tool, $args, $user);
    }

    private function confirmed(string $tool, array $args, User $user): array
    {
        $preview = $this->execAs($tool, $args, $user);
        $this->assertArrayHasKey('confirm_token', $preview, "{$tool} preview missing token: " . json_encode($preview));
        return $this->execAs($tool, $args + ['confirm_token' => $preview['confirm_token']], $user);
    }

    private function assertEnglishOnly(array $res, string $tool): void
    {
        $json = json_encode($res);
        foreach (self::BANNED as $code) {
            $this->assertDoesNotMatchRegularExpression(
                '/' . preg_quote($code, '/') . '/',
                $json,
                "{$tool} leaked backend token {$code}: " . substr($json, 0, 500)
            );
        }
    }

    private function account(string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    /** Post opening balances through the real tool — funds 1010 by 5000. */
    private function fundCash(): void
    {
        $this->confirmed('post_opening_balances', [
            'balances' => [['account' => '1010', 'amount' => 5000]],
            'entry_date' => now()->toDateString(),
        ], $this->actor);
    }

    private function unlinkedSalePayment(string $no = 'PAY-T1', float $amount = 500): SalePayment
    {
        $sale = \App\Models\POSbot\Sale::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => $amount,
            'amount_paid' => 0,
            'balance_due' => $amount,
        ]);
        return SalePayment::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'payment_no' => $no,
            'sale_id' => $sale->id,
            'payment_date' => now()->toDateString(),
            'amount' => $amount,
            'payment_method' => 'CASH',
            'payment_account_id' => null,
            'created_by' => $this->actor->id,
        ]);
    }

    private function unlinkedPurchasePayment(string $no, float $amount): PurchasePayment
    {
        $supplier = \App\Models\POSbot\Supplier::create([
            'company_id' => $this->company->id, 'name' => 'Sup', 'code' => 'SUP-' . uniqid(),
        ]);
        $po = \App\Models\POSbot\PurchaseOrder::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED',
            'order_date' => now()->toDateString(),
            'grand_total' => $amount,
            'payment_status' => 'UNPAID',
            'total_paid' => 0,
            'balance_due' => $amount,
        ]);
        return PurchasePayment::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'payment_no' => $no,
            'purchase_order_id' => $po->id,
            'payment_date' => now()->toDateString(),
            'amount' => $amount,
            'payment_method' => 'CASH',
            'payment_account_id' => null,
            'created_by' => $this->actor->id,
        ]);
    }

    // =====================================================================

    public function test_tools_registered_and_fail_closed(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::PAY_TOOLS as $t) {
            $this->assertContains($t, $names, "{$t} not registered for admin");
        }

        // accounting.view sees the two reads — nothing else.
        $reader = $this->scopedUser(['accounting.view']);
        $readerNames = collect(ToolCatalog::forUser($reader))->pluck('name');
        $this->assertContains('unlinked_payments', $readerNames);
        $this->assertContains('payment_method_defaults', $readerNames);
        foreach (['account_transfer', 'deposit_funds', 'withdraw_funds', 'link_payment_account', 'reclassify_suspense'] as $t) {
            $this->assertNotContains($t, $readerNames);
            $this->assertArrayHasKey('error', $this->execAs($t, ['payment' => 'x', 'account' => 'x', 'from' => 'x', 'to' => 'x', 'amount' => 1, 'journal' => 'x'], $reader));
        }

        // journals.create unlocks only the transfer; payments.manage only its four.
        $poster = $this->scopedUser(['journals.create']);
        $posterNames = collect(ToolCatalog::forUser($poster))->pluck('name');
        $this->assertContains('account_transfer', $posterNames);
        $this->assertNotContains('deposit_funds', $posterNames);
        $this->assertNotContains('unlinked_payments', $posterNames);

        $till = $this->scopedUser(['payments.manage']);
        $tillNames = collect(ToolCatalog::forUser($till))->pluck('name');
        foreach (['deposit_funds', 'withdraw_funds', 'link_payment_account', 'reclassify_suspense'] as $t) {
            $this->assertContains($t, $tillNames);
        }
        $this->assertNotContains('account_transfer', $tillNames);
        $this->assertNotContains('unlinked_payments', $tillNames);
    }

    public function test_transfer_previews_then_drafts_in_english(): void
    {
        [$actor] = $this->context();
        $this->fundCash();

        // Friendly refusals first.
        $res = $this->execAs('account_transfer', ['from' => '1010', 'to' => '1010', 'amount' => 100], $actor);
        $this->assertStringContainsString('two different accounts', $res['summary']);
        $res = $this->execAs('account_transfer', ['from' => '1010', 'to' => '1000', 'amount' => 100], $actor);
        $this->assertStringContainsString('group header', $res['summary']);

        // Insufficient funds on the source — the real guard, in English.
        $res = $this->execAs('account_transfer', ['from' => '1020', 'to' => '1010', 'amount' => 100], $actor);
        $this->assertArrayHasKey('confirm_token', $res);
        $this->assertStringContainsString('WARNING', $res['summary']);
        $this->assertStringContainsString('nsufficient', $res['summary']);
        $this->assertEnglishOnly($res, 'account_transfer');

        $before = Journal::count();
        $preview = $this->execAs('account_transfer', [
            'from' => 'Cash on Hand', 'to' => '1020', 'amount' => 1500,
            'date' => now()->toDateString(), 'memo' => 'Bank the day takings',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('draft', $preview['summary']);
        $this->assertStringContainsString('second user', $preview['summary']);
        $this->assertSame($before, Journal::count());
        $this->assertEnglishOnly($preview, 'account_transfer');

        $done = $this->execAs('account_transfer', [
            'from' => 'Cash on Hand', 'to' => '1020', 'amount' => 1500,
            'date' => now()->toDateString(), 'memo' => 'Bank the day takings',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($before + 1, Journal::count());
        $draft = Journal::latest('id')->first();
        $this->assertSame('draft', $draft->status);
        $this->assertSame('fund_transfer', $draft->source_type);
        $this->assertStringContainsString('second user', $done['summary']);
        $this->assertEnglishOnly($done, 'account_transfer');
    }

    public function test_deposit_and_withdraw_drafts_with_contra_rules(): void
    {
        [$actor] = $this->context();
        $this->fundCash();

        // The payment account must be a payment account — English refusal.
        $res = $this->execAs('deposit_funds', ['account' => '4100', 'from' => '3110', 'amount' => 100], $actor);
        $this->assertStringContainsString('not a payment account', $res['summary']);

        // Deposit contra must be equity/liability — income is refused.
        $res = $this->execAs('deposit_funds', ['account' => '1020', 'from' => '4100', 'amount' => 100], $actor);
        $this->assertStringContainsString('equity or liability', $res['summary']);
        $this->assertStringContainsString('income', $res['summary']);

        // Withdrawal contra refuses income too.
        $res = $this->execAs('withdraw_funds', ['account' => '1010', 'to' => '4100', 'amount' => 100], $actor);
        $this->assertStringContainsString('never income', $res['summary']);

        // A credit-normal contra (equity) also trips the guard — drawings
        // cannot push Owner Drawings below zero.
        $res = $this->execAs('withdraw_funds', ['account' => '1010', 'to' => '3120', 'amount' => 750], $actor);
        $this->assertStringContainsString('WARNING', $res['summary']);
        $this->assertStringContainsString('nsufficient', $res['summary']);

        // Overdraw refused by the real sufficiency guard at draft time.
        $res = $this->execAs('withdraw_funds', ['account' => '1010', 'to' => '5200', 'amount' => 99999], $actor);
        $this->assertStringContainsString('WARNING', $res['summary']);
        $this->assertStringContainsString('nsufficient', $res['summary']);

        // Deposit → draft; approve → balance moves; then withdraw works.
        $dep = $this->confirmed('deposit_funds', [
            'account' => '1020', 'from' => 'Owner Contributions', 'amount' => 2000,
            'date' => now()->toDateString(), 'memo' => 'Owner capital injection',
        ], $actor);
        $this->assertStringContainsString('draft', $dep['summary']);
        $this->assertEnglishOnly($dep, 'deposit_funds');
        $draftNo = $dep['data']['journal'];
        $this->assertSame('draft', Journal::where('journal_no', $draftNo)->value('status'));
        $this->assertEquals(0.0, (float) $this->account('1020')->current_balance);

        $this->confirmed('approve_journal', ['journal' => $draftNo], $actor);
        $this->assertEquals(2000.0, (float) $this->account('1020')->current_balance);

        $wd = $this->confirmed('withdraw_funds', [
            'account' => '1020', 'to' => 'Operating Expenses', 'amount' => 750,
            'date' => now()->toDateString(),
        ], $actor);
        $this->assertStringContainsString('draft', $wd['summary']);
        $this->assertEnglishOnly($wd, 'withdraw_funds');
        $this->confirmed('approve_journal', ['journal' => $wd['data']['journal']], $actor);
        $this->assertEquals(1250.0, (float) $this->account('1020')->current_balance);
    }

    public function test_unlinked_list_then_link_and_clear(): void
    {
        [$actor] = $this->context();
        $p = $this->unlinkedSalePayment();

        $list = $this->execAs('unlinked_payments', [], $actor);
        $this->assertStringContainsString('1 item', $list['summary']);
        $this->assertStringContainsString('link_payment_account', $list['summary']);
        $json = json_encode($list);
        $this->assertStringContainsString('PAY-T1', $json);
        $this->assertStringContainsString('Sale Payment', $json);
        $this->assertStringContainsString('cash', $json);
        $this->assertStringContainsString('Cash on Hand', $json); // tender default
        $this->assertEnglishOnly($list, 'unlinked_payments');

        // Type filter keeps it; the wrong filter empties the list.
        $list = $this->execAs('unlinked_payments', ['type' => 'sale payments'], $actor);
        $this->assertSame(1, count($list['data']));
        $list = $this->execAs('unlinked_payments', ['type' => 'expense payments'], $actor);
        $this->assertStringContainsString('Nothing is waiting', $list['summary']);

        // Preview reposts nothing yet.
        $preview = $this->execAs('link_payment_account', [
            'payment' => 'PAY-T1', 'account' => '1020',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('reposts IMMEDIATELY', $preview['summary']);
        $this->assertNull($p->fresh()->payment_account_id);
        $this->assertEnglishOnly($preview, 'link_payment_account');

        $done = $this->execAs('link_payment_account', [
            'payment' => 'PAY-T1', 'account' => '1020',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($this->account('1020')->id, $p->fresh()->payment_account_id);
        $this->assertStringContainsString('yes', $done['data']['journal reposted']);
        $this->assertEnglishOnly($done, 'link_payment_account');

        // Clearing reposts to the method default — no longer in the unlinked
        // list? No: with no account it IS back on the list.
        $done = $this->confirmed('link_payment_account', [
            'payment' => 'PAY-T1', 'account' => 'none',
        ], $actor);
        $this->assertNull($p->fresh()->payment_account_id);
        $this->assertSame('method default', $done['data']['account']);
        $this->assertEnglishOnly($done, 'link_payment_account');
    }

    public function test_ambiguous_payment_reference_lists_options(): void
    {
        [$actor] = $this->context();
        $this->unlinkedSalePayment('PAY-77', 500);
        $this->unlinkedPurchasePayment('PAY-77', 300);

        $res = $this->execAs('link_payment_account', [
            'payment' => 'PAY-77', 'account' => '1020',
        ], $actor);
        $this->assertStringContainsString('Several payments match', $res['summary']);
        $this->assertStringContainsString('add type', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res);

        $res = $this->execAs('link_payment_account', [
            'payment' => 'PAY-77', 'account' => '1020', 'type' => 'purchase payment',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $res);
        $this->assertStringContainsString('Purchase payment', $res['summary']);
    }

    public function test_reclassify_suspense_posts_correction_immediately(): void
    {
        [$actor] = $this->context();
        // A posted journal that parked money in suspense (unmapped posting).
        $j = Journal::create([
            'company_id' => $this->company->id, 'journal_no' => Journal::generateJournalNo(),
            'entry_date' => now()->toDateString(), 'source_type' => 'manual_journal',
            'status' => 'posted', 'posted_at' => now(), 'created_by' => $actor->id,
        ]);
        $j->lines()->create(['account_id' => $this->account('5999')->id, 'debit' => 250, 'credit' => 0]);
        $j->lines()->create(['account_id' => $this->account('1100')->id, 'debit' => 0, 'credit' => 250]);

        // It shows on the unlinked list as a suspense posting.
        $list = $this->execAs('unlinked_payments', ['type' => 'suspense'], $actor);
        $this->assertStringContainsString('suspense', $list['summary']);
        $this->assertStringContainsString($j->journal_no, json_encode($list));

        $before = Journal::count();
        $preview = $this->execAs('reclassify_suspense', [
            'journal' => $j->journal_no, 'account' => '1020',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('IMMEDIATELY', $preview['summary']);
        $this->assertStringContainsString('250', $preview['summary']);
        $this->assertSame($before, Journal::count());
        $this->assertEnglishOnly($preview, 'reclassify_suspense');

        $done = $this->execAs('reclassify_suspense', [
            'journal' => $j->journal_no, 'account' => '1020',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($before + 1, Journal::count());
        $correction = Journal::latest('id')->first();
        $this->assertSame('posted', $correction->status);
        $this->assertSame('suspense_correction', $correction->source_type);
        $this->assertStringContainsString('now sits in', $done['summary']);
        $this->assertEnglishOnly($done, 'reclassify_suspense');

        // The original journal is untouched — still posted, same lines.
        $this->assertSame('posted', $j->fresh()->status);
        $this->assertSame(2, $j->lines()->count());
    }

    public function test_method_defaults_in_english(): void
    {
        [$actor] = $this->context();
        $res = $this->execAs('payment_method_defaults', [], $actor);
        $this->assertStringContainsString('cash', $res['summary']);
        $this->assertStringContainsString('1010 Cash on Hand', $res['summary']);
        $this->assertEnglishOnly($res, 'payment_method_defaults');
    }
}
