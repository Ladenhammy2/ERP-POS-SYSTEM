<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class SupplierImportTest extends TestCase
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

    private function makeCsv(array $headers, array $rows): UploadedFile
    {
        $csv = implode(',', array_map(fn ($h) => '"' . $h . '"', $headers)) . "\n";
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"', $row)) . "\n";
        }

        $tmp = tempnam(sys_get_temp_dir(), 'supp_import_') . '.csv';
        file_put_contents($tmp, $csv);

        return new UploadedFile($tmp, 'suppliers.csv', 'text/csv', null, true);
    }

    public function test_template_endpoint_returns_csv_download(): void
    {
        [$user] = $this->setupCompanyScope();

        $response = $this->actingAs($user)->get('/api/suppliers/import-template');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv;charset=utf-8');
        $response->assertHeader('content-disposition', 'attachment; filename=supplier-import-template.csv');
    }

    public function test_valid_csv_import_creates_suppliers(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'type', 'contact_person', 'email', 'phone', 'opening_balance', 'lead_time_days', 'is_active'];
        $rows = [
            ['Acme Supply', 'SP-1001', 'business', 'Jane Smith', 'sales@acme.test', '+1 555-0201', '10.00', '7', 'yes'],
            ['John Vendor', 'SP-1002', 'individual', 'John Vendor', 'john@example.com', '+1 555-0202', '0', '3', 'yes'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 2);
        $response->assertJsonPath('summary.failed', 0);

        $this->assertDatabaseHas('suppliers', [
            'company_id' => $company->id,
            'code' => 'SP-1001',
            'name' => 'Acme Supply',
        ]);
        $this->assertDatabaseHas('suppliers', [
            'company_id' => $company->id,
            'code' => 'SP-1002',
            'name' => 'John Vendor',
        ]);
    }

    public function test_blank_code_auto_generates(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'email'];
        $rows = [
            ['Auto Code Supplier', 'auto@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('suppliers', [
            'company_id' => $company->id,
            'name' => 'Auto Code Supplier',
            'code' => 'SP-0001',
        ]);
    }

    public function test_duplicate_code_in_current_company_fails(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Supplier::create([
            'company_id' => $company->id,
            'name' => 'Existing Supplier',
            'code' => 'SP-2001',
        ]);

        $headers = ['name', 'code'];
        $rows = [
            ['New Supplier', 'SP-2001'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
        $response->assertJsonPath('summary.created', 0);
    }

    public function test_same_code_in_other_company_is_allowed(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        Supplier::withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->id,
            'name' => 'Other Supplier',
            'code' => 'SP-SHARED',
        ]);

        $headers = ['name', 'code'];
        $rows = [
            ['My Supplier', 'SP-SHARED'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('suppliers', [
            'company_id' => $company->id,
            'code' => 'SP-SHARED',
            'name' => 'My Supplier',
        ]);
    }

    public function test_invalid_email_fails_row(): void
    {
        [$user] = $this->setupCompanyScope();

        $headers = ['name', 'email'];
        $rows = [
            ['Bad Email Supplier', 'not-an-email'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
        $response->assertJsonPath('summary.created', 0);
    }

    public function test_multiple_blank_codes_generate_sequentially(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // Pre-existing supplier with a numeric code — auto-generated codes
        // should start after this number.
        Supplier::create([
            'company_id' => $company->id,
            'name' => 'Existing Supplier',
            'code' => 'SP-0010',
        ]);

        $headers = ['name', 'email'];
        $rows = [
            ['Supplier A', 'a@example.com'],
            ['Supplier B', 'b@example.com'],
            ['Supplier C', 'c@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 3);
        $response->assertJsonPath('summary.failed', 0);

        $this->assertDatabaseHas('suppliers', ['company_id' => $company->id, 'code' => 'SP-0011', 'name' => 'Supplier A']);
        $this->assertDatabaseHas('suppliers', ['company_id' => $company->id, 'code' => 'SP-0012', 'name' => 'Supplier B']);
        $this->assertDatabaseHas('suppliers', ['company_id' => $company->id, 'code' => 'SP-0013', 'name' => 'Supplier C']);
    }

    public function test_auto_code_ignores_non_numeric_codes(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // The last supplier by ID has a custom non-numeric code.
        // The auto-generated code should still find the max numeric suffix
        // from other records, not reset to SP-0001.
        Supplier::create([
            'company_id' => $company->id,
            'name' => 'Numeric Supplier',
            'code' => 'SP-0050',
        ]);
        Supplier::create([
            'company_id' => $company->id,
            'name' => 'Custom Code Supplier',
            'code' => 'SP-CUSTOM',
        ]);

        $headers = ['name', 'email'];
        $rows = [
            ['New Supplier', 'new@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('suppliers', [
            'company_id' => $company->id,
            'name' => 'New Supplier',
            'code' => 'SP-0051',
        ]);
    }

    public function test_default_mode_is_all_or_nothing(): void
    {
        // Without skip_errors the batch is atomic — a failing row must
        // roll back every earlier create (same convention as products).
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'type'];
        $rows = [
            ['Good Supplier', 'SP-9001', 'business'],
            ['Bad Supplier', 'SP-9002', 'bogus-type'],
        ];

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $this->makeCsv($headers, $rows),
            'skip_errors' => '0',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.rolled_back', true);
        $response->assertJsonPath('summary.created', 0);
        $this->assertDatabaseMissing('suppliers', [
            'company_id' => $company->id,
            'code' => 'SP-9001',
        ]);
    }

    public function test_oversized_and_overlong_values_fail_rows(): void
    {
        [$user] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'opening_balance', 'notes'];
        $rows = [
            ['Big Balance', 'SP-9101', '9999999999999', ''],
            ['Long Notes', 'SP-9102', '', str_repeat('n', 2001)],
        ];

        $response = $this->actingAs($user)->post('/api/suppliers/import', [
            'file' => $this->makeCsv($headers, $rows),
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 0);
        $response->assertJsonPath('summary.failed', 2);
    }
}
