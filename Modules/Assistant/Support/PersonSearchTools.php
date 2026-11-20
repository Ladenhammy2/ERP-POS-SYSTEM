<?php

namespace Modules\Assistant\Support;

use App\Models\HRMbot\Employee;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmContact;

/**
 * Universal people search — one query fans out across every people
 * directory in the company (POS customers, suppliers, employees, system
 * users and CRM contacts) instead of making the caller pick the right
 * tool first. Each directory is checked only when the caller holds its
 * view permission, so the result mirrors exactly what they could open
 * in the sidebar — no cross-permission leakage. When nothing matches,
 * the reply carries the creation paths so the model can offer them.
 */
trait PersonSearchTools
{
    /** kind => [label, view permission, nav key, nav label, creation blurb, create permission] */
    private const PERSON_SOURCES = [
        'customer' => ['Customers', 'customers.view', 'pos.customers', 'Open Customers',
            'a customer in Customers → Add (sales, credit balance and loyalty points attach to them)', 'customers.create'],
        'supplier' => ['Suppliers', 'suppliers.view', 'pos.suppliers', 'Open Suppliers',
            'a supplier in Suppliers → Add (purchase orders and payments link to them)', 'suppliers.create'],
        'employee' => ['Employees', 'employee.view', 'employee', 'Open Employees',
            'an employee in Employees → Add (payroll, attendance and leave follow)', 'employee.create'],
        'user'     => ['System users', 'users.view', 'users', 'Open Users',
            'a system user in Users → Add (a login account with a role)', 'users.create'],
        'contact'  => ['CRM contacts', 'crm.view', 'crm', 'Open CRM',
            'a CRM lead in CRM → Contacts → Add (pipeline, follow-ups and proposals)', 'crm.leads.manage'],
    ];

    private const PERSON_TOOLS = [
        'find_person' => [
            'description' => "Universal people search — ONE query across every people directory in this company: POS customers, suppliers, employees, system users (login accounts) and CRM leads/contacts (when the Crm module is enabled). Use for 'who is X', 'find X', 'do we have a customer/supplier/employee named X', phone or email lookups, and BEFORE creating a person to avoid duplicates. Only the directories the caller can view are searched — the result lists which kinds were checked. When nobody matches, it returns the creation paths (customer / supplier / employee / system user / CRM lead) so you can offer them.",
            'parameters' => [
                'query' => ['type' => 'string', 'required' => true, 'description' => 'Name, code, email or phone fragment — e.g. "amina", "CUS-0004", "EMP-0012", "0712…"'],
            ],
            'permission' => ['customers.view', 'suppliers.view', 'employee.view', 'users.view', 'crm.view'],
            'handler' => 't_find_person',
        ],
    ];

    private function t_find_person(array $a, $user): array
    {
        $q = trim((string) ($a['query'] ?? ''));
        if ($q === '') {
            return ['summary' => 'Give me a name, code, email or phone fragment to search — e.g. query="amina" or query="0712".'];
        }
        $like = '%' . $q . '%';

        $rows = [];
        $checked = [];
        $hidden = [];

        // ---- POS customers -------------------------------------------------
        if ($user->hasPermission(self::PERSON_SOURCES['customer'][1])) {
            $checked[] = 'customers';
            Customer::query()
                ->where(fn ($w) => $w
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('alt_phone', 'like', $like))
                ->orderBy('name')->limit(8)->get()
                ->each(function ($c) use (&$rows) {
                    $rows[] = [
                        'found_as' => 'Customer',
                        'name' => $c->name,
                        'ref' => $c->code ?: '—',
                        'contact' => $this->personContact($c->email, $c->phone ?: $c->alt_phone),
                        'details' => trim(collect([
                            $c->type && $c->type !== 'customer' ? ucfirst($c->type) : null,
                            isset($c->is_active) && ! $c->is_active ? 'inactive' : null,
                            ($c->credit_balance ?? 0) > 0 ? 'credit balance ' . number_format((float) $c->credit_balance, 2) : null,
                        ])->filter()->implode(' · ')) ?: '—',
                    ];
                });
        } else {
            $hidden[] = 'customers';
        }

        // ---- Suppliers -----------------------------------------------------
        if ($user->hasPermission(self::PERSON_SOURCES['supplier'][1])) {
            $checked[] = 'suppliers';
            Supplier::query()
                ->where(fn ($w) => $w
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('contact_person', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('alt_phone', 'like', $like))
                ->orderBy('name')->limit(8)->get()
                ->each(function ($s) use (&$rows) {
                    $rows[] = [
                        'found_as' => 'Supplier',
                        'name' => $s->name,
                        'ref' => $s->code ?: '—',
                        'contact' => $this->personContact($s->email, $s->phone ?: $s->alt_phone),
                        'details' => trim(collect([
                            $s->contact_person ? "contact: {$s->contact_person}" : null,
                            isset($s->is_active) && ! $s->is_active ? 'inactive' : null,
                        ])->filter()->implode(' · ')) ?: '—',
                    ];
                });
        } else {
            $hidden[] = 'suppliers';
        }

        // ---- Employees -----------------------------------------------------
        if ($user->hasPermission(self::PERSON_SOURCES['employee'][1])) {
            $checked[] = 'employees';
            $this->employeeMatches($q)
                ->each(function ($e) use (&$rows) {
                    $rows[] = [
                        'found_as' => 'Employee',
                        'name' => $e->name,
                        'ref' => $e->employee_number,
                        'contact' => $this->personContact($e->email, $e->phone),
                        'details' => trim(collect([
                            $e->department?->name,
                            $e->job_title,
                            $e->status && $e->status !== 'active' ? $e->status : null,
                        ])->filter()->implode(' · ')) ?: '—',
                    ];
                });
        } else {
            $hidden[] = 'employees';
        }

        // ---- System users (login accounts attached to this company) --------
        if ($user->hasPermission(self::PERSON_SOURCES['user'][1])) {
            $checked[] = 'system users';
            $companyId = (int) session('current_company_id');
            User::query()
                ->where(fn ($w) => $w
                    ->where('name', 'like', $like)
                    ->orWhere('username', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like))
                ->where(fn ($w) => $w
                    ->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                    ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $companyId)))
                ->orderBy('name')->limit(8)->get()
                ->each(function ($u) use (&$rows) {
                    $rows[] = [
                        'found_as' => 'System user',
                        'name' => $u->name,
                        'ref' => $u->username ?: '—',
                        'contact' => $this->personContact($u->email, $u->phone),
                        'details' => trim(collect([
                            $u->role ? ucfirst(str_replace('_', ' ', (string) $u->role)) : null,
                            $u->status && $u->status !== 'active' ? $u->status : null,
                        ])->filter()->implode(' · ')) ?: '—',
                    ];
                });
        } else {
            $hidden[] = 'system users';
        }

        // ---- CRM contacts (module-gated) -----------------------------------
        $crmOn = self::moduleEnabled('Crm');
        if ($crmOn && $user->hasPermission(self::PERSON_SOURCES['contact'][1])) {
            $checked[] = 'CRM contacts';
            $nameExpr = DB::getDriverName() === 'sqlite'
                ? "first_name || ' ' || last_name"
                : "CONCAT(first_name, ' ', last_name)";
            CrmContact::query()
                ->where(fn ($w) => $w
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhereRaw("{$nameExpr} LIKE ?", [$like])
                    ->orWhere('company_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('mobile', 'like', $like)
                    ->orWhere('alternate_number', 'like', $like))
                ->orderBy('first_name')->limit(8)->get()
                ->each(function ($c) use (&$rows) {
                    $rows[] = [
                        'found_as' => 'CRM ' . ($c->type ?: 'contact'),
                        'name' => trim("{$c->first_name} {$c->last_name}") ?: ($c->company_name ?: '—'),
                        'ref' => $c->company_name ?: '—',
                        'contact' => $this->personContact($c->email, $c->mobile ?: $c->alternate_number),
                        'details' => trim(collect([
                            $c->contact_status ? ucfirst(str_replace('_', ' ', (string) $c->contact_status)) : null,
                            $c->anonymized_at ? 'anonymized' : null,
                        ])->filter()->implode(' · ')) ?: '—',
                    ];
                });
        } elseif ($crmOn) {
            $hidden[] = 'CRM contacts';
        }

        // ---- Compose -------------------------------------------------------
        if ($rows === []) {
            // Creation paths: only directories the caller can both see AND
            // create in — suggesting a page they can't edit is a dead end.
            $paths = collect(self::PERSON_SOURCES)
                ->filter(fn ($s, $kind) => $user->hasPermission([$s[1], $s[5]])
                    && ($kind !== 'contact' || $crmOn))
                ->map(fn ($s) => $s[4])
                ->values()->all();

            $scope = $checked !== [] ? implode(', ', $checked) : 'none (your role cannot view any people directory)';
            $summary = "No one matching '{$q}' in {$scope}.";
            if ($paths !== []) {
                $summary .= ' To add them, I can take you to create ' . implode(', or ', $paths) . ' — which should it be?';
            }

            $result = ['summary' => $summary];
            // Offer the first viewable directory's page as the quick action.
            foreach (self::PERSON_SOURCES as $kind => $src) {
                $visible = in_array(strtolower($src[0]), array_map('strtolower', $checked), true);
                if ($visible && $user->hasPermission($src[1])) {
                    $result['action'] = ['type' => 'navigate', 'key' => $src[2], 'label' => $src[3]];
                    break;
                }
            }

            return $result;
        }

        $counts = [];
        foreach ($rows as $r) {
            $k = $r['found_as'];
            $counts[$k] = ($counts[$k] ?? 0) + 1;
        }
        $breakdown = implode(', ', array_map(fn ($k, $n) => "{$n} {$k}" . ($n > 1 ? 's' : ''), array_keys($counts), $counts));
        $note = $hidden !== [] ? ' (not searched — no permission: ' . implode(', ', $hidden) . ')' : '';

        return [
            'summary' => count($rows) . " match" . (count($rows) === 1 ? '' : 'es') . " for '{$q}' — {$breakdown}{$note}.",
            'data' => ['query' => $q, 'checked' => $checked, 'not_visible' => $hidden],
            'table' => self::tbl(
                [$this->col('found_as', 'Found as'), $this->col('name', 'Name'), $this->col('ref', 'Ref'), $this->col('contact', 'Contact'), $this->col('details', 'Details')],
                $rows
            ),
        ];
    }

    private function personContact(?string $email, ?string $phone): string
    {
        return trim(implode('  ', array_filter([$email, $phone]))) ?: '—';
    }
}
