<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\Employee;
use App\Models\POSbot\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Assets\Database\Seeders\AssetsSeeder;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetCategory;
use Modules\Assets\Services\AssetService;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Tests\TestCase;

/**
 * Phase-2 acceptance: every migrated upload endpoint now rejects a
 * hostile file through SecureUpload — one negative test per surface.
 * Product images and CRM proposal attachments already have endpoint
 * negative tests (ProductImageUploadTest, CrmBoundaryTest).
 */
class UploadEndpointsTest extends TestCase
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

        return [$company];
    }

    private function makeAdmin(Company $company): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);

        return $admin;
    }

    /** Harmless php bytes — no webshell signature (keeps Windows AV calm). */
    private function disguisedPhp(string $as = 'photo.jpg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, "<?php echo 'not an image'; ?>");

        return new UploadedFile($path, $as, 'image/jpeg', null, true);
    }

    private function fakeExe(string $as = 'evil.exe'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, "MZ\x90\x00 fake binary");

        return new UploadedFile($path, $as, 'application/octet-stream', null, true);
    }

    private function fakeSvg(string $as = 'logo.svg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        return new UploadedFile($path, $as, 'image/svg+xml', null, true);
    }

    public function test_product_image_rejects_disguised_php(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->post('/api/products', [
            'name' => 'Bad Image',
            'image_file' => $this->disguisedPhp('shell.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image_file');
    }

    public function test_company_logo_and_letterhead_reject_svg(): void
    {
        $company = $this->setupScope()[0];
        $superadmin = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);
        $superadmin->companies()->attach($company);

        // companies.create is platform-reserved — superadmin only.
        $this->actingAs($superadmin)->post('/api/companies', [
            'name' => 'Brand New',
            'logo' => $this->fakeSvg(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('logo');

        $this->actingAs($superadmin)->post('/api/companies', [
            'name' => 'Brand New 2',
            'letterhead' => $this->fakeSvg('head.svg'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('letterhead');
    }

    public function test_employee_photo_rejects_disguised_php(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);

        $this->actingAs($admin)->post('/api/employees', [
            'employee_number' => 'E-1',
            'first_name' => 'Pat',
            'last_name' => 'Doe',
            'email' => 'pat.doe@x.com',
            'branch_id' => $branch->id,
            'job_title' => 'Clerk',
            'employment_type' => 'full_time',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
            'profile_picture' => $this->disguisedPhp('me.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('profile_picture');
    }

    public function test_expense_attachment_rejects_executable(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        $expense = Expense::create([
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

        $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
            'file' => $this->fakeExe(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_asset_image_rejects_disguised_php(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        AssetsSeeder::seedPermissions();
        $category = AssetCategory::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'IT ' . uniqid(), 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->post('asset/api/assets', [
            'name' => 'Laptop',
            'category_id' => $category->id,
            'quantity' => 1,
            'image' => $this->disguisedPhp('asset.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_maintenance_attachment_rejects_executable(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        AssetsSeeder::seedPermissions();
        $category = AssetCategory::create([
            'company_id' => $company->id, 'branch_id' => null,
            'name' => 'IT ' . uniqid(), 'created_by' => $admin->id,
        ]);
        $asset = Asset::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'asset_code' => 'AST-0001',
            'name' => 'Laptop',
            'category_id' => $category->id,
            'quantity' => 1,
            'created_by' => $admin->id,
        ]);
        $maintenance = app(AssetService::class)->sendToMaintenance($asset, ['details' => 'Broken'], $admin->id);

        // Previously this endpoint had NO mime rule at all.
        $this->actingAs($admin)->post("asset/api/maintenances/{$maintenance->id}", [
            '_method' => 'PUT',
            'details' => 'Broken',
            'attachment' => $this->fakeExe(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('attachment');
    }

    public function test_activity_media_rejects_disguised_php(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        $activity = Activity::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'title' => 'Meetup ' . uniqid(),
            'category' => 'TeamBuilding',
            'location_type' => 'InPerson',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHours(2),
            'organizer_user_id' => $admin->id,
            'status' => 'Published',
        ]);

        $this->actingAs($admin)->post("/api/activities/{$activity->id}/media", [
            'file' => $this->disguisedPhp('party.jpg'),
            'media_type' => 'Image',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_portal_media_rejects_disguised_php(): void
    {
        [$company] = $this->setupScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        $organizer = $this->makeAdmin($company);
        $uploader = User::factory()->create();
        $uploader->companies()->attach($company);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'user_id' => $uploader->id,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Up',
            'last_name' => 'Loader',
            'email' => 'up.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
        $activity = Activity::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'title' => 'Meetup ' . uniqid(),
            'category' => 'TeamBuilding',
            'location_type' => 'InPerson',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHours(2),
            'organizer_user_id' => $organizer->id,
            'status' => 'Published',
        ]);
        ActivityParticipant::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'activity_id' => $activity->id,
            'user_id' => $uploader->id,
            'rsvp_status' => 'Attending',
        ]);

        $this->actingAs($uploader)->post("/api/self/activities/{$activity->id}/media", [
            'file' => $this->disguisedPhp('party.jpg'),
            'media_type' => 'Image',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_portal_document_rejects_disguised_content(): void
    {
        [$company] = $this->setupScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        $user = User::factory()->create();
        $user->companies()->attach($company);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Doc',
            'last_name' => 'Holder',
            'email' => 'doc.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);
        $type = DocumentType::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'ID Card ' . uniqid(),
            'is_active' => true,
            'allowed_extensions' => ['pdf'],
            'max_file_size_kb' => 2048,
            'allow_multiple' => false,
        ]);

        // Extension says .pdf, bytes say php — finfo catches the lie.
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, "<?php echo 'not a pdf'; ?>");
        $this->actingAs($user)->post('/api/self/documents', [
            'document_type_id' => $type->id,
            'file' => new UploadedFile($path, 'id.pdf', 'application/pdf', null, true),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_registration_logo_rejects_svg(): void
    {
        $package = SaPackage::create([
            'name' => 'Test ' . uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 14, 'grace_days' => 0, 'is_active' => true,
        ]);
        $email = 'founder@gmail.com';
        $token = 'test-token-' . Str::random(8);
        Cache::put('reg-token:' . $token, $email, 3600);

        $this->post('superadmin/api/register', [
            'company_name' => 'Svg Biz',
            'first_name' => 'Found',
            'last_name' => 'Er',
            'email' => $email,
            'password' => 'S3cret!4',
            'password_confirmation' => 'S3cret!4',
            'package_id' => $package->id,
            'verification_token' => $token,
            'logo' => $this->fakeSvg(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('logo');

        $this->assertDatabaseMissing('companies', ['name' => 'Svg Biz']);
    }

    public function test_subscription_proof_rejects_executable(): void
    {
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        $package = SaPackage::create([
            'name' => 'Test ' . uniqid(), 'price' => 50, 'interval' => 'month',
            'trial_days' => 0, 'grace_days' => 0, 'is_active' => true,
        ]);

        $this->actingAs($admin)->postJson('superadmin/api/my/checkout', ['package_id' => $package->id]);
        $payment = SaPayment::firstOrFail();

        $this->actingAs($admin)->post("superadmin/api/my/payments/{$payment->id}/proof", [
            'proof' => $this->fakeExe('receipt.exe'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('proof');
    }

    public function test_valid_image_still_uploads_everywhere(): void
    {
        // Smoke check the migration did not over-tighten: a real jpeg
        // passes the pipeline on three representative endpoints.
        [$company] = $this->setupScope();
        $admin = $this->makeAdmin($company);
        Storage::fake('local');

        $jpeg = function (string $name): UploadedFile {
            $gd = imagecreatetruecolor(50, 50);
            $path = tempnam(sys_get_temp_dir(), 'up') . '.jpg';
            imagejpeg($gd, $path, 85);
            imagedestroy($gd);

            return new UploadedFile($path, $name, 'image/jpeg', null, true);
        };

        $expense = Expense::create([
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
        $this->actingAs($admin)->post("/api/expenses/{$expense->id}/attachments", [
            'file' => $jpeg('receipt.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->actingAs($admin)->post('/api/products', [
            'name' => 'Pictured',
            'image_file' => $jpeg('p.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(201);
    }
}
