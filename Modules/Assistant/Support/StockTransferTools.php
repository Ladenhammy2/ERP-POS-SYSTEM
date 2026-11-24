<?php

namespace Modules\Assistant\Support;

use App\Models\Branch;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockTransfer;
use App\Support\BatchExpiryPolicy;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Stock-transfer tools — the full Stock Transfers page, replayed through
 * the real StockTransferController so branch access, FEFO batch
 * allocation, weighted-average-cost blending, stock movements, StateLock
 * races, audit rows and idempotency behave identically to the UI.
 *
 *   DRAFT ──dispatch──▶ IN_TRANSIT ──receive──▶ COMPLETED
 *      │                    │  (partial receive → PARTIALLY_RECEIVED)
 *      └──update/delete     └──cancel (unreceived stock returns to source)
 *
 * Two-sided lifecycle: the source-side user creates and dispatches; a user
 * WITH ACCESS TO THE DESTINATION confirms receipt — the controller refuses
 * the creator receiving their own transfer unless they hold
 * stock_transfer.manage (separation of duties). Every write previews
 * first with a one-time confirm_token; the preview records NOTHING.
 */
trait StockTransferTools
{
    private const STOCK_TRANSFER_TOOLS = [
        // ---- Reads ------------------------------------------------------
        'list_stock_transfers' => [
            'description' => 'List stock transfers with filters — status, source/destination location, dispatch-date range, search (transfer number, reference, carrier, branch, product). Returns transfer number, from→to, dates, totals and status. Requires stock_transfer.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | in transit | partially received | completed | cancelled'],
                'source' => ['type' => 'string', 'description' => 'Source location name/code — "head office" = company-level'],
                'destination' => ['type' => 'string', 'description' => 'Destination location name/code — "head office" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Transfer number, reference no, carrier, branch or product name/SKU'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — dispatch date on/after'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — dispatch date on/before'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'stock_transfer.view',
            'handler' => 't_list_stock_transfers',
        ],
        'get_stock_transfer' => [
            'description' => 'Full detail of ONE stock transfer by number (e.g. STR-2026-00004): source→destination, status, dispatch/receive dates, carrier, reference, notes, creator/receiver, every line with transferred/received qty, batch provenance and FEFO splits. Requires stock_transfer.view.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004" (a unique fragment works)'],
            ],
            'permission' => 'stock_transfer.view',
            'handler' => 't_get_stock_transfer',
        ],
        'stock_transfer_locations' => [
            'description' => 'List the valid source/destination locations for a stock transfer — every branch you can dispatch from plus "Head Office" (company-level) when you have unrestricted access. Call before create_stock_transfer when the user did not name both locations. Requires stock_transfer.create.',
            'parameters' => [],
            'permission' => 'stock_transfer.create',
            'handler' => 't_st_locations',
        ],
        'stock_transfer_availability' => [
            'description' => 'Check product availability and sellable batches AT A SOURCE LOCATION before building a transfer — returns each product with available_qty and its sellable batches (batch number, expiry, qty, unit cost) so you can pick a named batch or let Auto/FEFO allocate. Requires stock_transfer.create.',
            'parameters' => [
                'source' => ['type' => 'string', 'required' => true, 'description' => 'Source location name/code — "head office"/"company" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Product name/SKU/barcode fragment'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Exact product names/SKUs to check (alternative to search)'],
            ],
            'permission' => 'stock_transfer.create',
            'handler' => 't_st_availability',
        ],

        // ---- Writes -------------------------------------------------------
        'create_stock_transfer' => [
            'description' => 'Create a stock transfer — the ENTIRE New Transfer form. source + destination locations are required (names/codes; "head office"/"company" = company-level for either side); status draft (default — stock stays put until dispatch) or dispatched (stock leaves the source immediately). items: each line needs a product (name/SKU) and quantity; optional unit_cost (defaults to the product\'s real WAC/cost basis — overrides need stock_transfer.manage) and optional batch (a source batch NUMBER for batch-tracked stock — omit to let the controller Auto/FEFO-split across sellable lots). Optional header: dispatch_date (default today), carrier_name, reference_no, notes. First call previews the resolved lines with availability and issues a one-time confirm_token — show it, wait for explicit confirmation, then resubmit the SAME arguments plus confirm_token. Requires stock_transfer.create.',
            'parameters' => [
                'source' => ['type' => 'string', 'required' => true, 'description' => 'Source location name/code — the branch the stock leaves; "head office"/"company" = company-level'],
                'destination' => ['type' => 'string', 'required' => true, 'description' => 'Destination location name/code — where the stock is going; "head office"/"company" = company-level'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => 'Lines like [{"product":"PRD-0001","quantity":50,"batch":"BN-123","unit_cost":3.5}] — product = name or SKU; batch = source batch number (optional → Auto/FEFO); unit_cost optional'],
                'status' => ['type' => 'string', 'description' => 'draft (default — no stock moves) | dispatched (deducts source stock now)'],
                'dispatch_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'carrier_name' => ['type' => 'string', 'description' => 'Carrier/driver transporting the goods'],
                'reference_no' => ['type' => 'string', 'description' => 'External reference number'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the transfer is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.create',
            'handler' => 't_create_stock_transfer',
        ],
        'update_stock_transfer' => [
            'description' => 'Edit a draft stock transfer — merges the fields you give over the stored ones: source/destination, dispatch_date, carrier_name, reference_no, notes, status (draft | dispatched — dispatched deducts source stock on save), and items (REPLACES the whole line set when given; omit to keep current lines). Preview → confirm_token → replayed through the same update endpoint as the Edit button. Requires stock_transfer.edit.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004"'],
                'source' => ['type' => 'string', 'description' => 'New source location name/code'],
                'destination' => ['type' => 'string', 'description' => 'New destination location name/code'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Full replacement line set — [{"product":"PRD-0001","quantity":50,"batch":"BN-123","unit_cost":3.5}]. Omit to keep the current lines.'],
                'status' => ['type' => 'string', 'description' => 'draft | dispatched'],
                'dispatch_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'carrier_name' => ['type' => 'string'],
                'reference_no' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.edit',
            'handler' => 't_update_stock_transfer',
        ],
        'dispatch_stock_transfer' => [
            'description' => 'Dispatch a draft stock transfer — moves it to in transit and deducts the quantities from source stock (batches drained per the stored split plan, outgoing transfer movements logged). Preview → confirm_token → replayed through the same endpoint as the Dispatch button. Requires stock_transfer.dispatch.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.dispatch',
            'handler' => 't_dispatch_stock_transfer',
        ],
        'receive_stock_transfer' => [
            'description' => 'Receive an in-transit or partially-received stock transfer at its DESTINATION — lands the goods into destination stock (batches created/topped up, weighted-average cost re-blended, incoming transfer movements logged) and marks the transfer completed when every line is fully received. Call with ONLY the transfer number to receive everything outstanding; pass items to record a partial/damaged receipt. The caller must have access to the DESTINATION location, and the transfer\'s creator cannot confirm receipt without stock_transfer.manage — both enforced server-side. Preview → confirm_token → replayed through the same endpoint as the Receive button. Requires stock_transfer.receive.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004"'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Partial receipt lines — [{"product":"PRD-0001","quantity":40}] or [{"line":12,"quantity":40}] (line = the transfer item id). Omit to receive ALL remaining quantities.'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.receive',
            'handler' => 't_receive_stock_transfer',
        ],
        'cancel_stock_transfer' => [
            'description' => 'Cancel a stock transfer in draft, in-transit or partially-received state — a draft simply voids; an in-transit/partial returns every UNRECEIVED quantity to the source stock and batches (already-received goods stay at the destination). Preview → confirm_token → replayed through the same endpoint as Cancel. Requires stock_transfer.cancel.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.cancel',
            'handler' => 't_cancel_stock_transfer',
        ],
        'delete_stock_transfer' => [
            'description' => 'Permanently delete a draft stock transfer (a dispatched transfer must be cancelled instead — stock already left the source). Preview → confirm_token → replayed through the same endpoint as Delete. Requires stock_transfer.delete.',
            'parameters' => [
                'transfer' => ['type' => 'string', 'required' => true, 'description' => 'Transfer number, e.g. "STR-2026-00004"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_transfer.delete',
            'handler' => 't_delete_stock_transfer',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_stock_transfers(array $a): array
    {
        $params = array_filter([
            'status' => isset($a['status']) ? $this->posCodeList($a['status']) : null,
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        foreach (['source' => 'source_branch_id', 'destination' => 'destination_branch_id'] as $arg => $param) {
            if (($ref = trim((string) ($a[$arg] ?? ''))) !== '') {
                $loc = $this->resolveTransferLocation($ref);
                if (is_array($loc)) {
                    return $loc;
                }
                $params[$param] = $loc;
            }
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->index(Request::create('/api/stock-transfers', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = $body['data'] ?? [];
        if (! $rows) {
            return ['summary' => 'No stock transfers match those filters.'];
        }
        return [
            'summary' => ($body['total'] ?? count($rows)) . ' stock transfer(s) match.',
            'table' => self::tbl(
                [$this->col('number', 'Transfer #'), $this->col('from', 'From'), $this->col('to', 'To'),
                    $this->col('dispatch', 'Dispatch', 'date'), $this->col('received', 'Received', 'date'),
                    $this->col('qty', 'Qty', 'number'), $this->col('value', 'Value', 'currency'),
                    $this->col('status', 'Status'), $this->col('by', 'Added by')],
                collect($rows)->map(fn ($r) => [
                    'number' => $r['transfer_number'],
                    'from' => $r['source_branch']['name'] ?? 'Head Office',
                    'to' => $r['destination_branch']['name'] ?? 'Head Office',
                    'dispatch' => $r['dispatch_date'],
                    'received' => $r['received_date'],
                    'qty' => (float) $r['total_quantity'],
                    'value' => (float) $r['total_value'],
                    'status' => $this->posLabel($r['status']),
                    'by' => $r['creator']['name'] ?? '—',
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_get_stock_transfer(array $a): array
    {
        $ref = trim((string) ($a['transfer'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the transfer number — e.g. transfer="STR-2026-0004".'];
        }
        $transfer = $this->resolveStockTransfer($ref);
        if (! $transfer instanceof StockTransfer) {
            return $this->transferMiss($transfer, $ref);
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->show($transfer->id));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        if (! is_array($d) || empty($d['transfer_number'])) {
            return ['summary' => 'Could not load that transfer.'];
        }
        $from = $d['source_branch']['name'] ?? ($d['source_company']['name'] ?? 'Head Office') . ' (Head Office)';
        $to = $d['destination_branch']['name'] ?? ($d['destination_company']['name'] ?? 'Head Office') . ' (Head Office)';
        $items = collect($d['items'] ?? [])->map(fn ($i) => [
            'product' => ($i['product']['name'] ?? '?') . ' [' . ($i['product']['sku'] ?? '?') . ']',
            'transferred' => (float) $i['quantity_transferred'],
            'received' => (float) ($i['quantity_received'] ?? 0),
            'cost' => (float) $i['unit_cost'],
            'batch' => $i['batch_number'] ?: '—',
            'expiry' => $i['expiry_date'] ?: '—',
            'splits' => count($i['batch_splits'] ?? []),
        ])->all();
        return [
            'summary' => "{$d['transfer_number']} — {$this->posLabel($d['status'])}, {$from} → {$to}, dispatched {$d['dispatch_date']}"
                . ($d['received_date'] ? ", received {$d['received_date']} by " . ($d['receiver']['name'] ?? '—') : '')
                . ', ' . count($items) . ' line(s), ' . (float) $d['total_quantity'] . ' unit(s), value '
                . round((float) $d['total_value'], 4) . ' ' . $this->currency()
                . ($d['carrier_name'] ? ", carrier {$d['carrier_name']}" : '')
                . ($d['reference_no'] ? ", ref {$d['reference_no']}" : '') . '.',
            'data' => $this->posLabelFields(\Illuminate\Support\Arr::only($d, [
                'transfer_number', 'status', 'dispatch_date', 'received_date',
                'carrier_name', 'reference_no', 'notes', 'total_items', 'total_quantity', 'total_value',
            ]), ['status']) + [
                'from' => $from,
                'to' => $to,
                'created_by' => $d['creator']['name'] ?? null,
                'received_by' => $d['receiver']['name'] ?? null,
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('transferred', 'Transferred', 'number'),
                    $this->col('received', 'Received', 'number'), $this->col('cost', 'Unit cost', 'currency'),
                    $this->col('batch', 'Batch'), $this->col('expiry', 'Expiry', 'date'), $this->col('splits', 'Lots', 'number')],
                $items
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_st_locations(array $a): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->getBranches());
        if (is_array($res)) {
            return $res;
        }
        $rows = $res->getData(true)['data'] ?? [];
        if (! $rows) {
            return ['summary' => 'No transfer locations available — you may not have any active branches.'];
        }
        return [
            'summary' => count($rows) . ' location(s) can be used as transfer source/destination. '
                . '"Head Office" (company-level stock) appears only for unrestricted users.',
            'table' => self::tbl(
                [$this->col('name', 'Location'), $this->col('code', 'Code'), $this->col('type', 'Type')],
                collect($rows)->map(fn ($r) => [
                    'name' => $r['name'],
                    'code' => $r['code'] ?? '—',
                    'type' => $r['type'] === 'company' ? 'Company level' : 'Branch',
                ])->all()
            ),
        ];
    }

    private function t_st_availability(array $a): array
    {
        $sourceRef = trim((string) ($a['source'] ?? ''));
        if ($sourceRef === '') {
            return ['summary' => 'Give me the source location — e.g. source="Main Branch" or "head office".'];
        }
        $sourceId = $this->resolveTransferLocation($sourceRef);
        if (is_array($sourceId)) {
            return $sourceId;
        }
        $search = trim((string) ($a['search'] ?? ''));
        $productIds = [];
        foreach ((array) ($a['products'] ?? []) as $ref) {
            $p = $this->resolveProduct((string) $ref);
            if ($p instanceof Product) {
                $productIds[] = $p->id;
            }
        }
        if ($search === '' && ! $productIds) {
            return ['summary' => 'Tell me which products to check — a name/SKU fragment in "search", or exact names/SKUs in "products".'];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->searchProducts(Request::create('/api/stock-transfers/search-products', 'GET', array_filter([
                'source_branch_id' => $sourceId,
                'search' => $search !== '' ? $search : null,
                'product_ids' => $productIds ?: null,
            ], fn ($v) => $v !== null))));
        if (is_array($res)) {
            return $res;
        }
        $rows = $res->getData(true)['data'] ?? [];
        if (! $rows) {
            return ['summary' => 'No products matched at that location.'];
        }
        return [
            'summary' => count($rows) . ' product(s) at ' . $this->locationName($sourceId) . ' — available qty and sellable batches below. '
                . 'Pick a batch number to ship a specific lot, or omit "batch" for Auto/FEFO allocation.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('available', 'Available', 'number'),
                    $this->col('cost', 'Cost', 'currency'), $this->col('tracked', 'Batch-tracked'),
                    $this->col('batches', 'Sellable batches')],
                collect($rows)->map(fn ($r) => [
                    'product' => $r['name'] . ' [' . $r['sku'] . ']',
                    'available' => (float) $r['available_qty'],
                    'cost' => (float) $r['cost_price'],
                    'tracked' => ($r['lot_batch_tracking'] || $r['expiry_tracking']) ? 'yes' : 'no',
                    'batches' => collect($r['batches'] ?? [])->isEmpty()
                        ? '—'
                        : collect($r['batches'])->map(fn ($b) => "{$b['batch_number']} ×{$b['current_quantity']}"
                            . ($b['expiry_date'] ? " (exp {$b['expiry_date']})" : ''))->implode('; '),
                ])->all()
            ),
        ];
    }

    // =====================================================================
    // Create / update
    // =====================================================================

    private function t_create_stock_transfer(array $a, $user): array
    {
        $srcRef = trim((string) ($a['source'] ?? ''));
        $dstRef = trim((string) ($a['destination'] ?? ''));
        if ($srcRef === '' || $dstRef === '') {
            return ['summary' => 'I need both ends — e.g. source="Main Branch", destination="Downtown" ("head office"/"company" = company-level stock). stock_transfer_locations lists the options.'];
        }
        $sourceId = $this->resolveTransferLocation($srcRef);
        if (is_array($sourceId)) {
            return ['summary' => str_replace('{side}', 'source', $sourceId['summary'])];
        }
        $destId = $this->resolveTransferLocation($dstRef);
        if (is_array($destId)) {
            return ['summary' => str_replace('{side}', 'destination', $destId['summary'])];
        }
        if ($sourceId === $destId) {
            return ['summary' => 'Source and destination are the same location — a transfer needs two different locations.'];
        }
        // The controller refuses company-level sources for restricted users —
        // surface that as guidance instead of a raw 403 on confirm.
        if ($sourceId === 0 && BranchScope::accessibleIds() !== null) {
            return ['summary' => 'You can only dispatch stock out of your own branch(es) — company-level ("head office") transfers need an unrestricted user. Pick one of your branches as the source.'];
        }

        $items = $a['items'] ?? [];
        if (is_string($items)) {
            $items = json_decode($items, true) ?? [];
        }
        if (! is_array($items) || $items === []) {
            return ['summary' => 'Tell me the lines — e.g. items=[{"product":"PRD-0001","quantity":50}].'];
        }
        if (count($items) > 100) {
            return ['summary' => 'That is over 100 lines — split it into several transfers.'];
        }
        [$lines, $lineError] = $this->resolveTransferLines($items, $sourceId);
        if ($lineError) {
            return $lineError;
        }

        $status = in_array(mb_strtolower(trim((string) ($a['status'] ?? 'draft'))), ['dispatched', 'in_transit', 'in-transit', 'send'], true)
            ? 'IN_TRANSIT' : 'DRAFT';
        $dispatchDate = trim((string) ($a['dispatch_date'] ?? '')) ?: now()->toDateString();

        // Same availability gate the form enforces at save — refuse at preview.
        $short = $this->transferAvailabilityShortfall($lines, $sourceId);
        if ($short) {
            return ['summary' => "Cannot build this transfer — insufficient stock at {$this->locationName($sourceId)}: "
                . implode('; ', $short) . '. Reduce quantities or pick different lines.'];
        }

        $reqHash = md5($user->id . '|st|' . $sourceId . '|' . $destId . '|' . json_encode($lines) . '|' . $dispatchDate . '|' . $status
            . '|' . ($a['carrier_name'] ?? '') . '|' . ($a['reference_no'] ?? '') . '|' . ($a['notes'] ?? ''));
        $payload = [
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-st-' . $reqHash,
            'source_branch_id' => $sourceId,
            'destination_branch_id' => $destId,
            'dispatch_date' => $dispatchDate,
            'carrier_name' => $a['carrier_name'] ?? null,
            'reference_no' => $a['reference_no'] ?? null,
            'notes' => $a['notes'] ?? null,
            'status' => $status,
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, ['_product']), $lines),
        ];

        $scope = 'st-create:' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        $from = $this->locationName($sourceId);
        $to = $this->locationName($destId);
        if (! self::confirmTokenValid($a, 'create_stock_transfer', $scope, $user)) {
            $effect = $status === 'IN_TRANSIT'
                ? 'It lands in transit — source stock is deducted immediately (a destination-side user then confirms receipt with receive_stock_transfer).'
                : 'It lands as a draft — no stock moves until dispatch_stock_transfer sends it.';
            return [
                'summary' => "PREVIEW ONLY — nothing created yet: {$this->posLabel($status)} stock transfer {$from} → {$to}, "
                    . count($lines) . ' line(s), ' . array_sum(array_column($lines, 'quantity')) . ' unit(s), dispatch date {$dispatchDate}'
                    . ($payload['carrier_name'] ? ", carrier {$payload['carrier_name']}" : '')
                    . ". {$effect} Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'from' => $from, 'to' => $to, 'status' => $this->posLabel($status),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'create_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                        $this->col('cost', 'Unit cost', 'currency'), $this->col('batch', 'Batch')],
                    array_map(fn ($l) => [
                        'product' => "{$l['_product']->name} [{$l['_product']->sku}]",
                        'qty' => $l['quantity'],
                        'cost' => $l['unit_cost'],
                        'batch' => $l['source_batch_id']
                            ? (ProductBatch::find($l['source_batch_id'])?->batch_number ?? 'named lot')
                            : (($l['_product']->lot_batch_tracking || $l['_product']->expiry_tracking) ? 'Auto (FEFO)' : '—'),
                    ], $lines)
                ),
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->store(Request::create('/api/stock-transfers', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $replayed = ! empty($body['replayed']);
        $number = $d['transfer_number'] ?? '?';
        return [
            'summary' => ($replayed ? "Already existed — {$number} was created by an earlier identical request (no duplicate). " : '')
                . "Stock transfer {$number} created ({$this->posLabel($d['status'])}): {$from} → {$to}, "
                . count($d['items'] ?? $lines) . ' line(s), ' . (float) ($d['total_quantity'] ?? 0) . ' unit(s), value '
                . round((float) ($d['total_value'] ?? 0), 4) . ' ' . $this->currency() . '. '
                . (($d['status'] ?? '') === 'IN_TRANSIT'
                    ? 'Stock is in transit — a user at the destination confirms receipt with receive_stock_transfer.'
                    : 'It is a draft — dispatch_stock_transfer sends it when ready.'),
            'data' => [
                'transfer_number' => $number,
                'status' => $this->posLabel($d['status'] ?? ''),
                'total_quantity' => $d['total_quantity'] ?? null,
                'total_value' => $d['total_value'] ?? null,
                'replayed' => $replayed,
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_update_stock_transfer(array $a, $user): array
    {
        $ref = trim((string) ($a['transfer'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the transfer to edit — e.g. transfer="STR-2026-0004".'];
        }
        $transfer = $this->resolveStockTransfer($ref);
        if (! $transfer instanceof StockTransfer) {
            return $this->transferMiss($transfer, $ref);
        }
        if ($transfer->status !== 'DRAFT') {
            return ['summary' => "{$transfer->transfer_number} is {$this->posLabel($transfer->status)} — only draft transfers can be edited"
                . ($transfer->status === 'IN_TRANSIT' || $transfer->status === 'PARTIALLY_RECEIVED'
                    ? ' (cancel it and create a new one)' : '') . '.'];
        }

        $changes = [];
        $sourceId = $transfer->source_branch_id ?? 0;
        if (($ref2 = trim((string) ($a['source'] ?? ''))) !== '') {
            $sourceId = $this->resolveTransferLocation($ref2);
            if (is_array($sourceId)) {
                return ['summary' => str_replace('{side}', 'source', $sourceId['summary'])];
            }
            if ($sourceId !== (int) ($transfer->source_branch_id ?? 0)) {
                $changes[] = 'source → ' . $this->locationName($sourceId);
            }
        }
        $destId = $transfer->destination_branch_id ?? 0;
        if (($ref2 = trim((string) ($a['destination'] ?? ''))) !== '') {
            $destId = $this->resolveTransferLocation($ref2);
            if (is_array($destId)) {
                return ['summary' => str_replace('{side}', 'destination', $destId['summary'])];
            }
            if ($destId !== (int) ($transfer->destination_branch_id ?? 0)) {
                $changes[] = 'destination → ' . $this->locationName($destId);
            }
        }
        if ($sourceId === $destId) {
            return ['summary' => 'Source and destination are the same location — a transfer needs two different locations.'];
        }
        if ($sourceId === 0 && BranchScope::accessibleIds() !== null) {
            return ['summary' => 'You can only dispatch stock out of your own branch(es) — company-level sources need an unrestricted user.'];
        }

        $transfer->loadMissing('items.product');
        if (isset($a['items'])) {
            $items = is_string($a['items']) ? (json_decode($a['items'], true) ?? []) : $a['items'];
            if (! is_array($items) || $items === []) {
                return ['summary' => 'items must list the lines to keep — it replaces the whole set.'];
            }
            if (count($items) > 100) {
                return ['summary' => 'That is over 100 lines — split it.'];
            }
            [$lines, $lineError] = $this->resolveTransferLines($items, $sourceId);
            if ($lineError) {
                return $lineError;
            }
            $oldSig = $transfer->items->map(fn ($i) => "{$i->product_id}:{$i->quantity_transferred}")->sort()->implode('|');
            $newSig = collect($lines)->map(fn ($l) => "{$l['product_id']}:{$l['quantity']}")->sort()->implode('|');
            if ($oldSig !== $newSig) {
                $changes[] = 'line items (' . $transfer->items->count() . ' → ' . count($lines) . ')';
            }
        } else {
            $lines = $transfer->items->map(fn ($i) => [
                '_product' => $i->product,
                'product_id' => $i->product_id,
                'source_batch_id' => $i->source_batch_id,
                'quantity' => (float) $i->quantity_transferred,
                'unit_cost' => (float) $i->unit_cost,
                'batch_number' => $i->batch_number,
                'mfg_date' => $i->mfg_date?->toDateString(),
                'expiry_date' => $i->expiry_date?->toDateString(),
            ])->all();
        }

        $status = in_array(mb_strtolower(trim((string) ($a['status'] ?? ''))), ['dispatched', 'in_transit', 'in-transit', 'send'], true)
            ? 'IN_TRANSIT' : 'DRAFT';
        if (isset($a['status']) && $status !== $transfer->status) {
            $changes[] = "status {$this->posLabel($transfer->status)} → {$this->posLabel($status)} (stock will leave the source on save)";
        }

        $merged = function (string $key, $current) use ($a, &$changes) {
            if (! array_key_exists($key, $a)) {
                return $current;
            }
            $v = $a[$key];
            if (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)) {
                $v = null;
            }
            if ((string) $v !== (string) $current) {
                $changes[] = $key;
            }
            return $v;
        };
        $dispatchDate = $merged('dispatch_date', $transfer->dispatch_date?->toDateString()) ?: now()->toDateString();
        $carrier = $merged('carrier_name', $transfer->carrier_name);
        $reference = $merged('reference_no', $transfer->reference_no);
        $notes = $merged('notes', $transfer->notes);

        // Pre-check availability the way save will — an updated line set can
        // move the source, so re-validate against the resolved source.
        $short = $this->transferAvailabilityShortfall($lines, $sourceId);
        if ($short) {
            return ['summary' => "Cannot apply this edit — insufficient stock at {$this->locationName($sourceId)}: "
                . implode('; ', $short) . '.'];
        }

        if (! $changes) {
            return ['summary' => "Nothing to change on {$transfer->transfer_number} — the values you gave match what is already stored."];
        }

        $payload = [
            'source_branch_id' => $sourceId,
            'destination_branch_id' => $destId,
            'dispatch_date' => $dispatchDate,
            'carrier_name' => $carrier,
            'reference_no' => $reference,
            'notes' => $notes,
            'status' => $status,
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, ['_product']), $lines),
        ];

        $scope = 'st-update:' . $transfer->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_stock_transfer', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$transfer->transfer_number}: " . implode(', ', $changes)
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'transfer_number' => $transfer->transfer_number,
                    'changes' => $changes,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'update_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                        $this->col('cost', 'Unit cost', 'currency'), $this->col('batch', 'Batch')],
                    array_map(fn ($l) => [
                        'product' => ($l['_product']->name ?? '?') . ' [' . ($l['_product']->sku ?? '?') . ']',
                        'qty' => $l['quantity'],
                        'cost' => $l['unit_cost'],
                        'batch' => $l['source_batch_id']
                            ? (ProductBatch::find($l['source_batch_id'])?->batch_number ?? ($l['batch_number'] ?? 'named lot'))
                            : ((($l['_product']->lot_batch_tracking ?? false) || ($l['_product']->expiry_tracking ?? false)) ? 'Auto (FEFO)' : '—'),
                    ], $lines)
                ),
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->update(Request::create("/api/stock-transfers/{$transfer->id}", 'PUT', $payload), $transfer));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "{$transfer->transfer_number} updated — " . implode(', ', $changes)
                . ". Status is now {$this->posLabel($d['status'])}"
                . (($d['status'] ?? '') === 'IN_TRANSIT' ? ' — stock has left the source and awaits receipt at the destination.' : '.'),
            'data' => ['transfer_number' => $d['transfer_number'] ?? $transfer->transfer_number, 'status' => $this->posLabel($d['status'] ?? '')],
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    // =====================================================================
    // Dispatch / receive / cancel / delete
    // =====================================================================

    private function t_dispatch_stock_transfer(array $a, $user): array
    {
        $transfer = $this->resolveActionTransfer($a);
        if (is_array($transfer)) {
            return $transfer;
        }
        if ($transfer->status !== 'DRAFT') {
            return ['summary' => "{$transfer->transfer_number} is {$this->posLabel($transfer->status)} — only draft transfers can be dispatched."];
        }
        $transfer->loadMissing('items.product');
        $scope = 'st-dispatch:' . $transfer->id . ':' . $transfer->updated_at;
        if (! self::confirmTokenValid($a, 'dispatch_stock_transfer', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing dispatched yet: {$transfer->transfer_number} ("
                    . $this->locationName($transfer->source_branch_id ?? 0) . ' → '
                    . $this->locationName($transfer->destination_branch_id ?? 0) . ', '
                    . $transfer->items->count() . ' line(s), ' . (float) $transfer->total_quantity . ' unit(s))'
                    . ' will go in transit and the stock will be deducted from the source now. '
                    . 'A user at the destination then confirms receipt. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'transfer_number' => $transfer->transfer_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'dispatch_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->dispatch($transfer));
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => "{$transfer->transfer_number} dispatched — in transit, stock has left "
                . $this->locationName($transfer->source_branch_id ?? 0)
                . ". A user with access to " . $this->locationName($transfer->destination_branch_id ?? 0)
                . " now confirms receipt with receive_stock_transfer.",
            'data' => ['transfer_number' => $transfer->transfer_number, 'status' => 'in transit'],
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_receive_stock_transfer(array $a, $user): array
    {
        $transfer = $this->resolveActionTransfer($a);
        if (is_array($transfer)) {
            return $transfer;
        }
        if (! in_array($transfer->status, ['IN_TRANSIT', 'PARTIALLY_RECEIVED'], true)) {
            return ['summary' => $transfer->status === 'DRAFT'
                ? "{$transfer->transfer_number} is still a draft — it must be dispatched first (dispatch_stock_transfer), then received."
                : "{$transfer->transfer_number} is {$this->posLabel($transfer->status)} — nothing left to receive."];
        }

        // Same gates the endpoint enforces — surface them BEFORE a token is
        // issued so a doomed write never reaches confirmation.
        $destId = $transfer->destination_branch_id ?? 0;
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null) {
            if ($destId === 0) {
                return ['summary' => "{$transfer->transfer_number} is addressed to Head Office (company-level) — only an unrestricted user can confirm that receipt."];
            }
            if (! in_array($destId, $accessible, true)) {
                return ['summary' => "{$transfer->transfer_number} is addressed to {$this->locationName($destId)} — you do not have access to that location. The receiving confirmation must come from a user at the destination."];
            }
        }
        if ((int) $transfer->created_by === (int) $user->id && ! $user->hasPermission('stock_transfer.manage')) {
            return ['summary' => "You created {$transfer->transfer_number} — the person who sends stock cannot confirm it arrived (separation of duties). A different user at "
                . $this->locationName($destId) . ' must run receive_stock_transfer, or you need stock_transfer.manage.'];
        }

        $transfer->loadMissing('items.product');
        $lines = [];
        $unresolved = [];
        $rawItems = $a['items'] ?? null;
        if (is_string($rawItems)) {
            $rawItems = json_decode($rawItems, true) ?? null;
        }
        if ($rawItems === null) {
            foreach ($transfer->items as $line) {
                $remaining = (float) $line->quantity_transferred - (float) ($line->quantity_received ?? 0);
                if ($remaining > 0.0001) {
                    $lines[] = ['_line' => $line, 'id' => $line->id, 'quantity_received' => $remaining];
                }
            }
            if (! $lines) {
                return ['summary' => "Every line on {$transfer->transfer_number} is already fully received."];
            }
        } else {
            foreach (array_values((array) $rawItems) as $i => $raw) {
                $raw = is_array($raw) ? $raw : [];
                $label = trim((string) ($raw['line'] ?? $raw['product'] ?? $raw['name'] ?? $raw['sku'] ?? $raw['id'] ?? ''));
                $line = null;
                if (is_numeric($label) && ($cand = $transfer->items->firstWhere('id', (int) $label))) {
                    $line = $cand;
                } elseif ($label !== '') {
                    $candidates = $transfer->items->filter(fn ($ti) => $ti->product
                        && (mb_strtolower((string) $ti->product->sku) === mb_strtolower($label)
                            || mb_strtolower((string) ($ti->product->barcode ?? '')) === mb_strtolower($label)
                            || mb_stripos($ti->product->name, $label) !== false));
                    if ($candidates->count() === 1) {
                        $line = $candidates->first();
                    } elseif ($candidates->count() > 1) {
                        $unresolved[] = "'{$label}' matches several lines — give the line id from get_stock_transfer";
                        continue;
                    }
                }
                if (! $line) {
                    $unresolved[] = 'line ' . ($i + 1) . " ('{$label}' is not a line on {$transfer->transfer_number})";
                    continue;
                }
                $qty = (float) ($raw['quantity'] ?? $raw['quantity_received'] ?? $raw['qty'] ?? -1);
                $remaining = (float) $line->quantity_transferred - (float) ($line->quantity_received ?? 0);
                if ($qty < 0) {
                    $unresolved[] = "'{$line->product?->name}' (quantity must be zero or positive — 0 records a short/damaged receipt)";
                } elseif ($qty > $remaining + 0.0001) {
                    $unresolved[] = "'{$line->product?->name}' — receiving {$qty} but only {$remaining} outstanding";
                } else {
                    $lines[] = ['_line' => $line, 'id' => $line->id, 'quantity_received' => $qty];
                }
            }
        }
        if ($unresolved) {
            return ['summary' => 'Could not resolve: ' . implode('; ', $unresolved) . '.'];
        }
        if (! $lines) {
            return ['summary' => 'Nothing to receive — every listed line quantity was zero.'];
        }

        $payload = ['items' => array_map(fn ($l) => ['id' => $l['id'], 'quantity_received' => $l['quantity_received']], $lines)];
        $scope = 'st-receive:' . $transfer->id . ':' . md5(json_encode($payload) . '|' . $transfer->updated_at);
        if (! self::confirmTokenValid($a, 'receive_stock_transfer', $scope, $user)) {
            $totalIn = array_sum(array_column($lines, 'quantity_received'));
            $fullAfter = $transfer->items->every(fn ($i) =>
                (float) ($i->quantity_received ?? 0)
                + (float) (collect($lines)->firstWhere('id', $i->id)['quantity_received'] ?? 0)
                >= (float) $i->quantity_transferred - 0.0001);
            return [
                'summary' => "PREVIEW ONLY — nothing received yet: {$transfer->transfer_number} into "
                    . $this->locationName($destId) . ' — receiving ' . $totalIn . ' unit(s) across ' . count($lines)
                    . ' line(s)' . ($fullAfter ? ' — this completes the transfer' : ' (partial — it stays partially received and can be received again)')
                    . '. Stock lands at the destination and weighted-average cost re-blends. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'transfer_number' => $transfer->transfer_number,
                    'receiving_units' => $totalIn,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'receive_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('transferred', 'Transferred', 'number'),
                        $this->col('already', 'Already in', 'number'), $this->col('now', 'Receiving now', 'number'),
                        $this->col('after', 'Remaining after', 'number')],
                    array_map(fn ($l) => [
                        'product' => ($l['_line']->product->name ?? '?') . ' [' . ($l['_line']->product->sku ?? '?') . ']',
                        'transferred' => (float) $l['_line']->quantity_transferred,
                        'already' => (float) ($l['_line']->quantity_received ?? 0),
                        'now' => $l['quantity_received'],
                        'after' => round((float) $l['_line']->quantity_transferred - (float) ($l['_line']->quantity_received ?? 0) - $l['quantity_received'], 4),
                    ], $lines)
                ),
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->receive(Request::create("/api/stock-transfers/{$transfer->id}/receive", 'POST', $payload), $transfer->id));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $status = $d['status'] ?? '?';
        return [
            'summary' => $status === 'COMPLETED'
                ? "{$transfer->transfer_number} fully received and completed — stock is now on the shelf at "
                    . $this->locationName($destId) . ', batches landed and cost re-blended.'
                : "{$transfer->transfer_number} partially received — the received units are on the shelf at "
                    . $this->locationName($destId) . '; the remainder can be received later with the same call.',
            'data' => ['transfer_number' => $transfer->transfer_number, 'status' => $this->posLabel($status)],
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_cancel_stock_transfer(array $a, $user): array
    {
        $transfer = $this->resolveActionTransfer($a);
        if (is_array($transfer)) {
            return $transfer;
        }
        if (! in_array($transfer->status, ['DRAFT', 'IN_TRANSIT', 'PARTIALLY_RECEIVED'], true)) {
            return ['summary' => "{$transfer->transfer_number} is {$this->posLabel($transfer->status)} — it cannot be cancelled."];
        }
        $transfer->loadMissing('items');
        $unreceived = $transfer->items->sum(fn ($i) => (float) $i->quantity_transferred - (float) ($i->quantity_received ?? 0));
        $effect = $transfer->status === 'DRAFT'
            ? 'No stock moved — it simply voids.'
            : 'The UNRECEIVED ' . $unreceived . ' unit(s) return to source stock; anything already received stays at the destination.';
        $scope = 'st-cancel:' . $transfer->id . ':' . $transfer->updated_at;
        if (! self::confirmTokenValid($a, 'cancel_stock_transfer', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing cancelled yet: {$transfer->transfer_number} ({$this->posLabel($transfer->status)}, "
                    . $this->locationName($transfer->source_branch_id ?? 0) . ' → '
                    . $this->locationName($transfer->destination_branch_id ?? 0) . "). {$effect} "
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'transfer_number' => $transfer->transfer_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'cancel_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->cancel($transfer));
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => "{$transfer->transfer_number} cancelled. {$effect}",
            'data' => ['transfer_number' => $transfer->transfer_number, 'status' => 'cancelled'],
            'action' => ['type' => 'navigate', 'key' => 'pos.stock_transfer', 'label' => 'Open Stock Transfers'],
        ];
    }

    private function t_delete_stock_transfer(array $a, $user): array
    {
        $transfer = $this->resolveActionTransfer($a);
        if (is_array($transfer)) {
            return $transfer;
        }
        if ($transfer->status !== 'DRAFT') {
            return ['summary' => "{$transfer->transfer_number} is {$this->posLabel($transfer->status)} — only draft transfers can be deleted; cancel a dispatched one instead (stock already left the source)."];
        }
        $scope = 'st-delete:' . $transfer->id . ':' . $transfer->updated_at;
        if (! self::confirmTokenValid($a, 'delete_stock_transfer', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: permanently delete {$transfer->transfer_number} ("
                    . $this->locationName($transfer->source_branch_id ?? 0) . ' → '
                    . $this->locationName($transfer->destination_branch_id ?? 0) . ', '
                    . (float) $transfer->total_quantity . ' unit(s)). The draft is removed and its record stays in the audit trail. '
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'transfer_number' => $transfer->transfer_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stockTransferPending($user, 'delete_stock_transfer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockTransferController::class)
            ->destroy($transfer));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Draft transfer {$transfer->transfer_number} deleted."];
    }

    // =====================================================================
    // Resolvers & pending-confirmation
    // =====================================================================

    /**
     * Transfer by exact number → unique fragment. Resolved WITHOUT the
     * branch scope (receiving-side users must see transfers addressed to
     * them) but the controller's "touches an accessible location" rule is
     * re-applied — a transfer between two foreign locations stays invisible.
     */
    private function resolveStockTransfer(string $ref): StockTransfer|\Illuminate\Support\Collection|null
    {
        $base = fn () => StockTransfer::withoutGlobalScope('branch');
        $exact = $base()->whereRaw('LOWER(transfer_number) = ?', [mb_strtolower($ref)])->first();
        $found = $exact ?? $base()->where('transfer_number', 'like', "%{$ref}%")->orderByDesc('created_at')->limit(8)->get();
        if ($found instanceof StockTransfer) {
            $candidates = collect([$found]);
        } else {
            if ($found->isEmpty()) {
                return null;
            }
            $candidates = $found;
        }
        $accessible = BranchScope::accessibleIds();
        $visible = $accessible === null
            ? $candidates
            : $candidates->filter(fn ($t) => in_array($t->branch_id, $accessible)
                || in_array($t->source_branch_id, $accessible)
                || in_array($t->destination_branch_id, $accessible));
        return match (true) {
            $visible->isEmpty() => null,
            $visible->count() === 1 => $visible->first(),
            default => $visible->values(),
        };
    }

    /** Common resolve+miss for the action tools (dispatch/receive/cancel/delete/update). */
    private function resolveActionTransfer(array $a): StockTransfer|array
    {
        $ref = trim((string) ($a['transfer'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the transfer number — e.g. transfer="STR-2026-0004".'];
        }
        $transfer = $this->resolveStockTransfer($ref);
        if (! $transfer instanceof StockTransfer) {
            return $this->transferMiss($transfer, $ref);
        }
        return $transfer;
    }

    private function transferMiss($hit, string $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several transfers match '{$ref}': " . $hit->map(fn ($t) => "{$t->transfer_number} ({$t->status})")->implode(', ') . ' — which one?'];
        }
        return ['summary' => "No stock transfer matching '{$ref}' visible to you."];
    }

    /**
     * Location ref → location id: 'head office'/'company' → 0 (company-level),
     * else an active branch name/code match. Returns an error array on miss.
     */
    private function resolveTransferLocation(string $ref): int|array
    {
        if (in_array(mb_strtolower(trim($ref)), self::COMPANY_LEVEL_BRANCH_REFS, true)) {
            return 0;
        }
        $branches = Branch::query()->where('is_active', true)
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))
            ->orderBy('name')->get();
        if ($branches->isEmpty()) {
            return ['summary' => "No active location matching '{$ref}' — the {side} must be one of your branches or \"head office\" (company-level). stock_transfer_locations lists them."];
        }
        if ($branches->count() > 1) {
            return ['summary' => "Several locations match '{$ref}': " . $branches->map(fn ($b) => $b->name)->implode(', ') . ' — which {side}?'];
        }
        return (int) $branches->first()->id;
    }

    private function locationName(int $locationId): string
    {
        if ($locationId === 0) {
            $name = \App\Models\Company::find((int) session('current_company_id'))?->name;
            return $name ? "{$name} (Head Office)" : 'Head Office';
        }
        return Branch::find($locationId)?->name ?? "branch #{$locationId}";
    }

    /**
     * Resolve described lines into the controller's item shape. 'batch' is a
     * source-side batch NUMBER — resolved to source_batch_id against sellable
     * stock at the source; omit it for Auto/FEFO allocation by the controller.
     * unit_cost defaults to the product's real basis (the controller pins the
     * authoritative cost anyway unless the actor holds stock_transfer.manage).
     */
    private function resolveTransferLines(array $items, int $sourceLocationId): array
    {
        $lines = [];
        $unresolved = [];
        foreach (array_values($items) as $i => $line) {
            $line = is_array($line) ? $line : [];
            $label = trim((string) ($line['product'] ?? $line['name'] ?? $line['sku'] ?? ''));
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? 0);
            if ($label === '') {
                $unresolved[] = 'line ' . ($i + 1) . ' (missing the product name or SKU)';
                continue;
            }
            if ($qty <= 0) {
                $unresolved[] = "'{$label}' (needs a positive quantity)";
                continue;
            }
            $product = $this->resolveProduct($label);
            if (! $product) {
                $unresolved[] = "'{$label}' (no active product matches)";
                continue;
            }
            if ($product instanceof \Illuminate\Support\Collection) {
                $unresolved[] = "'{$label}' is ambiguous — matches: " . $product->map(fn ($p) => "{$p->name} [{$p->sku}]")->implode(', ');
                continue;
            }

            $batchId = null;
            $batchRef = trim((string) ($line['batch'] ?? $line['batch_number'] ?? $line['source_batch'] ?? ''));
            if ($batchRef !== '') {
                $bq = ProductBatch::where('product_id', $product->id)
                    ->where('batch_number', 'like', "%{$batchRef}%")
                    ->where('current_quantity', '>', 0);
                $sourceLocationId === 0
                    ? $bq->whereNull('branch_id')
                    : $bq->where('branch_id', $sourceLocationId);
                $matches = $bq->orderBy('expiry_date')->limit(4)->get();
                if ($matches->isEmpty()) {
                    $unresolved[] = "'{$label}' — no batch matching '{$batchRef}' with stock at {$this->locationName($sourceLocationId)}";
                    continue;
                }
                if ($matches->count() > 1) {
                    $unresolved[] = "'{$label}' — several batches match '{$batchRef}': " . $matches->map(fn ($b) => $b->batch_number)->implode(', ') . ' — which one?';
                    continue;
                }
                $batch = $matches->first();
                if (BatchExpiryPolicy::isExpired($batch)) {
                    $unresolved[] = "'{$label}' — batch {$batch->batch_number} is expired and cannot be transferred";
                    continue;
                }
                $batchId = (int) $batch->id;
            }

            $cost = isset($line['unit_cost']) && is_numeric($line['unit_cost'])
                ? max(0.0, (float) $line['unit_cost'])
                : (float) ($product->cost_price ?? 0);

            $lines[] = [
                '_product' => $product,
                'product_id' => $product->id,
                'source_batch_id' => $batchId,
                'quantity' => $qty,
                'unit_cost' => $cost,
                'batch_number' => $batchRef !== '' ? ($matches->first()->batch_number ?? null) : null,
                'mfg_date' => null,
                'expiry_date' => null,
            ];
        }
        if ($unresolved) {
            return [[], ['summary' => 'Could not resolve: ' . implode('; ', $unresolved) . '. Nothing was saved — re-check the names and try again.']];
        }
        return [$lines, null];
    }

    /** Mirror the save-time availability check so a doomed write never previews a token. */
    private function transferAvailabilityShortfall(array $lines, int $sourceLocationId): array
    {
        $short = [];
        foreach ($lines as $l) {
            $product = $l['_product'];
            if (! $product || ! $product->track_stock) {
                continue;
            }
            if (! empty($l['source_batch_id'])) {
                $batch = ProductBatch::find($l['source_batch_id']);
                if (! $batch || (float) $batch->current_quantity < (float) $l['quantity']) {
                    $short[] = "{$product->name} [{$product->sku}] — needs {$l['quantity']}, batch has " . ($batch?->current_quantity ?? 0);
                }
                continue;
            }
            $available = (float) MasterProductStock::getOrCreateForLocation(
                $product->id, $sourceLocationId, (int) session('current_company_id')
            )->available_quantity;
            if ($available < (float) $l['quantity']) {
                $short[] = "{$product->name} [{$product->sku}] — needs {$l['quantity']}, only {$available} available";
            }
        }
        return $short;
    }

    /** Cache a pending write so the confirmation token survives tool-budget trimming on "yes". */
    private function stockTransferPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-st-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingStockTransferConfirmation($user): ?array
    {
        $pending = Cache::get('assist-st-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
