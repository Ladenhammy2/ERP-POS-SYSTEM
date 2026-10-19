<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * X3 — drawer payouts are the quietest way to drain a register.
 *
 * PAYOUTs now require a reason, are capped at the drawer's expected cash
 * (checked under a row lock on the register so concurrent payouts can't
 * both pass), and every movement writes an audit row identifying the
 * actor, amount, and register.
 */
class PosRegisterMovementTest extends TestCase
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

    private function openRegister(User $user, float $float = 100): PosRegister
    {
        $response = $this->actingAs($user)->postJson('/api/pos-registers/open', [
            'opening_float' => $float,
        ]);
        $response->assertStatus(201);

        return PosRegister::findOrFail($response->json('data.id'));
    }

    private function movement(PosRegister $register, string $type, float $amount, ?string $reason = null)
    {
        return $this->postJson("/api/pos-registers/{$register->id}/movements", array_filter([
            'type' => $type,
            'amount' => $amount,
            'reason' => $reason,
        ], fn ($v) => $v !== null));
    }

    public function test_payout_without_reason_is_rejected(): void
    {
        [$user] = $this->setupCompanyScope();
        $register = $this->openRegister($user);

        $this->actingAs($user)
            ->movement($register, 'PAYOUT', 10)
            ->assertStatus(422);

        $this->assertSame(0, PosRegisterMovement::count());
    }

    public function test_payout_exceeding_drawer_cash_is_rejected(): void
    {
        [$user] = $this->setupCompanyScope();
        $register = $this->openRegister($user, 50);

        $this->actingAs($user)
            ->movement($register, 'PAYOUT', 60, 'Petty cash')
            ->assertStatus(422);

        $this->assertSame(0, PosRegisterMovement::count());
    }

    public function test_successive_payouts_cannot_drain_below_zero(): void
    {
        [$user] = $this->setupCompanyScope();
        $register = $this->openRegister($user, 50);

        $this->actingAs($user)
            ->movement($register, 'PAYOUT', 40, 'Supplier tip')
            ->assertStatus(201);

        // Only 10 remains — a second 40 payout must fail.
        $this->actingAs($user)
            ->movement($register, 'PAYOUT', 40, 'Another one')
            ->assertStatus(422);

        $this->assertSame(1, PosRegisterMovement::count());
    }

    public function test_payout_writes_an_audit_row(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $register = $this->openRegister($user, 100);

        $this->actingAs($user)
            ->movement($register, 'PAYOUT', 25, 'Office supplies')
            ->assertStatus(201);

        $audit = AuditLog::where('action', 'register_payout')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('pos_register', $audit->module);
        $this->assertSame('PosRegisterMovement', $audit->subject_type);
        $this->assertSame($register->register_no, $audit->subject_name);
        $this->assertSame($user->id, $audit->user_id);
        $this->assertEquals(25.0, (float) $audit->new_values['amount']);
        $this->assertSame('Office supplies', $audit->new_values['reason']);
        $this->assertSame($register->id, $audit->new_values['register_id']);
    }

    public function test_payin_writes_an_audit_row(): void
    {
        [$user] = $this->setupCompanyScope();
        $register = $this->openRegister($user, 100);

        $this->actingAs($user)
            ->movement($register, 'PAYIN', 30)
            ->assertStatus(201);

        $audit = AuditLog::where('action', 'register_payin')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertEquals(30.0, (float) $audit->new_values['amount']);
    }
}
