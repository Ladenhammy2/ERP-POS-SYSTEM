<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\LedgerService;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F4 — payment journals must never outlive their source rows.
 *
 * make-draft / convert / delete all remove or deactivate the payment
 * rows that pos_sale_payment journals point at; voidSale() posts mirror
 * reversals first so the ledger trail survives the deleted source.
 * Restore reposts the same sources so a resurrected sale re-enters the
 * books.
 */
class SaleVoidCascadeTest extends TestCase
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

    private function product(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'service',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    /** Completed $30 sale with a $10 inline payment — customer named so the credit policy accepts the unpaid balance. */
    private function completedSale(User $user, Product $product): Sale
    {
        $customer = Customer::create([
            'company_id' => $product->company_id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);

        $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'sale_date' => '2026-10-01',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 3,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 10,
                'date' => '2026-10-01',
            ],
        ])->assertStatus(201);

        return Sale::query()->firstOrFail();
    }

    /** Follow-up $5 payment through the endpoint → own journal. */
    private function endpointPayment(User $user, Sale $sale): SalePayment
    {
        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-10-02',
            'amount' => 5,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        return SalePayment::query()->latest('id')->firstOrFail();
    }

    private function journal(string $sourceType, int $sourceId): ?Journal
    {
        return Journal::withoutGlobalScopes()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->latest('id')
            ->first();
    }

    private function assertVoidedWithReversal(?Journal $journal): void
    {
        $this->assertNotNull($journal, 'Expected a journal for the source');
        $this->assertSame('voided', $journal->fresh()->status);
        $this->assertDatabaseHas('acc_journals', [
            'source_type' => 'journal_reversal',
            'source_id' => $journal->id,
            'status' => 'posted',
        ]);
    }

    public function test_make_draft_voids_sale_and_payment_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);
        $sale = $this->completedSale($user, $product);
        $payment = $this->endpointPayment($user, $sale);

        $this->assertSame('posted', $this->journal('pos_sale', $sale->id)->status);
        $this->assertSame('posted', $this->journal('pos_sale_payment', $payment->id)->status);

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/make-draft")->assertStatus(200);

        // Source rows are gone; journals survive as voided + reversal trail.
        $this->assertSame(0, SalePayment::where('sale_id', $sale->id)->count());
        $this->assertVoidedWithReversal($this->journal('pos_sale', $sale->id));
        $this->assertVoidedWithReversal($this->journal('pos_sale_payment', $payment->id));
        $this->assertSame('DRAFT', $sale->fresh()->status);
    }

    public function test_convert_to_quotation_voids_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);
        $sale = $this->completedSale($user, $product);
        $payment = $this->endpointPayment($user, $sale);

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/convert-to-quotation")->assertStatus(201);

        $this->assertVoidedWithReversal($this->journal('pos_sale', $sale->id));
        $this->assertVoidedWithReversal($this->journal('pos_sale_payment', $payment->id));
        $this->assertSame('CONVERTED', $sale->fresh()->status);
    }

    public function test_delete_voids_journals_and_restore_reposts_them(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);
        $sale = $this->completedSale($user, $product);
        $payment = $this->endpointPayment($user, $sale);
        $saleJournalId = $this->journal('pos_sale', $sale->id)->id;
        $paymentJournalId = $this->journal('pos_sale_payment', $payment->id)->id;

        $this->actingAs($user)->deleteJson("/api/sales/{$sale->id}")->assertStatus(200);

        $this->assertSame('voided', $this->journal('pos_sale', $sale->id)->status);
        $this->assertSame('voided', $this->journal('pos_sale_payment', $payment->id)->status);

        $this->actingAs($user)->postJson("/api/trash/sales/{$sale->id}/restore")->assertStatus(200);

        // Fresh posted journals for both sources — the voided originals
        // stay in the ledger as the reversal trail.
        $restoredSaleJournal = $this->journal('pos_sale', $sale->id);
        $restoredPaymentJournal = $this->journal('pos_sale_payment', $payment->id);
        $this->assertSame('posted', $restoredSaleJournal->status);
        $this->assertNotSame($saleJournalId, $restoredSaleJournal->id);
        $this->assertSame('posted', $restoredPaymentJournal->status);
        $this->assertNotSame($paymentJournalId, $restoredPaymentJournal->id);
    }

    /**
     * The void model: original journal → 'voided', mirror reversal → 'posted'.
     * Every report aggregate counts BOTH legs ('posted' + 'voided'), so a
     * reverted sale contributes ZERO — not the one-sided negative that a
     * posted-only sum would produce. current_balance is maintained the same
     * way (both legs applied), so verifyBalances must agree — no drift.
     */
    public function test_make_draft_zeroes_reports_and_verify_finds_no_drift(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);
        $sale = $this->completedSale($user, $product);
        $this->endpointPayment($user, $sale);

        $pnl = $this->actingAs($user)->getJson('accounting/api/accounting/reports/profit-loss')->json();
        $this->assertGreaterThan(0, $pnl['total_income']);

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/make-draft")->assertStatus(200);
        $this->assertSame('DRAFT', $sale->fresh()->status);

        $pnl = $this->actingAs($user)->getJson('accounting/api/accounting/reports/profit-loss')->json();
        $this->assertEqualsWithDelta(0, $pnl['total_income'], 0.0001, 'Voided sale must not show negative income');
        $this->assertEqualsWithDelta(0, $pnl['total_expenses'], 0.0001);
        $this->assertEqualsWithDelta(0, $pnl['net_profit'], 0.0001);

        $tb = $this->actingAs($user)->getJson('accounting/api/accounting/reports/trial-balance')->json();
        $this->assertEqualsWithDelta($tb['totals']['debit'], $tb['totals']['credit'], 0.0001);
        foreach ($tb['data'] as $row) {
            $this->assertEqualsWithDelta(0, $row['net'], 0.0001, "Account {$row['account_number']} {$row['name']} must net to zero after the void");
        }

        // The denormalized balance column was correct all along — both legs
        // applied. verify must now see it, not flag phantom drift.
        $this->assertSame([], app(LedgerService::class)->verifyBalances($company->id));

        $cash = Account::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('account_number', '1010')->firstOrFail();
        $this->assertEqualsWithDelta(0, $cash->balance(), 0.0001);
    }

    public function test_force_delete_leaves_no_posted_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);
        $sale = $this->completedSale($user, $product);
        $payment = $this->endpointPayment($user, $sale);

        $this->actingAs($user)->deleteJson("/api/sales/{$sale->id}")->assertStatus(200);
        $this->actingAs($user)->deleteJson("/api/trash/sales/{$sale->id}")->assertStatus(200);

        $this->assertSame(0, SalePayment::where('sale_id', $sale->id)->count());
        $this->assertFalse(
            Journal::withoutGlobalScopes()
                ->where('source_type', 'pos_sale_payment')
                ->where('source_id', $payment->id)
                ->where('status', 'posted')
                ->exists(),
            'Payment journal must never stay posted after its row is destroyed'
        );
    }
}
