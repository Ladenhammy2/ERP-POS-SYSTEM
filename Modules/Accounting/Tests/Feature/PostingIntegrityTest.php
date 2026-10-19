<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\PostingFailure;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\User;
use Modules\Accounting\Services\PostingService;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Posting-failure flagging posture: failures are durable state, visible on
 * the integrity screen, self-healing on repost, and hard-blocking only when
 * ACCOUNTING_REQUIRED is enabled. Source deletion leaves a reversal trail.
 */
class PostingIntegrityTest extends TestCase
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
        AccountingSeeder::seedForCompany($company->id);

        return [$user, $company];
    }

    private function sale(Company $company, array $attrs = []): Sale
    {
        return Sale::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-09-20',
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'grand_total' => 500,
            'amount_paid' => 0,
            'balance_due' => 500,
        ], $attrs));
    }

    private function closePeriod(Company $company, int $year, int $month): AccPeriod
    {
        return AccPeriod::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'year' => $year,
            'month' => $month,
            'closed_at' => now(),
            'closed_by' => null,
        ]);
    }

    // ── flagging posture ─────────────────────────────────────────────────

    public function test_posting_failure_flags_source_and_returns_null(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $this->closePeriod($company, 2026, 9);

        $journal = app(PostingService::class)->postSale($sale);

        $this->assertNull($journal);
        $flag = PostingFailure::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('source_type', 'pos_sale')
            ->where('source_id', $sale->id)
            ->first();
        $this->assertNotNull($flag, 'Expected a durable acc_posting_failures row');
        $this->assertStringContainsString('closed', strtolower($flag->error));

        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id,
            'module' => 'Accounting',
            'action' => 'posting_failed',
            'subject_type' => 'pos_sale',
            'subject_id' => $sale->id,
        ]);
    }

    public function test_successful_repost_clears_the_flag(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $period = $this->closePeriod($company, 2026, 9);

        $this->assertNull(app(PostingService::class)->postSale($sale));
        $this->assertEquals(1, PostingFailure::withoutGlobalScopes()->count());

        // Re-open the period and repost — the flag self-clears.
        $period->update(['closed_at' => null]);
        $journal = app(PostingService::class)->postSale($sale);

        $this->assertNotNull($journal);
        $this->assertEquals(0, PostingFailure::withoutGlobalScopes()->count());
    }

    public function test_integrity_endpoint_reports_the_posting_error(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $this->closePeriod($company, 2026, 9);

        app(PostingService::class)->postSale($sale);

        $res = $this->actingAs($user)->getJson('accounting/api/accounting/integrity/unposted');

        $res->assertOk();
        $issue = collect($res->json('data.unposted'))->firstWhere('source_id', $sale->id);
        $this->assertNotNull($issue);
        $this->assertStringContainsString('closed', strtolower((string) $issue['posting_error']));
        $this->assertEquals(1, $res->json('data.posting_failure_count'));
    }

    public function test_accounting_required_throws_instead_of_flagging(): void
    {
        config(['accounting.required' => true]);
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $this->closePeriod($company, 2026, 9);

        try {
            app(PostingService::class)->postSale($sale);
            $this->fail('Expected HttpResponseException with accounting.required enabled');
        } catch (HttpResponseException $e) {
            $this->assertEquals(422, $e->getResponse()->getStatusCode());
        }
    }

    // ── reversal trail on source deletion ────────────────────────────────

    public function test_void_source_posts_reversal_and_keeps_trail(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $account = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('account_number', '1010')->first();
        $account->update(['current_balance' => 1000]);
        $sale = $this->sale($company);

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-V-1',
            'sale_id' => $sale->id,
            'payment_date' => '2026-09-20',
            'amount' => 120,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);
        $journal = app(PostingService::class)->postSalePayment($payment);
        $this->assertEquals(1120.0, (float) $account->fresh()->current_balance);

        app(PostingService::class)->voidSource('pos_sale_payment', $payment->id, $company->id);

        // The original journal survives as 'voided', linked to a posted mirror.
        $original = $journal->fresh();
        $this->assertEquals('voided', $original->status);
        $reversal = Journal::withoutGlobalScopes()
            ->where('source_type', 'journal_reversal')
            ->where('source_id', $journal->id)
            ->where('status', 'posted')
            ->first();
        $this->assertNotNull($reversal);
        $this->assertEquals($reversal->id, $original->reversed_by_journal_id);
        $this->assertEquals(1000.0, (float) $account->fresh()->current_balance);
    }

    public function test_void_source_clears_stored_failure_flag(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->sale($company);
        $this->closePeriod($company, 2026, 9);

        app(PostingService::class)->postSale($sale);
        $this->assertEquals(1, PostingFailure::withoutGlobalScopes()->count());

        // Deleting the source must not leave an orphaned flag behind.
        app(PostingService::class)->voidSource('pos_sale', $sale->id, $company->id);

        $this->assertEquals(0, PostingFailure::withoutGlobalScopes()->count());
    }

    public function test_closed_period_is_enforced_in_required_mode(): void
    {
        config(['accounting.required' => true]);
        [$user, $company] = $this->setupCompanyScope();

        $payment = SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => 'SP-R-1',
            'sale_id' => $this->sale($company)->id,
            'payment_date' => '2026-09-20',
            'amount' => 50,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);
        app(PostingService::class)->postSalePayment($payment);
        $this->closePeriod($company, now()->year, now()->month);

        // The reversal itself posts "now" — inside the closed period — so the
        // void must fail rather than silently keep the payment journal.
        $this->expectException(HttpResponseException::class);
        app(PostingService::class)->voidSource('pos_sale_payment', $payment->id, $company->id);
    }
}
