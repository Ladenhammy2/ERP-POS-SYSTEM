<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantRegistryReportToolsTest extends TestCase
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
     * Two CLOSED drawers + one still-OPEN drawer.
     *   REG-T1 closed: float 100, cash sales 300, payins 50, payouts 100,
     *       expected 350, counted 340 → variance −10 (SHORT).
     *   REG-T2 closed (Jane, Downtown): float 200, cash sales 100,
     *       payouts 50, expected 250, counted 260 → variance +10 (OVER).
     *   REG-T3 open: float 50 — grid recomputes live: a 120 CASH sale
     *       and a 20 payout land expected at 150, no variance yet.
     * KPIs: 3 sessions (1 open/2 closed), floats 350, cash sales 400,
     *   payins 50, payouts 150, expected 600, counted 600, variance 0.
     */
    private function seedRegisters(User $jane, Branch $branch): array
    {
        $reg1 = PosRegister::create([
            'register_no' => 'REG-T1', 'user_id' => $this->actor->id, 'branch_id' => null,
            'status' => 'CLOSED',
            'opened_at' => '2026-11-01 08:00:00', 'closed_at' => '2026-11-01 18:00:00',
            'opening_float' => 100, 'total_cash_sales' => 300,
            'total_payins' => 50, 'total_payouts' => 100,
            'expected_cash' => 350, 'closing_cash_count' => 340, 'variance' => -10,
            'created_by' => $this->actor->id,
        ]);
        $reg2 = PosRegister::create([
            'register_no' => 'REG-T2', 'user_id' => $jane->id, 'branch_id' => $branch->id,
            'status' => 'CLOSED',
            'opened_at' => '2026-11-03 09:00:00', 'closed_at' => '2026-11-03 17:00:00',
            'opening_float' => 200, 'total_cash_sales' => 100,
            'total_payins' => 0, 'total_payouts' => 50,
            'expected_cash' => 250, 'closing_cash_count' => 260, 'variance' => 10,
            'created_by' => $jane->id,
        ]);
        $reg3 = PosRegister::create([
            'register_no' => 'REG-T3', 'user_id' => $this->actor->id, 'branch_id' => null,
            'status' => 'OPEN',
            'opened_at' => '2026-11-04 08:00:00',
            'opening_float' => 50,
            'created_by' => $this->actor->id,
        ]);

        // Live drawer math: +120 cash sale, −20 payout → expected 150.
        $sale = Sale::create([
            'invoice_no' => 'INV-R1', 'register_id' => $reg3->id, 'branch_id' => null,
            'sale_date' => now()->toDateString(), 'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'grand_total' => 120, 'amount_paid' => 120, 'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);
        SalePayment::create([
            'payment_no' => 'SP-R1', 'sale_id' => $sale->id, 'branch_id' => null,
            'payment_date' => now()->toDateString(), 'amount' => 120,
            'payment_method' => 'CASH',
            'created_by' => $this->actor->id, 'collected_by' => $this->actor->id,
        ]);
        PosRegisterMovement::create([
            'register_id' => $reg3->id, 'branch_id' => null,
            'type' => 'PAYOUT', 'amount' => 20, 'reason' => 'Bank deposit',
            'created_by' => $this->actor->id,
        ]);

        return [$reg1, $reg2, $reg3];
    }

    // =====================================================================

    public function test_kpi_summary_reconciles_closed_drawers(): void
    {
        [$actor, $company] = $this->context();
        $jane = $this->scopedUser($company, ['pos_terminal.view']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'BR-DT', 'is_active' => true]);
        $this->seedRegisters($jane, $branch);

        $res = ToolCatalog::execute('registry_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(3, $d['total_registers']);
        $this->assertSame(1, $d['open_count']);
        $this->assertSame(2, $d['closed_count']);
        $this->assertSame(350.0, (float) $d['total_opening_float']);
        $this->assertSame(400.0, (float) $d['total_cash_sales']);
        $this->assertSame(50.0, (float) $d['total_payins']);
        $this->assertSame(150.0, (float) $d['total_payouts']);
        // Reconciliation covers CLOSED drawers only.
        $this->assertSame(600.0, (float) $d['total_expected_cash']);
        $this->assertSame(600.0, (float) $d['total_closing_cash']);
        $this->assertSame(0.0, (float) $d['total_variance']); // −10 +10 nets out
        $this->assertStringContainsString('variance 0.00', $res['summary']);
    }

    public function test_details_grid_rows_and_live_open_register(): void
    {
        [$actor, $company] = $this->context();
        $jane = $this->scopedUser($company, ['pos_terminal.view']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'BR-DT', 'is_active' => true]);
        $this->seedRegisters($jane, $branch);

        $res = ToolCatalog::execute('registry_report_details', [], $actor);
        $this->assertStringContainsString('3 register session', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('no');

        $this->assertSame('closed', $rows['REG-T1']['status']);
        $this->assertSame('Head Office', $rows['REG-T1']['branch']);
        $this->assertSame(350.0, (float) $rows['REG-T1']['expected']);
        $this->assertSame(340.0, (float) $rows['REG-T1']['counted']);
        $this->assertSame(-10.0, (float) $rows['REG-T1']['variance']);

        $this->assertSame($jane->name, $rows['REG-T2']['cashier']);
        $this->assertSame('Downtown', $rows['REG-T2']['branch']);
        $this->assertSame(10.0, (float) $rows['REG-T2']['variance']);

        // The OPEN drawer is hydrated live: 50 float + 120 cash − 20 payout.
        $this->assertSame('open', $rows['REG-T3']['status']);
        $this->assertSame(120.0, (float) $rows['REG-T3']['cash_sales']);
        $this->assertSame(20.0, (float) $rows['REG-T3']['payouts']);
        $this->assertSame(150.0, (float) $rows['REG-T3']['expected']);
        $this->assertNull($rows['REG-T3']['counted']);
        $this->assertNull($rows['REG-T3']['variance']);
    }

    public function test_filters_sort_and_search(): void
    {
        [$actor, $company] = $this->context();
        $jane = $this->scopedUser($company, ['pos_terminal.view']);
        $jane->update(['name' => 'Jane Cashier']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'BR-DT', 'is_active' => true]);
        $this->seedRegisters($jane, $branch);

        // Status filter.
        $res = ToolCatalog::execute('registry_report_details', ['status' => 'open'], $actor);
        $this->assertSame(['REG-T3'], array_column($res['table']['rows'], 'no'));

        // Cashier resolves a staff name → user_id.
        $res = ToolCatalog::execute('registry_report_details', ['cashier' => 'Jane'], $actor);
        $this->assertSame(['REG-T2'], array_column($res['table']['rows'], 'no'));

        // Location → branch_id (0 = head office sentinel).
        $res = ToolCatalog::execute('registry_report_details', ['location' => 'Downtown'], $actor);
        $this->assertSame(['REG-T2'], array_column($res['table']['rows'], 'no'));
        $res = ToolCatalog::execute('registry_report_details', ['location' => 'head office'], $actor);
        $this->assertSame(['REG-T3', 'REG-T1'], array_column($res['table']['rows'], 'no'));

        // Opened-date range (opened_at, not closed_at).
        $res = ToolCatalog::execute('registry_report_details', ['date_from' => '2026-11-03'], $actor);
        $this->assertSame(['REG-T3', 'REG-T2'], array_column($res['table']['rows'], 'no'));

        // Free-text search hits the register number.
        $res = ToolCatalog::execute('registry_report_details', ['search' => 'REG-T1'], $actor);
        $this->assertSame(['REG-T1'], array_column($res['table']['rows'], 'no'));

        // Sort by variance desc → the +10 drawer first.
        $res = ToolCatalog::execute('registry_report_details', ['sort' => 'variance', 'direction' => 'desc'], $actor);
        $this->assertSame('REG-T2', $res['table']['rows'][0]['no']);

        // The summary endpoint honours the same filters.
        $res = ToolCatalog::execute('registry_report', ['status' => 'closed'], $actor);
        $this->assertSame(2, $res['data']['total_registers']);
        $this->assertSame(0, $res['data']['open_count']);
        $res = ToolCatalog::execute('registry_report', ['location' => 'Downtown'], $actor);
        $this->assertSame(1, $res['data']['total_registers']);
        $this->assertSame(10.0, (float) $res['data']['total_variance']);

        // Bad inputs fail early with friendly summaries.
        $res = ToolCatalog::execute('registry_report_details', ['status' => 'paused'], $actor);
        $this->assertStringContainsString('open or closed', $res['summary']);
        $res = ToolCatalog::execute('registry_report_details', ['cashier' => 'nobody'], $actor);
        $this->assertStringContainsString('No staff member matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $jane = $this->scopedUser($company, ['pos_terminal.view']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'BR-DT', 'is_active' => true]);
        $this->seedRegisters($jane, $branch);

        // pos_terminal.view opens the page endpoint but not this tool —
        // the report grant is pos_reports.registry.
        $staff = $this->scopedUser($company, ['pos_terminal.view']);
        $this->actingAs($staff);
        foreach (['registry_report', 'registry_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny pos_terminal.view");
        }

        $reporter = $this->scopedUser($company, ['pos_reports.registry']);
        $this->actingAs($reporter);
        foreach (['registry_report', 'registry_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.registry");
        }
    }
}
