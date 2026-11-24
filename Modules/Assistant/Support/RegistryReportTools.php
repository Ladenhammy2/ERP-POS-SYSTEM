<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Registry Report (POS Reports → Registry tab) — the assistant reads
 * the SAME endpoints the page does: the KPI cards
 * (`GET /api/pos-registers/summary`: session counts, floats, cash
 * sales, pay-ins/payouts and the closed-drawer reconciliation —
 * expected vs counted cash and total variance) and the sessions grid
 * (`GET /api/pos-registers`: every register session, sortable and
 * paginated).
 *
 * Semantics the model must explain correctly:
 *   - A "register session" is one cashier's drawer between open and
 *     close (a Z-report). OPEN sessions are still running.
 *   - EXPECTED CASH for a CLOSED drawer is the stored Z-figure
 *     computed at close time; for an OPEN drawer the grid recomputes
 *     it live as: opening float + CASH/CASH_UNLINKED sale payments
 *     linked to the register − cash refunds + pay-ins − payouts −
 *     register-linked cash purchase payments − register-linked cash
 *     expense payments.
 *   - VARIANCE = counted (closing_cash_count) − expected: positive =
 *     over, negative = SHORT — the fraud/cash-handling signal. Only
 *     closed drawers carry a variance; the KPIs sum it over CLOSED
 *     sessions only.
 *   - Date filters hit opened_at (when the shift STARTED), not
 *     closed_at — a drawer opened in March and closed in April lands
 *     in March.
 */
trait RegistryReportTools
{
    private const REGISTRY_REPORT_TOOLS = [
        'registry_report' => [
            'description' => 'The Registry Report KPI summary — total/open/closed register sessions, total opening floats, cash sales, pay-ins and payouts, plus the closed-drawer reconciliation: EXPECTED vs COUNTED cash and total VARIANCE (positive = over, negative = short). Filter by opened-date range, status, cashier, location. Answers "how many drawer shifts ran this month", "total cash variance", "are we short anywhere", "registers still open".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters opened_at (when the drawer was opened)'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'open | closed'],
                'cashier' => ['type' => 'string', 'description' => 'Staff name — who ran the drawer'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.registry',
            'handler' => 't_registry_report',
        ],
        'registry_report_details' => [
            'description' => 'The Registry Report sessions grid — every register session: register number, status (OPEN/CLOSED), cashier, branch, opened/closed times, opening float, cash sales, pay-ins, payouts, EXPECTED cash, COUNTED cash and VARIANCE (expected is recomputed live for still-OPEN drawers). Sortable, paginated, searchable by register number/cashier/branch/notes. Answers "list register closes with their variances", "which drawers are still open", "sessions for cashier Jane", "show REG-2026-00042".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters opened_at'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'open | closed'],
                'cashier' => ['type' => 'string', 'description' => 'Staff name — who ran the drawer'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Register number, cashier or branch name, opening/closing notes'],
                'sort' => ['type' => 'string', 'description' => 'register_no | status | user_name | branch_name | opened_at | closed_at | opening_float | total_cash_sales | total_payins | total_payouts | expected_cash | closing_cash_count | variance'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by opened_at)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.registry',
            'handler' => 't_registry_report_details',
        ],
    ];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_registry_report(array $a): array
    {
        [$params, $err] = $this->registryParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PosRegisterController::class)
            ->summary(Request::create('/api/pos-registers/summary', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['data'];

        $varianceNote = $s['total_variance'] < 0
            ? ' — net SHORT ' . number_format(abs($s['total_variance']), 2)
            : ($s['total_variance'] > 0 ? ' — net OVER ' . number_format($s['total_variance'], 2) : '');

        return [
            'summary' => "{$s['total_registers']} register session(s) — {$s['open_count']} still open, {$s['closed_count']} closed."
                . ' Closed drawers: expected ' . number_format($s['total_expected_cash'], 2)
                . ' vs counted ' . number_format($s['total_closing_cash'], 2)
                . ' → variance ' . number_format($s['total_variance'], 2) . $varianceNote . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Sessions', 'value' => $s['total_registers']],
                ['kpi' => 'Open / Closed', 'value' => "{$s['open_count']} / {$s['closed_count']}"],
                ['kpi' => 'Opening Floats', 'value' => number_format($s['total_opening_float'], 2)],
                ['kpi' => 'Cash Sales', 'value' => number_format($s['total_cash_sales'], 2)],
                ['kpi' => 'Pay-ins / Payouts', 'value' => number_format($s['total_payins'], 2) . ' / ' . number_format($s['total_payouts'], 2)],
                ['kpi' => 'Expected Cash (closed)', 'value' => number_format($s['total_expected_cash'], 2)],
                ['kpi' => 'Counted Cash (closed)', 'value' => number_format($s['total_closing_cash'], 2)],
                ['kpi' => 'Total Variance', 'value' => number_format($s['total_variance'], 2)],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];
    }

    private function t_registry_report_details(array $a): array
    {
        [$params, $err] = $this->registryParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PosRegisterController::class)
            ->index(Request::create('/api/pos-registers', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'no' => $r['register_no'],
            'status' => $this->posLabel($r['status']),
            'cashier' => $r['user']['name'] ?? '—',
            'branch' => $r['branch']['name'] ?? 'Head Office',
            'opened' => $r['opened_at'],
            'closed' => $r['closed_at'] ?? '—',
            'float' => (float) ($r['opening_float'] ?? 0),
            'cash_sales' => (float) ($r['total_cash_sales'] ?? 0),
            'payins' => (float) ($r['total_payins'] ?? 0),
            'payouts' => (float) ($r['total_payouts'] ?? 0),
            'expected' => $r['expected_cash'] !== null ? (float) $r['expected_cash'] : null,
            'counted' => $r['closing_cash_count'] !== null ? (float) $r['closing_cash_count'] : null,
            'variance' => $r['variance'] !== null ? (float) $r['variance'] : null,
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' register session(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('no', 'Register #'), $this->col('status', 'Status'), $this->col('cashier', 'Cashier'),
                    $this->col('branch', 'Branch'), $this->col('opened', 'Opened', 'date'), $this->col('closed', 'Closed', 'date'),
                    $this->col('float', 'Opening Float', 'currency'), $this->col('cash_sales', 'Cash Sales', 'currency'),
                    $this->col('payins', 'Pay-ins', 'currency'), $this->col('payouts', 'Payouts', 'currency'),
                    $this->col('expected', 'Expected Cash', 'currency'), $this->col('counted', 'Counted Cash', 'currency'),
                    $this->col('variance', 'Variance', 'currency')],
                $rows->all()
            ),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    // =====================================================================
    // Filter mapping
    // =====================================================================

    private function registryParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(trim((string) $a['status']));
            if (! in_array($status, ['OPEN', 'CLOSED'], true)) {
                return [null, ['summary' => 'Register status is open or closed.']];
            }
            $params['status'] = $status;
        }
        // 'cashier' filters user_id — who RAN the drawer (not who opened it).
        if (! empty($a['cashier'])) {
            $cashier = $this->resolveSalesPerson(trim((string) $a['cashier']));
            if ($cashier instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several staff match '{$a['cashier']}': " . $cashier->pluck('name')->implode(', ') . ' — which one?']];
            }
            if (! $cashier) {
                return [null, ['summary' => "No staff member matching '{$a['cashier']}'."]];
            }
            $params['user_id'] = $cashier->id;
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }
}
