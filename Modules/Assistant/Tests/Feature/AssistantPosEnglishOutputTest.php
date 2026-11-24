<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\StockTransfer;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

/**
 * Contract guard: no POS tool response may carry backend enum codes
 * (SCREAMING_SNAKE statuses, payment methods, movement types, reasons,
 * directions). Everything the model or user sees must be plain English —
 * the code only ever travels toward the endpoint payload, never out.
 */
class AssistantPosEnglishOutputTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actor->companies()->attach($company);
        $this->actingAs($this->actor);
        return [$this->actor, $company];
    }

    /**
     * Whole-dataset seed: a COMPLETED/PAID sale, an ORDERED PO, an
     * IN_TRANSIT transfer, an APPROVED/PAID expense, two ledger movements —
     * every enum class the POS tools used to leak.
     */
    private function seedPos(Company $company): array
    {
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $branch2 = Branch::create(['company_id' => $company->id, 'name' => 'Uptown', 'code' => 'UT', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS PHARMA', 'code' => 'SP-0001', 'type' => 'business', 'is_active' => true]);
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create([
            'name' => 'Amoxicillin 500', 'sku' => 'PRD-AMOX', 'type' => 'physical',
            'cost_price' => 30, 'selling_price' => 50, 'reorder_level' => 5, 'is_active' => true,
        ]);
        MasterProductStock::create([
            'product_id' => $product->id, 'branch_id' => $branch->id,
            'quantity' => 25, 'reserved_quantity' => 0, 'available_quantity' => 25,
        ]);

        $sale = Sale::create([
            'invoice_no' => 'INV-L1', 'customer_id' => $customer->id, 'branch_id' => $branch->id,
            'sales_person_id' => $this->actor->id, 'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED', 'payment_status' => 'PARTIAL',
            'gross_subtotal' => 200, 'net_subtotal' => 200, 'grand_total' => 200,
            'amount_paid' => 120, 'balance_due' => 80, 'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 4, 'unit_price' => 50, 'unit_cost' => 30,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_base' => 200, 'line_total' => 200,
        ]);
        SalePayment::create([
            'sale_id' => $sale->id, 'company_id' => $company->id, 'branch_id' => $branch->id,
            'payment_no' => 'SP-L1', 'payment_date' => now()->toDateString(),
            'payment_method' => 'BANK_TRANSFER', 'amount' => 120,
            'created_by' => $this->actor->id,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-L1', 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'order_date' => now()->toDateString(), 'status' => 'ORDERED',
            'gross_subtotal' => 300, 'net_subtotal' => 300, 'grand_total' => 300,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id,
            'ordered_qty' => 10, 'received_qty' => 0, 'unit_cost' => 30,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_cost' => 300, 'line_total' => 300,
        ]);

        $transfer = StockTransfer::create([
            'transfer_number' => 'STR-L1', 'company_id' => $company->id,
            'source_branch_id' => $branch->id, 'destination_branch_id' => $branch2->id,
            'status' => 'IN_TRANSIT', 'total_items' => 1, 'total_quantity' => 10,
            'total_value' => 300, 'dispatch_date' => now()->toDateString(),
            'created_by' => $this->actor->id,
        ]);

        $cat = ExpenseCategory::create(['company_id' => $company->id, 'name' => 'Utilities', 'code' => 'UTIL', 'status' => 'active']);
        $expense = Expense::create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'expense_number' => 'EXP-L1', 'expense_date' => now()->toDateString(),
            'category_id' => $cat->id, 'payee_name' => 'Power Corp',
            'description' => 'Electricity bill',
            'amount' => 150, 'amount_paid' => 150, 'balance_due' => 0,
            'status' => 'APPROVED', 'payment_status' => 'PAID',
            'created_by' => $this->actor->id,
        ]);

        StockMovement::create([
            'product_id' => $product->id, 'branch_id' => $branch->id,
            'movement_type' => 'POS_SALE', 'reference_no' => 'INV-L1', 'reference_type' => 'SALE',
            'party_name' => 'AARONS CLINIC', 'quantity_delta' => -4, 'new_qty' => 21,
            'unit_cost' => 30, 'user_name' => 'Cashier One',
        ]);
        StockMovement::create([
            'product_id' => $product->id, 'branch_id' => $branch->id,
            'movement_type' => 'PURCHASE_RECEIPT', 'reference_no' => 'GRN-L1', 'reference_type' => 'GRN',
            'party_name' => 'ABACUS PHARMA', 'quantity_delta' => 10, 'new_qty' => 25,
            'unit_cost' => 30, 'user_name' => 'Receiver One',
        ]);

        return [$branch, $branch2, $supplier, $customer, $product, $sale, $po, $transfer, $expense];
    }

    /**
     * Backend vocabulary that must never reach a response — asserted over
     * the whole JSON payload (summary + table + data), not just prose.
     */
    private const BANNED = [
        'COMPLETED', 'CANCELLED', 'CONVERTED', 'DRAFT', 'SENT', 'ACCEPTED', 'REJECTED',
        'PAID', 'UNPAID', 'PARTIAL', 'PARTIALLY_PAID', 'PARTIALLY_RECEIVED', 'FULLY_RECEIVED',
        'ORDERED', 'PENDING', 'APPROVED', 'IN_TRANSIT', 'POSTED', 'OPEN', 'CLOSED',
        'IN_STOCK', 'OUT_OF_STOCK', 'LOW_STOCK', 'OVERSTOCK', 'DEPLETED',
        'POS_SALE', 'PURCHASE_RECEIPT', 'OPENING_STOCK', 'TRANSFER_IN', 'TRANSFER_OUT',
        'CUSTOMER_RETURN', 'SALES_RETURN', 'ADJUSTMENT_ADD', 'ADJUSTMENT_SUBTRACT',
        'BANK_TRANSFER', 'MOBILE_MONEY', 'CASH_UNLINKED', 'STORE_CREDIT', 'CHEQUE',
        'DAMAGED', 'EXPIRED', 'SHRINKAGE', 'INTERNAL_USE', 'CORRECTION',
        'PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT', 'BOGO', 'BUNDLE', 'CHEAPEST_FREE', 'TIER_DISCOUNT',
        'RISING', 'FALLING', 'STABLE', 'NEW', 'LOST', 'SUBTRACT', 'ADD',
    ];

    /** Whole-response JSON scan for raw backend codes (word-boundary safe). */
    private function assertEnglishOnly(array $res, string $tool): void
    {
        $json = json_encode($res);
        foreach (self::BANNED as $code) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b' . preg_quote($code, '/') . '\b/',
                $json,
                "{$tool} leaked backend code {$code}: " . substr($json, 0, 400)
            );
        }
    }

    /** A banned code in an args filter must still resolve to its backend code. */
    public function test_documents_and_lists_speak_english(): void
    {
        [$actor, $company] = $this->context();
        [$branch, , $supplier, $customer, $product, $sale, $po, $transfer, $expense] = $this->seedPos($company);

        foreach ([
            ['list_sales', []],
            ['get_sale', ['sale' => 'INV-L1']],
            ['list_quotations', []],
            ['list_proformas', []],
            ['list_sale_payments', []],
            ['list_purchase_orders', []],
            ['get_purchase_order', ['po' => 'PO-L1']],
            ['list_purchase_payments', []],
            ['list_stock_transfers', []],
            ['get_stock_transfer', ['transfer' => 'STR-L1']],
            ['list_expenses', []],
            ['get_expense', ['expense' => 'EXP-L1']],
            ['list_stock_adjustments', []],
            ['list_customers', []],
            ['get_customer', ['customer' => 'AARONS']],
            ['list_suppliers', []],
            ['get_supplier', ['supplier' => 'ABACUS']],
            ['search_products', ['query' => 'Amox']],
        ] as [$tool, $args]) {
            $res = ToolCatalog::execute($tool, $args, $actor);
            $this->assertEnglishOnly($res, $tool);
        }
    }

    public function test_reports_speak_english(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPos($company);

        foreach ([
            ['sales_report', []],
            ['sales_report_breakdown', ['dimension' => 'payment_method']],
            ['sale_payments_report', []],
            ['sale_payments_breakdown', ['dimension' => 'payment_method']],
            ['sale_payments_details', []],
            ['purchases_report', []],
            ['purchase_payments_report', []],
            ['purchase_payments_details', []],
            ['stock_report', []],
            ['stock_report_levels', []],
            ['stock_report_movements', []],
            ['stock_report_transfers', []],
            ['product_report', []],
            ['product_report_details', []],
            ['product_report_movements', []],
            ['adjustment_report', []],
            ['registry_report', []],
            ['product_trend_report', []],
            ['expenses_summary', []],
        ] as [$tool, $args]) {
            $res = ToolCatalog::execute($tool, $args, $actor);
            $this->assertEnglishOnly($res, $tool);
        }
    }

    public function test_english_filter_inputs_resolve_to_backend_codes(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPos($company);

        // Natural-language filter → backend code → filtered row back in English.
        $res = ToolCatalog::execute('list_stock_transfers', ['status' => 'in transit'], $actor);
        $this->assertEnglishOnly($res, 'list_stock_transfers(status=in transit)');
        $this->assertSame(['in transit'], collect($res['table']['rows'] ?? [])->pluck('status')->unique()->values()->all());

        $res = ToolCatalog::execute('stock_report_movements', ['movement_type' => 'pos sale'], $actor);
        $this->assertEnglishOnly($res, 'stock_report_movements(movement_type=pos sale)');
        $this->assertSame(['sale'], collect($res['table']['rows'] ?? [])->pluck('type')->all());

        $res = ToolCatalog::execute('list_sales', ['payment_status' => 'partially paid'], $actor);
        $this->assertEnglishOnly($res, 'list_sales(payment_status=partially paid)');
    }

}
