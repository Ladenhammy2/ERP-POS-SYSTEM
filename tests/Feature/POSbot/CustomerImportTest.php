<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class CustomerImportTest extends TestCase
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

        $tmp = tempnam(sys_get_temp_dir(), 'cust_import_') . '.csv';
        file_put_contents($tmp, $csv);

        return new UploadedFile($tmp, 'customers.csv', 'text/csv', null, true);
    }

    public function test_template_endpoint_returns_csv_download(): void
    {
        [$user] = $this->setupCompanyScope();

        $response = $this->actingAs($user)->get('/api/customers/import-template');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv;charset=utf-8');
        $response->assertHeader('content-disposition', 'attachment; filename=customer-import-template.csv');
    }

    public function test_valid_csv_import_creates_customers(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'type', 'email', 'phone', 'opening_balance', 'credit_limit', 'is_active'];
        $rows = [
            ['Jane Doe', 'CU-1001', 'individual', 'jane@example.com', '+1 555-0101', '10.00', '1000', 'yes'],
            ['Acme Ltd', 'CU-1002', 'business', 'accounts@acme.test', '+1 555-0102', '0', '5000', 'yes'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 2);
        $response->assertJsonPath('summary.failed', 0);

        $this->assertDatabaseHas('customers', [
            'company_id' => $company->id,
            'code' => 'CU-1001',
            'name' => 'Jane Doe',
        ]);
        $this->assertDatabaseHas('customers', [
            'company_id' => $company->id,
            'code' => 'CU-1002',
            'name' => 'Acme Ltd',
        ]);
    }

    public function test_blank_code_auto_generates(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'email'];
        $rows = [
            ['Auto Code Customer', 'auto@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('customers', [
            'company_id' => $company->id,
            'name' => 'Auto Code Customer',
            'code' => 'CU-0001',
        ]);
    }

    public function test_duplicate_code_in_current_company_fails(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Customer::create([
            'company_id' => $company->id,
            'name' => 'Existing Customer',
            'code' => 'CU-2001',
        ]);

        $headers = ['name', 'code'];
        $rows = [
            ['New Customer', 'CU-2001'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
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
        Customer::withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->id,
            'name' => 'Other Customer',
            'code' => 'CU-SHARED',
        ]);

        $headers = ['name', 'code'];
        $rows = [
            ['My Customer', 'CU-SHARED'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('customers', [
            'company_id' => $company->id,
            'code' => 'CU-SHARED',
            'name' => 'My Customer',
        ]);
    }

    public function test_invalid_email_fails_row(): void
    {
        [$user] = $this->setupCompanyScope();

        $headers = ['name', 'email'];
        $rows = [
            ['Bad Email Customer', 'not-an-email'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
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

        Customer::create([
            'company_id' => $company->id,
            'name' => 'Existing Customer',
            'code' => 'CU-0010',
        ]);

        $headers = ['name', 'email'];
        $rows = [
            ['Customer A', 'a@example.com'],
            ['Customer B', 'b@example.com'],
            ['Customer C', 'c@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 3);
        $response->assertJsonPath('summary.failed', 0);

        $this->assertDatabaseHas('customers', ['company_id' => $company->id, 'code' => 'CU-0011', 'name' => 'Customer A']);
        $this->assertDatabaseHas('customers', ['company_id' => $company->id, 'code' => 'CU-0012', 'name' => 'Customer B']);
        $this->assertDatabaseHas('customers', ['company_id' => $company->id, 'code' => 'CU-0013', 'name' => 'Customer C']);
    }

    public function test_auto_code_ignores_non_numeric_codes(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Customer::create([
            'company_id' => $company->id,
            'name' => 'Numeric Customer',
            'code' => 'CU-0050',
        ]);
        Customer::create([
            'company_id' => $company->id,
            'name' => 'Custom Code Customer',
            'code' => 'CU-CUSTOM',
        ]);

        $headers = ['name', 'email'];
        $rows = [
            ['New Customer', 'new@example.com'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('customers', [
            'company_id' => $company->id,
            'name' => 'New Customer',
            'code' => 'CU-0051',
        ]);
    }

    public function test_default_mode_is_all_or_nothing(): void
    {
        // Without skip_errors the batch is atomic — a failing row must
        // roll back every earlier create (same convention as products).
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'type'];
        $rows = [
            ['Good Customer', 'CU-9001', 'individual'],
            ['Bad Customer', 'CU-9002', 'bogus-type'],
        ];

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $this->makeCsv($headers, $rows),
            'skip_errors' => '0',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.rolled_back', true);
        $response->assertJsonPath('summary.created', 0);
        $this->assertDatabaseMissing('customers', [
            'company_id' => $company->id,
            'code' => 'CU-9001',
        ]);
    }

    public function test_oversized_and_overlong_values_fail_rows(): void
    {
        // Parity with the UI validators: numeric bound + field length caps.
        [$user] = $this->setupCompanyScope();

        $headers = ['name', 'code', 'opening_balance', 'credit_limit', 'notes'];
        $rows = [
            ['Big Balance', 'CU-9101', '9999999999999', '', ''],
            ['Long Notes', 'CU-9102', '', '', str_repeat('n', 2001)],
        ];

        $response = $this->actingAs($user)->post('/api/customers/import', [
            'file' => $this->makeCsv($headers, $rows),
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 0);
        $response->assertJsonPath('summary.failed', 2);
    }
}

