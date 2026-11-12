<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class InvoiceDiscountReportTest extends TestCase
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

    /**
     * Sale: 10 × 10 = 100 gross, 10 line discount, 20% invoice discount (18).
     * net_subtotal = 90, grand_total = 90 − 18 = 72.
     */
    private function createSaleWithInvoiceDiscount(User $user, Company $company, Product $product): Sale
    {
        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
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
            'amount_paid' => 0,
            'balance_due' => 72,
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

        return $sale;
    }

    private function createProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Test Product',
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 4,
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    public function test_sale_report_summary_counts_invoice_discount_and_nets_revenue(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $this->createSaleWithInvoiceDiscount($user, $company, $product);

        $summary = $this->actingAs($user)->getJson('/api/sales-reports/summary');
        $summary->assertStatus(200);

        // Before the fix, invoice_discounts did not exist and net_revenue was 90.
        $this->assertEquals(10.0, $summary->json('data.line_discounts'));
        $this->assertEquals(18.0, $summary->json('data.invoice_discounts'));
        $this->assertEquals(28.0, $summary->json('data.total_discount'));
        $this->assertEquals(72.0, $summary->json('data.net_revenue'));
        $this->assertEquals(32.0, $summary->json('data.gross_profit')); // 72 - 40 cogs
    }

    public function test_sale_report_details_and_breakdowns_show_invoice_discount(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $this->createSaleWithInvoiceDiscount($user, $company, $product);

        $details = $this->actingAs($user)->getJson('/api/sales-reports/details?per_page=25');
        $details->assertStatus(200);
        $this->assertEquals(28.0, $details->json('data.0.total_discount'));

        $byProduct = $this->actingAs($user)->getJson('/api/sales-reports/by-product');
        $byProduct->assertStatus(200);
        $this->assertEquals(28.0, $byProduct->json('data.0.discounts'));
        $this->assertEquals(72.0, $byProduct->json('data.0.net_revenue'));
        $this->assertEquals(32.0, $byProduct->json('data.0.gross_profit'));

        $byBranch = $this->actingAs($user)->getJson('/api/sales-reports/by-branch');
        $byBranch->assertStatus(200);
        $this->assertEquals(72.0, $byBranch->json('data.0.net_revenue'));
    }

    public function test_product_sale_report_counts_invoice_discount_share(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $this->createSaleWithInvoiceDiscount($user, $company, $product);

        $summary = $this->actingAs($user)->getJson('/api/product-sale-reports/summary');
        $summary->assertStatus(200);
        $this->assertEquals(28.0, $summary->json('data.total_discounts'));
        $this->assertEquals(72.0, $summary->json('data.net_revenue'));

        $byProduct = $this->actingAs($user)->getJson('/api/product-sale-reports/by-product');
        $byProduct->assertStatus(200);
        $this->assertEquals(28.0, $byProduct->json('data.0.discounts'));
        $this->assertEquals(72.0, $byProduct->json('data.0.net_revenue'));

        $details = $this->actingAs($user)->getJson('/api/product-sale-reports/details?per_page=25');
        $details->assertStatus(200);
        $this->assertEquals(18.0, $details->json('data.0.invoice_discount_share'));
    }

    /**
     * Same line shape as the sale fixture: 10 × 10 gross 100, 10 line
     * discount → line total 90. Invoice discount 20% → 18, order tax 5%
     * on 72 → 3.60, grand total 75.60.
     */
    private function documentPayload(Product $product, ?int $customerId = null): array
    {
        return [
            'customer_id' => $customerId,
            'quote_date' => now()->toDateString(),
            'proforma_date' => now()->toDateString(),
            'valid_until' => now()->addDays(30)->toDateString(),
            'status' => 'DRAFT',
            'invoice_discount_type' => 'PERCENTAGE',
            'invoice_discount_value' => 20,
            'order_tax_rate' => 5,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 10,
                'unit_price' => 10,
                'discount_type' => 'FIXED',
                'discount_value' => 10,
                'tax_rate' => 0,
                'tax_rate_id' => null,
            ]],
        ];
    }

    private function createCustomer(Company $company): \App\Models\POSbot\Customer
    {
        return \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Test Customer',
            'code' => 'CUST-' . uniqid(),
            'credit_limit' => 1000000,
            'is_active' => true,
        ]);
    }

    public function test_quotation_persists_and_converts_invoice_discount_and_order_tax(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $customer = $this->createCustomer($company);

        $created = $this->actingAs($user)->postJson('/api/quotations', $this->documentPayload($product, $customer->id));
        $created->assertStatus(201);

        $quotationId = $created->json('data.id');
        $this->assertEquals('PERCENTAGE', $created->json('data.invoice_discount_type'));
        $this->assertEquals(20.0, (float) $created->json('data.invoice_discount_value'));
        $this->assertEquals(18.0, (float) $created->json('data.invoice_discount_amount'));
        $this->assertEquals(3.6, (float) $created->json('data.order_tax_amount'));
        $this->assertEquals(75.6, (float) $created->json('data.grand_total'));

        $converted = $this->actingAs($user)->postJson("/api/quotations/{$quotationId}/convert");
        $converted->assertStatus(201);

        $sale = $converted->json('data.sale');
        $this->assertEquals('PERCENTAGE', $sale['invoice_discount_type']);
        $this->assertEquals(20.0, (float) $sale['invoice_discount_value']);
        $this->assertEquals(18.0, (float) $sale['invoice_discount_amount']);
        $this->assertEquals(3.6, (float) $sale['order_tax_amount']);
        $this->assertEquals(75.6, (float) $sale['grand_total']);
        $this->assertEquals(75.6, (float) $sale['balance_due']);
    }

    public function test_proforma_persists_and_converts_invoice_discount_and_order_tax(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $customer = $this->createCustomer($company);

        $created = $this->actingAs($user)->postJson(
            '/api/proformas',
            [...$this->documentPayload($product, $customer->id), 'status' => 'SENT']
        );
        $created->assertStatus(201);

        $proformaId = $created->json('data.id');
        $this->assertEquals(18.0, (float) $created->json('data.invoice_discount_amount'));
        $this->assertEquals(3.6, (float) $created->json('data.order_tax_amount'));
        $this->assertEquals(75.6, (float) $created->json('data.grand_total'));

        $converted = $this->actingAs($user)->postJson("/api/proformas/{$proformaId}/convert");
        $converted->assertStatus(201);

        $sale = $converted->json('data.sale');
        $this->assertEquals(18.0, (float) $sale['invoice_discount_amount']);
        $this->assertEquals(3.6, (float) $sale['order_tax_amount']);
        $this->assertEquals(75.6, (float) $sale['grand_total']);
        $this->assertEquals(75.6, (float) $sale['balance_due']);
    }

    public function test_sale_to_document_conversions_carry_invoice_discount(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);
        $sale = $this->createSaleWithInvoiceDiscount($user, $company, $product);

        // grand_total 72 − shipping 0 → document total 72.
        $toQuotation = $this->actingAs($user)->postJson("/api/sales/{$sale->id}/convert-to-quotation");
        $toQuotation->assertStatus(201);
        $this->assertEquals('PERCENTAGE', $toQuotation->json('data.quotation.invoice_discount_type'));
        $this->assertEquals(20.0, (float) $toQuotation->json('data.quotation.invoice_discount_value'));
        $this->assertEquals(18.0, (float) $toQuotation->json('data.quotation.invoice_discount_amount'));
        $this->assertEquals(72.0, (float) $toQuotation->json('data.quotation.grand_total'));

        $sale2 = $this->createSaleWithInvoiceDiscount($user, $company, $product);
        $toProforma = $this->actingAs($user)->postJson("/api/sales/{$sale2->id}/make-proforma");
        $toProforma->assertStatus(201);
        $this->assertEquals('PERCENTAGE', $toProforma->json('data.proforma.invoice_discount_type'));
        $this->assertEquals(18.0, (float) $toProforma->json('data.proforma.invoice_discount_amount'));
        $this->assertEquals(72.0, (float) $toProforma->json('data.proforma.grand_total'));
    }
}
