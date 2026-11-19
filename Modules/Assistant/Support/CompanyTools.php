<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\CompanyController;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

trait CompanyTools
{
    private const COMPANIES_VIEW = ['companies.view', 'companies.edit', 'companies.manage'];

    private const COMPANY_TOOLS = [
        'companies_list' => [
            'description' => 'The Companies page: every business YOUR account may see (superadmin sees the whole platform; members see companies they belong to — directly or via a branch). Shows name, email, phone, country, Active/Suspended status, the current-company flag, and per-company reference counts (users, branches, employees, sales, purchases, payslips). Search name/email/country.',
            'parameters' => ['search' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['all', 'active', 'suspended']],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => self::COMPANIES_VIEW, 'handler' => 't_companies_list',
        ],
        'get_company' => [
            'description' => 'One company you may access, by company_id or exact name: full profile, status, branding paths, every Settings value, the reference counts that decide the delete warning, whether it is your current company and whether you may edit or delete it. Gateway secrets are never returned.',
            'parameters' => ['target_company_id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
            'permission' => self::COMPANIES_VIEW, 'handler' => 't_get_company',
        ],
        'switch_company' => [
            'description' => 'Switch your ACTIVE company to another one you may access — the session tenant changes, every subsequent answer scopes to it, and your branch selection resets. Admin or platform owner only; target must be one of your companies. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['target_company_id' => ['type' => 'integer', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => self::COMPANIES_VIEW, 'handler' => 't_switch_company',
        ],
        'create_company' => [
            'description' => 'Provision a new business/tenant — PLATFORM OWNER ONLY. Required: name. Optional: the same Settings fields (legal_name, email, phone, address…, default_currency_code must be an active currency). Creation is atomic: company row + module seeds + your membership + audit. Preview + explicit confirmation + confirm_token.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'fields' => ['type' => 'object', 'description' => 'Optional Settings fields (no files/secrets) to seed at creation.'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'companies.create', 'handler' => 't_create_company',
        ],
        'delete_company' => [
            'description' => 'Delete an entire business — PLATFORM OWNER ONLY, irreversible. Every branch, employee, sale, purchase and record under it cascades; the company\'s own audit rows detach instead of dying. Refused for YOUR active company (switch first). Requires confirm_name matching the exact company name, then explicit confirmation + confirm_token. The preview lists the exact cascade counts.',
            'parameters' => ['target_company_id' => ['type' => 'integer', 'required' => true],
                'confirm_name' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'companies.delete', 'handler' => 't_delete_company',
        ],
        'get_companies_guide' => [
            'description' => 'Complete Companies page guide: who sees which businesses, the table and status badges, the delete cascade warning with reference counts, the type-the-name confirmation, the you-cannot-delete-your-current-company rule, switching, and provisioning.',
            'parameters' => [], 'permission' => null, 'handler' => 't_get_companies_guide',
        ],
    ];

    private function companyRows($actor): array
    {
        // The page's own payload — decorated with references + is_current,
        // secrets already stripped by the controller.
        $body = app(CompanyController::class)->index()->getData(true);
        return [$body['data'] ?? []];
    }

    private function companyVisible($actor, ?int $id, ?string $name): ?array
    {
        [$rows] = $this->companyRows($actor);
        return collect($rows)->first(function ($c) use ($id, $name) {
            return ($id && (int) $c['id'] === $id) || ($name && strcasecmp($c['name'] ?? '', $name) === 0);
        });
    }

    private function t_companies_list(array $a, $actor): array
    {
        $v = Validator::make($a, ['search' => 'sometimes|string|max:200', 'status' => 'sometimes|in:all,active,suspended',
            'page' => 'sometimes|integer|min:1|max:100000', 'per_page' => 'sometimes|integer|min:1|max:100'])->validate();
        [$rows] = $this->companyRows($actor);
        $rows = collect($rows)->map(fn ($c) => Arr::only($c, [
            'id', 'name', 'legal_name', 'email', 'phone', 'country', 'is_active', 'is_current', 'references', 'logo_path',
        ]));
        if (! empty($v['search'])) {
            $q = mb_strtolower(trim($v['search']));
            $rows = $rows->filter(fn ($c) => str_contains(mb_strtolower(($c['name'] ?? '').($c['email'] ?? '').($c['country'] ?? '').($c['legal_name'] ?? '')), $q));
        }
        if (($v['status'] ?? 'all') !== 'all') {
            $want = $v['status'] === 'active';
            $rows = $rows->filter(fn ($c) => (bool) $c['is_active'] === $want);
        }
        $rows = $rows->values();
        $per = min(max((int) ($v['per_page'] ?? 100), 1), 100);
        $page = (int) ($v['page'] ?? 1);
        $slice = $rows->slice(($page - 1) * $per, $per)->values();
        return ['summary' => $rows->count().' companies visible to you'
            .($actor->isSuperadmin() ? ' (the whole platform)' : ' (your memberships only — foreign tenants are invisible, not just hidden)').'.',
            'data' => ['total' => $rows->count(), 'page' => $page, 'per_page' => $per,
                'last_page' => max(1, (int) ceil($rows->count() / $per)),
                'current_company_id' => (int) session('current_company_id') ?: null],
            'table' => ['columns' => ['id', 'name', 'legal_name', 'email', 'phone', 'country', 'is_active', 'is_current', 'references'],
                'rows' => $slice->all()]];
    }

    private function t_get_company(array $a, $actor): array
    {
        $v = Validator::make($a, ['target_company_id' => 'sometimes|integer|min:1', 'name' => 'sometimes|string|max:255'])->validate();
        $row = $this->companyVisible($actor, $v['target_company_id'] ?? null, $v['name'] ?? null);
        if (! $row) return ['error' => 'Company not found — it does not exist or is outside your accessible companies.'];
        $company = Company::find($row['id']);
        $data = Arr::except($company->toArray(), ['email_gateway_config', 'sms_gateway_config']);
        $data['gateways_note'] = 'Gateway configs exist but their non-secret fields are only returned via get_company_settings (session company) — never secrets, never another tenant\'s details.';
        $data['references'] = $row['references'] ?? [];
        $data['is_current'] = (bool) ($row['is_current'] ?? false);
        $data['editable_by_you'] = $actor->isSuperadmin() || $actor->hasCompanyAccess($company->id);
        $data['deletable_by_you'] = $actor->isSuperadmin() && ! $data['is_current'];
        $data['switchable_to'] = ! $data['is_current'] && ($actor->isSuperadmin() || $actor->isAdmin());
        return ['summary' => "{$company->name} — ".($company->is_active ? 'Active' : 'SUSPENDED')
            .($data['is_current'] ? ', your current company' : '')
            .'. '.array_sum((array) $data['references']).' records reference it.',
            'data' => $data];
    }

    private function t_switch_company(array $a, $actor): array
    {
        $id = filter_var($a['target_company_id'] ?? null, FILTER_VALIDATE_INT);
        if (! $id) return ['error' => 'target_company_id is required — resolve it from companies_list first.'];
        if ((int) session('current_company_id') === $id) return ['error' => 'That IS your current company — nothing to switch.'];
        $target = Company::find($id);
        if (! $target) return ['error' => 'Company not found.'];
        if (! $actor->isSuperadmin() && ! $actor->isAdmin()) {
            return ['error' => 'Company switching is admin-only — ask an administrator to move you, or use an account with admin rights.'];
        }
        if (! $actor->isSuperadmin() && ! $actor->accessibleCompanies()->contains('id', $target->id)) {
            return ['error' => 'You do not have access to that company — it is outside your memberships.'];
        }
        $scope = self::companyFingerprint($actor, ['switch', $id]);
        if (! self::confirmTokenValid($a, 'switch_company', $scope, $actor)) {
            return ['summary' => "Switch your active company from '".(Company::find((int) session('current_company_id'))?->name ?? '?')."' to '{$target->name}'? Every subsequent answer will be scoped to {$target->name}, and your branch selection resets. Ask for explicit confirmation.",
                'data' => $this->companyMutationPending($actor, 'switch_company', ['company_id' => $id, 'target' => $target->name, 'suspended' => ! $target->is_active], $scope)];
        }
        $result = $this->callCompanyController2(fn () => app(CompanyController::class)->switch($id));
        if (isset($result['summary'])) {
            $result['data']['new_active_company'] = $target->only(['id', 'name', 'is_active']);
            $result['data']['branch_reset'] = true;
        }
        return $result;
    }

    private function t_create_company(array $a, $actor): array
    {
        if (! $actor->isSuperadmin()) {
            return ['error' => 'Only the platform owner can create a business — companies are billing tenants, not tenant configuration.'];
        }
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') return ['error' => 'name is required for the new company.'];
        $extra = $a['fields'] ?? [];
        if (! is_array($extra)) return ['error' => 'fields must be an object of Settings fields.'];
        if ($bad = array_diff(array_keys($extra), self::SETTING_KEYS)) {
            return ['error' => 'Not company fields (or not chat-creatable): '.implode(', ', $bad).'. logo/letterhead upload and gateway secrets happen on the page after creation.'];
        }
        $payload = ['name' => $name] + $extra;
        $scope = self::companyFingerprint($actor, ['create', $payload]);
        if (! self::confirmTokenValid($a, 'create_company', $scope, $actor)) {
            return ['summary' => "Review the new business '{$name}', then ask for explicit confirmation. Provisioning is atomic: the company row, module seeds (chart of accounts, CRM metadata…), your membership and the audit row commit together — a failed step rolls back the whole tenant.",
                'data' => $this->companyMutationPending($actor, 'create_company', ['create' => $payload], $scope)];
        }
        return $this->callCompanyController2(fn () => app(CompanyController::class)->create(
            $this->companyRequest('POST', '/api/companies', $payload)));
    }

    private function t_delete_company(array $a, $actor): array
    {
        if (! $actor->isSuperadmin()) {
            return ['error' => 'Only the platform owner can delete a business — companies.delete is platform-reserved.'];
        }
        $id = filter_var($a['target_company_id'] ?? null, FILTER_VALIDATE_INT);
        $target = $id ? Company::find($id) : null;
        if (! $target) return ['error' => 'Company not found — resolve its id from companies_list first.'];
        if ((int) session('current_company_id') === $target->id) {
            return ['error' => "You cannot delete '{$target->name}' while it is your active company — switch to another business first. The delete audit is written into the session company's stream, so it must still exist afterwards."];
        }
        if (($a['confirm_name'] ?? '') !== $target->name) {
            return ['error' => "confirm_name must be exactly \"{$target->name}\" — the same type-the-name gate the page uses."];
        }
        [$rows] = $this->companyRows($actor);
        $refs = collect($rows)->firstWhere('id', $target->id)['references'] ?? [];
        $scope = self::companyFingerprint($actor, ['delete', $id, $refs], $target);
        if (! self::confirmTokenValid($a, 'delete_company', $scope, $actor)) {
            $labels = ['users' => 'member user grants', 'branches' => 'branches', 'employees' => 'employees',
                'sales' => 'sales', 'purchases' => 'purchase orders', 'payslips' => 'payslips'];
            $cascade = collect($refs)->filter()->map(fn ($n, $k) => "{$n} {$labels[$k]}")->values()->all();
            return ['summary' => "Deleting '{$target->name}' removes the ENTIRE business — this cannot be undone."
                .($cascade ? ' It will permanently delete: '.implode(', ', $cascade).'.' : ' It currently has no member, branch, employee or transaction records.')
                .' Ask for explicit confirmation.',
                'data' => $this->companyMutationPending($actor, 'delete_company', ['company_id' => $id, 'name' => $target->name, 'cascade' => $refs], $scope)];
        }
        return $this->callCompanyController2(fn () => app(CompanyController::class)->destroy($id));
    }

    private function t_get_companies_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Companies page — tenants, switching, provisioning and deletion.', 'title' => 'Companies page — complete guide', 'steps' => [
            'A company IS a tenant — its own users, branches, employees, sales, payroll and audit trail, fully isolated from every other company. The page lists only what you may touch: the platform owner sees all businesses; members see companies they belong to (a branch-only membership counts — you still land inside that tenant).',
            'Columns: Name, Email, Phone, Country, and a status badge — Active or Suspended. Suspended tenants stay in the list for the owner but disappear from member pickers and reject logins. Live-refresh keeps the list current.',
            'Row actions: Edit opens the full company form (needs companies.edit/manage plus company-level access — a branch-restricted member can see but never edit); Delete exists only for the platform owner and is disabled on your CURRENT company.',
            'Delete is catastrophic and honest about it: the confirmation lists exactly what cascades — member user grants, branches, employees, sales, purchase orders, payslips — then demands the company\'s name typed back verbatim. You cannot delete the company you are standing in (the audit row is written into the session stream), and the tenant\'s own audit rows detach to NULL rather than dying with it.',
            'Creating a company is platform-owner-only: one atomic transaction writes the row, runs every enabled module\'s seedForCompany (chart of accounts, CRM metadata, module data), attaches the creator, and audits. A failed step leaves no half-seeded tenant. Branding files and gateway secrets are configured afterwards on the Companies/Settings pages.',
            'Switching companies is the sidebar selector, not a Companies-page button — admin-only, only among your own memberships (superadmin anywhere), and it resets your branch selection since the old branch belongs to the old tenant.',
            'Editing is one shared form — the SAME fields the Settings → Company Details tab shows (identity, address, tax, currency/timezone/format preferences, branding files). Tenant members can only edit their own company; the platform owner edits any.',
            'Gateway credentials are never returned to the page or the assistant — write-only secrets; blank on save means "keep the stored value".',
            'What is NOT here: per-user membership management is the Users page; the company\'s own settings live on the Settings tab; subscription/package assignment is the platform owner\'s Billing area — not this form.',
            'Assistant tools: companies_list / get_company (scoped reads mirroring the page), switch_company (admin-only, resets branch), create_company / delete_company (platform-owner-only with the real cascade preview and type-name gate). Everything mutating is preview → explicit confirmation → one-time token.',
        ], 'action' => $actor->hasPermission(self::COMPANIES_VIEW) ? ['type' => 'navigate', 'key' => 'companies', 'label' => 'Companies'] : null], fn ($v) => $v !== null);
    }

    private function companyRequest(string $method, string $uri, array $payload): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function callCompanyController2(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Company operation failed.', 'data' => Arr::except($body, ['data'])];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
    }

    private static function companyFingerprint($actor, array $payload, ?Company $company = null): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, session('current_company_id'), session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']), $fresh->permissionCodes(),
            $fresh->accessibleCompanies()->pluck('id')->all(),
            $company?->only(['id', 'name', 'is_active', 'updated_at'])]));
    }

    private function companyMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-company-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'company_id' => $details['company_id'] ?? null, 'branch_id' => session('current_branch_id'), 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingCompanyConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-company-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending) || (int) $pending['branch_id'] !== (int) session('current_branch_id')) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'company_id', 'confirm_token']);
    }
}
