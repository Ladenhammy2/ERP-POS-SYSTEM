<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseAttachment;
use App\Models\User;
use App\Support\SecureUpload;
use App\Support\StorageUsage;
use App\Support\UploadScanners\ClamAvScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase-6 acceptance:
 *  - uploads:gc backfills ledger rows for live-referenced pre-ledger
 *    files and reaps true orphans past the age floor — including
 *    ledgered-but-unreferenced files, which are released so their
 *    counter credit comes back; referenced ledgered files are untouched
 *  - the scanner hook runs inside the pipeline: a positive hit is a
 *    flat 422, a clean verdict passes through
 *  - ClamAvScanner::parseReply honors the clamd INSTREAM contract
 */
class UploadsGcTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        \App\Models\Currency::firstOrCreate(
            ['code' => 'USD'],
            ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]
        );
        $company = Company::create([
            'name' => 'Test Company', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $company->id);
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        return [$company, $admin];
    }

    public function test_gc_dry_run_changes_nothing(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        // Live-referenced but unledgered (the pre-Phase-4 era shape).
        Storage::disk('local')->put('expenses/9/receipt.pdf', 'receipt-bytes');
        $expense = Expense::create([
            'company_id' => $company->id, 'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(), 'description' => 'Supplies',
            'amount' => 10, 'amount_paid' => 0, 'balance_due' => 10,
            'status' => 'DRAFT', 'payment_status' => 'UNPAID', 'created_by' => $admin->id,
        ]);
        ExpenseAttachment::create([
            'expense_id' => $expense->id, 'file_name' => 'receipt.pdf',
            'file_path' => 'expenses/9/receipt.pdf', 'file_size' => 13,
        ]);

        // Old orphan + a ledgered file.
        Storage::disk('local')->put('product-images/lonely.webp', 'dead-bytes');
        Storage::disk('local')->put('documents/1/1/doc.pdf', 'live-doc');
        StorageUsage::creditStored($company->id, 'local', 'documents/1/1/doc.pdf', 8);

        $this->artisan('uploads:gc')->assertSuccessful();

        // Dry run: nothing written, nothing deleted.
        Storage::disk('local')->assertExists('expenses/9/receipt.pdf');
        Storage::disk('local')->assertExists('product-images/lonely.webp');
        $this->assertDatabaseMissing('storage_files', ['path' => 'expenses/9/receipt.pdf']);
    }

    public function test_gc_apply_backfills_live_and_reaps_old_orphans(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        Storage::disk('local')->put('expenses/9/receipt.pdf', 'receipt-bytes');
        $expense = Expense::create([
            'company_id' => $company->id, 'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(), 'description' => 'Supplies',
            'amount' => 10, 'amount_paid' => 0, 'balance_due' => 10,
            'status' => 'DRAFT', 'payment_status' => 'UNPAID', 'created_by' => $admin->id,
        ]);
        ExpenseAttachment::create([
            'expense_id' => $expense->id, 'file_name' => 'receipt.pdf',
            'file_path' => 'expenses/9/receipt.pdf', 'file_size' => 13,
        ]);

        // Old orphan (backdated) + young orphan (in-flight look-alike).
        Storage::disk('local')->put('product-images/lonely.webp', 'dead-bytes');
        touch(Storage::disk('local')->path('product-images/lonely.webp'), now()->subDays(10)->getTimestamp());
        Storage::disk('local')->put('product-images/fresh.webp', 'new-bytes');

        $this->artisan('uploads:gc', ['--apply' => true])->assertSuccessful();

        // Referenced file lives AND got its ledger row + counter credit.
        Storage::disk('local')->assertExists('expenses/9/receipt.pdf');
        $this->assertDatabaseHas('storage_files', [
            'company_id' => $company->id, 'path' => 'expenses/9/receipt.pdf',
        ]);
        $this->assertSame(13, StorageUsage::usedBytes($company->id));

        // Old orphan reaped; the just-written file survived the age floor.
        Storage::disk('local')->assertMissing('product-images/lonely.webp');
        Storage::disk('local')->assertExists('product-images/fresh.webp');
    }

    public function test_gc_releases_ledgered_orphans_but_keeps_referenced(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        // Referenced + ledgered — live, never touched even when ancient.
        Storage::disk('local')->put('expenses/9/receipt.pdf', 'receipt-bytes');
        $expense = Expense::create([
            'company_id' => $company->id, 'expense_number' => 'EXP-' . uniqid(),
            'expense_date' => now()->toDateString(), 'description' => 'Supplies',
            'amount' => 10, 'amount_paid' => 0, 'balance_due' => 10,
            'status' => 'DRAFT', 'payment_status' => 'UNPAID', 'created_by' => $admin->id,
        ]);
        ExpenseAttachment::create([
            'expense_id' => $expense->id, 'file_name' => 'receipt.pdf',
            'file_path' => 'expenses/9/receipt.pdf', 'file_size' => 13,
        ]);
        StorageUsage::creditStored($company->id, 'local', 'expenses/9/receipt.pdf', 13);
        touch(Storage::disk('local')->path('expenses/9/receipt.pdf'), now()->subDays(90)->getTimestamp());

        // Ledgered but referenced by nothing (a dropped attachment) — the
        // counter credit must come back, not pin bytes forever.
        Storage::disk('local')->put('crm/proposal-attachments/9/dead.pdf', 'dead-bytes!');
        StorageUsage::creditStored($company->id, 'local', 'crm/proposal-attachments/9/dead.pdf', 11);
        touch(Storage::disk('local')->path('crm/proposal-attachments/9/dead.pdf'), now()->subDays(90)->getTimestamp());

        $this->assertSame(24, StorageUsage::usedBytes($company->id));

        $this->artisan('uploads:gc', ['--apply' => true])->assertSuccessful();

        // Referenced survives intact.
        Storage::disk('local')->assertExists('expenses/9/receipt.pdf');
        $this->assertDatabaseHas('storage_files', ['path' => 'expenses/9/receipt.pdf']);

        // Orphaned-ledgered: file deleted, row dropped, bytes returned.
        Storage::disk('local')->assertMissing('crm/proposal-attachments/9/dead.pdf');
        $this->assertDatabaseMissing('storage_files', ['path' => 'crm/proposal-attachments/9/dead.pdf']);
        $this->assertSame(13, StorageUsage::usedBytes($company->id));
    }

    // ---------- scanner hook ----------

    public function test_configured_scanner_runs_inside_the_pipeline(): void
    {
        Storage::fake('local');
        config(['uploads.scanner' => StubHitScanner::class]);

        $gd = imagecreatetruecolor(10, 10);
        $path = tempnam(sys_get_temp_dir(), 'up') . '.jpg';
        imagejpeg($gd, $path, 85);
        imagedestroy($gd);

        try {
            SecureUpload::image(new UploadedFile($path, 'x.jpg', 'image/jpeg', null, true), 'product');
            $this->fail('scanner hit should reject');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_clamd_reply_contract(): void
    {
        $this->assertNull(ClamAvScanner::parseReply('stream: OK'));
        $this->assertNull(ClamAvScanner::parseReply("stream: OK\n"));
        $this->assertSame('Eicar-Test-Signature',
            ClamAvScanner::parseReply('stream: Eicar-Test-Signature FOUND'));

        foreach ([null, '', 'stream: ERROR', 'INSTREAM size limit exceeded. ERROR', 'garbage'] as $bad) {
            try {
                ClamAvScanner::parseReply($bad);
                $this->fail("reply '{$bad}' must throw (fail closed)");
            } catch (RuntimeException) {
            }
        }
    }

    public function test_scanner_fails_closed_when_clamd_is_unreachable(): void
    {
        // No daemon on the host → the upload must be REFUSED (503), never
        // silently trusted. Port 1 refuses connections instantly.
        $_ENV['CLAMAV_HOST'] = '127.0.0.1';
        $_ENV['CLAMAV_PORT'] = '1';
        $_ENV['CLAMAV_TIMEOUT'] = '1';

        $path = tempnam(sys_get_temp_dir(), 'av');
        file_put_contents($path, 'payload');

        try {
            (new ClamAvScanner())->scan($path);
            $this->fail('unreachable clamd was treated as a clean scan');
        } catch (HttpResponseException $e) {
            $this->assertSame(503, $e->getResponse()->getStatusCode());
        } finally {
            unset($_ENV['CLAMAV_HOST'], $_ENV['CLAMAV_PORT'], $_ENV['CLAMAV_TIMEOUT']);
            @unlink($path);
        }
    }
}

/** Positive-hit stub — throws the same 422 envelope the real scanner does. */
class StubHitScanner
{
    public function scan(string $path): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'This file was rejected by the security scan.',
            'errors' => ['file' => ['This file was rejected by the security scan.']],
        ], 422));
    }
}
