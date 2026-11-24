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
use Modules\Accounting\Models\ReconStatement;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

/**
 * Accounting → Statement Reconciliation — reads plus the low-risk work
 * (statement shell, line import, auto-match) replayed through the real
 * ReconciliationController. Manual matching, write-off, unbook, line
 * delete, confirm and statement delete stay on the page by design.
 * Responses must be plain English — no raw status codes or field names.
 */
class AssistantAccountingReconToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const RECON_TOOLS = [
        'list_reconciliations', 'get_reconciliation',
        'create_reconciliation', 'import_reconciliation_lines', 'auto_match_reconciliation',
    ];

    private const BANNED = [
        'mobile_money', 'statement_id', 'account_id', 'line_date', 'import_hash',
        'period_start', 'period_end', 'opening_balance', 'closing_balance',
        'acc_recon', 'booked_journal', 'journal_line', 'recon_line_id',
        'MATCHED', 'BOOKED', 'PARTIAL', 'confirmed_at', 'confirmed_by',
        'company_id', 'branch_id', 'created_by',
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

    private function openStatement(User $actor): ReconStatement
    {
        $this->confirmed('create_reconciliation', [
            'account' => '1020', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'opening' => 1000, 'source' => 'bank',
        ], $actor);
        return ReconStatement::latest('id')->first();
    }

    private function postedJournal(string $date, float $amount): Journal
    {
        $j = Journal::create([
            'company_id' => $this->company->id, 'journal_no' => Journal::generateJournalNo(),
            'entry_date' => $date, 'source_type' => 'manual_journal',
            'status' => 'posted', 'posted_at' => now(), 'created_by' => $this->actor->id,
        ]);
        $j->lines()->create(['account_id' => $this->account('1020')->id, 'debit' => $amount, 'credit' => 0]);
        $j->lines()->create(['account_id' => $this->account('4100')->id, 'debit' => 0, 'credit' => $amount]);
        return $j;
    }

    // =====================================================================

    public function test_tools_registered_and_fail_closed(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::RECON_TOOLS as $t) {
            $this->assertContains($t, $names, "{$t} not registered for admin");
        }

        $staff = $this->scopedUser(['sales.view']);
        $staffNames = collect(ToolCatalog::forUser($staff))->pluck('name');
        foreach (self::RECON_TOOLS as $t) {
            $this->assertNotContains($t, $staffNames);
            $this->assertArrayHasKey('error', $this->execAs($t, ['statement' => '1', 'account' => 'x', 'lines' => [['date' => '2026-01-01', 'amount' => 1]]], $staff));
        }
    }

    public function test_create_statement_shell(): void
    {
        [$actor] = $this->context();

        // Only payment accounts take statements — said in English.
        $res = $this->execAs('create_reconciliation', [
            'account' => '4100', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'opening' => 0, 'source' => 'bank',
        ], $actor);
        $this->assertStringContainsString('not a payment', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res);

        // Preview records nothing.
        $before = ReconStatement::count();
        $preview = $this->execAs('create_reconciliation', [
            'account' => '1020', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'opening' => 1000, 'closing' => 2500, 'source' => 'bank',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('1020', $preview['summary']);
        $this->assertStringContainsString('no lines', $preview['summary']);
        $this->assertSame($before, ReconStatement::count());
        $this->assertEnglishOnly($preview, 'create_reconciliation');

        $done = $this->execAs('create_reconciliation', [
            'account' => '1020', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'opening' => 1000, 'closing' => 2500, 'source' => 'bank',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($before + 1, ReconStatement::count());
        $stmt = ReconStatement::latest('id')->first();
        $this->assertSame($this->account('1020')->id, $stmt->account_id);
        $this->assertStringContainsString('Import', $done['summary']);
        $this->assertEnglishOnly($done, 'create_reconciliation');
    }

    public function test_import_lines_and_csv_with_duplicate_skip(): void
    {
        [$actor] = $this->context();
        $stmt = $this->openStatement($actor);

        // Structured rows.
        $done = $this->confirmed('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'lines' => [
                ['date' => '2026-03-05', 'amount' => 500, 'description' => 'Deposit', 'reference' => 'DEP-1'],
                ['date' => '2026-03-09', 'amount' => -45.50, 'description' => 'Bank fee'],
            ],
        ], $actor);
        $this->assertSame(2, $stmt->lines()->count());
        $this->assertStringContainsString('2 line(s) imported', $done['summary']);
        $this->assertEnglishOnly($done, 'import_reconciliation_lines');

        // Pasted CSV works; an exact duplicate of the earlier row is skipped.
        $done = $this->confirmed('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'csv' => "2026-03-05,Deposit,500,DEP-1\n2026-03-12,Customer payment,750",
        ], $actor);
        $this->assertSame(3, $stmt->lines()->count());
        $this->assertSame(1, $done['data']['duplicates skipped']);
        $this->assertSame(1, $done['data']['imported']);

        // Bad rows come back as English row errors — even when ALL fail.
        $done = $this->confirmed('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'csv' => "not-a-date,Oops,10\n2026-03-20,Zero,0",
        ], $actor);
        $this->assertStringContainsString('refused', $done['summary']);
        $this->assertSame(2, count($done['data']['row errors']));
        $this->assertSame(3, $stmt->lines()->count());
    }

    public function test_auto_match_pairs_same_amount_journal_line(): void
    {
        [$actor] = $this->context();
        $stmt = $this->openStatement($actor);
        $this->postedJournal('2026-03-05', 500);

        $this->confirmed('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'lines' => [
                ['date' => '2026-03-05', 'amount' => 500, 'description' => 'Deposit'],
                ['date' => '2026-03-10', 'amount' => 999, 'description' => 'No ledger twin'],
            ],
        ], $actor);

        $done = $this->confirmed('auto_match_reconciliation', ['statement' => (string) $stmt->id], $actor);
        $this->assertStringContainsString('1 line(s) auto-matched', $done['summary']);
        $this->assertStringContainsString('manual matching or a write-off on the Reconciliation page', $done['summary']);
        $this->assertEnglishOnly($done, 'auto_match_reconciliation');

        $matched = $stmt->lines()->where('status', 'matched')->count();
        $this->assertSame(1, $matched);
    }

    public function test_get_reconciliation_workbench_in_english(): void
    {
        [$actor] = $this->context();
        $stmt = $this->openStatement($actor);
        $journal = $this->postedJournal('2026-03-05', 500);
        $this->confirmed('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'lines' => [
                ['date' => '2026-03-05', 'amount' => 500, 'description' => 'Deposit'],
                ['date' => '2026-03-10', 'amount' => -60, 'description' => 'Bank fee'],
            ],
        ], $actor);
        $this->confirmed('auto_match_reconciliation', ['statement' => (string) $stmt->id], $actor);

        $res = $this->execAs('get_reconciliation', ['statement' => 'latest'], $actor);
        $this->assertStringContainsString('resolved', $res['summary']);
        $this->assertStringContainsString('Expected closing', $res['summary']);
        $json = json_encode($res);
        $this->assertStringContainsString('matched', $json);
        $this->assertStringContainsString($journal->journal_no, $json);
        $this->assertStringContainsString('open', $json);
        $this->assertEnglishOnly($res, 'get_reconciliation');

        // The list reads the same statement in English.
        $list = $this->execAs('list_reconciliations', ['state' => 'open'], $actor);
        $this->assertStringContainsString('#' . $stmt->id, $list['summary']);
        $this->assertStringContainsString('1 of 2', json_encode($list));
        $this->assertEnglishOnly($list, 'list_reconciliations');
    }

    public function test_confirmed_statement_locks_in_english(): void
    {
        [$actor] = $this->context();
        $stmt = $this->openStatement($actor);
        $stmt->update(['status' => 'confirmed', 'closing_balance' => 1000, 'confirmed_at' => now()]);

        $res = $this->execAs('import_reconciliation_lines', [
            'statement' => (string) $stmt->id,
            'lines' => [['date' => '2026-03-05', 'amount' => 10]],
        ], $actor);
        $this->assertStringContainsString('confirmed and locked', $res['summary']);

        $res = $this->execAs('auto_match_reconciliation', ['statement' => (string) $stmt->id], $actor);
        $this->assertStringContainsString('confirmed and locked', $res['summary']);
        $this->assertEnglishOnly($res, 'auto_match_reconciliation');
    }
}
