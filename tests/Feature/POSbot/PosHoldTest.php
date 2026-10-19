<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\Permission;
use App\Models\POSbot\PosHold;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * X6 — held-sale integrity and cashier isolation.
 *
 * grand_total/item_count are display fields recomputed server-side from the
 * cart payload, and a hold can only be deleted by the cashier who parked it
 * (or a sales.manage holder) — with an audit row either way.
 */
class PosHoldTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$admin, $company];
    }

    private function makeUser(Company $company, string $roleCode, array $permissionCodes): User
    {
        $role = Role::create(['name' => ucfirst($roleCode) . ' ' . uniqid(), 'code' => $roleCode . '_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);

        return $user;
    }

    private function holdPayload(array $overrides = []): array
    {
        return array_merge([
            'sale_date' => now()->toDateString(),
            'cart_payload' => [
                'items' => [
                    ['product_id' => 1, 'quantity' => 2, 'unit_price' => 10, 'discount_type' => 'NONE', 'discount_value' => 0],
                    ['product_id' => 2, 'quantity' => 1, 'unit_price' => 50, 'discount_type' => 'FIXED', 'discount_value' => 5],
                ],
            ],
        ], $overrides);
    }

    public function test_hold_totals_are_recomputed_server_side(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['pos_holds.manage']);

        $response = $this->actingAs($cashier)->postJson('/api/pos-holds',
            $this->holdPayload(['grand_total' => 1, 'item_count' => 999]));

        $response->assertStatus(201);
        $hold = PosHold::first();
        // 2×10 + (50−5) = 65, item_count = 2 — client sent 1 and 999.
        $this->assertEquals(65.0, (float) $hold->grand_total);
        $this->assertSame(2, $hold->item_count);
    }

    public function test_hold_creation_writes_an_audit_row(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['pos_holds.manage']);

        $this->actingAs($cashier)->postJson('/api/pos-holds', $this->holdPayload())
            ->assertStatus(201);

        $audit = AuditLog::where('action', 'hold_created')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('pos_holds', $audit->module);
        $this->assertSame($cashier->id, $audit->user_id);
    }

    public function test_another_cashier_cannot_delete_a_hold(): void
    {
        [, $company] = $this->setupCompanyScope();
        $owner = $this->makeUser($company, 'cashier_a', ['pos_holds.manage']);
        $other = $this->makeUser($company, 'cashier_b', ['pos_holds.manage']);

        $holdId = $this->actingAs($owner)->postJson('/api/pos-holds', $this->holdPayload())
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($other)->deleteJson("/api/pos-holds/{$holdId}")
            ->assertStatus(403);

        $this->assertDatabaseHas('pos_holds', ['id' => $holdId]);
    }

    public function test_owner_can_delete_own_hold_with_audit(): void
    {
        [, $company] = $this->setupCompanyScope();
        $owner = $this->makeUser($company, 'cashier_a', ['pos_holds.manage']);

        $holdId = $this->actingAs($owner)->postJson('/api/pos-holds', $this->holdPayload())
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($owner)->deleteJson("/api/pos-holds/{$holdId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('pos_holds', ['id' => $holdId]);

        $audit = AuditLog::where('action', 'hold_deleted')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($owner->id, $audit->user_id);
        $this->assertNotNull($audit->old_values['hold_reference'] ?? null);
    }

    public function test_manager_can_delete_another_cashiers_hold(): void
    {
        [, $company] = $this->setupCompanyScope();
        $owner = $this->makeUser($company, 'cashier_a', ['pos_holds.manage']);
        $manager = $this->makeUser($company, 'manager', ['pos_holds.manage', 'sales.manage']);

        $holdId = $this->actingAs($owner)->postJson('/api/pos-holds', $this->holdPayload())
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($manager)->deleteJson("/api/pos-holds/{$holdId}")
            ->assertStatus(200);
    }

    public function test_another_cashier_can_still_view_a_hold_for_resume(): void
    {
        [, $company] = $this->setupCompanyScope();
        $owner = $this->makeUser($company, 'cashier_a', ['pos_holds.manage']);
        $other = $this->makeUser($company, 'cashier_b', ['pos_holds.manage']);

        $holdId = $this->actingAs($owner)->postJson('/api/pos-holds', $this->holdPayload())
            ->assertStatus(201)
            ->json('data.id');

        // Resuming a parked cart across cashiers is a legitimate handover.
        $this->actingAs($other)->getJson("/api/pos-holds/{$holdId}")
            ->assertStatus(200);
    }
}
