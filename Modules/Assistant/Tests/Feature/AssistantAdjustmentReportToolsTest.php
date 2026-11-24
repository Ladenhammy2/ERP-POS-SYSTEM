<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\StockAdjustmentItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantAdjustmentReportToolsTest extends TestCase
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

    private function product(string $name, string $sku): Product
    {
        return Product::create([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
            'track_stock' => true,
        ]);
    }

    private function header(string $ref, string $status, string $date, int $totalItems, float $netQty): StockAdjustmentHeader
    {
        return StockAdjustmentHeader::create([
            'reference_no' => $ref, 'adjustment_date' => $date, 'status' => $status,
            'total_items' => $totalItems, 'net_quantity' => $netQty,
            'branch_id' => null, 'created_by' => $this->actor->id,
        ]);
    }

    private function item(StockAdjustmentHeader $h, Product $p, string $direction, float $before, float $qty, string $reason, ?int $batchId = null, ?string $notes = null): StockAdjustmentItem
    {
        return StockAdjustmentItem::create([
            'stock_adjustment_header_id' => $h->id, 'product_id' => $p->id, 'batch_id' => $batchId,
            'direction' => $direction, 'current_quantity' => $before,
            'adjusted_quantity' => $qty, 'new_quantity' => $direction === 'ADD' ? $before + $qty : $before - $qty,
            'reason' => $reason, 'notes' => $notes,
        ]);
    }

    /**
     * Posted ADJ-T-001 (this month): +40 FOUND Amox (batched), −15 EXPIRED Para.
     * Draft   ADJ-T-002 (this month): −5 DAMAGED Amox.
     * Cancelled ADJ-T-003 (last month): +2 CORRECTION Para.
     * → 3 adjustments / 4 lines / 2 products / added 42 / removed 20 / net 22.
     */
    private function seedAdjustments(Company $company): array
    {
        $amox = $this->product('Amoxicillin 500mg', 'PRD-A1');
        $para = $this->product('Paracetamol 500mg', 'PRD-P1');
        $batch = ProductBatch::create([
            'company_id' => $company->id, 'branch_id' => null, 'product_id' => $amox->id,
            'batch_number' => 'B-A1', 'initial_quantity' => 10, 'current_quantity' => 10, 'unit_cost' => 10,
        ]);

        $h1 = $this->header('ADJ-T-001', 'posted', now()->toDateString(), 2, 25);
        $this->item($h1, $amox, 'ADD', 10, 40, 'FOUND', $batch->id, 'Found in back shelf');
        $this->item($h1, $para, 'SUBTRACT', 20, 15, 'EXPIRED');

        $h2 = $this->header('ADJ-T-002', 'draft', now()->toDateString(), 1, -5);
        $this->item($h2, $amox, 'SUBTRACT', 50, 5, 'DAMAGED');

        $h3 = $this->header('ADJ-T-003', 'cancelled', now()->subMonth()->toDateString(), 1, 2);
        $this->item($h3, $para, 'ADD', 5, 2, 'CORRECTION');

        return [$amox, $para];
    }

    // =====================================================================

    public function test_summary_kpis_and_charts(): void
    {
        [$actor, $company] = $this->context();
        $this->seedAdjustments($company);

        $res = ToolCatalog::execute('adjustment_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(3, $d['total_adjustments']);
        $this->assertSame(4, $d['total_line_items']);
        $this->assertSame(2, $d['total_products_affected']);
        $this->assertSame(42.0, (float) $d['total_added_qty']);
        $this->assertSame(20.0, (float) $d['total_removed_qty']);
        $this->assertSame(22.0, (float) $d['net_quantity_change']);
        $this->assertSame(1, $d['posted_count']);
        $this->assertSame(1, $d['draft_count']);
        $this->assertSame(1, $d['cancelled_count']);
        $this->assertSame(2, $d['adjustments_this_month']);

        // Reason pie counts LINES.
        $pie = collect($res['table_reason_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $pie['Found']['value']);
        $this->assertSame(1, $pie['Expired']['value']);
        $this->assertSame(1, $pie['Damaged']['value']);
        $this->assertSame(1, $pie['Correction']['value']);

        // Direction pie carries QUANTITY.
        $dir = collect($res['table_direction_distribution']['rows'])->keyBy('slice');
        $this->assertSame(42.0, (float) $dir['Added']['value']);
        $this->assertSame(20.0, (float) $dir['Removed']['value']);

        // Top products by total adjusted qty — Amox 45, Para 17.
        $this->assertSame('Amoxicillin 500mg', $res['table_top_products']['rows'][0]['slice']);
        $this->assertSame(45.0, (float) $res['table_top_products']['rows'][0]['value']);
    }

    public function test_trend_counts_documents_monthly(): void
    {
        [$actor, $company] = $this->context();
        $this->seedAdjustments($company);

        $res = ToolCatalog::execute('adjustment_report_trend', [
            'date_from' => now()->subMonth()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');

        // Trend counts HEADERS — 1 last month (cancelled), 2 this month.
        $this->assertSame(1, $rows[now()->subMonth()->format('M Y')]['adjustments']);
        $this->assertSame(2, $rows[now()->format('M Y')]['adjustments']);

        $bad = ToolCatalog::execute('adjustment_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $bad['summary']);
    }

    public function test_breakdowns_cover_reason_branch_product(): void
    {
        [$actor, $company] = $this->context();
        $this->seedAdjustments($company);

        $byReason = ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'reason'], $actor);
        $rows = collect($byReason['table']['rows'])->keyBy('reason');
        $this->assertSame(1, $rows['Found']['lines']);
        $this->assertSame(40.0, (float) $rows['Found']['added']);
        $this->assertSame(0.0, (float) $rows['Found']['removed']);
        $this->assertSame(15.0, (float) $rows['Expired']['removed']);
        $this->assertSame(-15.0, (float) $rows['Expired']['net']);

        $byProduct = ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'product'], $actor);
        $rows = collect($byProduct['table']['rows'])->keyBy('name');
        $this->assertSame(2, $rows['Amoxicillin 500mg']['count']);
        $this->assertSame(35.0, (float) $rows['Amoxicillin 500mg']['net']);
        $this->assertSame(-13.0, (float) $rows['Paracetamol 500mg']['net']);

        // All three headers are company-level → one "Unassigned" branch row.
        $byBranch = ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertCount(1, $byBranch['table']['rows']);
        $this->assertSame('Unassigned', $byBranch['table']['rows'][0]['name']);
        $this->assertSame(3, $byBranch['table']['rows'][0]['count']);
        $this->assertSame(22.0, (float) $byBranch['table']['rows'][0]['net']);

        $bad = ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_filters_and_sort(): void
    {
        [$actor, $company] = $this->context();
        $this->seedAdjustments($company);

        $res = ToolCatalog::execute('adjustment_report_details', [], $actor);
        $this->assertStringContainsString('4 adjustment line', $res['summary']);
        // Default sort is date desc with item-id tiebreak → first line of ADJ-T-001.
        $this->assertSame('ADJ-T-001', $res['table']['rows'][0]['ref']);

        // Reason + direction filters resolve to the controller's exact values.
        $res = ToolCatalog::execute('adjustment_report_details', ['reason' => 'expired', 'direction' => 'subtract'], $actor);
        $this->assertStringContainsString('1 adjustment line', $res['summary']);
        $row = $res['table']['rows'][0];
        $this->assertSame('ADJ-T-001', $row['ref']);
        $this->assertSame('Paracetamol 500mg', $row['product']);
        $this->assertSame('subtract', $row['direction']);
        $this->assertSame(20.0, $row['before']);
        $this->assertSame(15.0, $row['adjusted']);
        $this->assertSame(5.0, $row['after']);
        $this->assertSame('posted', $row['status']);

        // Search hits the reference/batch/product columns; sort honours the map.
        $res = ToolCatalog::execute('adjustment_report_details', ['search' => 'B-A1'], $actor);
        $this->assertStringContainsString('1 adjustment line', $res['summary']);
        $this->assertSame('B-A1', $res['table']['rows'][0]['batch']);

        $res = ToolCatalog::execute('adjustment_report_details', ['sort' => 'adjusted_quantity', 'direction_sort' => 'asc'], $actor);
        $this->assertSame(2.0, $res['table']['rows'][0]['adjusted']);

        // Bad filters fail early.
        $res = ToolCatalog::execute('adjustment_report_details', ['status' => 'voided'], $actor);
        $this->assertStringContainsString('status', $res['summary']);
        $res = ToolCatalog::execute('adjustment_report_details', ['product' => 'nobody'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedAdjustments($company);

        $stockClerk = $this->scopedUser($company, ['stock_adjustment.view']);
        $this->actingAs($stockClerk);
        foreach (['adjustment_report', 'adjustment_report_trend', 'adjustment_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $stockClerk), "$tool should deny stock_adjustment.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'reason'], $stockClerk));

        $reporter = $this->scopedUser($company, ['pos_reports.adjustment']);
        $this->actingAs($reporter);
        foreach (['adjustment_report', 'adjustment_report_trend', 'adjustment_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.adjustment");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('adjustment_report_breakdown', ['dimension' => 'reason'], $reporter));
    }
}
