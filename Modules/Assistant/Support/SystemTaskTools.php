<?php

namespace Modules\Assistant\Support;

use App\Support\Modules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Modules\Accounting\Services\LedgerService;

/**
 * System maintenance & repair tools — the assistant can DIAGNOSE and FIX
 * the same classes of problem an admin would repair from the console:
 *
 *   accounting_health            — read-only integrity scan (drifted balances,
 *                                  unposted records, suspense postings, posting
 *                                  failures) — the same report the Integrity
 *                                  page shows.
 *   repair_accounting_balances   — the `accounting:verify --fix` flow:
 *                                  previews every drifted account, confirms,
 *                                  then rewrites acc_accounts.current_balance
 *                                  to the journal-line truth (each correction
 *                                  is audit-logged by the command).
 *   repost_unposted_journal      — the Integrity page's Repost button: re-runs
 *                                  the posting for one flagged record.
 *   system_tasks / run_system_task — run the SAFE, whitelisted artisan jobs:
 *                                  the scheduled cron entries (attendance
 *                                  recalc, document sweep, reminders, queue
 *                                  drain, schedule:run) plus repair/maintenance
 *                                  commands (backfill, orphan-void, loyalty
 *                                  expiry/tiers, leave/advance backfills, WAC
 *                                  recalc, backup). Never arbitrary commands.
 *
 * Every mutating run previews first with a one-time confirm_token.
 */
trait SystemTaskTools
{
    /**
     * The whitelist — only these artisan commands are runnable through the
     * assistant. Each entry: label, command, what it fixes, when it normally
     * runs, its permission gate, optional module gate, accepted params, and
     * the safe default arguments (applied even when the model omits them).
     */
    private const SYSTEM_TASKS = [
        'accounting.void-orphans' => [
            'label' => 'Void orphan journals',
            'command' => 'accounting:repair',
            'about' => 'Voids posted journals whose source record was deleted — the mirror-reversal audit trail survives — and lists orphan reversal journals. Fixes "a journal exists for a document that no longer exists".',
            'schedule' => 'manual repair — run when the integrity check flags orphans',
            'permission' => 'accounting.manage',
            'module' => 'Accounting',
            'params' => 'dry_run (bool, optional — list orphans without voiding)',
        ],
        'accounting.backfill' => [
            'label' => 'Backfill missing journals',
            'command' => 'accounting:backfill',
            'about' => 'Re-posts accounting journals for operational records that have none (sales, payments, returns, GRNs, purchases, expenses, adjustments, payroll). Fixes "documents exist but the ledger missed them" — e.g. after a posting outage or data import.',
            'schedule' => 'manual repair — run when the integrity check lists unposted records',
            'permission' => 'accounting.manage',
            'module' => 'Accounting',
            'params' => 'dry_run (bool), date_from (Y-m-d), date_to (Y-m-d)',
        ],
        'attendance.recalculate' => [
            'label' => 'Recalculate attendance',
            'command' => 'attendance:recalculate',
            'about' => 'Recomputes attendance summaries (worked hours, late/early flags, statuses) for recent days. Fixes wrong timesheet figures after punch corrections or shift changes.',
            'schedule' => 'daily at 01:00',
            'permission' => 'attendance.manage',
            'params' => 'days (int, default 1) OR date (Y-m-d, single day)',
        ],
        'documents.sweep' => [
            'label' => 'Sweep employee documents',
            'command' => 'documents:sweep',
            'about' => 'Runs the daily document sweep — processes expiry transitions and cleanup on employee documents.',
            'schedule' => 'daily at 02:00',
            'permission' => 'document.manage',
        ],
        'weekly-plans.remind' => [
            'label' => 'Send weekly-plan reminders',
            'command' => 'weekly-plans:remind',
            'about' => 'Sends due weekly-plan reminder notifications now instead of waiting for the 07:30 schedule.',
            'schedule' => 'daily at 07:30',
            'permission' => 'companies.edit',
        ],
        'meetings.remind' => [
            'label' => 'Send meeting reminders',
            'command' => 'meetings:send-reminders',
            'about' => 'Dispatches due meeting reminder notifications now instead of waiting for the 5-minute schedule.',
            'schedule' => 'every 5 minutes',
            'permission' => 'companies.edit',
        ],
        'activities.remind' => [
            'label' => 'Send activity reminders',
            'command' => 'activities:send-reminders',
            'about' => 'Dispatches due activity/task reminder notifications now instead of waiting for the 5-minute schedule.',
            'schedule' => 'every 5 minutes',
            'permission' => 'companies.edit',
        ],
        'queue.drain' => [
            'label' => 'Drain the job queue',
            'command' => 'queue:work',
            'about' => 'Processes every queued job (emails, attendance calcs, notifications) until the queue is empty — always with --stop-when-empty so it returns. Fixes "queued notifications/emails aren\'t arriving" when the scheduler isn\'t running.',
            'schedule' => 'every minute (via the scheduler)',
            'permission' => 'companies.edit',
        ],
        'schedule.run' => [
            'label' => 'Run the scheduler now',
            'command' => 'schedule:run',
            'about' => 'Runs whatever scheduled cron jobs are due right now — reminders, sweeps, recalcs, queue drain, CRM jobs — exactly as the OS-level cron would. Use when scheduled jobs appear to have stopped or were missed.',
            'schedule' => 'the meta-cron — fires every due job',
            'permission' => 'companies.edit',
        ],
        'loyalty.expire-points' => [
            'label' => 'Expire loyalty points',
            'command' => 'loyalty:expire-points',
            'about' => 'Expires loyalty points past their expires_at — posts EXPIRE ledger rows and recomputes balances/tiers. Run when a customer\'s balance still shows points that should have lapsed.',
            'schedule' => 'periodic maintenance',
            'permission' => 'loyalty.manage',
            'module' => 'LoyaltyPromotions',
        ],
        'loyalty.recalc-tiers' => [
            'label' => 'Recalculate loyalty tiers',
            'command' => 'loyalty:recalc-tiers',
            'about' => 'Re-evaluates every loyalty account\'s tier against lifetime spend. Fixes customers stuck on the wrong tier after threshold changes or manual adjustments.',
            'schedule' => 'periodic maintenance',
            'permission' => 'loyalty.manage',
            'module' => 'LoyaltyPromotions',
        ],
        'leave.backfill' => [
            'label' => 'Backfill leave balances',
            'command' => 'leave:backfill',
            'about' => 'Regenerates leave balance allocations for a year. Fixes missing/incorrect balances after leave-type or policy changes.',
            'schedule' => 'manual maintenance',
            'permission' => 'leave.manage',
            'params' => 'year (int, optional — defaults to the current year)',
        ],
        'advance-salary.backfill' => [
            'label' => 'Backfill advance-salary deductions',
            'command' => 'advance-salary:backfill',
            'about' => 'Recomputes advance-salary recovery deductions on payslips. Fixes payslips missing their advance deduction lines.',
            'schedule' => 'manual maintenance',
            'permission' => 'payroll_period.manage',
        ],
        'wac.recalculate' => [
            'label' => 'Recalculate weighted-average cost',
            'command' => 'wac:recalculate',
            'about' => 'Recomputes product weighted-average costs from batch history. Fixes wrong cost prices after stock corrections, transfers or adjustments — one product or the whole catalogue.',
            'schedule' => 'manual maintenance',
            'permission' => 'companies.edit',
            'params' => 'product (string, optional — SKU or product id; omit for ALL products)',
        ],
        'backup.run' => [
            'label' => 'Run a backup now',
            'command' => 'backup:run',
            'about' => 'Creates a full database+files backup immediately instead of waiting for the backup schedule. May take a while on a large database.',
            'schedule' => 'manual / configured backup schedule',
            'permission' => 'backup.manage',
            'module' => 'Backup',
        ],
        'repair.anonymize-jobs' => [
            'label' => 'Anonymize closed repair jobs',
            'command' => 'repair:anonymize-jobs',
            'about' => 'IRREVERSIBLE: strips serial/IMEI numbers and device passcodes from repair jobs closed longer than the retention period set in repair settings — the hash stays so flag and duplicate checks keep working. The jobs, invoices, parts, deposits and audit rows are untouched. Fixes "old job sheets still hold customer device data".',
            'schedule' => 'manual maintenance — the retention window is configured per company',
            'permission' => 'repair.manage',
            'module' => 'Repair',
        ],
        'crm.dispatch-campaigns' => [
            'label' => 'Dispatch CRM campaign messages',
            'command' => 'crm:dispatch-campaigns',
            'about' => 'Sends the queued CRM campaign emails/texts sitting in the send queue — the batch the 5-minute cron would run, run now. REAL messages go out to the opted-in recipients already queued by scheduled/processing campaigns.',
            'schedule' => 'every 5 minutes',
            'permission' => 'crm.campaigns.manage',
            'module' => 'Crm',
        ],
        'crm.anonymize-contacts' => [
            'label' => 'Anonymize stale CRM contacts',
            'command' => 'crm:anonymize-contacts',
            'about' => 'Strips personal details from inactive contacts past the company retention window (privacy/GDPR) — IRREVERSIBLE, only a dedup fingerprint survives. Fixes "retention is configured but old contacts still carry personal data". Scoped to THIS company.',
            'schedule' => 'daily',
            'permission' => 'crm.settings.manage',
            'module' => 'Crm',
        ],
        'crm.overdue-followups' => [
            'label' => 'Generate overdue follow-ups',
            'command' => 'crm:generate-overdue-followups',
            'about' => 'Marks elapsed scheduled follow-ups overdue and creates invoice-chasing follow-ups for unpaid sales past their due date. Fixes "the dashboard shows no overdue calls though due dates passed". Scoped to THIS company.',
            'schedule' => 'daily',
            'permission' => 'crm.followups.manage',
            'module' => 'Crm',
        ],
        'system-monitor.collect' => [
            'label' => 'Run the monitor collection sweep',
            'command' => 'system-monitor:collect',
            'about' => 'Runs the every-minute monitor pass now — samples server metrics (load, memory, disk, queue, response time), evaluates every alert rule, sweeps recent failed sign-ins into automatic blocks and prunes stale metrics/presence. Fixes "monitor graphs or alerts look stale — the collector did not run". Box-wide by design: it covers every company, not just yours.',
            'schedule' => 'every minute',
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
        ],
        'notifications.low-stock' => [
            'label' => 'Send low-stock alerts now',
            'command' => 'notifications:low-stock',
            'about' => 'Runs the hourly low-stock pass now — for every company whose low-stock template is enabled and whose schedule says due, it gathers low-stock products and alerts that company\'s internal recipients. Fixes "low-stock alerts did not go out". Box-wide by design.',
            'schedule' => 'hourly',
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
        ],
        'notifications.expiry-alerts' => [
            'label' => 'Send batch-expiry alerts now',
            'command' => 'notifications:expiry-alerts',
            'about' => 'Runs the hourly batch-expiry pass now — for every company whose expiry template is enabled and whose schedule says due, it alerts that company\'s internal recipients about expiring batches. Fixes "expiry alerts did not go out". Box-wide by design.',
            'schedule' => 'hourly',
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
        ],
        'notifications.daily-summary' => [
            'label' => 'Send the daily sales summary now',
            'command' => 'notifications:daily-summary',
            'about' => 'Sends the daily sales summary to every company\'s internal recipients immediately, ignoring each company\'s configured summary time (forced run). Fixes "today\'s summary did not arrive" or "send the summary now". Box-wide by design.',
            'schedule' => 'hourly check — normally fires at each company\'s summary time',
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
        ],
        'notifications.customer-statements' => [
            'label' => 'Send monthly customer statements',
            'command' => 'notifications:customer-statements',
            'about' => 'Emails the monthly statement to this company\'s customers with open balances — the run the monthly cron does, run now. Supports a month override and a dry run that lists recipients without sending. Scoped to THIS company.',
            'schedule' => 'monthly',
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
        ],
        'notifications.purge-logs' => [
            'label' => 'Purge old delivery-log message bodies',
            'command' => 'notifications:purge-logs',
            'about' => 'Strips message content from delivery-log rows older than the retention window — the log lines and statuses stay for auditing, the message text is removed (privacy). Box-wide by design.',
            'schedule' => 'monthly',
            'permission' => 'notifications.manage',
            'module' => 'Notifications',
        ],
    ];

    private const SYSTEM_TASK_TOOLS = [
        'accounting_health' => [
            'description' => 'Accounting integrity scan — the same report the Integrity page shows: drifted account balances (denormalized column vs journal truth), operational records WITHOUT a posted journal (unposted sales/payments/expenses/payroll), postings that fell into the Suspense account, and recorded posting failures. Run this FIRST when the user reports wrong P&L/balance figures, "missing" journals, or asks to check/diagnose accounting errors. Read-only — never changes anything. Requires accounting.view.',
            'parameters' => [],
            'permission' => 'accounting.view',
            'module' => 'Accounting',
            'handler' => 't_accounting_health',
        ],
        'repair_accounting_balances' => [
            'description' => 'Repair drifted account balances — the `php artisan accounting:verify --fix` flow: previews every account whose denormalized balance disagrees with the posted+voided journal-line truth (account, expected, actual, drift), then on confirmation rewrites them — each correction is audit-logged. The FIX for negative P&L figures after voided/reverted documents, or after a manual DB edit bypassed the posting path. If the health scan shows NO drift, balances are already correct — do not run this. Preview → confirm_token → executes. Requires accounting.manage.',
            'parameters' => [
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'accounting.manage',
            'module' => 'Accounting',
            'handler' => 't_repair_accounting_balances',
        ],
        'repost_unposted_journal' => [
            'description' => 'Re-post the accounting journal for ONE record the integrity scan flagged as unposted — the Integrity page\'s Repost button. Give the source_type exactly as the scan listed it (pos_sale, pos_sale_payment, sales_return, goods_received, purchase_payment, expense, expense_payment, stock_adjustment, payslip_accrual, payslip_payment, pos_register_movement, pos_register_variance, advance_salary) plus the record reference (e.g. "INV-2026-00004") or id. Idempotent — re-running on an already-posted record is a no-op. Preview → confirm_token → replayed through the same endpoint. Requires accounting.manage.',
            'parameters' => [
                'source_type' => ['type' => 'string', 'required' => true, 'description' => 'Exactly as accounting_health listed it, e.g. pos_sale'],
                'reference' => ['type' => 'string', 'required' => true, 'description' => 'The record reference/number shown in the scan, e.g. "INV-2026-00004" — a numeric id also works'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'accounting.manage',
            'module' => 'Accounting',
            'handler' => 't_repost_unposted_journal',
        ],
        'system_tasks' => [
            'description' => 'List the maintenance/repair jobs the assistant may run — the scheduled cron jobs (attendance recalc, document sweep, reminders, queue drain, schedule:run, CRM campaign dispatch / contact anonymization / overdue follow-ups, system-monitor collection sweep, notification low-stock/expiry/daily-summary/customer-statement/log-purge jobs) plus repair commands (accounting backfill/orphan-void, loyalty expiry/tiers, leave & advance-salary backfills, WAC recalc, backup, repair retention anonymization) — each with what it fixes, when it normally runs, and its parameters. Use before run_system_task or to answer "what can you fix/run". Requires any of the task permissions (companies.edit, accounting.manage, backup.manage, …).',
            'parameters' => [],
            'permission' => ['companies.edit', 'accounting.manage', 'loyalty.manage', 'attendance.manage', 'document.manage', 'leave.manage', 'payroll_period.manage', 'crm.campaigns.manage', 'crm.settings.manage', 'crm.followups.manage', 'repair.manage', 'system_monitor.manage', 'notifications.manage', 'backup.manage'],
            'handler' => 't_system_tasks',
        ],
        'run_system_task' => [
            'description' => 'Run ONE whitelisted maintenance job by its key (system_tasks lists them) — e.g. "drain the queue" → queue.drain, "run the scheduler" → schedule.run, "recalculate attendance" → attendance.recalculate with days/date, "backfill journals" → accounting.backfill (dry_run=true first is the safe habit), "expire loyalty points" → loyalty.expire-points, "backup now" → backup.run, "send the queued campaign messages" → crm.dispatch-campaigns, "anonymize old contacts" → crm.anonymize-contacts, "generate the overdue follow-ups" → crm.overdue-followups, "anonymize old repair jobs" → repair.anonymize-jobs, "run the monitor collection sweep" → system-monitor.collect, "send low-stock alerts now" → notifications.low-stock, "email last month statements" → notifications.customer-statements (month + dry_run supported). NEVER runs arbitrary commands — the whitelist only. Preview shows exactly what executes → confirm_token → runs and returns the command\'s own output. Each task also needs its own permission (accounting.manage for accounting tasks, loyalty.manage for loyalty, attendance.manage for attendance, document.manage for sweep, leave.manage/payroll_period.manage for HR backfills, companies.edit for ops tasks, backup.manage for backup.run, crm.campaigns.manage / crm.settings.manage / crm.followups.manage for the CRM jobs, repair.manage for repair.anonymize-jobs, system_monitor.manage for system-monitor.collect, notifications.manage for the five notification jobs).',
            'parameters' => [
                'task' => ['type' => 'string', 'required' => true, 'description' => 'Task key from system_tasks, e.g. "queue.drain"'],
                'dry_run' => ['type' => 'boolean', 'description' => 'Where supported — preview what WOULD change without writing'],
                'days' => ['type' => 'integer', 'description' => 'attendance.recalculate — days back (default 1)'],
                'date' => ['type' => 'string', 'description' => 'attendance.recalculate — single date Y-m-d'],
                'date_from' => ['type' => 'string', 'description' => 'accounting.backfill — documents dated on/after Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'accounting.backfill — documents dated on/before Y-m-d'],
                'year' => ['type' => 'integer', 'description' => 'leave.backfill — defaults to current year'],
                'product' => ['type' => 'string', 'description' => 'wac.recalculate — product id or SKU; omit = whole catalogue'],
                'month' => ['type' => 'string', 'description' => 'notifications.customer-statements — period YYYY-MM (default last month)'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['companies.edit', 'accounting.manage', 'loyalty.manage', 'attendance.manage', 'document.manage', 'leave.manage', 'payroll_period.manage', 'crm.campaigns.manage', 'crm.settings.manage', 'crm.followups.manage', 'repair.manage', 'system_monitor.manage', 'notifications.manage', 'backup.manage'],
            'handler' => 't_run_system_task',
        ],
    ];

    // =====================================================================

    private function t_accounting_health(array $a): array
    {
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountingIntegrityController::class)
            ->unposted(app(LedgerService::class)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $drift = $d['balance_drift'] ?? [];
        $unposted = $d['unposted'] ?? [];
        $suspense = $d['suspense'] ?? [];
        $failCount = (int) ($d['posting_failure_count'] ?? 0);

        $clean = ! $drift && ! $unposted && ! $suspense && $failCount === 0;
        $out = [
            'summary' => $clean
                ? 'Accounting integrity is CLEAN — no drifted balances, no unposted records, no suspense postings, no posting failures.'
                : 'Integrity issues found: ' . implode('; ', array_filter([
                    $drift ? count($drift) . ' drifted balance(s) — repair_accounting_balances fixes them' : null,
                    $unposted ? count($unposted) . ' record(s) missing their journal — repost_unposted_journal or run_system_task accounting.backfill' : null,
                    $suspense ? count($suspense) . ' posting(s) sitting in the Suspense account (unmapped account key)' : null,
                    $failCount ? "{$failCount} recorded posting failure(s)" : null,
                ])) . '.',
            'data' => [
                'drifted_balances' => count($drift),
                'unposted_records' => count($unposted),
                'suspense_postings' => count($suspense),
                'posting_failures' => $failCount,
            ],
        ];
        if ($drift) {
            $out['table_drift'] = self::tbl(
                [$this->col('account', 'Account'), $this->col('name', 'Name'),
                    $this->col('expected', 'Expected', 'currency'), $this->col('actual', 'Actual', 'currency'),
                    $this->col('drift', 'Drift', 'currency')],
                collect($drift)->map(fn ($r) => [
                    'account' => $r['account_number'], 'name' => $r['name'],
                    'expected' => (float) $r['expected'], 'actual' => (float) $r['actual'], 'drift' => (float) $r['drift'],
                ])->all()
            );
        }
        if ($unposted) {
            $out['table_unposted'] = self::tbl(
                [$this->col('type', 'Source type'), $this->col('label', 'Document'), $this->col('ref', 'Reference'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('date', 'Date', 'date')],
                collect($unposted)->map(fn ($r) => [
                    'type' => $r['source_type'], 'label' => $r['label'], 'ref' => $r['reference'] ?? $r['source_id'],
                    'amount' => $r['amount'], 'date' => $r['date'],
                ])->all()
            );
        }
        if ($suspense) {
            $out['table_suspense'] = self::tbl(
                [$this->col('journal', 'Journal'), $this->col('source', 'Source'), $this->col('ref', 'Reference'),
                    $this->col('date', 'Date', 'date')],
                collect($suspense)->take(15)->map(fn ($r) => [
                    'journal' => $r['journal_no'] ?? '—', 'source' => $r['source_type'] ?? '—',
                    'ref' => $r['reference_number'] ?? '—', 'date' => $r['entry_date'] ?? null,
                ])->all()
            );
        }
        return $out;
    }

    private function t_repair_accounting_balances(array $a, $user): array
    {
        $companyId = (int) session('current_company_id');
        $drift = app(LedgerService::class)->verifyBalances($companyId);
        if (! $drift) {
            return ['summary' => 'All account balances already tie out to the journal lines — nothing to repair. (If figures still look wrong, run accounting_health — the cause may be unposted records or suspense postings, not drift.)'];
        }

        $scope = 'acct-repair:' . $companyId . ':' . md5(json_encode(array_column($drift, 'drift', 'account_id')));
        if (! self::confirmTokenValid($a, 'repair_accounting_balances', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing corrected yet: " . count($drift) . ' drifted balance(s) will be rewritten to the journal-line truth (each correction is audit-logged). Show this, ask the user to confirm, then call again with confirm_token.',
                'table' => self::tbl(
                    [$this->col('account', 'Account'), $this->col('name', 'Name'),
                        $this->col('expected', 'Expected', 'currency'), $this->col('actual', 'Actual', 'currency'),
                        $this->col('drift', 'Drift', 'currency')],
                    collect($drift)->map(fn ($r) => [
                        'account' => $r['account_number'], 'name' => $r['name'],
                        'expected' => (float) $r['expected'], 'actual' => (float) $r['actual'], 'drift' => (float) $r['drift'],
                    ])->all()
                ),
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->systaskPending($user, 'repair_accounting_balances', $scope, []),
                    'expires_minutes' => 10,
                ],
            ];
        }

        // Re-verify inside the confirmation: if the drift CHANGED since the
        // preview (someone posted between turns), refuse stale repair.
        $now = app(LedgerService::class)->verifyBalances($companyId);
        if (md5(json_encode(array_column($now, 'drift', 'account_id'))) !== md5(json_encode(array_column($drift, 'drift', 'account_id')))) {
            return ['summary' => 'The drift changed since the preview — a fresh verification shows different rows. Run accounting_health again for the current picture before repairing.'];
        }

        Artisan::call('accounting:verify', ['--company' => $companyId, '--fix' => true]);
        $output = trim((string) Artisan::output());
        $after = app(LedgerService::class)->verifyBalances($companyId);

        return [
            'summary' => count($after) === 0
                ? 'Repaired — ' . count($drift) . ' balance(s) rewritten to the journal-line truth and verified clean. ' . strtok($output, "\n")
                : count($drift) . ' correction(s) applied but ' . count($after) . ' account(s) STILL drift — something is writing balances outside the posting path; the remaining drift is listed.',
            'data' => [
                'corrected' => count($drift) - count($after),
                'remaining_drift' => count($after),
                'command_output' => mb_substr($output, 0, 1500),
            ],
        ];
    }

    private function t_repost_unposted_journal(array $a, $user): array
    {
        $sourceType = trim((string) ($a['source_type'] ?? ''));
        $ref = trim((string) ($a['reference'] ?? ''));
        if ($sourceType === '' || $ref === '') {
            return ['summary' => 'Give me the source_type (as the health scan listed it) and the record reference — e.g. source_type="pos_sale", reference="INV-2026-0004".'];
        }

        // Resolve against the live unposted list — the record ref must be one
        // of the flagged rows, never a free-form id.
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountingIntegrityController::class)
            ->unposted(app(LedgerService::class)));
        if (is_array($res)) {
            return $res;
        }
        $unposted = collect($res->getData(true)['data']['unposted'] ?? [])
            ->where('source_type', $sourceType);
        if ($unposted->isEmpty()) {
            return ['summary' => "Nothing unposted under source_type '{$sourceType}' right now — run accounting_health for the current list."];
        }
        $matches = $unposted->filter(fn ($r) =>
            mb_strtolower((string) ($r['reference'] ?? '')) === mb_strtolower($ref)
            || str_contains(mb_strtolower((string) ($r['reference'] ?? '')), mb_strtolower($ref))
            || (string) $r['source_id'] === $ref
        )->values();
        if ($matches->isEmpty()) {
            return ['summary' => "No unposted {$sourceType} matching '{$ref}'. Flagged now: " . $unposted->map(fn ($r) => $r['reference'] ?? "#{$r['source_id']}")->take(8)->implode(', ') . '.'];
        }
        if ($matches->count() > 1) {
            return ['summary' => "Several unposted {$sourceType} match '{$ref}': " . $matches->map(fn ($r) => $r['reference'] ?? "#{$r['source_id']}")->implode(', ') . ' — which one?'];
        }
        $issue = $matches->first();

        $scope = 'acct-repost:' . $sourceType . ':' . $issue['source_id'];
        if (! self::confirmTokenValid($a, 'repost_unposted_journal', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing reposted yet: re-post the journal for {$issue['label']} " . ($issue['reference'] ?? '#' . $issue['source_id'])
                    . (isset($issue['amount']) ? ' (' . $issue['amount'] . ')' : '') . '. The posting is idempotent — it can\'t double-book. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->systaskPending($user, 'repost_unposted_journal', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AccountingIntegrityController::class)
            ->repost(Request::create('', 'POST', ['source_type' => $sourceType, 'source_id' => $issue['source_id']]), app(\Modules\Accounting\Services\PostingService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        return [
            'summary' => "Reposted {$issue['label']} " . ($issue['reference'] ?? '#' . $issue['source_id'])
                . ' — ' . ($body['journal_no'] ?? $body['data']['journal_no'] ?? 'journal posted')
                . '. Run accounting_health again to confirm it cleared.',
            'data' => \Illuminate\Support\Arr::only($body, ['journal_no', 'message']),
        ];
    }

    private function t_system_tasks(array $a, $user): array
    {
        $enabled = Modules::cachedEnabledNamesFor((int) session('current_company_id'));
        $rows = collect(self::SYSTEM_TASKS)
            ->filter(fn ($t) => empty($t['module']) || in_array($t['module'], $enabled, true))
            ->map(fn ($t, $key) => [
                'task' => $key, 'label' => $t['label'], 'about' => $t['about'],
                'schedule' => $t['schedule'], 'params' => $t['params'] ?? '—',
                'needs' => $t['permission'],
                'can_run' => $user->hasPermission($t['permission']) ? 'yes' : 'no',
            ])->values();
        return [
            'summary' => count($rows) . ' maintenance jobs are whitelisted for run_system_task — scheduled cron entries plus repair commands. Every run previews first; the can_run column reflects YOUR permissions.',
            'table' => self::tbl(
                [$this->col('task', 'Task key'), $this->col('label', 'Job'), $this->col('about', 'What it fixes'),
                    $this->col('schedule', 'Normal schedule'), $this->col('params', 'Params'), $this->col('needs', 'Permission'),
                    $this->col('can_run', 'You can run')],
                $rows->all()
            ),
        ];
    }

    private function t_run_system_task(array $a, $user): array
    {
        $key = trim((string) ($a['task'] ?? ''));
        $spec = self::SYSTEM_TASKS[$key] ?? null;
        if (! $spec) {
            $hint = collect(self::SYSTEM_TASKS)
                ->filter(fn ($t, $k) => str_contains($k, $key) || str_contains(mb_strtolower($t['label']), mb_strtolower($key)))
                ->keys()->take(4)->implode(', ');
            return ['summary' => "No whitelisted task '{$key}'" . ($hint ? " — did you mean {$hint}?" : ' — system_tasks lists the runnable jobs')
                . '. The assistant will not run arbitrary commands.'];
        }
        $enabled = Modules::cachedEnabledNamesFor((int) session('current_company_id'));
        if (! empty($spec['module']) && ! in_array($spec['module'], $enabled, true)) {
            return ['summary' => "The {$spec['module']} module isn't enabled for this company — {$spec['label']} can't run."];
        }
        if (! $user->hasPermission($spec['permission'])) {
            return ['summary' => "{$spec['label']} needs the '{$spec['permission']}' permission — your account doesn't hold it."];
        }

        [$args, $argErr] = $this->systemTaskArgs($key, $a);
        if ($argErr) {
            return ['summary' => $argErr];
        }

        $scope = "systask:{$key}:" . md5(json_encode($args));
        if (! self::confirmTokenValid($a, 'run_system_task', $scope, $user)) {
            $cmdLine = $spec['command'] . collect($args)->map(fn ($v, $k) => is_bool($v) ? ($v ? " {$k}" : '') : " {$k}=" . $v)->implode('');
            return [
                'summary' => "PREVIEW ONLY — nothing ran yet: {$spec['label']} — {$spec['about']} Executes as: {$cmdLine}. Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'task' => $key,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->systaskPending($user, 'run_system_task', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $exit = Artisan::call($spec['command'], $args);
        $output = trim((string) Artisan::output());

        return [
            'summary' => ($exit === 0 ? "{$spec['label']} completed" : "{$spec['label']} finished with exit code {$exit} — check the output")
                . ($output !== '' ? '. ' . mb_substr(preg_replace('/\s+/', ' ', $output), 0, 400) : '.'),
            'data' => [
                'task' => $key,
                'exit_code' => $exit,
                'output' => mb_substr($output, 0, 3000),
            ],
        ];
    }

    /** Safe argument builder per task — [args, ?error]. */
    private function systemTaskArgs(string $key, array $a): array
    {
        $cid = (int) session('current_company_id');
        return match ($key) {
            'accounting.void-orphans' => [
                array_filter(['--company' => $cid, '--dry-run' => ! empty($a['dry_run']) ?: null], fn ($v) => $v !== null),
                null,
            ],
            'accounting.backfill' => [
                array_filter([
                    '--company' => $cid,
                    '--dry-run' => ! empty($a['dry_run']) ?: null,
                    '--from' => $a['date_from'] ?? null,
                    '--to' => $a['date_to'] ?? null,
                ], fn ($v) => $v !== null),
                null,
            ],
            'attendance.recalculate' => (($d = (int) ($a['days'] ?? 1)) < 1 || $d > 90)
                ? [null, 'days must be 1–90.']
                : (! empty($a['date']) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $a['date'])
                    ? [null, 'date must be Y-m-d.']
                    : [! empty($a['date']) ? ['--date' => $a['date']] : ['--days' => $d], null]),
            'leave.backfill' => isset($a['year']) && ((int) $a['year'] < 2000 || (int) $a['year'] > (int) now()->year + 1)
                ? [null, 'year looks wrong — give a 4-digit year.']
                : [isset($a['year']) ? ['--year' => (int) $a['year']] : [], null],
            'wac.recalculate' => (function () use ($a) {
                $ref = trim((string) ($a['product'] ?? ''));
                if ($ref === '') {
                    return [[], null];
                }
                $product = \App\Models\POSbot\Product::query()
                    ->where('sku', $ref)->orWhere('id', ctype_digit($ref) ? (int) $ref : 0)->first();
                return $product
                    ? [['--product-id' => $product->id], null]
                    : [null, "No product matching '{$ref}' — omit product to recalculate the whole catalogue."];
            })(),
            'queue.drain' => [['--stop-when-empty' => true], null],
            'crm.anonymize-contacts' => [['--company' => $cid], null],
            'repair.anonymize-jobs' => [['--company' => $cid], null],
            'crm.overdue-followups' => [['--company' => $cid], null],
            'notifications.daily-summary' => [['--force' => true], null],
            'notifications.customer-statements' => ! empty($a['month']) && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $a['month'])
                ? [null, 'month must be YYYY-MM, e.g. 2026-01.']
                : [array_filter([
                    '--company' => $cid,
                    '--month' => $a['month'] ?? null,
                    '--dry-run' => ! empty($a['dry_run']) ?: null,
                ], fn ($v) => $v !== null), null],
            'notifications.purge-logs' => isset($a['days']) && ((int) $a['days'] < 1 || (int) $a['days'] > 3650)
                ? [null, 'days must be 1–3650.']
                : [isset($a['days']) ? ['--days' => (int) $a['days']] : [], null],
            default => [[], null],
        };
    }

    /** Cache a pending run so the confirmation token survives tool-budget trimming. */
    private function systaskPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-systask-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingSystemTaskConfirmation($user): ?array
    {
        $pending = Cache::get('assist-systask-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
