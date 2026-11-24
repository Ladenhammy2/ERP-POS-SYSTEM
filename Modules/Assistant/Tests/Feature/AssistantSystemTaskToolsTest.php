<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSystemTaskToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        AccountingSeeder::seedForCompany($company->id);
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

    /** Completed sale via the real endpoint — posts real journals. */
    private function completedSale(User $actor, Company $company): Sale
    {
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Cust ' . uniqid(),
            'code' => 'CUST-' . uniqid(), 'is_active' => true,
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'W ' . uniqid(), 'sku' => 'SKU-' . uniqid(),
            'type' => 'service', 'cost_price' => 5, 'selling_price' => 10,
            'track_stock' => false, 'is_active' => true,
        ]);
        $this->actingAs($actor)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'sale_date' => '2026-10-01',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 10,
                'discount_type' => 'NONE', 'discount_value' => 0, 'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => true, 'method' => 'CASH', 'amount' => 10, 'date' => '2026-10-01'],
        ])->assertStatus(201);

        return Sale::query()->firstOrFail();
    }

    // =====================================================================

    public function test_health_scan_clean_books(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('accounting_health', [], $actor);
        $this->assertStringContainsString('CLEAN', $res['summary'], json_encode($res));
        $this->assertSame(0, $res['data']['drifted_balances']);
        $this->assertSame(0, $res['data']['unposted_records']);
    }

    public function test_health_scan_flags_drifted_balance(): void
    {
        [$actor] = $this->context();
        Account::query()->firstOrFail()->update(['current_balance' => 99999]);

        $res = ToolCatalog::execute('accounting_health', [], $actor);
        $this->assertGreaterThanOrEqual(1, $res['data']['drifted_balances'], json_encode($res));
        $this->assertArrayHasKey('table_drift', $res);
    }

    public function test_repair_preview_writes_nothing_confirm_fixes(): void
    {
        [$actor] = $this->context();
        $account = Account::query()->firstOrFail();
        $account->update(['current_balance' => 4242]);

        $preview = ToolCatalog::execute('repair_accounting_balances', [], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        // Preview is a pure dry-run — the drift is still there.
        $this->assertSame(4242.0, (float) $account->fresh()->current_balance);

        $done = ToolCatalog::execute('repair_accounting_balances', [
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Repaired', $done['summary'], json_encode($done));
        $this->assertSame(0, $done['data']['remaining_drift']);
        $this->assertSame(0.0, (float) $account->fresh()->current_balance);
        $this->assertSame([], app(LedgerService::class)->verifyBalances(\App\Support\BranchScope::companyId()));
    }

    public function test_repair_refuses_when_nothing_drifts(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('repair_accounting_balances', [], $actor);
        $this->assertStringContainsString('nothing to repair', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_repost_flags_missing_journal_and_republishes(): void
    {
        [$actor, $company] = $this->context();
        $sale = $this->completedSale($actor, $company);
        $this->assertSame([], app(LedgerService::class)->verifyBalances($company->id));

        // A journal disappears — the classic "document exists, ledger missed it".
        $journals = Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_sale')->where('source_id', $sale->id)->get();
        $this->assertNotEmpty($journals);
        foreach ($journals as $j) {
            $j->lines()->delete();
            $j->delete();
        }

        $health = ToolCatalog::execute('accounting_health', [], $actor);
        $this->assertGreaterThanOrEqual(1, $health['data']['unposted_records'], json_encode($health));

        $res = $this->confirm('repost_unposted_journal', [
            'source_type' => 'pos_sale',
            'reference' => $sale->invoice_no,
        ], $actor);
        $this->assertStringContainsString('Reposted', $res['summary'], json_encode($res));
        $this->assertTrue(Journal::withoutGlobalScopes()
            ->where('source_type', 'pos_sale')->where('source_id', $sale->id)->exists());
    }

    public function test_repost_resolves_only_flagged_records(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('repost_unposted_journal', [
            'source_type' => 'pos_sale', 'reference' => 'INV-NOPE',
        ], $actor);
        $this->assertStringContainsString('Nothing unposted', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_system_tasks_lists_whitelist_with_per_user_run_marks(): void
    {
        [$actor, $company] = $this->context();

        $res = ToolCatalog::execute('system_tasks', [], $actor);
        $keys = collect($res['table']['rows'])->pluck('task');
        foreach (['schedule.run', 'queue.drain', 'accounting.backfill', 'accounting.void-orphans', 'attendance.recalculate'] as $expected) {
            $this->assertContains($expected, $keys, "missing {$expected}");
        }
        // Admin can run everything.
        $this->assertSame('yes', collect($res['table']['rows'])->firstWhere('task', 'queue.drain')['can_run']);

        // An accounting-only user sees their own lane marked.
        $scoped = $this->scopedUser($company, ['accounting.manage']);
        $this->actingAs($scoped);
        $res2 = ToolCatalog::execute('system_tasks', [], $scoped);
        $rows = collect($res2['table']['rows'])->keyBy('task');
        $this->assertSame('yes', $rows['accounting.backfill']['can_run']);
        $this->assertSame('no', $rows['queue.drain']['can_run']);
    }

    public function test_run_system_task_previews_then_executes(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('run_system_task', ['task' => 'queue.drain'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertStringContainsString('queue:work', $preview['summary']);

        $done = ToolCatalog::execute('run_system_task', [
            'task' => 'queue.drain',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertSame(0, $done['data']['exit_code'], json_encode($done));
        $this->assertStringContainsString('Drain the job queue', $done['summary']);
    }

    public function test_run_system_task_rejects_unknown_keys(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('run_system_task', ['task' => 'rm-rf-everything'], $actor);
        $this->assertStringContainsString('No whitelisted task', $res['summary'], json_encode($res));
        $this->assertStringContainsString('arbitrary', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_run_system_task_per_task_permission(): void
    {
        [$actor, $company] = $this->context();
        $scoped = $this->scopedUser($company, ['accounting.manage']);
        $this->actingAs($scoped);

        // accounting lane — allowed (dry-run, previews fine).
        $ok = ToolCatalog::execute('run_system_task', [
            'task' => 'accounting.void-orphans', 'dry_run' => true,
        ], $scoped);
        $this->assertArrayHasKey('confirm_token', $ok['data'] ?? [], json_encode($ok));

        // ops lane — the per-task gate refuses before any preview.
        $no = ToolCatalog::execute('run_system_task', ['task' => 'queue.drain'], $scoped);
        $this->assertStringContainsString('companies.edit', $no['summary'], json_encode($no));
        $this->assertArrayNotHasKey('confirm_token', $no['data'] ?? []);
    }

    public function test_tools_fail_closed_without_any_permission(): void
    {
        [$actor, $company] = $this->context();
        $scoped = $this->scopedUser($company, ['sales.view']);

        $res = ToolCatalog::execute('run_system_task', ['task' => 'queue.drain'], $scoped);
        $this->assertArrayHasKey('error', $res);

        $res = ToolCatalog::execute('accounting_health', [], $scoped);
        $this->assertArrayHasKey('error', $res);
    }

    public function test_pending_confirmation_replays_verbatim_arguments(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('run_system_task', [
            'task' => 'attendance.recalculate', 'days' => 3,
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));

        $pending = ToolCatalog::pendingSystemTaskConfirmation($actor);
        $this->assertSame('run_system_task', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
        $this->assertSame('attendance.recalculate', $pending['arguments']['task']);
        $this->assertSame(3, $pending['arguments']['days']);
        $this->assertSame($preview['data']['confirm_token'], $pending['arguments']['confirm_token']);
    }

    // =====================================================================
    // CRM cron jobs — dispatch, anonymize, overdue follow-ups
    // =====================================================================

    private function crmContext(): array
    {
        [$actor, $company] = $this->context();
        \Modules\Crm\Database\Seeders\CrmSeeder::seedPermissions();
        \Modules\Crm\Database\Seeders\CrmSeeder::seedForCompany($company->id);
        return [$actor, $company];
    }

    public function test_crm_tasks_listed_and_individually_gated(): void
    {
        [$actor, $company] = $this->crmContext();

        $res = ToolCatalog::execute('system_tasks', [], $actor);
        $flat = json_encode($res);
        foreach (['crm.dispatch-campaigns', 'crm.anonymize-contacts', 'crm.overdue-followups'] as $key) {
            $this->assertStringContainsString($key, $flat);
        }

        // a followups-only user holds the tool's any-of grant but not the
        // anonymize task's own permission — refused in English.
        $scoped = $this->scopedUser($company, ['crm.followups.manage']);
        $res = ToolCatalog::execute('run_system_task', ['task' => 'crm.anonymize-contacts'], $scoped);
        $this->assertStringContainsString('crm.settings.manage', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // unknown crm key still refuses with a hint
        $res = ToolCatalog::execute('run_system_task', ['task' => 'crm.bogus'], $actor);
        $this->assertStringContainsString('No whitelisted task', $res['summary']);
    }

    public function test_crm_overdue_followups_marks_and_generates(): void
    {
        [$actor, $company] = $this->crmContext();

        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Owing Customer',
            'code' => 'CUST-' . uniqid(), 'is_active' => true,
        ]);
        $contact = \Modules\Crm\Models\CrmContact::create([
            'company_id' => $company->id, 'type' => 'customer',
            'contact_status' => 'active', 'first_name' => 'Owing', 'last_name' => 'Customer',
            'customer_id' => $customer->id, 'created_by' => $actor->id,
        ]);
        $sale = Sale::create([
            'company_id' => $company->id, 'invoice_no' => 'INV-OVD-' . uniqid(),
            'customer_id' => $customer->id, 'sale_date' => now()->subDays(40)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(),
            'status' => 'COMPLETED', 'payment_status' => 'UNPAID',
            'grand_total' => 500, 'balance_due' => 500, 'created_by' => $actor->id,
        ]);
        // a scheduled follow-up whose window already closed flips to overdue
        $elapsed = \Modules\Crm\Models\CrmFollowup::create([
            'company_id' => $company->id, 'contact_id' => $contact->id,
            'title' => 'Old call', 'type' => 'call', 'status' => 'scheduled',
            'start_datetime' => now()->subDays(3), 'end_datetime' => now()->subDays(2),
            'assigned_to' => $actor->id, 'created_by' => $actor->id,
        ]);

        $res = $this->confirm('run_system_task', ['task' => 'crm.overdue-followups'], $actor);
        $this->assertSame(0, $res['data']['exit_code'], json_encode($res));
        $this->assertEquals('overdue', $elapsed->fresh()->status);
        $this->assertTrue(\Modules\Crm\Models\CrmFollowup::withoutGlobalScopes()
            ->where('sale_id', $sale->id)->where('status', 'overdue')->exists(),
            'invoice-chasing follow-up not generated');
    }

    public function test_crm_anonymize_contacts_strips_stale_inactive(): void
    {
        [$actor, $company] = $this->crmContext();

        \Modules\Crm\Models\CrmSetting::forCompany($company->id)
            ->update(['contact_retention_days' => 30]);

        $stale = \Modules\Crm\Models\CrmContact::create([
            'company_id' => $company->id, 'type' => 'lead',
            'contact_status' => 'inactive', 'first_name' => 'Old', 'last_name' => 'Lead',
            'email' => 'old-lead@example.com', 'created_by' => $actor->id,
        ]);
        // age the row past the retention window without touching other fields
        \Modules\Crm\Models\CrmContact::whereKey($stale->id)
            ->update(['updated_at' => now()->subDays(60)]);

        // a fresh inactive contact and a customer-linked one are skipped
        $fresh = \Modules\Crm\Models\CrmContact::create([
            'company_id' => $company->id, 'type' => 'lead',
            'contact_status' => 'inactive', 'first_name' => 'Recent', 'last_name' => 'Lead',
            'created_by' => $actor->id,
        ]);

        $preview = ToolCatalog::execute('run_system_task', ['task' => 'crm.anonymize-contacts'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertStringContainsString('IRREVERSIBLE', $preview['summary']);
        $this->assertNull($stale->fresh()->anonymized_at); // preview records nothing

        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'crm.anonymize-contacts', 'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertSame(0, $res['data']['exit_code'], json_encode($res));
        $this->assertNotNull($stale->fresh()->anonymized_at);
        $this->assertNull($fresh->fresh()->anonymized_at);
    }

    public function test_crm_dispatch_campaigns_runs_empty_queue(): void
    {
        [$actor] = $this->crmContext();

        $preview = ToolCatalog::execute('run_system_task', ['task' => 'crm.dispatch-campaigns'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertStringContainsString('REAL messages', $preview['summary']);

        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'crm.dispatch-campaigns', 'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertSame(0, $res['data']['exit_code'], json_encode($res));
    }
}
