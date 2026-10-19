# CRM — Settings & Metadata

Module configuration: pipeline defaults, auto-assign, delivery gateways
(encrypted), PII retention, and the three metadata lists — sources, life
stages, follow-up categories. `CRM → Settings`
(`CrmSettingsPage.jsx`, `SettingsController`, `SourceController`,
`LifeStageController`, `FollowupCategoryController`).

All settings endpoints gate on **`crm.settings.manage`** (list reads are
`crm.view` so pickers work for every CRM user).

## Table — `crm_settings` (one row per company)

| Field | Purpose |
|-------|---------|
| `default_lead_source_id` | Pre-selected source on new contacts |
| `default_life_stage_id` | Stage new contacts land in (`is_default` flag on stages too) |
| `auto_assign_leads` | Run `AutoAssignService` on contact create |
| `assignment_mode` | `round_robin` or `least_loaded` |
| `contact_retention_days` | PII retention window — `null` = never anonymize; **floor 30 days** (max 36500) so the eraser can't be pointed at live records |
| `email_gateway_config` | JSON — `from_address`/`from_name` + optional generic-HTTP fallback `url`/`endpoint`/`headers`/`extra_params` |
| `sms_gateway_config` | JSON — generic HTTP SMS gateway (`url`/`endpoint`, `headers`, `extra_params`, credentials) |

`CrmSetting::forCompany` first-or-creates the row — there's always exactly
one per company.

## `GET / PUT crm/api/settings`

### Read (`show`) — secrets never leave

Response strips `password`, `api_key`, `api_secret`, `token` outright and
blanks any `headers`/`extra_params` entry whose *name* matches
`/auth|key|secret|token|passw|credential/i` — the UI gets shape + public
fields, never a credential.

### Write (`update`) — three layers of hardening

1. **Validation:** tenant-scoped `exists` on the default ids,
   `assignment_mode` ∈ `round_robin|least_loaded`, `contact_retention_days`
   `min:30`, gateway `url`/`endpoint` through `gatewayUrlRules`.
2. **SSRF guard** (`gatewayUrlProblem`) — every campaign send POSTs contact
   phone numbers to this URL, so it's a request destination: http(s) only;
   cloud-metadata IPs `169.254.169.254`, `169.254.170.2`, `100.100.2.136`
   refused outright; DNS-resolved public IPs require **https**;
   private/LAN hosts may use http (on-prem SMS appliances); unresolvable
   names pass (LAN-only hostnames).
3. **Secrets encrypted at rest** — `password`/`api_key`/`api_secret`/`token`
   and credential-named `headers`/`extra_params` values are
   `Crypt::encryptString`'d before save. Blank/absent secret = **keep the
   stored value** (the UI never round-trips the real secret); the
   `isEncrypted` probe prevents double-encryption. A DB backup alone
   yields no usable credentials.
4. **Audited with redaction** — `settings_updated` `AuditLog` inside the
   update transaction, `old_values`/`new_values` with every secret
   replaced by `[secret]` — the audit proves a change without storing the
   credential.
5. `validated()` child-key merge — explicit merge keeps sibling keys
   (`headers`, `extra_params`) that Laravel's `validated()` would drop.

### Auto-assign (`AutoAssignService`)

When `auto_assign_leads` is on, `ContactController::store` resolves the
assignee:

- `round_robin` — cycles through eligible staff.
- `least_loaded` — fewest open assigned contacts.
- Eligible = active company/branch members holding `crm.leads.manage` or
  `crm.manage` (admins qualify).

## Metadata lists

Shared CRUD shape (`index` on `crm.view`; writes on
`crm.settings.manage`), per-company `unique` names, delete guarded by
in-use references, all mutations + audit inside one transaction:

| List | Table | Fields | Delete guard | Seeded defaults |
|------|-------|--------|--------------|-----------------|
| **Sources** | `crm_sources` | `name` (tenant-unique), `description` | `contacts()->exists()` → refuse | Referral, Google Ads, Facebook, Tradeshow, Website, Walk-in, Other |
| **Life stages** | `crm_life_stages` | `name` (tenant-unique), `display_order`, `is_default` | `contacts()->exists()` → refuse | New (default), Qualified, Proposal Sent, Negotiation, Won, Lost |
| **Follow-up categories** | `crm_followup_categories` | `name` (tenant-unique), `color_code` | `followups()->exists()` → refuse | Phone Call `#0ea5e9`, Meeting `#8b5cf6`, Email `#f59e0b`, Demo `#10b981` |

`is_default` on a stage marks the pipeline entry point (new contacts).
`color_code` paints the category dot in the follow-ups table.

## UI (`CrmSettingsPage.jsx`)

Five sub-tabs: **General** (defaults + auto-assign + retention days) ·
**Lead Sources** · **Life Stages** · **Follow-up Categories** ·
**Gateways** (email/SMS config — secret fields are write-mostly: blank =
keep). Each metadata tab is a `DataTable` + shared item form (name /
description / display_order / is_default / color_code).

## Retention

`contact_retention_days` feeds the nightly `crm:anonymize-contacts`
command — full mechanics in
[security-and-retention.md](security-and-retention.md).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C8 | info | `crm.settings.manage` is a broad code — it covers settings, gateways (secrets-adjacent) AND the three metadata lists. There's no narrower `crm.metadata.manage` for teams that want source/stage editors without gateway access. Deliberate consolidation; the gateway tab at least never echoes secrets back. |

## Source map

- `Modules/Crm/Http/Controllers/SettingsController.php`,
  `SourceController.php`, `LifeStageController.php`,
  `FollowupCategoryController.php`
- `Modules/Crm/Models/CrmSetting.php`, `CrmSource.php`, `CrmLifeStage.php`,
  `CrmFollowupCategory.php`
- `Modules/Crm/Services/AutoAssignService.php`
- `Modules/Crm/Resources/assets/js/pages/CrmSettingsPage.jsx`
- Migrations: `..._create_crm_settings_table` +
  `..._create_crm_{sources,life_stages,followup_categories}_table`
