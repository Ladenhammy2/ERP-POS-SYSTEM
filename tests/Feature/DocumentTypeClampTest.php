<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * DocumentType.allowed_extensions is admin-configurable — the save-time
 * clamp keeps it inside the verifiable extension universe so a widened
 * type can never smuggle an unverifiable format past SecureUpload.
 */
class DocumentTypeClampTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_verifiable_extensions_are_accepted(): void
    {
        [$user] = $this->setupScope();

        $response = $this->actingAs($user)->postJson('/api/document-types', [
            'name' => 'ID Card',
            'category' => 'identity',
            'allowed_extensions' => ['pdf', 'jpg', 'docx'],
        ]);

        $response->assertStatus(201);
    }

    public function test_unverifiable_extension_is_rejected_at_save(): void
    {
        [$user] = $this->setupScope();

        $response = $this->actingAs($user)->postJson('/api/document-types', [
            'name' => 'Executable',
            'category' => 'other',
            'allowed_extensions' => ['pdf', 'exe'],
        ]);

        $response->assertStatus(422);
    }

    public function test_update_path_is_clamped_too(): void
    {
        [$user, $company] = $this->setupScope();
        $type = \App\Models\HRMbot\DocumentType::create([
            'company_id' => $company->id,
            'name' => 'Contract',
            'category' => 'employment',
        ]);

        $response = $this->actingAs($user)->putJson("/api/document-types/{$type->id}", [
            'name' => 'Contract',
            'category' => 'employment',
            'allowed_extensions' => ['svg'],
        ]);

        $response->assertStatus(422);
    }
}
