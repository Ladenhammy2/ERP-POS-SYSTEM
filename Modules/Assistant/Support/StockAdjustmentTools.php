<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockAdjustmentHeader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Stock adjustments — the assistant can work the entire Stock Adjustments
 * page: list/detail reads, a per-product stock + batch lookup (what the
 * form's product picker shows), create (draft OR post-on-create), edit,
 * post, cancel, delete — plus the summary/by-reason analytics behind the
 * Adjustment Reports page.
 *
 * Lifecycle (mirrors the controller exactly):
 *   draft → post() → POSTED (stock moves + accounting journal)
 *   draft → cancel() → CANCELLED | delete() → recycle bin
 *   POSTED is immutable — the correction path is a NEW compensating
 *   adjustment, never an edit.
 *
 * Every write previews first with a one-time confirm_token; the confirmed
 * call replays the REAL StockAdjustmentController so stock, batches,
 * movements, journal and audit all land identically to the page.
 */
trait StockAdjustmentTools
{
    /** Line-level preview rows — set by resolveAdjustmentLines, read by adjustmentPreview. */
    private array $adjustmentPreviewRows = [];

    /** The controller's reason whitelist + friendly aliases the model may produce. */
    private const ADJUSTMENT_REASONS = [
        'damaged' => 'DAMAGED', 'broken' => 'DAMAGED', 'spoiled' => 'DAMAGED',
        'expired' => 'EXPIRED', 'expiry' => 'EXPIRED', 'out_of_date' => 'EXPIRED',
        'found' => 'FOUND', 'extra' => 'FOUND', 'surplus' => 'FOUND',
        'shrinkage' => 'SHRINKAGE', 'lost' => 'SHRINKAGE', 'stolen' => 'SHRINKAGE',
        'theft' => 'SHRINKAGE', 'missing' => 'SHRINKAGE',
        'internal_use' => 'INTERNAL_USE', 'consumed' => 'INTERNAL_USE',
        'used' => 'INTERNAL_USE', 'usage' => 'INTERNAL_USE', 'staff' => 'INTERNAL_USE',
        'correction' => 'CORRECTION', 'fix' => 'CORRECTION', 'count' => 'CORRECTION',
        'recount' => 'CORRECTION', 'mismatch' => 'CORRECTION', 'error' => 'CORRECTION',
    ];

    private const STOCK_ADJUSTMENT_TOOLS = [
        'list_stock_adjustments' => [
            'description' => 'List stock adjustments (the Stock Adjustments page) — reference, date, location, item count, net quantity, adjusted value, creator and status. Filter by status draft|posted|cancelled, location, product, date range or a search string (reference/notes/branch/creator/product/reason). Use for "show recent adjustments", "which adjustments happened this month", "write-offs for X".',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | posted | cancelled'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level stock'],
                'product' => ['type' => 'string', 'description' => 'Only adjustments containing this product (name/SKU/barcode)'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'search' => ['type' => 'string'],
                'page' => ['type' => 'integer'],
            ],
            'permission' => 'stock_adjustment.view',
            'handler' => 't_list_stock_adjustments',
        ],
        'get_stock_adjustment' => [
            'description' => 'Full detail of one stock adjustment by its ADJ-… reference or id — every line: product, batch, direction ADD/SUBTRACT, stock before → adjusted qty → stock after, reason, line note and line value; header totals (value added/written off/net), location, creator, approver, status, dates. Use for "show me ADJ-20260101-003", "what did that write-off contain".',
            'parameters' => [
                'adjustment' => ['type' => 'string', 'required' => true, 'description' => 'ADJ-… reference or id'],
            ],
            'permission' => 'stock_adjustment.view',
            'handler' => 't_get_stock_adjustment',
        ],
        'stock_adjustment_product_stock' => [
            'description' => 'What the adjustment form shows when you pick a product: current stock, available stock, cost price and every batch holding stock (number, expiry, quantity, unit cost — INCLUDING expired batches, since batch-targeted write-off is the expiry remediation path) at a location. ALWAYS run this before promising a SUBTRACT quantity or choosing a batch. Read-only.',
            'parameters' => [
                'product' => ['type' => 'string', 'required' => true, 'description' => 'Product name/SKU/barcode'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"; defaults to your working branch'],
            ],
            'permission' => 'stock_adjustment.view',
            'handler' => 't_stock_adjustment_product_stock',
        ],
        'stock_adjustments_report' => [
            'description' => 'Stock-adjustment analytics (the Adjustment Reports page): totals — adjustments, line items, products affected, qty added vs removed and net change; status counts (draft/posted/cancelled); this-month count; and the per-reason breakdown (which reason burned how much quantity and value). Filter by date range, location, status, reason, direction or product. Answers "how much did we write off for expiry this year", "what did damage cost us".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'status' => ['type' => 'string', 'description' => 'draft | posted | cancelled'],
                'reason' => ['type' => 'string', 'description' => 'damaged | expired | found | shrinkage | internal_use | correction'],
                'direction' => ['type' => 'string', 'description' => 'add | subtract'],
                'product' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.view',
            'handler' => 't_stock_adjustments_report',
        ],
        'create_stock_adjustment' => [
            'description' => 'Create a stock adjustment — the ENTIRE form: items[{product, direction add|subtract, quantity, reason, optional batch, optional note}], adjustment_date (default today), location (default your working branch — "head office" = company-level stock), notes, status draft|posted. ADD: explicit batch increments it, otherwise an undated ADJ-… batch is auto-created — expiry-tracked products REFUSE that (pick a dated batch). SUBTRACT: explicit batch drains that batch only, otherwise FEFO consumes earliest-expiry batches first; stock can never go below zero. status=posted applies stock + the accounting journal immediately and additionally needs stock_adjustment.post. Preview → confirm_token → replays the real controller (ADJ-YYYYMMDD-NNN reference, stock movements, journal, audit).',
            'parameters' => [
                'items' => ['type' => 'array', 'required' => true, 'description' => 'Each: product (name/SKU), direction add|subtract, quantity, reason, optional batch (batch number), optional note'],
                'adjustment_date' => ['type' => 'string', 'description' => 'Y-m-d — defaults to today'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"; defaults to your working branch'],
                'notes' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'draft (default — a second user posts it) | posted (needs stock_adjustment.post)'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the adjustment is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.create',
            'handler' => 't_create_stock_adjustment',
        ],
        'update_stock_adjustment' => [
            'description' => 'Edit a DRAFT stock adjustment — merged fields (adjustment_date, location, notes) plus "items" which REPLACES the entire line set (same shape as create). Posted adjustments are immutable — the correction path is a new compensating adjustment. status=posted here posts it too (needs stock_adjustment.post, and the creator cannot post their own without stock_adjustment.manage). Preview → confirm_token → replays the real controller.',
            'parameters' => [
                'adjustment' => ['type' => 'string', 'required' => true, 'description' => 'ADJ-… reference or id'],
                'items' => ['type' => 'array', 'description' => 'Full replacement line set — same shape as create_stock_adjustment'],
                'adjustment_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'draft | posted'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.edit',
            'handler' => 't_update_stock_adjustment',
        ],
        'post_stock_adjustment' => [
            'description' => 'Post a DRAFT stock adjustment — applies every line\'s stock movement and posts the accounting journal; the header flips to POSTED and becomes immutable. SEGREGATION OF DUTIES: the adjustment\'s creator cannot post it unless they also hold stock_adjustment.manage — say so when previewing for the creator. Preview → confirm_token → replays the real post endpoint.',
            'parameters' => [
                'adjustment' => ['type' => 'string', 'required' => true, 'description' => 'ADJ-… reference or id'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.post',
            'handler' => 't_post_stock_adjustment',
        ],
        'cancel_stock_adjustment' => [
            'description' => 'Cancel a DRAFT stock adjustment — flips it to CANCELLED (no stock was ever applied for a draft; cancelled headers stay in the list for the audit trail). Posted adjustments can never be cancelled — correct with a compensating adjustment. Preview → confirm_token.',
            'parameters' => [
                'adjustment' => ['type' => 'string', 'required' => true, 'description' => 'ADJ-… reference or id'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.cancel',
            'handler' => 't_cancel_stock_adjustment',
        ],
        'delete_stock_adjustment' => [
            'description' => 'Delete a DRAFT stock adjustment — soft-deletes to the recycle bin (restorable; items are preserved). Posted adjustments can never be deleted — correct with a compensating adjustment. Preview → confirm_token.',
            'parameters' => [
                'adjustment' => ['type' => 'string', 'required' => true, 'description' => 'ADJ-… reference or id'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'stock_adjustment.delete',
            'handler' => 't_delete_stock_adjustment',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_stock_adjustments(array $a): array
    {
        $params = [];
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return $loc;
            }
            $params['branch_id'] = $loc;
        }
        if (! empty($a['product'])) {
            $p = $this->resolveProduct(trim((string) $a['product']));
            if (! $p instanceof \App\Models\POSbot\Product) {
                return ['summary' => $p ? 'Several products match — narrow it: ' . $p->map(fn ($x) => "{$x->name} ({$x->sku})")->implode(', ') : "No product matching '{$a['product']}'."];
            }
            $params['product_id'] = $p->id;
        }
        foreach (['status' => 'status', 'date_from' => 'date_from', 'date_to' => 'date_to', 'search' => 'search', 'page' => 'page'] as $k => $v) {
            if (isset($a[$k]) && $a[$k] !== '') {
                $params[$v] = $a[$k];
            }
        }
        if (isset($params['status'])) {
            $params['status'] = mb_strtolower((string) $params['status']);
            if (! in_array($params['status'], ['draft', 'posted', 'cancelled'], true)) {
                return ['summary' => 'Adjustment status is draft, posted or cancelled.'];
            }
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
            ->index(Request::create('/api/stock-adjustments', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($h) => [
            'ref' => $h['reference_no'], 'date' => $h['adjustment_date'],
            'location' => $h['branch']['name'] ?? 'Head Office',
            'items' => (int) $h['total_items'], 'net_qty' => (float) $h['net_quantity'],
            'value' => (float) ($h['total_value'] ?? 0),
            'by' => $h['creator']['name'] ?? '—', 'status' => $this->posLabel($h['status']),
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' stock adjustment(s)' . ($rows->isEmpty() ? '.' : " — page {$page['current_page']} of {$page['last_page']}."),
            'table' => self::tbl(
                [$this->col('ref', 'Reference'), $this->col('date', 'Date', 'date'), $this->col('location', 'Location'),
                    $this->col('items', 'Items', 'number'), $this->col('net_qty', 'Net Qty', 'number'),
                    $this->col('value', 'Adj. Value', 'currency'), $this->col('by', 'Added By'), $this->col('status', 'Status')],
                $rows->all()
            ),
        ];
    }

    private function t_get_stock_adjustment(array $a): array
    {
        $header = $this->resolveAdjustmentOrError($a);
        if (is_array($header)) {
            return $header;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
            ->show($header));
        if (is_array($res)) {
            return $res;
        }
        $h = $res->getData(true)['data'];
        $items = collect($h['items'] ?? [])->map(fn ($i) => [
            'product' => ($i['product']['name'] ?? '?') . ' (' . ($i['product']['sku'] ?? '') . ')',
            'batch' => $i['batch']['batch_number'] ?? '—',
            'direction' => $this->posLabel($i['direction']), 'before' => (float) $i['current_quantity'],
            'qty' => (float) $i['adjusted_quantity'], 'after' => (float) $i['new_quantity'],
            'reason' => $this->posLabel($i['reason']), 'note' => $i['notes'] ?? '—',
            'value' => (float) ($i['line_value'] ?? 0),
        ]);
        return [
            'summary' => "{$h['reference_no']} — {$this->posLabel($h['status'])} adjustment dated {$h['adjustment_date']} at "
                . ($h['branch']['name'] ?? 'Head Office') . ": {$h['total_items']} line(s), net qty "
                . ((float) $h['net_quantity'] >= 0 ? '+' : '') . number_format((float) $h['net_quantity'], 4)
                . ', value added ' . number_format((float) ($h['value_added'] ?? 0), 2)
                . ' / written off ' . number_format((float) ($h['value_written_off'] ?? 0), 2) . '.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('batch', 'Batch'), $this->col('direction', 'Direction'),
                    $this->col('before', 'Before', 'number'), $this->col('qty', 'Adjusted', 'number'),
                    $this->col('after', 'After', 'number'), $this->col('reason', 'Reason'),
                    $this->col('note', 'Note'), $this->col('value', 'Line Value', 'currency')],
                $items->all()
            ),
            'data' => [
                'reference_no' => $h['reference_no'], 'status' => $this->posLabel($h['status']),
                'created_by' => $h['creator']['name'] ?? null, 'notes' => $h['notes'],
                'value_added' => (float) ($h['value_added'] ?? 0),
                'value_written_off' => (float) ($h['value_written_off'] ?? 0),
                'net_value' => (float) ($h['net_value'] ?? 0),
            ],
        ];
    }

    private function t_stock_adjustment_product_stock(array $a): array
    {
        $product = $this->resolveProduct(trim((string) ($a['product'] ?? '')));
        if (! $product instanceof \App\Models\POSbot\Product) {
            return ['summary' => $product ? 'Several products match — narrow it: ' . $product->map(fn ($x) => "{$x->name} ({$x->sku})")->implode(', ') : "No product matching '{$a['product']}'."];
        }
        $params = ['product_id' => $product->id];
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return $loc;
            }
            $params['branch_id'] = $loc;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
            ->productStock(Request::create('/api/stock-adjustments/product-stock', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        $batches = collect($d['batches'] ?? [])->map(fn ($b) => [
            'batch' => $b['batch_number'], 'expiry' => $b['expiry_date'] ?? '—',
            'qty' => (float) $b['current_quantity'], 'cost' => (float) $b['unit_cost'],
        ]);
        return [
            'summary' => "{$product->name} ({$product->sku}): current stock " . number_format((float) $d['current_stock'], 4)
                . ', available ' . number_format((float) $d['available_stock'], 4)
                . ', cost ' . number_format((float) $d['cost_price'], 2)
                . ($batches->isEmpty() ? ' — no batches hold stock at this location.' : " across {$batches->count()} batch(es).")
                . ($product->expiry_tracking ? ' Expiry-tracked — an add line must name the batch.' : ''),
            'table' => self::tbl(
                [$this->col('batch', 'Batch'), $this->col('expiry', 'Expiry', 'date'),
                    $this->col('qty', 'Qty', 'number'), $this->col('cost', 'Unit Cost', 'currency')],
                $batches->all()
            ),
        ];
    }

    private function t_stock_adjustments_report(array $a): array
    {
        $params = [];
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return $loc;
            }
            $params['branch_id'] = $loc;
        }
        foreach (['date_from', 'date_to', 'status'] as $k) {
            if (! empty($a[$k])) {
                $params[$k] = $a[$k];
            }
        }
        if (! empty($a['reason'])) {
            $params['reason'] = $this->adjustmentReason($a['reason']);
            if (! $params['reason']) {
                return ['summary' => 'Reasons are: damaged, expired, found, shrinkage, internal_use, correction.'];
            }
        }
        if (! empty($a['direction'])) {
            $params['direction'] = $this->adjustmentDirection($a['direction']);
            if (! $params['direction']) {
                return ['summary' => 'Direction is add or subtract.'];
            }
        }
        if (! empty($a['product'])) {
            $p = $this->resolveProduct(trim((string) $a['product']));
            if ($p instanceof \App\Models\POSbot\Product) {
                $params['product_id'] = $p->id;
            }
        }

        $ctrl = app(\App\Http\Controllers\POSbot\AdjustmentReportController::class);
        $summaryRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/adjustment-reports/summary', 'GET', $params)));
        if (is_array($summaryRes)) {
            return $summaryRes;
        }
        $s = $summaryRes->getData(true)['data'];

        $reasonRes = $this->callSalesEndpoint(fn () => $ctrl->byReason(Request::create('/api/adjustment-reports/by-reason', 'GET', $params)));
        $reasonRows = [];
        if (! is_array($reasonRes)) {
            $reasonRows = collect($reasonRes->getData(true)['data'] ?? [])->map(fn ($r) => [
                'reason' => $this->posLabel($r['reason'] ?? $r['label'] ?? ''),
                'lines' => (int) ($r['line_count'] ?? $r['count'] ?? 0),
                'qty' => (float) ($r['total_quantity'] ?? $r['quantity'] ?? 0),
                'value' => (float) ($r['total_value'] ?? $r['value'] ?? 0),
            ])->all();
        }

        $out = [
            'summary' => "{$s['total_adjustments']} adjustment(s), {$s['total_line_items']} line(s) affecting {$s['total_products_affected']} product(s): "
                . number_format($s['total_added_qty'], 4) . ' added, ' . number_format($s['total_removed_qty'], 4) . ' removed'
                . ' (net ' . ($s['net_quantity_change'] >= 0 ? '+' : '') . number_format($s['net_quantity_change'], 4) . '). '
                . "Statuses — {$s['draft_count']} draft, {$s['posted_count']} posted, {$s['cancelled_count']} cancelled; {$s['adjustments_this_month']} this month.",
            'data' => $this->posTranslateDeep($s),
        ];
        if ($reasonRows) {
            $out['table_by_reason'] = self::tbl(
                [$this->col('reason', 'Reason'), $this->col('lines', 'Lines', 'number'),
                    $this->col('qty', 'Qty', 'number'), $this->col('value', 'Value', 'currency')],
                $reasonRows
            );
        }
        return $out;
    }

    // =====================================================================
    // Writes — all preview → confirm_token → real controller
    // =====================================================================

    private function t_create_stock_adjustment(array $a, $user): array
    {
        $payload = $this->buildAdjustmentPayload($a, null, $user);
        if (isset($payload['error'])) {
            return ['summary' => $payload['error']];
        }

        $reqHash = md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        $payload['client_request_id'] = ($a['client_request_id'] ?? '') !== ''
            ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
            : 'assist-adj-' . substr($reqHash, 0, 16);

        $scope = 'stadj-create:' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'create_stock_adjustment', $scope, $user)) {
            return $this->adjustmentPreview($a, $payload, $user, 'create_stock_adjustment', $scope, 'create');
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
            ->store(Request::create('/api/stock-adjustments', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $h = $res->getData(true)['data'];
        return [
            'summary' => ($payload['status'] === 'posted' ? 'Posted' : 'Draft saved') . " — stock adjustment {$h['reference_no']} "
                . "({$h['total_items']} line(s), net qty " . ((float) $h['net_quantity'] >= 0 ? '+' : '') . number_format((float) $h['net_quantity'], 4) . '). '
                . ($payload['status'] === 'posted'
                    ? 'Stock and the accounting journal are applied — it is now immutable.'
                    : 'No stock has moved — post_stock_adjustment applies it (a different user, unless you hold stock_adjustment.manage).')
                . (($res->getData(true)['replayed'] ?? false) ? ' (This retry replayed the original — nothing was duplicated.)' : ''),
            'data' => ['reference_no' => $h['reference_no'], 'id' => $h['id'], 'status' => $this->posLabel($h['status'])],
        ];
    }

    private function t_update_stock_adjustment(array $a, $user): array
    {
        $header = $this->resolveAdjustmentOrError($a);
        if (is_array($header)) {
            return $header;
        }
        if ($header->status !== 'draft') {
            return ['summary' => "{$header->reference_no} is {$this->posLabel($header->status)} — posted adjustments are immutable. The correction path is a NEW compensating adjustment (create_stock_adjustment), never an edit."];
        }

        $payload = $this->buildAdjustmentPayload($a, $header, $user);
        if (isset($payload['error'])) {
            return ['summary' => $payload['error']];
        }

        $scope = "stadj-update:{$header->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_stock_adjustment', $scope, $user)) {
            return $this->adjustmentPreview($a, $payload, $user, 'update_stock_adjustment', $scope, 'update', $header);
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
            ->update(Request::create("/api/stock-adjustments/{$header->id}", 'PUT', $payload), $header));
        if (is_array($res)) {
            return $res;
        }
        $h = $res->getData(true)['data'];
        return [
            'summary' => ($h['status'] === 'posted' ? 'Posted' : 'Updated') . " — {$h['reference_no']}: {$h['total_items']} line(s), net qty "
                . ((float) $h['net_quantity'] >= 0 ? '+' : '') . number_format((float) $h['net_quantity'], 4) . '.',
            'data' => ['reference_no' => $h['reference_no'], 'status' => $this->posLabel($h['status'])],
        ];
    }

    private function t_post_stock_adjustment(array $a, $user): array
    {
        $header = $this->resolveAdjustmentOrError($a);
        if (is_array($header)) {
            return $header;
        }
        if ($header->status !== 'draft') {
            return ['summary' => "{$header->reference_no} is already {$this->posLabel($header->status)} — only drafts can be posted."];
        }
        // The controller's SoD — surface it BEFORE issuing a token.
        if ((int) $header->created_by === (int) $user->id && ! $user->hasPermission('stock_adjustment.manage')) {
            return ['summary' => "You created {$header->reference_no} — the system won't let the creator post their own adjustment (segregation of duties). A different user with stock_adjustment.post must post it, or someone holding stock_adjustment.manage."];
        }

        return $this->adjustmentAction($a, $user, $header, 'post_stock_adjustment', 'post',
            'posts every line\'s stock movement AND the accounting journal — it becomes immutable',
            fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
                ->post($header->fresh()),
            fn ($h) => "Posted {$h['reference_no']} — stock moved for {$h['total_items']} line(s) and the journal is in the ledger.");
    }

    private function t_cancel_stock_adjustment(array $a, $user): array
    {
        $header = $this->resolveAdjustmentOrError($a);
        if (is_array($header)) {
            return $header;
        }
        if ($header->status !== 'draft') {
            return ['summary' => "{$header->reference_no} is {$this->posLabel($header->status)} — only drafts can be cancelled. A posted adjustment is corrected with a compensating adjustment, never cancelled."];
        }

        return $this->adjustmentAction($a, $user, $header, 'cancel_stock_adjustment', 'cancel',
            'marks it CANCELLED — a draft moved no stock, so nothing needs reversing; the header stays for audit',
            fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
                ->cancel($header->fresh()),
            fn ($h) => "Cancelled {$h['reference_no']} — no stock had been applied, so nothing needed reversing.");
    }

    private function t_delete_stock_adjustment(array $a, $user): array
    {
        $header = $this->resolveAdjustmentOrError($a);
        if (is_array($header)) {
            return $header;
        }
        if ($header->status !== 'draft') {
            return ['summary' => "{$header->reference_no} is {$this->posLabel($header->status)} — only drafts can be deleted. A posted adjustment is corrected with a compensating adjustment, never deleted."];
        }

        return $this->adjustmentAction($a, $user, $header, 'delete_stock_adjustment', 'delete',
            'soft-deletes it to the recycle bin (restorable; its lines are preserved) — a draft moved no stock',
            fn () => app(\App\Http\Controllers\POSbot\StockAdjustmentController::class)
                ->destroy($header->fresh()),
            fn ($h) => "Deleted {$h['reference_no']} — moved to the recycle bin; restore it there if needed.");
    }

    // =====================================================================
    // Shared write machinery
    // =====================================================================

    /**
     * Normalize model-friendly args into the controller's exact store/update
     * payload. $existing = the draft being updated (update merges — omitted
     * fields keep live values; omitted items keep live lines).
     */
    private function buildAdjustmentPayload(array $a, ?StockAdjustmentHeader $existing, $user): array
    {
        // Location — only a create arg or an explicit update change.
        $branchId = $existing?->branch_id;
        if (! $existing || isset($a['location'])) {
            if (isset($a['location']) && trim((string) $a['location']) !== '') {
                $loc = $this->resolveTransferLocation(trim((string) $a['location']));
                if (is_array($loc)) {
                    return ['error' => str_replace('{side}', 'location', $loc['summary'])];
                }
                $branchId = $loc === 0 ? null : $loc;
                $branchParam = $loc; // 0 must reach the request — writableBranchId maps it to company-level
            } else {
                // Default: the caller's working branch (the page does the same).
                $branchId = $existing?->branch_id ?? (session('current_branch_id') ? (int) session('current_branch_id') : null);
                $branchParam = $branchId ?? 0;
            }
        } else {
            $branchParam = $existing->branch_id ?? 0;
        }

        $status = mb_strtolower(trim((string) ($a['status'] ?? $existing?->status ?? 'draft')));
        if (! in_array($status, ['draft', 'posted'], true)) {
            return ['error' => "status is 'draft' or 'posted' — a draft moves no stock until posted; posted applies everything immediately."];
        }
        if ($status === 'posted' && ! $user->hasPermission('stock_adjustment.post')) {
            return ['error' => 'Posting an adjustment requires the stock_adjustment.post permission — save it as a draft and let a posting user apply it, or ask an admin to post.'];
        }

        // Items — update merges: absent keeps live lines.
        $rawItems = $a['items'] ?? null;
        if ($rawItems === null && $existing) {
            $rawItems = $existing->items->map(fn ($i) => [
                'product_id' => $i->product_id, 'batch_id' => $i->batch_id,
                'direction' => $i->direction, 'adjusted_quantity' => (float) $i->adjusted_quantity,
                'reason' => $this->posLabel($i->reason), 'notes' => $i->notes,
            ])->all();
        }
        if (! is_array($rawItems) || $rawItems === []) {
            return ['error' => 'Give me at least one line — items[{product, direction add|subtract, quantity, reason}].'];
        }

        [$items, $err] = $this->resolveAdjustmentLines($rawItems, $branchId);
        if ($err) {
            return ['error' => $err];
        }

        $date = $existing?->adjustment_date?->format('Y-m-d') ?? now()->toDateString();
        if (! empty($a['adjustment_date'])) {
            $date = $this->adjDate($a['adjustment_date'], $err);
            if ($err) {
                return ['error' => $err];
            }
        }

        return [
            'branch_id' => $branchParam,
            'adjustment_date' => $date,
            'notes' => array_key_exists('notes', $a) ? ($a['notes'] === null ? null : (string) $a['notes']) : $existing?->notes,
            'status' => $status,
            'items' => $items,
        ];
    }

    /**
     * Resolve friendly items into controller rows; computes current→new stock
     * per line for the preview and refuses the same things the controller
     * would — BEFORE any token is issued.
     */
    private function resolveAdjustmentLines(array $items, ?int $branchId): array
    {
        $lines = [];
        $this->adjustmentPreviewRows = [];
        $errors = [];
        foreach (array_values($items) as $i => $line) {
            $n = $i + 1;
            $line = is_array($line) ? $line : [];

            $ref = trim((string) ($line['product'] ?? $line['product_id'] ?? ''));
            $product = $ref === '' ? null : $this->resolveProduct($ref);
            if (! $product instanceof \App\Models\POSbot\Product) {
                if (is_numeric($ref) && ($byId = \App\Models\POSbot\Product::find((int) $ref))) {
                    $product = $byId;
                } else {
                    $errors[] = $product instanceof \Illuminate\Support\Collection
                        ? "Line {$n}: several products match '{$ref}' — " . $product->map(fn ($x) => "{$x->name} ({$x->sku})")->take(5)->implode(', ')
                        : "Line {$n}: no product matching '{$ref}'.";
                    continue;
                }
            }

            $direction = $this->adjustmentDirection($line['direction'] ?? $line['type'] ?? '');
            if (! $direction) {
                $errors[] = "Line {$n} ({$product->name}): direction must be add or subtract.";
                continue;
            }
            $qty = (float) ($line['quantity'] ?? $line['adjusted_quantity'] ?? 0);
            if ($qty <= 0) {
                $errors[] = "Line {$n} ({$product->name}): quantity must be greater than zero.";
                continue;
            }
            $reason = $this->adjustmentReason($line['reason'] ?? '');
            if (! $reason) {
                $errors[] = "Line {$n} ({$product->name}): reason is required — damaged, expired, found, shrinkage, internal_use or correction.";
                continue;
            }

            $batch = null;
            $batchRef = trim((string) ($line['batch'] ?? $line['batch_number'] ?? ''));
            if ($batchRef !== '') {
                $batch = ProductBatch::where('product_id', $product->id)
                    ->where('branch_id', $branchId)
                    ->where(fn ($w) => $w->where('batch_number', $batchRef)
                        ->orWhere('id', ctype_digit($batchRef) ? (int) $batchRef : 0))
                    ->first();
                if (! $batch) {
                    $errors[] = "Line {$n} ({$product->name}): no batch '{$batchRef}' for this product at this location — stock_adjustment_product_stock lists its batches.";
                    continue;
                }
            }

            $master = MasterProductStock::getOrCreateForProduct($product->id, $branchId);
            $current = (float) $master->quantity;
            $newQty = $direction === 'ADD' ? $current + $qty : $current - $qty;

            if ($direction === 'SUBTRACT' && $newQty < 0) {
                $errors[] = "Line {$n} ({$product->name}): only {$current} in stock here — cannot subtract {$qty}.";
                continue;
            }
            if ($direction === 'SUBTRACT' && $batch && $qty > (float) $batch->current_quantity) {
                $errors[] = "Line {$n} ({$product->name}): batch {$batch->batch_number} holds {$batch->current_quantity} — cannot subtract {$qty} from it.";
                continue;
            }
            if ($direction === 'ADD' && $product->expiry_tracking && ! $batch) {
                $errors[] = "Line {$n} ({$product->name}) is expiry-tracked — an add line must name the batch this stock belongs to (an undated batch would bypass every expiry guard).";
                continue;
            }

            $lines[] = [
                'product_id' => $product->id,
                'batch_id' => $batch?->id,
                'direction' => $direction,
                'adjusted_quantity' => $qty,
                'reason' => $reason,
                'notes' => isset($line['note']) || isset($line['notes']) ? (string) ($line['note'] ?? $line['notes']) : null,
            ];
            $this->adjustmentPreviewRows[] = [
                'product' => "{$product->name} ({$product->sku})",
                'batch' => $batch?->batch_number ?? ($direction === 'ADD' ? 'auto ADJ- batch' : 'FEFO across batches'),
                'direction' => $this->posLabel($direction), 'before' => $current,
                'qty' => $qty, 'after' => $newQty, 'reason' => $this->posLabel($reason),
            ];
        }

        if ($errors) {
            return [null, implode(' ', $errors)];
        }
        return [$lines, null];
    }

    /** Preview builder shared by create/update — renders the resolved lines. */
    private function adjustmentPreview(array $a, array $payload, $user, string $tool, string $scope, string $mode, ?StockAdjustmentHeader $header = null): array
    {
        $rows = $this->adjustmentPreviewRows ?? [];
        $net = collect($payload['items'])->sum(fn ($i) => $i['direction'] === 'ADD' ? $i['adjusted_quantity'] : -$i['adjusted_quantity']);
        $locName = $this->locationName((int) ($payload['branch_id'] ?? 0));
        return [
            'summary' => 'PREVIEW ONLY — nothing saved yet: ' . ($mode === 'create' ? 'new' : "updated {$header->reference_no}")
                . " {$this->posLabel($payload['status'])} stock adjustment at {$locName} dated {$payload['adjustment_date']}, "
                . count($payload['items']) . ' line(s), net qty ' . ($net >= 0 ? '+' : '') . number_format($net, 4)
                . ($payload['status'] === 'posted'
                    ? ' — posting applies stock + the accounting journal immediately and is immutable.'
                    : ' — a draft moves no stock; posting applies it later (creator cannot self-post without stock_adjustment.manage).')
                . ' Show this, ask the user to confirm, then call again with confirm_token.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('batch', 'Batch'), $this->col('direction', 'Direction'),
                    $this->col('before', 'Before', 'number'), $this->col('qty', 'Qty', 'number'),
                    $this->col('after', 'After', 'number'), $this->col('reason', 'Reason')],
                $rows
            ),
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->stadjPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    /** Shared preview → confirm → endpoint for single-action transitions. */
    private function adjustmentAction(array $a, $user, StockAdjustmentHeader $header, string $tool, string $verb, string $effect, callable $call, callable $okSummary): array
    {
        $scope = "stadj-{$verb}:{$header->id}:{$this->posLabel($header->status)}";
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing changed yet: {$verb} stock adjustment {$header->reference_no} ({$this->posLabel($header->status)}, {$header->total_items} line(s)) — {$effect}. Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->stadjPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint($call);
        if (is_array($res)) {
            return $res;
        }
        $h = $res->getData(true)['data'] ?? ['reference_no' => $header->reference_no, 'total_items' => $header->total_items];
        return ['summary' => $okSummary($h) ?: ($res->getData(true)['message'] ?? 'Done.'), 'data' => ['reference_no' => $h['reference_no'] ?? $header->reference_no]];
    }

    // =====================================================================
    // Resolvers & helpers
    // =====================================================================

    private function resolveAdjustment(string $ref): StockAdjustmentHeader|\Illuminate\Support\Collection|null
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        if (ctype_digit($ref)) {
            $byId = StockAdjustmentHeader::find((int) $ref);
            if ($byId) {
                return $byId;
            }
        }
        $exact = StockAdjustmentHeader::whereRaw('LOWER(reference_no) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = StockAdjustmentHeader::where('reference_no', 'like', "%{$ref}%")
            ->orderByDesc('id')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveAdjustmentOrError(array $a): StockAdjustmentHeader|array
    {
        $ref = trim((string) ($a['adjustment'] ?? $a['reference'] ?? $a['reference_no'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which adjustment? Give me the ADJ-… reference (list_stock_adjustments shows them).'];
        }
        $found = $this->resolveAdjustment($ref);
        if ($found instanceof StockAdjustmentHeader) {
            return $found;
        }
        if ($found instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several adjustments match '{$ref}': " . $found->map(fn ($h) => "{$h->reference_no} ({$this->posLabel($h->status)})")->implode(', ') . ' — which one?'];
        }
        return ['summary' => "No stock adjustment matching '{$ref}' — list_stock_adjustments shows the real references (ADJ-YYYYMMDD-NNN)."];
    }

    /** 'location' arg → request branch_id (0 = company-level); null = not given. */
    private function adjustmentLocationParam(array $a): int|array|null
    {
        $ref = trim((string) ($a['location'] ?? $a['branch'] ?? ''));
        if ($ref === '') {
            return null;
        }
        $loc = $this->resolveTransferLocation($ref);
        if (is_array($loc)) {
            return ['summary' => str_replace('{side}', 'location', $loc['summary'])];
        }
        return $loc;
    }

    private function adjustmentDirection(mixed $v): ?string
    {
        $d = mb_strtolower(trim((string) $v));
        return match (true) {
            in_array($d, ['add', 'addition', 'increase', 'plus', '+', 'in', 'positive'], true) => 'ADD',
            in_array($d, ['subtract', 'subtraction', 'decrease', 'minus', '-', 'remove', 'reduce', 'write off', 'writeoff', 'write_off', 'out', 'negative'], true) => 'SUBTRACT',
            default => null,
        };
    }

    private function adjustmentReason(mixed $v): ?string
    {
        $r = mb_strtolower(trim((string) $v));
        $r = (string) preg_replace('/[^a-z]+/', '_', $r);
        $r = trim($r, '_');
        return self::ADJUSTMENT_REASONS[$r] ?? null;
    }

    private function adjDate(mixed $v, ?string &$err): ?string
    {
        $err = null;
        try {
            return \Carbon\Carbon::parse((string) $v)->toDateString();
        } catch (\Throwable) {
            $err = 'adjustment_date must be a real date (Y-m-d).';
            return null;
        }
    }

    /** Cache a pending write so the token survives tool-budget trimming on "yes". */
    private function stadjPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-stadj-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingStockAdjustmentConfirmation($user): ?array
    {
        $pending = Cache::get('assist-stadj-pending:' . $user->id . ':' . (int) session('current_company_id'));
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
