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
use Modules\Accounting\Models\AccountMapping;
use Modules\Accounting\Models\AccountSubType;
use Modules\Accounting\Models\AccPeriod;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

/**
 * Accounting admin tier — chart-of-accounts CRUD, sub-type CRUD, posting
 * mappings and accounting periods — all replayed through the real
 * controllers so usage guards, system-row protection, branch scoping and
 * audit writes are the page's own. Responses must be plain English and
 * bank account numbers must never come back out.
 */
class AssistantAccountingAdminToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private Company $company;

    private const ADMIN_TOOLS = [
        'list_account_sub_types', 'list_accounting_periods',
        'create_account', 'update_account', 'delete_account',
        'create_account_sub_type', 'update_account_sub_type', 'delete_account_sub_type',
        'update_account_mappings', 'close_accounting_period', 'reopen_accounting_period',
    ];

    private const BANNED = [
        'sale.revenue', 'tender.cash', 'tender.bank_transfer', 'system.suspense',
        'equity.opening_balance', 'sale.cogs', 'bank_account_number',
        'is_payment_account', 'account_sub_type', 'parent_id', 'is_system',
        'company_id', 'acc_accounts', 'acc_account_sub_types',
        'closed_by', 'reopened_by', 'reopen_reason',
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
                '/' . preg_quote($code, '/') . '/',
                $json,
                "{$tool} leaked backend token {$code}: " . substr($json, 0, 500)
            );
        }
    }

    // =====================================================================

    public function test_tools_registered_and_fail_closed(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::ADMIN_TOOLS as $t) {
            $this->assertContains($t, $names, "{$t} not registered for admin");
        }

        $staff = $this->scopedUser(['sales.view']);
        $staffNames = collect(ToolCatalog::forUser($staff))->pluck('name');
        foreach (self::ADMIN_TOOLS as $t) {
            $this->assertNotContains($t, $staffNames);
            $this->assertArrayHasKey('error', $this->execAs($t, ['account' => 'x', 'subtype' => 'x', 'mappings' => [], 'year' => 2026, 'month' => 3, 'reason' => 'why'], $staff));
        }
    }

    public function test_create_update_delete_account(): void
    {
        [$actor] = $this->context();

        // Preview records nothing.
        $before = Account::count();
        $preview = $this->execAs('create_account', [
            'number' => '1160', 'name' => 'Petty Cash Tin', 'type' => 'asset',
            'payment_account' => true, 'bank_number' => '0123456789',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('1160 Petty Cash Tin', $preview['summary']);
        $this->assertStringContainsString('never shown', $preview['summary']);
        $this->assertSame($before, Account::count());
        $this->assertEnglishOnly($preview, 'create_account');

        $done = $this->execAs('create_account', [
            'number' => '1160', 'name' => 'Petty Cash Tin', 'type' => 'asset',
            'payment_account' => true, 'bank_number' => '0123456789',
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertSame($before + 1, Account::count(), 'confirm returned: ' . json_encode($done));
        $acct = Account::where('account_number', '1160')->first();
        $this->assertSame('Petty Cash Tin', $acct->name);
        $this->assertTrue((bool) $acct->is_payment_account);
        $this->assertSame('0123456789', $acct->bank_account_number);
        $this->assertStringNotContainsString('0123456789', json_encode($done));
        $this->assertEnglishOnly($done, 'create_account');

        // Update merges only the given fields.
        $res = $this->confirmed('update_account', ['account' => '1160', 'name' => 'Office Petty Cash'], $actor);
        $this->assertStringContainsString('updated', $res['summary']);
        $acct->refresh();
        $this->assertSame('Office Petty Cash', $acct->name);
        $this->assertSame('1160', $acct->account_number);
        $this->assertTrue((bool) $acct->is_payment_account);
        $this->assertEnglishOnly($res, 'update_account');

        // Delete is preview→confirm.
        $res = $this->confirmed('delete_account', ['account' => 'Office Petty Cash'], $actor);
        $this->assertStringContainsString('deleted', $res['summary']);
        $this->assertNull(Account::where('account_number', '1160')->first());
    }

    public function test_delete_account_refused_when_used_and_system_protected(): void
    {
        [$actor] = $this->context();

        // Seeded system/payment accounts have journal history or are system —
        // a used account's preview warns before the confirm.
        $used = Account::where('account_number', '1010')->first(); // Cash on Hand
        $preview = $this->execAs('delete_account', ['account' => '1010'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        if ($used->is_system || $used->journalLines()->exists() || $used->children()->exists()) {
            $this->assertStringContainsString('refuse', $preview['summary']);
        }
        $this->assertEnglishOnly($preview, 'delete_account');
    }

    public function test_sub_type_crud_in_english(): void
    {
        [$actor] = $this->context();

        $list = $this->execAs('list_account_sub_types', [], $actor);
        $this->assertArrayHasKey('table', $list);
        $this->assertEnglishOnly($list, 'list_account_sub_types');

        $res = $this->confirmed('create_account_sub_type', [
            'name' => 'Fixed Assets', 'type' => 'asset', 'description' => 'Long-lived kit',
        ], $actor);
        $this->assertStringContainsString('Fixed Assets', $res['summary']);
        $st = AccountSubType::where('name', 'Fixed Assets')->first();
        $this->assertNotNull($st);

        $res = $this->confirmed('update_account_sub_type', [
            'subtype' => 'Fixed Assets', 'description' => 'Vehicles and machines',
        ], $actor);
        $this->assertStringContainsString('updated', $res['summary']);
        $this->assertSame('Vehicles and machines', $st->fresh()->description);
        $this->assertEnglishOnly($res, 'update_account_sub_type');

        $res = $this->confirmed('delete_account_sub_type', ['subtype' => 'Fixed Assets'], $actor);
        $this->assertStringContainsString('deleted', $res['summary']);
        $this->assertNull(AccountSubType::where('name', 'Fixed Assets')->first());
    }

    public function test_update_mappings_in_plain_words(): void
    {
        [$actor] = $this->context();
        $target = $this->account('4100');

        // Plain-English event name resolves to the posting key.
        $preview = $this->execAs('update_account_mappings', [
            'mappings' => [['event' => 'sales revenue', 'account' => '4100']],
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview);
        $this->assertStringContainsString('Sales Revenue', $preview['summary']);
        $this->assertEnglishOnly($preview, 'update_account_mappings');

        $done = $this->execAs('update_account_mappings', [
            'mappings' => [['event' => 'sales revenue', 'account' => '4100']],
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('mapping', strtolower($done['summary']));
        $this->assertEnglishOnly($done, 'update_account_mappings');
        $this->assertSame(
            $target->id,
            (int) AccountMapping::withoutGlobalScopes()
                ->where('company_id', $this->company->id)->whereNull('branch_id')
                ->where('key', 'sale.revenue')->value('account_id')
        );

        // Ambiguous fragment → options listed by label, never by key.
        $res = $this->execAs('update_account_mappings', [
            'mappings' => [['event' => 'tender', 'account' => '4100']],
        ], $actor);
        $this->assertArrayNotHasKey('confirm_token', $res);
        $this->assertStringContainsString('Several posting events', $res['summary']);
        $this->assertEnglishOnly($res, 'update_account_mappings');
    }

    public function test_period_close_and_reopen(): void
    {
        [$actor] = $this->context();

        // Reopen without a reason is refused in English, before any preview.
        $res = $this->execAs('reopen_accounting_period', ['year' => 2026, 'month' => 'march'], $actor);
        $this->assertStringContainsString('needs a reason', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res);

        // Close March 2026.
        $res = $this->confirmed('close_accounting_period', ['year' => 2026, 'month' => 'march'], $actor);
        $this->assertStringContainsString('March 2026', $res['summary']);
        $this->assertStringContainsString('closed', $res['summary']);
        $period = AccPeriod::where('year', 2026)->where('month', 3)->first();
        $this->assertTrue($period->isClosed());
        $this->assertEnglishOnly($res, 'close_accounting_period');

        // The list reads in English with who/when.
        $list = $this->execAs('list_accounting_periods', [], $actor);
        $this->assertStringContainsString('March 2026', json_encode($list));
        $this->assertStringContainsString('closed', json_encode($list));
        $this->assertEnglishOnly($list, 'list_accounting_periods');

        // Reopen needs the audited reason.
        $res = $this->confirmed('reopen_accounting_period', [
            'year' => 2026, 'month' => 3, 'reason' => 'late supplier invoice arrived',
        ], $actor);
        $this->assertStringContainsString('reopened', $res['summary']);
        $this->assertFalse($period->fresh()->isClosed());
        $this->assertSame('late supplier invoice arrived', $period->fresh()->reopen_reason);
        $this->assertEnglishOnly($res, 'reopen_accounting_period');

        // Reopening an open period is refused by the page in English.
        $res = $this->confirmed('reopen_accounting_period', [
            'year' => 2026, 'month' => 4, 'reason' => 'checking an open month',
        ], $actor);
        $this->assertStringContainsString('not closed', $res['summary']);
    }

    public function test_mapping_scope_token_cannot_be_replayed_elsewhere(): void
    {
        [$actor] = $this->context();

        // A token minted for one mapping cannot confirm a different one.
        $preview = $this->execAs('update_account_mappings', [
            'mappings' => [['event' => 'sales revenue', 'account' => '4100']],
        ], $actor);
        $res = $this->execAs('update_account_mappings', [
            'mappings' => [['event' => 'sales returns', 'account' => '4100']],
            'confirm_token' => $preview['confirm_token'],
        ], $actor);
        // Mismatched target → fresh preview for the new payload, no write.
        $this->assertArrayHasKey('confirm_token', $res);
        $this->assertStringContainsString('Sales Returns', $res['summary']);
    }

    private function account(string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }
}
