<?php

namespace Modules\Assistant\Support;

use App\Http\Controllers\POSbot\OpeningStockController;
use App\Http\Controllers\POSbot\ProductAttributeController;
use App\Http\Controllers\POSbot\ProductBrandController;
use App\Http\Controllers\POSbot\ProductCategoryController;
use App\Http\Controllers\POSbot\ProductController;
use App\Http\Controllers\POSbot\ProductUnitController;
use App\Http\Controllers\POSbot\TaxRateController;
use App\Http\Controllers\POSbot\WarrantyPolicyController;
use App\Models\POSbot\OpeningStockHeader;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductAttribute;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductUnit;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\TaxRate;
use App\Models\POSbot\WarrantyPolicy;
use Illuminate\Http\Request;

trait ProductAdminTools
{
    private const PRODUCT_ADMIN_TOOLS = [
        'list_products' => [
            'description' => 'The Products list page — every catalog row with SKU, prices, category, brand, unit, stock and status. Filters: search (name/SKU/barcode/brand/category), type physical|service|assembly|digital, category, brand, supplier, is_active true|false, plus page sorting. Use this before product writes or "which products do we have" questions.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'type' => ['type' => 'string', 'description' => 'physical | service | assembly | digital'],
                'category' => ['type' => 'string', 'description' => 'Category name'],
                'brand' => ['type' => 'string', 'description' => 'Brand name'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name'],
                'is_active' => ['type' => 'boolean'],
                'sort' => ['type' => 'string', 'description' => 'name | sku | price | stock | created'],
                'dir' => ['type' => 'string', 'description' => 'asc | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'products.view', 'handler' => 't_list_products',
        ],
        'get_product' => [
            'description' => 'The View Product page for one item — full detail card: SKU/barcode, prices and margins, tax setup, stock tracking flags, category/brand/unit/supplier/warranty, stock levels and variants. Identify by name, SKU or barcode.',
            'parameters' => ['product' => ['type' => 'string', 'required' => true, 'description' => 'Product name, SKU or barcode']],
            'permission' => 'products.view', 'handler' => 't_get_product',
        ],
        'update_product' => [
            'description' => 'Edit a product — the Edit Product page. Identify the product by name/SKU/barcode; pass only the fields to change: name, sku, barcode, type, cost_price, selling_price, wholesale_price, retail/wholesale profit percents, tax_class standard|zero_rated|exempt, tax_type inclusive|exclusive, tax_rate, category, brand, unit, supplier, track_stock, reorder_level, reorder_quantity, description, is_active. First call previews before→after and issues a confirm_token — a preview changes NOTHING. Requires products.edit.',
            'parameters' => [
                'product' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'sku' => ['type' => 'string'], 'barcode' => ['type' => 'string'],
                'type' => ['type' => 'string', 'description' => 'physical | service | assembly | digital'],
                'cost_price' => ['type' => 'number'], 'selling_price' => ['type' => 'number'],
                'wholesale_price' => ['type' => 'number'],
                'retail_profit_percent' => ['type' => 'number'], 'wholesale_profit_percent' => ['type' => 'number'],
                'tax_class' => ['type' => 'string'], 'tax_type' => ['type' => 'string'],
                'tax_rate' => ['type' => 'string', 'description' => 'Tax rate name'],
                'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'unit' => ['type' => 'string'], 'supplier' => ['type' => 'string'],
                'track_stock' => ['type' => 'boolean'],
                'reorder_level' => ['type' => 'number'], 'reorder_quantity' => ['type' => 'number'],
                'description' => ['type' => 'string'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'products.edit', 'handler' => 't_update_product',
        ],
        'list_product_brands' => [
            'description' => 'The Product Brands page — name, code, country, website, status and how many products use each brand. Optional search.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']],
            'permission' => 'product_brands.view', 'handler' => 't_list_product_brands',
        ],
        'update_product_brand' => [
            'description' => 'Edit a product brand — name, code, description, website, country, is_active. First call previews before→after and issues a confirm_token. Requires product_brands.edit.',
            'parameters' => [
                'brand' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'code' => ['type' => 'string'], 'description' => ['type' => 'string'],
                'website' => ['type' => 'string'], 'country' => ['type' => 'string'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_brands.edit', 'handler' => 't_update_product_brand',
        ],
        'delete_product_brand' => [
            'description' => 'Delete a product brand — refused while products still use it (the same usage-checked delete as the page). First call previews and issues a confirm_token. Requires product_brands.delete.',
            'parameters' => ['brand' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'product_brands.delete', 'handler' => 't_delete_product_brand',
        ],
        'list_product_categories' => [
            'description' => 'The Product Categories page — name, parent category, code, status and product counts. Optional search.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']],
            'permission' => 'product_categories.view', 'handler' => 't_list_product_categories',
        ],
        'update_product_category' => [
            'description' => 'Edit a product category — name, parent (category name), code, description, icon, color, is_active. First call previews and issues a confirm_token. Requires product_categories.edit.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'parent' => ['type' => 'string', 'description' => 'Parent category name — "none" makes it top-level'],
                'code' => ['type' => 'string'], 'description' => ['type' => 'string'],
                'icon' => ['type' => 'string'], 'color' => ['type' => 'string'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_categories.edit', 'handler' => 't_update_product_category',
        ],
        'delete_product_category' => [
            'description' => 'Delete a product category — refused while products or sub-categories still use it. First call previews and issues a confirm_token. Requires product_categories.delete.',
            'parameters' => ['category' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'product_categories.delete', 'handler' => 't_delete_product_category',
        ],
        'list_product_units' => [
            'description' => 'The Product Units page — name, short name, base unit + conversion (e.g. 1 Box = 12 Pieces), status, product counts.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']],
            'permission' => 'product_units.view', 'handler' => 't_list_product_units',
        ],
        'update_product_unit' => [
            'description' => 'Edit a product unit — name, short_name, code, base_unit + conversion_factor, description, is_active. First call previews and issues a confirm_token. Requires product_units.edit.',
            'parameters' => [
                'unit' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'short_name' => ['type' => 'string'], 'code' => ['type' => 'string'],
                'base_unit' => ['type' => 'string'], 'conversion_factor' => ['type' => 'number'],
                'description' => ['type' => 'string'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_units.edit', 'handler' => 't_update_product_unit',
        ],
        'delete_product_unit' => [
            'description' => 'Delete a product unit — refused while products still use it. First call previews and issues a confirm_token. Requires product_units.delete.',
            'parameters' => ['unit' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'product_units.delete', 'handler' => 't_delete_product_unit',
        ],
        'list_product_variations' => [
            'description' => 'The Product Variations page — every attribute (Size, Color…) with its values, display type, categories it applies to and status.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']],
            'permission' => 'product_variations.view', 'handler' => 't_list_product_variations',
        ],
        'update_product_variation' => [
            'description' => 'Edit a variation attribute — name, label, display_type buttons|swatches|dropdown|radio, values (list of value strings — new ones are added, existing kept), is_active. First call previews and issues a confirm_token. Requires product_variations.edit.',
            'parameters' => [
                'variation' => ['type' => 'string', 'required' => true, 'description' => 'Attribute name — e.g. "Size"'],
                'name' => ['type' => 'string'], 'label' => ['type' => 'string'],
                'display_type' => ['type' => 'string'],
                'values' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Value names — existing values with these names are kept, new ones added'],
                'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_variations.edit', 'handler' => 't_update_product_variation',
        ],
        'delete_product_variation' => [
            'description' => 'Delete a variation attribute and its values — refused while variant products use it. First call previews and issues a confirm_token. Requires product_variations.delete.',
            'parameters' => ['variation' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'product_variations.delete', 'handler' => 't_delete_product_variation',
        ],
        'list_warranties' => [
            'description' => 'The Warranty Policies page — name, type (manufacturer/store/extended), duration, coverage, price and status.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']],
            'permission' => 'product_warranties.view', 'handler' => 't_list_warranties',
        ],
        'create_warranty' => [
            'description' => 'Create a warranty policy — name + type (manufacturer|store|extended) + duration_value + duration_unit (days|months|years) required; optional display_name, coverage_scope list (parts_only/labor_only/full_replacement/accidental_damage), terms, pricing_type none|fixed|percentage + pricing_value, requires_serial, is_active. First call previews and issues a confirm_token. Requires product_warranties.create.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'required' => true, 'description' => 'manufacturer | store | extended'],
                'duration_value' => ['type' => 'integer', 'required' => true],
                'duration_unit' => ['type' => 'string', 'required' => true, 'description' => 'days | months | years'],
                'display_name' => ['type' => 'string'],
                'coverage_scope' => ['type' => 'array', 'items' => ['type' => 'string']],
                'terms' => ['type' => 'string'],
                'pricing_type' => ['type' => 'string'], 'pricing_value' => ['type' => 'number'],
                'requires_serial' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_warranties.create', 'handler' => 't_create_warranty',
        ],
        'update_warranty' => [
            'description' => 'Edit a warranty policy — same fields as create, pass only what changes. First call previews and issues a confirm_token. Requires product_warranties.edit.',
            'parameters' => [
                'warranty' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'display_name' => ['type' => 'string'],
                'type' => ['type' => 'string'], 'duration_value' => ['type' => 'integer'], 'duration_unit' => ['type' => 'string'],
                'coverage_scope' => ['type' => 'array', 'items' => ['type' => 'string']],
                'terms' => ['type' => 'string'],
                'pricing_type' => ['type' => 'string'], 'pricing_value' => ['type' => 'number'],
                'requires_serial' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'product_warranties.edit', 'handler' => 't_update_warranty',
        ],
        'delete_warranty' => [
            'description' => 'Delete a warranty policy — refused while products still reference it. First call previews and issues a confirm_token. Requires product_warranties.delete.',
            'parameters' => ['warranty' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'product_warranties.delete', 'handler' => 't_delete_warranty',
        ],
        'create_tax_rate' => [
            'description' => 'Create a tax rate — name + rate (0-100) required; optional is_group + components (rate names for a compound group), is_active. First call previews and issues a confirm_token. Requires tax_rates.create.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true, 'description' => 'e.g. "VAT 16%"'],
                'rate' => ['type' => 'number', 'required' => true],
                'is_group' => ['type' => 'boolean'],
                'components' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Component rate names when is_group'],
                'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'tax_rates.create', 'handler' => 't_create_tax_rate',
        ],
        'update_tax_rate' => [
            'description' => 'Edit a tax rate — name, rate, is_active, components for groups. First call previews and issues a confirm_token. Requires tax_rates.edit.',
            'parameters' => [
                'tax_rate' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'rate' => ['type' => 'number'],
                'components' => ['type' => 'array', 'items' => ['type' => 'string']],
                'is_active' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'tax_rates.edit', 'handler' => 't_update_tax_rate',
        ],
        'delete_tax_rate' => [
            'description' => 'Delete a tax rate — refused while products or group rates still use it. First call previews and issues a confirm_token. Requires tax_rates.delete.',
            'parameters' => ['tax_rate' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'tax_rates.delete', 'handler' => 't_delete_tax_rate',
        ],
        'list_opening_stock' => [
            'description' => 'The Opening Stock page — every entry header: reference, product, location, date, total, draft/posted status. Optional search/status filters.',
            'parameters' => ['search' => ['type' => 'string'], 'status' => ['type' => 'string', 'description' => 'draft | posted'], 'page' => ['type' => 'integer']],
            'permission' => 'products.opening_stock', 'handler' => 't_list_opening_stock',
        ],
        'get_opening_stock' => [
            'description' => 'One opening-stock entry by its reference — the batch lines (numbers, qty, unit cost, expiry) and who posted it.',
            'parameters' => ['opening_stock' => ['type' => 'string', 'required' => true, 'description' => 'Reference — e.g. OS-2026-0001 (see list_opening_stock)']],
            'permission' => 'products.opening_stock', 'handler' => 't_get_opening_stock',
        ],
        'create_opening_stock' => [
            'description' => 'Book opening stock for ONE product — the Opening Stock page\'s create form. product + items required; each item: quantity + unit_cost, optional batch_number, mfg_date, expiry_date (required when the product tracks expiry; expired stock needs receive_expired=true), notes. status draft (editable later) or posted (adds the stock NOW and locks the entry). First call previews totals and issues a confirm_token — a preview adds NO stock. Requires products.opening_stock.',
            'parameters' => [
                'product' => ['type' => 'string', 'required' => true],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true,
                    'description' => '[{"batch_number":"B1","quantity":50,"unit_cost":10.5,"expiry_date":"2027-01-01","mfg_date":"2025-06-01"}]'],
                'status' => ['type' => 'string', 'description' => 'draft | posted (default draft)'],
                'entry_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — defaults to your working branch'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'products.opening_stock', 'handler' => 't_create_opening_stock',
        ],
        'update_opening_stock' => [
            'description' => 'Edit a DRAFT opening-stock entry — entry_date, notes, status (draft→posted commits the stock), or replace items wholesale. Posted entries are locked — the controller refuses. First call previews and issues a confirm_token. Requires products.opening_stock.',
            'parameters' => [
                'opening_stock' => ['type' => 'string', 'required' => true],
                'entry_date' => ['type' => 'string'], 'notes' => ['type' => 'string'],
                'status' => ['type' => 'string', 'description' => 'draft | posted'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Replaces ALL lines when given'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'products.opening_stock', 'handler' => 't_update_opening_stock',
        ],
        'delete_opening_stock' => [
            'description' => 'Delete a DRAFT opening-stock entry (lands in the recycle bin). Posted entries are locked — reverse with a stock adjustment instead. First call previews and issues a confirm_token. Requires products.opening_stock.',
            'parameters' => ['opening_stock' => ['type' => 'string', 'required' => true], 'confirm_token' => ['type' => 'string']],
            'permission' => 'products.opening_stock', 'handler' => 't_delete_opening_stock',
        ],
        'get_products_guide' => [
            'description' => 'Complete product administration guide — the catalog CRUD, brands/categories/units/variations/warranties/tax-rates, opening stock (draft vs posted), SKU rules, variants, and which parts stay page-side (image upload, CSV import, barcode printing).',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_products_guide',
        ],
    ];

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    private function t_list_products(array $a, $user): array
    {
        [$ids, $miss] = $this->productFilterIds($a);
        if ($miss) {
            return ['summary' => 'Could not find: ' . implode(', ', $miss) . '.'];
        }
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'type' => $a['type'] ?? null,
            'is_active' => isset($a['is_active']) ? ($a['is_active'] ? 1 : 0) : null,
            'sort' => $a['sort'] ?? null, 'dir' => $a['dir'] ?? null,
            'page' => $a['page'] ?? null,
            'per_page' => min(max((int) ($a['per_page'] ?? 15), 1), 50),
        ] + $ids, fn ($v) => $v !== null);

        $res = $this->callSalesEndpoint(fn () => app(ProductController::class)
            ->index(Request::create('/api/products', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($p) => [
            'name' => ($p['name'] ?? '?') . (isset($p['sku']) ? " [{$p['sku']}]" : ''),
            'category' => $p['category']['name'] ?? null,
            'brand' => $p['brand']['name'] ?? null,
            'price' => isset($p['selling_price']) ? (float) $p['selling_price'] : null,
            'stock' => isset($p['stock_quantity']) ? (float) $p['stock_quantity'] : null,
            'status' => isset($p['is_active']) ? ($p['is_active'] ? 'Active' : 'Inactive') : null,
        ])->all();

        return [
            'summary' => ($body['total'] ?? count($rows)) . ' product(s)'
                . (! empty($params['search']) ? " matching '{$params['search']}'" : '') . '.',
            'table' => self::tbl(
                [$this->col('name', 'Product'), $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('price', 'Price', 'currency'), $this->col('stock', 'Stock', 'number'), $this->col('status', 'Status')],
                $rows
            ),
            'data' => ['total' => $body['total'] ?? count($rows)],
        ];
    }

    private function t_get_product(array $a, $user): array
    {
        $p = $this->resolveProduct(trim((string) ($a['product'] ?? '')));
        if (! $p instanceof Product) {
            return $this->docResolutionMiss($p, 'product', $a['product'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(ProductController::class)->show($p));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $fields = array_filter([
            'SKU' => $d['sku'] ?? null, 'Barcode' => $d['barcode'] ?? null,
            'Type' => isset($d['type']) ? $this->posLabel($d['type']) : null,
            'Category' => $d['category']['name'] ?? null, 'Brand' => $d['brand']['name'] ?? null,
            'Unit' => $d['unit']['name'] ?? null, 'Supplier' => $d['supplier']['name'] ?? null,
            'Warranty' => $d['warranty_policy']['name'] ?? $d['warrantyPolicy']['name'] ?? null,
            'Cost' => isset($d['cost_price']) ? (float) $d['cost_price'] : null,
            'Retail' => isset($d['selling_price']) ? (float) $d['selling_price'] : null,
            'Wholesale' => isset($d['wholesale_price']) ? (float) $d['wholesale_price'] : null,
            'Tax' => isset($d['tax_rate']['name']) ? $d['tax_rate']['name'] . ' (' . ($d['tax_type'] ?? 'exclusive') . ')' : null,
            'Tracks stock' => isset($d['track_stock']) ? ($d['track_stock'] ? 'yes' : 'no') : null,
            'Batches' => ! empty($d['lot_batch_tracking']) ? 'yes' : null,
            'Expiry' => ! empty($d['expiry_tracking']) ? 'yes' : null,
            'Serials' => ! empty($d['serial_tracking']) ? 'yes' : null,
            'Variants' => ! empty($d['has_variants']) ? 'yes' : null,
            'Reorder at' => isset($d['reorder_level']) ? (float) $d['reorder_level'] : null,
            'Status' => isset($d['is_active']) ? ($d['is_active'] ? 'Active' : 'Inactive') : null,
        ], fn ($v) => $v !== null);

        return [
            'summary' => "{$d['name']} [{$d['sku']}] — retail " . round((float) ($d['selling_price'] ?? 0), 2) . ' ' . $this->currency()
                . (isset($d['category']['name']) ? ", {$d['category']['name']}" : '') . '.',
            'data' => $fields + ['description' => $d['description'] ?? null],
            'action' => ['type' => 'navigate', 'key' => 'pos.products', 'label' => 'Open Products'],
        ];
    }

    private function t_update_product(array $a, $user): array
    {
        $p = $this->resolveProduct(trim((string) ($a['product'] ?? '')));
        if (! $p instanceof Product) {
            return $this->docResolutionMiss($p, 'product', $a['product'] ?? '');
        }

        $refs = [
            'category' => ['category_id', ProductCategory::class],
            'brand' => ['brand_id', ProductBrand::class],
            'unit' => ['unit_id', ProductUnit::class],
            'supplier' => ['supplier_id', Supplier::class],
            'tax_rate' => ['tax_rate_id', TaxRate::class],
        ];
        $ids = [];
        $missing = [];
        foreach ($refs as $param => [$column, $model]) {
            $ref = trim((string) ($a[$param] ?? ''));
            if ($ref === '') {
                continue;
            }
            $row = $model::query()->where('name', 'like', '%' . $ref . '%')->orderBy('id')->first();
            $row ? $ids[$column] = $row->id : $missing[] = "{$param} '{$ref}'";
        }
        if ($missing) {
            return ['summary' => 'Could not find: ' . implode(', ', $missing) . '. Nothing was changed.'];
        }

        $fields = array_filter([
            'name' => trim((string) ($a['name'] ?? '')) !== '' ? trim((string) $a['name']) : null,
            'sku' => $a['sku'] ?? null, 'barcode' => $a['barcode'] ?? null,
            'type' => in_array($a['type'] ?? '', ['physical', 'service', 'assembly', 'digital'], true) ? $a['type'] : null,
            'cost_price' => isset($a['cost_price']) ? (float) $a['cost_price'] : null,
            'selling_price' => isset($a['selling_price']) ? (float) $a['selling_price'] : null,
            'wholesale_price' => isset($a['wholesale_price']) ? (float) $a['wholesale_price'] : null,
            'retail_profit_percent' => isset($a['retail_profit_percent']) ? (float) $a['retail_profit_percent'] : null,
            'wholesale_profit_percent' => isset($a['wholesale_profit_percent']) ? (float) $a['wholesale_profit_percent'] : null,
            'tax_class' => in_array($a['tax_class'] ?? '', ['standard', 'zero_rated', 'exempt'], true) ? $a['tax_class'] : null,
            'tax_type' => in_array($a['tax_type'] ?? '', ['inclusive', 'exclusive'], true) ? $a['tax_type'] : null,
            'track_stock' => isset($a['track_stock']) ? (bool) $a['track_stock'] : null,
            'reorder_level' => isset($a['reorder_level']) ? (float) $a['reorder_level'] : null,
            'reorder_quantity' => isset($a['reorder_quantity']) ? (float) $a['reorder_quantity'] : null,
            'description' => $a['description'] ?? null,
            'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : null,
        ] + $ids, fn ($v) => $v !== null);

        if (! $fields) {
            return ['summary' => 'Tell me what to change — e.g. selling_price=20, or category="Antibiotics".'];
        }
        $payload = array_merge(['name' => $p->name], $fields);
        $changes = collect($fields)->map(fn ($v, $k) => "{$k}: {$p->$k} → " . (is_bool($v) ? ($v ? 'yes' : 'no') : $v))->implode('; ');

        return $this->catalogWrite($a, $user, 'update_product',
            "update product {$p->name} [{$p->sku}] — {$changes}",
            "/api/products/{$p->id}", 'PUT', $payload, $p, 'updated');
    }

    // ---------------------------------------------------------------
    // Catalog config — brands / categories / units / variations
    // ---------------------------------------------------------------

    private function t_list_product_brands(array $a, $user): array
    {
        return $this->catalogList($a, ProductBrandController::class, '/api/product-brands',
            fn ($r) => ['brand' => $r['name'], 'code' => $r['code'] ?? null, 'country' => $r['country'] ?? null,
                'products' => $r['products_count'] ?? null, 'status' => isset($r['is_active']) ? ($r['is_active'] ? 'Active' : 'Inactive') : null],
            'brand');
    }

    private function t_update_product_brand(array $a, $user): array
    {
        return $this->catalogUpdate($a, $user, 'update_product_brand', 'brand', ProductBrand::class, 'brand',
            ['name', 'code', 'description', 'website', 'country', 'is_active'], ['name']);
    }

    private function t_delete_product_brand(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_product_brand', 'brand', ProductBrand::class, 'brand');
    }

    private function t_list_product_categories(array $a, $user): array
    {
        return $this->catalogList($a, ProductCategoryController::class, '/api/product-categories',
            fn ($r) => ['category' => $r['name'], 'parent' => $r['parent']['name'] ?? null, 'code' => $r['code'] ?? null,
                'products' => $r['products_count'] ?? null, 'status' => isset($r['is_active']) ? ($r['is_active'] ? 'Active' : 'Inactive') : null],
            'category');
    }

    private function t_update_product_category(array $a, $user): array
    {
        $extra = [];
        if (($a['parent'] ?? null) !== null) {
            $ref = trim((string) $a['parent']);
            if (in_array(mb_strtolower($ref), ['none', 'null', 'top', ''], true)) {
                $extra['parent_id'] = null;
            } else {
                $parent = ProductCategory::query()->where('name', 'like', "%{$ref}%")->orderBy('id')->first();
                if (! $parent) {
                    return ['summary' => "No category matching '{$ref}' to use as parent — nothing was changed."];
                }
                $extra['parent_id'] = $parent->id;
            }
        }
        return $this->catalogUpdate(array_merge($a, $extra), $user, 'update_product_category', 'category', ProductCategory::class, 'category',
            ['name', 'code', 'description', 'icon', 'color', 'is_active', 'parent_id'], ['name']);
    }

    private function t_delete_product_category(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_product_category', 'category', ProductCategory::class, 'category');
    }

    private function t_list_product_units(array $a, $user): array
    {
        return $this->catalogList($a, ProductUnitController::class, '/api/product-units',
            fn ($r) => ['unit' => $r['name'], 'short' => $r['short_name'] ?? null,
                'conversion' => ! empty($r['base_unit']) ? '1 ' . $r['name'] . ' = ' . ($r['conversion_factor'] ?? '?') . ' ' . $r['base_unit'] : null,
                'status' => isset($r['is_active']) ? ($r['is_active'] ? 'Active' : 'Inactive') : null],
            'unit');
    }

    private function t_update_product_unit(array $a, $user): array
    {
        return $this->catalogUpdate($a, $user, 'update_product_unit', 'unit', ProductUnit::class, 'unit',
            ['name', 'short_name', 'code', 'base_unit', 'conversion_factor', 'description', 'is_active'], ['name', 'short_name']);
    }

    private function t_delete_product_unit(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_product_unit', 'unit', ProductUnit::class, 'unit');
    }

    private function t_list_product_variations(array $a, $user): array
    {
        return $this->catalogList($a, ProductAttributeController::class, '/api/product-attributes',
            fn ($r) => ['attribute' => $r['name'], 'label' => $r['label'] ?? null,
                'values' => isset($r['values']) ? collect($r['values'])->pluck('value')->implode(', ') : null,
                'display' => $r['display_type'] ?? null,
                'status' => isset($r['is_active']) ? ($r['is_active'] ? 'Active' : 'Inactive') : null],
            'variation attribute');
    }

    private function t_update_product_variation(array $a, $user): array
    {
        $attr = $this->resolveCatalogRow(ProductAttribute::class, trim((string) ($a['variation'] ?? '')));
        if (! $attr instanceof ProductAttribute) {
            return $this->catalogMiss($attr, 'variation attribute', $a['variation'] ?? '');
        }
        $payload = array_merge(
            ['name' => $attr->name, 'display_type' => $attr->display_type ?? 'dropdown'],
            array_filter([
                'name' => trim((string) ($a['name'] ?? '')) !== '' ? trim((string) $a['name']) : null,
                'label' => $a['label'] ?? null,
                'display_type' => in_array($a['display_type'] ?? '', ['buttons', 'swatches', 'dropdown', 'radio'], true) ? $a['display_type'] : null,
                'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : null,
            ], fn ($v) => $v !== null)
        );
        if (! empty($a['values']) && is_array($a['values'])) {
            // Echo existing value ids for names that already exist — the
            // controller deletes any value whose id isn't echoed, and
            // variants reference those ids.
            $existing = $attr->values()->get()->keyBy(fn ($v) => mb_strtolower($v->value));
            $payload['values'] = array_map(function ($v) use ($existing) {
                $hit = $existing->get(mb_strtolower((string) $v));
                return array_filter(['id' => $hit?->id, 'value' => (string) $v], fn ($x) => $x !== null);
            }, $a['values']);
        }
        return $this->catalogWrite($a, $user, 'update_product_variation',
            "update variation '{$attr->name}'" . (! empty($payload['values']) ? ' — values: ' . collect($payload['values'])->pluck('value')->implode(', ') : ''),
            sprintf('/api/product-attributes/%d', $attr->id), 'PUT', $payload, $attr, 'updated');
    }

    private function t_delete_product_variation(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_product_variation', 'variation attribute', ProductAttribute::class, 'variation');
    }

    // ---------------------------------------------------------------
    // Warranties + tax rates
    // ---------------------------------------------------------------

    private function t_list_warranties(array $a, $user): array
    {
        return $this->catalogList($a, WarrantyPolicyController::class, '/api/warranty-policies',
            fn ($r) => ['warranty' => $r['name'], 'type' => isset($r['type']) ? ucfirst($r['type']) : null,
                'duration' => isset($r['duration_value']) ? $r['duration_value'] . ' ' . ($r['duration_unit'] ?? '') : null,
                'products' => $r['products_count'] ?? null,
                'status' => isset($r['is_active']) ? ($r['is_active'] ? 'Active' : 'Inactive') : null],
            'warranty policy');
    }

    private function t_create_warranty(array $a, $user): array
    {
        $missing = collect(['name', 'type', 'duration_value', 'duration_unit'])->filter(fn ($f) => trim((string) ($a[$f] ?? '')) === '')->all();
        if ($missing) {
            return ['summary' => 'Missing ' . implode(', ', $missing) . ' — e.g. name="1 Year Manufacturer", type=manufacturer, duration_value=1, duration_unit=years.'];
        }
        $payload = $this->warrantyPayload($a, true);
        if (is_string($payload)) {
            return ['summary' => $payload];
        }
        return $this->catalogWrite($a, $user, 'create_warranty',
            "create warranty '{$payload['name']}' — {$payload['type']}, {$payload['duration_value']} {$payload['duration_unit']}",
            '/api/warranty-policies', 'POST', $payload, null, 'created');
    }

    private function t_update_warranty(array $a, $user): array
    {
        return $this->catalogUpdate($a, $user, 'update_warranty', 'warranty policy', WarrantyPolicy::class, 'warranty',
            [], [], fn ($rec, $args) => $this->warrantyPayload($args, false, $rec));
    }

    private function t_delete_warranty(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_warranty', 'warranty policy', WarrantyPolicy::class, 'warranty');
    }

    private function t_create_tax_rate(array $a, $user): array
    {
        if (trim((string) ($a['name'] ?? '')) === '' || ! isset($a['rate'])) {
            return ['summary' => 'Give me the rate name and percent — e.g. name="VAT 16%", rate=16.'];
        }
        $payload = ['name' => trim((string) $a['name']), 'rate' => (float) $a['rate'],
            'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : true];
        if (! empty($a['is_group'])) {
            [$ids, $err] = $this->taxComponentIds($a['components'] ?? []);
            if ($err) {
                return ['summary' => $err];
            }
            $payload['is_group'] = true;
            $payload['sub_tax_ids'] = $ids;
        }
        return $this->catalogWrite($a, $user, 'create_tax_rate',
            "create tax rate '{$payload['name']}' at {$payload['rate']}%" . (! empty($ids ?? []) ? ' (group of ' . count($ids) . ' rates)' : ''),
            '/api/tax-rates', 'POST', $payload, null, 'created');
    }

    private function t_update_tax_rate(array $a, $user): array
    {
        $rate = $this->resolveCatalogRow(TaxRate::class, trim((string) ($a['tax_rate'] ?? '')));
        if (! $rate instanceof TaxRate) {
            return $this->catalogMiss($rate, 'tax rate', $a['tax_rate'] ?? '');
        }
        $payload = array_filter([
            'name' => trim((string) ($a['name'] ?? '')) !== '' ? trim((string) $a['name']) : $rate->name,
            'rate' => isset($a['rate']) ? (float) $a['rate'] : (float) $rate->rate,
            'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : $rate->is_active,
            'is_group' => $rate->is_group,
        ], fn ($v) => $v !== null);
        if (! empty($a['components'])) {
            [$ids, $err] = $this->taxComponentIds($a['components']);
            if ($err) {
                return ['summary' => $err];
            }
            $payload['is_group'] = true;
            $payload['sub_tax_ids'] = $ids;
        }
        return $this->catalogWrite($a, $user, 'update_tax_rate',
            "update tax rate '{$rate->name}'",
            "/api/tax-rates/{$rate->id}", 'PUT', $payload, $rate, 'updated');
    }

    private function t_delete_tax_rate(array $a, $user): array
    {
        return $this->catalogDelete($a, $user, 'delete_tax_rate', 'tax rate', TaxRate::class, 'tax_rate');
    }

    // ---------------------------------------------------------------
    // Opening stock
    // ---------------------------------------------------------------

    private function t_list_opening_stock(array $a, $user): array
    {
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'status' => in_array($a['status'] ?? '', ['draft', 'posted'], true) ? $a['status'] : null,
            'page' => $a['page'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        $res = $this->callSalesEndpoint(fn () => app(OpeningStockController::class)
            ->index(Request::create('/api/opening-stock', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($r) => [
            'reference' => $r['reference_no'] ?? null,
            'product' => $r['product']['name'] ?? null,
            'branch' => $r['branch']['name'] ?? 'Head office',
            'date' => $r['entry_date'] ?? null,
            'total' => isset($r['total_amount']) ? (float) $r['total_amount'] : null,
            'status' => isset($r['status']) ? ucfirst($r['status']) : null,
        ])->all();
        return [
            'summary' => ($body['total'] ?? count($rows)) . ' opening-stock entr(ies).',
            'table' => self::tbl(
                [$this->col('reference', 'Reference'), $this->col('product', 'Product'), $this->col('branch', 'Location'),
                    $this->col('date', 'Date', 'date'), $this->col('total', 'Total cost', 'currency'), $this->col('status', 'Status')],
                $rows
            ),
            'data' => ['total' => $body['total'] ?? count($rows)],
        ];
    }

    private function t_get_opening_stock(array $a, $user): array
    {
        $h = $this->resolveOpeningStock(trim((string) ($a['opening_stock'] ?? '')));
        if (! $h instanceof OpeningStockHeader) {
            return $this->catalogMiss($h, 'opening-stock entry', $a['opening_stock'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(OpeningStockController::class)->show($h));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $rows = collect($d['items'] ?? [])->map(fn ($i) => [
            'batch' => $i['batch_number'] ?? '(auto)',
            'qty' => (float) ($i['quantity'] ?? 0),
            'cost' => (float) ($i['unit_cost'] ?? 0),
            'expiry' => $i['expiry_date'] ?? null,
        ])->all();
        return [
            'summary' => "{$d['reference_no']} — " . count($rows) . ' batch line(s) for ' . ($d['product']['name'] ?? '?')
                . ', ' . $this->posLabel($d['status'] ?? '') . ', total ' . round((float) ($d['total_amount'] ?? 0), 2) . ' ' . $this->currency() . '.',
            'table' => self::tbl(
                [$this->col('batch', 'Batch'), $this->col('qty', 'Qty', 'number'),
                    $this->col('cost', 'Unit cost', 'currency'), $this->col('expiry', 'Expiry', 'date')],
                $rows
            ),
        ];
    }

    private function t_create_opening_stock(array $a, $user): array
    {
        $product = $this->resolveProduct(trim((string) ($a['product'] ?? '')));
        if (! $product instanceof Product) {
            return $this->docResolutionMiss($product, 'product', $a['product'] ?? '');
        }
        $items = is_array($a['items'] ?? null) ? $a['items'] : [];
        if (! $items) {
            return ['summary' => 'Tell me the batches — items=[{"batch_number":"B1","quantity":50,"unit_cost":10}].'];
        }
        $lines = [];
        $total = 0.0;
        foreach ($items as $i => $it) {
            $qty = (float) ($it['quantity'] ?? 0);
            if ($qty <= 0 || ! isset($it['unit_cost'])) {
                return ['summary' => 'Line ' . ($i + 1) . ' needs quantity and unit_cost.'];
            }
            $lines[] = array_filter([
                'batch_number' => $it['batch_number'] ?? null,
                'mfg_date' => $it['mfg_date'] ?? null,
                'expiry_date' => $it['expiry_date'] ?? null,
                'quantity' => $qty,
                'unit_cost' => (float) $it['unit_cost'],
                'notes' => $it['notes'] ?? null,
                'receive_expired' => ! empty($it['receive_expired']) ? true : null,
            ], fn ($v) => $v !== null);
            $total += $qty * (float) $it['unit_cost'];
        }
        $status = strtolower(trim((string) ($a['status'] ?? 'draft'))) === 'posted' ? 'posted' : 'draft';

        $branchId = null;
        if ($ref = trim((string) ($a['branch'] ?? ''))) {
            $b = \App\Models\Branch::query()->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))->first();
            if (! $b) {
                return ['summary' => "No branch matching '{$ref}'."];
            }
            $branchId = $b->id;
        }

        $payload = array_filter([
            'client_request_id' => $a['client_request_id'] ?? null,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'entry_date' => trim((string) ($a['entry_date'] ?? '')) !== '' ? trim((string) $a['entry_date']) : today()->toDateString(),
            'notes' => $a['notes'] ?? null,
            'status' => $status,
            'items' => $lines,
        ], fn ($v) => $v !== null);

        return $this->catalogWrite($a, $user, 'create_opening_stock',
            ($status === 'posted' ? 'POST' : 'save draft') . " opening stock for {$product->name} — " . count($lines)
                . ' batch(es), ' . collect($lines)->sum('quantity') . ' unit(s), total cost ' . round($total, 2) . ' ' . $this->currency()
                . ($status === 'posted' ? ' — posting adds the stock immediately and locks the entry' : ' — drafts add NO stock'),
            '/api/opening-stock', 'POST', $payload, null, 'created');
    }

    private function t_update_opening_stock(array $a, $user): array
    {
        $h = $this->resolveOpeningStock(trim((string) ($a['opening_stock'] ?? '')));
        if (! $h instanceof OpeningStockHeader) {
            return $this->catalogMiss($h, 'opening-stock entry', $a['opening_stock'] ?? '');
        }
        if ($h->status !== 'draft') {
            return ['summary' => "{$h->reference_no} is posted — entries that already added stock can't be edited. Reverse it with a stock adjustment instead."];
        }
        $payload = array_filter([
            'entry_date' => trim((string) ($a['entry_date'] ?? '')) !== '' ? trim((string) $a['entry_date']) : $h->entry_date?->toDateString(),
            'notes' => $a['notes'] ?? $h->notes,
            'status' => in_array($a['status'] ?? '', ['draft', 'posted'], true) ? $a['status'] : 'draft',
        ], fn ($v) => $v !== null);
        if (! empty($a['items']) && is_array($a['items'])) {
            $payload['items'] = array_map(fn ($it) => array_filter([
                'batch_number' => $it['batch_number'] ?? null,
                'mfg_date' => $it['mfg_date'] ?? null,
                'expiry_date' => $it['expiry_date'] ?? null,
                'quantity' => (float) ($it['quantity'] ?? 0),
                'unit_cost' => (float) ($it['unit_cost'] ?? 0),
                'notes' => $it['notes'] ?? null,
            ], fn ($v) => $v !== null), $a['items']);
        } else {
            $payload['items'] = $h->items->map(fn ($i) => array_filter([
                'batch_number' => $i->batch_number, 'mfg_date' => $i->mfg_date?->toDateString(),
                'expiry_date' => $i->expiry_date?->toDateString(), 'quantity' => (float) $i->quantity,
                'unit_cost' => (float) $i->unit_cost, 'notes' => $i->notes,
            ], fn ($v) => $v !== null))->all();
        }
        return $this->catalogWrite($a, $user, 'update_opening_stock',
            "update {$h->reference_no} (draft)" . (($payload['status'] ?? '') === 'posted' ? ' — posting commits the stock and locks it' : ''),
            "/api/opening-stock/{$h->id}", 'PUT', $payload, $h, 'updated');
    }

    private function t_delete_opening_stock(array $a, $user): array
    {
        $h = $this->resolveOpeningStock(trim((string) ($a['opening_stock'] ?? '')));
        if (! $h instanceof OpeningStockHeader) {
            return $this->catalogMiss($h, 'opening-stock entry', $a['opening_stock'] ?? '');
        }
        if ($h->status !== 'draft') {
            return ['summary' => "{$h->reference_no} is posted — it can't be deleted. Reverse the stock with a stock adjustment instead."];
        }
        return $this->catalogWrite($a, $user, 'delete_opening_stock',
            "delete draft {$h->reference_no} — it lands in the recycle bin",
            "/api/opening-stock/{$h->id}", 'DELETE', [], $h, 'deleted');
    }

    private function t_get_products_guide(array $a, $user): array
    {
        return array_filter(['summary' => 'Product administration — catalog, config and opening stock.', 'title' => 'Product Admin — complete guide', 'steps' => [
            'CATALOG: list_products (the Products page — search, type/category/brand/supplier/status filters, sort, page); get_product (the full view card); create_product (name + everything else optional); update_product (pass only what changes); delete_product (to the recycle bin).',
            'EVERY WRITE previews first — nothing is created, changed or deleted until you show the summary and the user says yes (confirm_token).',
            'CONFIG PAGES are fully covered: brands, categories (incl. parent/sub-category), units (incl. pack conversions), variations/attributes (incl. value lists), warranties, tax rates (incl. compound groups). Deletes refuse while products still use the record — same usage-checked delete as the page.',
            'OPENING STOCK: create_opening_stock books one product\'s starting batches — status=draft keeps it editable with NO stock added; status=posted adds the stock and locks the entry. Drafts can be edited or deleted (to the bin); posted entries reverse via a stock adjustment. Expiry-tracked products need expiry dates; expired lots need receive_expired=true.',
            'SCOPE: everything resolves inside your company; records land at your working branch — restricted users can only write where they are assigned.',
            'PAGE-SIDE ONLY: image upload (files), CSV product import and barcode label printing — those stay on the page.',
            'AUDIT: every create/edit/delete is audited — record_history on the product name or reference replays it.',
        ], 'action' => $user->hasPermission('products.view') ? ['type' => 'navigate', 'key' => 'pos.products', 'label' => 'Products'] : null], fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------
    // Shared machinery
    // ---------------------------------------------------------------

    /** Preview → confirm → controller replay for catalog writes. */
    private function catalogWrite(array $a, $user, string $tool, string $previewText, string $uri, string $method, array $payload, $record, string $verb): array
    {
        $scope = 'padmin:' . md5($tool . json_encode($payload) . ($record?->updated_at ?? '') . $user->id);
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — nothing changed yet: ' . $previewText
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $req = Request::create($uri, $method, $payload);
        $res = $this->callSalesEndpoint(function () use ($uri, $method, $req, $record) {
            [$ctrl, $rec] = match (true) {
                str_contains($uri, '/api/product-brands') => [ProductBrandController::class, $record],
                str_contains($uri, '/api/product-categories') => [ProductCategoryController::class, $record],
                str_contains($uri, '/api/product-units') => [ProductUnitController::class, $record],
                str_contains($uri, '/api/product-attributes') => [ProductAttributeController::class, $record],
                str_contains($uri, '/api/warranty-policies') => [WarrantyPolicyController::class, $record],
                str_contains($uri, '/api/tax-rates') => [TaxRateController::class, $record],
                str_contains($uri, '/api/opening-stock') => [OpeningStockController::class, $record],
                default => [ProductController::class, $record],
            };
            return $method === 'DELETE'
                ? app($ctrl)->destroy($rec)
                : ($rec ? app($ctrl)->update($req, $rec) : app($ctrl)->store($req));
        });
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        return ['summary' => ($body['message'] ?? "Record {$verb}.")];
    }

    /** Paginated list replay for the small catalog pages. */
    private function catalogList(array $a, string $ctrl, string $uri, callable $row, string $what): array
    {
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'page' => $a['page'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        $res = $this->callSalesEndpoint(fn () => app($ctrl)->index(Request::create($uri, 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map($row)->all();
        return [
            'summary' => ($body['total'] ?? count($rows)) . " {$what}(s).",
            'table' => self::tbl(
                collect($rows)->isNotEmpty() ? array_map(fn ($k) => $this->col($k, ucwords(str_replace('_', ' ', $k))), array_keys($rows[0])) : [$this->col('name', 'Name')],
                $rows
            ),
            'data' => ['total' => $body['total'] ?? count($rows)],
        ];
    }

    /** Resolve → merge whitelist fields (required fields fall back to existing) → write. */
    private function catalogUpdate(array $a, $user, string $tool, string $what, string $model, string $refParam, array $fields, array $required, ?callable $payloadFn = null): array
    {
        $ref = trim((string) ($a[$refParam] ?? ''));
        $rec = $this->resolveCatalogRow($model, $ref);
        if (! $rec instanceof $model) {
            return $this->catalogMiss($rec, $what, $ref);
        }
        $payload = $payloadFn
            ? $payloadFn($rec, $a)
            : array_filter(
                array_merge(
                    collect($required)->mapWithKeys(fn ($f) => [$f => $rec->$f])->all(),
                    collect($fields)->mapWithKeys(fn ($f) => array_key_exists($f, $a) && $a[$f] !== null ? [$f => $a[$f]] : [])->all()
                ),
                fn ($v) => $v !== null
            );
        if (is_string($payload)) {
            return ['summary' => $payload];
        }
        $label = $rec->name ?? "#{$rec->id}";
        return $this->catalogWrite($a, $user, $tool, "update {$what} '{$label}'",
            $this->catalogUri($rec, $model), 'PUT', $payload, $rec, 'updated');
    }

    private function catalogDelete(array $a, $user, string $tool, string $what, string $model, string $refParam): array
    {
        $ref = trim((string) ($a[$refParam] ?? ''));
        $rec = $this->resolveCatalogRow($model, $ref);
        if (! $rec instanceof $model) {
            return $this->catalogMiss($rec, $what, $ref);
        }
        $label = $rec->name ?? "#{$rec->id}";
        return $this->catalogWrite($a, $user, $tool, "delete {$what} '{$label}'",
            $this->catalogUri($rec, $model), 'DELETE', [], $rec, 'deleted');
    }

    private function catalogUri($rec, string $model): string
    {
        $base = [
            Product::class => '/api/products',
            ProductBrand::class => '/api/product-brands',
            ProductCategory::class => '/api/product-categories',
            ProductUnit::class => '/api/product-units',
            ProductAttribute::class => '/api/product-attributes',
            WarrantyPolicy::class => '/api/warranty-policies',
            TaxRate::class => '/api/tax-rates',
            OpeningStockHeader::class => '/api/opening-stock',
        ][$model];
        return "{$base}/{$rec->id}";
    }

    private function resolveCatalogRow(string $model, string $ref)
    {
        if ($ref === '') {
            return null;
        }
        if (is_numeric($ref)) {
            return $model::query()->find((int) $ref);
        }
        $exact = $model::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = $model::query()->where('name', 'like', "%{$ref}%")->orderBy('id')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function catalogMiss($hit, string $what, $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several {$what}s match '{$ref}' — which one? " . $hit->map(fn ($x) => $x->name ?? "#{$x->id}")->implode(', ')];
        }
        return ['summary' => "No {$what} matching '{$ref}' in your company — check the list first."];
    }

    private function resolveOpeningStock(string $ref)
    {
        if ($ref === '') {
            return null;
        }
        if (is_numeric($ref)) {
            return OpeningStockHeader::query()->find((int) $ref);
        }
        $exact = OpeningStockHeader::query()->whereRaw('LOWER(reference_no) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = OpeningStockHeader::query()->where('reference_no', 'like', "%{$ref}%")->orderByDesc('id')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function productFilterIds(array $a): array
    {
        $ids = [];
        $miss = [];
        foreach (['category' => ['category_id', ProductCategory::class], 'brand' => ['brand_id', ProductBrand::class], 'supplier' => ['supplier_id', Supplier::class]] as $param => [$col, $model]) {
            $ref = trim((string) ($a[$param] ?? ''));
            if ($ref === '') {
                continue;
            }
            $row = $model::query()->where('name', 'like', "%{$ref}%")->orderBy('id')->first();
            $row ? $ids[$col] = $row->id : $miss[] = "{$param} '{$ref}'";
        }
        return [$ids, $miss];
    }

    private function warrantyPayload(array $a, bool $create, ?WarrantyPolicy $existing = null)
    {
        $type = strtolower(trim((string) ($a['type'] ?? $existing?->type ?? '')));
        $unit = strtolower(trim((string) ($a['duration_unit'] ?? $existing?->duration_unit ?? '')));
        if (! in_array($type, ['manufacturer', 'store', 'extended'], true)) {
            return "type must be manufacturer, store or extended.";
        }
        if (! in_array($unit, ['days', 'months', 'years'], true)) {
            return "duration_unit must be days, months or years.";
        }
        return array_filter([
            'name' => trim((string) ($a['name'] ?? $existing?->name ?? '')),
            'display_name' => $a['display_name'] ?? $existing?->display_name,
            'type' => $type,
            'duration_value' => (int) ($a['duration_value'] ?? $existing?->duration_value ?? 0),
            'duration_unit' => $unit,
            'coverage_scope' => ! empty($a['coverage_scope']) && is_array($a['coverage_scope']) ? array_values($a['coverage_scope']) : null,
            'terms' => $a['terms'] ?? $existing?->terms,
            'pricing_type' => in_array($a['pricing_type'] ?? '', ['none', 'fixed', 'percentage'], true) ? $a['pricing_type'] : null,
            'pricing_value' => isset($a['pricing_value']) ? (float) $a['pricing_value'] : null,
            'requires_serial' => isset($a['requires_serial']) ? (bool) $a['requires_serial'] : ($existing?->requires_serial ?? null),
            'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : ($existing?->is_active ?? null),
        ], fn ($v) => $v !== null);
    }

    private function taxComponentIds($refs): array
    {
        $refs = is_array($refs) ? $refs : [];
        $ids = [];
        foreach ($refs as $ref) {
            $t = $this->resolveCatalogRow(TaxRate::class, trim((string) $ref));
            if (! $t instanceof TaxRate) {
                return [null, "No tax rate matching '{$ref}' for the group."];
            }
            $ids[] = $t->id;
        }
        if (! $ids) {
            return [null, 'A tax group needs at least one component rate name.'];
        }
        return [$ids, null];
    }
}
