<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\POSbot\SalesReturnController;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\SalesReturn;
use Illuminate\Http\Request;

trait SalesReturnTools
{
    // English word → the code the return form stores. The page's condition
    // and reason dropdowns, verbatim.
    private const RETURN_CONDITIONS = [
        'resalable' => 'RESALABLE', 'fit for resale' => 'RESALABLE', 'sellable' => 'RESALABLE', 'good' => 'RESALABLE',
        'damaged' => 'DAMAGED', 'defective' => 'DEFECTIVE', 'faulty' => 'DEFECTIVE',
        'expired' => 'EXPIRED', 'other' => 'OTHER',
    ];

    private const RETURN_REASONS = [
        'customer return' => 'CUSTOMER_RETURN', 'customer_return' => 'CUSTOMER_RETURN', 'returned' => 'CUSTOMER_RETURN',
        'damaged' => 'DAMAGED', 'damaged in store' => 'DAMAGED',
        'wrong product' => 'WRONG_PRODUCT', 'wrong item' => 'WRONG_PRODUCT',
        'defective' => 'DEFECTIVE', 'faulty' => 'DEFECTIVE',
        'wrong size' => 'WRONG_SIZE', 'other' => 'OTHER',
    ];

    private const SALES_RETURN_TOOLS = [
        'list_sales_returns' => [
            'description' => 'The Sales Returns list — every return processed in YOUR company and branch slice: return number, original invoice, customer, branch, return date, return total, refund amount/method, status and who processed it. Filters: sale (invoice ref), customer (name/code/phone), status completed|cancelled, branch, free-text search (return no, invoice, customer), date range. Answer any "what was returned / which returns are pending refunds" question with this. Requires sales.return or sales_returns.manage.',
            'parameters' => [
                'sale' => ['type' => 'string', 'description' => 'Original invoice ref — e.g. INV-2026-00004'],
                'customer' => ['type' => 'string', 'description' => 'Customer name, code or phone'],
                'status' => ['type' => 'string', 'description' => 'completed | cancelled'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code or "head office" for company-level rows'],
                'search' => ['type' => 'string'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'sort' => ['type' => 'string', 'enum' => ['return_number', 'return_date', 'return_total', 'refund_amount', 'status', 'created_at']],
                'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => ['sales.return', 'sales_returns.manage'], 'handler' => 't_list_sales_returns',
        ],
        'get_sales_return' => [
            'description' => 'One sales return by return number (SR-…) — the view page: every returned line (product, quantity, condition, unit price, batch), the original invoice it reverses, the refund (number, amount, method, paid or still pending, payout account), stock restocking effect, and who processed it. Requires sales.return or sales_returns.manage.',
            'parameters' => ['return_ref' => ['type' => 'string', 'required' => true, 'description' => 'Return number e.g. SR-2026-00003 or an id']],
            'permission' => ['sales.return', 'sales_returns.manage'], 'handler' => 't_get_sales_return',
        ],
        'sale_returnable_items' => [
            'description' => 'The "Return" pre-flight on a completed sale — what can still come back: every invoice line with original quantity, how much was already returned, what remains returnable, unit price and batch. ALWAYS call this before create_sales_return so lines and quantities are real — never invent them. Requires sales.return or sales_returns.manage.',
            'parameters' => ['sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice ref — e.g. INV-2026-00004']],
            'permission' => ['sales.return', 'sales_returns.manage'], 'handler' => 't_sale_returnable_items',
        ],
        'create_sales_return' => [
            'description' => 'Process a customer return against a completed invoice — the Create Sales Return form. Required: sale (invoice ref), items (each with product name/SKU, quantity and condition resalable|damaged|defective|expired|other) and reason (customer return | damaged | wrong product | defective | wrong size | other). Optional: return_date (default today), notes, refund_method (cash, bank transfer, cheque, mobile money or store credit — omit to owe the refund), payment_account, refund_reference_no. Resalable stock goes back on the shelf; the sale\'s totals, balance and journals are recomputed; a paid refund creates a pending payout when cash cannot be confirmed. First call previews the lines and issues a confirm_token — show the preview and wait for explicit confirmation. Requires sales.return or sales_returns.manage.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => 'e.g. [{"product":"Paracetamol 500mg","quantity":2,"condition":"resalable"}] — products must be on the invoice; run sale_returnable_items first'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'customer return | damaged | wrong product | defective | wrong size | other'],
                'return_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'notes' => ['type' => 'string'],
                'refund_method' => ['type' => 'string', 'description' => 'cash | cash unlinked | bank transfer | cheque | mobile money | store credit — omit when nothing is being paid back yet'],
                'payment_account' => ['type' => 'string', 'description' => 'Payout account name or number (Accounting module)'],
                'refund_reference_no' => ['type' => 'string', 'description' => 'External reference — e.g. a mobile-money transaction id'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse the SAME value if retrying so no duplicate return is created'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['sales.return', 'sales_returns.manage'], 'handler' => 't_create_sales_return',
        ],
        'cancel_sales_return' => [
            'description' => 'Cancel a completed sales return — reverses it honestly: restocked items come back out of stock, the invoice totals/balance are restored and the refund (and its journal) is reversed. Only completed returns cancel; a refund already marked PAID blocks it until resolved on the page. First call previews the reversal and issues a confirm_token. Requires sales_returns.manage.',
            'parameters' => [
                'return_ref' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales_returns.manage', 'handler' => 't_cancel_sales_return',
        ],
        'mark_refund_paid' => [
            'description' => 'Settle a PENDING refund — the "mark paid" action on a non-cash refund: the money actually left now and the settlement journal posts. Optional: payment_account (name or number), reference_no, paid_at. Only pending refunds on completed returns qualify. First call previews and issues a confirm_token. Requires sales_returns.manage.',
            'parameters' => [
                'refund' => ['type' => 'string', 'required' => true, 'description' => 'Refund number e.g. RF-2026-00002'],
                'payment_account' => ['type' => 'string', 'description' => 'Payout account name or number'],
                'reference_no' => ['type' => 'string'],
                'paid_at' => ['type' => 'string', 'description' => 'Y-m-d — when the money left, default now'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales_returns.manage', 'handler' => 't_mark_refund_paid',
        ],
        'get_sales_returns_guide' => [
            'description' => 'Complete Sales Returns page guide: how returns relate to invoices, the returnable-items pre-flight, conditions and reasons, how refund methods behave (cash payout vs pending payout vs store credit vs still-owed), what cancellation reverses, the exchange flow, scoping, and what stays on the page (PDF credit note, exports).',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_sales_returns_guide',
        ],
    ];

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    private function t_list_sales_returns(array $a, $user): array
    {
        $params = array_filter([
            'status' => isset($a['status']) ? $this->posCode($a['status']) : null,
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'sort' => $a['sort'] ?? null,
            'dir' => $a['dir'] ?? null,
            'page' => $a['page'] ?? null,
            'per_page' => min(max((int) ($a['per_page'] ?? 15), 1), 50),
        ], fn ($v) => $v !== null);

        if (! empty($a['sale'])) {
            $sale = $this->resolveSale((string) $a['sale']);
            if (! $sale instanceof Sale) {
                return $this->docResolutionMiss($sale, 'sale', $a['sale']);
            }
            $params['sale_id'] = $sale->id;
        }
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof \App\Models\POSbot\Customer) {
                return $this->docResolutionMiss($c, 'customer', $a['customer']);
            }
            $params['customer_id'] = $c->id;
        }
        $branch = $this->docBranch($a);
        if (is_array($branch)) {
            return $branch;
        }
        if ($branch !== null) {
            $params['branch_id'] = $branch;
        }

        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)
            ->index(Request::create('/api/sales-returns', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($r) => [
            'return_number' => $r['return_number'],
            'invoice' => $r['original_sale']['invoice_no'] ?? null,
            'customer' => $r['customer']['name'] ?? 'Walk-in',
            'branch' => $r['branch']['name'] ?? 'Company-level',
            'return_date' => $r['return_date'],
            'return_total' => (float) $r['return_total'],
            'refund' => (float) $r['refund_amount'],
            'refund_method' => $this->posLabel($r['refund_method'] ?? ''),
            'status' => $this->posLabel($r['status']),
            'added_by' => $r['creator']['name'] ?? null,
        ])->all();

        return [
            'summary' => ($body['total'] ?? count($rows)) . ' sales return(s) found.',
            'table' => self::tbl(
                [$this->col('return_number', 'Return No.'), $this->col('invoice', 'Invoice'),
                    $this->col('customer', 'Customer'), $this->col('branch', 'Branch'),
                    $this->col('return_date', 'Return date', 'date'), $this->col('return_total', 'Return total', 'currency'),
                    $this->col('refund', 'Refund', 'currency'), $this->col('refund_method', 'Refund method'),
                    $this->col('status', 'Status'), $this->col('added_by', 'Added by')],
                $rows
            ),
            'data' => ['total' => $body['total'] ?? count($rows), 'page' => $body['current_page'] ?? 1, 'last_page' => $body['last_page'] ?? 1],
        ];
    }

    private function t_get_sales_return(array $a, $user): array
    {
        $ret = $this->resolveReturn(trim((string) ($a['return_ref'] ?? '')));
        if (! $ret instanceof SalesReturn) {
            return $this->returnResolutionMiss($ret, $a['return_ref'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)->show($ret));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $items = array_map(fn ($i) => [
            'product' => ($i['product']['name'] ?? '?') . ' [' . ($i['product']['sku'] ?? '?') . ']',
            'quantity' => (float) $i['quantity'],
            'condition' => $this->posLabel($i['return_condition'] ?? $i['condition'] ?? ''),
            'batch' => $i['batch']['batch_number'] ?? null,
            'unit_price' => (float) ($i['unit_price'] ?? 0),
            'line_total' => (float) ($i['line_total'] ?? 0),
        ], $d['items'] ?? []);
        $refund = $d['refund'] ?? null;

        return [
            'summary' => "{$d['return_number']} — {$this->posLabel($d['status'])}: " . count($items) . ' line(s), '
                . round((float) $d['return_total'], 2) . ' ' . $this->currency() . ' returned against invoice '
                . ($d['original_sale']['invoice_no'] ?? '?')
                . '. Refund of ' . round((float) $d['refund_amount'], 2)
                . ($refund ? ' (' . $this->posLabel($refund['payment_method'] ?? '') . ', ' . $this->posLabel($refund['status'] ?? '') . ')' : ' — none owed')
                . '.',
            'data' => [
                'return_number' => $d['return_number'], 'status' => $this->posLabel($d['status']),
                'invoice' => $d['original_sale']['invoice_no'] ?? null,
                'return_total' => $d['return_total'], 'refund_amount' => $d['refund_amount'],
                'refund' => $refund ? [
                    'refund_no' => $refund['refund_no'] ?? null,
                    'amount' => $refund['amount'] ?? null,
                    'method' => $this->posLabel($refund['payment_method'] ?? ''),
                    'status' => $this->posLabel($refund['status'] ?? ''),
                ] : null,
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('quantity', 'Qty', 'number'),
                    $this->col('condition', 'Condition'), $this->col('batch', 'Batch'),
                    $this->col('unit_price', 'Unit price', 'currency'), $this->col('line_total', 'Line total', 'currency')],
                $items
            ),
        ];
    }

    private function t_sale_returnable_items(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)->returnable($sale));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $rows = collect($d['items'] ?? [])->map(fn ($i) => [
            'product' => ($i['product_name'] ?? '?') . ' [' . ($i['sku'] ?? '?') . ']',
            'batch' => $i['batch_number'] ?? null,
            'sold' => (float) $i['original_qty'],
            'already_returned' => (float) $i['already_returned'],
            'returnable' => (float) $i['returnable'],
            'unit_price' => (float) $i['unit_price'],
        ])->all();

        return [
            'summary' => 'Returnable check on ' . ($d['sale']['invoice_no'] ?? $sale->invoice_no) . ' (' . ($d['sale']['customer']['name'] ?? 'Walk-in')
                . '): ' . collect($rows)->sum('returnable') . ' unit(s) still returnable across ' . count($rows) . ' line(s).'
                . ' Pass these product names + quantities to create_sales_return.',
            'data' => ['invoice_no' => $d['sale']['invoice_no'] ?? null, 'customer' => $d['sale']['customer']['name'] ?? null,
                'credit_balance' => $d['sale']['customer']['credit_balance'] ?? null],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('batch', 'Batch'),
                    $this->col('sold', 'Sold', 'number'), $this->col('already_returned', 'Already returned', 'number'),
                    $this->col('returnable', 'Returnable', 'number'), $this->col('unit_price', 'Unit price', 'currency')],
                $rows
            ),
        ];
    }

    // ---------------------------------------------------------------
    // Writes — preview → confirm_token → replay the real controller
    // ---------------------------------------------------------------

    private function t_create_sales_return(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }

        // The page's own pre-flight — refuse before a token is ever minted.
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)->returnable($sale));
        if (is_array($res)) {
            return $res;
        }
        $returnable = collect($res->getData(true)['data']['items'] ?? []);

        $itemsIn = $a['items'] ?? [];
        if (! is_array($itemsIn) || $itemsIn === []) {
            return ['summary' => 'Tell me what is coming back — e.g. items=[{"product":"Paracetamol 500mg","quantity":2,"condition":"resalable"}]. Run sale_returnable_items first if unsure what is on the invoice.'];
        }

        $reason = self::RETURN_REASONS[mb_strtolower(trim((string) ($a['reason'] ?? '')))] ?? null;
        if (! $reason) {
            return ['summary' => "Give the return reason — customer return, damaged, wrong product, defective, wrong size or other."];
        }

        $lines = [];
        $problems = [];
        foreach ($itemsIn as $i => $line) {
            $label = mb_strtolower(trim((string) ($line['product'] ?? $line['name'] ?? $line['sku'] ?? '')));
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? 0);
            $cond = self::RETURN_CONDITIONS[mb_strtolower(trim((string) ($line['condition'] ?? 'resalable')))] ?? null;
            if ($label === '' || $qty <= 0) {
                $problems[] = 'line ' . ($i + 1) . ' needs a product name and a positive quantity';
                continue;
            }
            if (! $cond) {
                $problems[] = "line " . ($i + 1) . ": unknown condition — resalable, damaged, defective, expired or other";
                continue;
            }
            $match = $returnable->first(fn ($r) =>
                mb_strtolower((string) $r['sku']) === $label
                || mb_strtolower((string) $r['product_name']) === $label
                || str_contains(mb_strtolower((string) $r['product_name']), $label)
                || str_contains(mb_strtolower((string) $r['sku']), $label));
            if (! $match) {
                $problems[] = "'{$label}' is not a line on {$sale->invoice_no} — invoice carries: " . $returnable->map(fn ($r) => $r['product_name'])->implode(', ');
                continue;
            }
            if ($qty > (float) $match['returnable'] + 0.0001) {
                $problems[] = "{$match['product_name']}: {$qty} requested but only {$match['returnable']} returnable"
                    . ((float) $match['already_returned'] > 0 ? " ({$match['already_returned']} already returned)" : '');
                continue;
            }
            $lines[] = ['sale_item_id' => $match['sale_item_id'], 'quantity' => $qty, 'condition' => $cond,
                '_label' => "{$match['product_name']} × {$qty} ({$this->posLabel($cond)})"];
        }
        if ($problems) {
            return ['summary' => 'Cannot process this return: ' . implode('; ', $problems) . '. Nothing was recorded.'];
        }

        $method = null;
        if ($m = trim((string) ($a['refund_method'] ?? ''))) {
            $method = $this->salePaymentMethod($m);
            if (! $method) {
                return ['summary' => "Unknown refund method '{$m}' — cash, cash unlinked, bank transfer, cheque, mobile money or store credit."];
            }
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $sale->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }

        $payload = \Illuminate\Support\Arr::whereNotNull([
            'client_request_id' => $a['client_request_id'] ?? null,
            'sale_id' => $sale->id,
            'return_date' => trim((string) ($a['return_date'] ?? '')) !== '' ? trim((string) $a['return_date']) : today()->toDateString(),
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, '_label'), $lines),
            'reason' => $reason,
            'notes' => $a['notes'] ?? null,
            'refund_method' => $method,
            'payment_account_id' => $accountId,
            'refund_reference_no' => $a['refund_reference_no'] ?? null,
        ]);

        $scope = 'salesreturn:' . $sale->id . ':' . $sale->updated_at . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'create_sales_return', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — no return recorded yet: return ' . count($lines) . ' line(s) against ' . $sale->invoice_no
                    . ' (' . ($sale->customer?->name ?? 'Walk-in') . ') — ' . collect($lines)->pluck('_label')->implode('; ')
                    . '. Reason: ' . $this->posLabel($reason)
                    . ($method ? '; refund via ' . $this->posLabel($method) : '; no refund paid out now')
                    . '. Resalable items go back into stock; the invoice totals, balance and journals are recomputed. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'lines' => collect($lines)->pluck('_label')->all(),
                    'reason' => $this->posLabel($reason),
                    'refund_method' => $method ? $this->posLabel($method) : null,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'create_sales_return', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        if (empty($payload['client_request_id'])) {
            $payload['client_request_id'] = 'assist-return-' . substr(hash('sha256', $sale->id . json_encode($payload) . $user->id), 0, 16);
        }
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)
            ->store(Request::create('/api/sales-returns', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $cur = $this->currency();

        return [
            'summary' => "Return {$d['return_number']} processed against {$d['original_sale_invoice']} — return total "
                . round((float) ($d['return_total'] ?? 0), 2) . " {$cur}; invoice now nets "
                . round((float) ($d['net_sale_total'] ?? 0), 2) . " {$cur}"
                . ((float) ($d['refund_required'] ?? 0) > 0
                    ? ', refund ' . round((float) $d['refund_required'], 2) . " {$cur} via " . $this->posLabel($d['refund_method'] ?? '')
                    : ', no refund payout needed')
                . '. ' . (! empty($res->getData(true)['replayed']) ? '[idempotent replay — it was already recorded]' : 'Stock and journals updated.'),
            'data' => [
                'return_number' => $d['return_number'] ?? null,
                'return_total' => $d['return_total'] ?? null,
                'refund' => $d['refund_required'] ?? null,
                'refund_method' => $this->posLabel($d['refund_method'] ?? ''),
                'sale_status' => $this->posLabel($d['sale_status'] ?? ''),
                'payment_status' => $this->posLabel($d['payment_status'] ?? ''),
                'replayed' => ! empty($res->getData(true)['replayed']),
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.sales_returns', 'label' => 'Open Sales Returns'],
        ];
    }

    private function t_cancel_sales_return(array $a, $user): array
    {
        $ret = $this->resolveReturn(trim((string) ($a['return_ref'] ?? '')));
        if (! $ret instanceof SalesReturn) {
            return $this->returnResolutionMiss($ret, $a['return_ref'] ?? '');
        }
        if ($ret->status !== 'COMPLETED') {
            return ['summary' => "{$ret->return_number} is {$this->posLabel($ret->status)} — only completed returns can be cancelled."];
        }
        // NOTE: do NOT eager-load `items` — the service's cancelReturn walks
        // `$salesReturn->items` and a partial-column load would leave
        // return_condition null, silently skipping the stock reversal.
        $ret->loadMissing('refund:id,sales_return_id,status,amount,payment_method');
        $itemCount = $ret->items()->count();

        $scope = 'returncancel:' . $ret->id . ':' . $ret->updated_at;
        if (! self::confirmTokenValid($a, 'cancel_sales_return', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not cancelled yet: cancelling {$ret->return_number} reverses the whole return — "
                    . $itemCount . ' restocked line(s) come back OUT of stock, the invoice totals and balance are restored'
                    . ($ret->refund ? ', and refund ' . ($ret->refund->refund_no ?? '') . ' of ' . round((float) $ret->refund->amount, 2) . ' ' . $this->currency()
                        . ' (' . $this->posLabel($ret->refund->status) . ') is reversed' : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'return_number' => $ret->return_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'cancel_sales_return', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)->cancel($ret));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Return {$ret->return_number} cancelled — stock, refund and invoice totals reversed. The audit trail keeps the full story."];
    }

    private function t_mark_refund_paid(array $a, $user): array
    {
        $ref = trim((string) ($a['refund'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which refund? Give its number — e.g. refund=RF-2026-00002 (see the refund block in get_sales_return).'];
        }
        $refund = SaleRefund::query()->whereRaw('LOWER(refund_no) = ?', [mb_strtolower($ref)])
            ->orWhere('refund_no', 'like', "%{$ref}%")->orderByDesc('id')->first();
        if (! $refund) {
            return ['summary' => "No refund matching '{$ref}' found in your company or branch slice."];
        }
        $refund->loadMissing('salesReturn:id,return_number,status');
        if ($refund->status !== 'PENDING') {
            return ['summary' => "Refund {$refund->refund_no} is {$this->posLabel($refund->status)} — only pending refunds can be marked paid."];
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $refund->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        $payload = \Illuminate\Support\Arr::whereNotNull([
            'payment_account_id' => $accountId,
            'reference_no' => $a['reference_no'] ?? null,
            'paid_at' => $a['paid_at'] ?? null,
        ]);

        $scope = 'refundpay:' . $refund->id . ':' . $refund->updated_at . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'mark_refund_paid', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not settled yet: mark refund {$refund->refund_no} of "
                    . round((float) $refund->amount, 2) . ' ' . $this->currency()
                    . ' (' . $this->posLabel($refund->payment_method ?? '') . ', on ' . ($refund->salesReturn->return_number ?? 'a return') . ')'
                    . ' as paid — the payout journal posts. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'refund_no' => $refund->refund_no, 'amount' => (float) $refund->amount,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'mark_refund_paid', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(SalesReturnController::class)
            ->markRefundPaid(Request::create('/api/sale-refunds/' . $refund->id . '/mark-paid', 'POST', $payload), $refund));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Refund {$refund->refund_no} marked paid — " . round((float) $refund->amount, 2) . ' ' . $this->currency() . ' settled and the journal posted.'];
    }

    private function t_get_sales_returns_guide(array $a, $user): array
    {
        return array_filter(['summary' => 'Sales Returns — returning items from completed invoices, with refunds.', 'title' => 'Sales Returns — complete guide', 'steps' => [
            'A sales return reverses part (or all) of a COMPLETED invoice: items come back, the invoice totals shrink, and the customer is refunded, credited or left owed. Walk-in sales return too — no named customer needed.',
            'WORKFLOW: 1) sale_returnable_items on the invoice — it lists each line with sold, already-returned and still-returnable quantities (never guess these). 2) create_sales_return with the lines, a condition per line and a reason. 3) After confirm, resalable stock goes back on the shelf, the invoice re-totals and journals re-post.',
            'CONDITIONS per line: resalable (goes back into stock) | damaged | defective | expired | other (non-resalable conditions are written into stock as damaged-side movements — they do not inflate sellable stock).',
            'REASON (one per return): customer return | damaged | wrong product | defective | wrong size | other.',
            'REFUNDS: omit refund_method to owe the customer (refund stays pending). cash pays out of an open drawer now; bank transfer/cheque/mobile money record a pending payout you settle later with mark_refund_paid; store credit lands on the customer\'s credit balance for future purchases.',
            'CANCEL: cancel_sales_return reverses a completed return honestly — restocked items come back out, totals restore, refund reverses. A refund already marked PAID blocks cancellation — settle that on the page first.',
            'EXCHANGES (swap for a different product) run through the terminal\'s exchange flow — a return plus a new sale in one step; that stays page-side.',
            'SCOPE: returns belong to the original sale\'s branch — a branch-restricted user only sees and processes returns in their slice. The payout account must match the sale\'s branch or be company-level.',
            'Everything is audited (module pos) — record_history on the invoice or the return number shows who did what.',
            'Page-side only: the return PDF / credit note download and CSV/PDF exports — the assistant cannot deliver files.',
        ], 'action' => $user->hasPermission(['sales.return', 'sales_returns.manage']) ? ['type' => 'navigate', 'key' => 'pos.sales_returns', 'label' => 'Open Sales Returns'] : null], fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------
    // Resolution helpers
    // ---------------------------------------------------------------

    private function resolveReturn(string $ref): SalesReturn|\Illuminate\Support\Collection|null
    {
        if ($ref === '') {
            return null;
        }
        if (is_numeric($ref)) {
            return SalesReturn::query()->find((int) $ref);
        }
        $exact = SalesReturn::query()->whereRaw('LOWER(return_number) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = SalesReturn::query()->where('return_number', 'like', "%{$ref}%")->orderByDesc('return_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function returnResolutionMiss($hit, $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several returns match '{$ref}' — which one? " . $hit->map(fn ($m) => $m->return_number)->implode(', ')];
        }
        return ['summary' => "No sales return matching '{$ref}' found in this company or your branch slice."];
    }
}
