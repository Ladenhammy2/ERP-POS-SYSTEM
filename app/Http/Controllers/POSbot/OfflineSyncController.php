<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\TaxRate;
use App\Support\BatchExpiryPolicy;
use App\Support\BranchScope;
use App\Support\Idempotent;
use App\Support\TaxResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Offline POS — catalog snapshot + outbox sync.
 *
 * Two responsibilities:
 *
 *  1. GET api/pos/offline-catalog — one payload carrying everything the POS
 *     terminal needs to sell while disconnected: sellable products (with
 *     branch-scoped FEFO batch lists and pricing), customers, tax rates,
 *     payment accounts/defaults, and the caller's open register. The client
 *     persists this into IndexedDB; it is a point-in-time snapshot, never a
 *     substitute for server truth.
 *
 *  2. POST api/offline/sync — drains the client's mutation outbox in order.
 *     Each item is replayed through the SAME controller the online path uses
 *     (Request::create internal dispatch — the pattern SaleExchangeService
 *     uses for conversions), so every policy — permission mapping, tenant
 *     scoping, expiry, credit, idempotency — applies identically. Nothing
 *     the client recorded offline is trusted: provenance (offline_ref,
 *     occurred_at, register_id, branch_id) arrives as envelope fields the
 *     sync endpoint itself injects into the replayed payload, so a tampered
 *     client cannot smuggle them — and they are only honoured because the
 *     replayed request carries the `offline_sync` Symfony attribute, which
 *     real HTTP traffic can never set.
 */
class OfflineSyncController extends Controller
{
    /** Permission required per outbox item type — mirrors ROUTE_MAP codes. */
    private const ITEM_PERMISSIONS = [
        'sale' => ['sales.create'],
        'hold' => ['pos_holds.manage', 'pos_terminal.view'],
        'register_open' => ['pos_register.manage'],
        'register_close' => ['pos_register.manage'],
        'register_movement' => ['pos_register.manage'],
    ];

    /** Maximum items replayed per sync call — bounds request time/memory. */
    private const MAX_ITEMS = 200;

    /**
     * GET api/pos/offline-catalog
     * Full sellable catalog + POS config for the caller's working location.
     * `?branch_id=` mirrors the session-branch override search-products uses.
     */
    public function catalog(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:0'], // '0' = Head Office sentinel
        ]);

        // Mirrors SaleController::searchProducts: explicit ?branch_id wins
        // ('0' = Head Office sentinel), else the session working location.
        $branchId = array_key_exists('branch_id', $validated)
            ? BranchScope::writableBranchId($request)
            : session('current_branch_id');
        $canSeeCost = (bool) $request->user()?->hasPermission('products.view');

        $products = Product::query()
            ->with('taxRate.subTaxes:id,rate,is_active')
            ->orderBy('name')
            ->get([
                'id', 'name', 'sku', 'barcode', 'selling_price', 'wholesale_price',
                'cost_price', 'tax_class', 'tax_inclusive', 'tax_rate_id', 'tax_type',
                'track_stock', 'lot_batch_tracking', 'expiry_tracking',
                'is_active', 'sellable_pos', 'fast_key', 'has_variants',
                'image', 'reorder_level', 'unit_id', 'category_id',
            ]);

        $ids = $products->pluck('id');

        $stocks = MasterProductStock::whereIn('product_id', $ids)
            ->where('branch_id', $branchId)
            ->pluck('available_quantity', 'product_id');

        // Sellable batches only — scopeSellable keeps expired lots out of the
        // offline catalog so the terminal cannot physically sell dead stock.
        // Same location pin as searchProducts: a branch sale must not offer
        // Head Office (NULL) batches.
        $batchesByProduct = ProductBatch::query()
            ->whereIn('product_id', $ids)
            ->where('current_quantity', '>', 0)
            ->where(fn ($q) => $branchId
                ? $q->where('branch_id', $branchId)
                : $q->whereNull('branch_id'))
            ->tap(fn ($q) => BatchExpiryPolicy::scopeSellable($q))
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get(['id', 'product_id', 'batch_number', 'expiry_date', 'current_quantity', 'unit_cost'])
            ->groupBy('product_id');

        return response()->json(['data' => [
            'generated_at' => now()->toIso8601String(),
            'branch_id' => $branchId,
            'products' => $products->map(function ($p) use ($stocks, $batchesByProduct, $canSeeCost) {
                $availableQty = (float) ($stocks[$p->id] ?? 0);

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'barcode' => $p->barcode,
                    'selling_price' => (float) $p->selling_price,
                    'wholesale_price' => (float) $p->wholesale_price,
                    'cost_price' => $canSeeCost ? (float) $p->cost_price : null,
                    'tax_class' => $p->tax_class,
                    'tax_inclusive' => (bool) $p->tax_inclusive,
                    'tax_rate_id' => $p->tax_rate_id,
                    'tax_rate' => TaxResolver::forItem($p)['rate'],
                    'tax_type' => $p->tax_type ?? 'exclusive',
                    'track_stock' => (bool) $p->track_stock,
                    'lot_batch_tracking' => (bool) $p->lot_batch_tracking,
                    'expiry_tracking' => (bool) $p->expiry_tracking,
                    'is_active' => (bool) $p->is_active,
                    'sellable_pos' => (bool) $p->sellable_pos,
                    'fast_key' => $p->fast_key,
                    'has_variants' => (bool) $p->has_variants,
                    'image' => $p->image,
                    'reorder_level' => $p->reorder_level,
                    'unit_id' => $p->unit_id,
                    'category_id' => $p->category_id,
                    'available_qty' => $availableQty,
                    'out_of_stock' => $p->track_stock && $availableQty <= 0,
                    'batches' => ($batchesByProduct[$p->id] ?? collect())
                        ->map(fn ($b) => [
                            'id' => $b->id,
                            'batch_number' => $b->batch_number,
                            'expiry_date' => $b->expiry_date?->format('Y-m-d'),
                            'current_quantity' => (float) $b->current_quantity,
                            'unit_cost' => $canSeeCost ? (float) $b->unit_cost : null,
                        ])->values(),
                ];
            })->values(),
            'customers' => Customer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'phone', 'email', 'credit_balance', 'credit_limit']),
            'tax_rates' => TaxRate::where('is_active', true)->orderBy('name')->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'rate' => $r->effectiveRate(),
                    'is_group' => $r->is_group,
                ])->values(),
            'payment_accounts' => \Modules\Accounting\Models\Account::query()
                ->where('is_payment_account', true)
                ->where('is_active', true)
                ->orderBy('account_number')
                ->get(['id', 'branch_id', 'account_number', 'name', 'account_sub_type', 'is_system']),
            'payment_method_defaults' => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
                ->methodDefaults()->getData(true)['data'] ?? [],
            'register' => PosRegister::getActiveForUser($branchId),
        ]]);
    }

    /**
     * POST api/offline/sync
     * Ordered outbox replay — one internal dispatch per item. An item that
     * fails does not block the rest of the queue: it comes back FAILED with
     * the reason for the client's review screen.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:' . self::MAX_ITEMS],
            'items.*.type' => ['required', Rule::in(array_keys(self::ITEM_PERMISSIONS))],
            // The whole queue rides on this — it is what makes replays
            // (timeout retries) safe through Idempotent.
            'items.*.client_request_id' => ['required', ...array_slice(Idempotent::rule(), 1)],
            'items.*.occurred_at' => ['nullable', 'date'],
            'items.*.occurred_local_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.offline_ref' => ['nullable', 'string', 'max:64'],
            'items.*.register_id' => ['nullable', 'integer', 'min:1'],
            'items.*.branch_id' => ['nullable', 'integer', 'min:0'],
            'items.*.payload' => ['required', 'array'],
        ]);

        $results = [];
        $user = Auth::user();

        // SA-12 — replays dispatch straight into the controllers, so the
        // EnforceSubscription middleware's api/sales limit check never
        // sees them. Bound each sale item against package headroom here;
        // NULL = uncapped (module absent or no limit on the plan).
        $gate = app()->bound('superadmin.gating') ? app('superadmin.gating') : null;
        $companyId = (int) session('current_company_id');
        $invoiceHeadroom = $gate?->limitHeadroom($companyId, 'invoice');

        foreach ($validated['items'] as $index => $item) {
            $type = $item['type'];

            // Per-item authorization — the outer route only proves
            // sales.create; register/hold writes still require their own
            // permission, exactly as the direct endpoints do.
            if (! $user->hasPermission(self::ITEM_PERMISSIONS[$type])) {
                $results[] = $this->result($index, $item, 'FAILED', 'You do not have permission to sync this item.');
                continue;
            }

            if ($type === 'sale' && $invoiceHeadroom !== null && $invoiceHeadroom <= 0) {
                $results[] = $this->result($index, $item, 'FAILED', 'Your package invoice limit is reached — upgrade to sync this sale.');
                continue;
            }

            // Per-item warnings — cleared each pass so one sale's flags
            // can't bleed into the next item's result.
            $request->attributes->remove('offline_warnings');

            try {
                $response = $this->replay($item);
            } catch (\Throwable $e) {
                report($e);
                $results[] = $this->result($index, $item, 'FAILED', 'Sync failed unexpectedly.');
                continue;
            }

            $data = json_decode($response->getContent(), true) ?: [];
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                // A synced sale consumed one invoice slot.
                if ($type === 'sale' && $invoiceHeadroom !== null) {
                    $invoiceHeadroom--;
                }
                $results[] = $this->result($index, $item, 'SYNCED', null, [
                    'sale_id' => $data['data']['id'] ?? null,
                    'invoice_no' => $data['data']['invoice_no'] ?? null,
                    'warnings' => request()->attributes->get('offline_warnings'),
                    'register' => $data['data'] ?? null,
                    'deduplicated' => $data['deduplicated'] ?? false,
                ]);
            } else {
                $results[] = $this->result($index, $item, 'FAILED', $data['message'] ?? 'Rejected by the server.');
            }
        }

        return response()->json([
            'data' => [
                'results' => $results,
                'synced' => collect($results)->where('status', 'SYNCED')->count(),
                'failed' => collect($results)->where('status', 'FAILED')->count(),
            ],
        ]);
    }

    /**
     * Replay one outbox item through the real controller via an internally
     * constructed request. Envelope fields (provenance) are injected into
     * the payload here — never read from inside the payload itself.
     */
    private function replay(array $item): \Symfony\Component\HttpFoundation\Response
    {
        $payload = $item['payload'];
        // Provenance is server-injected: client-supplied copies inside the
        // payload are discarded.
        unset($payload['offline_ref'], $payload['occurred_at'], $payload['register_id']);
        $payload['offline_ref'] = $item['offline_ref'] ?? null;
        $payload['occurred_at'] = $item['occurred_at'] ?? null;
        $payload['register_id'] = $item['register_id'] ?? null;
        $payload['client_request_id'] = $item['client_request_id'];
        if (array_key_exists('branch_id', $item)) {
            $payload['branch_id'] = $item['branch_id'];
        }

        // The sale's true business date is the cashier's local calendar
        // day at enqueue — a form field the user could edit is weaker
        // evidence, so the envelope wins for both dates.
        if (! empty($item['occurred_local_date']) && $item['type'] === 'sale') {
            $payload['sale_date'] = $item['occurred_local_date'];
            if (isset($payload['payment']) && is_array($payload['payment'])) {
                $payload['payment']['date'] = $item['occurred_local_date'];
            }
        }

        return match ($item['type']) {
            'sale' => $this->replaySale($payload),
            'hold' => app(PosHoldController::class)->store(
                $this->offlineRequest('/api/pos-holds', $payload)
            ),
            'register_open' => app(PosRegisterController::class)->open(
                $this->offlineRequest('/api/pos-registers/open', $payload)
            ),
            'register_close', 'register_movement' => $this->replayRegisterOp($item, $payload),
        };
    }

    /** Sale replay carries the offline_sync attribute that unlocks the
     *  provenance fields inside SaleController::store. */
    private function replaySale(array $payload): \Symfony\Component\HttpFoundation\Response
    {
        $req = $this->offlineRequest('/api/sales', $payload);
        $req->attributes->set('offline_sync', true);

        $response = app(SaleController::class)->store($req);

        // Collect stock warnings the store path attached to this request.
        if (($warnings = $req->attributes->get('offline_warnings')) && ! empty($warnings)) {
            request()->attributes->set('offline_warnings', $warnings);
        }

        return $response;
    }

    /** Register close/movement replay — resolve the register the item was
     *  recorded against (the global scope keeps it inside this company). A
     *  NULL register_id means the register itself was opened offline; the
     *  open replays first (FIFO order) so it exists by now — resolve the
     *  user's active register at this location. */
    private function replayRegisterOp(array $item, array $payload): \Symfony\Component\HttpFoundation\Response
    {
        // Head Office arrives as sentinel 0 → the register's branch_id is NULL.
        $branchId = isset($item['branch_id']) ? (int) $item['branch_id'] : null;
        $register = isset($item['register_id'])
            ? PosRegister::find($item['register_id'])
            : PosRegister::getActiveForUser($branchId ?: null);
        if (! $register) {
            return response()->json(['message' => 'Register not found for this item.'], 422);
        }

        $controller = app(PosRegisterController::class);

        return $item['type'] === 'register_close'
            ? $controller->close($this->offlineRequest("/api/pos-registers/{$register->id}/close", $payload), $register)
            : $controller->addMovement($this->offlineRequest("/api/pos-registers/{$register->id}/movements", $payload), $register);
    }

    /**
     * Fabricated request — same pattern SaleExchangeService uses for its
     * conversions. Session context (company/branch) comes from the syncing
     * user's live session, so every permission and scope inside the replayed
     * controller applies as if they had submitted it themselves.
     */
    private function offlineRequest(string $uri, array $payload): Request
    {
        return Request::create($uri, 'POST', $payload);
    }

    private function result(int $index, array $item, string $status, ?string $error, array $extra = []): array
    {
        return array_filter([
            'index' => $index,
            'type' => $item['type'],
            'client_request_id' => $item['client_request_id'],
            'offline_ref' => $item['offline_ref'] ?? null,
            'status' => $status,
            'error' => $error,
        ] + $extra, fn ($v) => $v !== null);
    }
}
