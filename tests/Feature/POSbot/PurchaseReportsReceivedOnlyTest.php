<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class PurchaseReportsReceivedOnlyTest extends TestCase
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

    private function createProduct(Company $company, string $name): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => $name,
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function createSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Test Supplier',
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function createPurchaseOrder(User $user, Company $company, Supplier $supplier, Product $product, string $status, float $receivedQty): PurchaseOrder
    {
        $orderedQty = 10;
        $unitCost = 5;
        $lineTotal = $orderedQty * $unitCost;

        $order = PurchaseOrder::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'status' => $status,
            'order_date' => now()->toDateString(),
            'gross_subtotal' => $lineTotal,
            'discount_total' => 0,
            'invoice_discount_amount' => 0,
            'net_subtotal' => $lineTotal,
            'tax_total' => 0,
            'order_tax_amount' => 0,
            'grand_total' => $lineTotal,
            'shipping_charges' => 0,
            'payment_status' => 'UNPAID',
            'total_paid' => 0,
            'balance_due' => $lineTotal,
            'created_by' => $user->id,
        ]);

        PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'product_id' => $product->id,
            'ordered_qty' => $orderedQty,
            'received_qty' => $receivedQty,
            'unit_cost' => $unitCost,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_cost' => $lineTotal,
            'line_total' => $lineTotal,
        ]);

        return $order;
    }

    public function test_purchase_reports_exclude_purchase_orders_with_no_received_quantity(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Product');
        $receivedProduct = $this->createProduct($company, 'Received Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $summary = $this->actingAs($user)->getJson('/api/purchase-reports/summary');
        $summary->assertStatus(200);
        $summary->assertJsonPath('data.total_pos', 1);
        $this->assertEquals(10.0, $summary->json('data.total_ordered_qty'));
        $this->assertEquals(10.0, $summary->json('data.total_received_qty'));

        $details = $this->actingAs($user)->getJson('/api/purchase-reports/details?per_page=500');
        $details->assertStatus(200);
        $this->assertCount(1, $details->json('data'));
        $this->assertSame($receivedOrder->po_number, $details->json('data.0.po_number'));

        $byProduct = $this->actingAs($user)->getJson('/api/purchase-reports/by-product');
        $byProduct->assertStatus(200);
        $this->assertCount(1, $byProduct->json('data'));
        $this->assertSame('Received Product', $byProduct->json('data.0.product_name'));
    }

    public function test_product_purchase_reports_exclude_unreceived_purchase_order_lines(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Line Product');
        $receivedProduct = $this->createProduct($company, 'Received Line Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $summary = $this->actingAs($user)->getJson('/api/product-purchase-reports/summary');
        $summary->assertStatus(200);
        $summary->assertJsonPath('data.total_line_items', 1);
        $summary->assertJsonPath('data.total_pos', 1);
        $this->assertEquals(10.0, $summary->json('data.total_ordered_qty'));
        $this->assertEquals(10.0, $summary->json('data.total_received_qty'));

        $details = $this->actingAs($user)->getJson('/api/product-purchase-reports/details?per_page=500');
        $details->assertStatus(200);
        $this->assertCount(1, $details->json('data'));
        $this->assertSame($receivedOrder->po_number, $details->json('data.0.po_number'));
        $this->assertSame('Received Line Product', $details->json('data.0.product_name'));

        $byProduct = $this->actingAs($user)->getJson('/api/product-purchase-reports/by-product');
        $byProduct->assertStatus(200);
        $this->assertCount(1, $byProduct->json('data'));
        $this->assertSame('Received Line Product', $byProduct->json('data.0.product_name'));
    }

    public function test_pos_dashboard_excludes_unreceived_purchase_orders(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Dashboard Product');
        $receivedProduct = $this->createProduct($company, 'Received Dashboard Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $stats = $this->actingAs($user)->getJson('/api/pos/dashboard/stats');
        $stats->assertStatus(200);
        $stats->assertJsonPath('data.total_purchases_count', 1);
        $stats->assertJsonPath('data.today_purchases_count', 1);
        $this->assertEquals(50.0, $stats->json('data.total_purchases'));
        $this->assertEquals(50.0, $stats->json('data.today_purchases'));

        $recentPurchases = $this->actingAs($user)->getJson('/api/pos/dashboard/recent-purchases');
        $recentPurchases->assertStatus(200);
        $this->assertCount(1, $recentPurchases->json('data'));
        $this->assertSame($receivedOrder->po_number, $recentPurchases->json('data.0.po_number'));

        $topSuppliers = $this->actingAs($user)->getJson('/api/pos/dashboard/top-suppliers');
        $topSuppliers->assertStatus(200);
        $this->assertCount(1, $topSuppliers->json('data'));
        $this->assertSame('Test Supplier', $topSuppliers->json('data.0.label'));
        $this->assertEquals(50.0, $topSuppliers->json('data.0.value'));
    }

    public function test_supplier_reports_exclude_unreceived_purchase_orders(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Supplier Product');
        $receivedProduct = $this->createProduct($company, 'Received Supplier Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $summary = $this->actingAs($user)->getJson('/api/supplier-reports/summary');
        $summary->assertStatus(200);
        $summary->assertJsonPath('data.total_pos', 1);
        $this->assertEquals(50.0, $summary->json('data.total_spend'));
        $this->assertEquals(50.0, $summary->json('data.total_outstanding'));

        $topSuppliers = $this->actingAs($user)->getJson('/api/supplier-reports/top-suppliers');
        $topSuppliers->assertStatus(200);
        $topSuppliers->assertJsonPath('data.0.total_pos', 1);
        $this->assertEquals(50.0, $topSuppliers->json('data.0.total_spend'));

        $transactions = $this->actingAs($user)->getJson("/api/supplier-reports/{$supplier->id}/transactions");
        $transactions->assertStatus(200);
        $transactions->assertJsonPath('data.summary.totals.total_pos', 1);
        $this->assertCount(1, $transactions->json('data.purchase_orders'));
        $this->assertSame($receivedOrder->po_number, $transactions->json('data.purchase_orders.0.po_number'));
    }

    public function test_product_and_purchase_payment_reports_exclude_unreceived_purchase_orders(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Combined Product');
        $receivedProduct = $this->createProduct($company, 'Received Combined Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $productSummary = $this->actingAs($user)->getJson('/api/product-reports/summary');
        $productSummary->assertStatus(200);
        $productSummary->assertJsonPath('data.products_purchased', 1);
        $this->assertEquals(10.0, $productSummary->json('data.total_qty_purchased'));
        $this->assertEquals(10.0, $productSummary->json('data.total_qty_received'));
        $this->assertEquals(50.0, $productSummary->json('data.total_purchase_cost'));

        $productDetails = $this->actingAs($user)->getJson('/api/product-reports/details?per_page=500');
        $productDetails->assertStatus(200);
        $this->assertCount(1, $productDetails->json('data'));
        $this->assertSame('PURCHASE', $productDetails->json('data.0.type'));
        $this->assertSame($receivedOrder->po_number, $productDetails->json('data.0.reference'));

        $paymentSummary = $this->actingAs($user)->getJson('/api/purchase-payment-reports/summary');
        $paymentSummary->assertStatus(200);
        $paymentSummary->assertJsonPath('data.total_pos', 1);
        $this->assertEquals(50.0, $paymentSummary->json('data.total_ordered'));
        $this->assertEquals(50.0, $paymentSummary->json('data.total_outstanding'));

        $outstanding = $this->actingAs($user)->getJson('/api/purchase-payment-reports/outstanding');
        $outstanding->assertStatus(200);
        $this->assertCount(1, $outstanding->json('data'));
        $this->assertSame($receivedOrder->po_number, $outstanding->json('data.0.po_number'));
    }

    public function test_supplier_product_price_history_excludes_unreceived_purchase_orders(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $pendingProduct = $this->createProduct($company, 'Pending Price Product');
        $receivedProduct = $this->createProduct($company, 'Received Price Product');

        $this->createPurchaseOrder($user, $company, $supplier, $pendingProduct, 'ORDERED', 0);
        $receivedOrder = $this->createPurchaseOrder($user, $company, $supplier, $receivedProduct, 'FULLY_RECEIVED', 10);

        $response = $this->actingAs($user)->getJson('/api/purchase-orders/supplier-product-price?supplier_id=' . $supplier->id . '&product_ids=' . $pendingProduct->id . ',' . $receivedProduct->id);
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($receivedProduct->id, $response->json('data.0.product_id'));
        $this->assertSame($receivedOrder->po_number, $response->json('data.0.document_no'));
        $this->assertSame('received_po', $response->json('data.0.source'));
    }

    public function test_partial_receipts_record_only_received_value_not_full_po_value(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->createSupplier($company);
        $product = $this->createProduct($company, 'Partial Receipt Product');

        // Partially received PO: ordered 10, received 4, line_total = 50
        // Received value should be 4/10 * 50 = 20, not 50
        $partialOrder = $this->createPurchaseOrder($user, $company, $supplier, $product, 'PARTIALLY_RECEIVED', 4);

        // Purchase reports summary — total_spent should be 20 (received value), not 50
        $summary = $this->actingAs($user)->getJson('/api/purchase-reports/summary');
        $summary->assertStatus(200);
        $summary->assertJsonPath('data.total_pos', 1);
        $this->assertEquals(20.0, $summary->json('data.total_spent'));
        $this->assertEquals(20.0, $summary->json('data.total_outstanding'));
        $this->assertEquals(10.0, $summary->json('data.total_ordered_qty'));
        $this->assertEquals(4.0, $summary->json('data.total_received_qty'));

        $details = $this->actingAs($user)->getJson('/api/purchase-reports/details?per_page=500');
        $details->assertStatus(200);
        $this->assertCount(1, $details->json('data'));
        $this->assertSame($partialOrder->po_number, $details->json('data.0.po_number'));
        $this->assertEquals(20.0, $details->json('data.0.grand_total'));
        $this->assertEquals(20.0, $details->json('data.0.balance_due'));

        $productSummary = $this->actingAs($user)->getJson('/api/product-purchase-reports/summary');
        $productSummary->assertStatus(200);
        $this->assertEquals(20.0, $productSummary->json('data.total_cost'));

        $prodSummary = $this->actingAs($user)->getJson('/api/product-reports/summary');
        $prodSummary->assertStatus(200);
        $this->assertEquals(20.0, $prodSummary->json('data.total_purchase_cost'));

        $stats = $this->actingAs($user)->getJson('/api/pos/dashboard/stats');
        $stats->assertStatus(200);
        $this->assertEquals(20.0, $stats->json('data.total_purchases'));

        $supplierSummary = $this->actingAs($user)->getJson('/api/supplier-reports/summary');
        $supplierSummary->assertStatus(200);
        $this->assertEquals(20.0, $supplierSummary->json('data.total_spend'));
        $this->assertEquals(20.0, $supplierSummary->json('data.total_outstanding'));

        $topSuppliers = $this->actingAs($user)->getJson('/api/supplier-reports/top-suppliers');
        $topSuppliers->assertStatus(200);
        $this->assertEquals(20.0, $topSuppliers->json('data.0.total_spend'));
        $this->assertEquals(20.0, $topSuppliers->json('data.0.total_outstanding'));

        $supplierTransactions = $this->actingAs($user)->getJson("/api/supplier-reports/{$supplier->id}/transactions");
        $supplierTransactions->assertStatus(200);
        $this->assertEquals(20.0, $supplierTransactions->json('data.summary.totals.total_spend'));
        $this->assertEquals(20.0, $supplierTransactions->json('data.summary.totals.total_outstanding'));
        $this->assertEquals(20.0, $supplierTransactions->json('data.purchase_orders.0.grand_total'));
        $this->assertEquals(20.0, $supplierTransactions->json('data.purchase_orders.0.balance_due'));

        $paymentSummary = $this->actingAs($user)->getJson('/api/purchase-payment-reports/summary');
        $paymentSummary->assertStatus(200);
        $this->assertEquals(20.0, $paymentSummary->json('data.total_ordered'));
        $this->assertEquals(20.0, $paymentSummary->json('data.total_outstanding'));

        $paymentOutstanding = $this->actingAs($user)->getJson('/api/purchase-payment-reports/outstanding');
        $paymentOutstanding->assertStatus(200);
        $this->assertCount(1, $paymentOutstanding->json('data'));
        $this->assertEquals(20.0, $paymentOutstanding->json('data.0.grand_total'));
        $this->assertEquals(20.0, $paymentOutstanding->json('data.0.balance_due'));

        $paymentIndex = $this->actingAs($user)->getJson("/api/purchase-orders/{$partialOrder->id}/payments");
        $paymentIndex->assertStatus(200);
        $this->assertEquals(20.0, $paymentIndex->json('summary.grand_total'));
        $this->assertEquals(20.0, $paymentIndex->json('summary.balance_due'));

        $tooLargePayment = $this->actingAs($user)->postJson("/api/purchase-orders/{$partialOrder->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 21,
            'payment_method' => 'CASH',
        ]);
        $tooLargePayment->assertStatus(422);

        $paymentCreate = $this->actingAs($user)->postJson("/api/purchase-orders/{$partialOrder->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 20,
            'payment_method' => 'CASH',
        ]);
        $paymentCreate->assertStatus(201);
        $this->assertEquals(20.0, $paymentCreate->json('summary.grand_total'));
        $this->assertEquals(20.0, $paymentCreate->json('summary.total_paid'));
        $this->assertEquals(0.0, $paymentCreate->json('summary.balance_due'));
        $this->assertSame('PAID', $paymentCreate->json('summary.payment_status'));
    }
}
