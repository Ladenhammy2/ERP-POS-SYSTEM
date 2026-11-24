<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Expense;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\StockMovement;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantProfitLossReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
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

    /**
     * One COMPLETED sale (10 × P1 @ 50 = 500 gross, unit cost 20 → COGS 200,
     * line discount 10 → net_base/net_subtotal 490 — net_subtotal MUST be
     * set or InvoiceDiscount::saleItemShareSql()'s NULLIF zeroes revenue)
     * plus one fully PAID 'rent' expense of 120.
     * Expected P&L: net revenue 490, revenue subtotal 490, COGS 200,
     * gross profit 290 (59.18%), opex 120, NET PROFIT 170 (34.69%).
     */
    private function seedStatement(Company $company, ?Branch $branch = null): array
    {
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true, 'track_stock' => true]);
        $sale = Sale::create([
            'invoice_no' => 'INV-T1', 'customer_id' => $customer->id,
            'branch_id' => $branch?->id,
            'sale_date' => '2026-11-05', 'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'grand_total' => 500, 'amount_paid' => 500, 'balance_due' => 0,
            'gross_subtotal' => 500, 'net_subtotal' => 490,
            'discount_total' => 10, 'invoice_discount_amount' => 0,
            'tax_total' => 0, 'order_tax_amount' => 0, 'shipping_charges' => 0,
            'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 10, 'unit_price' => 50, 'unit_cost' => 20,
            'discount_amount' => 10, 'net_base' => 490, 'line_total' => 490,
        ]);
        Expense::create([
            'expense_number' => 'EXP-T1', 'branch_id' => $branch?->id,
            'expense_date' => '2026-11-10', 'category' => 'rent',
            'description' => 'November rent', 'amount' => 120,
            'amount_paid' => 120, 'balance_due' => 0,
            'status' => 'APPROVED', 'payment_status' => 'PAID',
            'created_by' => $this->actor->id,
        ]);
        return [$sale, $product];
    }

    // =====================================================================

    public function test_statement_blocks_and_math_are_exact(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStatement($company);

        $res = ToolCatalog::execute('profit_loss_report', [], $actor);
        $d = $res['data'];

        // Revenue block.
        $rev = collect($d['revenue'])->keyBy('label');
        $this->assertSame(500.0, (float) $rev['Gross Sales']['value']);
        $this->assertSame(-10.0, (float) $rev['Less: Sales Discounts']['value']);
        $this->assertSame(490.0, (float) $d['net_revenue']);
        $this->assertSame(490.0, (float) $d['revenue_subtotal']); // net + shipping 0

        // COGS block → gross profit.
        $cogs = collect($d['cogs'])->keyBy('label');
        $this->assertSame(200.0, (float) $cogs['COGS (Sold Items)']['value']);
        $this->assertSame(200.0, (float) $d['total_cogs']);
        $this->assertSame(290.0, (float) $d['gross_profit']);      // 490 − 200
        $this->assertEqualsWithDelta(59.18, (float) $d['gross_profit_margin'], 0.01);

        // Opex (cash basis — amount_paid only) → net profit.
        $this->assertSame(120.0, (float) $d['total_operating_expenses']);
        $this->assertSame('Rent', $d['operating_expenses'][0]['label']);
        $this->assertSame(170.0, (float) $d['net_profit']);       // 290 − 120
        $this->assertEqualsWithDelta(34.69, (float) $d['net_profit_margin'], 0.01);
        $this->assertSame(1, $d['sales_count']);

        // The mirrored statement table exposes every block line verbatim.
        $lines = collect($res['table']['rows'])->keyBy('line');
        $this->assertSame('490.00', $lines['NET REVENUE (after returns & discounts, before tax)']['amount']);
        $this->assertSame('200.00', $lines['TOTAL COGS']['amount']);
        $this->assertSame('290.00', $lines['GROSS PROFIT']['amount']);
        $this->assertSame('120.00', $lines['TOTAL OPERATING EXPENSES']['amount']);
        $this->assertSame('170.00', $lines['NET PROFIT']['amount']);
        $this->assertSame('34.69%', $lines['Net Profit Margin']['amount']);
        $this->assertSame('120.00', $lines['Expense: Rent']['amount']);

        // The monthly trend + expense pie ride along like the page's charts.
        $trend = collect($res['table_trend']['rows'])->keyBy('period');
        $this->assertSame(490.0, (float) $trend['Nov 2026']['net_revenue']);
        $this->assertSame(200.0, (float) $trend['Nov 2026']['cogs']);
        $this->assertSame(290.0, (float) $trend['Nov 2026']['gross_profit']);
        $this->assertSame(170.0, (float) $trend['Nov 2026']['net_profit']);
        $this->assertSame('Rent', $res['table_expense_breakdown']['rows'][0]['slice']);
        $this->assertSame(120.0, (float) $res['table_expense_breakdown']['rows'][0]['value']);
    }

    public function test_trend_is_monthly_only_with_all_four_series(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStatement($company);

        $res = ToolCatalog::execute('profit_loss_trend', [
            'date_from' => '2026-11-01', 'date_to' => '2026-12-31',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');
        $this->assertSame(490.0, (float) $rows['Nov 2026']['net_revenue']);
        $this->assertSame(170.0, (float) $rows['Nov 2026']['net_profit']);
        $this->assertSame(0.0, (float) $rows['Dec 2026']['net_revenue']); // zero-filled, not skipped

        // No daily/weekly bucketing exists on this endpoint.
        $bad = ToolCatalog::execute('profit_loss_trend', ['group_by' => 'daily'], $actor);
        $this->assertStringContainsString('monthly', $bad['summary']);
    }

    public function test_breakdowns_cover_expense_and_branch_dimensions(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $this->seedStatement($company, $branch);

        $byExpense = ToolCatalog::execute('profit_loss_breakdown', ['dimension' => 'expense'], $actor);
        $row = $byExpense['table']['rows'][0];
        $this->assertSame('Rent', $row['category']);
        $this->assertSame(120.0, (float) $row['amount']);
        $this->assertSame(1, $row['count']);
        $this->assertSame('100%', $row['share']);

        $byBranch = ToolCatalog::execute('profit_loss_breakdown', ['dimension' => 'branch'], $actor);
        $row = collect($byBranch['table']['rows'])->firstWhere('branch', 'Downtown');
        $this->assertNotNull($row, json_encode($byBranch));
        $this->assertSame(490.0, (float) $row['net_revenue']);
        $this->assertSame(200.0, (float) $row['cogs']);
        $this->assertSame(290.0, (float) $row['gross_profit']);
        $this->assertSame(120.0, (float) $row['opex']);
        $this->assertSame(170.0, (float) $row['net_profit']);
        $this->assertSame('34.69%', $row['margin']);

        $bad = ToolCatalog::execute('profit_loss_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_stock_valuation_grid_totals_and_movement_math(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true, 'track_stock' => true]);
        MasterProductStock::create(['company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id, 'quantity' => 15]);
        // +5 units arrived AFTER the closing cutoff — closing must subtract it.
        // created_at is not fillable — stamp the post-cutoff date explicitly.
        $movement = StockMovement::create([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id,
            'movement_type' => 'PURCHASE_RECEIPT', 'reference_no' => 'GRN-T1', 'reference_type' => 'grn',
            'quantity_delta' => 5, 'new_qty' => 15,
        ]);
        $movement->created_at = '2026-12-01 00:00:00';
        $movement->save();

        $res = ToolCatalog::execute('profit_loss_stock_valuation', ['date_to' => '2026-11-30'], $actor);
        $row = $res['table']['rows'][0];
        $this->assertSame('Amox 500', $row['product']);
        $this->assertSame(10.0, (float) $row['open_qty']);   // 15 − all movements since epoch
        $this->assertSame(10.0, (float) $row['close_qty']);  // 15 − 5 after date_to
        $this->assertSame(200.0, (float) $row['open_cost']);
        $this->assertSame(500.0, (float) $row['open_sell']);
        $this->assertSame(200.0, (float) $row['close_cost']);
        $this->assertSame(500.0, (float) $row['close_sell']);
        $this->assertSame(200.0, (float) $res['data']['totals']['closing_purchase']);

        // No date_to → closing IS the current stock.
        $res = ToolCatalog::execute('profit_loss_stock_valuation', [], $actor);
        $this->assertSame(15.0, (float) $res['table']['rows'][0]['close_qty']);
        $this->assertSame(300.0, (float) $res['data']['totals']['closing_purchase']);

        // Search narrows the grid.
        $res = ToolCatalog::execute('profit_loss_stock_valuation', ['search' => 'nope'], $actor);
        $this->assertSame(0, $res['data']['total']);
    }

    public function test_filters_narrow_every_block_and_bad_refs_fail_early(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $this->seedStatement($company, $branch);

        // Out-of-range date zeroes the whole statement.
        $res = ToolCatalog::execute('profit_loss_report', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'], $actor);
        $this->assertSame(0, $res['data']['sales_count']);
        $this->assertSame(0.0, (float) $res['data']['net_revenue']);
        $this->assertSame(0.0, (float) $res['data']['total_operating_expenses']);
        $this->assertSame(0.0, (float) $res['data']['net_profit']);

        // Friendly branch ref resolves and keeps the branch's rows.
        $res = ToolCatalog::execute('profit_loss_report', ['location' => 'downtown'], $actor);
        $this->assertSame(490.0, (float) $res['data']['net_revenue'], json_encode($res));
        $this->assertSame(170.0, (float) $res['data']['net_profit']);

        $res = ToolCatalog::execute('profit_loss_report', ['location' => 'nowhere'], $actor);
        $this->assertStringContainsString('No active location', $res['summary']);
    }

    public function test_expense_scope_is_cash_basis_only(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStatement($company);
        // An APPROVED-but-UNPAID expense contributes nothing to P&L opex.
        Expense::create([
            'expense_number' => 'EXP-T2', 'expense_date' => '2026-11-12',
            'category' => 'utilities', 'description' => 'Power bill',
            'amount' => 80, 'amount_paid' => 0, 'balance_due' => 80,
            'status' => 'APPROVED', 'payment_status' => 'UNPAID',
            'created_by' => $this->actor->id,
        ]);
        // A PARTIALLY_PAID expense contributes only its paid portion.
        Expense::create([
            'expense_number' => 'EXP-T3', 'expense_date' => '2026-11-13',
            'category' => 'supplies', 'description' => 'Paper',
            'amount' => 50, 'amount_paid' => 20, 'balance_due' => 30,
            'status' => 'APPROVED', 'payment_status' => 'PARTIALLY_PAID',
            'created_by' => $this->actor->id,
        ]);

        $res = ToolCatalog::execute('profit_loss_report', [], $actor);
        // 120 rent + 20 supplies — the unpaid 80 never lands.
        $this->assertSame(140.0, (float) $res['data']['total_operating_expenses'], json_encode($res['data']['operating_expenses']));
        $this->assertSame(150.0, (float) $res['data']['net_profit']); // 290 − 140

        $rows = collect($res['data']['operating_expenses'])->keyBy('label');
        $this->assertSame(120.0, (float) $rows['Rent']['value']);
        $this->assertSame(20.0, (float) $rows['Supplies']['value']);
        $this->assertArrayNotHasKey('Utilities', $rows);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStatement($company);

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        foreach (['profit_loss_report', 'profit_loss_trend', 'profit_loss_stock_valuation'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny sales.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('profit_loss_breakdown', ['dimension' => 'expense'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.profit_loss']);
        $this->actingAs($reporter);
        foreach (['profit_loss_report', 'profit_loss_trend', 'profit_loss_stock_valuation'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.profit_loss");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('profit_loss_breakdown', ['dimension' => 'expense'], $reporter));
    }
}
