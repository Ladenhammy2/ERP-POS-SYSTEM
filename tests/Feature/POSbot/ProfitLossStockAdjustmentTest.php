<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * P&L stock-adjustment accounting — posted SUBTRACT items feed the
 * "Inventory Write-offs" COGS line, posted ADD items offset it as
 * "Inventory Additions", valued at the batch's own unit_cost when a
 * batch is named. Draft/cancelled headers must never count — their
 * stock hasn't moved.
 */
class ProfitLossStockAdjustmentTest extends TestCase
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

        return [$user, $company];
    }

    private function makeProduct(Company $company, float $cost): Product
    {
        return Product::create([
            'company_id' => $company->id, 'name' => 'Widget-' . uniqid(), 'sku' => 'SKU-' . uniqid(),
            'type' => 'single', 'cost_price' => $cost, 'selling_price' => $cost * 2,
            'track_stock' => true, 'is_active' => true,
        ]);
    }

    private function makeAdjustment(Company $company, User $user, string $status, string $date, array $items): void
    {
        $headerId = DB::table('stock_adjustment_headers')->insertGetId([
            'company_id' => $company->id,
            'branch_id' => null,
            'reference_no' => 'ADJ-T-' . uniqid(),
            'adjustment_date' => $date,
            'total_items' => count($items),
            'status' => $status,
            'created_by' => $user->id,
            'approved_by' => $status === 'posted' ? $user->id : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($items as $item) {
            DB::table('stock_adjustment_items')->insert([
                'stock_adjustment_header_id' => $headerId,
                'product_id' => $item['product_id'],
                'batch_id' => $item['batch_id'] ?? null,
                'direction' => $item['direction'],
                'adjusted_quantity' => $item['adjusted_quantity'],
                'reason' => 'CORRECTION',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function cogsLine(array $summary, string $label): ?float
    {
        foreach ($summary['cogs'] as $line) {
            if ($line['label'] === $label) {
                return (float) $line['value'];
            }
        }
        return null;
    }

    public function test_posted_subtract_and_add_adjustments_flow_into_cogs(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, 5.0); // catalog cost — must NOT be used for batched lines
        $today = now()->toDateString();

        // Batch priced differently from current catalog cost → batch cost wins.
        $batch = ProductBatch::create([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id,
            'batch_number' => 'LOT-1', 'expiry_date' => null,
            'initial_quantity' => 100, 'current_quantity' => 100, 'unit_cost' => 8.0,
        ]);

        $this->makeAdjustment($company, $admin, 'posted', $today, [
            ['product_id' => $product->id, 'batch_id' => $batch->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 10],
        ]);
        // Unbatched ADD → valued at catalog cost_price (no batch to price from).
        $this->makeAdjustment($company, $admin, 'posted', $today, [
            ['product_id' => $product->id, 'direction' => 'ADD', 'adjusted_quantity' => 4],
        ]);
        // Draft + cancelled must be ignored entirely.
        $this->makeAdjustment($company, $admin, 'draft', $today, [
            ['product_id' => $product->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 999],
        ]);
        $this->makeAdjustment($company, $admin, 'cancelled', $today, [
            ['product_id' => $product->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 999],
        ]);

        $summary = $this->actingAs($admin)->getJson('/api/profit-loss-reports/summary')
            ->assertOk()->json('data');

        // 10 units × batch cost 8.00 — not the 5.00 catalog price.
        $this->assertEqualsWithDelta(80.0, $this->cogsLine($summary, 'Add: Inventory Write-offs'), 0.0001);
        // 4 units × catalog cost 5.00 → reported as a negative "Less" line.
        $this->assertEqualsWithDelta(-20.0, $this->cogsLine($summary, 'Less: Inventory Additions'), 0.0001);
        // Net adjustment effect inside total COGS: +80 − 20 = +60.
        $this->assertEqualsWithDelta(60.0, (float) $summary['total_cogs'], 0.0001);
    }

    public function test_adjustments_outside_date_range_are_excluded(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, 5.0);

        $this->makeAdjustment($company, $admin, 'posted', '2020-01-15', [
            ['product_id' => $product->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 10],
        ]);

        $summary = $this->actingAs($admin)->getJson('/api/profit-loss-reports/summary?date_from=2021-01-01')
            ->assertOk()->json('data');

        $this->assertEqualsWithDelta(0.0, $this->cogsLine($summary, 'Add: Inventory Write-offs'), 0.0001);
    }

    public function test_opening_stock_baseline_uses_intake_cost_and_ignores_drafts(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, 5.0); // catalog cost drifts — intake was 8.00

        // A master stock row must exist for the product to be valued at all.
        DB::table('master_product_stocks')->insert([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id,
            'quantity' => 50, 'reserved_quantity' => 0, 'available_quantity' => 50,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Posted intake: 40 units @ 8.00 = 320.00.
        $postedHeader = DB::table('opening_stock_headers')->insertGetId([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id,
            'reference_no' => 'OS-T-' . uniqid(), 'entry_date' => now()->toDateString(),
            'status' => 'posted', 'created_by' => $admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('opening_stock_items')->insert([
            'opening_stock_header_id' => $postedHeader, 'product_id' => $product->id,
            'quantity' => 40, 'unit_cost' => 8.0, 'subtotal' => 320.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Draft intake — must NOT count (never moved stock).
        $draftHeader = DB::table('opening_stock_headers')->insertGetId([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $product->id,
            'reference_no' => 'OS-T-' . uniqid(), 'entry_date' => now()->toDateString(),
            'status' => 'draft', 'created_by' => $admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('opening_stock_items')->insert([
            'opening_stock_header_id' => $draftHeader, 'product_id' => $product->id,
            'quantity' => 999, 'unit_cost' => 1.0, 'subtotal' => 999.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // No date_from → baseline path: 40 units valued at the 8.00 paid, not 5.00.
        $summary = $this->actingAs($admin)->getJson('/api/profit-loss-reports/summary')
            ->assertOk()->json('data');

        $this->assertEqualsWithDelta(320.0, (float) $summary['opening_stock_purchase'], 0.0001);
        // Sales-price valuation stays catalog-based: 40 × selling_price 10.00.
        $this->assertEqualsWithDelta(400.0, (float) $summary['opening_stock_sales'], 0.0001);
    }

    public function test_only_paid_expense_portions_hit_operating_expenses(): void
    {
        [$admin, $company] = $this->setupCompanyScope();

        $makeExpense = function (string $status, string $paymentStatus, float $amount, float $paid) use ($company) {
            DB::table('expenses')->insert([
                'company_id' => $company->id, 'branch_id' => null,
                'expense_number' => 'EXP-T-' . uniqid(), 'expense_date' => now()->toDateString(),
                'category' => 'Utilities', 'description' => 'test',
                'amount' => $amount, 'amount_paid' => $paid, 'balance_due' => $amount - $paid,
                'status' => $status, 'payment_status' => $paymentStatus,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };

        $makeExpense('APPROVED', 'PAID', 100.0, 100.0);            // counts fully
        $makeExpense('APPROVED', 'PARTIALLY_PAID', 200.0, 50.0);   // counts paid 50 only
        $makeExpense('APPROVED', 'UNPAID', 500.0, 0.0);            // excluded — liability, not spend
        $makeExpense('DRAFT', 'UNPAID', 500.0, 0.0);               // excluded

        $summary = $this->actingAs($admin)->getJson('/api/profit-loss-reports/summary')
            ->assertOk()->json('data');

        $utilities = collect($summary['operating_expenses'])->firstWhere('label', 'Utilities');
        $this->assertEqualsWithDelta(150.0, (float) $utilities['value'], 0.0001);
        $this->assertEqualsWithDelta(150.0, (float) $summary['total_operating_expenses'], 0.0001);
    }
}
