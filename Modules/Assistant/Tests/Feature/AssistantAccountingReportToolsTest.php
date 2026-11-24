<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

/**
 * Accounting → Reports tab parity: the seven report tools replay the
 * page's own endpoints, so figures must match the controller exactly —
 * and the English-output contract forbids backend vocabulary
 * (source_type, account_type, bucket keys, enum statuses, snake_case
 * field names) anywhere in the response.
 */
class AssistantAccountingReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private const TOOLS = [
        'accounting_trial_balance', 'accounting_profit_loss', 'accounting_balance_sheet',
        'accounting_ledger', 'accounting_cash_flow',
        'accounting_receivables_ageing', 'accounting_payables_ageing',
    ];

    /** Backend vocabulary that must never reach a response. */
    private const BANNED = [
        'pos_sale', 'manual_journal', 'journal_reversal', 'expense_payment',
        'source_type', 'account_type', 'account_sub_type', 'contact_id',
        'journal_no', 'entry_date', 'reference_number', 'doc_date', 'bucket_label',
        'contact_name', 'balance_due', 'grand_total', 'total_debit', 'total_credit',
        'account_number', 'acc_journal', 'range_0', 'range_1', 'range_2',
        'UNPAID', 'PARTIALLY_PAID', 'FULLY_RECEIVED', 'PARTIALLY_RECEIVED',
        'POSTED', 'VOIDED', 'DRAFT', 'COMPLETED', 'ORDERED',
    ];

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        AccountingSeeder::seedForCompany($company->id);
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actor->companies()->attach($company);
        $this->actingAs($this->actor);
        return [$this->actor, $company];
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

    private function account(Company $company, string $number): Account
    {
        return Account::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('account_number', $number)
            ->firstOrFail();
    }

    /** Balanced journal, posted — the rows the reports count. */
    private function postJournal(Company $company, string $date, string $sourceType, array $lines, array $attrs = []): Journal
    {
        $journal = Journal::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'journal_no' => Journal::generateJournalNo(),
            'entry_date' => $date,
            'source_type' => $sourceType,
            'status' => 'posted',
            'posted_at' => now(),
            'created_by' => $this->actor->id,
        ], $attrs));
        foreach ($lines as [$account, $debit, $credit]) {
            JournalLine::create([
                'journal_id' => $journal->id,
                'account_id' => $account->id,
                'debit' => $debit,
                'credit' => $credit,
            ]);
        }
        return $journal;
    }

    /** Cash sale + expense payment journals across the seeded chart. */
    private function seedBooks(Company $company): array
    {
        $cash = $this->account($company, '1010');
        $revenue = $this->account($company, '4100');
        $expense = $this->account($company, '5200');

        $this->postJournal($company, '2026-03-05', 'pos_sale', [
            [$cash, 500, 0],
            [$revenue, 0, 500],
        ]);
        $this->postJournal($company, '2026-03-10', 'expense_payment', [
            [$expense, 200, 0],
            [$cash, 0, 200],
        ]);
        return [$cash, $revenue, $expense];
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

    // =====================================================================

    public function test_all_seven_registered_and_fail_closed(): void
    {
        [$actor, $company] = $this->context();

        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (self::TOOLS as $tool) {
            $this->assertContains($tool, $names, "{$tool} not registered for a reports-holder");
        }

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        $staffNames = collect(ToolCatalog::forUser($staff))->pluck('name');
        foreach (self::TOOLS as $tool) {
            $this->assertNotContains($tool, $staffNames, "{$tool} visible without accounting.reports");
            $res = ToolCatalog::execute($tool, [], $staff);
            $this->assertArrayHasKey('error', $res);
            $this->assertStringContainsString('permission', strtolower($res['error']));
        }

        $reporter = $this->scopedUser($company, ['accounting.reports']);
        $this->actingAs($reporter);
        $res = ToolCatalog::execute('accounting_trial_balance', [], $reporter);
        $this->assertArrayNotHasKey('error', $res);
    }

    public function test_trial_balance_balances_in_english(): void
    {
        [$actor, $company] = $this->context();
        $this->seedBooks($company);

        $res = ToolCatalog::execute('accounting_trial_balance', [
            'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        ], $actor);

        $this->assertStringContainsString('the books balance', $res['summary']);
        $this->assertTrue($res['data']['totals']['balanced']);
        $this->assertEquals(700.0, $res['data']['totals']['debits']);
        $this->assertEquals(700.0, $res['data']['totals']['credits']);

        $rows = collect($res['table']['rows']);
        $cash = $rows->firstWhere('account', '1010 Cash on Hand');
        $this->assertNotNull($cash);
        $this->assertSame('Asset', $cash['type']);
        $this->assertEquals(500.0, $cash['debit']);
        $this->assertEquals(200.0, $cash['credit']);
        $this->assertEquals(300.0, $cash['net']);

        // Window filter excludes the March journals.
        $res = ToolCatalog::execute('accounting_trial_balance', [
            'date_from' => '2026-04-01', 'date_to' => '2026-04-30',
        ], $actor);
        $this->assertEquals(0.0, $res['data']['totals']['debits']);

        $this->assertEnglishOnly($res, 'accounting_trial_balance');
    }

    public function test_profit_loss_net(): void
    {
        [$actor, $company] = $this->context();
        $this->seedBooks($company);

        $res = ToolCatalog::execute('accounting_profit_loss', [
            'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        ], $actor);

        $this->assertEquals(500.0, $res['data']['total_income']);
        $this->assertEquals(200.0, $res['data']['total_expenses']);
        $this->assertEquals(300.0, $res['data']['net_profit']);
        $this->assertStringContainsString('net profit 300.00', $res['summary']);

        // Cash on Hand (asset) never appears on a P&L.
        $this->assertFalse(
            collect($res['data']['income'])->merge($res['data']['expenses'])->pluck('account')->contains(fn ($a) => str_contains($a, 'Cash on Hand'))
        );

        $this->assertEnglishOnly($res, 'accounting_profit_loss');
    }

    public function test_balance_sheet_equation_holds(): void
    {
        [$actor, $company] = $this->context();
        $this->seedBooks($company);

        $res = ToolCatalog::execute('accounting_balance_sheet', ['as_of' => '2026-03-31'], $actor);

        $d = $res['data'];
        $this->assertEquals(300.0, $d['total_assets']);      // cash 500 − 200
        $this->assertEquals(300.0, $d['total_equity']);      // current-period earnings
        $this->assertEquals(0.0, $d['total_liabilities']);
        $this->assertStringContainsString('the equation holds', $res['summary']);
        $this->assertTrue(
            collect($d['equity'])->contains(fn ($r) => str_contains($r['account'], 'Current Period Earnings'))
        );

        // As-of BEFORE the journals → empty position.
        $res = ToolCatalog::execute('accounting_balance_sheet', ['as_of' => '2026-02-01'], $actor);
        $this->assertEquals(0.0, $res['data']['total_assets']);
        $this->assertEquals(0.0, $res['data']['total_equity']);

        $this->assertEnglishOnly($res, 'accounting_balance_sheet');
    }

    public function test_ledger_running_balance_and_english_sources(): void
    {
        [$actor, $company] = $this->context();
        [$cash] = $this->seedBooks($company);

        $res = ToolCatalog::execute('accounting_ledger', ['account' => 'Cash on Hand'], $actor);

        $this->assertEquals(0.0, $res['data']['opening_balance']);
        $this->assertEquals(300.0, $res['data']['closing_balance']);
        $this->assertCount(2, $res['data']['entries']);

        [$first, $second] = $res['data']['entries'];
        $this->assertSame('POS sales', $first['source']);          // not pos_sale
        $this->assertEquals(500.0, $first['balance']);
        $this->assertSame('expense payments', $second['source']);  // not expense_payment
        $this->assertEquals(300.0, $second['balance']);

        // Window from after the first journal → opening carries it forward.
        $res = ToolCatalog::execute('accounting_ledger', [
            'account' => '1010', 'date_from' => '2026-03-06',
        ], $actor);
        $this->assertEquals(500.0, $res['data']['opening_balance']);
        $this->assertEquals(300.0, $res['data']['closing_balance']);
        $this->assertCount(1, $res['data']['entries']);

        // No account → a pick-an-account prompt, not a crash.
        $res = ToolCatalog::execute('accounting_ledger', [], $actor);
        $this->assertStringContainsString('Which account', $res['summary']);

        // Unknown account → friendly miss.
        $res = ToolCatalog::execute('accounting_ledger', ['account' => 'ZZZ-Nothing'], $actor);
        $this->assertStringContainsString('No active account matching', $res['summary']);

        $this->assertEnglishOnly($res, 'accounting_ledger');
    }

    public function test_cash_flow_totals_categories_and_english(): void
    {
        [$actor, $company] = $this->context();
        $this->seedBooks($company);

        $res = ToolCatalog::execute('accounting_cash_flow', [
            'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        ], $actor);

        $t = $res['data']['totals'];
        $this->assertEquals(500.0, $t['in']);
        $this->assertEquals(200.0, $t['out']);
        $this->assertEquals(300.0, $t['net']);
        $this->assertEquals(300.0, $t['closing']);

        $cats = collect($res['data']['categories'])->keyBy('category');
        $this->assertEquals(500.0, $cats['POS Sales']['in']);
        $this->assertEquals(200.0, $cats['Expense Payments']['out']);

        // Transactions carry the friendly category, never source_type.
        $this->assertCount(2, $res['data']['transactions']);
        $this->assertSame('POS Sales', $res['data']['transactions'][0]['category']);

        // Account filter by name narrows to the one payment account.
        $res = ToolCatalog::execute('accounting_cash_flow', [
            'account' => 'Cash on Hand',
            'date_from' => '2026-03-01', 'date_to' => '2026-03-31',
        ], $actor);
        $this->assertCount(1, $res['data']['accounts']);
        $this->assertEquals(300.0, $res['data']['totals']['closing']);

        $this->assertEnglishOnly($res, 'accounting_cash_flow');
    }

    public function test_receivables_ageing_summary_and_details(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Acme Corp',
            'code' => 'CU-AR1', 'is_active' => true,
        ]);
        // 30 days overdue against the as-of date.
        Sale::create([
            'company_id' => $company->id, 'branch_id' => null,
            'invoice_no' => 'INV-AR1', 'customer_id' => $customer->id,
            'sale_date' => '2026-08-01', 'due_date' => '2026-08-22',
            'status' => 'COMPLETED', 'payment_status' => 'PARTIALLY_PAID',
            'grand_total' => 200, 'amount_paid' => 50, 'balance_due' => 150,
            'created_by' => $this->actor->id,
        ]);
        // A paid sale must not appear.
        Sale::create([
            'company_id' => $company->id, 'branch_id' => null,
            'invoice_no' => 'INV-AR2', 'customer_id' => $customer->id,
            'sale_date' => '2026-08-01', 'due_date' => '2026-08-22',
            'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'grand_total' => 90, 'amount_paid' => 90, 'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);

        $res = ToolCatalog::execute('accounting_receivables_ageing', [
            'as_of' => '2026-09-21', 'view' => 'summary',
        ], $actor);

        $this->assertStringContainsString('summary', $res['summary']);
        $row = collect($res['data']['rows'])->firstWhere('customer', 'Acme Corp');
        $this->assertNotNull($row);
        $this->assertEquals(150.0, $row['total_due']);
        $this->assertEquals(150.0, $row['bucket_1']);      // 1 – 30 Days
        $this->assertEquals(150.0, $res['data']['totals']['Total due']);
        $this->assertEquals(150.0, $res['data']['totals']['1 – 30 Days']);
        $this->assertContains('1 – 30 Days', $res['data']['bucket_labels']);

        $res = ToolCatalog::execute('accounting_receivables_ageing', [
            'as_of' => '2026-09-21', 'view' => 'details', 'customer' => 'Acme',
        ], $actor);
        $this->assertCount(1, $res['data']['rows']);
        $det = $res['data']['rows'][0];
        $this->assertSame('INV-AR1', $det['ref']);
        $this->assertSame(30, $det['days_overdue']);
        $this->assertSame('1 – 30 Days', $det['bucket']);
        $this->assertEquals(150.0, $det['balance']);

        $this->assertEnglishOnly($res, 'accounting_receivables_ageing');
    }

    public function test_payables_ageing_only_counts_received_goods(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create([
            'company_id' => $company->id, 'name' => 'Global Supplies',
            'code' => 'SP-AP1', 'type' => 'business', 'is_active' => true,
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Widget', 'sku' => 'W-1',
            'type' => 'physical', 'is_active' => true,
        ]);

        // Fully received PO — payable on the received value.
        $received = PurchaseOrder::create([
            'company_id' => $company->id, 'branch_id' => null,
            'po_number' => 'PO-AP1', 'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED', 'order_date' => '2026-08-01',
            'due_date' => '2026-08-22', 'grand_total' => 100,
            'payment_status' => 'UNPAID', 'total_paid' => 0, 'balance_due' => 100,
            'created_by' => $this->actor->id,
        ]);
        DB::table('purchase_order_items')->insert([
            'purchase_order_id' => $received->id, 'product_id' => $product->id,
            'ordered_qty' => 2, 'received_qty' => 2, 'unit_cost' => 50,
            'discount_type' => 'NONE', 'discount_value' => 0, 'discount_amount' => 0,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_cost' => 100, 'line_total' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Ordered-only PO — nothing received, nothing payable.
        $ordered = PurchaseOrder::create([
            'company_id' => $company->id, 'branch_id' => null,
            'po_number' => 'PO-AP2', 'supplier_id' => $supplier->id,
            'status' => 'ORDERED', 'order_date' => '2026-08-01',
            'grand_total' => 900, 'payment_status' => 'UNPAID',
            'total_paid' => 0, 'balance_due' => 900,
            'created_by' => $this->actor->id,
        ]);
        DB::table('purchase_order_items')->insert([
            'purchase_order_id' => $ordered->id, 'product_id' => $product->id,
            'ordered_qty' => 9, 'received_qty' => 0, 'unit_cost' => 100,
            'discount_type' => 'NONE', 'discount_value' => 0, 'discount_amount' => 0,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_cost' => 900, 'line_total' => 900,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = ToolCatalog::execute('accounting_payables_ageing', [
            'as_of' => '2026-09-21', 'view' => 'details',
        ], $actor);

        $this->assertCount(1, $res['data']['rows']);   // only PO-AP1
        $det = $res['data']['rows'][0];
        $this->assertSame('PO-AP1', $det['ref']);
        $this->assertSame('Global Supplies', $det['supplier']);
        $this->assertEquals(100.0, $det['balance']);
        $this->assertSame(30, $det['days_overdue']);

        $res = ToolCatalog::execute('accounting_payables_ageing', [
            'as_of' => '2026-09-21', 'supplier' => 'Global',
        ], $actor);
        $this->assertEquals(100.0, $res['data']['totals']['Total due']);

        $this->assertEnglishOnly($res, 'accounting_payables_ageing');
    }

    public function test_location_filter_and_bad_location(): void
    {
        [$actor, $company] = $this->context();
        [$cash, $revenue] = $this->seedBooks($company);
        $branch = \App\Models\Branch::create([
            'company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true,
        ]);
        $this->postJournal($company, '2026-03-12', 'pos_sale', [
            [$cash, 50, 0],
            [$revenue, 0, 50],
        ], ['branch_id' => $branch->id]);

        $res = ToolCatalog::execute('accounting_trial_balance', ['location' => 'Downtown'], $actor);
        $cash_row = collect($res['table']['rows'])->firstWhere('account', '1010 Cash on Hand');
        $this->assertEquals(50.0, $cash_row['debit']);   // only the branch journal

        $res = ToolCatalog::execute('accounting_trial_balance', ['location' => 'nowhere'], $actor);
        $this->assertStringContainsString('No active location matching', $res['summary']);
    }
}
