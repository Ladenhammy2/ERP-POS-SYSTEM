<?php

namespace Modules\Labels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Labels\Models\LabelSetting;

class LabelDataController extends Controller
{
    /**
     * Label-rendering context: company name for the "business name" field,
     * currency for price formatting, the default preset id, and the
     * supported barcode symbologies. Core product pages also read this
     * endpoint (only while the module is enabled) to populate the
     * barcode-type selector on product create/edit forms.
     */
    public function meta(): JsonResponse
    {
        $company = Company::find(session('current_company_id'));

        return response()->json(['data' => [
            'company_name' => $company?->name ?? '',
            'currency_code' => $company?->default_currency_code ?? '',
            'default_setting_id' => LabelSetting::where('is_default', true)->value('id'),
            'default_barcode_type' => LabelSetting::where('is_default', true)->value('barcode_type') ?? 'CODE128',
            'barcode_types' => collect(LabelSetting::BARCODE_TYPES)
                ->map(fn (string $t) => ['value' => $t, 'label' => LabelSetting::BARCODE_TYPE_LABELS[$t] ?? $t])
                ->values(),
        ]]);
    }

    /**
     * Product autocomplete for the print queue — name / SKU / barcode.
     */
    public function productsSearch(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('query', ''));
        $ids = array_filter((array) $request->get('ids', []));

        $products = Product::query()
            ->where('is_active', true)
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%");
                });
            })
            ->with('brand:id,name')
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'sku', 'barcode', 'barcode_type', 'selling_price', 'tax_inclusive', 'brand_id']);

        return response()->json(['data' => $products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'barcode_type' => $p->barcode_type,
            'selling_price' => $p->selling_price,
            'tax_inclusive' => $p->tax_inclusive,
            'brand' => $p->brand?->name,
        ])]);
    }

    /**
     * Purchase picker — match by PO number or supplier name.
     */
    public function purchasesSearch(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('query', ''));

        $orders = PurchaseOrder::query()
            ->when($search !== '', function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
            })
            ->with('supplier:id,name')
            ->latest('order_date')
            ->limit(20)
            ->get(['id', 'po_number', 'supplier_id', 'order_date', 'status']);

        return response()->json(['data' => $orders->map(fn (PurchaseOrder $po) => [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'supplier' => $po->supplier?->name,
            'order_date' => $po->order_date?->toDateString(),
            'status' => $po->status,
        ])]);
    }

    /**
     * Items of a purchase order — label qty prefilled from received qty
     * (falling back to ordered qty), with the latest GRN batch/expiry
     * per product for the packing/expiry label fields.
     */
    public function purchaseItems(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $purchaseOrder->load(['items.product:id,name,sku,barcode,barcode_type,selling_price,tax_inclusive,brand_id', 'items.product.brand:id,name']);

        $latestGrnItems = \App\Models\POSbot\GoodsReceivedNoteItem::query()
            ->whereHas('goodsReceivedNote', fn ($q) => $q->where('purchase_order_id', $purchaseOrder->id))
            ->orderByDesc('id')
            ->get()
            ->keyBy('product_id');

        $items = $purchaseOrder->items->map(function ($item) use ($latestGrnItems) {
            $grn = $latestGrnItems->get($item->product_id);
            $qty = (float) $item->received_qty > 0 ? (float) $item->received_qty : (float) $item->ordered_qty;

            return [
                'product_id' => $item->product_id,
                'qty' => max(0, (int) round($qty)),
                'packing_date' => $grn?->mfg_date?->toDateString(),
                'expiry_date' => $grn?->expiry_date?->toDateString(),
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'sku' => $item->product->sku,
                    'barcode' => $item->product->barcode,
                    'barcode_type' => $item->product->barcode_type,
                    'selling_price' => $item->product->selling_price,
                    'tax_inclusive' => $item->product->tax_inclusive,
                    'brand' => $item->product->brand?->name,
                ] : null,
            ];
        })->filter(fn ($i) => $i['product'] !== null)->values();

        return response()->json(['data' => [
            'purchase' => ['id' => $purchaseOrder->id, 'po_number' => $purchaseOrder->po_number],
            'items' => $items,
        ]]);
    }

    /**
     * Items of a single GRN — label qty = quantity actually received,
     * batch/mfg/expiry straight off the receipt line.
     */
    public function grnItems(GoodsReceivedNote $grn): JsonResponse
    {
        $grn->load(['items.product:id,name,sku,barcode,barcode_type,selling_price,tax_inclusive,brand_id', 'items.product.brand:id,name']);

        $items = $grn->items->map(fn ($item) => [
            'product_id' => $item->product_id,
            'qty' => max(0, (int) round((float) $item->quantity_received)),
            'packing_date' => $item->mfg_date?->toDateString(),
            'expiry_date' => $item->expiry_date?->toDateString(),
            'product' => $item->product ? [
                'id' => $item->product->id,
                'name' => $item->product->name,
                'sku' => $item->product->sku,
                'barcode' => $item->product->barcode,
                'barcode_type' => $item->product->barcode_type,
                'selling_price' => $item->product->selling_price,
                'tax_inclusive' => $item->product->tax_inclusive,
                'brand' => $item->product->brand?->name,
            ] : null,
        ])->filter(fn ($i) => $i['product'] !== null)->values();

        return response()->json(['data' => [
            'grn' => ['id' => $grn->id, 'grn_number' => $grn->grn_number],
            'items' => $items,
        ]]);
    }
}
