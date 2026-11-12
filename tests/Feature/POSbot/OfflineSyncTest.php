<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Offline POS sync — the terminal queues mutations in IndexedDB while
 * disconnected; api/offline/sync replays them through the real store()
 * path under the server-only `offline_sync` request attribute.
 *
 * Security invariants under test:
 *  - provenance (offline_ref/occurred_at/register_id) is only honoured via
 *    the sync envelope — forged fields on the public endpoint are ignored;
 *  - per-item permissions mirror the direct endpoints;
 *  - replays are idempotent on client_request_id;
 *  - expired stock never posts, even when an offline sale names its batch;
 *  - availability oversell posts with a warning (the sale physically
 *    happened) while structural failures still reject.
 */
class OfflineSyncTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Offline Co',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    private function makeProduct(Company $company, float $price = 10, bool $track = true): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Gadget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => $price,
            'track_stock' => $track,
            'is_active' => true,
        ]);
    }

    private function stock(Product $product, float $qty): MasterProductStock
    {
        $row = MasterProductStock::getOrCreateForProduct($product->id, null);
        $row->update(['quantity' => $qty, 'reserved_quantity' => 0, 'available_quantity' => $qty]);

        return $row->fresh();
    }

    private function openRegister(User $user, Company $company): PosRegister
    {
        return PosRegister::create([
            'company_id' => $company->id,
            'register_no' => 'REG-' . uniqid(),
            'user_id' => $user->id,
            'status' => 'OPEN',
            'opened_at' => now(),
            'branch_id' => null,
            'opening_float' => 100,
            'created_by' => $user->id,
        ]);
    }

    private function saleItem(Product $product, float $qty, ?int $batchId = null): array
    {
        return [
            'product_id' => $product->id,
            'batch_id' => $batchId,
            'quantity' => $qty,
            'unit_price' => (float) $product->selling_price,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'tax_rate_id' => null,
            'notes' => null,
        ];
    }

    private function offlineSalePayload(Product $product, float $qty): array
    {
        return [
            'customer_id' => null,
            'sales_person_id' => null,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [$this->saleItem($product, $qty)],
            'invoice_discount_type' => 'NONE',
            'invoice_discount_value' => 0,
            'shipping_charges' => 0,
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => $qty * (float) $product->selling_price,
                'date' => now()->toDateString(),
            ],
        ];
    }

    private function syncItems(array $items)
    {
        return $this->postJson('/api/offline/sync', ['items' => $items]);
    }

    // ─── Catalog ────────────────────────────────────────────────────────────

    public function test_catalog_returns_snapshot_for_authed_user(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $this->makeProduct($company);

        $res = $this->actingAs($user)->getJson('/api/pos/offline-catalog');
        $res->assertOk()
            ->assertJsonStructure(['data' => ['products', 'customers', 'tax_rates', 'payment_accounts', 'generated_at', 'branch_id']]);
        $this->assertCount(1, $res->json('data.products'));
    }

    public function test_catalog_requires_auth(): void
    {
        $this->getJson('/api/pos/offline-catalog')->assertUnauthorized();
    }

    // ─── Sale replay ────────────────────────────────────────────────────────

    public function test_synced_sale_posts_with_offline_provenance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $this->stock($product, 50);
        $register = $this->openRegister($user, $company);

        $res = $this->actingAs($user)->syncItems([[
            'type' => 'sale',
            'client_request_id' => 'off-req-1',
            'occurred_at' => now()->subHours(3)->toIso8601String(),
            'occurred_local_date' => now()->subHours(3)->toDateString(),
            'offline_ref' => 'OFF-ab12-0001',
            'register_id' => $register->id,
            'payload' => $this->offlineSalePayload($product, 2),
        ]]);

        $res->assertOk();
        $result = $res->json('data.results.0');
        $this->assertSame('SYNCED', $result['status']);

        $sale = Sale::firstOrFail();
        $this->assertSame('pos_offline', $sale->source);
        $this->assertSame('OFF-ab12-0001', $sale->offline_ref);
        $this->assertNotNull($sale->occurred_at);
        $this->assertSame($register->id, $sale->register_id);
        $this->assertStringStartsWith('INV', $result['invoice_no']);
        $this->assertSame(48.0, (float) MasterProductStock::first()->available_quantity);
    }

    public function test_replay_is_idempotent_on_client_request_id(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $this->stock($product, 50);
        $this->openRegister($user, $company);

        $item = [
            'type' => 'sale',
            'client_request_id' => 'off-req-dup',
            'occurred_at' => now()->toIso8601String(),
            'offline_ref' => 'OFF-ab12-0002',
            'payload' => $this->offlineSalePayload($product, 2),
        ];

        $this->actingAs($user)->syncItems([$item])->assertOk();
        $this->actingAs($user)->syncItems([$item])->assertOk(); // timeout retry

        $this->assertSame(1, Sale::count());
        $this->assertSame(48.0, (float) MasterProductStock::first()->available_quantity);
    }

    public function test_oversell_posts_with_warning_not_rejection(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $this->stock($product, 2); // selling 5 against 2 — the till took the cash
        $this->openRegister($user, $company);

        $res = $this->actingAs($user)->syncItems([[
            'type' => 'sale',
            'client_request_id' => 'off-req-3',
            'occurred_at' => now()->toIso8601String(),
            'offline_ref' => 'OFF-ab12-0003',
            'payload' => $this->offlineSalePayload($product, 5),
        ]]);

        $res->assertOk();
        $result = $res->json('data.results.0');
        $this->assertSame('SYNCED', $result['status']);
        $this->assertNotEmpty($result['warnings']);
        // Physical sale posts; the stock record goes negative for review.
        $this->assertSame(-3.0, (float) MasterProductStock::first()->available_quantity);
    }

    public function test_expired_batch_never_posts_even_offline(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $product->update(['lot_batch_tracking' => true, 'expiry_tracking' => true]);
        $batch = ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'EXP1',
            'expiry_date' => now()->subDay()->toDateString(),
            'current_quantity' => 10,
            'initial_quantity' => 10,
            'branch_id' => null,
        ]);
        $this->stock($product, 10);
        $this->openRegister($user, $company);

        $payload = $this->offlineSalePayload($product, 2);
        $payload['items'][0]['batch_id'] = $batch->id;

        $res = $this->actingAs($user)->syncItems([[
            'type' => 'sale',
            'client_request_id' => 'off-req-4',
            'occurred_at' => now()->toIso8601String(),
            'offline_ref' => 'OFF-ab12-0004',
            'payload' => $payload,
        ]]);

        $res->assertOk();
        $this->assertSame('FAILED', $res->json('data.results.0.status'));
        $this->assertSame(0, Sale::count());
        $this->assertSame(10.0, (float) ProductBatch::first()->current_quantity);
    }

    // ─── Security ───────────────────────────────────────────────────────────

    public function test_forged_offline_fields_on_public_endpoint_are_ignored(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $this->stock($product, 50);
        $this->openRegister($user, $company);

        $payload = $this->offlineSalePayload($product, 2);
        $payload['offline_ref'] = 'FORGED-1';
        $payload['occurred_at'] = now()->toIso8601String();
        $payload['client_request_id'] = 'forged-1';

        $this->actingAs($user)->postJson('/api/sales', $payload)->assertCreated();

        $sale = Sale::firstOrFail();
        $this->assertNull($sale->offline_ref);
        $this->assertNull($sale->occurred_at);
        $this->assertNull($sale->source);
    }

    public function test_sync_requires_sales_create_permission(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);

        $role = Role::create(['name' => 'NoPerm', 'code' => 'noperm', 'status' => 'active']);
        $role->permissions()->attach(Permission::create(['name' => 'x', 'code' => 'dashboard.view', 'status' => 'active']));
        $user = User::factory()->create(['role' => 'noperm']);
        $user->companies()->attach($company);

        $this->actingAs($user)->syncItems([[
            'type' => 'sale',
            'client_request_id' => 'off-req-5',
            'occurred_at' => now()->toIso8601String(),
            'payload' => $this->offlineSalePayload($product, 1),
        ]])->assertForbidden();
    }

    public function test_per_item_permission_blocks_register_ops_without_grant(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $this->stock($product, 50);

        // Cashier can sell but not manage registers.
        $role = Role::create(['name' => 'Cashier', 'code' => 'cashier', 'status' => 'active']);
        foreach (['sales.create', 'pos_terminal.view'] as $code) {
            $role->permissions()->attach(Permission::create(['name' => $code, 'code' => $code, 'status' => 'active']));
        }
        $cashier = User::factory()->create(['role' => 'cashier']);
        $cashier->companies()->attach($company);
        $register = $this->openRegister($cashier, $company);

        $res = $this->actingAs($cashier)->syncItems([
            [
                'type' => 'register_close',
                'client_request_id' => 'off-req-6a',
                'register_id' => $register->id,
                'occurred_at' => now()->toIso8601String(),
                'payload' => ['closing_cash_count' => 100, 'closing_notes' => null],
            ],
            [
                'type' => 'sale',
                'client_request_id' => 'off-req-6b',
                'occurred_at' => now()->toIso8601String(),
                'offline_ref' => 'OFF-ab12-0006',
                'register_id' => $register->id,
                'payload' => $this->offlineSalePayload($product, 1),
            ],
        ]);

        $res->assertOk();
        $results = collect($res->json('data.results'));
        $this->assertSame('FAILED', $results[0]['status']); // no pos_register.manage
        $this->assertSame('SYNCED', $results[1]['status']); // sales.create is enough
        $this->assertSame('OPEN', PosRegister::first()->status);
    }

    public function test_sync_requires_auth(): void
    {
        $this->postJson('/api/offline/sync', ['items' => []])->assertUnauthorized();
    }
}
