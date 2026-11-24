<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Repair\Database\Seeders\RepairSeeder;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepJobStatusLog;
use Modules\Repair\Models\RepStatus;
use Tests\TestCase;

class AssistantRepairToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Repair Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        RepairSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        static $n = 0;
        $n++;
        $role = Role::create(['name' => 'Scoped '.$n, 'code' => 'scoped'.$n, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = \App\Models\Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function repStatus(string $name, array $over = []): RepStatus
    {
        return RepStatus::create(array_merge([
            'company_id' => Company::first()->id, 'name' => $name,
            'sort_order' => 10, 'is_default' => false,
            'is_terminal' => false, 'releases_device' => false, 'notify_customer' => false,
        ], $over));
    }

    private function job(array $over = []): RepJobSheet
    {
        return RepJobSheet::create(array_merge([
            'company_id' => Company::first()->id,
            'job_sheet_no' => 'JS-'.str_pad((string) (RepJobSheet::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'customer_id' => Customer::first()?->id ?? Customer::create(['name' => 'Walk-in', 'is_active' => true])->id,
            'status_id' => RepStatus::first()?->id,
            'issue_description' => 'screen cracked',
            'estimated_charge' => 120,
            'serial_imei' => '356938035643809',
            'created_by' => User::first()?->id,
        ], $over));
    }

    // ------------------------------------------------------------------

    public function test_list_repair_jobs_masks_serials_by_grant(): void
    {
        [, $company] = $this->context();
        $cust = Customer::create(['name' => 'Amina Yusuf', 'is_active' => true]);
        $pending = $this->repStatus('Pending', ['is_default' => true]);
        $this->job(['customer_id' => $cust->id, 'status_id' => $pending->id]);

        $viewer = $this->scopedUser($company, ['repair.job_sheets.view']);
        $manager = $this->scopedUser($company, ['repair.manage']);

        $res = ToolCatalog::execute('list_repair_jobs', [], $viewer);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $flat = json_encode($res);
        $this->assertStringContainsString('Amina Yusuf', $flat);
        $this->assertStringContainsString('****3809', $flat);           // masked
        $this->assertStringNotContainsString('356938035643809', $flat);  // never full

        $res = ToolCatalog::execute('list_repair_jobs', [], $manager);
        $this->assertStringContainsString('356938035643809', json_encode($res)); // manager sees full
    }

    public function test_list_repair_jobs_filters(): void
    {
        [$actor] = $this->context();
        $cust = Customer::create(['name' => 'Bob Phones', 'is_active' => true]);
        $open = $this->repStatus('In Progress');
        $closed = $this->repStatus('Delivered', ['is_terminal' => true, 'releases_device' => true]);
        $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-OPEN']);
        $this->job(['customer_id' => $cust->id, 'status_id' => $closed->id, 'job_sheet_no' => 'JS-DONE']);

        // open_only hides the closed job
        $res = ToolCatalog::execute('list_repair_jobs', ['open_only' => true], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('JS-OPEN', $flat);
        $this->assertStringNotContainsString('JS-DONE', $flat);

        // status name filter
        $res = ToolCatalog::execute('list_repair_jobs', ['status' => 'delivered'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('JS-DONE', $flat);
        $this->assertStringNotContainsString('JS-OPEN', $flat);

        // unknown status → English miss
        $res = ToolCatalog::execute('list_repair_jobs', ['status' => 'zzz'], $actor);
        $this->assertStringContainsString('No repair status', $res['summary']);

        // search by customer name
        $res = ToolCatalog::execute('list_repair_jobs', ['search' => 'Bob Phones'], $actor);
        $this->assertStringContainsString('2 repair job(s)', $res['summary']);
    }

    public function test_get_repair_job_card(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Phone Owner', 'is_active' => true]);
        $open = $this->repStatus('Received', ['is_default' => true]);
        $prog = $this->repStatus('In Progress');
        $job = $this->job([
            'customer_id' => $cust->id, 'status_id' => $prog->id,
            'job_sheet_no' => 'JS-0007', 'device_password' => 'pin1234',
            'issue_description' => 'won\'t charge', 'technician_notes' => 'port corroded',
            'checklist_results' => [['label' => 'Powers on', 'checked' => true], ['label' => 'Screen intact', 'checked' => false, 'note' => 'cracked']],
        ]);
        RepJobStatusLog::create([
            'company_id' => $company->id, 'job_sheet_id' => $job->id,
            'from_status_id' => $open->id, 'to_status_id' => $prog->id,
            'changed_by' => $actor->id, 'note' => 'started bench work',
        ]);

        $res = ToolCatalog::execute('get_repair_job', ['job' => 'JS-0007'], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $flat = json_encode($res);
        $this->assertStringContainsString('JS-0007', $flat);
        $this->assertStringContainsString('Phone Owner', $flat);
        $this->assertStringContainsString('won\'t charge', $flat);
        $this->assertStringContainsString('port corroded', $flat);
        $this->assertStringContainsString('Received', $flat);               // timeline from
        $this->assertStringContainsString('started bench work', $flat);   // log note
        $this->assertStringContainsString('Powers on', $flat);            // checklist
        $this->assertStringContainsString('passcode', $flat);             // has_password → English

        // the stored passcode NEVER leaks, in any form
        $this->assertStringNotContainsString('pin1234', $flat);
        foreach (['device_password', 'serial_imei_hash', 'status_id', 'job_sheet_id',
                  'rep_job_sheets', 'checklist_results', 'status_logs', 'changed_by',
                  'is_terminal', 'releases_device', 'customer_id', 'sale_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_get_repair_job_miss_and_ambiguity(): void
    {
        [$actor] = $this->context();
        $this->repStatus('Pending');
        $this->job(['job_sheet_no' => 'JS-0100']);
        $this->job(['job_sheet_no' => 'JS-0101']);

        $res = ToolCatalog::execute('get_repair_job', ['job' => 'JS-010'], $actor);
        $this->assertStringContainsString('which one', $res['summary']);
        $this->assertStringContainsString('JS-0100', $res['summary']);

        $res = ToolCatalog::execute('get_repair_job', ['job' => 'ZZZ'], $actor);
        $this->assertStringContainsString('No job sheet', $res['summary']);
    }

    public function test_repair_statuses_pipeline_in_english(): void
    {
        [$actor] = $this->context();
        $this->repStatus('Pending', ['is_default' => true]);
        $this->repStatus('In Progress', ['sort_order' => 20]);
        $this->repStatus('Delivered', ['sort_order' => 30, 'is_terminal' => true, 'releases_device' => true, 'notify_customer' => true]);

        $res = ToolCatalog::execute('repair_statuses', [], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $flat = json_encode($res);
        $this->assertStringContainsString('3 repair status(es)', $flat);
        $this->assertStringContainsString('new jobs start here', $flat);
        $this->assertStringContainsString('closes the job', $flat);
        $this->assertStringContainsString('hands the device back', $flat);
        $this->assertStringContainsString('messages the customer', $flat);
        foreach (['is_terminal', 'releases_device', 'notify_customer', 'is_default', 'sort_order'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat, "banned '{$banned}' leaked");
        }
    }

    public function test_repair_permission_gate(): void
    {
        [, $company] = $this->context();
        $this->repStatus('Pending');
        $this->job(['job_sheet_no' => 'JS-0001']);

        $viewer = $this->scopedUser($company, ['repair.job_sheets.view']);
        $tech = $this->scopedUser($company, ['repair.job_sheets.status']); // status-only tech: no read grant
        $none = $this->scopedUser($company, ['sales.view']);

        foreach (['list_repair_jobs' => [], 'get_repair_job' => ['job' => 'JS-0001'], 'repair_statuses' => []] as $tool => $args) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, $args, $viewer), $tool);
        }
        // a technician whose grant only moves statuses cannot read the board
        $this->assertArrayHasKey('error', ToolCatalog::execute('list_repair_jobs', [], $tech));
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_repair_job', ['job' => 'JS-0001'], $none));
    }

    // ------------------------------------------------------------------
    // Writes — preview → confirm_token → real controller
    // ------------------------------------------------------------------

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_create_repair_job_previews_then_creates(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Device Owner', 'is_active' => true]);
        $this->repStatus('Pending', ['is_default' => true]);
        $brand = \Modules\Repair\Models\RepBrand::create(['company_id' => $company->id, 'name' => 'Tecno', 'is_active' => true]);

        // preview — nothing written
        $preview = ToolCatalog::execute('create_repair_job', [
            'customer' => 'Device Owner', 'brand' => 'Tecno',
            'serial' => 'SN-998877', 'issue' => 'dead screen',
            'estimate' => 150, 'device_passcode' => '4321',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertStringContainsString('Device Owner', $preview['summary']);
        $this->assertStringContainsString('passcode', $preview['summary']);
        $this->assertStringNotContainsString('4321', json_encode($preview));
        $this->assertSame(0, RepJobSheet::count());

        // confirm — real intake
        $res = ToolCatalog::execute('create_repair_job', [
            'customer' => 'Device Owner', 'brand' => 'Tecno',
            'serial' => 'SN-998877', 'issue' => 'dead screen',
            'estimate' => 150, 'device_passcode' => '4321',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $job = RepJobSheet::firstOrFail();
        $this->assertSame($cust->id, $job->customer_id);
        $this->assertSame($brand->id, $job->brand_id);
        $this->assertTrue($job->has_password);
        $this->assertStringContainsString($job->job_sheet_no, $res['summary']);
    }

    public function test_create_repair_job_registers_new_customer(): void
    {
        [$actor] = $this->context();
        $this->repStatus('Pending', ['is_default' => true]);

        $res = $this->confirm('create_repair_job', [
            'customer_name' => 'Fresh Face', 'customer_phone' => '0711000111',
            'issue' => 'battery swollen',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $cust = Customer::where('name', 'Fresh Face')->firstOrFail();
        $this->assertSame($cust->id, RepJobSheet::firstOrFail()->customer_id);
    }

    public function test_create_repair_job_guards(): void
    {
        [$actor] = $this->context();
        $this->repStatus('Pending', ['is_default' => true]);

        // no customer at all
        $res = ToolCatalog::execute('create_repair_job', ['issue' => 'x'], $actor);
        $this->assertStringContainsString('Which customer', $res['summary']);

        // bad brand → no token
        Customer::create(['name' => 'C1', 'is_active' => true]);
        $res = ToolCatalog::execute('create_repair_job', ['customer' => 'C1', 'brand' => 'NoBrand'], $actor);
        $this->assertStringContainsString('No device brand', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // terminal start refused upfront
        $this->repStatus('Closed Shop', ['is_terminal' => true]);
        $res = ToolCatalog::execute('create_repair_job', ['customer' => 'C1', 'status' => 'Closed Shop'], $actor);
        $this->assertStringContainsString("can't start", $res['summary']);
        $this->assertSame(0, RepJobSheet::count());
    }

    public function test_update_repair_job_merges_and_locks(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('In Progress');
        $done = $this->repStatus('Completed', ['is_terminal' => true]);
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-ED1']);

        // merge edit on an open job
        $res = $this->confirm('update_repair_job', [
            'job' => 'JS-ED1', 'estimate' => 200, 'issue' => 'replaced diagnosis',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(200.0, (float) $job->fresh()->estimated_charge);
        $this->assertSame('replaced diagnosis', $job->fresh()->issue_description);

        // closed job — only technician notes allowed
        $job->update(['status_id' => $done->id]);
        $res = ToolCatalog::execute('update_repair_job', [
            'job' => 'JS-ED1', 'estimate' => 999,
        ], $actor);
        $this->assertStringContainsString('only technician notes', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertSame(200.0, (float) $job->fresh()->estimated_charge);

        $res = $this->confirm('update_repair_job', [
            'job' => 'JS-ED1', 'technician_notes' => 'closed out clean',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('closed out clean', $job->fresh()->technician_notes);
    }

    public function test_change_status_guards_and_executes(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $prog = $this->repStatus('In Progress');
        $ready = $this->repStatus('Ready for Pickup', ['notify_customer' => true]);
        $delivered = $this->repStatus('Delivered', ['is_terminal' => true, 'releases_device' => true]);
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $prog->id, 'job_sheet_no' => 'JS-MV1']);

        // release with no invoice → hard refusal for a manager without the override grant
        $manager = $this->scopedUser($company, ['repair.job_sheets.manage']);
        $res = ToolCatalog::execute('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'delivered',
        ], $manager);
        $this->assertStringContainsString('no invoice', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // admin holds release_unpaid → still demands a written reason before the token
        $res = ToolCatalog::execute('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'delivered',
        ], $actor);
        $this->assertStringContainsString('money still owed', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // …and with the note the override goes through
        $res = $this->confirm('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'delivered', 'note' => 'owner collecting today',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame($delivered->id, $job->fresh()->status_id);
        RepJobSheet::whereKey($job->id)->update(['status_id' => $prog->id]); // reopen for the next leg

        // technician grant can't move to terminal
        $tech = $this->scopedUser($company, ['repair.job_sheets.status']);
        $res = ToolCatalog::execute('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'delivered',
        ], $tech);
        $this->assertStringContainsString('closes the job', $res['summary']);

        // technician CAN do working-step moves
        $res = $this->confirm('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'ready for pickup', 'note' => 'bench done',
        ], $tech);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame($ready->id, $job->fresh()->status_id);
        $log = RepJobStatusLog::where('job_sheet_id', $job->id)->latest('id')->first();
        $this->assertSame('bench done', $log->note);

        // already-there → no-op in English
        $res = ToolCatalog::execute('change_repair_job_status', [
            'job' => 'JS-MV1', 'status' => 'ready for pickup',
        ], $actor);
        $this->assertStringContainsString('already', $res['summary']);
    }

    public function test_archive_repair_job_reason_and_guards(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('Pending');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-ARC']);

        // reason required
        $res = ToolCatalog::execute('archive_repair_job', ['job' => 'JS-ARC'], $actor);
        $this->assertStringContainsString('reason', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // preview → confirm archives
        $res = $this->confirm('archive_repair_job', [
            'job' => 'JS-ARC', 'reason' => 'duplicate intake',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSoftDeleted('rep_job_sheets', ['id' => $job->id]);

        // invoiced job refuses before token
        $sale = \App\Models\POSbot\Sale::create([
            'company_id' => $company->id, 'invoice_no' => 'INV-REP-1',
            'customer_id' => $cust->id, 'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED', 'payment_status' => 'UNPAID',
            'grand_total' => 100, 'balance_due' => 100, 'created_by' => $actor->id,
        ]);
        $job2 = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'sale_id' => $sale->id]);
        $res = ToolCatalog::execute('archive_repair_job', [
            'job' => $job2->job_sheet_no, 'reason' => 'try anyway',
        ], $actor);
        $this->assertStringContainsString('invoice', $res['summary']);
        $this->assertNull(RepJobSheet::withTrashed()->find($job2->id)->deleted_at);
    }

    public function test_write_permission_matrix(): void
    {
        [, $company] = $this->context();
        $this->repStatus('Pending', ['is_default' => true]);
        Customer::create(['name' => 'C1', 'is_active' => true]);
        $viewer = $this->scopedUser($company, ['repair.job_sheets.view']);
        $manager = $this->scopedUser($company, ['repair.job_sheets.manage']);
        $archiver = $this->scopedUser($company, ['repair.archive_jobs']);

        foreach (['create_repair_job', 'update_repair_job'] as $tool) {
            $args = $tool === 'create_repair_job' ? ['customer' => 'C1'] : ['job' => 'JS-x', 'estimate' => 1];
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, $args, $viewer), "{$tool} viewer");
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, $args, $archiver), "{$tool} archiver");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('archive_repair_job', ['job' => 'x', 'reason' => 'abcde'], $manager));
        $this->assertArrayHasKey('error', ToolCatalog::execute('change_repair_job_status', ['job' => 'x', 'status' => 'y'], $viewer));
    }

    // ------------------------------------------------------------------
    // Money — deposits, invoicing, payments, void, notify
    // ------------------------------------------------------------------

    private function part(RepJobSheet $job, Company $company, array $over = []): void
    {
        $product = \App\Models\POSbot\Product::create([
            'company_id' => $company->id, 'name' => $over['name'] ?? 'Screen Assembly',
            'sku' => 'SCR-' . uniqid(), 'type' => 'physical',
            'cost_price' => 20, 'selling_price' => 50,
            'track_stock' => false, 'is_active' => true,
        ]);
        $job->parts()->create(array_merge([
            'company_id' => $company->id, 'product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 50, 'status' => 'estimated',
        ], \Illuminate\Support\Arr::except($over, 'name')));
    }

    /** Labor/diagnostic charge lines need the settings' service products. */
    private function serviceProducts(Company $company): void
    {
        $mk = fn (string $name, string $sku) => \App\Models\POSbot\Product::create([
            'company_id' => $company->id, 'name' => $name, 'sku' => $sku,
            'type' => 'service', 'cost_price' => 0, 'selling_price' => 0,
            'track_stock' => false, 'is_active' => true,
        ]);
        \Modules\Repair\Models\RepSetting::forCompany($company->id)->update([
            'labor_product_id' => $mk('Repair Labor', 'REP-LABOR-' . uniqid())->id,
            'diagnostic_product_id' => $mk('Diagnostic Fee', 'REP-DIAG-' . uniqid())->id,
        ]);
    }

    public function test_deposit_take_list_and_refund(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('In Progress');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-DEP']);

        // take — preview mints nothing
        $preview = ToolCatalog::execute('take_repair_deposit', [
            'job' => 'JS-DEP', 'amount' => 40, 'method' => 'mobile money',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertSame(0, \Modules\Repair\Models\RepDeposit::count());

        $res = ToolCatalog::execute('take_repair_deposit', [
            'job' => 'JS-DEP', 'amount' => 40, 'method' => 'mobile money',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $dep = \Modules\Repair\Models\RepDeposit::firstOrFail();
        $this->assertSame(40.0, (float) $dep->balance);
        $this->assertStringContainsString($dep->deposit_no, $res['summary']);

        // list shows it in English
        $list = ToolCatalog::execute('list_repair_deposits', ['job' => 'JS-DEP'], $actor);
        $this->assertStringContainsString('40.00 still held', $list['summary']);
        $this->assertStringContainsString('mobile money', json_encode($list));
        $this->assertStringNotContainsString('MOBILE_MONEY', json_encode($list));

        // over-balance refund refused before token
        $res = ToolCatalog::execute('refund_repair_deposit', [
            'job' => 'JS-DEP', 'amount' => 99, 'method' => 'mobile money', 'reason' => 'too much',
        ], $actor);
        $this->assertStringContainsString('left', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // partial refund confirms
        $res = $this->confirm('refund_repair_deposit', [
            'job' => 'JS-DEP', 'amount' => 10, 'method' => 'mobile money', 'reason' => 'overpaid at intake',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(30.0, (float) $dep->fresh()->balance);
    }

    public function test_deposit_refund_own_receipt_blocked(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('Open');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id]);

        // a clerk (refund grant, no repair.manage) received the money
        $clerk = $this->scopedUser($company, ['repair.refund_deposits']);
        \Modules\Repair\Models\RepDeposit::create([
            'company_id' => $company->id, 'job_sheet_id' => $job->id,
            'deposit_no' => 'DEP-OWN-1', 'amount' => 50, 'payment_method' => 'CASH',
            'received_by' => $clerk->id,
        ]);
        $res = ToolCatalog::execute('refund_repair_deposit', [
            'job' => $job->job_sheet_no, 'method' => 'cash', 'reason' => 'cannot self-refund',
        ], $clerk);
        $this->assertStringContainsString('cannot refund a deposit you received', $res['summary']);
        $this->assertSame(0, \Modules\Repair\Models\RepDepositRefund::count());
    }

    public function test_create_repair_invoice_bills_parts_charges_and_locks(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('In Progress');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-BILL']);
        $this->serviceProducts($company);
        $this->part($job, $company);

        // preview — nothing billed
        $preview = ToolCatalog::execute('create_repair_invoice', [
            'job' => 'JS-BILL',
            'charges' => [['kind' => 'labor', 'amount' => 30], ['kind' => 'diagnostic', 'amount' => 10]],
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertStringContainsString('labor 30.00', $preview['summary']);
        $this->assertStringContainsString('Screen Assembly', $preview['summary']);
        $this->assertNull($job->fresh()->sale_id);

        $res = ToolCatalog::execute('create_repair_invoice', [
            'job' => 'JS-BILL',
            'charges' => [['kind' => 'labor', 'amount' => 30], ['kind' => 'diagnostic', 'amount' => 10]],
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $sale = $job->fresh()->sale;
        $this->assertNotNull($sale);
        $this->assertSame(140.0, (float) $sale->grand_total); // 2×50 + 30 + 10
        $this->assertSame('UNPAID', $sale->payment_status);
        $this->assertStringContainsString('140.00 still owed', $res['summary']);

        // already-billed refused before a token
        $res = ToolCatalog::execute('create_repair_invoice', [
            'job' => 'JS-BILL', 'charges' => [['kind' => 'labor', 'amount' => 5]],
        ], $actor);
        $this->assertStringContainsString('already billed', $res['summary']);
    }

    public function test_invoice_collect_then_void_flow(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('Ready');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-PAY']);
        $this->serviceProducts($company);

        $this->confirm('create_repair_invoice', [
            'job' => 'JS-PAY', 'charges' => [['kind' => 'labor', 'amount' => 100]],
        ], $actor);
        $sale = $job->fresh()->sale;

        // list shows it with English state
        $list = ToolCatalog::execute('list_repair_invoices', ['search' => $sale->invoice_no], $actor);
        $this->assertStringContainsString($sale->invoice_no, json_encode($list));
        $this->assertStringContainsString('unpaid', json_encode($list));

        // collect — overpayment on mobile money refused; exact amount confirms
        $res = ToolCatalog::execute('collect_repair_payment', [
            'job' => 'JS-PAY', 'amount' => 500, 'method' => 'mobile money',
        ], $actor);
        $this->assertStringContainsString('cash-only', $res['summary']);

        $res = $this->confirm('collect_repair_payment', [
            'job' => 'JS-PAY', 'amount' => 100, 'method' => 'mobile money',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertStringContainsString('fully paid', $res['summary']);

        // paid invoice can't be voided — payments must reverse first
        $res = ToolCatalog::execute('void_repair_invoice', [
            'invoice' => $sale->invoice_no, 'reason' => 'billed in error',
        ], $actor);
        $this->assertStringContainsString('reversed first', $res['summary']);
        $this->assertFalse($sale->fresh()->trashed());
    }

    public function test_void_repair_invoice_unbills_and_unlinks(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('Ready');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-VOID']);
        $this->serviceProducts($company);
        $this->confirm('create_repair_invoice', [
            'job' => 'JS-VOID', 'charges' => [['kind' => 'labor', 'amount' => 60]],
        ], $actor);
        $sale = $job->fresh()->sale;

        // a different voider (creator can't void own without repair.manage)
        $voider = $this->scopedUser($company, ['repair.void_invoices']);
        $res = $this->confirm('void_repair_invoice', [
            'invoice' => $sale->invoice_no, 'reason' => 'raised on the wrong job',
        ], $voider);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertTrue($sale->fresh()->trashed());
        $this->assertNull($job->fresh()->sale_id); // re-billable
    }

    public function test_invoice_notification_guards(): void
    {
        [$actor, $company] = $this->context();
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $open = $this->repStatus('Ready');
        $job = $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'job_sheet_no' => 'JS-NTF']);
        $this->serviceProducts($company);

        // unbilled job → told to bill first
        $res = ToolCatalog::execute('send_repair_invoice_notification', [
            'job' => 'JS-NTF', 'channels' => ['email'],
        ], $actor);
        $this->assertStringContainsString('no invoice yet', $res['summary']);

        $this->confirm('create_repair_invoice', [
            'job' => 'JS-NTF', 'charges' => [['kind' => 'labor', 'amount' => 25]],
        ], $actor);

        // bogus channel refused before token
        $res = ToolCatalog::execute('send_repair_invoice_notification', [
            'job' => 'JS-NTF', 'channels' => ['carrier-pigeon'],
        ], $actor);
        $this->assertStringContainsString('Which channel', $res['summary']);

        // good channels preview in English
        $res = ToolCatalog::execute('send_repair_invoice_notification', [
            'job' => 'JS-NTF', 'channels' => ['email', 'sms'],
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $res['data'], json_encode($res));
        $this->assertStringContainsString('real message goes out', $res['summary']);
    }

    public function test_money_permission_matrix(): void
    {
        [, $company] = $this->context();
        $viewer = $this->scopedUser($company, ['repair.invoices.view']);
        $manager = $this->scopedUser($company, ['repair.invoices.manage']);
        $refunder = $this->scopedUser($company, ['repair.refund_deposits']);
        $voider = $this->scopedUser($company, ['repair.void_invoices']);
        $jobScope = $this->scopedUser($company, ['repair.job_sheets.manage']);

        // reads — invoices.view only; job manage does NOT read the money side
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_repair_deposits', ['job' => 'x'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('list_repair_invoices', [], $jobScope));

        // writes are segregated
        foreach (['take_repair_deposit', 'create_repair_invoice', 'collect_repair_payment', 'send_repair_invoice_notification'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, ['job' => 'x', 'amount' => 1, 'method' => 'cash', 'channels' => ['email']], $viewer), "{$tool} viewer");
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, ['job' => 'x', 'amount' => 1, 'method' => 'cash', 'channels' => ['email']], $refunder), "{$tool} refunder");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('refund_repair_deposit', ['job' => 'x', 'method' => 'cash', 'reason' => 'abcde'], $manager));
        $this->assertArrayHasKey('error', ToolCatalog::execute('void_repair_invoice', ['invoice' => 'x', 'reason' => 'abcde'], $manager));
    }

    // ------------------------------------------------------------------
    // Admin — brands/models, statuses, checklists, settings, IMEI flags
    // ------------------------------------------------------------------

    public function test_brand_model_crud_lifecycle(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['repair.brands.manage']);

        // create — preview writes nothing
        $preview = ToolCatalog::execute('create_repair_brand', ['name' => 'Infinix', 'category' => 'Phone'], $mgr);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertSame(0, \Modules\Repair\Models\RepBrand::count());

        $res = $this->confirm('create_repair_brand', ['name' => 'Infinix', 'category' => 'Phone'], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $brand = \Modules\Repair\Models\RepBrand::firstOrFail();
        $this->assertSame('Infinix', $brand->name);

        // duplicate refused before token
        $res = ToolCatalog::execute('create_repair_brand', ['name' => 'infinix'], $mgr);
        $this->assertStringContainsString('already exists', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // model under it
        $res = $this->confirm('create_repair_model', ['brand' => 'Infinix', 'name' => 'Hot 40'], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('Hot 40', \Modules\Repair\Models\RepDeviceModel::firstOrFail()->name);

        // list — job-sheet manager sees the catalog too
        $jobMgr = $this->scopedUser($company, ['repair.job_sheets.manage']);
        $list = ToolCatalog::execute('list_repair_brands', [], $jobMgr);
        $this->assertStringContainsString('Infinix', json_encode($list));
        $models = ToolCatalog::execute('list_repair_models', ['brand' => 'Infinix'], $jobMgr);
        $this->assertStringContainsString('Hot 40', json_encode($models));

        // rename
        $res = $this->confirm('update_repair_brand', ['brand' => 'Infinix', 'name' => 'Infinix Mobility'], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('Infinix Mobility', $brand->fresh()->name);

        // in-use brand refuses deactivate + delete
        $open = $this->repStatus('Open');
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'brand_id' => $brand->id]);
        $res = ToolCatalog::execute('delete_repair_brand', ['brand' => 'Infinix Mobility'], $mgr);
        $this->assertStringContainsString('used by job sheets', $res['summary']);
        $res = ToolCatalog::execute('update_repair_brand', ['brand' => 'Infinix Mobility', 'active' => false], $mgr);
        $this->assertStringContainsString('used by job sheets', $res['summary']);
        $this->assertTrue((bool) $brand->fresh()->is_active);
    }

    public function test_status_admin_lifecycle(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['repair.settings.manage']);

        // create with behaviour — release implies close
        $res = $this->confirm('create_repair_status', [
            'name' => 'Ready to Collect', 'hands_device_back' => true, 'notifies_customer' => true,
        ], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $st = RepStatus::where('name', 'Ready to Collect')->firstOrFail();
        $this->assertTrue((bool) $st->is_terminal);      // release always closes
        $this->assertTrue((bool) $st->releases_device);

        // in-use status: behaviour locked
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $this->job(['customer_id' => $cust->id, 'status_id' => $st->id]);
        $res = ToolCatalog::execute('update_repair_status', [
            'status' => 'Ready to Collect', 'hands_device_back' => false, 'closes_job' => false,
        ], $mgr);
        $this->assertStringContainsString('locked', $res['summary']);
        $this->assertTrue((bool) $st->fresh()->is_terminal);

        // rename still allowed in use
        $res = $this->confirm('update_repair_status', ['status' => 'Ready to Collect', 'name' => 'Collect It'], $mgr);
        $this->assertSame('Collect It', $st->fresh()->name);

        // default never deletes
        $def = $this->repStatus('New Jobs', ['is_default' => true]);
        $res = ToolCatalog::execute('delete_repair_status', ['status' => 'New Jobs'], $mgr);
        $this->assertStringContainsString('default', $res['summary']);
        $this->assertNotNull(RepStatus::find($def->id));

        // in-use refuses
        $res = ToolCatalog::execute('delete_repair_status', ['status' => 'Collect It'], $mgr);
        $this->assertStringContainsString('used by job sheets', $res['summary']);

        // unused deletes
        $free = $this->repStatus('Temporary Step');
        $res = $this->confirm('delete_repair_status', ['status' => 'Temporary Step'], $mgr);
        $this->assertNull(RepStatus::find($free->id));
    }

    public function test_checklist_crud(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['repair.settings.manage']);
        \Modules\Repair\Models\RepBrand::create(['company_id' => $company->id, 'name' => 'Tecno', 'is_active' => true]);

        $res = $this->confirm('create_repair_checklist', [
            'name' => 'Phone Intake', 'brand' => 'Tecno',
            'items' => ['Screen intact', 'Charges on', 'SIM removed'],
        ], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $cl = \Modules\Repair\Models\RepChecklist::firstOrFail();
        $this->assertCount(3, $cl->items);

        // list shows labels in English
        $viewer = $this->scopedUser($company, ['repair.job_sheets.view']);
        $list = ToolCatalog::execute('list_repair_checklists', [], $viewer);
        $this->assertStringContainsString('Screen intact', json_encode($list));
        $this->assertStringContainsString('Tecno', json_encode($list));

        // in-use → deactivate instead
        $open = $this->repStatus('Open');
        $cust = Customer::create(['name' => 'Owner', 'is_active' => true]);
        $this->job(['customer_id' => $cust->id, 'status_id' => $open->id, 'checklist_id' => $cl->id]);
        $res = ToolCatalog::execute('delete_repair_checklist', ['checklist' => 'Phone Intake'], $mgr);
        $this->assertStringContainsString('deactivated instead', $res['summary']);
        $this->assertNotNull(\Modules\Repair\Models\RepChecklist::find($cl->id));
    }

    public function test_settings_read_and_update(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['repair.settings.manage']);
        $post = $this->repStatus('Invoiced');

        $card = ToolCatalog::execute('repair_settings', [], $mgr);
        $this->assertStringContainsString('job-sheet prefix', json_encode($card));

        $res = $this->confirm('update_repair_settings', [
            'deposit_percent' => 30, 'warranty_days' => 90,
            'post_invoice_status' => 'Invoiced', 'email_enabled' => true,
        ], $mgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $s = \Modules\Repair\Models\RepSetting::forCompany($company->id);
        $this->assertSame(30.0, (float) $s->deposit_suggest_percent);
        $this->assertSame(90, (int) $s->default_warranty_days);
        $this->assertSame($post->id, (int) $s->post_invoice_status_id);

        // bad enum refused before token
        $res = ToolCatalog::execute('update_repair_settings', ['barcode' => 'datamatrix'], $mgr);
        $this->assertStringContainsString('qr, code128, or none', $res['summary']);
    }

    public function test_imei_flag_lifecycle_and_masking(): void
    {
        [$actor, $company] = $this->context();
        $settingsMgr = $this->scopedUser($company, ['repair.settings.manage']);
        $manager = $this->scopedUser($company, ['repair.manage', 'repair.settings.manage']);

        // flag — preview masks the serial
        $preview = ToolCatalog::execute('flag_repair_serial', [
            'serial' => '356938035643809', 'reason' => 'reported stolen',
        ], $settingsMgr);
        $this->assertArrayHasKey('confirm_token', $preview['data'], json_encode($preview));
        $this->assertStringContainsString('****3809', $preview['summary']);
        $this->assertStringNotContainsString('356938035643809', $preview['summary']);

        $res = $this->confirm('flag_repair_serial', [
            'serial' => '356938035643809', 'reason' => 'reported stolen',
        ], $settingsMgr);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(1, \Modules\Repair\Models\RepImeiFlag::count());

        // already flagged refused before token
        $res = ToolCatalog::execute('flag_repair_serial', [
            'serial' => '356938035643809', 'reason' => 'try again',
        ], $settingsMgr);
        $this->assertStringContainsString('already', $res['summary']);

        // list: masked for settings.manage, full for repair.manage
        // (the controller itself checks Auth::user() for the unmask grant)
        $this->actingAs($settingsMgr);
        $masked = ToolCatalog::execute('list_imei_flags', [], $settingsMgr);
        $this->assertStringContainsString('****3809', json_encode($masked));
        $this->assertStringNotContainsString('356938035643809', json_encode($masked));
        $this->actingAs($manager);
        $full = ToolCatalog::execute('list_imei_flags', [], $manager);
        $this->assertStringContainsString('356938035643809', json_encode($full));

        // unflag
        $res = $this->confirm('unflag_repair_serial', ['serial' => '356938035643809'], $settingsMgr);
        $this->assertSame(0, \Modules\Repair\Models\RepImeiFlag::count());
    }

    public function test_repair_anonymize_task_strips_company_jobs_only(): void
    {
        [$actor, $company] = $this->context();
        \Modules\Repair\Models\RepSetting::forCompany($company->id)
            ->update(['data_retention_days' => 30]);

        $closed = $this->repStatus('Closed', ['is_terminal' => true]);
        $stale = $this->job(['status_id' => $closed->id, 'device_password' => 'pin1234']);
        $fresh = $this->job(['status_id' => $closed->id, 'device_password' => 'pin1234']);
        \Modules\Repair\Models\RepJobSheet::whereKey($stale->id)
            ->update(['updated_at' => now()->subDays(60)]);
        $this->assertNotNull($stale->fresh()->device_password);

        // Another company's stale job must NOT be touched — the assistant
        // run is pinned to the session company.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);
        // The tenant guardrail stamps session company on create — drive the
        // fixtures under the other company's context, then restore.
        Session::put('current_company_id', $other->id);
        \Modules\Repair\Models\RepSetting::forCompany($other->id)
            ->update(['data_retention_days' => 30]);
        $otherStatus = RepStatus::withoutGlobalScopes()->create([
            'company_id' => $other->id, 'name' => 'Closed', 'sort_order' => 10,
            'is_terminal' => true, 'is_default' => false,
            'releases_device' => false, 'notify_customer' => false,
        ]);
        $otherJob = \Modules\Repair\Models\RepJobSheet::withoutGlobalScopes()->create([
            'company_id' => $other->id, 'job_sheet_no' => 'OTH-0001',
            'customer_id' => Customer::withoutGlobalScopes()->first()->id,
            'status_id' => $otherStatus->id,
            'issue_description' => 'x', 'serial_imei' => '999888777666555',
            'device_password' => 'pin9999',
        ]);
        \Modules\Repair\Models\RepJobSheet::withoutGlobalScopes()->whereKey($otherJob->id)
            ->update(['updated_at' => now()->subDays(60)]);
        Session::put('current_company_id', $company->id);

        $preview = ToolCatalog::execute('run_system_task', ['task' => 'repair.anonymize-jobs'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertStringContainsString('IRREVERSIBLE', $preview['summary']);
        $this->assertNotNull($stale->fresh()->serial_imei); // preview strips nothing

        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'repair.anonymize-jobs', 'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertSame(0, $res['data']['exit_code'], json_encode($res));

        $staleAfter = $stale->fresh();
        $this->assertNull($staleAfter->serial_imei);
        $this->assertNull($staleAfter->device_password);
        $this->assertNotNull($staleAfter->serial_imei_hash); // flag checks keep working
        $this->assertNotNull($staleAfter->anonymized_at);
        $this->assertNotNull($fresh->fresh()->serial_imei); // inside retention window

        $otherAfter = \Modules\Repair\Models\RepJobSheet::withoutGlobalScopes()->find($otherJob->id);
        $this->assertSame('999888777666555', $otherAfter->serial_imei);
        $this->assertNull($otherAfter->anonymized_at);

        // Holds the tool's any-of grant but not the task's repair.manage —
        // refused in English at the per-task gate.
        $scoped = $this->scopedUser($company, ['companies.edit']);
        $denied = ToolCatalog::execute('run_system_task', ['task' => 'repair.anonymize-jobs'], $scoped);
        $this->assertStringContainsString('repair.manage', $denied['summary']);
        $this->assertArrayNotHasKey('confirm_token', $denied['data'] ?? []);
    }

    public function test_admin_permission_matrix(): void
    {
        [, $company] = $this->context();
        $brandMgr = $this->scopedUser($company, ['repair.brands.manage']);
        $setMgr = $this->scopedUser($company, ['repair.settings.manage']);
        $jobMgr = $this->scopedUser($company, ['repair.job_sheets.manage']);

        // brands.manage cannot touch settings-side tools and vice versa
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_repair_status', ['name' => 'X'], $brandMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_repair_brand', ['name' => 'X'], $setMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_repair_model', ['brand' => 'X', 'name' => 'Y'], $setMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_repair_checklist', ['name' => 'C', 'items' => ['a']], $brandMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_repair_settings', ['deposit_percent' => 5], $brandMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('flag_repair_serial', ['serial' => '12345', 'reason' => 'abcde'], $jobMgr));

        // reads: job grants read the catalogs, not the settings card or blocklist
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_repair_brands', [], $jobMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('repair_settings', [], $jobMgr));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_imei_flags', [], $jobMgr));
        $this->assertArrayHasKey('error', ToolCatalog::execute('list_imei_flags', [], $brandMgr));
    }
}
