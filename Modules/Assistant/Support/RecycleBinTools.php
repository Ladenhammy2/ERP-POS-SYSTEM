<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\POSbot\SaleController;
use App\Http\Controllers\POSbot\TrashController;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

trait RecycleBinTools
{
    // English tab name → the controller's trash type. The Recycle Bin page's
    // thirteen tabs, verbatim.
    private const TRASH_TYPES = [
        'sale' => 'sales', 'sales' => 'sales', 'invoice' => 'sales', 'draft' => 'sales',
        'product' => 'products', 'products' => 'products',
        'customer' => 'customers', 'customers' => 'customers',
        'supplier' => 'suppliers', 'suppliers' => 'suppliers',
        'quotation' => 'quotations', 'quotations' => 'quotations', 'quote' => 'quotations',
        'proforma' => 'proformas', 'proformas' => 'proformas',
        'purchase' => 'purchases', 'purchases' => 'purchases', 'purchase order' => 'purchases', 'po' => 'purchases',
        'expense' => 'expenses', 'expenses' => 'expenses',
        'return' => 'sales_returns', 'sales return' => 'sales_returns', 'sales returns' => 'sales_returns',
        'transfer' => 'stock_transfers', 'stock transfer' => 'stock_transfers', 'stock transfers' => 'stock_transfers',
        'adjustment' => 'stock_adjustments', 'stock adjustment' => 'stock_adjustments', 'stock adjustments' => 'stock_adjustments',
        'grn' => 'grns', 'goods received' => 'grns', 'goods received note' => 'grns',
        'opening stock' => 'opening_stock', 'opening_stock' => 'opening_stock',
    ];

    private const TRASH_LABELS = [
        'sales' => 'sale', 'products' => 'product', 'customers' => 'customer',
        'suppliers' => 'supplier', 'quotations' => 'quotation', 'proformas' => 'proforma',
        'purchases' => 'purchase order', 'expenses' => 'expense', 'sales_returns' => 'sales return',
        'stock_transfers' => 'stock transfer', 'stock_adjustments' => 'stock adjustment',
        'grns' => 'GRN', 'opening_stock' => 'opening stock entry',
    ];

    private const RECYCLE_BIN_TOOLS = [
        'recycle_bin' => [
            'description' => 'The Recycle Bin — soft-deleted records of YOUR company and branch slice, one tab per record type. Params: type (sale | product | customer | supplier | quotation | proforma | purchase | expense | return | transfer | adjustment | grn | opening stock — default sale), search, sort, paging. Every response also carries the per-type counts the tab badges show. Use record_history for WHO deleted a row. Requires recycle_bin.view.',
            'parameters' => [
                'type' => ['type' => 'string', 'description' => 'Which tab — sale, product, customer, supplier, quotation, proforma, purchase, expense, return, transfer, adjustment, grn or opening stock'],
                'search' => ['type' => 'string', 'description' => 'Matches the record number/name — e.g. INV-…, a SKU or a customer name'],
                'sort' => ['type' => 'string', 'description' => 'deleted_at (default), the record number, date or name column'],
                'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'recycle_bin.view', 'handler' => 't_recycle_bin',
        ],
        'restore_deleted_record' => [
            'description' => 'Restore ONE record out of the Recycle Bin back to live — the row\'s Restore button. Params: type + ref (the record number or name shown by recycle_bin). The controller reverses what the delete did: a restored sale re-deducts its stock (and refuses if the units are no longer there) and reposts its journals; a restored purchase re-adds stock and revives its GRNs and payments; a restored stock adjustment re-applies its corrections; other types simply return to their lists. First call previews the record and issues a confirm_token. Requires recycle_bin.restore.',
            'parameters' => [
                'type' => ['type' => 'string', 'required' => true, 'description' => 'sale, product, customer, supplier, quotation, proforma, purchase, expense, return, transfer, adjustment, grn or opening stock'],
                'ref' => ['type' => 'string', 'required' => true, 'description' => 'The record number or name — e.g. INV-2026-00004, a SKU, a customer name'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'recycle_bin.restore', 'handler' => 't_restore_deleted_record',
        ],
        'permanently_delete_record' => [
            'description' => 'Erase ONE trashed record FOREVER — the row\'s Delete Permanently button. Irreversible: the record and its child lines are destroyed; only an audit snapshot survives. Params: type + ref + confirm_name (the record\'s exact number or name, repeated verbatim — the page\'s own safety gate). The controller refuses when history depends on it: a sale with recorded returns, a product referenced by any document. First call previews and issues a confirm_token; BOTH confirm_name and the token are required to execute. Requires recycle_bin.delete.',
            'parameters' => [
                'type' => ['type' => 'string', 'required' => true],
                'ref' => ['type' => 'string', 'required' => true],
                'confirm_name' => ['type' => 'string', 'description' => 'The record\'s exact number or name — required at the confirm step'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'recycle_bin.delete', 'handler' => 't_permanently_delete_record',
        ],
        'delete_sale' => [
            'description' => 'Send ONE sale to the Recycle Bin — the Delete action on the Sales list. Works on drafts and completed invoices: every stock deduction is returned to its original batches, payments and journals are voided, loyalty points reversed — the record survives in the bin and restore_deleted_record brings it back fully. Refused while the sale has recorded returns (cancel those first). First call previews the reversal and issues a confirm_token. Requires sales.delete.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice or draft ref — e.g. INV-2026-00004'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.delete', 'handler' => 't_delete_sale',
        ],
        'delete_product' => [
            'description' => 'Send ONE product to the Recycle Bin — the Delete action on the Products page. Its SKU and barcode are freed for reuse; transaction history (sale lines, batches, movements) stays attributed to it. Restore any time with restore_deleted_record. First call previews and issues a confirm_token. Requires products.delete.',
            'parameters' => [
                'product' => ['type' => 'string', 'required' => true, 'description' => 'Product name or SKU'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'products.delete', 'handler' => 't_delete_product',
        ],
        'get_recycle_bin_guide' => [
            'description' => 'Complete Recycle Bin guide: what lands in each tab, how delete → restore → permanent-delete flows work, what restoring a sale/purchase/adjustment actually reverses, the refusal rules (sale with returns, product with history), company+branch scoping, and that nothing here is ever un-audited.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_recycle_bin_guide',
        ],
    ];

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    private function t_recycle_bin(array $a, $user): array
    {
        $type = $this->trashType($a['type'] ?? 'sale');
        if (! $type) {
            return ['summary' => "Unknown bin tab '{$a['type']}' — sale, product, customer, supplier, quotation, proforma, purchase, expense, return, transfer, adjustment, grn or opening stock."];
        }
        $params = array_filter([
            'type' => $type,
            'search' => $a['search'] ?? null,
            'sort' => $a['sort'] ?? null,
            'dir' => $a['dir'] ?? null,
            'page' => $a['page'] ?? null,
            'per_page' => min(max((int) ($a['per_page'] ?? 15), 1), 50),
        ], fn ($v) => $v !== null);

        $res = $this->callSalesEndpoint(fn () => app(TrashController::class)
            ->index(Request::create('/api/trash', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $numberCol = $body['display']['number'] ?? null;
        $dateCol = $body['display']['date'] ?? null;
        $nameCol = $body['display']['name'] ?? null;

        $rows = collect($body['data'] ?? [])->map(fn ($r) => array_filter([
            'number' => $numberCol ? ($r[$numberCol] ?? null) : '#' . $r['id'],
            'name' => $nameCol ? ($r[$nameCol] ?? null) : null,
            'date' => $dateCol ? ($r[$dateCol] ?? null) : null,
            'deleted_at' => $r['deleted_at'] ?? null,
            'status' => isset($r['status']) ? $this->posLabel($r['status']) : null,
            'total' => isset($r['grand_total']) ? (float) $r['grand_total'] : (isset($r['total']) ? (float) $r['total'] : null),
        ], fn ($v) => $v !== null))->all();

        $counts = $this->callSalesEndpoint(fn () => app(TrashController::class)->counts());
        $countMap = is_array($counts) ? [] : ($counts->getData(true)['data'] ?? []);

        return [
            'summary' => ($body['total'] ?? count($rows)) . ' deleted ' . self::TRASH_LABELS[$type] . '(s) in the bin'
                . (! empty($params['search']) ? " matching '{$params['search']}'" : '') . '.',
            'table' => self::tbl(
                [$this->col('number', 'Number'), $this->col('name', 'Name'),
                    $this->col('date', 'Record date', 'date'), $this->col('status', 'Status'),
                    $this->col('total', 'Total', 'currency'), $this->col('deleted_at', 'Deleted on', 'date')],
                $rows
            ),
            'data' => [
                'total' => $body['total'] ?? count($rows),
                'counts_by_type' => collect($countMap)->mapWithKeys(fn ($c, $t) => [(self::TRASH_LABELS[$t] ?? $t) => $c])->all(),
            ],
        ];
    }

    // ---------------------------------------------------------------
    // Bin writes
    // ---------------------------------------------------------------

    private function t_restore_deleted_record(array $a, $user): array
    {
        [$type, $record, $err] = $this->resolveTrashed($a);
        if ($err) {
            return $err;
        }

        $scope = "trashrestore:{$type}:{$record->id}:{$record->deleted_at}";
        if (! self::confirmTokenValid($a, 'restore_deleted_record', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — not restored yet: ' . $this->trashRef($type, $record)
                    . ' will come back live. ' . $this->restoreConsequence($type)
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'type' => $type,
                    'record' => $this->trashRef($type, $record),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'restore_deleted_record', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(TrashController::class)
            ->restore(Request::create("/api/trash/{$type}/{$record->id}/restore", 'POST'), $type, $record->id));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $this->trashRef($type, $record) . ' restored — it is live again' . $this->restoredSuffix($type)];
    }

    private function t_permanently_delete_record(array $a, $user): array
    {
        [$type, $record, $err] = $this->resolveTrashed($a);
        if ($err) {
            return $err;
        }

        $scope = "trashpurge:{$type}:{$record->id}:{$record->deleted_at}";
        if (! self::confirmTokenValid($a, 'permanently_delete_record', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — nothing erased yet: ' . $this->trashRef($type, $record)
                    . ' will be PERMANENTLY destroyed — the record and its line items are gone for good; only an audit snapshot of what it was survives. '
                    . $this->purgeRefusalNote($type)
                    . ' To proceed, call again with confirm_name=' . $this->trashRef($type, $record) . ' (the exact record name) AND confirm_token.',
                'data' => [
                    'type' => $type,
                    'record' => $this->trashRef($type, $record),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'permanently_delete_record', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        // The page's own verbatim-name gate, enforced at execution too —
        // a stale token can never skip it.
        $expected = $this->trashRef($type, $record);
        $given = trim((string) ($a['confirm_name'] ?? ''));
        if (mb_strtolower($given) !== mb_strtolower($expected)) {
            return ['summary' => "Permanent deletion needs the exact record name repeated — call again with confirm_name={$expected}."];
        }

        $res = $this->callSalesEndpoint(fn () => app(TrashController::class)
            ->forceDelete(Request::create("/api/trash/{$type}/{$record->id}", 'DELETE'), $type, $record->id));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $expected . ' permanently deleted — it is gone; the audit trail keeps the snapshot of what it was.'];
    }

    // ---------------------------------------------------------------
    // Delete-to-bin writes (the inflow side of the flow)
    // ---------------------------------------------------------------

    private function t_delete_sale(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        if ($sale->salesReturns()->exists()) {
            return ['summary' => "{$sale->invoice_no} has recorded returns and cannot be deleted — cancel the returns first, then retry."];
        }

        $scope = 'saledel:' . $sale->id . ':' . $sale->updated_at;
        if (! self::confirmTokenValid($a, 'delete_sale', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not deleted yet: {$sale->invoice_no} (" . ($sale->customer?->name ?? 'Walk-in') . ', '
                    . $this->posLabel($sale->status) . ', ' . round((float) $sale->grand_total, 2) . ' ' . $this->currency() . ')'
                    . ' moves to the Recycle Bin — every stock deduction returns to its original batches, payments and journals are voided'
                    . ($sale->status === 'COMPLETED' ? ', and loyalty points from the sale are reversed' : '')
                    . '. It can be restored later with restore_deleted_record. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'delete_sale', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(SaleController::class)->destroy($sale));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$sale->invoice_no} moved to the Recycle Bin — stock restored to its batches, payments and journals voided. Restore it any time with restore_deleted_record (type sale)."];
    }

    private function t_delete_product(array $a, $user): array
    {
        $ref = trim((string) ($a['product'] ?? ''));
        $product = Product::query()
            ->where(fn ($w) => $w->whereRaw('LOWER(sku) = ?', [mb_strtolower($ref)])->orWhere('name', 'like', "%{$ref}%"))
            ->orderBy('id')->first();
        if (! $product) {
            $like = Product::query()->where('name', 'like', "%{$ref}%")->limit(8)->get();
            return $this->docResolutionMiss($like->isEmpty() ? null : $like, 'product', $ref);
        }

        $scope = 'productdel:' . $product->id . ':' . $product->updated_at;
        if (! self::confirmTokenValid($a, 'delete_product', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not deleted yet: {$product->name} [{$product->sku}] moves to the Recycle Bin — "
                    . 'its SKU and barcode become free for reuse; its history (sale lines, batches, stock movements) stays attributed to it. '
                    . 'Restore it any time with restore_deleted_record (type product). Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'product' => "{$product->name} [{$product->sku}]",
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'delete_product', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductController::class)->destroy($product));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$product->name} [{$product->sku}] moved to the Recycle Bin — restore it any time with restore_deleted_record (type product)."];
    }

    private function t_get_recycle_bin_guide(array $a, $user): array
    {
        return array_filter(['summary' => 'Recycle Bin — where soft deletes wait for restore or final erasure.', 'title' => 'Recycle Bin — complete guide', 'steps' => [
            'Thirteen tabs hold soft-deleted records: sales, products, customers, suppliers, quotations, proformas, purchases, expenses, sales returns, stock transfers, stock adjustments, GRNs and opening stock. recycle_bin lists any tab with per-type counts; restore_deleted_record and permanently_delete_record act on one row.',
            'DELETE TOOLS that send records here: delete_sale and delete_product (from chat), plus every delete tool across sales documents, purchases, expenses, stock, customers and suppliers — they all land in the bin, never vanish.',
            'RESTORE undoes the delete\'s reversal, honestly: a restored sale re-deducts its stock from the original batches (and REFUSES if those units have since been sold elsewhere) and reposts its journals; a restored purchase re-adds stock and revives its GRNs and payments; a restored stock adjustment re-applies its corrections. A restored product can collide with a reused SKU — the refusal says so.',
            'PERMANENT DELETE is forever: the record and its line items are destroyed and only the audit snapshot survives. It needs BOTH the confirm_token and the record\'s exact name repeated (confirm_name). Refusals: a sale that ever had returns, a product referenced by any document.',
            'SCOPE: the bin shows only your company and your branch slice — restricted users cannot see, restore or purge another branch\'s trash, and a record deleted before a scope change stays put.',
            'AUDIT: every restore and every purge writes an audit row (module trash) with the old/new payload — record_history can replay the whole delete→restore chain for any record.',
            'Nothing here is bulk: each restore and each purge is one record at a time, exactly like the page buttons.',
            'Not here: quotation/proforma/purchase/adjustment deletes happen on their own pages (and tools); this page only receives them.',
        ], 'action' => $user->hasPermission('recycle_bin.view') ? ['type' => 'navigate', 'key' => 'pos.trash', 'label' => 'Recycle Bin'] : null], fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function trashType($in): ?string
    {
        return self::TRASH_TYPES[mb_strtolower(trim((string) $in))] ?? null;
    }

    /** The record's human ref — its number column, else name, else #id. */
    private function trashRef(string $type, $record): string
    {
        $numberCol = [
            'sales' => 'invoice_no', 'products' => 'sku', 'customers' => 'code', 'suppliers' => 'code',
            'quotations' => 'quote_number', 'proformas' => 'proforma_number', 'purchases' => 'po_number',
            'expenses' => 'expense_number', 'sales_returns' => 'return_number', 'stock_transfers' => 'transfer_number',
            'stock_adjustments' => 'reference_no', 'grns' => 'grn_number', 'opening_stock' => 'reference_no',
        ][$type] ?? 'id';
        $nameCol = in_array($type, ['products', 'customers', 'suppliers'], true) ? 'name' : null;

        $label = self::TRASH_LABELS[$type];
        $num = $record->{$numberCol} ?? ('#' . $record->id);
        return $nameCol && $record->{$nameCol}
            ? "{$label} {$record->{$nameCol}} [{$num}]"
            : "{$label} {$num}";
    }

    /** Resolve a trashed record with the SAME company+branch checks the controller applies. */
    private function resolveTrashed(array $a): array
    {
        $type = $this->trashType($a['type'] ?? '');
        if (! $type) {
            return [null, null, ['summary' => "Which bin tab? type=sale, product, customer, supplier, quotation, proforma, purchase, expense, return, transfer, adjustment, grn or opening stock."]];
        }
        $ref = trim((string) ($a['ref'] ?? ''));
        if ($ref === '') {
            return [null, null, ['summary' => 'Which record? Give its number or name — e.g. ref=INV-2026-00004 (see the recycle_bin list).']];
        }

        $modelClass = [
            'sales' => Sale::class, 'products' => Product::class,
            'customers' => \App\Models\POSbot\Customer::class, 'suppliers' => \App\Models\POSbot\Supplier::class,
            'quotations' => \App\Models\POSbot\Quotation::class, 'proformas' => \App\Models\POSbot\Proforma::class,
            'purchases' => \App\Models\POSbot\PurchaseOrder::class, 'expenses' => \App\Models\POSbot\Expense::class,
            'sales_returns' => \App\Models\POSbot\SalesReturn::class, 'stock_transfers' => \App\Models\POSbot\StockTransfer::class,
            'stock_adjustments' => \App\Models\POSbot\StockAdjustmentHeader::class,
            'grns' => \App\Models\POSbot\GoodsReceivedNote::class,
            'opening_stock' => \App\Models\POSbot\OpeningStockHeader::class,
        ][$type];

        $numberCol = [
            'sales' => 'invoice_no', 'products' => 'sku', 'customers' => 'code', 'suppliers' => 'code',
            'quotations' => 'quote_number', 'proformas' => 'proforma_number', 'purchases' => 'po_number',
            'expenses' => 'expense_number', 'sales_returns' => 'return_number', 'stock_transfers' => 'transfer_number',
            'stock_adjustments' => 'reference_no', 'grns' => 'grn_number', 'opening_stock' => 'reference_no',
        ][$type];
        $nameCol = in_array($type, ['products', 'customers', 'suppliers'], true) ? 'name' : null;

        $q = $modelClass::withoutGlobalScopes(['company', 'branch'])->onlyTrashed()
            ->where('company_id', (int) session('current_company_id'));

        $table = (new $modelClass())->getTable();
        if (Schema::hasColumn($table, 'branch_id')) {
            BranchScope::constrain($q, 'branch_id');
        }

        $q->where(function ($w) use ($ref, $numberCol, $nameCol) {
            $w->where($numberCol, 'like', "%{$ref}%");
            if ($nameCol) {
                $w->orWhere($nameCol, 'like', "%{$ref}%");
            }
        });

        $hits = $q->orderByDesc('deleted_at')->limit(8)->get();
        if ($hits->isEmpty()) {
            return [null, null, ['summary' => 'No deleted ' . self::TRASH_LABELS[$type] . " matching '{$ref}' in your company or branch slice — check the recycle_bin list."]];
        }
        $exact = $hits->first(fn ($r) => mb_strtolower((string) $r->{$numberCol}) === mb_strtolower($ref));
        if ($exact) {
            return [$type, $exact, null];
        }
        if ($hits->count() > 1) {
            return [null, null, ['summary' => "Several deleted records match '{$ref}' — which one? " . $hits->map(fn ($r) => $this->trashRef($type, $r))->implode('; ')]];
        }
        return [$type, $hits->first(), null];
    }

    private function restoreConsequence(string $type): string
    {
        return match ($type) {
            'sales' => 'Its stock is re-deducted from the original batches (the restore refuses if those units were sold since), payments return and the sales journals repost.',
            'purchases' => 'Its stock is re-added, trashed GRNs under it revive and the goods-received and payment journals repost.',
            'stock_adjustments' => 'Its stock corrections re-apply to the master quantities.',
            'products' => 'Its SKU/barcode become taken again — the restore refuses if another product claimed them meanwhile.',
            'sales_returns' => 'It re-enters the returns ledger; the underlying stock/refund state was already in place from the original processing.',
            'stock_transfers' => 'It re-enters the transfer lifecycle at the status it had when deleted.',
            default => 'It returns to its list exactly as it was.',
        };
    }

    private function restoredSuffix(string $type): string
    {
        return match ($type) {
            'sales' => ' — stock re-deducted and journals reposted.',
            'purchases' => ' — stock re-added, GRNs and journals revived.',
            'stock_adjustments' => ' — stock corrections re-applied.',
            default => '.',
        };
    }

    private function purgeRefusalNote(string $type): string
    {
        return match ($type) {
            'sales' => 'The system will refuse if the sale has recorded returns. ',
            'products' => 'The system will refuse if any document ever referenced this product. ',
            'purchases' => 'Trashed GRNs under it are destroyed too. ',
            default => '',
        };
    }
}
