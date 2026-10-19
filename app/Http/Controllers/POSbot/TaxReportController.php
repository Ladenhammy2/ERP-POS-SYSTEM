<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\TaxRate;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Centralized tax liability report.
 *
 *  - Output tax: item tax + order tax collected on COMPLETED sales, net of
 *    COMPLETED sales returns (returned tax reduces the liability).
 *  - Input tax: item tax + order tax paid on received purchase orders
 *    (PARTIALLY_RECEIVED / FULLY_RECEIVED) — the recoverable credit.
 *  - Net payable = output − input.
 *
 * Company scoping comes from each model's BelongsToCompany global scope;
 * branch scoping follows the same convention as the sales reports.
 */
class TaxReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $branchId = $request->filled('branch_id') ? (int) $request->branch_id : null;
        if ($branchId !== null) {
            if ($branchId === 0) {
                BranchScope::assertCanViewCompanyLevel();
            } else {
                BranchScope::assertCanAccess($branchId);
            }
        }

        $saleQuery = fn () => Sale::query()
            ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->when($request->filled('date_from'), fn ($q) => $q->where('sale_date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->where('sale_date', '<=', $request->date_to))
            ->when($branchId !== null, fn ($q) => $branchId === 0
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId));

        $purchaseQuery = fn () => PurchaseOrder::query()
            ->whereIn('status', ['PARTIALLY_RECEIVED', 'FULLY_RECEIVED'])
            ->when($request->filled('date_from'), fn ($q) => $q->where('order_date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->where('order_date', '<=', $request->date_to))
            ->when($branchId !== null, fn ($q) => $branchId === 0
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId));

        $returnQuery = fn () => SalesReturn::query()
            ->where('status', 'COMPLETED')
            ->when($request->filled('date_from'), fn ($q) => $q->where('return_date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->where('return_date', '<=', $request->date_to))
            ->when($branchId !== null, fn ($q) => $branchId === 0
                ? $q->whereNull('branch_id')
                : $q->where('branch_id', $branchId));

        // --- Headline totals ---
        $saleTotals = $saleQuery()
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(tax_total),0) as item_tax, COALESCE(SUM(order_tax_amount),0) as order_tax')
            ->first();
        $returnTax = (float) $returnQuery()->sum('tax_total');
        $purchaseTotals = $purchaseQuery()
            ->selectRaw('COUNT(*) as c, COALESCE(SUM(tax_total),0) as item_tax, COALESCE(SUM(order_tax_amount),0) as order_tax')
            ->first();

        $outputTax = (float) $saleTotals->item_tax + (float) $saleTotals->order_tax - $returnTax;
        $inputTax = (float) $purchaseTotals->item_tax + (float) $purchaseTotals->order_tax;

        // --- Per-rate breakdown ---
        $byRate = [];

        $bucket = function (?int $rateId, float $amount, string $side) use (&$byRate) {
            $key = $rateId ?? 0;
            $byRate[$key] ??= [
                'tax_rate_id' => $rateId,
                'name' => null,
                'rate' => null,
                'output_tax' => 0.0,
                'input_tax' => 0.0,
            ];
            $byRate[$key]["{$side}_tax"] += $amount;
        };

        // Item-level output tax on completed sales in range — whereIn on the
        // filtered sale id set (indexed, bounded by the same filters).
        $saleIds = $saleQuery()->pluck('id');
        if ($saleIds->isNotEmpty()) {
            SaleItem::whereIn('sale_id', $saleIds)
                ->selectRaw('tax_rate_id, COALESCE(SUM(tax_amount),0) as t')
                ->groupBy('tax_rate_id')
                ->pluck('t', 'tax_rate_id')
                ->each(fn ($t, $id) => $bucket($id ? (int) $id : null, (float) $t, 'output'));

            // Order-level output tax, bucketed under its own rate.
            $saleQuery()
                ->where('order_tax_amount', '>', 0)
                ->selectRaw('order_tax_rate_id, COALESCE(SUM(order_tax_amount),0) as t')
                ->groupBy('order_tax_rate_id')
                ->pluck('t', 'order_tax_rate_id')
                ->each(fn ($t, $id) => $bucket($id ? (int) $id : null, (float) $t, 'output'));
        }

        // Returned output tax reduces the liability in the same buckets.
        $returnIds = $returnQuery()->pluck('id');
        if ($returnIds->isNotEmpty()) {
            SalesReturnItem::whereIn('sales_return_id', $returnIds)
                ->selectRaw('tax_rate_id, COALESCE(SUM(tax_amount),0) as t')
                ->groupBy('tax_rate_id')
                ->pluck('t', 'tax_rate_id')
                ->each(fn ($t, $id) => $bucket($id ? (int) $id : null, -(float) $t, 'output'));
        }

        // Input tax — item-level plus order-level on received purchases.
        $purchaseIds = $purchaseQuery()->pluck('id');
        if ($purchaseIds->isNotEmpty()) {
            PurchaseOrderItem::whereIn('purchase_order_id', $purchaseIds)
                ->selectRaw('tax_rate_id, COALESCE(SUM(tax_amount),0) as t')
                ->groupBy('tax_rate_id')
                ->pluck('t', 'tax_rate_id')
                ->each(fn ($t, $id) => $bucket($id ? (int) $id : null, (float) $t, 'input'));

            $purchaseQuery()
                ->where('order_tax_amount', '>', 0)
                ->selectRaw('order_tax_rate_id, COALESCE(SUM(order_tax_amount),0) as t')
                ->groupBy('order_tax_rate_id')
                ->pluck('t', 'order_tax_rate_id')
                ->each(fn ($t, $id) => $bucket($id ? (int) $id : null, (float) $t, 'input'));
        }

        // Resolve rate names for display — untracked rows show as a fallback.
        $rateNames = TaxRate::whereIn('id', array_filter(array_keys($byRate)))
            ->get(['id', 'name', 'rate', 'is_group'])
            ->keyBy('id');
        foreach ($byRate as $key => &$row) {
            $model = $key ? $rateNames->get($key) : null;
            $row['name'] = $model?->name ?? 'Untracked / legacy tax';
            $row['rate'] = $model ? $model->effectiveRate() : null;
        }
        unset($row);

        $byRate = collect($byRate)
            ->map(fn ($r) => $r + ['net' => $r['output_tax'] - $r['input_tax']])
            ->sortByDesc(fn ($r) => abs($r['output_tax']) + abs($r['input_tax']))
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'summary' => [
                    'output_tax' => round($outputTax, 4),
                    'output_item_tax' => round((float) $saleTotals->item_tax, 4),
                    'output_order_tax' => round((float) $saleTotals->order_tax, 4),
                    'returned_tax' => round($returnTax, 4),
                    'input_tax' => round($inputTax, 4),
                    'input_item_tax' => round((float) $purchaseTotals->item_tax, 4),
                    'input_order_tax' => round((float) $purchaseTotals->order_tax, 4),
                    'net_payable' => round($outputTax - $inputTax, 4),
                    'sales_count' => (int) $saleTotals->c,
                    'purchase_count' => (int) $purchaseTotals->c,
                ],
                'by_rate' => $byRate,
                'filters' => [
                    'date_from' => $request->date_from,
                    'date_to' => $request->date_to,
                    'branch_id' => $branchId,
                ],
            ],
        ]);
    }
}
