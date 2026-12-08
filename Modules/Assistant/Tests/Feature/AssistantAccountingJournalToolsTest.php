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
use Tests\TestCase;

/**
 * Accounting → Journals workflow: get / create (draft) / approve / void /
 * delete + opening balances — all replayed through the real
 * JournalController, so maker-checker, period gates, sufficiency checks
 * and audit writes are the page's own. Responses must be plain English.
 */
class AssistantAccountingJournalToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const BANNED = [
        'source_type', 'source_id', 'account_id', 'journal_id', 'created_by',
        'approved_by', 'entry_date', 'reference_number', 'reversed_by',
        'manual_journal', 'journal_reversal', 'opening_balances', 'acc_journal',
        'DRAFT', 'POSTED', 'VOIDED', 'COMPLETED',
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

    private function account(string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    /** Replayed controllers read $request->user() from the session guard —
     *  in production that IS the tool actor, so tests act-as before executing. */
    private function execAs(string $tool, array $args, User $user): array
    {
        $this->actingAs($user);
        return ToolCatalog::execute($tool, $args, $user);
    }

    /** Two-step write: preview → confirm with the issued token. */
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
                '/\b' . preg_quote($code, '/') . '\b/',
                $json,
                "{$tool} leaked backend token {$code}: " . substr($json, 0, 400)
            );
        }
    }

    private function draftJournal(User $creator): Journal
    {
        $this->confirmed('create_journal', [
            'lines' => [
                ['account' => '5200', 'debit' => 75, 'memo' => 'Supplies'],
                ['account' => '2400', 'credit' => 75],
            ],
            'entry_date' => '2026-04-01', 'memo' => 'Office supplies',
        ], $creator);
        return Journal::latest('id')->first();
    }

    // =====================================================================

    public function test_tools_registered_and_fail_closed(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (['get_journal', 'create_journal', 'approve_journal', 'void_journal', 'delete_journal', 'post_opening_balances'] as $t) {
            $this->assertContains($t, $names, "{$t} not registered for admin");
        }

        $staff = $this->scopedUser(['sales.view']);
        $this->actingAs($staff);
        $staffNames = collect(ToolCatalog::forUser($staff))->pluck('name');
        foreach (['get_journal', 'create_journal', 'approve_journal', 'void_journal', 'delete_journal', 'post_opening_balances'] as $t) {
            $this->assertNotContains($t, $staffNames);
            $this->assertArrayHasKey('error', $this->execAs($t, ['journal' => 'x', 'reason' => 'why', 'balances' => [], 'lines' => []], $staff));
        }

        // Each write gate is its own permission — a creator can't approve.
        $creator = $this->scopedUser(['journals.create', 'journals.view']);
        $this->actingAs($creator);
        $names = collect(ToolCatalog::forUser($creator))->pluck('name');
        $this->assertContains('create_journal', $names);
        $this->assertContains('delete_journal', $names);
        $this->assertNotContains('approve_journal', $names);
        $this->assertNotContains('void_journal', $names);
        $this->assertNotContains('post_opening_balances', $names); // accounts.manage
    }

    public function test_create_preview_writes_nothing_then_confirms_to_draft(): void
    {
        [$actor] = $this->context();
        $before = Journal::count();

        $preview = $this->execAs('create_journal', [
            'lines' => [
                ['account' => '5200', 'debit' => 120, 'memo' => 'Rent top-up'],
                ['account' => '2100', 'credit' => 120],
            ],
            'entry_date' => '2026-04-02', 'reference' => 'CHQ-9', 'memo' => 'April rent',
        ], $actor);

        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('draft', $preview['summary']);
        $this->assertStringContainsString('second user', $preview['summary']);  // maker-checker disclosed
        $this->assertSame($before, Journal::count());                          // preview wrote nothing

        $done = $this->execAs('create_journal', [
            'lines' => [
                ['account' => '5200', 'debit' => 120, 'memo' => 'Rent top-up'],
                ['account' => '2100', 'credit' => 120],
            ],
            'entry_date' => '2026-04-02', 'reference' => 'CHQ-9', 'memo' => 'April rent',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);

        $this->assertSame($before + 1, Journal::count(), 'confirm returned: ' . json_encode($done));
        $j = Journal::latest('id')->first();
        $this->assertSame('draft', $j->status);
        $this->assertSame('manual_journal', $j->source_type);
        $this->assertStringContainsString($j->journal_no, $done['summary']);
        $this->assertStringContainsString('draft', $done['summary']);
        $this->assertEquals(120.0, $j->lines->sum('debit'));

        // The one-time token is spent — a second confirm can't re-use it.
        $res = $this->execAs('create_journal', [
            'lines' => [
                ['account' => '5200', 'debit' => 120],
                ['account' => '2100', 'credit' => 120],
            ],
            'entry_date' => '2026-04-02',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $res); // a fresh preview, not a second write
        $this->assertSame($before + 1, Journal::count());

        $this->assertEnglishOnly($done, 'create_journal');
    }

    public function test_create_validation_is_english(): void
    {
        [$actor] = $this->context();

        $res = $this->execAs('create_journal', ['lines' => [['account' => '1010', 'debit' => 5]]], $actor);
        $this->assertStringContainsString('at least two lines', $res['summary']);

        $res = $this->execAs('create_journal', ['lines' => [
            ['account' => '5200', 'debit' => 100],
            ['account' => '1010', 'credit' => 90],
        ]], $actor);
        $this->assertStringContainsString('not balanced', $res['summary']);

        $res = $this->execAs('create_journal', ['lines' => [
            ['account' => 'ZZZ', 'debit' => 100],
            ['account' => '1010', 'credit' => 100],
        ]], $actor);
        $this->assertStringContainsString('No active account matching', $res['summary']);

        $res = $this->execAs('create_journal', ['lines' => [
            ['account' => '5200', 'debit' => 50, 'credit' => 50],
            ['account' => '1010', 'credit' => 50],
        ]], $actor);
        $this->assertStringContainsString('exactly one side', $res['summary']);

        // No journal rows were written by any of the refusals.
        $this->assertSame(0, Journal::count());
        $this->assertEnglishOnly($res, 'create_journal.validation');
    }

    public function test_approve_posts_and_maker_checker_is_enforced(): void
    {
        [$actor] = $this->context();
        // Creator holds BOTH create+approve — the SoD rule is independent
        // of permissions: maker ≠ checker for non-admins.
        $creator = $this->scopedUser(['journals.create', 'journals.view', 'journals.approve']);
        $approver = $this->scopedUser(['journals.approve', 'journals.view']);

        $journal = $this->draftJournal($creator);
        $this->assertSame('draft', $journal->status);

        // The non-admin creator cannot approve their own — the preview warns.
        $preview = $this->execAs('approve_journal', ['journal' => $journal->journal_no], $creator);
        $this->assertStringContainsString('different user must approve', $preview['summary']);
        $refused = $this->execAs('approve_journal', [
            'journal' => $journal->journal_no, 'confirm_token' => $preview['confirm_token'],
        ], $creator);
        $this->assertStringContainsString('cannot approve their own', $refused['summary']);
        $this->assertSame('draft', $journal->fresh()->status);

        // A second user approves — the draft posts.
        $done = $this->confirmed('approve_journal', ['journal' => $journal->journal_no], $approver);
        $this->assertStringContainsString('posted', $done['summary']);
        $this->assertSame('posted', $journal->fresh()->status);
        $this->assertNotNull($journal->fresh()->approved_by);

        // Re-approving a posted journal is refused in English.
        $res = $this->execAs('approve_journal', ['journal' => $journal->journal_no], $approver);
        $this->assertStringContainsString('only drafts can be approved', $res['summary']);

        $this->assertEnglishOnly($done, 'approve_journal');
    }

    public function test_void_posts_a_reversal_and_delete_is_draft_only(): void
    {
        [$actor] = $this->context();
        $cash = $this->account('1010');
        $revenue = $this->account('4100');

        $posted = Journal::create([
            'company_id' => $this->company->id, 'journal_no' => Journal::generateJournalNo(),
            'entry_date' => '2026-04-01', 'source_type' => 'manual_journal',
            'status' => 'posted', 'posted_at' => now(), 'created_by' => $actor->id,
        ]);
        $posted->lines()->create(['account_id' => $cash->id, 'debit' => 300, 'credit' => 0]);
        $posted->lines()->create(['account_id' => $revenue->id, 'debit' => 0, 'credit' => 300]);

        // Reason required.
        $res = $this->execAs('void_journal', ['journal' => $posted->journal_no], $actor);
        $this->assertStringContainsString('reason', strtolower($res['summary']));

        // Voiding posts the mirror reversal — original stays on record.
        $done = $this->confirmed('void_journal', [
            'journal' => $posted->journal_no, 'reason' => 'wrong account used',
        ], $actor);
        $this->assertStringContainsString('reversal', $done['summary']);
        $posted->refresh();
        $this->assertSame('voided', $posted->status);
        $reversal = $posted->reversalJournal;
        $this->assertNotNull($reversal);
        $this->assertSame('posted', $reversal->status);
        $this->assertSame('journal_reversal', $reversal->source_type); // backend stays canonical
        $this->assertEquals(300.0, $reversal->lines->sum('debit'));

        // Posted journals can't be deleted.
        $res = $this->execAs('delete_journal', ['journal' => $posted->journal_no], $actor);
        $this->assertStringContainsString('immutable', $res['summary']);

        // Draft discard works and is audited to nothing-left.
        $draft = $this->draftJournal($actor);
        $done = $this->confirmed('delete_journal', ['journal' => $draft->journal_no], $actor);
        $this->assertStringContainsString('discarded', $done['summary']);
        $this->assertNull(Journal::find($draft->id));

        $this->assertEnglishOnly($done, 'void/delete_journal');
    }

    public function test_get_journal_full_card_in_english(): void
    {
        [$actor] = $this->context();
        $journal = $this->draftJournal($actor);

        $res = $this->execAs('get_journal', ['journal' => $journal->journal_no], $actor);
        $this->assertStringContainsString('draft', $res['summary']);
        $this->assertStringContainsString('manual journals', $res['summary']);  // not manual_journal
        $this->assertCount(2, $res['table']['rows']);
        $this->assertSame('manual journals', $res['data']['source']);
        $this->assertSame('draft', $res['data']['state']);

        $res = $this->execAs('get_journal', ['journal' => 'NOPE-999'], $actor);
        $this->assertStringContainsString('No journal matching', $res['summary']);

        $this->assertEnglishOnly($res, 'get_journal');
    }

    public function test_opening_balances_accumulate_and_reject_duplicates(): void
    {
        [$actor] = $this->context();

        $preview = $this->execAs('post_opening_balances', [
            'balances' => [
                ['account' => '1010', 'amount' => 5000],
                ['account' => '2100', 'amount' => 3000],
            ],
            'entry_date' => '2026-01-01',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('Opening Balance Equity', $preview['summary']); // offset disclosed
        $this->assertSame(0, Journal::count());

        $done = $this->execAs('post_opening_balances', [
            'balances' => [
                ['account' => '1010', 'amount' => 5000],
                ['account' => '2100', 'amount' => 3000],
            ],
            'entry_date' => '2026-01-01',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('posted', $done['summary']);
        $first = Journal::latest('id')->first();
        $this->assertSame('posted', $first->status);
        // 5000 Dr cash vs 3000 Cr payable → 2000 Cr offset to opening equity.
        $this->assertEquals(5000.0, $first->lines->sum('debit'));
        $this->assertEquals(5000.0, $first->lines->sum('credit'));

        // A second batch posts a NEW journal — the first stays untouched.
        $done2 = $this->confirmed('post_opening_balances', [
            'balances' => [['account' => '1020', 'amount' => 6000]],
            'entry_date' => '2026-01-01',
        ], $actor);
        $this->assertStringContainsString('posted', $done2['summary']);
        $this->assertSame(2, Journal::where('source_type', 'opening_balances')->where('status', 'posted')->count());
        $this->assertEquals(5000.0, $this->account('1010')->fresh()->current_balance);
        $this->assertEquals(6000.0, $this->account('1020')->fresh()->current_balance);

        // Re-submitting an already-opened account is rejected, never double-posted.
        $res = $this->confirmed('post_opening_balances', [
            'balances' => [['account' => '1010', 'amount' => 9999]],
            'entry_date' => '2026-01-01',
        ], $actor);
        $this->assertStringContainsString('already posted', $res['summary']);
        $this->assertSame(2, Journal::where('source_type', 'opening_balances')->where('status', 'posted')->count());
        $this->assertEquals(5000.0, $this->account('1010')->fresh()->current_balance);

        $this->assertEnglishOnly($done2, 'post_opening_balances');
        $this->assertEnglishOnly($res, 'post_opening_balances');
    }
}
