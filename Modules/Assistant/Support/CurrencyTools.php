<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\CurrencyController;
use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

trait CurrencyTools
{
    private const CURRENCY_FIELDS = [
        'code' => ['type' => 'string', 'description' => 'ISO-style 3-letter code, e.g. USD. Globally unique and immutable after creation.'],
        'name' => ['type' => 'string'], 'symbol' => ['type' => ['string', 'null']],
        'country' => ['type' => ['string', 'null']], 'is_active' => ['type' => 'boolean'],
    ];

    private const CURRENCY_TOOLS = [
        'currencies_list' => [
            'description' => 'The Currency page: the platform-wide currency catalog (same list for every company) — code, name, symbol, country, active status and how many records reference each code. Flags your company\'s default. Search code/name/country, filter status. Requires currencies.view.',
            'parameters' => ['search' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['all', 'active', 'inactive']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => 'currencies.view', 'handler' => 't_currencies_list',
        ],
        'get_currency' => [
            'description' => 'One currency by currency_id or 3-letter code: full details plus WHERE it is referenced (company defaults, employee salaries, payslips, allowances, deductions, advance requests, deliveries), whether your company uses it as default, whether it is deletable, and whether pickers offer it for new records. Requires currencies.view.',
            'parameters' => ['currency_id' => ['type' => 'integer'], 'code' => ['type' => 'string', 'description' => '3-letter code, e.g. USD']],
            'permission' => 'currencies.view', 'handler' => 't_get_currency',
        ],
        'create_currency' => [
            'description' => 'Add a currency to the platform catalog (platform owner only — currencies are shared reference data for every company). Code must be a unique 3-letter code. Preview + explicit confirmation + confirm_token.',
            'parameters' => [...self::CURRENCY_FIELDS, 'code' => ['type' => 'string', 'required' => true], 'name' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'currencies.manage', 'handler' => 't_create_currency',
        ],
        'update_currency' => [
            'description' => 'Edit a currency\'s name/symbol/country/active flag (platform owner only). The CODE can never change — every consumer stores it as a loose string, so renaming would orphan all references. Deactivating removes it from pickers for NEW records while existing records keep resolving. Preview shows the exact diff; requires explicit confirmation + confirm_token.',
            'parameters' => ['currency_id' => ['type' => 'integer', 'required' => true],
                'changes' => ['type' => 'object', 'properties' => self::CURRENCY_FIELDS, 'additionalProperties' => false, 'required' => true],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'currencies.manage', 'handler' => 't_update_currency',
        ],
        'delete_currency' => [
            'description' => 'Delete a currency from the platform catalog (platform owner only). Refused while ANY record references its code — the preview lists every reference source; deactivate it instead. Requires confirm_code matching the exact code, then explicit confirmation + confirm_token.',
            'parameters' => ['currency_id' => ['type' => 'integer', 'required' => true],
                'confirm_code' => ['type' => 'string', 'required' => true, 'description' => 'Must equal the currency code exactly.'],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'currencies.manage', 'handler' => 't_delete_currency',
        ],
        'get_currencies_guide' => [
            'description' => 'Complete Currency page guide: what the catalog is, columns and status, the in-use delete guard, code immutability, where a company\'s default currency is set (not this page), and the fact that the system stores no exchange rates — nothing converts amounts between currencies.',
            'parameters' => [], 'permission' => null, 'handler' => 't_get_currencies_guide',
        ],
    ];

    private function currencyVisible(?int $id, ?string $code): ?Currency
    {
        return $id ? Currency::find($id) : ($code ? Currency::where('code', mb_strtoupper(trim($code)))->first() : null);
    }

    private function t_currencies_list(array $a, $actor): array
    {
        $v = Validator::make($a, ['search' => 'sometimes|string|max:200', 'status' => 'sometimes|in:all,active,inactive',
            'page' => 'sometimes|integer|min:1|max:100000', 'per_page' => 'sometimes|integer|min:1|max:100'])->validate();
        $counts = app(CurrencyController::class)->referenceCounts();
        $default = $this->currencyCompanyDefault();
        $rows = Currency::orderBy('name')->get()->map(function (Currency $c) use ($counts, $default) {
            return $c->only(['id', 'code', 'name', 'symbol', 'country', 'is_active']) + [
                'references_count' => $counts[$c->code] ?? 0,
                'is_your_company_default' => $default !== null && $c->code === $default,
            ];
        });
        if (! empty($v['search'])) {
            $q = mb_strtolower(trim($v['search']));
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['code'].$r['name'].$r['country']), $q));
        }
        if (($v['status'] ?? 'all') !== 'all') {
            $want = $v['status'] === 'active';
            $rows = $rows->filter(fn ($r) => (bool) $r['is_active'] === $want);
        }
        $rows = $rows->values();
        $per = min(max((int) ($v['per_page'] ?? 100), 1), 100);
        $page = (int) ($v['page'] ?? 1);
        $slice = $rows->slice(($page - 1) * $per, $per)->values();
        return ['summary' => $rows->count().' currencies in the platform catalog'
            .($default ? "; your company default is {$default}" : '').'. Inactive codes stay valid on existing records but leave the pickers.',
            'data' => ['total' => $rows->count(), 'page' => $page, 'per_page' => $per,
                'last_page' => max(1, (int) ceil($rows->count() / $per)), 'your_company_default' => $default],
            'table' => ['columns' => ['id', 'code', 'name', 'symbol', 'country', 'is_active', 'references_count', 'is_your_company_default'],
                'rows' => $slice->all()]];
    }

    private function t_get_currency(array $a, $actor): array
    {
        $v = Validator::make($a, ['currency_id' => 'sometimes|integer|min:1', 'code' => 'sometimes|string|max:10'])->validate();
        $c = $this->currencyVisible($v['currency_id'] ?? null, $v['code'] ?? null);
        if (! $c) return ['error' => 'Currency not found — resolve its id or exact 3-letter code from currencies_list first.'];
        $breakdown = app(CurrencyController::class)->referenceBreakdownFor($c->code);
        $default = $this->currencyCompanyDefault();
        return ['summary' => "{$c->name} ({$c->code}) — ".($c->is_active ? 'active' : 'INACTIVE')
            .($breakdown ? '; referenced by '.implode(', ', $breakdown) : '; no references anywhere').'.',
            'data' => $c->only(['id', 'code', 'name', 'symbol', 'country', 'is_active']) + [
                'is_your_company_default' => $default !== null && $c->code === $default,
                'assignable_to_new_records' => (bool) $c->is_active,
                'deletable' => $breakdown === [],
                'reference_breakdown' => $breakdown,
                'references_total' => array_sum(array_map(fn ($p) => (int) $p, $breakdown)),
            ]];
    }

    private function t_create_currency(array $a, $actor): array
    {
        if ($err = $this->currencyWriteGate($actor)) return $err;
        $raw = Arr::only($a, ['code', 'name', 'symbol', 'country', 'is_active']);
        if (isset($raw['code'])) $raw['code'] = mb_strtoupper(trim((string) $raw['code']));
        $payload = Validator::make($raw, [
            'code' => 'required|string|size:3|alpha|unique:currencies,code', 'name' => 'required|string|max:255',
            'symbol' => 'nullable|string|max:10', 'country' => 'nullable|string|max:255', 'is_active' => 'boolean',
        ])->validate();
        $payload['is_active'] = $payload['is_active'] ?? true;
        $scope = self::currencyFingerprint($actor, ['create', $payload]);
        if (! self::confirmTokenValid($a, 'create_currency', $scope, $actor)) {
            return ['summary' => 'Review the new currency, then ask for explicit confirmation. The code is permanent — every record stores it as plain text.',
                'data' => $this->currencyMutationPending($actor, 'create_currency', ['create' => $payload], $scope)];
        }
        return $this->callCurrencyController(fn () => app(CurrencyController::class)->store($this->currencyRequest('POST', '/api/currencies', $payload)));
    }

    private function t_update_currency(array $a, $actor): array
    {
        if ($err = $this->currencyWriteGate($actor)) return $err;
        $c = $this->currencyVisible(filter_var($a['currency_id'] ?? null, FILTER_VALIDATE_INT) ?: null, null);
        if (! $c) return ['error' => 'Currency not found — resolve its id from currencies_list first.'];
        $changes = $a['changes'] ?? [];
        if (! is_array($changes) || ! $changes) return ['error' => 'changes must be an object of supported fields (name, symbol, country, is_active).'];
        if (array_key_exists('code', $changes)) {
            return ['error' => 'A currency code can never change — it is stored as plain text on every referencing record. To retire it, set is_active=false instead.'];
        }
        $changes = Validator::make($changes, [
            'name' => 'sometimes|string|max:255', 'symbol' => 'sometimes|nullable|string|max:10',
            'country' => 'sometimes|nullable|string|max:255', 'is_active' => 'sometimes|boolean',
        ])->validate();
        $diff = [];
        foreach ($changes as $k => $v) {
            if ($c->{$k} !== $v) $diff[$k] = ['from' => $c->{$k}, 'to' => $v];
        }
        if (! $diff) return ['error' => 'No actual changes — every supplied field already matches.'];
        if (isset($diff['is_active']) && $diff['is_active']['to'] === false && $c->code === $this->currencyCompanyDefault()) {
            return ['error' => "{$c->code} is your active company's default currency — point the company at another currency first (Businesses → edit company), then deactivate."];
        }
        $scope = self::currencyFingerprint($actor, ['update', $c->id, $c->updated_at, $diff], $c);
        if (! self::confirmTokenValid($a, 'update_currency', $scope, $actor)) {
            return ['summary' => 'Review the exact changes below, then ask for explicit confirmation.'
                .(isset($diff['is_active']) && $diff['is_active']['to'] === false ? ' Deactivating removes it from pickers for NEW records only — existing references keep working.' : ''),
                'data' => $this->currencyMutationPending($actor, 'update_currency', ['currency_id' => $c->id, 'code' => $c->code, 'changes' => $diff], $scope)];
        }
        $payload = array_merge($c->only(['name', 'symbol', 'country', 'is_active']), $changes);
        return $this->callCurrencyController(fn () => app(CurrencyController::class)->update(
            $this->currencyRequest('PUT', '/api/currencies/'.$c->id, $payload), $c));
    }

    private function t_delete_currency(array $a, $actor): array
    {
        if ($err = $this->currencyWriteGate($actor)) return $err;
        $c = $this->currencyVisible(filter_var($a['currency_id'] ?? null, FILTER_VALIDATE_INT) ?: null, null);
        if (! $c) return ['error' => 'Currency not found — resolve its id from currencies_list first.'];
        if (($a['confirm_code'] ?? '') !== $c->code) return ['error' => "confirm_code must be exactly \"{$c->code}\"."];
        $breakdown = app(CurrencyController::class)->referenceBreakdownFor($c->code);
        if ($breakdown) {
            return ['error' => "Cannot delete {$c->code} — still referenced by: ".implode(', ', $breakdown)
                .'. Deactivate it instead (update_currency with is_active=false); existing records keep resolving while pickers stop offering it.'];
        }
        $scope = self::currencyFingerprint($actor, ['delete', $c->id, $c->updated_at], $c);
        if (! self::confirmTokenValid($a, 'delete_currency', $scope, $actor)) {
            return ['summary' => "{$c->name} ({$c->code}) has no references and can be deleted. This cannot be undone — ask for explicit confirmation.",
                'data' => $this->currencyMutationPending($actor, 'delete_currency', ['currency_id' => $c->id, 'code' => $c->code], $scope)];
        }
        return $this->callCurrencyController(fn () => app(CurrencyController::class)->destroy($c));
    }

    private function t_get_currencies_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Currency page — the platform catalog, in full.', 'title' => 'Currency page — complete guide', 'steps' => [
            'The Currency page is ONE platform-wide catalog shared by every company on the installation — this is reference data, not tenant data. Everyone with currencies.view sees the same list; there is no company or branch filtering because none exists.',
            'Columns: Code (3-letter, e.g. USD), Name, Symbol, Country/Region, and an Active/Inactive status badge. The shared table sorts and exports to CSV. Live-refresh keeps it current.',
            'Inactive means: hidden from pickers for NEW records (employee salaries, company defaults, expense/delivery documents). Existing records that already use the code keep resolving and displaying it — nothing is retroactively converted.',
            'The CODE is immutable after creation — even the platform owner cannot rename it. Every consumer (companies, employees, payslips, allowances, deductions, advances, deliveries) stores the code as plain text rather than a foreign key, so a rename would silently orphan every reference.',
            'Deleting is platform-owner-only and refused while ANY record references the code — the page disables the delete action as "in use (N)" and the backend lists the exact sources. Deactivation is the intended retirement path for used codes.',
            'Add/Edit/Delete are platform-owner-only, full stop. The currencies.manage permission is platform-reserved — no tenant role can hold it (assignment is refused), and the controller re-checks superadmin server-side, so the assistant\'s write tools refuse non-owner actors outright.',
            'A company\'s DEFAULT currency is NOT set here — it lives on the company record (Businesses/Companies → edit company → Default Currency picker, which only offers active codes). Deactivating the code a company currently uses is refused by the assistant and would leave the company on an inactive code on the page flow too — change the default first.',
            'Amount formatting (decimal precision, thousand separators) comes from each company\'s own settings, not from the currency row — the same USD code can display 2 decimals in one company and 3 in another.',
            'There are NO exchange rates anywhere in this system — no conversion, no rate history, no multi-currency pricing. A payslip with two currency columns skips assignments whose currency matches neither rather than converting. If a user asks to "convert" or "at today\'s rate", say the system does not convert — the amount must be entered in the record\'s own currency.',
            'Every write is audited in the audit trail (created/updated/deleted with old→new values); opening a currency\'s detail on the page also writes a "viewed" entry.',
            'Assistant tools: currencies_list / get_currency (reads — same payload the page shows, plus the per-source reference breakdown); create_currency / update_currency / delete_currency (platform owner only — preview, explicit confirmation, one-time token). The assistant cannot change a company\'s default currency from chat; that is a company-record edit.',
        ], 'action' => $actor->hasPermission('currencies.view') ? ['type' => 'navigate', 'key' => 'currency', 'label' => 'Currency'] : null], fn ($v) => $v !== null);
    }

    private function currencyCompanyDefault(): ?string
    {
        $id = session('current_company_id');
        return $id ? \App\Models\Company::find($id)?->default_currency_code : null;
    }

    private function currencyWriteGate($actor): ?array
    {
        // Mirrors the controller: currencies.manage is platform-reserved AND
        // assertSuperadmin() runs server-side — no tenant path exists.
        return $actor->isSuperadmin() ? null
            : ['error' => 'Only the platform owner can manage currencies — currencies are shared reference data for every company.'];
    }

    private function currencyRequest(string $method, string $uri, array $payload): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function callCurrencyController(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Currency operation failed.', 'data' => Arr::except($body, ['data'])];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
    }

    private static function currencyFingerprint($actor, array $payload, ?Currency $currency = null): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, session('current_company_id'), session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']), $fresh->permissionCodes(),
            $currency?->only(['id', 'code', 'name', 'symbol', 'country', 'is_active', 'updated_at'])]));
    }

    private function currencyMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-currency-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'currency_id' => $details['currency_id'] ?? null, 'branch_id' => session('current_branch_id'), 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingCurrencyConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-currency-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending) || (int) $pending['branch_id'] !== (int) session('current_branch_id')) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'currency_id', 'confirm_token']);
    }
}
