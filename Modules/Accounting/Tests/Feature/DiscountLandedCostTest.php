<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Services\PostingService;
use App\Models\Company;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Discount accounting — line + invoice discounts debit the 4300
 * contra-revenue account so the ledger shows gross revenue less
 * discounts; on the purchase side a GRN's landed cost allocates the
 * PO's invoice discount / order tax / shipping by billed line value so
 * the AP credit equals the payable slice of grand_total.
 */
class DiscountLandedCostTest extends TestCase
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
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function journal(string $sourceType, int $sourceId): ?Journal
    {
        return Journal::withoutGlobalScopes()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->latest('id')
            ->first();
    }

    private function lineAmount(Journal $journal, string $accountNumber, string $side): float
    {
        return (float) $journal->lines()
            ->whereHas('account', fn ($q) => $q->where('account_number', $accountNumber))
            ->sum($side);
    }

    private function accountBalance(string $accountNumber): float
    {
        return (float) JournalLine::withoutGlobalScopes()
            ->join('acc_accounts', 'acc_journal_lines.account_id', '=', 'acc_accounts.id')
            ->join('acc_journals', 'acc_journal_lines.journal_id', '=', 'acc_journals.id')
            ->where('acc_accounts.account_number', $accountNumber)
            ->where('acc_journals.status', 'posted')
            ->selectRaw('COALESCE(SUM(acc_journal_lines.credit - acc_journal_lines.debit), 0) as bal')
            ->value('bal');
    }

    public function test_sale_journal_posts_discounts_to_contra_revenue(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->product($company);

        // 100 gross − 10 line discount − 18 invoice discount = 72 due.
        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-' . uniqid(),
            'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'sale_date' => now()->toDateString(),
            'gross_subtotal' => 100,
            'discount_total' => 10,
            'invoice_discount_type' => 'PERCENTAGE',
            'invoice_discount_value' => 20,
            'invoice_discount_amount' => 18,
            'net_subtotal' => 90,
            'tax_total' => 0,
            'order_tax_amount' => 0,
            'shipping_charges' => 0,
            'grand_total' => 72,
            'amount_paid' => 72,
            'balance_due' => 0,
            'created_by' => $user->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'unit_price' => 10,
            'unit_cost' => 4,
            'discount_type' => 'FIXED',
            'discount_value' => 10,
            'discount_amount' => 10,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 90,
            'line_total' => 90,
        ]);
        SalePayment::create([
            'company_id' => $company->id,
            'sale_id' => $sale->id,
            'payment_no' => 'PAY-' . uniqid(),
            'payment_date' => now()->toDateString(),
            'amount' => 72,
            'payment_method' => 'CASH',
            'created_by' => $user->id,
        ]);

        $journal = app(PostingService::class)->postSale($sale->fresh());
        $this->assertNotNull($journal, 'pos_sale journal was not posted');

        // Contra-revenue line: 10 line + 18 invoice discount.
        $this->assertEquals(28.0, $this->lineAmount($journal, '4300', 'debit'));
        // Revenue credited at the pre-discount figure; net effect
        // (100 − 28 = 72 revenue + 0 tax) is unchanged from before.
        $this->assertEquals(100.0, $this->lineAmount($journal, '4100', 'credit'));
        $this->assertEquals(72.0, $this->lineAmount($journal, '1010', 'debit'));
        $this->assertEquals(40.0, $this->lineAmount($journal, '5100', 'debit'));
        $this->assertEquals(40.0, $this->lineAmount($journal, '1200', 'credit'));

        $this->assertEquals(
            round((float) $journal->lines->sum('debit'), 4),
            round((float) $journal->lines->sum('credit'), 4),
            'Journal is unbalanced'
        );
    }

    private function makePo(Company $company, User $user, Supplier $supplier, Product $product): array
    {
        // Ordered 10 × 10 = 100 gross − 10 line discount = 90 net;
        // +10% purchase tax (9) = 99 line total; −9 invoice discount
        // +4.5 order tax +5.5 shipping → grand_total 100.
        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'payment_status' => 'UNPAID',
            'gross_subtotal' => 100,
            'discount_total' => 10,
            'net_subtotal' => 90,
            'tax_total' => 9,
            'invoice_discount_type' => 'FIXED',
            'invoice_discount_value' => 9,
            'invoice_discount_amount' => 9,
            'order_tax_rate' => 5,
            'order_tax_amount' => 4.5,
            'shipping_charges' => 5.5,
            'total_amount' => 100,
            'grand_total' => 100,
            'total_paid' => 0,
            'balance_due' => 100,
            'created_by' => $user->id,
        ]);
        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => 10,
            'received_qty' => 0,
            'unit_cost' => 10,
            'discount_type' => 'FIXED',
            'discount_value' => 10,
            'discount_amount' => 10,
            'tax_rate' => 10,
            'tax_amount' => 9,
            'net_cost' => 90,
            'line_total' => 99,
        ]);

        return [$po, $item];
    }

    public function test_grn_landed_cost_carries_order_level_charges_and_reconciles_ap(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S' . uniqid(), 'code' => 'SUP-' . uniqid(), 'is_active' => true]);
        $product = $this->product($company);
        [$po, $poItem] = $this->makePo($company, $user, $supplier, $product);

        $this->actingAs($user)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => '2026-10-28',
            'items' => [[
                'po_item_id' => $poItem->id,
                'product_id' => $product->id,
                'receiving_now' => 10,
                'gross_unit_cost' => 10,
                'discount_type' => 'FIXED',
                'discount_value' => 10,
            ]],
            'payment' => ['enabled' => true, 'method' => 'CASH', 'amount' => 100, 'date' => '2026-10-28'],
        ])->assertStatus(201);

        $grn = GoodsReceivedNote::firstOrFail();
        $grnItem = $grn->items->firstOrFail();

        // Landed line = 90 billed net + 9 line tax + 4.5 order tax
        // + 5.5 shipping − 9 invoice discount = 100 = grand_total.
        $this->assertEquals(100.0, (float) $grn->total_net_amount);
        $this->assertEquals(10.0, (float) $grnItem->net_unit_cost);
        $this->assertEquals(10.0, (float) $grnItem->discount_amount);
        $this->assertEquals(9.0, (float) $grnItem->invoice_discount_share);
        $this->assertEquals(4.5, (float) $grnItem->order_tax_share);
        $this->assertEquals(5.5, (float) $grnItem->shipping_share);
        $this->assertEquals(19.0, (float) $grn->total_discount_amount);

        $grnJournal = $this->journal('goods_received', $grn->id);
        $this->assertNotNull($grnJournal);
        $this->assertEquals(100.0, $this->lineAmount($grnJournal, '1200', 'debit'));
        $this->assertEquals(100.0, $this->lineAmount($grnJournal, '2100', 'credit'));

        $payJournal = $this->journal('purchase_payment', \App\Models\POSbot\PurchasePayment::firstOrFail()->id);
        $this->assertNotNull($payJournal);
        $this->assertEquals(100.0, $this->lineAmount($payJournal, '2100', 'debit'));

        // Receipt + full payment → no phantom AP residue and the PO
        // reports PAID against the discounted payable (not the 99
        // pre-discount line sum).
        $this->assertEquals(0.0, $this->accountBalance('2100'));
        $this->assertEquals(100.0, PurchaseOrder::receivedValueFor($po->id));
        $this->assertEquals(0.0, PurchaseOrder::receivedBalanceDueFor($po->id));
        $this->assertSame('PAID', $po->fresh()->payment_status);
    }

    public function test_partial_receipt_prorates_fixed_discount_and_header_charges_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S' . uniqid(), 'code' => 'SUP-' . uniqid(), 'is_active' => true]);
        $product = $this->product($company);
        [$po, $poItem] = $this->makePo($company, $user, $supplier, $product);

        $receive = function () use ($user, $po, $poItem, $supplier, $product) {
            $this->actingAs($user)->postJson('/api/grns', [
                'purchase_order_id' => $po->id,
                'supplier_id' => $supplier->id,
                'received_date' => '2026-10-28',
                'items' => [[
                    'po_item_id' => $poItem->id,
                    'product_id' => $product->id,
                    'receiving_now' => 5,
                    'gross_unit_cost' => 10,
                    'discount_type' => 'FIXED',
                    'discount_value' => 10,
                ]],
                'payment' => ['enabled' => false],
            ])->assertStatus(201);
        };

        $receive();
        $first = GoodsReceivedNote::orderBy('id')->firstOrFail();
        $firstItem = $first->items->firstOrFail();

        // Half the receipt → half the landed total, half the FIXED
        // discount (previously the full 10 applied on every partial GRN).
        $this->assertEquals(50.0, (float) $first->total_net_amount);
        $this->assertEquals(5.0, (float) $firstItem->discount_amount);
        $this->assertEquals(4.5, (float) $firstItem->invoice_discount_share);
        $this->assertEquals(2.25, (float) $firstItem->order_tax_share);
        $this->assertEquals(2.75, (float) $firstItem->shipping_share);
        $this->assertEquals(10.0, (float) $firstItem->net_unit_cost);
        $this->assertEquals(50.0, PurchaseOrder::receivedValueFor($po->id));

        $receive();
        $this->assertEquals(100.0, PurchaseOrder::receivedValueFor($po->id));
        $this->assertEquals(
            100.0,
            round((float) GoodsReceivedNote::sum('total_net_amount'), 4),
            'Receipts must allocate the header charges exactly once in total'
        );
    }
}
