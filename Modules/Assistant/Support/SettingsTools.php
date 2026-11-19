<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\CompanyController;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

trait SettingsTools
{
    private const SETTINGS_VIEW = ['settings.view', 'companies.view', 'companies.edit', 'companies.manage'];

    /** Every key the company update rules() accepts that chat may carry —
     *  files (logo/letterhead) and gateway secrets are deliberately absent. */
    private const SETTING_KEYS = [
        'name', 'legal_name', 'description', 'email', 'phone', 'website',
        'address', 'city', 'state', 'postal_code', 'country', 'tax_number', 'registration_number',
        'default_currency_code', 'timezone', 'date_format', 'currency_symbol_position',
        'default_retail_profit_percent', 'default_wholesale_profit_percent', 'fiscal_year_start',
        'default_pagination', 'pos_idle_lock_minutes', 'page_live_refresh_seconds',
        'default_currency_precision', 'invoice_header_color', 'pos_max_discount_percent',
        'attendance_geofence_required', 'receipt_settings',
        'email_gateway_config', 'sms_gateway_config', 'is_active',
    ];

    private const GATEWAY_SECRETS = ['password', 'api_key', 'api_secret', 'token'];

    private const SETTINGS_TOOLS = [
        'get_company_settings' => [
            'description' => 'Everything on the Settings page for YOUR active company, organized by its three tabs: Company Details (identity, address, tax, preferences, branding), General Settings (pagination, POS lock, refresh, precision, discount cap, geofence, receipt layout) and Gateways (email/SMS). Gateway secrets are never returned — same as the API. Includes whether YOU may edit and your subscription status.',
            'parameters' => ['tab' => ['type' => 'string', 'enum' => ['all', 'company', 'general', 'gateways']]],
            'permission' => self::SETTINGS_VIEW, 'handler' => 't_get_company_settings',
        ],
        'update_company_settings' => [
            'description' => 'Change Settings-page fields on YOUR active company via a `changes` object (partial update — omitted fields stay). Needs companies.edit AND company-level access (branch-restricted accounts cannot). Superadmin-only: is_active (and deactivating your session company is refused — switch first). NOT accepted: logo/letterhead files, gateway secret keys (password/api_key/api_secret/token — enter those on the Gateways tab directly), or any key outside the Settings form. Preview shows old→new; requires explicit confirmation + confirm_token.',
            'parameters' => [
                'changes' => ['type' => 'object', 'required' => true, 'description' => 'Field => new value. Any of: name, legal_name, description, email, phone, website, address, city, state, postal_code, country, tax_number, registration_number, default_currency_code, timezone, date_format, currency_symbol_position, default_retail_profit_percent, default_wholesale_profit_percent, fiscal_year_start, default_pagination, pos_idle_lock_minutes, page_live_refresh_seconds, default_currency_precision, invoice_header_color, pos_max_discount_percent, attendance_geofence_required, receipt_settings, email_gateway_config, sms_gateway_config, is_active'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'companies.edit', 'handler' => 't_update_company_settings',
        ],
        'settings_field_dictionary' => [
            'description' => 'The complete Settings field dictionary: every field on every tab — label, type, validation, default, WHERE it takes effect in the system and why it matters, plus which fields chat cannot carry (logo/letterhead files, gateway secrets, is_active for tenant users).',
            'parameters' => ['tab' => ['type' => 'string', 'enum' => ['all', 'company', 'general', 'gateways']], 'field' => ['type' => 'string']],
            'permission' => null, 'handler' => 't_settings_field_dictionary',
        ],
        'get_settings_guide' => [
            'description' => 'Complete Settings page guide: the three tabs and their gating, the read→cache→display and edit→validate→audit→propagate lifecycle, what each section controls, and the hard boundaries (file uploads, secrets, suspension, self-delete).',
            'parameters' => [], 'permission' => null, 'handler' => 't_get_settings_guide',
        ],
    ];

    private function settingsCompany($actor): ?Company
    {
        $id = session('current_company_id');
        return $id ? Company::find($id) : null;
    }

    private function settingsWritable($actor, Company $company): bool
    {
        return $actor->isSuperadmin() || $actor->hasCompanyAccess($company->id);
    }

    private function settingsTabs(Company $company): array
    {
        $c = $company->toArray();
        $pick = fn (array $keys) => Arr::only($c, $keys);
        return [
            'company' => [
                'basic' => $pick(['name', 'legal_name', 'description', 'email', 'phone', 'website', 'is_active']),
                'address' => $pick(['address', 'city', 'state', 'postal_code', 'country']),
                'tax_registration' => $pick(['tax_number', 'registration_number']),
                'preferences' => $pick(['default_currency_code', 'timezone', 'date_format', 'currency_symbol_position',
                    'default_retail_profit_percent', 'default_wholesale_profit_percent', 'fiscal_year_start']),
                'branding' => ['logo_path' => $c['logo_path'] ?? null, 'letterhead_path' => $c['letterhead_path'] ?? null,
                    'note' => 'Files are only uploaded on the page — chat cannot carry images.'],
            ],
            'general' => $pick(['default_pagination', 'pos_idle_lock_minutes', 'page_live_refresh_seconds',
                'default_currency_precision', 'currency_symbol_position', 'invoice_header_color',
                'pos_max_discount_percent', 'attendance_geofence_required', 'receipt_settings']),
            'gateways' => [
                // The API never echoes secrets; blank-key secrets mean "unchanged".
                'email_gateway_config' => Arr::except($company->email_gateway_config ?? [], self::GATEWAY_SECRETS),
                'sms_gateway_config' => Arr::except($company->sms_gateway_config ?? [], self::GATEWAY_SECRETS),
                'sms_api_key_set' => ! empty(($company->sms_gateway_config ?? [])['api_key']),
                'note' => 'Secret values are write-only and never displayed — _set flags show whether one is stored.',
            ],
        ];
    }

    private function t_get_company_settings(array $a, $actor): array
    {
        $v = Validator::make($a, ['tab' => 'sometimes|in:all,company,general,gateways'])->validate();
        $company = $this->settingsCompany($actor);
        if (! $company) return ['error' => 'No active company in this session — switch to a company first.'];
        $tabs = $this->settingsTabs($company);
        $tab = $v['tab'] ?? 'all';
        $data = [
            'company' => $company->only(['id', 'name', 'is_active']),
            'writable_by_you' => $this->settingsWritable($actor, $company),
            'tabs' => $tab === 'all' ? $tabs : Arr::only($tabs, $tab),
        ];
        // Live subscription summary — same payload api/company/current appends.
        try {
            $sub = app(CompanyController::class)->current()->getData(true)['data']['subscription'] ?? null;
            if ($sub) $data['subscription'] = $sub;
        } catch (\Throwable) {
        }
        return ['summary' => "Settings for {$company->name}"
            .($data['writable_by_you'] ? ' — you may edit them (companies.edit).' : ' — READ-ONLY for your account (companies.edit needed, and branch-restricted accounts can never edit).'),
            'data' => $data];
    }

    private function t_update_company_settings(array $a, $actor): array
    {
        $company = $this->settingsCompany($actor);
        if (! $company) return ['error' => 'No active company in this session — switch to a company first.'];
        if (! $this->settingsWritable($actor, $company)) {
            return ['error' => 'Company settings are company-level configuration — your access is branch-restricted, so you can view but never edit them.'];
        }
        $changes = $a['changes'] ?? null;
        if (! is_array($changes) || ! $changes) return ['error' => 'changes must be a non-empty object of Settings fields.'];
        if ($bad = array_diff(array_keys($changes), self::SETTING_KEYS)) {
            return ['error' => 'Not Settings fields (or not chat-editable): '.implode(', ', $bad)
                .'. logo/letterhead are file uploads on the Company Details tab; gateway secrets are entered on the Gateways tab directly.'];
        }
        foreach (['email_gateway_config', 'sms_gateway_config'] as $key) {
            if (isset($changes[$key]) && is_array($changes[$key])
                && array_intersect(array_keys($changes[$key]), self::GATEWAY_SECRETS)) {
                return ['error' => "Gateway secret keys (password/api_key/api_secret/token) never travel through chat — enter them on Settings → Gateways so they go straight to the server and are never echoed."];
            }
        }
        if (array_key_exists('is_active', $changes)) {
            if (! $actor->isSuperadmin()) {
                return ['error' => 'Suspension is a platform-owner lever — the Active checkbox is disabled for every tenant account.'];
            }
            if ($changes['is_active'] === false) {
                return ['error' => "You cannot suspend {$company->name} while it is your active company — switch to another business first (the session company must outlive its own audit row)."];
            }
        }
        try {
            $validated = Validator::make($changes, array_intersect_key(
                app(CompanyController::class)->rulesFor($company), $changes))->validate();
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        }
        $diff = [];
        foreach ($validated as $key => $value) {
            $old = $company->getAttribute($key);
            if (is_array($value) && is_array($old)) {
                foreach ($value as $k => $v) {
                    if (($old[$k] ?? null) !== $v) $diff["{$key}.{$k}"] = ['from' => $old[$k] ?? null, 'to' => $v];
                }
            } elseif ($old !== $value) {
                $diff[$key] = ['from' => $old, 'to' => $value];
            }
        }
        if (! $diff) return ['error' => 'No actual changes — every supplied field already matches the saved value.'];
        $scope = self::settingsFingerprint($actor, ['settings', $diff], $company);
        if (! self::confirmTokenValid($a, 'update_company_settings', $scope, $actor)) {
            return ['summary' => 'Review the exact changes below (old → new), then ask for explicit confirmation. Saving runs the same validation and writes an audited old→new entry; every page that reads these settings picks them up within ~10 minutes of cache or immediately on next save/refresh.',
                'data' => $this->settingsMutationPending($actor, 'update_company_settings', ['company_id' => $company->id, 'changes' => $diff], $scope)];
        }
        $payload = array_merge(['name' => $company->name], $validated);
        $result = $this->callCompanyController(fn () => app(CompanyController::class)->update(
            $this->settingsRequest('PUT', '/api/companies/'.$company->id, $payload), $company->id));
        if (isset($result['summary'])) $result['data']['propagation'] = 'The 10-minute company:current cache was just busted — consumers (pagination, currency precision, receipt layout, POS idle lock) see the new values on their next fetch.';
        return $result;
    }

    private function t_settings_field_dictionary(array $a, $actor): array
    {
        $v = Validator::make($a, ['tab' => 'sometimes|in:all,company,general,gateways', 'field' => 'sometimes|string|max:60'])->validate();
        $dict = self::fieldDictionary();
        if (! empty($v['field'])) {
            $q = $v['field'];
            foreach ($dict as $tab => $fields) {
                if (isset($fields[$q])) return ['summary' => "Field {$q} ({$tab} tab).", 'data' => ['tab' => $tab, 'field' => $q] + $fields[$q]];
            }
            foreach ($dict as $tab => $fields) {
                foreach ($fields as $key => $def) {
                    if (str_contains($key, $q) || str_contains(mb_strtolower($def['label']), mb_strtolower($q))) {
                        return ['summary' => "Field {$key} ({$tab} tab).", 'data' => ['tab' => $tab, 'field' => $key] + $def];
                    }
                }
            }
            return ['error' => "No Settings field named '{$q}' — ask for the dictionary to list every field."];
        }
        $tab = $v['tab'] ?? 'all';
        return ['summary' => 'Settings field dictionary — every field, its validation, default and where it takes effect.',
            'data' => ['tabs' => $tab === 'all' ? $dict : Arr::only($dict, $tab)]];
    }

    private function t_get_settings_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Settings page — all three tabs, the full lifecycle, every boundary.', 'title' => 'Settings page — complete guide', 'steps' => [
            'The page has THREE tabs — Company Details, General Settings, Gateways — and every write on all three lands on the same endpoint: PUT api/companies/{id} on your ACTIVE company. Reading is open to settings.view/companies.* holders; editing needs companies.edit AND company-level access — a branch-restricted account sees a read-only surface, never a form that can save.',
            'READ lifecycle: api/company/current resolves your session company → the redacted row is cached 10 minutes (company:current:{id}, auto-busted on every save, secrets never enter the cache) → the SPA\'s CompanySettingsProvider fans it out as useCompanySettings() — pagination size, currency precision, symbol position, date format, timezone, receipt layout, idle-lock minutes — plus the browser tab title and favicon. That is why one save changes every page at once.',
            'WRITE lifecycle: save → rules() validation → write + old→new audit row commit in ONE transaction → replaced logo/letterhead files are unlinked after commit → cache bust → the page refetches. A failed audit rolls the setting back; there are no silent writes.',
            'Company Details tab — Basic: name (everywhere — sidebar, PDFs, browser title), legal_name + description (formal docs/profile), email/phone/website (the contact block printed on invoices, receipts and payslips). Active checkbox = tenant suspension — platform-owner only; flipping it locks out every user of that business.',
            'Company Details — Address & Tax: address/city/state/postal/country print as the company address block; tax_number prints on invoices and the tax report header; registration_number on formal documents.',
            'Company Details — Preferences: default_currency_code (THE company money code — pickers offer ACTIVE codes only, changing it does NOT revalue existing records and no conversion exists anywhere); timezone (drives "today" for sales backdating, batch expiry, attendance shifts and report boundaries); date_format (every displayed date); currency_symbol_position (before/after — the code is printed, never the symbol glyph); retail/wholesale profit % (prefill on new-product forms only); fiscal_year_start (financial-report year boundary); logo + letterhead are FILE uploads — images up to 2MB, logo also becomes the favicon, letterhead the invoice-PDF banner. Chat cannot upload them.',
            'General tab: default_pagination (1–500 rows/page in shared tables); pos_idle_lock_minutes (1–480 — POS terminal re-locks and demands the cashier password); page_live_refresh_seconds (0/15–600 — auto-reloads every table/dashboard, pauses on hidden tabs); default_currency_precision (0–6 decimals everywhere); invoice_header_color (#RRGGBB on the invoice-PDF table header); pos_max_discount_percent (blank = no cap — above it, discounts need sales.discount_override); attendance_geofence_required (refuses web clock-ins outside configured locations instead of flagging them).',
            'General tab — receipt_settings: the POS receipt contract — mode a4|thermal, paper_width 58|80mm, auto_print, copies 1–3, show_logo/customer/cashier/tax_breakdown/due_balance/barcode, header_note + footer_text. All of it rides into the offline POS snapshot, so it works offline too.',
            'Gateways tab: email_gateway_config = from_address/from_name/reply_to overrides for outgoing mail — the SMTP transport itself lives in .env, NOT this form. sms_gateway_config = endpoint URL + sender_id + a write-only api_key; the dispatcher POSTs {to, message} JSON. Secrets are never echoed back — a blank field means "keep the stored value", which is why the API can safely return the config at all.',
            'Hard boundaries the assistant keeps: gateway secrets and image files NEVER travel through chat; is_active and cross-company edits are refused (the tool only ever touches YOUR session company); every change is preview + explicit confirmation + one-time token, identical to the page\'s own save.',
            'What is NOT here: company creation/deletion and company switching are the Businesses page and sidebar, not this form; timezone has no time_format sibling — the 24h clock is fixed; there is no settings history UI (old→new lives in the audit trail); tax RATES are their own page.',
            'Assistant tools: get_company_settings (per-tab values + writability + subscription), settings_field_dictionary (every field\'s rules and where it bites), update_company_settings (preview → confirm → same PUT as the page), get_settings_guide. The model never sees gateway secrets and cannot upload branding files.',
        ], 'action' => $actor->hasPermission(self::SETTINGS_VIEW) ? ['type' => 'navigate', 'key' => 'settings', 'label' => 'Settings'] : null], fn ($v) => $v !== null);
    }

    private static function fieldDictionary(): array
    {
        return [
            'company' => [
                'name' => ['label' => 'Company Name', 'type' => 'text', 'rules' => 'required, max 255', 'importance' => 'The display identity — sidebar, invoices, receipts, payslips, document title.'],
                'legal_name' => ['label' => 'Legal Name', 'type' => 'text', 'rules' => 'max 255', 'importance' => 'Registered legal entity name on formal documents.'],
                'description' => ['label' => 'Description', 'type' => 'textarea', 'rules' => 'max 2000', 'importance' => 'Internal profile summary on the Companies page.'],
                'email' => ['label' => 'Email', 'type' => 'email', 'rules' => 'valid email, max 255', 'importance' => 'Company contact on customer-facing documents.'],
                'phone' => ['label' => 'Phone', 'type' => 'text', 'rules' => 'max 50', 'importance' => 'Company contact on documents.'],
                'website' => ['label' => 'Website', 'type' => 'url', 'rules' => 'valid URL, max 255', 'importance' => 'Company profile link.'],
                'is_active' => ['label' => 'Active', 'type' => 'checkbox', 'rules' => 'superadmin only', 'importance' => 'Tenant suspension — off locks out EVERY user of this business. Never a preference.'],
                'address' => ['label' => 'Address', 'type' => 'textarea', 'rules' => 'max 500', 'importance' => 'Printed address block on invoices/receipts/reports.'],
                'city' => ['label' => 'City', 'type' => 'text', 'rules' => 'max 100', 'importance' => 'Address block.'],
                'state' => ['label' => 'State / Province', 'type' => 'text', 'rules' => 'max 100', 'importance' => 'Address block.'],
                'postal_code' => ['label' => 'Postal Code', 'type' => 'text', 'rules' => 'max 20', 'importance' => 'Address block.'],
                'country' => ['label' => 'Country', 'type' => 'text', 'rules' => 'max 100', 'importance' => 'Address block + tax jurisdiction context.'],
                'tax_number' => ['label' => 'Tax Number', 'type' => 'text', 'rules' => 'max 100', 'importance' => 'VAT/TIN printed on invoices and the tax report header — compliance identity.'],
                'registration_number' => ['label' => 'Registration Number', 'type' => 'text', 'rules' => 'max 100', 'importance' => 'Legal registration on formal documents.'],
                'default_currency_code' => ['label' => 'Default Currency', 'type' => 'picker', 'rules' => 'size 3, must exist in currencies AND be active (own current code grandfathered)', 'importance' => 'The company money code — all amounts display/record in it. Changing it does not revalue existing records; nothing converts. Set before first transaction.'],
                'timezone' => ['label' => 'Timezone', 'type' => 'grouped select', 'rules' => 'max 100', 'importance' => 'Company business timezone — drives "today" for sale backdating, batch-expiry day, attendance shifts, report and payroll boundaries.'],
                'date_format' => ['label' => 'Date Format', 'type' => 'select', 'rules' => 'max 50', 'importance' => 'PHP-style format (d/m/Y…) used for every displayed date.'],
                'currency_symbol_position' => ['label' => 'Currency Symbol Position', 'type' => 'select', 'rules' => 'before|after', 'default' => 'after', 'importance' => 'Where the currency CODE sits relative to amounts — the glyph symbol is never printed (ambiguous across currencies).'],
                'default_retail_profit_percent' => ['label' => 'Default Retail Profit %', 'type' => 'number', 'rules' => '0–100, 2dp', 'default' => 0, 'importance' => 'Prefill on new-product forms only — never reprices existing products.'],
                'default_wholesale_profit_percent' => ['label' => 'Default Wholesale Profit %', 'type' => 'number', 'rules' => '0–100, 2dp', 'default' => 0, 'importance' => 'Prefill on new-product forms only.'],
                'fiscal_year_start' => ['label' => 'Fiscal Year Start', 'type' => 'date', 'rules' => 'valid date', 'importance' => 'First day of the fiscal year — accounting/report year boundaries.'],
                'logo' => ['label' => 'Logo', 'type' => 'file', 'rules' => 'image ≤2MB', 'chat' => 'NOT writable via chat', 'importance' => 'Invoice PDFs, receipt (show_logo), and the browser favicon.'],
                'letterhead' => ['label' => 'Letterhead', 'type' => 'file', 'rules' => 'image ≤2MB', 'chat' => 'NOT writable via chat', 'importance' => 'Banner image atop invoice PDFs.'],
            ],
            'general' => [
                'default_pagination' => ['label' => 'Default Pagination', 'type' => 'number', 'rules' => '1–500', 'default' => 10, 'importance' => 'Rows per page in every shared data table.'],
                'pos_idle_lock_minutes' => ['label' => 'POS Auto-Lock', 'type' => 'number', 'rules' => '1–480', 'default' => 5, 'importance' => 'Idle minutes before the terminal locks and demands the cashier password — till security.'],
                'page_live_refresh_seconds' => ['label' => 'Page Live Refresh', 'type' => 'select', 'rules' => '0–3600 (UI offers 0/15/30/60/120/300/600)', 'default' => 0, 'importance' => 'Auto-reload interval for tables and dashboards; pauses while the tab is hidden.'],
                'default_currency_precision' => ['label' => 'Currency Decimal Precision', 'type' => 'number', 'rules' => '0–6', 'default' => 2, 'importance' => 'Decimals shown for every currency value, everywhere.'],
                'invoice_header_color' => ['label' => 'Invoice Header Colour', 'type' => 'color', 'rules' => '#RRGGBB', 'default' => '#2f93ee', 'importance' => 'Invoice-PDF table header row colour.'],
                'pos_max_discount_percent' => ['label' => 'Maximum Discount %', 'type' => 'number', 'rules' => '0–100, blank = no cap', 'importance' => 'Discount ceiling on sales/quotations/proformas — above it requires the sales.discount_override permission.'],
                'attendance_geofence_required' => ['label' => 'Require Geofenced Punches', 'type' => 'checkbox', 'rules' => 'boolean', 'importance' => 'On = web clock-ins outside configured attendance locations are REFUSED; off = recorded but flagged.'],
                'receipt_settings' => ['label' => 'Receipt Settings', 'type' => 'object', 'rules' => 'mode a4|thermal; paper_width 58|80; copies 1–3; show_* booleans; header_note ≤255; footer_text ≤500', 'importance' => 'The POS receipt contract — layout, content toggles and print behavior; synced into the offline POS snapshot.'],
            ],
            'gateways' => [
                'email_gateway_config.from_address' => ['label' => 'From Address', 'type' => 'email', 'rules' => 'valid email', 'importance' => 'Sender identity override for outgoing notification mail.'],
                'email_gateway_config.from_name' => ['label' => 'From Name', 'type' => 'text', 'rules' => 'max 255', 'importance' => 'Display name on outgoing mail.'],
                'email_gateway_config.reply_to' => ['label' => 'Reply-To', 'type' => 'email', 'rules' => 'valid email', 'importance' => 'Reply target for notification mail. SMTP transport itself is .env, not this form.'],
                'sms_gateway_config.endpoint' => ['label' => 'Endpoint URL', 'type' => 'url', 'rules' => 'valid URL, max 255', 'importance' => 'Generic HTTP SMS gateway — dispatcher POSTs {to, message} JSON here.'],
                'sms_gateway_config.api_key' => ['label' => 'API Key', 'type' => 'password', 'rules' => 'write-only, max 255', 'chat' => 'NEVER via chat — page only', 'importance' => 'Auth key sent to the gateway; never echoed back. Blank on save = keep stored value.'],
                'sms_gateway_config.sender_id' => ['label' => 'Sender ID', 'type' => 'text', 'rules' => 'max 50', 'importance' => 'Alphanumeric sender shown on handsets.'],
            ],
        ];
    }

    private function settingsRequest(string $method, string $uri, array $payload): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function callCompanyController(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Settings update failed.', 'data' => Arr::except($body, ['data'])];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
    }

    private static function settingsFingerprint($actor, array $payload, Company $company): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, $company->id, session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']), $fresh->permissionCodes(), $company->updated_at]));
    }

    private function settingsMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-settings-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'company_id' => $details['company_id'] ?? null, 'branch_id' => session('current_branch_id'), 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingSettingsConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-settings-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending) || (int) $pending['branch_id'] !== (int) session('current_branch_id')) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'company_id', 'confirm_token']);
    }
}
