<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountSubType;
use Modules\Accounting\Models\AccPeriod;
use Modules\Accounting\Http\Controllers\AccountMappingController;

/**
 * Accounting admin tier — Chart of Accounts CRUD, sub-type CRUD, posting
 * mappings and accounting periods — replayed through the real controllers
 * so tenant validation, branch write-scoping, usage-checked deletes,
 * system-row guards and audit writes are all the page's own.
 *
 * Semantics the model must explain correctly:
 *   - Accounts with posted journal history cannot change type or payment
 *     flag — the controller refuses; say why in English.
 *   - System accounts/sub-types cannot be deleted or deactivated.
 *   - Mappings steer EVERY future posting — the preview spells out each
 *     event and its new target account; same-account no-ops are skipped.
 *   - Closing a period freezes posting on/inside it for EVERY branch;
 *     reopening needs a reason (≥5 chars) which is written to the audit
 *     trail — never invent one.
 *
 * English contract: account_type and mapping keys are translated at the
 * boundary ("asset", "sales revenue", "cash tender" — never raw
 * sale.revenue / tender.cash). bank_account_number is accepted as input
 * but NEVER echoed — it is masked everywhere.
 */
trait AccountingAdminTools
{
    private const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    private const ACCOUNTING_ADMIN_TOOLS = [
        // ---- reads -------------------------------------------------------
        'list_account_sub_types' => [
            'description' => 'Accounting → Chart of Accounts → Sub-types tab: the account sub-type list — name, account type, how many accounts use it, active flag. Optional search text and account type filter. Requires accounting.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Match by name'],
                'type' => ['type' => 'string', 'description' => 'asset | liability | equity | income | expense'],
            ],
            'permission' => 'accounting.view', 'module' => 'Accounting', 'handler' => 't_acc_sub_types',
        ],
        'list_accounting_periods' => [
            'description' => 'Accounting → Periods tab: the accounting-period list — newest first, each period\'s state (closed, or reopened with who reopened it and the recorded reason). Requires accounting.manage.',
            'parameters' => [],
            'permission' => 'accounting.manage', 'module' => 'Accounting', 'handler' => 't_acc_periods',
        ],
        // ---- account writes ----------------------------------------------
        'create_account' => [
            'description' => 'Accounting → Chart of Accounts: create a ledger account — the whole New Account form. Required: number (unique, e.g. "1150"), name, type (asset | liability | equity | income | expense). Optional: subtype (sub-type name or code), parent (parent account name/number), description, payment_account (only for ASSET accounts — it becomes a money account that can hold balances), bank_number (stored privately, never shown back). First call previews and issues a one-time confirm_token; wait for explicit user confirmation. Requires accounts.manage.',
            'parameters' => [
                'number' => ['type' => 'string', 'required' => true, 'description' => 'Account number — unique, e.g. 1150'],
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'required' => true, 'description' => 'asset | liability | equity | income | expense'],
                'subtype' => ['type' => 'string', 'description' => 'Sub-type name or code (e.g. "cash", "fixed assets")'],
                'parent' => ['type' => 'string', 'description' => 'Parent account name or number — creates a child account'],
                'description' => ['type' => 'string'],
                'payment_account' => ['type' => 'boolean', 'description' => 'Only asset accounts — flags it as a money account'],
                'bank_number' => ['type' => 'string', 'description' => 'Optional — stored privately, never shown back'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_create_account',
        ],
        'update_account' => [
            'description' => 'Accounting → Chart of Accounts: edit a ledger account — give the account (name or number) plus only the fields to change: name, number, type, subtype, parent, description, active, payment_account, bank_number. Unchanged fields keep their current values. GUARDS (the page enforces these): an account with posted journal history cannot change type or payment flag; system accounts cannot be deactivated. First call previews the before/after and issues a one-time confirm_token; wait for explicit confirmation. Requires accounts.manage.',
            'parameters' => [
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Account name or number to edit'],
                'name' => ['type' => 'string'],
                'number' => ['type' => 'string'],
                'type' => ['type' => 'string', 'description' => 'asset | liability | equity | income | expense — refused once the account has posted journals'],
                'subtype' => ['type' => 'string', 'description' => 'Sub-type name or code'],
                'parent' => ['type' => 'string', 'description' => 'Parent account name or number'],
                'description' => ['type' => 'string'],
                'active' => ['type' => 'boolean'],
                'payment_account' => ['type' => 'boolean', 'description' => 'Refused once the account has posted journals'],
                'bank_number' => ['type' => 'string', 'description' => 'Stored privately, never shown back'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_update_account',
        ],
        'delete_account' => [
            'description' => 'Accounting → Chart of Accounts: delete a ledger account permanently. The page refuses when the account is a system account, has journal entries, or has child accounts — the preview says which. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounts.manage.',
            'parameters' => [
                'account' => ['type' => 'string', 'required' => true, 'description' => 'Account name or number'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_delete_account',
        ],
        // ---- sub-type writes ----------------------------------------------
        'create_account_sub_type' => [
            'description' => 'Accounting → Chart of Accounts → Sub-types tab: create an account sub-type — a reusable grouping under one account type (e.g. "Fixed Assets" under asset). Required: name, account_type. Optional: description. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounts.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'required' => true, 'description' => 'asset | liability | equity | income | expense'],
                'description' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_create_sub_type',
        ],
        'update_account_sub_type' => [
            'description' => 'Accounting → Sub-types tab: edit a sub-type — give its name plus only the fields to change: name, account_type, description, is_active. GUARDS: system sub-types cannot be deactivated; the account type cannot change while accounts use the sub-type. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounts.manage.',
            'parameters' => [
                'subtype' => ['type' => 'string', 'required' => true, 'description' => 'Sub-type name or code'],
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_update_sub_type',
        ],
        'delete_account_sub_type' => [
            'description' => 'Accounting → Sub-types tab: delete a sub-type. The page refuses system sub-types and sub-types still assigned to accounts — the preview says which. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounts.manage.',
            'parameters' => [
                'subtype' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounts.manage', 'module' => 'Accounting', 'handler' => 't_acc_delete_sub_type',
        ],
        // ---- mappings + periods -------------------------------------------
        'update_account_mappings' => [
            'description' => 'Accounting → Account Mappings tab: re-point which ledger account a posting event lands on — the highest-leverage write in accounting; it steers EVERY future posting of that event. mappings: each entry needs event (in plain words — "cash tender", "sales revenue", "sales discounts", "accounts receivable", "inventory", "payroll expense", "suspense account"…) and account (name or number, must be active and not a group header); optional location scopes the mapping to one branch (default company-level). First call previews every event → target account and issues a one-time confirm_token; wait for explicit confirmation. Requires accounting.mappings.',
            'parameters' => [
                'mappings' => ['type' => 'array', 'required' => true, 'description' => 'Each: event + account — e.g. [{"event":"sales revenue","account":"4100"},{"event":"cash tender","account":"1010","location":"Main Branch"}]'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounting.mappings', 'module' => 'Accounting', 'handler' => 't_acc_update_mappings',
        ],
        'close_accounting_period' => [
            'description' => 'Accounting → Periods tab: close an accounting period (year + month) — freezes journal posting dated on/inside it across EVERY branch. Any month can be closed; closing an already-closed period just refreshes the stamp. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounting.manage.',
            'parameters' => [
                'year' => ['type' => 'integer', 'required' => true],
                'month' => ['type' => 'string', 'required' => true, 'description' => '1-12 or a month name ("march")'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounting.manage', 'module' => 'Accounting', 'handler' => 't_acc_close_period',
        ],
        'reopen_accounting_period' => [
            'description' => 'Accounting → Periods tab: reopen a CLOSED accounting period — the sensitive reverse: posting into that month becomes possible again. A reason is REQUIRED (at least 5 characters) and written to the audit trail with who reopened it — never invent one. Only a closed period can be reopened. First call previews and issues a one-time confirm_token; wait for explicit confirmation. Requires accounting.manage.',
            'parameters' => [
                'year' => ['type' => 'integer', 'required' => true],
                'month' => ['type' => 'string', 'required' => true, 'description' => '1-12 or a month name'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why it is being reopened (≥5 chars, audited)'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token from the preview'],
            ],
            'permission' => 'accounting.manage', 'module' => 'Accounting', 'handler' => 't_acc_reopen_period',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_acc_sub_types(array $a): array
    {
        $params = [];
        if (($t = $this->accTypeParam($a)) !== null) {
            $params['account_type'] = $t;
        }
        if (trim((string) ($a['search'] ?? '')) !== '') {
            $params['search'] = trim((string) $a['search']);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountSubTypeController::class)
            ->index(Request::create('/accounting/api/account-sub-types', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($st) => [
            'name' => $st['name'],
            'type' => $this->posLabel($st['account_type'] ?? ''),
            'accounts using it' => (int) ($st['accounts_count'] ?? 0),
            'state' => ($st['is_active'] ?? true) ? 'active' : 'inactive',
        ])->all();

        return [
            'summary' => count($rows) . ' account sub-type(s)' . ($rows ? ': ' . implode(', ', array_column($rows, 'name')) : '') . '.',
            'table' => self::tbl([
                $this->col('name', 'Sub-type'), $this->col('type', 'Account type'),
                $this->col('accounts using it', 'Accounts using it', 'number'), $this->col('state', 'State'),
            ], $rows),
            'data' => $rows,
        ];
    }

    private function t_acc_periods(array $a): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccPeriodController::class)->index());
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? [])->map(function ($p) {
            $label = $this->accPeriodLabel((int) $p['year'], (int) $p['month']);
            if (! empty($p['reopened_at'])) {
                return [
                    'period' => $label,
                    'state' => 'reopened',
                    'detail' => 'closed ' . substr((string) $p['closed_at'], 0, 10)
                        . ' by ' . ($p['closer']['name'] ?? '—')
                        . '; reopened ' . substr((string) $p['reopened_at'], 0, 10)
                        . ' by ' . ($p['reopener']['name'] ?? '—')
                        . (empty($p['reopen_reason']) ? '' : ' — reason: ' . $p['reopen_reason']),
                ];
            }
            return [
                'period' => $label,
                'state' => 'closed',
                'detail' => 'closed ' . substr((string) $p['closed_at'], 0, 10)
                    . ' by ' . ($p['closer']['name'] ?? '—'),
            ];
        })->all();

        return [
            'summary' => $rows
                ? count($rows) . ' managed period(s) — everything earlier is open for posting.'
                : 'No closed periods — every month is open for posting.',
            'table' => self::tbl([
                $this->col('period', 'Period'), $this->col('state', 'State'), $this->col('detail', 'Detail'),
            ], $rows),
            'data' => $rows,
        ];
    }

    // =====================================================================
    // Account writes
    // =====================================================================

    private function t_acc_create_account(array $a, $user): array
    {
        [$payload, $view, $err] = $this->accAccountPayload($a, null);
        if ($err) {
            return $err;
        }
        // The bank number never feeds the token scope or the shown replay —
        // it rides only in the server-side cached arguments.
        $target = md5(json_encode(\Illuminate\Support\Arr::except($payload, ['bank_account_number'])));
        if (! self::confirmTokenValid($a, 'create_account', $target, $user)) {
            return $this->accJournalPreview($user, 'create_account', $target, $a, function () use ($view) {
                return 'About to create account ' . $view['number'] . ' ' . $view['name']
                    . ' (' . $view['type'] . ')'
                    . ($view['sub_type'] ? ', under sub-type ' . $view['sub_type'] : '')
                    . ($view['parent'] ? ', child of ' . $view['parent'] : '')
                    . ($view['payment'] ? ', flagged as a payment/money account' : '')
                    . ($view['bank'] ? ', with a bank account number (stored privately — never shown)' : '')
                    . '.';
            }, \Illuminate\Support\Arr::except($a, ['bank_number']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountController::class)
            ->store(Request::create('/accounting/api/accounts', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Account ' . ($d['account_number'] ?? '') . ' ' . ($d['name'] ?? '') . ' created — ' . $this->posLabel($d['account_type'] ?? '') . '.'];
    }

    private function t_acc_update_account(array $a, $user): array
    {
        $account = $this->accAccountResolveAny($a['account'] ?? '');
        if (is_array($account)) {
            return $account;
        }
        [$payload, $view, $err] = $this->accAccountPayload($a, $account);
        if ($err) {
            return $err;
        }
        $target = $account->id . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, ['bank_account_number'])));
        if (! self::confirmTokenValid($a, 'update_account', $target, $user)) {
            $warn = $this->accAccountChangeWarning($account, $payload);
            return $this->accJournalPreview($user, 'update_account', $target, $a + ['account' => (string) $account->account_number], function () use ($view, $warn) {
                return 'About to update account ' . $view['number'] . ' ' . $view['name']
                    . ' (' . $view['type'] . ')'
                    . ($view['sub_type'] ? ', sub-type ' . $view['sub_type'] : '')
                    . ($view['active'] === false ? ', marking it INACTIVE' : '')
                    . ($view['payment'] ? ', flagged as a payment/money account' : '')
                    . ($view['bank'] ? ', bank account number updated (stored privately — never shown)' : '')
                    . '.' . $warn;
            }, \Illuminate\Support\Arr::except($a + ['account' => (string) $account->account_number], ['bank_number']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountController::class)
            ->update(Request::create("/accounting/api/accounts/{$account->id}", 'PUT', $payload), $account));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Account ' . ($d['account_number'] ?? '') . ' ' . ($d['name'] ?? '') . ' updated.'];
    }

    private function t_acc_delete_account(array $a, $user): array
    {
        $account = $this->accAccountResolveAny($a['account'] ?? '');
        if (is_array($account)) {
            return $account;
        }
        $target = (string) $account->id;
        if (! self::confirmTokenValid($a, 'delete_account', $target, $user)) {
            // Mirror the controller's guards so the preview is honest.
            $block = match (true) {
                $account->is_system => ' WARNING: this is a system account — the page will refuse to delete it.',
                $account->journalLines()->exists() => ' WARNING: it has journal entries — the page will refuse; deactivate it instead.',
                $account->children()->exists() => ' WARNING: it has child accounts — the page will refuse; remove the children first.',
                default => '',
            };
            return $this->accJournalPreview($user, 'delete_account', $target, ['account' => (string) $account->account_number], function () use ($account, $block) {
                return 'About to permanently delete account ' . $account->account_number . ' ' . $account->name
                    . ' (' . $this->posLabel($account->account_type) . ') — this cannot be undone.' . $block;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountController::class)
            ->destroy($account));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Account ' . $account->account_number . ' ' . $account->name . ' deleted.'];
    }

    // =====================================================================
    // Sub-type writes
    // =====================================================================

    private function t_acc_create_sub_type(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        $type = $this->accTypeParam($a);
        if ($name === '') {
            return ['summary' => 'Give me the sub-type name.'];
        }
        if ($type === null) {
            return ['summary' => 'Which account type? asset, liability, equity, income or expense.'];
        }
        $payload = ['name' => $name, 'account_type' => $type]
            + (isset($a['description']) ? ['description' => trim((string) $a['description'])] : []);
        $target = md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_account_sub_type', $target, $user)) {
            return $this->accJournalPreview($user, 'create_account_sub_type', $target, $a, function () use ($name, $type) {
                return "About to create sub-type \"{$name}\" under " . $this->posLabel($type) . ' accounts.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountSubTypeController::class)
            ->store(Request::create('/accounting/api/account-sub-types', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => 'Sub-type ' . ($d['name'] ?? $name) . ' created under ' . $this->posLabel($d['account_type'] ?? $type) . ' accounts.'];
    }

    private function t_acc_update_sub_type(array $a, $user): array
    {
        $st = $this->accSubTypeResolve($a['subtype'] ?? $a['sub_type'] ?? '');
        if (is_array($st)) {
            return $st;
        }
        $payload = [
            'name' => array_key_exists('name', $a) ? trim((string) $a['name']) : $st->name,
            'account_type' => $this->accTypeParam($a) ?? $st->account_type,
            'description' => array_key_exists('description', $a) ? trim((string) $a['description']) : $st->description,
        ];
        if (array_key_exists('active', $a) || array_key_exists('is_active', $a)) {
            $payload['is_active'] = (bool) ($a['active'] ?? $a['is_active']);
        }
        $target = $st->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_account_sub_type', $target, $user)) {
            $warn = '';
            if ($st->is_system && ($payload['is_active'] ?? true) === false) {
                $warn = ' WARNING: system sub-types cannot be deactivated — the page will refuse.';
            } elseif ($payload['account_type'] !== $st->account_type && $st->accountsCount() > 0) {
                $warn = ' WARNING: accounts still use this sub-type — the page will refuse the type change.';
            }
            return $this->accJournalPreview($user, 'update_account_sub_type', $target, ['sub_type' => $st->name] + $a, function () use ($payload, $warn) {
                return 'About to update sub-type ' . $payload['name'] . ' (' . $this->posLabel($payload['account_type']) . ')'
                    . (($payload['is_active'] ?? true) === false ? ', marking it INACTIVE' : '') . '.' . $warn;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountSubTypeController::class)
            ->update(Request::create("/accounting/api/account-sub-types/{$st->id}", 'PUT', $payload), $st));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Sub-type ' . $payload['name'] . ' updated.'];
    }

    private function t_acc_delete_sub_type(array $a, $user): array
    {
        $st = $this->accSubTypeResolve($a['subtype'] ?? $a['sub_type'] ?? '');
        if (is_array($st)) {
            return $st;
        }
        $target = (string) $st->id;
        if (! self::confirmTokenValid($a, 'delete_account_sub_type', $target, $user)) {
            $count = $st->accountsCount();
            $block = match (true) {
                $st->is_system => ' WARNING: system sub-types cannot be deleted — the page will refuse.',
                $count > 0 => " WARNING: {$count} account(s) still use it — the page will refuse; reassign them first.",
                default => '',
            };
            return $this->accJournalPreview($user, 'delete_account_sub_type', $target, ['sub_type' => $st->name], function () use ($st, $block) {
                return 'About to delete sub-type ' . $st->name . ' (' . $this->posLabel($st->account_type) . ') — this cannot be undone.' . $block;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountSubTypeController::class)
            ->destroy($st));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Sub-type ' . $st->name . ' deleted.'];
    }

    // =====================================================================
    // Mappings + periods
    // =====================================================================

    private function t_acc_update_mappings(array $a, $user): array
    {
        $raw = $a['mappings'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return ['summary' => 'Give me the changes — mappings=[{"event":"sales revenue","account":"4100 Sales Revenue"}, …]. account_mappings lists every posting event with its label.'];
        }
        $payload = [];
        $view = [];
        foreach (array_values($raw) as $i => $m) {
            $n = $i + 1;
            $key = $this->accMappingKeyResolve($m['event'] ?? $m['key'] ?? '');
            if (is_array($key)) {
                return $key;
            }
            $accRef = trim((string) ($m['account'] ?? ''));
            if ($accRef === '') {
                return ['summary' => "Mapping {$n} has no account."];
            }
            $acc = $this->accAccountResolve($accRef);
            if (is_array($acc)) {
                return $acc;
            }
            $entry = ['key' => $key, 'account_id' => $acc->id];
            $label = AccountMappingController::MAPPING_KEYS[$key] ?? $key;
            if (($locRef = trim((string) ($m['location'] ?? ''))) !== '') {
                $loc = $this->resolveTransferLocation($locRef);
                if (is_array($loc)) {
                    return $loc;
                }
                if ($loc > 0) {
                    $entry['branch_id'] = $loc;
                }
            }
            $payload[] = $entry;
            $view[] = ['event' => $label, 'to account' => "{$acc->account_number} {$acc->name}"];
        }

        $target = md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_account_mappings', $target, $user)) {
            return $this->accJournalPreview($user, 'update_account_mappings', $target, $a, function () use ($view) {
                return 'About to re-point ' . count($view) . ' posting event(s): '
                    . collect($view)->map(fn ($v) => $v['event'] . ' → ' . $v['to account'])->implode('; ')
                    . '. These steer EVERY future posting of those events — the change is audited.';
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(AccountMappingController::class)
            ->update(Request::create('/accounting/api/account-mappings', 'PUT', ['mappings' => $payload])));
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => count($view) . ' posting mapping(s) saved: '
                . collect($view)->map(fn ($v) => $v['event'] . ' → ' . $v['to account'])->implode('; ') . '.',
            'table' => self::tbl([$this->col('event', 'Posting event'), $this->col('to account', 'Posts to')], $view),
            'data' => $view,
        ];
    }

    private function t_acc_close_period(array $a, $user): array
    {
        [$ym, $err] = $this->accPeriodParams($a);
        if ($err) {
            return $err;
        }
        [$year, $month] = $ym;
        $target = "{$year}:{$month}";
        if (! self::confirmTokenValid($a, 'close_accounting_period', $target, $user)) {
            $existing = AccPeriod::query()->where('year', $year)->where('month', $month)->first();
            $note = $existing?->isClosed()
                ? ' It is already closed — confirming just refreshes the stamp.'
                : '';
            return $this->accJournalPreview($user, 'close_accounting_period', $target, ['year' => $year, 'month' => $month], function () use ($year, $month, $note) {
                return 'About to close ' . $this->accPeriodLabel($year, $month)
                    . ' — journal posting dated in that month is frozen across EVERY branch.' . $note;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccPeriodController::class)
            ->close(Request::create('/accounting/api/accounting-periods/close', 'POST', ['year' => $year, 'month' => $month])));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $this->accPeriodLabel($year, $month) . ' closed — posting into that month is now frozen.'];
    }

    private function t_acc_reopen_period(array $a, $user): array
    {
        [$ym, $err] = $this->accPeriodParams($a);
        if ($err) {
            return $err;
        }
        [$year, $month] = $ym;
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($reason === '') {
            return ['summary' => 'Reopening a period needs a reason (at least 5 characters) — it is written to the audit trail. Why is ' . $this->accPeriodLabel($year, $month) . ' being reopened?'];
        }
        $target = "{$year}:{$month}:{$reason}";
        if (! self::confirmTokenValid($a, 'reopen_accounting_period', $target, $user)) {
            $period = AccPeriod::query()->where('year', $year)->where('month', $month)->first();
            $note = (! $period || ! $period->isClosed())
                ? ' WARNING: that period is not closed — the page will refuse the reopen.'
                : '';
            return $this->accJournalPreview($user, 'reopen_accounting_period', $target, ['year' => $year, 'month' => $month, 'reason' => $reason], function () use ($year, $month, $reason, $note) {
                return 'About to reopen ' . $this->accPeriodLabel($year, $month)
                    . ' — posting into it becomes possible again. Reason (audited): "' . $reason . '".' . $note;
            });
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccPeriodController::class)
            ->reopen(Request::create('/accounting/api/accounting-periods/reopen', 'POST', ['year' => $year, 'month' => $month, 'reason' => $reason])));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $this->accPeriodLabel($year, $month) . ' reopened — posting into it is possible again. The reason is on the audit trail.'];
    }

    // =====================================================================
    // Resolution + param helpers
    // =====================================================================

    /** Account resolution that includes inactive accounts (edit/delete targets). */
    private function accAccountResolveAny(mixed $ref): Account|array
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return ['summary' => 'Which account? Give me its name or number.'];
        }
        $found = Account::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('account_number', 'like', "%{$ref}%"))
            ->orderBy('account_number')->limit(8)->get();
        if ($found->isEmpty() && ctype_digit($ref)) {
            $byId = Account::find((int) $ref);
            $found = $byId ? collect([$byId]) : $found;
        }
        return match (true) {
            $found->isEmpty() => ['summary' => "No account matching '{$ref}' — list_accounts searches the chart."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several accounts match '{$ref}': "
                . $found->map(fn ($x) => "{$x->account_number} {$x->name}")->implode(', ') . ' — which one?'],
        };
    }

    /** Sub-type by name or code (company-scoped). */
    private function accSubTypeResolve(mixed $ref): AccountSubType|array
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return ['summary' => 'Which sub-type? Give me its name.'];
        }
        $found = AccountSubType::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', $ref))
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No sub-type matching '{$ref}' — list_account_sub_types shows them all."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several sub-types match '{$ref}': "
                . $found->map(fn ($x) => $x->name . ' (' . $this->posLabel($x->account_type) . ')')->implode(', ') . ' — which one?'],
        };
    }

    /** account_type arg → code (accepts plain words only). */
    private function accTypeParam(array $a): ?string
    {
        $t = strtolower(trim((string) ($a['account_type'] ?? $a['type'] ?? '')));
        return in_array($t, self::ACCOUNT_TYPES, true) ? $t : null;
    }

    /**
     * Plain-English event → posting key. Matches raw keys, full labels and
     * distinctive fragments ("cash" → tender.cash, "sales revenue" →
     * sale.revenue); ambiguous input lists the options by label.
     */
    private function accMappingKeyResolve(mixed $ref): string|array
    {
        $ref = strtolower(trim((string) $ref));
        if ($ref === '') {
            return ['summary' => 'Which posting event? e.g. "cash tender", "sales revenue", "suspense account".'];
        }
        $keys = AccountMappingController::MAPPING_KEYS;
        if (isset($keys[$ref])) {
            return $ref; // exact raw key typed — accepted, never echoed back
        }
        // Every word of the input must appear in the key or its label —
        // "cash tender" finds 'Tender — Cash', "inventory" lists all three.
        $words = preg_split('/[^a-z0-9]+/', $ref, -1, PREG_SPLIT_NO_EMPTY);
        $candidates = collect($keys)->filter(function ($label, $k) use ($words) {
            $haystack = strtolower($k . ' ' . $label);
            foreach ($words as $w) {
                if (! str_contains($haystack, $w)) {
                    return false;
                }
            }
            return true;
        });
        return match (true) {
            $candidates->isEmpty() => ['summary' => "No posting event matching '{$ref}' — account_mappings lists them all by label."],
            $candidates->count() === 1 => $candidates->keys()->first(),
            default => ['summary' => "Several posting events match '{$ref}': "
                . $candidates->take(8)->implode(', ') . ' — which one?'],
        };
    }

    /** year + month args → [year, month-int]; month names accepted. */
    private function accPeriodParams(array $a): array
    {
        $year = (int) ($a['year'] ?? 0);
        $mRaw = $a['month'] ?? null;
        $month = is_numeric($mRaw) ? (int) $mRaw
            : ([
                'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
                'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
            ][strtolower((string) $mRaw)] ?? 0);
        if ($year < 2000 || $year > 2100) {
            return [null, ['summary' => 'Give me the year (e.g. 2026).']];
        }
        if ($month < 1 || $month > 12) {
            return [null, ['summary' => 'Which month? 1-12 or a name like "march".']];
        }
        return [[$year, $month], null];
    }

    private function accPeriodLabel(int $year, int $month): string
    {
        return date('F Y', mktime(0, 0, 0, $month, 1, $year));
    }

    /**
     * Tool args → the full controller payload. On update the current record
     * fills anything not passed (merge semantics like the form, which posts
     * the complete record). bank_account_number passes through but is never
     * echoed back.
     */
    private function accAccountPayload(array $a, ?Account $current): array
    {
        if ($current === null) {
            foreach (['number', 'name', 'type'] as $req) {
                if (trim((string) ($a[$req] ?? '')) === '') {
                    return [null, null, ['summary' => "To create an account I need {$req} (plus name and type — asset/liability/equity/income/expense)."]];
                }
            }
        }
        $type = $this->accTypeParam($a);
        if ($current === null && $type === null) {
            return [null, null, ['summary' => 'Which account type? asset, liability, equity, income or expense.']];
        }
        if ($type !== null && $current && $type !== $current->account_type
            && $current->journalLines()->exists()) {
            return [null, null, ['summary' => "{$current->account_number} {$current->name} has posted journal history — its type is locked. Create a new account and move the balance with a journal entry instead."]];
        }

        $payload = [
            'account_number' => trim((string) ($a['number'] ?? $a['account_number'] ?? $current?->account_number ?? '')),
            'name' => trim((string) ($a['name'] ?? $current?->name ?? '')),
            'account_type' => $type ?? $current?->account_type,
        ];
        if (array_key_exists('subtype', $a) || array_key_exists('sub_type', $a) || $current) {
            $stRef = trim((string) ($a['subtype'] ?? $a['sub_type'] ?? ''));
            if ($stRef !== '') {
                $st = $this->accSubTypeResolve($stRef);
                if (is_array($st)) {
                    return [null, null, $st];
                }
                $payload['account_sub_type'] = $st->code;
            } elseif ($current) {
                $payload['account_sub_type'] = $current->account_sub_type;
            }
        }
        if (array_key_exists('parent', $a)) {
            $pRef = trim((string) $a['parent']);
            if ($pRef !== '') {
                $parent = $this->accAccountResolveAny($pRef);
                if (is_array($parent)) {
                    return [null, null, $parent];
                }
                $payload['parent_id'] = $parent->id;
            } else {
                $payload['parent_id'] = null;
            }
        } elseif ($current) {
            $payload['parent_id'] = $current->parent_id;
        }
        if (array_key_exists('description', $a)) {
            $payload['description'] = trim((string) $a['description']);
        } elseif ($current) {
            $payload['description'] = $current->description;
        }
        if (array_key_exists('active', $a) || array_key_exists('is_active', $a)) {
            $payload['is_active'] = (bool) ($a['active'] ?? $a['is_active']);
        } elseif ($current) {
            $payload['is_active'] = (bool) $current->is_active;
        }
        if (array_key_exists('payment_account', $a) || array_key_exists('is_payment_account', $a)) {
            $payload['is_payment_account'] = (bool) ($a['payment_account'] ?? $a['is_payment_account']);
        } elseif ($current) {
            $payload['is_payment_account'] = (bool) $current->is_payment_account;
        }
        // A masked replay value means "unchanged/not given" — never stored.
        // Absent on create = null; absent on update keeps the current number.
        $bankRef = trim((string) ($a['bank_number'] ?? $a['bank_account_number'] ?? ''));
        if ($bankRef !== '' && $bankRef !== '••••') {
            $payload['bank_account_number'] = $bankRef;
        } elseif ($current && ! array_key_exists('bank_number', $a) && ! array_key_exists('bank_account_number', $a)) {
            $payload['bank_account_number'] = $current->bank_account_number;
        }

        $view = [
            'number' => $payload['account_number'],
            'name' => $payload['name'],
            'type' => $this->posLabel($payload['account_type']),
            'sub_type' => $payload['account_sub_type'] ?? null,
            'parent' => isset($payload['parent_id'])
                ? (Account::find($payload['parent_id'])?->name)
                : null,
            'active' => $payload['is_active'] ?? true,
            'payment' => (bool) ($payload['is_payment_account'] ?? false),
            'bank' => trim((string) ($payload['bank_account_number'] ?? '')) !== '',
        ];
        return [$payload, $view, null];
    }

    /** Preview-side mirror of the controller's update guards. */
    private function accAccountChangeWarning(Account $account, array $payload): string
    {
        if ($account->is_system && ($payload['is_active'] ?? true) === false) {
            return ' WARNING: system accounts cannot be deactivated — the page will refuse.';
        }
        return '';
    }
}
