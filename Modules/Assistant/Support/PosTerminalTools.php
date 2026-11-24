<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\POSbot\PosHoldController;
use App\Http\Controllers\POSbot\PosRegisterController;
use App\Http\Controllers\POSbot\SaleController;
use App\Models\POSbot\Customer;
use App\Models\POSbot\PosHold;
use App\Models\POSbot\PosRegister;
use Illuminate\Http\Request;

trait PosTerminalTools
{
    private const POS_TERMINAL_TOOLS = [
        'pos_checkout' => [
            'description' => 'Ring up a sale NOW — the terminal\'s Pay button: a COMPLETED invoice, stock deducted, journals posted, receipt number minted. items required — each line needs product (name/SKU), quantity, optional unit_price (defaults to the product\'s retail — or wholesale — price), per-line discount none|fixed|percentage + discount_value and per-line tax by rate name. Optional: customer (Walk-in when omitted), price_type, sale_date, notes, invoice discount, order tax, promo_codes, points_to_redeem. Payment: payment_method cash|cash unlinked|bank transfer|cheque|mobile money|store credit (cash needs an open register — check pos_active_register first); payment_amount defaults to the computed total (cash overpay becomes change); or payment_method="pay later" for a credit sale (the credit limit gate applies). First call previews the computed totals and issues a confirm_token — a preview sells NOTHING. Requires sales.create.',
            'parameters' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => '[{"product":"Paracetamol","quantity":2,"unit_price":5.0,"discount_type":"percentage","discount_value":5,"tax":"VAT 16%"}]'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code/phone — omit for Walk-in'],
                'price_type' => ['type' => 'string', 'description' => 'retail (default) | wholesale'],
                'sale_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'notes' => ['type' => 'string'],
                'invoice_discount_type' => ['type' => 'string', 'description' => 'none | fixed | percentage'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax' => ['type' => 'string', 'description' => 'Order-level tax rate name, e.g. "Service Tax 5%"'],
                'promo_codes' => ['type' => 'array', 'items' => ['type' => 'string']],
                'points_to_redeem' => ['type' => 'integer', 'description' => 'Loyalty points the customer spends on this sale'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | cash unlinked | bank transfer | cheque | mobile money | store credit | pay later (credit sale)'],
                'payment_amount' => ['type' => 'number', 'description' => 'Amount tendered — defaults to the computed total'],
                'payment_account' => ['type' => 'string', 'description' => 'Receiving account name or number (non-cash)'],
                'payment_reference' => ['type' => 'string', 'description' => 'External reference — e.g. mobile-money transaction id'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse the SAME value if retrying so no duplicate sale is created'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.create', 'handler' => 't_pos_checkout',
        ],
        'pos_active_register' => [
            'description' => 'Is a register open for YOU right now, and at which branch — opening float, cash movements, expected cash so far. Check this before a cash checkout (cash refuses without an open drawer) or before opening/closing. Requires pos_terminal.view, pos_register.view or pos_reports.registry.',
            'parameters' => [],
            'permission' => ['pos_terminal.view', 'pos_register.view', 'pos_reports.registry'], 'handler' => 't_pos_active_register',
        ],
        'open_register' => [
            'description' => 'Open your cash register for the day — the terminal\'s Open Register dialog. Optional: opening_float (counted starting cash, default 0), payment_account (the account cash lands in), opening_notes, branch (for users who must pick a location). First call previews and issues a confirm_token. Requires pos_register.manage.',
            'parameters' => [
                'opening_float' => ['type' => 'number'],
                'payment_account' => ['type' => 'string', 'description' => 'Account name or number the drawer settles to'],
                'opening_notes' => ['type' => 'string'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — only needed when asked to pick a location'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'pos_register.manage', 'handler' => 't_open_register',
        ],
        'close_register' => [
            'description' => 'Close YOUR open register — the Z-report moment: counted cash is compared to expected cash and a variance (over/short) posts to the journals. closing_cash_count required (the physical count); optional closing_notes. Only YOUR register can be closed, same as the page. First call previews expected-vs-counted and issues a confirm_token. Requires pos_register.manage.',
            'parameters' => [
                'closing_cash_count' => ['type' => 'number', 'required' => true, 'description' => 'The physical cash count in the drawer'],
                'closing_notes' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'pos_register.manage', 'handler' => 't_close_register',
        ],
        'register_cash_movement' => [
            'description' => 'Cash pay-in or pay-out on YOUR open register — the terminal\'s cash movement dialog. type payin|payout + amount required; payouts ALWAYS need a reason (the controller refuses without one) and can never exceed the cash in the drawer. Optional: payment_account (drawer side), contra_account (where the money goes — e.g. "Petty cash", "Owner drawings"), reason. First call previews and issues a confirm_token. Requires pos_register.manage.',
            'parameters' => [
                'type' => ['type' => 'string', 'required' => true, 'description' => 'payin | payout'],
                'amount' => ['type' => 'number', 'required' => true],
                'reason' => ['type' => 'string', 'description' => 'Required for payouts — e.g. "bank deposit", "supplier cash"'],
                'payment_account' => ['type' => 'string'],
                'contra_account' => ['type' => 'string', 'description' => 'Counterpart account name or number'],
                'client_request_id' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'pos_register.manage', 'handler' => 't_register_cash_movement',
        ],
        'hold_sale' => [
            'description' => 'Park the current cart — the terminal\'s Hold button: the sale waits on the holds queue with everything preserved (items, customer, discounts, price type) until it is resumed at the till. items required — product name/SKU + quantity, optional unit_price and discount. Optional: customer, price_type, sale_date, notes. This is NOT a draft sale — no stock moves, no invoice number. First call previews and issues a confirm_token. Requires pos_holds.manage or pos_terminal.view.',
            'parameters' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true],
                'customer' => ['type' => 'string'],
                'price_type' => ['type' => 'string', 'description' => 'retail | wholesale'],
                'sale_date' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['pos_holds.manage', 'pos_terminal.view'], 'handler' => 't_hold_sale',
        ],
        'get_pos_hold' => [
            'description' => 'One held cart by its hold reference — the parked lines, customer, price type and notes, ready to resume at the terminal. Requires pos_holds.view or pos_terminal.view.',
            'parameters' => ['hold' => ['type' => 'string', 'required' => true, 'description' => 'Hold reference — e.g. HOLD-0007 (see held_sales)']],
            'permission' => ['pos_holds.view', 'pos_terminal.view'], 'handler' => 't_get_pos_hold',
        ],
        'delete_pos_hold' => [
            'description' => 'Discard a held cart — the trash icon on the holds list. The parked sale is gone (no stock or ledger ever moved for it). First call previews and issues a confirm_token. Requires pos_holds.manage or pos_terminal.view.',
            'parameters' => [
                'hold' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['pos_holds.manage', 'pos_terminal.view'], 'handler' => 't_delete_pos_hold',
        ],
        'get_pos_terminal_guide' => [
            'description' => 'Complete POS Terminal guide: the ring-up flow (cart → checkout → receipt), pay-now vs pay-later vs save-as-draft vs hold, register open/close/cash movements, offline behavior, price types, promos and loyalty at the till — and which parts are physically page-side (scanning, printing, unlocking).',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_pos_terminal_guide',
        ],
    ];

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    private function t_pos_active_register(array $a, $user): array
    {
        $res = $this->callSalesEndpoint(fn () => app(PosRegisterController::class)->active());
        if (is_array($res)) {
            return $res;
        }
        $r = $res->getData(true)['data'] ?? null;
        if (! $r) {
            return ['summary' => 'No open register for you right now — open one (open_register) before taking cash, or check whether a different location is expected.'];
        }
        return [
            'summary' => "Register {$r['register_no']} is OPEN for you"
                . (! empty($r['branch']['name']) ? " at {$r['branch']['name']}" : ' (company level)')
                . ' — float ' . round((float) ($r['opening_float'] ?? 0), 2) . ' ' . $this->currency()
                . ', expected cash ' . round((float) ($r['expected_cash'] ?? 0), 2)
                . ', opened ' . ($r['opened_at'] ?? '?') . '.',
            'data' => [
                'register_no' => $r['register_no'], 'status' => 'open',
                'branch' => $r['branch']['name'] ?? 'Company-level',
                'opening_float' => $r['opening_float'] ?? null,
                'expected_cash' => $r['expected_cash'] ?? null,
                'total_sales' => $r['total_sales'] ?? null,
                'opened_at' => $r['opened_at'] ?? null,
            ],
        ];
    }

    private function t_get_pos_hold(array $a, $user): array
    {
        $hold = $this->resolveHold(trim((string) ($a['hold'] ?? '')));
        if (! $hold instanceof PosHold) {
            return $this->holdResolutionMiss($hold, $a['hold'] ?? '');
        }
        $cart = $hold->cart_payload ?? [];
        $items = collect($cart['items'] ?? [])->map(fn ($i) => [
            'product' => ($i['product_name'] ?? (! empty($i['product_id']) ? "Product #{$i['product_id']}" : 'Cart line'))
                . (isset($i['product_sku']) ? " [{$i['product_sku']}]" : ''),
            'quantity' => (float) ($i['quantity'] ?? 0),
            'unit_price' => (float) ($i['unit_price'] ?? 0),
            'discount' => ($i['discount_type'] ?? 'NONE') !== 'NONE'
                ? $this->posLabel($i['discount_type']) . ' ' . ($i['discount_value'] ?? 0) : null,
        ])->all();
        return [
            'summary' => "{$hold->hold_reference} — " . count($items) . ' parked line(s)'
                . ($hold->customer ? ' for ' . $hold->customer->name : ' (Walk-in)')
                . ', total ' . round((float) $hold->grand_total, 2) . ' ' . $this->currency()
                . ', parked ' . $hold->created_at . '. Resume it at the terminal (held sales list) — holding never moved stock.',
            'data' => [
                'hold_reference' => $hold->hold_reference,
                'customer' => $hold->customer?->name,
                'grand_total' => $hold->grand_total,
                'price_type' => $cart['price_type'] ?? null,
                'notes' => $hold->notes,
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('quantity', 'Qty', 'number'),
                    $this->col('unit_price', 'Unit price', 'currency'), $this->col('discount', 'Discount')],
                $items
            ),
        ];
    }

    // ---------------------------------------------------------------
    // Checkout — the terminal's Pay button
    // ---------------------------------------------------------------

    private function t_pos_checkout(array $a, $user): array
    {
        $priceType = strtolower(trim((string) ($a['price_type'] ?? 'retail'))) === 'wholesale' ? 'wholesale' : 'retail';

        $resolved = $this->resolveDocLines(is_array($a['items'] ?? null) ? $a['items'] : [], $priceType);
        if (! empty($resolved['unresolved'])) {
            return ['summary' => 'Could not resolve: ' . implode('; ', $resolved['unresolved']) . '. Nothing was sold — re-check the names and try again.'];
        }
        if (empty($resolved['lines'])) {
            return ['summary' => 'Tell me the items — e.g. items=[{"product":"Paracetamol 500mg","quantity":2}].'];
        }
        $lines = $resolved['lines'];

        $customer = null;
        if ($ref = trim((string) ($a['customer'] ?? ''))) {
            $customer = $this->resolveCustomer($ref);
            if (! $customer instanceof Customer) {
                return $this->docResolutionMiss($customer, 'customer', $ref);
            }
        }

        // Payment — "pay later" / "credit" = the save-as-due path.
        $rawMethod = trim((string) ($a['payment_method'] ?? 'cash'));
        $payLater = in_array(mb_strtolower(str_replace(['_', '-'], ' ', $rawMethod)), ['pay later', 'credit', 'on credit', 'due', 'save as due', 'unpaid'], true);
        $method = $payLater ? null : $this->salePaymentMethod($rawMethod);
        if (! $payLater && ! $method) {
            return ['summary' => "Unknown payment method '{$rawMethod}' — cash, cash unlinked, bank transfer, cheque, mobile money, store credit, or 'pay later'."];
        }
        if ($payLater && ! $customer) {
            return ['summary' => 'A pay-later (credit) sale needs a named customer — Walk-in cannot owe. Say which customer.'];
        }
        if ($method === 'STORE_CREDIT' && ! $customer) {
            return ['summary' => 'Store credit needs a named customer — Walk-in has no credit balance.'];
        }

        $branchId = session('current_branch_id') ? (int) session('current_branch_id') : null;
        if (in_array($method, ['CASH', 'CASH_UNLINKED'], true)) {
            try {
                PosRegister::assertDrawerForCash($method, $branchId);
            } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
                $msg = json_decode($e->getResponse()->getContent(), true)['message'] ?? 'An open register is required for cash.';
                return ['summary' => "Cannot take cash — {$msg} Open a register first (open_register) or take a non-cash method."];
            }
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $branchId);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }

        $discType = strtoupper(trim((string) ($a['invoice_discount_type'] ?? 'NONE')));
        $discType = in_array($discType, ['FIXED', 'PERCENTAGE'], true) ? $discType : 'NONE';
        $discValue = $discType === 'NONE' ? 0.0 : max(0.0, (float) ($a['invoice_discount_value'] ?? 0));

        $orderTaxId = null;
        $orderTaxRate = 0.0;
        if ($ref = trim((string) ($a['order_tax'] ?? ''))) {
            $t = $this->resolveTaxRate($ref);
            if (is_array($t)) {
                return $t;
            }
            $orderTaxId = $t->id;
            $orderTaxRate = (float) $t->rate;
        }

        $totals = $this->docTotals($lines, $discType, $discValue, $orderTaxRate);
        $grand = (float) $totals['grand_total'];
        $paymentAmount = isset($a['payment_amount']) && is_numeric($a['payment_amount'])
            ? (float) $a['payment_amount'] : round($grand, 4);

        // Credit gate pre-flight on the unpaid remainder — same rule the
        // controller applies at write time.
        $expectedDue = $payLater ? $grand : max(0.0, $grand - min($paymentAmount, $grand));
        if ($expectedDue > 0.0001 && ($block = $this->docCreditBlock($customer?->id, $expectedDue, 'checkout'))) {
            return $block;
        }

        $payload = \Illuminate\Support\Arr::whereNotNull([
            'client_request_id' => $a['client_request_id'] ?? null,
            'sale_date' => trim((string) ($a['sale_date'] ?? '')) !== '' ? trim((string) $a['sale_date']) : today()->toDateString(),
            'price_type' => $priceType,
            'status' => 'COMPLETED',
            'notes' => $a['notes'] ?? null,
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, ['_product', '_item_tax']), $lines),
            'invoice_discount_type' => $discType,
            'invoice_discount_value' => $discValue,
            'order_tax_rate_id' => $orderTaxId,
            'promo_codes' => ! empty($a['promo_codes']) && is_array($a['promo_codes']) ? array_values($a['promo_codes']) : null,
            'points_to_redeem' => ! empty($a['points_to_redeem']) ? (int) $a['points_to_redeem'] : null,
            'payment' => [
                'enabled' => ! $payLater,
                'method' => $method,
                'payment_account_id' => $accountId,
                'reference_no' => $a['payment_reference'] ?? null,
                'amount' => $paymentAmount,
                'date' => trim((string) ($a['sale_date'] ?? '')) !== '' ? trim((string) $a['sale_date']) : today()->toDateString(),
            ],
        ]);
        $payload['customer_id'] = $customer?->id; // the controller reads the key unguarded — null = Walk-in

        $scope = 'poscheckout:' . md5(json_encode($payload) . $customer?->id . $user->id);
        if (! self::confirmTokenValid($a, 'pos_checkout', $scope, $user)) {
            $cur = $this->currency();
            return [
                'summary' => "PREVIEW ONLY — nothing sold yet: " . count($lines) . ' line(s), estimated total '
                    . round($grand, 2) . " {$cur} for " . ($customer?->name ?? 'Walk-in')
                    . ($payLater ? ' — PAY LATER, the full amount becomes customer credit' : " — " . round($paymentAmount, 2) . " {$cur} via " . $this->posLabel($method)
                        . ($paymentAmount > $grand + 0.0001 ? ' (change ' . round($paymentAmount - $grand, 2) . ')' : ''))
                    . '. Completing mints an invoice, deducts stock and posts journals. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'estimated_grand_total' => round($grand, 4),
                    'payment' => $payLater ? 'pay later (credit)' : $this->posLabel($method),
                    'preview_lines' => $totals['preview_lines'],
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'pos_checkout', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        if (empty($payload['client_request_id'])) {
            $payload['client_request_id'] = 'assist-pos-' . substr(hash('sha256', json_encode($payload) . $user->id), 0, 16);
        }
        $res = $this->callSalesEndpoint(fn () => app(SaleController::class)
            ->store(Request::create('/api/sales', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $cur = $this->currency();
        $change = collect($d['payments'] ?? [])->sum(fn ($p) => (float) ($p['change_given'] ?? 0));

        return [
            'summary' => 'Sale complete — invoice ' . ($d['invoice_no'] ?? '?') . ', total '
                . round((float) ($d['grand_total'] ?? 0), 2) . " {$cur}, "
                . $this->posLabel($d['payment_status'] ?? '')
                . ($change > 0 ? ', change due ' . round($change, 2) . " {$cur}" : '')
                . (! empty($body['replayed']) ? ' [idempotent replay — it was already recorded]' : '')
                . '. Stock deducted and journals posted.',
            'data' => [
                'invoice_no' => $d['invoice_no'] ?? null,
                'grand_total' => $d['grand_total'] ?? null,
                'payment_status' => $this->posLabel($d['payment_status'] ?? ''),
                'balance_due' => $d['balance_due'] ?? null,
                'change_given' => $change > 0 ? $change : null,
                'replayed' => ! empty($body['replayed']),
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.sales', 'label' => 'Open Sales'],
        ];
    }

    // ---------------------------------------------------------------
    // Register lifecycle
    // ---------------------------------------------------------------

    private function t_open_register(array $a, $user): array
    {
        if ($existing = PosRegister::getActiveForUser()) {
            return ['summary' => "You already have register {$existing->register_no} open — close it (close_register) or check pos_active_register first."];
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, session('current_branch_id') ? (int) session('current_branch_id') : null);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        $payload = \Illuminate\Support\Arr::whereNotNull([
            'opening_float' => isset($a['opening_float']) ? max(0.0, (float) $a['opening_float']) : null,
            'payment_account_id' => $accountId,
            'opening_notes' => $a['opening_notes'] ?? null,
        ]);

        $scope = 'regopen:' . $user->id . ':' . json_encode($payload);
        if (! self::confirmTokenValid($a, 'open_register', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — register not opened yet: opening float '
                    . round((float) ($payload['opening_float'] ?? 0), 2) . ' ' . $this->currency()
                    . ' at your current location. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'opening_float' => $payload['opening_float'] ?? 0,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'open_register', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(PosRegisterController::class)
            ->open(Request::create('/api/pos-registers/open', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Register ' . ($d['register_no'] ?? '') . ' opened — float '
            . round((float) ($d['opening_float'] ?? 0), 2) . ' ' . $this->currency() . '. Cash sales can now be taken.'];
    }

    private function t_close_register(array $a, $user): array
    {
        $register = PosRegister::getActiveForUser();
        if (! $register) {
            return ['summary' => 'No open register for you — nothing to close. Check pos_active_register or the registry report for others.'];
        }
        if (! isset($a['closing_cash_count']) || ! is_numeric($a['closing_cash_count'])) {
            return ['summary' => 'Count the drawer first — closing_cash_count is the physical cash in the register right now.'];
        }
        $counted = max(0.0, (float) $a['closing_cash_count']);

        $res = $this->callSalesEndpoint(fn () => app(PosRegisterController::class)->active());
        $expected = is_array($res) ? null : (float) ($res->getData(true)['data']['expected_cash'] ?? 0);
        $variance = round($counted - $expected, 4);

        $scope = 'regclose:' . $register->id . ':' . $counted;
        if (! self::confirmTokenValid($a, 'close_register', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — register {$register->register_no} still open: counted "
                    . round($counted, 2) . ' ' . $this->currency() . ' vs expected ' . round($expected, 2)
                    . ' — variance ' . ($variance >= 0 ? '+' : '') . $variance . ' posts to the journals and the drawer closes. '
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'register_no' => $register->register_no,
                    'expected_cash' => $expected, 'counted' => $counted, 'variance' => $variance,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'close_register', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(PosRegisterController::class)
            ->close(Request::create("/api/pos-registers/{$register->id}/close", 'POST',
                ['closing_cash_count' => $counted, 'closing_notes' => $a['closing_notes'] ?? null]), $register));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Register {$register->register_no} closed — counted " . round($counted, 2)
            . ', variance ' . ($variance >= 0 ? '+' : '') . $variance . ' ' . $this->currency() . ' journaled.'];
    }

    private function t_register_cash_movement(array $a, $user): array
    {
        $register = PosRegister::getActiveForUser();
        if (! $register) {
            return ['summary' => 'No open register for you — open one first (open_register).'];
        }
        $type = strtoupper(trim((string) ($a['type'] ?? '')));
        $type = ['PAYIN' => 'PAYIN', 'IN' => 'PAYIN', 'PAYOUT' => 'PAYOUT', 'OUT' => 'PAYOUT'][$type] ?? null;
        if (! $type) {
            return ['summary' => "type=payin or payout — payin adds cash to the drawer, payout takes it out."];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => 'Tell me the amount — e.g. amount=50.'];
        }
        if ($type === 'PAYOUT' && trim((string) ($a['reason'] ?? '')) === '') {
            return ['summary' => 'A reason is required for cash payouts — e.g. reason="bank deposit".'];
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $register->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        $contraId = null;
        if ($ref = trim((string) ($a['contra_account'] ?? ''))) {
            if (! \App\Support\AccountingPoster::available()) {
                return ['summary' => 'Contra accounts need the Accounting module — record the movement without one.'];
            }
            $acct = \Modules\Accounting\Models\Account::query()
                ->where('company_id', (int) session('current_company_id'))->where('is_active', true)
                ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('account_number', 'like', "%{$ref}%"))
                ->limit(2)->get();
            if ($acct->count() !== 1) {
                return ['summary' => $acct->isEmpty() ? "No account matching '{$ref}'." : "Several accounts match '{$ref}' — be more specific."];
            }
            $contraId = $acct->first()->id;
        }

        $payload = \Illuminate\Support\Arr::whereNotNull([
            'client_request_id' => $a['client_request_id'] ?? null,
            'type' => $type,
            'amount' => $amount,
            'payment_account_id' => $accountId,
            'contra_account_id' => $contraId,
            'reason' => $a['reason'] ?? null,
        ]);
        $scope = 'regmov:' . $register->id . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'register_cash_movement', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — no cash moved yet: ' . ($type === 'PAYIN' ? 'add' : 'remove') . ' '
                    . round($amount, 2) . ' ' . $this->currency() . ($type === 'PAYIN' ? ' to' : ' from')
                    . " register {$register->register_no}" . (! empty($a['reason']) ? " ({$a['reason']})" : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'register_no' => $register->register_no, 'type' => strtolower($type), 'amount' => $amount,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'register_cash_movement', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        if (empty($payload['client_request_id'])) {
            $payload['client_request_id'] = 'assist-regmov-' . substr(hash('sha256', json_encode($payload) . $user->id), 0, 16);
        }
        $res = $this->callSalesEndpoint(fn () => app(PosRegisterController::class)
            ->addMovement(Request::create("/api/pos-registers/{$register->id}/movements", 'POST', $payload), $register));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => ($type === 'PAYIN' ? 'Pay-in' : 'Payout') . ' of ' . round($amount, 2) . ' ' . $this->currency()
            . " recorded on register {$register->register_no}."];
    }

    // ---------------------------------------------------------------
    // Holds
    // ---------------------------------------------------------------

    private function t_hold_sale(array $a, $user): array
    {
        $priceType = strtolower(trim((string) ($a['price_type'] ?? 'retail'))) === 'wholesale' ? 'wholesale' : 'retail';
        $resolved = $this->resolveDocLines(is_array($a['items'] ?? null) ? $a['items'] : [], $priceType);
        if (! empty($resolved['unresolved'])) {
            return ['summary' => 'Could not resolve: ' . implode('; ', $resolved['unresolved']) . '. Nothing was parked.'];
        }
        if (empty($resolved['lines'])) {
            return ['summary' => 'Tell me the items to hold — e.g. items=[{"product":"Paracetamol","quantity":2}].'];
        }

        $customer = null;
        if ($ref = trim((string) ($a['customer'] ?? ''))) {
            $customer = $this->resolveCustomer($ref);
            if (! $customer instanceof Customer) {
                return $this->docResolutionMiss($customer, 'customer', $ref);
            }
        }

        $cartItems = array_map(function ($l) {
            $p = $l['_product'];
            return array_filter([
                'product_id' => $p->id,
                'product_name' => $p->name,
                'product_sku' => $p->sku,
                'quantity' => $l['quantity'],
                'unit_price' => $l['unit_price'],
                'discount_type' => $l['discount_type'],
                'discount_value' => $l['discount_value'],
                'tax_rate_id' => $l['tax_rate_id'] ?? null,
                'track_stock' => $p->track_stock,
            ], fn ($v) => $v !== null);
        }, $resolved['lines']);

        $payload = \Illuminate\Support\Arr::whereNotNull([
            'client_request_id' => $a['client_request_id'] ?? null,
            'customer_id' => $customer?->id,
            'customer_name' => $customer ? null : 'Walk-in Customer',
            'sale_date' => trim((string) ($a['sale_date'] ?? '')) !== '' ? trim((string) $a['sale_date']) : today()->toDateString(),
            'price_type' => $priceType,
            'notes' => $a['notes'] ?? null,
            'cart_payload' => [
                'items' => $cartItems,
                'customer_id' => $customer?->id,
                'sale_date' => today()->toDateString(),
                'price_type' => $priceType,
                'notes' => $a['notes'] ?? '',
            ],
        ]);

        $scope = 'poshold:' . md5(json_encode($payload) . $user->id);
        if (! self::confirmTokenValid($a, 'hold_sale', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — not parked yet: hold ' . count($cartItems) . ' line(s)'
                    . ($customer ? ' for ' . $customer->name : ' (Walk-in)')
                    . ' — ' . collect($resolved['lines'])->map(fn ($l) => "{$l['_product']->name} × {$l['quantity']}")->implode('; ')
                    . '. A hold parks the cart for later at the till — no stock moves, no invoice number. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'hold_sale', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(PosHoldController::class)
            ->store(Request::create('/api/pos-holds', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Cart parked as ' . ($d['hold_reference'] ?? 'a hold')
            . ' — resume it at the terminal from the held sales list. Nothing was sold and no stock moved.'];
    }

    private function t_delete_pos_hold(array $a, $user): array
    {
        $hold = $this->resolveHold(trim((string) ($a['hold'] ?? '')));
        if (! $hold instanceof PosHold) {
            return $this->holdResolutionMiss($hold, $a['hold'] ?? '');
        }
        $scope = 'posholddel:' . $hold->id . ':' . $hold->updated_at;
        if (! self::confirmTokenValid($a, 'delete_pos_hold', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not discarded yet: {$hold->hold_reference} (" . count($hold->cart_payload['items'] ?? []) . ' parked line(s)'
                    . ($hold->customer ? ', ' . $hold->customer->name : '') . ') will be discarded — the parked sale is gone for good. '
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'hold_reference' => $hold->hold_reference,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'delete_pos_hold', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(PosHoldController::class)->destroy($hold));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$hold->hold_reference} discarded — the parked cart is gone."];
    }

    private function t_get_pos_terminal_guide(array $a, $user): array
    {
        return array_filter(['summary' => 'POS Terminal — the till: cart → checkout → receipt.', 'title' => 'POS Terminal — complete guide', 'steps' => [
            'RING UP: pos_checkout is the Pay button — items by product name/SKU + quantity, optional unit price, per-line discount and tax; customer optional (Walk-in). The preview computes the totals; on confirm the invoice mints, stock deducts per FEFO/expiry rules and the journals post — identical to the till.',
            'PAY: cash and unlinked cash need an open register (check pos_active_register — the drawer gate refuses early); overpaid cash returns change. Bank/cheque/mobile money can pin a payment account and reference. Store credit debits the customer\'s balance. "pay later" is the credit sale — it needs a named customer and the credit limit gate applies.',
            'NOT THE SAME: hold_sale parks a cart for later at the till (no stock, no invoice — per-user parked sales). create_sale_draft saves a draft invoice on the Sales list. pos_checkout completes and posts now.',
            'HOLDS: held_sales lists the queue, get_pos_hold shows one cart, delete_pos_hold discards it. Resuming puts it back in a terminal cart — page-side by nature.',
            'REGISTER: open_register starts your drawer (float, optional account/notes); register_cash_movement does pay-ins/pay-outs (payouts always need a reason, never more than the drawer holds); close_register counts the cash and journals the over/short variance. Only YOUR drawer — same as the page.',
            'PRICE TYPES: price_type=wholesale sells at wholesale prices; per-line and invoice-level discounts follow the discount cap; promo_codes and loyalty points apply exactly as at the till.',
            'SCOPE: everything lands at your working branch — checkout stock draws from it, holds and registers belong to it, restricted users can only sell where they are assigned.',
            'IDEMPOTENCY: checkout, holds and movements all accept client_request_id — a retried call can never double-charge, double-park or double-post.',
            'Physically page-side: barcode scanning, receipt/thermal printing, the offline outbox, terminal lock/unlock (a device thing), and resuming a hold into the cart UI.',
            'AUDIT: the sale, the hold, the register day and every cash movement are audited — record_history on the invoice or register number replays it all.',
        ], 'action' => $user->hasPermission(['pos_terminal.view', 'sales.create']) ? ['type' => 'navigate', 'key' => 'pos.terminal', 'label' => 'POS Terminal'] : null], fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------
    // Resolution
    // ---------------------------------------------------------------

    private function resolveHold(string $ref): PosHold|\Illuminate\Support\Collection|null
    {
        if ($ref === '') {
            return null;
        }
        if (is_numeric($ref)) {
            return PosHold::query()->find((int) $ref);
        }
        $exact = PosHold::query()->whereRaw('LOWER(hold_reference) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = PosHold::query()->where('hold_reference', 'like', "%{$ref}%")->orderByDesc('id')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function holdResolutionMiss($hit, $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several holds match '{$ref}' — which one? " . $hit->map(fn ($h) => $h->hold_reference)->implode(', ')];
        }
        return ['summary' => "No held cart matching '{$ref}' in your company or branch slice — check held_sales."];
    }
}
