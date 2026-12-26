<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\DocumentVersion;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeDocument;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseAttachment;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;
use Tests\TestCase;

/**
 * Phase-5 acceptance:
 *  - every byte-serving attachment endpoint has a `signed` alternate —
 *    a forged/tampered/expired URL is 403 before a byte is read, and the
 *    valid link still flows through auth + tenancy checks
 *  - the products.image remote-URL input is gone — only image_file
 *    writes the column, remove_image clears it explicitly
 *  - APP_FORCE_HTTPS / production flips generated URLs to https
 */
class SignedAttachmentUrlTest extends TestCase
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

    // ---------- expense attachments ----------

    public function test_signed_expense_attachment_url_serves_bytes(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');
        $expense = $this->makeExpense($company, $admin);
        Storage::disk('local')->put('expenses/receipt.pdf', '%PDF-1.4 fake');
        $attachment = ExpenseAttachment::create([
            'expense_id' => $expense->id,
            'file_name' => 'receipt.pdf',
            'file_path' => 'expenses/receipt.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 15,
            'uploaded_by' => $admin->id,
        ]);

        $url = URL::temporarySignedRoute(
            'expenses.attachments.signedDownload', now()->addMinutes(10),
            ['expense' => $expense->id, 'attachment' => $attachment->id]
        );

        $res = $this->actingAs($admin)->get($url);
        $res->assertOk();
        $this->assertSame('%PDF-1.4 fake', $res->streamedContent());
    }

    public function test_tampered_or_expired_signature_never_serves(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');
        $expense = $this->makeExpense($company, $admin);
        Storage::disk('local')->put('expenses/receipt.pdf', '%PDF-1.4 fake');
        $attachment = ExpenseAttachment::create([
            'expense_id' => $expense->id,
            'file_name' => 'receipt.pdf',
            'file_path' => 'expenses/receipt.pdf',
            'file_size' => 15,
            'uploaded_by' => $admin->id,
        ]);

        // Tampered — signed for attachment X, fetched as attachment X+1.
        $tampered = URL::temporarySignedRoute(
            'expenses.attachments.signedDownload', now()->addMinutes(10),
            ['expense' => $expense->id, 'attachment' => $attachment->id]
        );
        $tampered = str_replace("/{$attachment->id}/signed-download", '/999/signed-download', $tampered);
        $this->actingAs($admin)->get($tampered)->assertForbidden();

        // Expired.
        $stale = URL::temporarySignedRoute(
            'expenses.attachments.signedDownload', now()->subMinute(),
            ['expense' => $expense->id, 'attachment' => $attachment->id]
        );
        $this->actingAs($admin)->get($stale)->assertForbidden();

        // Unsigned hit on the signed route.
        $this->actingAs($admin)->get(
            "/api/expenses/{$expense->id}/attachments/{$attachment->id}/signed-download"
        )->assertForbidden();
    }

    // ---------- activity media + document stream + proofs ----------

    public function test_signed_activity_media_and_document_stream(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        $activity = Activity::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'title' => 'Meet ' . uniqid(),
            'category' => 'TeamBuilding',
            'location_type' => 'InPerson',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHours(2),
            'organizer_user_id' => $admin->id,
            'status' => 'Published',
        ]);
        Storage::disk('local')->put('activity-media/shot.jpg', 'fake-jpg');
        $medium = ActivityMedia::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'activity_id' => $activity->id,
            'uploader_id' => $admin->id,
            'media_type' => 'Image',
            'file_url' => 'activity-media/shot.jpg',
            'is_approved' => true,
        ]);

        $url = URL::temporarySignedRoute(
            'activityMedia.signedFile', now()->addMinutes(10), ['medium' => $medium->id]
        );
        $this->actingAs($admin)->get($url)->assertOk();

        // Document stream (inline preview) — same signature contract.
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'user_id' => $admin->id,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Doc', 'last_name' => 'Holder',
            'email' => 'doc.' . uniqid() . '@x.com',
            'job_title' => 'Clerk', 'status' => 'active',
            'salary_1' => 1000, 'currency_1' => 'USD',
        ]);
        $type = DocumentType::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'name' => 'ID ' . uniqid(), 'is_active' => true,
        ]);
        $document = EmployeeDocument::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'document_type_id' => $type->id,
        ]);
        Storage::disk('local')->put('documents/id.pdf', '%PDF-1.4 fake');
        $version = DocumentVersion::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'employee_document_id' => $document->id,
            'version_number' => 1,
            'original_filename' => 'id.pdf',
            'storage_key' => 'documents/id.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 15,
            'file_hash' => hash('sha256', '%PDF-1.4 fake'),
            'uploaded_by' => $admin->id,
        ]);

        $streamUrl = URL::temporarySignedRoute(
            'documents.signedStream', now()->addMinutes(10), ['versionId' => $version->id]
        );
        $res = $this->actingAs($admin)->get($streamUrl);
        $res->assertOk();
        $this->assertSame('%PDF-1.4 fake', $res->streamedContent());
    }

    public function test_signed_payment_proof_stays_tenant_bound(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        $package = \Modules\Superadmin\Models\SaPackage::create([
            'name' => 'T ' . uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 0, 'grace_days' => 0, 'is_active' => true,
        ]);
        $subscription = SaSubscription::create([
            'company_id' => $company->id, 'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(), 'ends_at' => now()->addMonth(),
        ]);
        Storage::disk('local')->put('sa_payment_proofs/proof.png', 'fake-png');
        $payment = SaPayment::create([
            'subscription_id' => $subscription->id,
            'company_id' => $company->id,
            'amount' => 50,
            'method' => 'offline',
            'status' => 'pending',
            'proof_path' => 'sa_payment_proofs/proof.png',
        ]);

        $url = URL::temporarySignedRoute(
            'my.subscription.signedProof', now()->addMinutes(10), ['payment' => $payment->id]
        );
        $res = $this->actingAs($admin)->get($url);
        $res->assertOk();
        $this->assertSame('sandbox', $res->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));

        // A signed URL names ONE row — signing for another tenant's
        // payment still hits the in-controller company check → 404.
        $otherCompany = Company::create([
            'name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $foreign = SaPayment::create([
            'subscription_id' => $subscription->id,
            'company_id' => $otherCompany->id,
            'amount' => 50, 'method' => 'offline', 'status' => 'pending',
            'proof_path' => 'sa_payment_proofs/proof.png',
        ]);
        $foreignUrl = URL::temporarySignedRoute(
            'my.subscription.signedProof', now()->addMinutes(10), ['payment' => $foreign->id]
        );
        $this->actingAs($admin)->get($foreignUrl)->assertNotFound();
    }

    // ---------- remote-URL image field dropped ----------

    public function test_remote_image_url_is_ignored_on_product_store(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        $this->actingAs($admin)->post('/api/products', [
            'name' => 'URL Product',
            'image' => 'https://evil.example/track.gif',
        ], ['Accept' => 'application/json'])->assertCreated();

        $product = Product::firstOrFail();
        // The string input no longer reaches the column at all.
        $this->assertNull($product->getAttributes()['image']);
    }

    public function test_remove_image_flag_clears_stored_image(): void
    {
        [$company, $admin] = $this->setupScope();
        Storage::fake('local');

        Storage::disk('local')->put('product-images/existing.webp', 'fake-webp');
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Imaged', 'sku' => 'IMG-1',
            'image' => 'product-images/existing.webp',
        ]);

        $this->actingAs($admin)->putJson("/api/products/{$product->id}", [
            'name' => 'Imaged',
            'remove_image' => true,
        ])->assertOk();

        $this->assertNull($product->fresh()->getAttributes()['image']);
        Storage::disk('local')->assertMissing('product-images/existing.webp');
    }

    // ---------- https enforcement ----------

    public function test_force_https_rewrites_generated_urls(): void
    {
        // Test env defaults off — generated URLs stay http…
        $this->assertStringStartsWith('http://', url('api/media/logos/x.png'));

        // …until the flag flips, at which point boot re-wires the scheme.
        config(['app.force_https' => true]);
        (new \App\Providers\AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('https://', url('api/media/logos/x.png'));
        $this->assertStringStartsWith('https://', URL::route('documents.signedStream', ['versionId' => 1]));
    }
}
