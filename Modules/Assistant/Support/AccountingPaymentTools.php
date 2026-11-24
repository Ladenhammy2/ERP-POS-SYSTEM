<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;

/**
 * Accounting → Payment accounts & fund transfers — replayed through the
 * real TransferController / PaymentAccountController so leaf-account
 * rules, branch write-scoping, period gates, balance sufficiency,
 * maker-checker, audit writes and idempotency are all the page's own.
 *
 * Semantics the model must explain correctly:
 *   - Transfers, deposits and withdrawals all land as DRAFT journals —
 *     the money only moves when a SECOND user approves the journal via
 *     approve_journal (maker-checker). Say so in every preview.
 *   - deposit_funds credits only equity/liability accounts — a deposit
 *     credited to income would fabricate revenue. withdraw_funds debits
 *     asset/expense/equity/liability — never income.
 *   - link_payment_account assigns the payment's own account and
 *     REPOSTS its journal immediately (no approval step — operational
 *     postings auto-post). Passing "none"/"default" clears the link and
 *     reposts to the tender's default mapping.
 *   - reclassify_suspense posts the correction journal IMMEDIATELY —
 *     also no approval step. The original journal is untouched; the
 *     correction moves the net suspense amount to the chosen account.
 *
 * English contract: payment kinds ("sale payment", "suspense posting"),
 * tender methods and journal states are translated; source_type /
 * source_id / journal_id / branch_id / *_account_id never reach the
 * user — references resolve by payment number, return number or
 * journal number.
 */
trait AccountingPaymentTools
{
    private const ACCOUNTING_PAYMENT_TOOLS = [
        'unlinked_payments' => [
            'description' => 'Accounting → Payment accounts: the "not linked" list — payments recorded without an explicit payment account (sale payments, purchase payments, expense payments, sales-return refunds) plus suspense postings where an unmapped event parked money in Suspense. Each row shows the reference, type, party, tender method, amount, date, location and which account the money currently lands in (a tender default or Suspense). Filter by type ("sale payments", "refunds", "suspense") or search a reference/party. Requires accounting.view.',
            'parameters' => [
                'type' => ['type' => 'string', 'description' => 'all (default) | sale payments | purchase payments | expense payments | refunds | suspense'],
                'search' => ['type' => 'string', 'description' => 'Reference, party or document number fragment'],
            ],
            'permission' => 'accounting.view', 'module' => 'Accounting', 'handler' => 't_unlinked_payments',
        ],
        'payment_method_defaults' => [
            'description' => 'Accounting → Payment accounts: where each tender method (cash, bank transfer, cheque, mobile money) deposits by default — resolved from the tender account mappings. A "not mapped" method falls back to Suspense. Read-only; requires accounting.view.',
            'parameters' => [],
            'permission' => 'accounting.view', 'module' => 'Accounting', 'handler' => 't_payment_method_defaults',
        ],
        'account_transfer' => [
            'description' => 'Accounting → Fund transfer: move money between two accounts — the Account Transfer form. Give from and to (account names or numbers — leaf accounts only, not group headers), amount, optional date (default today, never a future date), memo and location. IMPORTANT: the transfer is saved as a DRAFT journal — it moves no money until a SECOND user approves it via approve_journal (maker-checker, so one person cannot move funds unobserved). First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires journals.create.',
            'parameters' => [
                'from' => ['type' => 'string', 'required' => true, 'description' => 'Account the money leaves — name or number'],
                'to' => ['type' => 'string', 'required' => true, 'description' => 'Account the money arrives in — name or number'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Positive amount'],
                'date' => ['type' => 'string', 'description' => 'Y-m-d — defaults today; cannot be a future date or inside a closed period'],
                'memo' => ['type' => 'string', 'description' => 'What this transfer is for'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level (default: your working branch)'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'journals.create', 'module' => 'Accounting', 'handler' => 't_account_transfer',
        ],
        'deposit_funds' => [
            'description' => 'Accounting → Payment accounts: deposit money INTO a payment account — e.g. an owner contribution banked to the main account, or a loan received. The funding account (the "from") must be an equity or liability account — a deposit credited to an income account would fabricate revenue, so the page refuses it. IMPORTANT: lands as a DRAFT journal — the balance only moves when a second user approves it via approve_journal. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires payments.manage.',
            'parameters' => [
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Payment account receiving the money — name or number (cash drawer, bank, mobile money…)'],
                'from' => ['type' => 'string', 'required' => true, 'description' => 'Where the money comes from — an equity or liability account (e.g. Owner Contributions, a loan payable)'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Positive amount'],
                'date' => ['type' => 'string', 'description' => 'Y-m-d — defaults today; cannot be a future date or inside a closed period'],
                'memo' => ['type' => 'string', 'description' => 'What this deposit is for'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'payments.manage', 'module' => 'Accounting', 'handler' => 't_deposit_funds',
        ],
        'withdraw_funds' => [
            'description' => 'Accounting → Payment accounts: withdraw money FROM a payment account — e.g. owner drawings paid out, a loan repayment, a bank charge. The destination account (the "to") may be an asset, expense, equity or liability account — never income. The payment account must hold enough balance — the guard refuses an overdraw. IMPORTANT: lands as a DRAFT journal — the balance only moves when a second user approves it via approve_journal. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires payments.manage.',
            'parameters' => [
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Payment account paying out — name or number'],
                'to' => ['type' => 'string', 'required' => true, 'description' => 'Where the money goes — an asset, expense, equity or liability account (e.g. Owner Drawings, Bank Charges)'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Positive amount — cannot exceed the account balance'],
                'date' => ['type' => 'string', 'description' => 'Y-m-d — defaults today; cannot be a future date or inside a closed period'],
                'memo' => ['type' => 'string', 'description' => 'What this withdrawal is for'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'payments.manage', 'module' => 'Accounting', 'handler' => 't_withdraw_funds',
        ],
        'link_payment_account' => [
            'description' => 'Accounting → Payment accounts: assign (or change, or clear) the payment account on a recorded payment — the fix for the "not linked" list. Give the payment reference (payment number like PAY-…, or a return number like RET-… for a sales-return refund) and the target payment account — its journal reposts IMMEDIATELY so the money lands in the right account (no approval step). Pass "none"/"default" as the account to clear the link and repost to the tender method default. Optional type narrows the search ("sale payment", "purchase payment", "expense payment", "refund"). First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires payments.manage.',
            'parameters' => [
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number (PAY-…) or return number (RET-…)'],
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Payment account name/number — or "none"/"default" to clear the link'],
                'type' => ['type' => 'string', 'description' => 'sale payment | purchase payment | expense payment | refund — only needed when the reference is ambiguous'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'payments.manage', 'module' => 'Accounting', 'handler' => 't_link_payment_account',
        ],
        'reclassify_suspense' => [
            'description' => 'Accounting → Payment accounts: move a suspense posting into a real payment account — the fix for money parked in Suspense because a tender/account mapping was missing. Give the journal number (JRN-…, shown as the reference on the unlinked-payments list under "suspense postings") and the target payment account. IMPORTANT: a correction journal posts IMMEDIATELY — no approval step; the original journal stays on record untouched. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires payments.manage.',
            'parameters' => [
                'journal' => ['type' => 'string', 'required' => true, 'description' => 'Journal number (JRN-…) carrying the suspense balance'],
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Payment account the money should sit in — name or number'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'payments.manage', 'module' => 'Accounting', 'handler' => 't_reclassify_suspense',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_unlinked_payments(array $a): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->unlinked());
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        $want = strtolower(trim((string) ($a['type'] ?? 'all')));
        if ($want !== '' && $want !== 'all') {
            $keep = match (true) {
                str_contains($want, 'suspense') => fn ($r) => ($r['kind'] ?? '') === 'suspense',
                str_contains($want, 'refund'), str_contains($want, 'return') => fn ($r) => ($r['type'] ?? '') === 'Sales Return Refund',
                str_contains($want, 'purchase'), str_contains($want, 'supplier') => fn ($r) => ($r['type'] ?? '') === 'Purchase Payment',
                str_contains($want, 'expense') => fn ($r) => ($r['type'] ?? '') === 'Expense Payment',
                str_contains($want, 'sale') => fn ($r) => ($r['type'] ?? '') === 'Sale Payment',
                default => null,
            };
            if ($keep === null) {
                return ['summary' => "I did not understand type '{$want}' — use: sale payments, purchase payments, expense payments, refunds or suspense (or 'all')."];
            }
            $rows = $rows->filter($keep)->values();
        }
        $search = strtolower(trim((string) ($a['search'] ?? '')));
        if ($search !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(strtolower(
                ($r['payment_no'] ?? '') . ' ' . ($r['party'] ?? '') . ' ' . ($r['document_no'] ?? '')
            ), $search))->values();
        }

        $total = $rows->count();
        $groups = $rows->groupBy(fn ($r) => ($r['kind'] ?? 'payment') === 'suspense' ? 'suspense posting' : 'unlinked payment')
            ->map->count();
        $translated = $rows->take(60)->map(fn ($r) => [
            'reference' => $r['payment_no'] ?? '—',
            'group' => ($r['kind'] ?? '') === 'suspense' ? 'suspense posting' : 'unlinked payment',
            'type' => $r['type'] ?? '—',
            'document' => $r['document_no'] ?: '—',
            'party' => $r['party'] ?: '—',
            'method' => ($r['payment_method'] ?? '') !== '' ? $this->posLabel($r['payment_method']) : '—',
            'amount' => (float) ($r['amount'] ?? 0),
            'date' => $r['payment_date'] ?: '—',
            'location' => $r['branch_name'] ?: 'head office',
            'currently lands in' => $r['current_account'] ?: 'Suspense',
        ])->all();

        if ($total === 0) {
            return ['summary' => 'Nothing is waiting to be linked — every payment has an account and nothing is parked in suspense.'];
        }

        return [
            'summary' => $total . ' item(s) needing attention'
                . ($groups->count() > 1 ? ' — ' . $groups->map(fn ($n, $g) => "{$n} {$g}(s)")->implode(', ') : '')
                . '. Link a payment with link_payment_account (reposts its journal immediately); move a suspense posting with reclassify_suspense.'
                . ($total > 60 ? ' Showing the first 60 — narrow by type or search.' : ''),
            'table' => self::tbl([
                $this->col('reference', 'Reference'), $this->col('type', 'Type'),
                $this->col('party', 'Party'), $this->col('method', 'Method'),
                $this->col('amount', 'Amount', 'currency'), $this->col('date', 'Date'),
                $this->col('location', 'Location'), $this->col('currently lands in', 'Lands in'),
            ], $translated),
            'data' => $translated,
        ];
    }

    private function t_payment_method_defaults(): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->methodDefaults());
        if (is_array($res)) {
            return $res;
        }
        $map = $res->getData(true)['data'] ?? [];
        $names = Account::query()->whereIn('id', array_filter($map))
            ->get(['id', 'account_number', 'name'])
            ->mapWithKeys(fn ($x) => [$x->id => "{$x->account_number} {$x->name}"]);

        $rows = collect($map)->map(fn ($accId, $method) => [
            'method' => $this->posLabel($method),
            'lands in' => $accId ? ($names[$accId] ?? 'an unknown account') : 'not mapped — falls back to suspense',
        ])->values()->all();

        $unmapped = collect($map)->filter(fn ($id) => ! $id)->count();
        return [
            'summary' => 'Where each tender method deposits by default: '
                . collect($rows)->map(fn ($r) => "{$r['method']} → {$r['lands in']}")->implode('; ') . '.'
                . ($unmapped ? " Fix the unmapped ones under Accounting → Settings → Account Mappings (update_account_mappings) — until then they park in suspense." : ''),
            'table' => self::tbl([$this->col('method', 'Method'), $this->col('lands in', 'Lands in')], $rows),
            'data' => $rows,
        ];
    }

    // =====================================================================
    // Writes — preview → one-time confirm_token → replay the controller
    // =====================================================================

    private function t_account_transfer(array $a, $user): array
    {
        [$params, $err] = $this->accTransferParams($a);
        if ($err) {
            return $err;
        }
        $scope = $this->accJournalScope($params);
        if (! self::confirmTokenValid($a, 'account_transfer', $scope, $user)) {
            $replay = \Illuminate\Support\Arr::only($a, ['from', 'to', 'amount', 'date', 'entry_date', 'memo', 'location'])
                + ['client_request_id' => $params['client_request_id']];
            $from = Account::find($params['from_account_id']);
            $to = Account::find($params['to_account_id']);
            return $this->accJournalPreview($user, 'account_transfer', $scope, $replay,
                function () use ($params, $from, $to) {
                    return 'About to save a fund transfer (draft — it moves no money until a second user approves the journal): '
                        . number_format((float) $params['amount'], 2)
                        . " from {$from->account_number} {$from->name} to {$to->account_number} {$to->name} on {$params['entry_date']}"
                        . (! empty($params['memo']) ? " — \"{$params['memo']}\"" : '')
                        . $this->accSufficiencyNote([
                            ['account_id' => $params['to_account_id'], 'debit' => (float) $params['amount']],
                            ['account_id' => $params['from_account_id'], 'credit' => (float) $params['amount']],
                        ]) . '.';
                });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\TransferController::class)
            ->store(Request::create('/accounting/api/account-transfers', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];
        return $this->accJournalCard($j, (! empty($body['deduplicated']) ? 'Already saved as draft' : 'Saved as draft')
            . " {$j['journal_no']} — nothing moved yet; a second user must approve it before the transfer posts.");
    }

    private function t_deposit_funds(array $a, $user): array
    {
        [$params, $err] = $this->accMoneyParams($a, 'deposit');
        if ($err) {
            return $err;
        }
        $scope = $this->accJournalScope($params);
        if (! self::confirmTokenValid($a, 'deposit_funds', $scope, $user)) {
            $replay = \Illuminate\Support\Arr::only($a, ['account', 'from', 'amount', 'date', 'entry_date', 'memo'])
                + ['client_request_id' => $params['client_request_id']];
            $acc = Account::find($params['account_id']);
            $from = Account::find($params['credit_account_id']);
            return $this->accJournalPreview($user, 'deposit_funds', $scope, $replay,
                function () use ($params, $acc, $from) {
                    return 'About to save a deposit (draft — the balance moves only after a second user approves): '
                        . number_format((float) $params['amount'], 2)
                        . " into {$acc->account_number} {$acc->name}, funded by {$from->account_number} {$from->name}, on {$params['entry_date']}"
                        . (! empty($params['memo']) ? " — \"{$params['memo']}\"" : '') . '.';
                });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->deposit(Request::create('/accounting/api/payment-accounts/deposit', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];
        return $this->accJournalCard($j, (! empty($body['deduplicated']) ? 'Already saved as draft' : 'Deposit saved as draft')
            . " {$j['journal_no']} — the balance moves when a second user approves it.");
    }

    private function t_withdraw_funds(array $a, $user): array
    {
        [$params, $err] = $this->accMoneyParams($a, 'withdraw');
        if ($err) {
            return $err;
        }
        $scope = $this->accJournalScope($params);
        if (! self::confirmTokenValid($a, 'withdraw_funds', $scope, $user)) {
            $replay = \Illuminate\Support\Arr::only($a, ['account', 'to', 'amount', 'date', 'entry_date', 'memo'])
                + ['client_request_id' => $params['client_request_id']];
            $acc = Account::find($params['account_id']);
            $to = Account::find($params['debit_account_id']);
            return $this->accJournalPreview($user, 'withdraw_funds', $scope, $replay,
                function () use ($params, $acc, $to) {
                    return 'About to save a withdrawal (draft — the balance moves only after a second user approves): '
                        . number_format((float) $params['amount'], 2)
                        . " out of {$acc->account_number} {$acc->name} to {$to->account_number} {$to->name}, on {$params['entry_date']}"
                        . (! empty($params['memo']) ? " — \"{$params['memo']}\"" : '')
                        . $this->accSufficiencyNote([
                            ['account_id' => $params['debit_account_id'], 'debit' => (float) $params['amount']],
                            ['account_id' => $params['account_id'], 'credit' => (float) $params['amount']],
                        ]) . '.';
                });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->withdraw(Request::create('/accounting/api/payment-accounts/withdraw', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];
        return $this->accJournalCard($j, (! empty($body['deduplicated']) ? 'Already saved as draft' : 'Withdrawal saved as draft')
            . " {$j['journal_no']} — the balance moves when a second user approves it.");
    }

    private function t_link_payment_account(array $a, $user): array
    {
        $pay = $this->accPaymentResolve(trim((string) ($a['payment'] ?? '')), $a['type'] ?? null);
        if (isset($pay['summary'])) {
            return $pay;
        }

        $accountRef = strtolower(trim((string) ($a['account'] ?? '')));
        if ($accountRef === '') {
            return ['summary' => 'Which payment account? Give me a name or number — or "none" to clear the link back to the method default.'];
        }
        $clearing = in_array($accountRef, ['none', 'default', 'clear', 'unlink', 'method default'], true);
        $acc = null;
        if (! $clearing) {
            $acc = $this->accPaymentAccountResolve($accountRef);
            if (is_array($acc)) {
                return $acc;
            }
        }

        $target = "{$pay['source_type']}:{$pay['source_id']}:" . ($acc?->id ?? 'default');
        if (! self::confirmTokenValid($a, 'link_payment_account', $target, $user)) {
            $replay = \Illuminate\Support\Arr::only($a, ['payment', 'account', 'type']);
            return $this->accJournalPreview($user, 'link_payment_account', $target, $replay,
                function () use ($pay, $acc) {
                    $what = "{$pay['label']} {$pay['ref']} ({$pay['party']}, "
                        . number_format($pay['amount'], 2) . " on {$pay['date']})";
                    return $acc
                        ? "About to link {$what} to {$acc->account_number} {$acc->name} — its journal reposts IMMEDIATELY so the money lands in that account. No approval step."
                        : "About to clear the account on {$what} — the journal reposts immediately to the tender method's default account (or suspense if unmapped). No approval step.";
                });
        }

        // PostingService is router method-injected — pass it explicitly here.
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->link(Request::create('/accounting/api/payment-accounts/link', 'PATCH', [
                'source_type' => $pay['source_type'],
                'source_id' => $pay['source_id'],
                'account_id' => $acc?->id,
            ]), app(\Modules\Accounting\Services\PostingService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $posted = (bool) ($body['data']['journal_posted'] ?? false);
        return [
            'summary' => ($body['message'] ?? 'Done.')
                . ($acc ? " {$pay['ref']} now posts to {$acc->account_number} {$acc->name}." : ''),
            'data' => [
                'payment' => $pay['ref'],
                'type' => $pay['label'],
                'account' => $acc ? "{$acc->account_number} {$acc->name}" : 'method default',
                'journal reposted' => $posted ? 'yes' : 'no — see the integrity monitor',
            ],
        ];
    }

    private function t_reclassify_suspense(array $a, $user): array
    {
        $journal = $this->accJournalResolve($a);
        if (is_array($journal)) {
            return $journal;
        }
        $journal = $journal->fresh();
        if ($journal->status !== 'posted') {
            return ['summary' => "{$journal->journal_no} is {$this->posLabel($journal->status)} — only a posted journal can carry a suspense balance to reclassify."];
        }
        $accRef = trim((string) ($a['account'] ?? ''));
        if ($accRef === '') {
            return ['summary' => 'Which payment account should the suspense amount move into? Give me a name or number.'];
        }
        $acc = $this->accPaymentAccountResolve($accRef);
        if (is_array($acc)) {
            return $acc;
        }

        $target = "{$journal->id}:{$acc->id}";
        if (! self::confirmTokenValid($a, 'reclassify_suspense', $target, $user)) {
            // Best-effort figure for the preview — the controller recomputes
            // the authoritative net; the unlinked list shows the same amount.
            $amountNote = '';
            $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)->unlinked());
            if (! is_array($res)) {
                $row = collect($res->getData(true)['data'] ?? [])
                    ->first(fn ($r) => ($r['kind'] ?? '') === 'suspense' && ($r['payment_no'] ?? '') === $journal->journal_no);
                if ($row) {
                    $amountNote = number_format((float) $row['amount'], 2) . ' ';
                }
            }
            $replay = \Illuminate\Support\Arr::only($a, ['journal', 'account'])
                + ['client_request_id' => 'assist-pay-' . \Illuminate\Support\Str::uuid()->toString()];
            return $this->accJournalPreview($user, 'reclassify_suspense', $target, $replay,
                function () use ($journal, $acc, $amountNote) {
                    return "About to reclassify {$amountNote}sitting in suspense from {$journal->journal_no} into {$acc->account_number} {$acc->name} — "
                        . 'a correction journal posts IMMEDIATELY (no approval step); the original journal stays on record untouched.';
                });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\PaymentAccountController::class)
            ->linkSuspense(Request::create('/accounting/api/payment-accounts/link-suspense', 'POST', [
                'journal_id' => $journal->id,
                'account_id' => $acc->id,
                'client_request_id' => $a['client_request_id'] ?? null,
            ])));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $j = $body['data'];
        return $this->accJournalCard($j, (! empty($body['deduplicated']) ? 'Correction already posted' : 'Correction posted')
            . " {$j['journal_no']} — the suspense amount now sits in {$acc->account_number} {$acc->name}.");
    }

    // =====================================================================
    // Param building + resolution
    // =====================================================================

    /** Assistant args → TransferController::store payload. */
    private function accTransferParams(array $a): array
    {
        $from = $this->accLeafResolve(trim((string) ($a['from'] ?? '')), 'from');
        if (is_array($from)) {
            return [null, $from];
        }
        $to = $this->accLeafResolve(trim((string) ($a['to'] ?? '')), 'to');
        if (is_array($to)) {
            return [null, $to];
        }
        if ($from->id === $to->id) {
            return [null, ['summary' => "From and to are the same account ({$from->account_number} {$from->name}) — a transfer needs two different accounts."]];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return [null, ['summary' => 'The amount must be a positive number.']];
        }

        $params = [
            'from_account_id' => $from->id,
            'to_account_id' => $to->id,
            'amount' => $amount,
            'entry_date' => trim((string) ($a['date'] ?? $a['entry_date'] ?? '')) ?: now()->toDateString(),
            'client_request_id' => $a['client_request_id'] ?? 'assist-pay-' . \Illuminate\Support\Str::uuid()->toString(),
        ];
        if (trim((string) ($a['memo'] ?? '')) !== '') {
            $params['memo'] = trim((string) $a['memo']);
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    /** Assistant args → deposit/withdraw payload (shared shape, direction differs). */
    private function accMoneyParams(array $a, string $kind): array
    {
        $accRef = trim((string) ($a['account'] ?? ''));
        if ($accRef === '') {
            return [null, ['summary' => 'Which payment account? Give me a name or number — payment_account_balances lists them with balances.']];
        }
        $acc = $this->accPaymentAccountResolve($accRef);
        if (is_array($acc)) {
            return [null, $acc];
        }

        $contraRef = trim((string) ($a[$kind === 'deposit' ? 'from' : 'to'] ?? ''));
        if ($contraRef === '') {
            return [null, ['summary' => $kind === 'deposit'
                ? 'Where does the money come from? An equity or liability account — e.g. Owner Contributions or a loan payable.'
                : 'Where does the money go? An asset, expense, equity or liability account — e.g. Owner Drawings or Bank Charges.']];
        }
        $contra = $this->accLeafResolve($contraRef, $kind === 'deposit' ? 'from' : 'to');
        if (is_array($contra)) {
            return [null, $contra];
        }
        $allowed = $kind === 'deposit' ? ['equity', 'liability'] : ['asset', 'expense', 'equity', 'liability'];
        if (! in_array($contra->account_type, $allowed, true)) {
            return [null, ['summary' => $kind === 'deposit'
                ? "{$contra->account_number} {$contra->name} is an {$contra->account_type} account — deposits can only be funded from equity or liability accounts (a deposit credited to income would fabricate revenue)."
                : "{$contra->account_number} {$contra->name} is an {$contra->account_type} account — withdrawals can only go to asset, expense, equity or liability accounts (never income)."]];
        }
        if ($contra->id === $acc->id) {
            return [null, ['summary' => "The payment account and the other side are the same ({$acc->name}) — pick two different accounts."]];
        }

        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return [null, ['summary' => 'The amount must be a positive number.']];
        }

        $params = [
            'account_id' => $acc->id,
            'amount' => $amount,
            'entry_date' => trim((string) ($a['date'] ?? $a['entry_date'] ?? '')) ?: now()->toDateString(),
            'client_request_id' => $a['client_request_id'] ?? 'assist-pay-' . \Illuminate\Support\Str::uuid()->toString(),
        ];
        $params[$kind === 'deposit' ? 'credit_account_id' : 'debit_account_id'] = $contra->id;
        if (trim((string) ($a['memo'] ?? '')) !== '') {
            $params['memo'] = trim((string) $a['memo']);
        }
        return [$params, null];
    }

    /** Any active leaf account; error array on miss/ambiguous/group header. */
    private function accLeafResolve(string $ref, string $side): Account|array
    {
        if ($ref === '') {
            return ['summary' => "Which account goes on the {$side} side? Give me a name or number."];
        }
        $acc = $this->accAccountResolve($ref);
        if (is_array($acc)) {
            return $acc;
        }
        if (str_ends_with((string) $acc->account_sub_type, '_group')) {
            return ['summary' => "{$acc->account_number} {$acc->name} is a group header — postings go to leaf accounts only."];
        }
        return $acc;
    }

    /** Payment account only (the page's own rule); error array otherwise. */
    private function accPaymentAccountResolve(string $ref): Account|array
    {
        $acc = $this->accAccountResolve($ref);
        if (is_array($acc)) {
            return $acc;
        }
        if (! $acc->is_payment_account || str_ends_with((string) $acc->account_sub_type, '_group')) {
            return ['summary' => "{$acc->account_number} {$acc->name} is not a payment account — only accounts flagged as payment accounts (cash drawers, banks, mobile money) can take this. payment_account_balances lists them."];
        }
        return $acc;
    }

    /**
     * Payment reference → [source_type, source_id, label, ref, party, amount, date].
     * Matches by exact reference, '#id' / bare id, then a partial search —
     * across all four linkable kinds. Error array on miss/ambiguous.
     */
    private function accPaymentResolve(string $ref, mixed $typeHint): array
    {
        if ($ref === '') {
            return ['summary' => 'Which payment? Give me a payment number (PAY-…) or a return number (RET-…).'];
        }
        $kinds = [
            'pos_sale_payment' => ['Sale payment', SalePayment::class, 'payment_no'],
            'purchase_payment' => ['Purchase payment', PurchasePayment::class, 'payment_no'],
            'expense_payment' => ['Expense payment', ExpensePayment::class, 'payment_no'],
            'sales_return' => ['Sales return refund', SalesReturn::class, 'return_number'],
        ];
        $hint = strtolower(trim((string) ($typeHint ?? '')));
        if ($hint !== '') {
            $pick = match (true) {
                str_contains($hint, 'refund'), str_contains($hint, 'return') => 'sales_return',
                str_contains($hint, 'purchase'), str_contains($hint, 'supplier') => 'purchase_payment',
                str_contains($hint, 'expense') => 'expense_payment',
                str_contains($hint, 'sale') => 'pos_sale_payment',
                default => null,
            };
            if ($pick === null) {
                return ['summary' => "I did not understand type '{$hint}' — use: sale payment, purchase payment, expense payment or refund."];
            }
            $kinds = [$pick => $kinds[$pick]];
        }

        $cid = (int) session('current_company_id');
        $found = collect();
        foreach ($kinds as $sourceType => [$label, $class, $col]) {
            $base = $class::withoutGlobalScopes()->where('company_id', $cid);
            if ($sourceType === 'sales_return') {
                $base->where('status', 'COMPLETED')->where('refund_amount', '>', 0);
            }
            $exact = (clone $base)->where($col, $ref)->get();
            if ($exact->isEmpty() && preg_match('/^#?(\d+)$/', $ref, $m)) {
                $exact = (clone $base)->where('id', (int) $m[1])->get();
            }
            if ($exact->isEmpty()) {
                $exact = (clone $base)->where($col, 'like', "%{$ref}%")->limit(6)->get();
            }
            foreach ($exact as $row) {
                $found->push(['source_type' => $sourceType, 'row' => $row, 'label' => $label, 'col' => $col]);
            }
        }

        if ($found->isEmpty()) {
            return ['summary' => "No payment matching '{$ref}' — unlinked_payments lists payments waiting for an account (and this tool also works on already-linked ones)."];
        }
        if ($found->count() > 1) {
            $opts = $found->take(6)->map(fn ($f) => "{$f['label']} " . ($f['row']->{$f['col']} ?? '#' . $f['row']->id)
                . ' (' . number_format((float) ($f['row']->amount ?? $f['row']->refund_amount ?? 0), 2) . ')')->implode(', ');
            return ['summary' => "Several payments match '{$ref}': {$opts} — give me the full reference or add type (sale payment / purchase payment / expense payment / refund)."];
        }

        $f = $found->first();
        $row = $f['row'];
        $party = match ($f['source_type']) {
            'pos_sale_payment' => $row->sale?->customer?->name ?: 'Walk-in customer',
            'purchase_payment' => $row->purchaseOrder?->supplier?->name ?: 'supplier payment',
            'expense_payment' => 'expense payment',
            'sales_return' => $row->customer?->name ?: 'Walk-in customer',
        };
        return [
            'source_type' => $f['source_type'],
            'source_id' => (int) $row->id,
            'label' => $f['label'],
            'ref' => $row->{$f['col']} ?? ('#' . $row->id),
            'party' => $party,
            'amount' => (float) ($f['source_type'] === 'sales_return' ? $row->refund_amount : $row->amount),
            'date' => $f['source_type'] === 'sales_return'
                ? (optional($row->return_date)->toDateString() ?? '—')
                : (optional($row->payment_date)->toDateString() ?? '—'),
        ];
    }
}
