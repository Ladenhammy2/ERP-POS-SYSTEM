<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use App\Support\TableParams;

/**
 * AR/AP ageing reports.
 *
 * Bucketing is done in PHP (not SQL DATEDIFF) so the report runs identically
 * on MySQL and SQLite. Effective due date = due_date ?? document date
 * (due-on-receipt when no explicit terms were recorded).
 *
 * AR basis: sales.balance_due on COMPLETED sales.
 * AP basis: PurchaseOrder::received_balance_due — only received goods are
 * payable, matching the GRN journal trigger in PostingService.
 */
class AgeingReportController extends Controller
{
    use ExportsTable;

    public function receivable(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        [$asOf, $view, $bucketDays] = $this->params($request);

        $sales = Sale::query()
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereIn('payment_status', ['UNPAID', 'PARTIALLY_PAID'])
            ->where('balance_due', '>', 0)
            ->with('customer:id,name')
            ->when($request->filled('contact_id'), fn ($q) => $q->where('customer_id', $request->integer('contact_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->get(['id', 'customer_id', 'invoice_no', 'sale_date', 'due_date', 'grand_total', 'amount_paid', 'balance_due', 'branch_id']);

        $rows = $sales->map(fn ($s) => [
            'contact_id' => $s->customer_id ?? 0,
            'contact_name' => $s->customer?->name ?? 'Walk-in Customer',
            'ref' => $s->invoice_no,
            'doc_date' => $s->sale_date?->toDateString(),
            'due_date' => ($s->due_date ?? $s->sale_date)?->toDateString(),
            'amount' => (float) $s->grand_total,
            'paid' => (float) $s->amount_paid,
            'balance' => (float) $s->balance_due,
        ]);

        return $this->respond($rows, $asOf, $view, $bucketDays, $request, __('Customer'));
    }

    public function payable(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        [$asOf, $view, $bucketDays] = $this->params($request);

        $pos = PurchaseOrder::query()
            ->whereIn('status', ['PARTIALLY_RECEIVED', 'FULLY_RECEIVED'])
            ->with('supplier:id,name')
            ->when($request->filled('contact_id'), fn ($q) => $q->where('supplier_id', $request->integer('contact_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->get(['id', 'supplier_id', 'po_number', 'order_date', 'due_date', 'grand_total', 'total_paid', 'branch_id']);

        // receivedMetricsForIds prorates line totals by received_qty and nets
        // payments — the true payable amount per PO.
        $metrics = PurchaseOrder::receivedMetricsForIds($pos->pluck('id')->all());

        $rows = $pos->map(function ($po) use ($metrics) {
            $m = $metrics->get($po->id);
            $balance = (float) ($m->received_balance_due ?? 0);
            if ($balance <= 0) {
                return null;
            }
            return [
                'contact_id' => $po->supplier_id,
                'contact_name' => $po->supplier?->name ?? 'Unknown Supplier',
                'ref' => $po->po_number,
                'doc_date' => $po->order_date?->toDateString(),
                'due_date' => ($po->due_date ?? $po->order_date)?->toDateString(),
                'amount' => (float) ($m->received_grand_total ?? 0),
                'paid' => (float) ($m->total_paid ?? 0),
                'balance' => $balance,
            ];
        })->filter()->values();

        return $this->respond($rows, $asOf, $view, $bucketDays, $request, __('Supplier'));
    }

    // ── internals ────────────────────────────────────────────────────────

    private function params(Request $request): array
    {
        $request->validate([
            'as_of' => ['nullable', 'date'],
            'view' => ['nullable', Rule::in(['summary', 'details'])],
            'contact_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'bucket_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        if ($request->filled('branch_id')) {
            \App\Support\BranchScope::assertCanAccess($request->integer('branch_id'));
        }

        return [
            Carbon::parse($request->input('as_of') ?: now())->toDateString(),
            $request->input('view', 'summary'),
            max(1, (int) $request->input('bucket_days', 30)),
        ];
    }

    /**
     * Buckets: current + three fixed-width ranges + over.
     * e.g. bucket_days=30 → Current, 1–30, 31–60, 61–90, >90.
     */
    private function bucketFor(int $daysOverdue, int $bucketDays): array
    {
        if ($daysOverdue <= 0) {
            return ['current', 'Current'];
        }
        $idx = intdiv($daysOverdue - 1, $bucketDays);
        if ($idx >= 3) {
            return ['over', '> ' . (3 * $bucketDays) . ' Days'];
        }
        $lo = $idx * $bucketDays + 1;
        $hi = ($idx + 1) * $bucketDays;
        return ["range_{$idx}", "{$lo} – {$hi} Days"];
    }

    private function bucketDefinitions(int $bucketDays): array
    {
        return collect(range(-1, 3))->map(fn ($i) => match (true) {
            $i === -1 => ['key' => 'current', 'label' => __('Current')],
            $i === 3 => ['key' => 'over', 'label' => __('> :days Days', ['days' => 3 * $bucketDays])],
            default => ['key' => "range_{$i}", 'label' => __(':from – :to Days', ['from' => $i * $bucketDays + 1, 'to' => ($i + 1) * $bucketDays])],
        })->values()->all();
    }

    private function respond($rows, string $asOf, string $view, int $bucketDays, Request $request, string $contactLabel): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $asOfDate = Carbon::parse($asOf);
        $buckets = $this->bucketDefinitions($bucketDays);

        // Attach bucket + age to each row.
        $rows = $rows->map(function ($r) use ($asOfDate, $bucketDays) {
            $due = Carbon::parse($r['due_date']);
            $days = (int) $due->diffInDays($asOfDate, false); // +ve = overdue
            [$key, $label] = $this->bucketFor($days, $bucketDays);
            $r['days_overdue'] = $days;
            $r['bucket'] = $key;
            $r['bucket_label'] = $label;
            return $r;
        })->filter(fn ($r) => $r['balance'] > 0)->values();

        if ($view === 'details') {
            $details = $rows->sortBy([['contact_name', 'asc'], ['due_date', 'asc']])->values();

            if ($search = strtolower(trim((string) $request->input('search', '')))) {
                $details = $details->filter(fn ($r) => str_contains(strtolower(implode(' ', [
                    $r['contact_name'] ?? '', $r['ref'] ?? '', $r['bucket_label'] ?? '',
                ])), $search))->values();
            }

            $totals = [
                'amount' => $details->sum('amount'),
                'paid' => $details->sum('paid'),
                'balance' => $details->sum('balance'),
            ];

            $sortable = [
                'contact_name' => fn ($r) => strtolower((string) ($r['contact_name'] ?? '')),
                'ref' => fn ($r) => strtolower((string) ($r['ref'] ?? '')),
                'doc_date' => fn ($r) => (string) ($r['doc_date'] ?? ''),
                'due_date' => fn ($r) => (string) ($r['due_date'] ?? ''),
                'days_overdue' => fn ($r) => (int) ($r['days_overdue'] ?? 0),
                'amount' => fn ($r) => (float) ($r['amount'] ?? 0),
                'paid' => fn ($r) => (float) ($r['paid'] ?? 0),
                'balance' => fn ($r) => (float) ($r['balance'] ?? 0),
                'bucket' => fn ($r) => (string) ($r['bucket_label'] ?? ''),
            ];
            if (isset($sortable[$request->input('sort')])) {
                $desc = strtolower((string) $request->input('dir')) === 'desc';
                $details = $details->sortBy($sortable[$request->input('sort')], SORT_REGULAR, $desc)->values();
            }

            if ($resp = $this->maybeExport($request, $details->all(), [
                ['key' => 'doc_date', 'label' => __('Date'), 'format' => 'date'],
                ['key' => 'ref', 'label' => __('Ref')],
                ['key' => 'contact_name', 'label' => $contactLabel],
                ['key' => 'due_date', 'label' => __('Due Date'), 'format' => 'date'],
                ['key' => 'days_overdue', 'label' => __('Days Overdue')],
                ['key' => 'amount', 'label' => __('Amount'), 'format' => 'money'],
                ['key' => 'paid', 'label' => __('Paid'), 'format' => 'money'],
                ['key' => 'balance', 'label' => __('Balance'), 'format' => 'money'],
                ['key' => 'bucket_label', 'label' => __('Bucket')],
            ], 'ageing-details', 'Ageing Report')) {
                return $resp;
            }

            return $this->paginated($details, $request, [
                'view' => 'details',
                'as_of' => $asOf,
                'buckets' => $buckets,
                'totals' => $totals,
            ]);
        }

        $summary = $rows->groupBy('contact_id')->map(function ($group) use ($buckets) {
            $bucketSums = [];
            foreach ($buckets as $b) {
                $bucketSums[$b['key']] = (float) $group->where('bucket', $b['key'])->sum('balance');
            }
            return [
                'contact_id' => $group->first()['contact_id'],
                'contact_name' => $group->first()['contact_name'],
                'buckets' => $bucketSums,
                'total_due' => (float) $group->sum('balance'),
            ];
        })->sortBy('contact_name')->values();

        if ($search = strtolower(trim((string) $request->input('search', '')))) {
            $summary = $summary->filter(fn ($r) => str_contains(strtolower((string) $r['contact_name']), $search))->values();
        }

        $totals = ['total_due' => $summary->sum('total_due')];
        foreach ($buckets as $b) {
            $totals[$b['key']] = $summary->sum(fn ($r) => $r['buckets'][$b['key']]);
        }

        $sortable = ['contact_name' => fn ($r) => strtolower((string) $r['contact_name']), 'total_due' => fn ($r) => (float) $r['total_due']];
        $sortKey = (string) $request->input('sort', '');
        $bucketSort = str_starts_with($sortKey, 'bucket_') ? substr($sortKey, 7) : null;
        if ($bucketSort !== null || isset($sortable[$sortKey])) {
            $desc = strtolower((string) $request->input('dir')) === 'desc';
            $accessor = $bucketSort !== null
                ? fn ($r) => (float) ($r['buckets'][$bucketSort] ?? 0)
                : $sortable[$sortKey];
            $summary = $summary->sortBy($accessor, SORT_REGULAR, $desc)->values();
        }

        $exportColumns = array_merge(
            [['key' => 'contact_name', 'label' => $contactLabel]],
            array_map(fn ($b) => ['key' => 'buckets.' . $b['key'], 'label' => $b['label'], 'format' => 'money'], $buckets),
            [['key' => 'total_due', 'label' => __('Total Due'), 'format' => 'money']],
        );
        if ($resp = $this->maybeExport($request, $summary->all(), $exportColumns, 'ageing-summary', 'Ageing Summary')) {
            return $resp;
        }

        return $this->paginated($summary, $request, [
            'view' => 'summary',
            'as_of' => $asOf,
            'buckets' => $buckets,
            'totals' => $totals,
        ]);
    }

    /**
     * Paginate a computed collection into the shared server-table contract.
     */
    private function paginated($rows, Request $request, array $extra): JsonResponse
    {
        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;

        return response()->json(array_merge($extra, [
            'data' => $rows->slice($offset, $perPage)->values(),
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]));
    }
}
