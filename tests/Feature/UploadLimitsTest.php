<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Expense;
use App\Models\User;
use App\Support\SecureUpload;
use App\Support\StorageUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaSubscription;
use Tests\TestCase;

/**
 * Phase-4 acceptance — limits & abuse controls:
 *  - throttle:upload caps file-carrying requests (10/min + 100/day)
 *    while file-free writes on the same route pass through
 *  - sa_packages.storage_limit_mb caps tenant uploads at 402
 *    `package_limit_reached` / `resource=storage`
 *  - the storage_files ledger + company_storage_usage counter move with
 *    uploads and deletes
 *  - a file stored inside a rolled-back transaction is unlinked
 *  - uploads:reconcile-storage repairs counter drift and drops stale
 *    ledger rows
 */
class UploadLimitsTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        \App\Models\Currency::firstOrCreate(
            ['code' => 'USD'],
            ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]
        );
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $company->id);
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        return [$company, $admin];
    }

    private function makeExpense(Company $company, User $admin): Expense
    {
        return Expense::create([
            'company_id' => $company->id,
            'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(),
            'description' => 'Supplies',
            'amount' => 10,
            'amount_paid' => 0,
            'balance_due' => 10,
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'created_by' => $admin->id,
        ]);
    }

    private function realJpeg(string $name = 'receipt.jpg'): UploadedFile
    {
        $gd = imagecreatetruecolor(40, 40);
        $path = tempnam(sys_get_temp_dir(), 'up') . '.jpg';
        imagejpeg($gd, $path, 85);
        imagedestroy($gd);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    private function fakeExe(string $as = 'evil.exe'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, "MZ\x90\x00 fake binary");

        return new UploadedFile($path, $as, 'application/octet-stream', null, true);
    }

    private function subscribe(Company $company, array $packageAttrs = []): SaSubscription
    {
        $package = SaPackage::create(array_merge([
            'name' => 'Test ' . uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 0, 'grace_days' => 0, 'is_active' => true,
        ], $packageAttrs));

        return SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    public function test_upload_route_throttles_the_eleventh_file_request(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');
        $expense = $this->makeExpense($company, $admin);

        // Rejected uploads still burn the bucket — the limiter runs
        // before the pipeline, which is the point of a rate limit.
        for ($i = 0; $i < 10; $i++) {
            $res = $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
                'file' => $this->fakeExe("e{$i}.exe"),
            ], ['Accept' => 'application/json']);
            $this->assertNotSame(429, $res->getStatusCode(), "request {$i} unexpectedly throttled");
        }

        $res = $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
            'file' => $this->fakeExe('eleventh.exe'),
        ], ['Accept' => 'application/json']);
        $res->assertStatus(429);
        $this->assertNotNull($res->headers->get('Retry-After'));
    }

    public function test_file_free_writes_on_throttled_routes_pass_through(): void
    {
        [$company, $admin] = $this->setupScope();

        // 12 JSON updates on a throttle:upload route — the limiter only
        // counts requests carrying files, so none of these are 429s.
        for ($i = 0; $i < 12; $i++) {
            $res = $this->actingAs($admin)->putJson("/api/companies/{$company->id}", [
                'name' => 'Renamed ' . $i,
            ]);
            $this->assertNotSame(429, $res->getStatusCode(), "request {$i} unexpectedly throttled");
        }
    }

    public function test_storage_cap_rejects_upload_over_the_package_limit(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');
        $this->subscribe($company, ['storage_limit_mb' => 1]);
        StorageUsage::credit($company->id, 1048576); // cap already consumed

        $expense = $this->makeExpense($company, $admin);
        $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
            'file' => $this->realJpeg(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(402)
            ->assertJsonPath('code', 'package_limit_reached')
            ->assertJsonPath('resource', 'storage');
    }

    public function test_upload_credits_ledger_and_counter_then_delete_debits(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');
        $expense = $this->makeExpense($company, $admin);

        $res = $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
            'file' => $this->realJpeg(),
        ], ['Accept' => 'application/json'])->assertCreated();

        $key = $res->json('data.file_path');
        $size = Storage::disk('local')->size($key);

        $this->assertDatabaseHas('storage_files', [
            'company_id' => $company->id, 'disk' => 'local', 'path' => $key,
        ]);
        $this->assertSame($size, StorageUsage::usedBytes($company->id));

        $attachmentId = $res->json('data.id');
        $this->actingAs($admin)->delete("/api/expenses/{$expense->id}/attachments/{$attachmentId}",
            [], ['Accept' => 'application/json'])->assertOk();

        Storage::disk('local')->assertMissing($key);
        $this->assertDatabaseMissing('storage_files', ['path' => $key]);
        $this->assertSame(0, StorageUsage::usedBytes($company->id));
    }

    public function test_file_stored_inside_a_rolled_back_transaction_is_unlinked(): void
    {
        [$company] = $this->setupScope();
        Storage::fake('local');

        DB::beginTransaction();
        $stored = SecureUpload::image($this->realJpeg(), 'product', ['company_id' => $company->id]);
        DB::rollBack();

        // The SQL writes (ledger + counter) rolled back with the tx; the
        // FILE is the part that needed the explicit unlink.
        Storage::disk('local')->assertMissing($stored->storage_key);
        $this->assertDatabaseMissing('storage_files', ['path' => $stored->storage_key]);
        $this->assertSame(0, StorageUsage::usedBytes($company->id));
    }

    public function test_reconcile_repairs_drift_and_drops_stale_ledger_rows(): void
    {
        [$company] = $this->setupScope();
        Storage::fake('local');

        // Live ledger row + a stale one whose file vanished out-of-band.
        Storage::disk('local')->put('product-images/live.png', 'x');
        StorageUsage::creditStored($company->id, 'local', 'product-images/live.png', 100);
        StorageUsage::creditStored($company->id, 'local', 'product-images/gone.png', 500);
        Storage::disk('local')->delete('product-images/gone.png'); // out-of-band

        StorageUsage::setUsedBytes($company->id, 999999); // inject drift

        // --check reports without writing.
        $this->artisan('uploads:reconcile-storage', ['--check' => true])->assertExitCode(1);
        $this->assertSame(999999, StorageUsage::usedBytes($company->id));

        $this->artisan('uploads:reconcile-storage')->assertSuccessful();

        $this->assertSame(100, StorageUsage::usedBytes($company->id));
        $this->assertDatabaseMissing('storage_files', ['path' => 'product-images/gone.png']);
        $this->assertDatabaseHas('storage_files', ['path' => 'product-images/live.png']);
    }

    public function test_company_with_no_subscription_is_uncapped(): void
    {
        [$company] = $this->setupScope();
        $this->assertNull(StorageUsage::headroomBytes($company->id));

        $this->subscribe($company, ['storage_limit_mb' => null]);
        $this->assertNull(StorageUsage::headroomBytes($company->id));
    }
}
