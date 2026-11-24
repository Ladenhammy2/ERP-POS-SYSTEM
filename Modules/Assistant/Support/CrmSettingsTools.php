<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * CRM settings & portal tier — metadata picklists (sources, pipeline
 * stages, follow-up categories), company settings, and contact portal
 * logins. Every mutation previews first and lands only with a one-time
 * confirm_token; the real controllers keep unique-name rules, usage
 * guards, secret encryption and audit authoritative. Gateway credentials
 * stay page-side (write-mostly secrets); generated portal passwords are
 * relayed exactly once, never in previews. Output stays plain English.
 */
trait CrmSettingsTools
{
    private const CRM_SETTINGS_TOOLS = [
        'crm_settings' => [
            'description' => 'CRM → Settings: the company CRM configuration — default lead source and pipeline stage, auto-assign on/off and its mode (round robin / least loaded), contact retention days, and whether the email/SMS gateways are configured (secrets are never shown). Read-only; requires crm.settings.manage.',
            'parameters' => [],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_crm_settings',
        ],
        'create_crm_source' => [
            'description' => 'CRM → Settings: add a lead source (e.g. "Referral", "Walk-in"). Names must be unique in the company. Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'description' => ['type' => 'string', 'description' => 'What this source means'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_create_crm_source',
        ],
        'update_crm_source' => [
            'description' => 'CRM → Settings: rename a lead source or change its description. Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'source' => ['type' => 'string', 'required' => true, 'description' => 'Current source name'],
                'name' => ['type' => 'string', 'description' => 'New name'],
                'description' => ['type' => 'string'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_update_crm_source',
        ],
        'delete_crm_source' => [
            'description' => 'CRM → Settings: delete a lead source — only when no contact uses it (the page refuses otherwise; the preview says so upfront). Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'source' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_source',
        ],
        'create_crm_stage' => [
            'description' => 'CRM → Settings: add a pipeline stage (e.g. "Qualified", "Negotiation") with an optional display order and "make default". Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'order' => ['type' => 'integer', 'description' => 'Display order — defaults to the end'],
                'default' => ['type' => 'boolean', 'description' => 'Make it the default stage for new leads'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_create_crm_stage',
        ],
        'update_crm_stage' => [
            'description' => 'CRM → Settings: rename a pipeline stage, move its order or make/clear it the default. Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'stage' => ['type' => 'string', 'required' => true, 'description' => 'Current stage name'],
                'name' => ['type' => 'string'], 'order' => ['type' => 'integer'],
                'default' => ['type' => 'boolean'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_update_crm_stage',
        ],
        'delete_crm_stage' => [
            'description' => 'CRM → Settings: delete a pipeline stage — the default stage and stages in use by contacts refuse (the preview says so upfront). Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'stage' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_stage',
        ],
        'create_crm_category' => [
            'description' => 'CRM → Settings: add a follow-up category (e.g. "Phone Call", "Site Visit") with an optional hex color like #22AA55. Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'color' => ['type' => 'string', 'description' => 'Hex color like #22AA55'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_create_crm_category',
        ],
        'update_crm_category' => [
            'description' => 'CRM → Settings: rename a follow-up category or change its hex color. Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Current category name'],
                'name' => ['type' => 'string'], 'color' => ['type' => 'string'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_update_crm_category',
        ],
        'delete_crm_category' => [
            'description' => 'CRM → Settings: delete a follow-up category — categories used by follow-ups refuse (the preview says so upfront). Previews first (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_category',
        ],
        'update_crm_settings' => [
            'description' => 'CRM → Settings: change the company CRM configuration — default lead source, default pipeline stage, auto-assign on/off, assignment mode (round robin or least loaded), contact retention days (30+, or "never" to keep contacts forever). Email/SMS gateway credentials stay on the settings page. Previews the diff (confirm_token). Requires crm.settings.manage.',
            'parameters' => [
                'default source' => ['type' => 'string', 'description' => 'Source name new leads default to'],
                'default stage' => ['type' => 'string', 'description' => 'Stage new leads default to'],
                'auto assign' => ['type' => 'boolean', 'description' => 'Auto-assign new leads to team members'],
                'assignment mode' => ['type' => 'string', 'description' => 'round robin | least loaded'],
                'retention days' => ['type' => 'string', 'description' => 'Days before stale contacts anonymize (30+) or "never"'],
            ],
            'permission' => 'crm.settings.manage', 'module' => 'Crm', 'handler' => 't_update_crm_settings',
        ],
        'crm_contact_logins' => [
            'description' => 'CRM → Portal: the contact portal logins — username, contact, active/locked state and last sign-in. Passwords are never shown. Read-only; requires crm.portal.manage.',
            'parameters' => [],
            'permission' => 'crm.portal.manage', 'module' => 'Crm', 'handler' => 't_crm_contact_logins',
        ],
        'create_crm_contact_login' => [
            'description' => 'CRM → Portal: give a contact portal access — username, optional password (leave empty and a strong one is generated and shown ONCE in the answer — relay it verbatim and say so), active on/off. One login per contact. Previews first (confirm_token). Requires crm.portal.manage.',
            'parameters' => [
                'contact' => ['type' => 'string', 'required' => true, 'description' => 'Contact name, company or email'],
                'username' => ['type' => 'string', 'required' => true, 'description' => 'Portal username'],
                'password' => ['type' => 'string', 'description' => 'Optional — empty generates a strong one shown once'],
                'active' => ['type' => 'boolean', 'description' => 'Default on'],
            ],
            'permission' => 'crm.portal.manage', 'module' => 'Crm', 'handler' => 't_create_crm_contact_login',
        ],
        'update_crm_contact_login' => [
            'description' => 'CRM → Portal: change a portal login — rename the username, set a new password, "reset password" to generate a fresh strong one (shown ONCE), or activate/deactivate access. A password change kicks live sessions. Previews first (confirm_token). Requires crm.portal.manage.',
            'parameters' => [
                'login' => ['type' => 'string', 'required' => true, 'description' => 'Username or the contact name'],
                'username' => ['type' => 'string', 'description' => 'New username'],
                'password' => ['type' => 'string', 'description' => 'New password'],
                'reset password' => ['type' => 'boolean', 'description' => 'Generate a fresh strong password — shown once'],
                'active' => ['type' => 'boolean'],
            ],
            'permission' => 'crm.portal.manage', 'module' => 'Crm', 'handler' => 't_update_crm_contact_login',
        ],
        'delete_crm_contact_login' => [
            'description' => 'CRM → Portal: remove a contact\'s portal access — they can no longer sign in. Audited. Previews first (confirm_token). Requires crm.portal.manage.',
            'parameters' => [
                'login' => ['type' => 'string', 'required' => true, 'description' => 'Username or the contact name'],
            ],
            'permission' => 'crm.portal.manage', 'module' => 'Crm', 'handler' => 't_delete_crm_contact_login',
        ],
    ];

    // =====================================================================
    // Settings read + update
    // =====================================================================

    private function t_crm_settings(array $a, $user): array
    {
        $res = app(\Modules\Crm\Http\Controllers\SettingsController::class)->show();
        $d = $res->getData(true)['data'] ?? [];
        $mode = $d['assignment_mode'] ?? 'round_robin';
        $rows = [
            'default source' => \Modules\Crm\Models\CrmSource::find($d['default_lead_source_id'] ?? 0)?->name ?? 'none',
            'default stage' => \Modules\Crm\Models\CrmLifeStage::find($d['default_life_stage_id'] ?? 0)?->name ?? 'none',
            'auto-assign new leads' => ! empty($d['auto_assign_leads']) ? 'on' : 'off',
            'assignment mode' => $mode === 'least_loaded' ? 'least loaded' : 'round robin',
            'contact retention' => ! empty($d['contact_retention_days']) ? $d['contact_retention_days'] . ' days before anonymizing' : 'keep contacts forever',
            'email gateway' => ! empty($d['email_gateway_config']) ? 'configured — credentials never shown' : 'not configured',
            'sms gateway' => ! empty($d['sms_gateway_config']) ? 'configured — credentials never shown' : 'not configured',
        ];
        return ['summary' => 'CRM settings — ' . collect($rows)->map(fn ($v, $k) => "{$k}: {$v}")->implode('; ') . '.', 'data' => $rows];
    }

    private function t_update_crm_settings(array $a, $user): array
    {
        $params = [];
        $notes = [];

        $ref = trim((string) ($a['default source'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmSourceResolve($ref);
            if (is_array($id)) {
                return $id;
            }
            $params['default_lead_source_id'] = $id;
            $notes[] = "default source → {$ref}";
        }
        $ref = trim((string) ($a['default stage'] ?? ''));
        if ($ref !== '') {
            $id = $this->crmStageResolve($ref);
            if (is_array($id)) {
                return $id;
            }
            $params['default_life_stage_id'] = $id;
            $notes[] = "default stage → {$ref}";
        }
        if (array_key_exists('auto assign', $a) || array_key_exists('auto_assign', $a)) {
            $v = filter_var($a['auto assign'] ?? $a['auto_assign'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) ($a['auto assign'] ?? $a['auto_assign']);
            $params['auto_assign_leads'] = $v;
            $notes[] = 'auto-assign new leads → ' . ($v ? 'on' : 'off');
        }
        $mode = strtolower(trim((string) ($a['assignment mode'] ?? $a['assignment_mode'] ?? '')));
        if ($mode !== '') {
            $mode = str_replace(['-', ' '], '_', $mode);
            if (! in_array($mode, ['round_robin', 'least_loaded'], true)) {
                return ['summary' => "Unknown assignment mode '{$a['assignment mode']}' — use round robin or least loaded."];
            }
            $params['assignment_mode'] = $mode;
            $notes[] = 'assignment mode → ' . str_replace('_', ' ', $mode);
        }
        $ret = strtolower(trim((string) ($a['retention days'] ?? $a['retention'] ?? '')));
        if ($ret !== '') {
            if (in_array($ret, ['never', 'off', 'none', '0'], true)) {
                $params['contact_retention_days'] = null;
                $notes[] = 'retention → keep contacts forever';
            } elseif (ctype_digit($ret) && (int) $ret >= 30) {
                $params['contact_retention_days'] = (int) $ret;
                $notes[] = "retention → anonymize stale contacts after {$ret} days";
            } else {
                return ['summary' => "Retention must be 30 days or more, or 'never' — shorter windows would erase live records."];
            }
        }
        if ($params === []) {
            return ['summary' => 'Nothing to change — give me a default source, default stage, auto-assign, assignment mode or retention days.'];
        }
        $target = 'settings:' . md5(json_encode($params));

        if (! self::confirmTokenValid($a, 'update_crm_settings', $target, $user)) {
            return $this->crmPreview($user, 'update_crm_settings', $target,
                \Illuminate\Support\Arr::except($a, ['confirm_token']),
                fn () => 'About to update CRM settings: ' . implode('; ', $notes) . '.');
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\SettingsController::class)
            ->update(Request::create('/crm/api/settings', 'PUT', $params)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'CRM settings saved — ' . implode('; ', $notes) . '.'];
    }

    // =====================================================================
    // Metadata CRUD — sources, stages, categories
    // =====================================================================

    private function t_create_crm_source(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'The source needs a name.'];
        }
        $params = ['name' => $name];
        if (trim((string) ($a['description'] ?? '')) !== '') {
            $params['description'] = trim((string) $a['description']);
        }
        return $this->crmSimpleWrite($user, 'create_crm_source', 'src:' . md5(json_encode($params)),
            $a,
            "About to add lead source '{$name}'.",
            fn () => app(\Modules\Crm\Http\Controllers\SourceController::class)
                ->store(Request::create('/crm/api/sources', 'POST', $params)),
            "Added lead source '{$name}'.");
    }

    private function t_update_crm_source(array $a, $user): array
    {
        $source = $this->crmMetaResolve('source', trim((string) ($a['source'] ?? '')), \Modules\Crm\Models\CrmSource::class);
        if (is_array($source)) {
            return $source;
        }
        $params = ['name' => trim((string) ($a['name'] ?? '')) ?: $source->name]; // the page requires a name on update
        $params['description'] = array_key_exists('description', $a) ? trim((string) $a['description']) : $source->description;
        $target = "src:{$source->id}:" . md5(json_encode($params));
        return $this->crmSimpleWrite($user, 'update_crm_source', $target,
            $a,
            "About to update source '{$source->name}' — name → {$params['name']}.",
            fn () => app(\Modules\Crm\Http\Controllers\SourceController::class)
                ->update(Request::create("/crm/api/sources/{$source->id}", 'PUT', $params), $source->fresh()),
            "Updated source '{$params['name']}'.");
    }

    private function t_delete_crm_source(array $a, $user): array
    {
        $source = $this->crmMetaResolve('source', trim((string) ($a['source'] ?? '')), \Modules\Crm\Models\CrmSource::class);
        if (is_array($source)) {
            return $source;
        }
        if (($n = $source->contacts()->count()) > 0) {
            return ['summary' => "Source '{$source->name}' is used by {$n} contact(s) — the page refuses to delete it. Reassign them first."];
        }
        return $this->crmSimpleWrite($user, 'delete_crm_source', "del-src:{$source->id}",
            $a,
            "About to delete lead source '{$source->name}'.",
            fn () => app(\Modules\Crm\Http\Controllers\SourceController::class)->destroy($source->fresh()),
            "Deleted lead source '{$source->name}'.");
    }

    private function t_create_crm_stage(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'The stage needs a name.'];
        }
        $params = ['name' => $name];
        if (isset($a['order']) && $a['order'] !== '') {
            $params['display_order'] = (int) $a['order'];
        }
        if (! empty($a['default'])) {
            $params['is_default'] = true;
        }
        return $this->crmSimpleWrite($user, 'create_crm_stage', 'stg:' . md5(json_encode($params)),
            $a,
            "About to add pipeline stage '{$name}'"
                . (! empty($params['is_default']) ? ' as the default for new leads' : '')
                . (isset($params['display_order']) ? " at position {$params['display_order']}" : '') . '.',
            fn () => app(\Modules\Crm\Http\Controllers\LifeStageController::class)
                ->store(Request::create('/crm/api/life-stages', 'POST', $params)),
            "Added pipeline stage '{$name}'.");
    }

    private function t_update_crm_stage(array $a, $user): array
    {
        $stage = $this->crmMetaResolve('stage', trim((string) ($a['stage'] ?? '')), \Modules\Crm\Models\CrmLifeStage::class);
        if (is_array($stage)) {
            return $stage;
        }
        $params = [];
        $notes = [];
        if (trim((string) ($a['name'] ?? '')) !== '') {
            $params['name'] = trim((string) $a['name']);
            $notes[] = "name → {$params['name']}";
        }
        if (isset($a['order']) && $a['order'] !== '') {
            $params['display_order'] = (int) $a['order'];
            $notes[] = "order → {$params['display_order']}";
        }
        if (array_key_exists('default', $a)) {
            $params['is_default'] = filter_var($a['default'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $a['default'];
            $notes[] = $params['is_default'] ? 'made the default stage' : 'no longer the default';
        }
        if ($params === []) {
            return ['summary' => 'Nothing to change — give me a name, order or default.'];
        }
        $target = "stg:{$stage->id}:" . md5(json_encode($params));
        return $this->crmSimpleWrite($user, 'update_crm_stage', $target,
            $a,
            "About to update stage '{$stage->name}': " . implode('; ', $notes) . '.',
            fn () => app(\Modules\Crm\Http\Controllers\LifeStageController::class)
                ->update(Request::create("/crm/api/life-stages/{$stage->id}", 'PUT', $params), $stage->fresh()),
            "Updated stage '{$stage->name}'.");
    }

    private function t_delete_crm_stage(array $a, $user): array
    {
        $stage = $this->crmMetaResolve('stage', trim((string) ($a['stage'] ?? '')), \Modules\Crm\Models\CrmLifeStage::class);
        if (is_array($stage)) {
            return $stage;
        }
        if ($stage->is_default) {
            return ['summary' => "Stage '{$stage->name}' is the default — make another stage the default first."];
        }
        if (($n = $stage->contacts()->count()) > 0) {
            return ['summary' => "Stage '{$stage->name}' holds {$n} contact(s) — move them to another stage first."];
        }
        return $this->crmSimpleWrite($user, 'delete_crm_stage', "del-stg:{$stage->id}",
            $a,
            "About to delete pipeline stage '{$stage->name}'.",
            fn () => app(\Modules\Crm\Http\Controllers\LifeStageController::class)->destroy($stage->fresh()),
            "Deleted pipeline stage '{$stage->name}'.");
    }

    private function t_create_crm_category(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'The category needs a name.'];
        }
        $params = ['name' => $name];
        $color = trim((string) ($a['color'] ?? ''));
        if ($color !== '') {
            if (! preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                return ['summary' => "Color '{$color}' is not a hex color — use a value like #22AA55."];
            }
            $params['color_code'] = $color;
        }
        return $this->crmSimpleWrite($user, 'create_crm_category', 'cat:' . md5(json_encode($params)),
            $a,
            "About to add follow-up category '{$name}'" . ($color ? " ({$color})" : '') . '.',
            fn () => app(\Modules\Crm\Http\Controllers\FollowupCategoryController::class)
                ->store(Request::create('/crm/api/followup-categories', 'POST', $params)),
            "Added follow-up category '{$name}'.");
    }

    private function t_update_crm_category(array $a, $user): array
    {
        $cat = $this->crmMetaResolve('category', trim((string) ($a['category'] ?? '')), \Modules\Crm\Models\CrmFollowupCategory::class);
        if (is_array($cat)) {
            return $cat;
        }
        $params = [];
        $notes = [];
        if (trim((string) ($a['name'] ?? '')) !== '') {
            $params['name'] = trim((string) $a['name']);
            $notes[] = "name → {$params['name']}";
        }
        $color = trim((string) ($a['color'] ?? ''));
        if ($color !== '') {
            if (! preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                return ['summary' => "Color '{$color}' is not a hex color — use a value like #22AA55."];
            }
            $params['color_code'] = $color;
            $notes[] = "color → {$color}";
        }
        if ($params === []) {
            return ['summary' => 'Nothing to change — give me a name or color.'];
        }
        $target = "cat:{$cat->id}:" . md5(json_encode($params));
        return $this->crmSimpleWrite($user, 'update_crm_category', $target,
            $a,
            "About to update category '{$cat->name}': " . implode('; ', $notes) . '.',
            fn () => app(\Modules\Crm\Http\Controllers\FollowupCategoryController::class)
                ->update(Request::create("/crm/api/followup-categories/{$cat->id}", 'PUT', $params), $cat->fresh()),
            "Updated category '{$cat->name}'.");
    }

    private function t_delete_crm_category(array $a, $user): array
    {
        $cat = $this->crmMetaResolve('category', trim((string) ($a['category'] ?? '')), \Modules\Crm\Models\CrmFollowupCategory::class);
        if (is_array($cat)) {
            return $cat;
        }
        if (($n = $cat->followups()->count()) > 0) {
            return ['summary' => "Category '{$cat->name}' is used by {$n} follow-up(s) — recategorize them first."];
        }
        return $this->crmSimpleWrite($user, 'delete_crm_category', "del-cat:{$cat->id}",
            $a,
            "About to delete follow-up category '{$cat->name}'.",
            fn () => app(\Modules\Crm\Http\Controllers\FollowupCategoryController::class)->destroy($cat->fresh()),
            "Deleted follow-up category '{$cat->name}'.");
    }

    // =====================================================================
    // Portal logins
    // =====================================================================

    private function t_crm_contact_logins(array $a, $user): array
    {
        $res = app(\Modules\Crm\Http\Controllers\ContactLoginController::class)->index();
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($l) => [
            'username' => $l['username'] ?? '—',
            'contact' => $this->crmContactName($l['contact'] ?? []),
            'state' => ! empty($l['locked_until']) && strtotime((string) $l['locked_until']) > time()
                ? 'locked until ' . substr((string) $l['locked_until'], 0, 16)
                : (! empty($l['is_active']) ? 'active' : 'disabled'),
            'last sign-in' => ! empty($l['last_login_at']) ? substr((string) $l['last_login_at'], 0, 16) : 'never',
        ])->values()->all();

        return [
            'summary' => $rows ? count($rows) . ' portal login(s): ' . collect($rows)->map(fn ($r) => "{$r['username']} ({$r['contact']}, {$r['state']})")->implode('; ') . '. Passwords are never shown.' : 'No portal logins yet.',
            'data' => $rows,
        ];
    }

    private function t_create_crm_contact_login(array $a, $user): array
    {
        $contact = $this->crmContactResolve(trim((string) ($a['contact'] ?? '')));
        if (is_array($contact)) {
            return $contact;
        }
        if (\Modules\Crm\Models\CrmContactLogin::where('contact_id', $contact->id)->exists()) {
            $existing = \Modules\Crm\Models\CrmContactLogin::where('contact_id', $contact->id)->value('username');
            return ['summary' => "{$this->crmContactName($contact->toArray())} already has a portal login ('{$existing}') — update it instead."];
        }
        $username = trim((string) ($a['username'] ?? ''));
        if ($username === '') {
            return ['summary' => 'The login needs a username.'];
        }
        $params = ['contact_id' => $contact->id, 'username' => $username];
        $given = trim((string) ($a['password'] ?? ''));
        if ($given !== '') {
            $params['password'] = $given;
        }
        if (array_key_exists('active', $a)) {
            $params['is_active'] = filter_var($a['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $a['active'];
        }
        $generates = $given === '';
        $target = "login:{$contact->id}:" . md5($username . ':' . ($given !== ''));

        if (! self::confirmTokenValid($a, 'create_crm_contact_login', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $display = $replay;
            if ($given !== '') {
                $display['password'] = '••• (as provided)';
            }
            return $this->crmPreview($user, 'create_crm_contact_login', $target, $replay,
                fn () => "About to create portal login '{$username}' for {$this->crmContactName($contact->toArray())}"
                    . ($generates ? ' — a strong password will be generated and shown exactly once in the answer' : '')
                    . (($params['is_active'] ?? true) ? '' : ' (disabled)'),
                $display);
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactLoginController::class)
            ->store(Request::create('/crm/api/contact-logins', 'POST', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $gen = $body['generated_password'] ?? null;
        return [
            'summary' => "Portal login '{$username}' created for " . $this->crmContactName($body['data']['contact'] ?? [])
                . ($gen ? " — generated password: {$gen} — SHOWN ONLY THIS ONCE, save it now." : '.'),
            'data' => [
                'username' => $username,
                'contact' => $this->crmContactName($body['data']['contact'] ?? []),
                'state' => ! empty($body['data']['is_active'] ?? true) ? 'active' : 'disabled',
                'generated password' => $gen ?? 'as provided',
            ],
        ];
    }

    private function t_update_crm_contact_login(array $a, $user): array
    {
        $login = $this->crmLoginResolve(trim((string) ($a['login'] ?? '')));
        if (is_array($login)) {
            return $login;
        }
        $params = [];
        $notes = [];
        if (trim((string) ($a['username'] ?? '')) !== '') {
            $params['username'] = trim((string) $a['username']);
            $notes[] = "username → {$params['username']}";
        }
        $given = trim((string) ($a['password'] ?? ''));
        if (! empty($a['reset password'])) {
            $params['generate_password'] = true;
            $notes[] = 'a fresh strong password is generated and shown once — live sessions are kicked';
        } elseif ($given !== '') {
            $params['password'] = $given;
            $notes[] = 'new password set — live sessions are kicked';
        }
        if (array_key_exists('active', $a)) {
            $params['is_active'] = filter_var($a['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $a['active'];
            $notes[] = $params['is_active'] ? 'access enabled' : 'access disabled';
        }
        if ($params === []) {
            return ['summary' => 'Nothing to change — give me a username, password, "reset password" or active.'];
        }
        $target = "login-upd:{$login->id}:" . md5(json_encode(\Illuminate\Support\Arr::except($params, ['password'])));

        if (! self::confirmTokenValid($a, 'update_crm_contact_login', $target, $user)) {
            $replay = \Illuminate\Support\Arr::except($a, ['confirm_token']);
            $display = $replay;
            if ($given !== '') {
                $display['password'] = '••• (as provided)';
            }
            return $this->crmPreview($user, 'update_crm_contact_login', $target, $replay,
                fn () => "About to update portal login '{$login->username}': " . implode('; ', $notes) . '.',
                $display);
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Crm\Http\Controllers\ContactLoginController::class)
            ->update(Request::create("/crm/api/contact-logins/{$login->id}", 'PUT', $params), $login->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $gen = $body['generated_password'] ?? null;
        $uname = $body['data']['username'] ?? $login->username;
        return [
            'summary' => "Portal login '{$uname}' updated"
                . ($gen ? " — generated password: {$gen} — SHOWN ONLY THIS ONCE, save it now." : '.'),
            'data' => ['username' => $uname, 'generated password' => $gen ?? 'unchanged'],
        ];
    }

    private function t_delete_crm_contact_login(array $a, $user): array
    {
        $login = $this->crmLoginResolve(trim((string) ($a['login'] ?? '')));
        if (is_array($login)) {
            return $login;
        }
        return $this->crmSimpleWrite($user, 'delete_crm_contact_login', "del-login:{$login->id}",
            $a,
            "About to remove portal access for '{$login->username}' — the contact can no longer sign in.",
            fn () => app(\Modules\Crm\Http\Controllers\ContactLoginController::class)->destroy($login->fresh()),
            "Portal login '{$login->username}' removed.");
    }

    // =====================================================================
    // Shared helpers
    // =====================================================================

    /**
     * The shared preview→confirm→controller shape for simple writes:
     * mint a token on miss, run the controller on hit, translate the
     * response to the given English summary. `$a` is the raw incoming
     * args (carries confirm_token on resubmit).
     */
    private function crmSimpleWrite($user, string $tool, string $target, array $a, string $describe, callable $run, string $done): array
    {
        if (! self::confirmTokenValid($a, $tool, $target, $user)) {
            return $this->crmPreview($user, $tool, $target, \Illuminate\Support\Arr::except($a, ['confirm_token']), fn () => $describe);
        }
        $res = $this->callSalesEndpoint($run);
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => $done];
    }

    /** Resolve a metadata row by name — source/stage/category. */
    private function crmMetaResolve(string $label, string $ref, string $model): object|array
    {
        if ($ref === '') {
            return ['summary' => "Which {$label}? Give me its name."];
        }
        $exact = $model::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $found = $model::where('name', 'like', "%{$ref}%")->orderBy('id')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No {$label} matching '{$ref}' — crm_metadata lists them."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several {$label}s match '{$ref}': " . $found->pluck('name')->implode(', ') . ' — which one?'],
        };
    }

    /** Resolve a portal login by username or contact name — same visibility tier as the page. */
    private function crmLoginResolve(string $ref): \Modules\Crm\Models\CrmContactLogin|array
    {
        if ($ref === '') {
            return ['summary' => 'Which login? Give me the username or the contact name.'];
        }
        $user = \Illuminate\Support\Facades\Auth::user();
        $words = preg_split('/\s+/', $ref) ?: [$ref];
        $found = \Modules\Crm\Models\CrmContactLogin::query()
            // tenancy + the assigned-only tier first — a username match can
            // never resolve another company's or invisible contact's login.
            ->whereHas('contact', function ($q) use ($user) {
                $q->where('company_id', (int) session('current_company_id'));
                if (! $user?->hasPermission('crm.view_all')) {
                    $q->where(fn ($w) => $w->where('assigned_to', $user?->id ?? 0)->orWhere('created_by', $user?->id ?? 0));
                }
            })
            ->where(function ($q) use ($ref, $words) {
                $q->where('username', 'like', "%{$ref}%")
                    ->orWhereHas('contact', function ($c) use ($words) {
                        // every word must hit a name field — "Amina Yusuf"
                        // matches first+last without needing a concat.
                        foreach ($words as $word) {
                            $c->where(fn ($w) => $w
                                ->where('first_name', 'like', "%{$word}%")->orWhere('last_name', 'like', "%{$word}%")
                                ->orWhere('company_name', 'like', "%{$word}%")->orWhere('email', 'like', "%{$word}%"));
                        }
                    });
            })
            ->orderBy('id')->limit(8)->get();
        return match (true) {
            $found->isEmpty() => ['summary' => "No portal login matching '{$ref}' — crm_contact_logins lists them."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several logins match '{$ref}': " . $found->pluck('username')->implode(', ') . ' — which one?'],
        };
    }
}
