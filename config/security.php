<?php

return [
    /*
    | Cumulative account lockout (U8): after this many failed password
    | attempts the account locks for lockout_minutes. Complements the
    | per-minute throttles which alone still allow ~7k tries/day.
    */
    'lockout_threshold' => (int) env('LOGIN_LOCKOUT_THRESHOLD', 20),
    'lockout_minutes' => (int) env('LOGIN_LOCKOUT_MINUTES', 30),

    /*
    | Content-Security-Policy (SecurityHeaders middleware). Ships
    | Report-Only by default so violations surface in the browser console
    | and at POST api/csp-report without breaking anything; flip
    | CSP_ENFORCE=true to enforce once the report stream is clean.
    */
    'csp_enforce' => (bool) env('CSP_ENFORCE', false),

    /*
    | F6 — codes that a {ns}.manage grant must NEVER imply. These are
    | dangerous enough to demand an explicit role grant: grant-hijacking
    | primitives (permissions.*), irreversible finance actions
    | (credit_override, edit_completed, backdate), data exfiltration
    | (exports, backup download), and audited-reveal credentials.
    | isAdmin() still bypasses — this only shrinks .manage expansion.
    */
    'exact_match_permissions' => [
        'permissions.assign',
        'permissions.manage',
        'permissions.list',
        'users.delete',
        'sales.edit_completed',
        'sales.cash_without_register',
        'sales.tax_override',
        'sales.price_override',
        'sales.discount_override',
        'sales.backdate',
        'expense.backdate',
        'expense.pay',
        'delivery.cancel',
        'backup.download',
        'backup.manage',
        'notifications.override',
        'crm.export',
        'crm.portal.manage',
        'crm.contacts.delete',
        'repair.reveal_credentials',
        'repair.refund_deposits',
        'repair.void_invoices',
        'repair.release_unpaid',
        'journals.approve',
        'journals.void',
        'accounting.mappings',
        'accounting.manage',
        'recycle_bin.restore',
        'recycle_bin.delete',
        'export.view',
    ],

    /*
    | F18 — platform-reserved permissions. These codes are NEVER granted to
    | a non-superadmin: the isAdmin() bypass skips them and role-held grants
    | are filtered out of permissionCodes(), so a tenant admin cannot mint
    | them via permissions.assign either. 'ns.*' entries cover the whole
    | namespace; bare entries are exact codes.
    |
    | `permissions.assign` deliberately stays tenant-usable (tenant admins
    | configure their own roles) — assign() refuses platform codes on the
    | grant side instead. `permissions.list` stays for the same reason —
    | the assign UI needs the catalog — but index() hides reserved codes.
    */
    'platform_permissions' => [
        'backup.*',           // backup/restore is platform infrastructure
        'companies.create',   // tenant provisioning
        'companies.delete',
        'permissions.manage', // permission-definition CRUD (assign stays)
        'currencies.manage',  // global catalog — tenant writes hit every tenant's pickers/defaults
    ],
];
