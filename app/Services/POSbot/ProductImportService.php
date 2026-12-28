<?php

namespace App\Services\POSbot;

use App\Imports\POSbot\ProductRowsImport;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductUnit;
use App\Support\NumberSequence;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\WarrantyPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Facades\Excel;

class ProductImportService
{
    /** Allowed v1 spreadsheet columns mapped to product attributes. */
    public const COLUMN_MAP = [
        'name', 'sku', 'barcode', 'type', 'category', 'brand', 'unit',
        'description', 'cost_price', 'retail_profit_percent', 'selling_price',
        'wholesale_profit_percent', 'wholesale_price', 'tax_class',
        'tax_inclusive', 'track_stock', 'reorder_level', 'reorder_quantity',
        'supplier', 'supplier_product_code', 'warranty_policy',
        'sellable_pos', 'sellable_online', 'fast_key', 'age_restriction',
        'is_active',
    ];

    public const TEMPLATE_HEADERS = [
        'name', 'sku', 'barcode', 'type', 'category', 'brand', 'unit',
        'description', 'cost_price', 'retail_profit_percent', 'selling_price',
        'wholesale_profit_percent', 'wholesale_price', 'tax_class',
        'tax_inclusive', 'track_stock', 'reorder_level', 'reorder_quantity',
        'supplier', 'supplier_product_code', 'warranty_policy',
        'sellable_pos', 'sellable_online', 'fast_key', 'age_restriction',
        'is_active',
    ];

    private const VALID_TYPES = ['physical', 'service', 'assembly', 'digital'];
    private const VALID_TAX_CLASSES = ['standard', 'zero_rated', 'exempt'];
    private const VALID_AGE_RESTRICTIONS = ['none', '18_plus', '21_plus', 'prescription'];
    private const MAX_IMPORT_ROWS = 5000;

    /**
     * Read rows from the uploaded spreadsheet file.
     */
    public function readRows(UploadedFile $file, bool $hasHeader = true): array
    {
        // Bomb screen before PhpSpreadsheet decompresses the container —
        // a 10MB zip can hide hundreds of MB of XML.
        \App\Support\ImportFileGuard::assertSafe($file);
        \App\Support\ImportFileGuard::hardenXmlParser();

        // Excel::toCollection returns a collection of sheets, each containing
        // rows as associative arrays (with numeric keys by default).
        $collection = Excel::toCollection(new ProductRowsImport(), $file);

        $sheetRows = $collection->first();

        if ($sheetRows === null || $sheetRows->isEmpty()) {
            return [];
        }

        // If the file has a header row, map the first row's values to the
        // template headers and use them as keys for the remaining rows.
        if ($hasHeader) {
            $headerRow = $sheetRows->first();
            $headers = array_values($headerRow->toArray());
            // Normalize header names to match our column map.
            $headers = array_map(fn ($h) => trim(strtolower((string) $h)), $headers);

            $dataRows = $sheetRows->slice(1)->values();
        } else {
            $headers = self::TEMPLATE_HEADERS;
            $dataRows = $sheetRows->values();
        }

        // Map each row's positional values to the header names.
        $rows = $dataRows
            ->map(function ($row) use ($headers) {
                $values = array_values($row->toArray());
                $mapped = [];
                foreach ($headers as $idx => $header) {
                    $value = $values[$idx] ?? '';
                    $mapped[$header] = $value === null ? '' : trim((string) $value);
                }
                return $mapped;
            })
            ->filter(function ($row) {
                return collect($row)->filter(fn ($v) => $v !== '')->isNotEmpty();
            })
            ->values()
            ->toArray();

        \App\Support\ImportFileGuard::assertRowLimit(count($rows));

        return $rows;
    }

    /**
     * Validate and persist rows. Create-only mode.
     */
    public function import(array $rows, bool $skipErrors = false, bool $dryRun = false): array
    {
        $companyId = Session::get('current_company_id');
        $userId = Auth::id();

        $summary = [
            'total_rows' => count($rows),
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
            'created_products' => [],
        ];

        if (empty($rows)) {
            return $summary;
        }

        // Resource ceiling — a 10 MB spreadsheet can hold hundreds of
        // thousands of rows; refuse oversized batches rather than let a
        // single request run a mass create.
        if (count($rows) > self::MAX_IMPORT_ROWS) {
            $summary['errors'][] = [
                'row' => 0,
                'sku' => '',
                'message' => __('Import exceeds the ') . self::MAX_IMPORT_ROWS . ' row limit — split the file and retry.',
            ];
            return $summary;
        }

        // Preload lookups for the current company once.
        $lookups = $this->loadLookups();

        // Taxonomy auto-create requires the matching catalog permission —
        // a products.import holder must not mint categories/brands/units
        // they could not create through the taxonomy endpoints.
        $user = Auth::user();
        $lookups['can_create_category'] = (bool) ($user?->hasPermission('product_categories.create'));
        $lookups['can_create_brand'] = (bool) ($user?->hasPermission('product_brands.create'));
        $lookups['can_create_unit'] = (bool) ($user?->hasPermission('product_units.create'));

        // Preload company default profit margins.
        $company = Company::find($companyId);
        $defaults = [
            'retail_profit_percent' => $company?->default_retail_profit_percent,
            'wholesale_profit_percent' => $company?->default_wholesale_profit_percent,
        ];

        // Preload existing SKUs in this company to detect duplicates in-file
        // and against the database.
        $providedSkus = collect($rows)
            ->pluck('sku')
            ->filter()
            ->map(fn ($s) => trim((string) $s))
            ->unique()
            ->values()
            ->all();

        // Provided PRD-#### SKUs reserve their numbers in the shared sequence
        // so auto-generated SKUs never collide with this batch.
        if (! $dryRun) {
            $maxProvidedSku = 0;
            foreach ($providedSkus as $providedSku) {
                if (preg_match('/^PRD-(\d+)$/i', $providedSku, $m)) {
                    $maxProvidedSku = max($maxProvidedSku, (int) $m[1]);
                }
            }
            if ($maxProvidedSku > 0) {
                NumberSequence::bumpForColumn(
                    "posbot.product.sku:{$companyId}",
                    (new Product)->getTable(),
                    'sku',
                    'PRD-',
                    ['company_id' => $companyId],
                    $maxProvidedSku
                );
            }
        }

        $existingSkus = [];
        if (!empty($providedSkus)) {
            $existingSkus = Product::withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereIn('sku', $providedSkus)
                ->pluck('sku')
                ->flip()
                ->all();
        }

        // Preload existing barcodes in this company — a duplicate barcode
        // lets one product's scan ring up another (price substitution).
        $providedBarcodes = collect($rows)
            ->pluck('barcode')
            ->filter()
            ->map(fn ($b) => trim((string) $b))
            ->unique()
            ->values()
            ->all();

        $existingBarcodes = [];
        if (!empty($providedBarcodes)) {
            $existingBarcodes = Product::withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereIn('barcode', $providedBarcodes)
                ->pluck('barcode')
                ->flip()
                ->all();
        }

        // Preload existing product names in this company to detect duplicates
        // in-file and against the database.
        $providedNames = collect($rows)
            ->pluck('name')
            ->filter()
            ->map(fn ($n) => trim((string) $n))
            ->unique()
            ->values()
            ->all();

        $existingNames = [];
        if (!empty($providedNames)) {
            $existingNames = Product::withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereIn('name', $providedNames)
                ->pluck('name')
                ->flip()
                ->all();
        }

        $seenSkusInBatch = [];
        $seenBarcodesInBatch = [];
        $seenNamesInBatch = [];
        $createdProducts = [];

        // All-or-nothing mode: with skip_errors off (the default) the whole
        // batch runs in one transaction — a failure at row 499 rolls back the
        // 498 products and any auto-created taxonomy already written, instead
        // of leaving a half-imported file with no way to undo it. With
        // skip_errors on, partial commit is the explicitly requested
        // semantics, so rows commit individually.
        $strictAtomic = !$skipErrors && !$dryRun;
        if ($strictAtomic) {
            DB::beginTransaction();
        }

        try {
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 1;

            $mapped = $this->mapRow($row, $lookups, $defaults, $dryRun);

            $errors = $this->validateMappedRow($mapped, $row);

            // Duplicate SKU checks (only when SKU is provided).
            $sku = trim((string) ($mapped['sku'] ?? ''));
            if ($sku !== '') {
                if (isset($existingSkus[$sku])) {
                    $errors[] = "SKU \"{$sku}\" already exists for the current company.";
                } elseif (isset($seenSkusInBatch[$sku])) {
                    $errors[] = "SKU \"{$sku}\" is duplicated within the import file.";
                }
            }

            // Duplicate barcode checks (only when barcode is provided).
            $barcode = trim((string) ($mapped['barcode'] ?? ''));
            if ($barcode !== '') {
                if (isset($existingBarcodes[$barcode])) {
                    $errors[] = "Barcode \"{$barcode}\" already exists for the current company.";
                } elseif (isset($seenBarcodesInBatch[$barcode])) {
                    $errors[] = "Barcode \"{$barcode}\" is duplicated within the import file.";
                }
            }

            // Duplicate product name checks.
            $name = trim((string) ($mapped['name'] ?? ''));
            if ($name !== '') {
                if (isset($existingNames[$name])) {
                    $errors[] = "Product \"{$name}\" already exists for the current company.";
                } elseif (isset($seenNamesInBatch[$name])) {
                    $errors[] = "Product \"{$name}\" is duplicated within the import file.";
                }
            }

            if (!empty($errors)) {
                $summary['failed']++;
                foreach ($errors as $message) {
                    $summary['errors'][] = [
                        'row' => $rowNumber,
                        'sku' => $sku,
                        'message' => $message,
                    ];
                }
                if (!$skipErrors) {
                    // Stop processing at the first failing row when not skipping.
                    break;
                }
                continue;
            }

            if ($dryRun) {
                $summary['created']++;
                $seenSkusInBatch[$sku] = true;
                if ($barcode !== '') {
                    $seenBarcodesInBatch[$barcode] = true;
                }
                $seenNamesInBatch[$name] = true;
                continue;
            }

            try {
                $created = DB::transaction(function () use ($mapped, $sku, $companyId) {
                    $payload = $mapped;
                    unset($payload['__errors']);
                    // Auto-generate SKU if blank.
                    if (empty($payload['sku'])) {
                        $payload['sku'] = $this->generateSku($companyId);
                    }

                    return Product::create($payload);
                });

                $seenSkusInBatch[$created->sku] = true;
                if (!empty($created->barcode)) {
                    $seenBarcodesInBatch[$created->barcode] = true;
                }
                $seenNamesInBatch[$created->name] = true;
                $summary['created']++;
                $createdProducts[] = [
                    'id' => $created->id,
                    'sku' => $created->sku,
                    'name' => $created->name,
                ];
            } catch (\Throwable $e) {
                // Log the real exception server-side — the client gets a
                // generic message, not raw SQL/exception text.
                Log::warning('Product import row failed', [
                    'row' => $rowNumber,
                    'sku' => $sku,
                    'exception' => $e->getMessage(),
                ]);
                $summary['failed']++;
                // A unique-index hit between the dupe pre-check and the
                // insert means a concurrent write took the SKU/barcode —
                // say so plainly instead of the generic failure message.
                $isUniqueViolation = $e instanceof QueryException
                    && (($e->errorInfo[0] ?? null) === '23000' || ($e->errorInfo[1] ?? null) === 1062);
                $summary['errors'][] = [
                    'row' => $rowNumber,
                    'sku' => $sku,
                    'message' => $isUniqueViolation
                        ? 'A product with this SKU or barcode already exists.'
                        : 'Failed to create product.',
                ];
                if (!$skipErrors) {
                    break;
                }
            }
        }
        } catch (\Throwable $e) {
            if ($strictAtomic) {
                DB::rollBack();
            }
            throw $e;
        }

        if ($strictAtomic) {
            if ($summary['failed'] > 0) {
                DB::rollBack();
                $summary['rolled_back'] = true;
                $summary['created'] = 0;
                $createdProducts = [];
            } else {
                DB::commit();
            }
        }

        $summary['created_products'] = $createdProducts;

        if (!$dryRun && $summary['created'] > 0) {
            $this->logAudit($summary, $userId, $companyId);
        }

        return $summary;
    }

    /**
     * Validate without persisting. Returns the same summary shape as import().
     */
    public function preview(array $rows): array
    {
        return $this->import($rows, skipErrors: true, dryRun: true);
    }

    /**
     * Map a raw spreadsheet row to a product payload with resolved lookup IDs.
     * Categories, brands, and units are auto-created when missing (except in
     * dry-run mode). The $lookups array is passed by reference so that newly
     * created records are available for subsequent rows in the same batch.
     */
    private function mapRow(array $row, array &$lookups, array $defaults = [], bool $dryRun = false): array
    {
        $mapped = [];

        // Direct text fields — trim and normalise blank values so the
        // unique indexes never see '' as a duplicate.
        foreach (['name', 'sku', 'barcode', 'type', 'description', 'tax_class', 'age_restriction', 'supplier_product_code'] as $field) {
            if (array_key_exists($field, $row)) {
                $mapped[$field] = trim((string) $row[$field]);
            }
        }

        if (($mapped['barcode'] ?? null) === '') {
            $mapped['barcode'] = null;
        }
        if (($mapped['sku'] ?? null) === '') {
            $mapped['sku'] = null;
        }

        // Numeric fields — apply company defaults when blank.
        foreach (['cost_price', 'retail_profit_percent', 'selling_price', 'wholesale_profit_percent', 'wholesale_price', 'reorder_level', 'reorder_quantity'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== '') {
                $mapped[$field] = $row[$field];
            } elseif (isset($defaults[$field]) && $defaults[$field] !== null) {
                $mapped[$field] = $defaults[$field];
            }
        }

        // Boolean fields. lot_batch_tracking and expiry_tracking default
        // to true so batch/expiry fields are active on the GRN page.
        foreach (['tax_inclusive', 'track_stock', 'sellable_pos', 'sellable_online', 'fast_key', 'is_active', 'lot_batch_tracking', 'expiry_tracking'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== '') {
                $mapped[$field] = $this->normalizeBoolean($row[$field]);
            }
        }
        $mapped['lot_batch_tracking'] = $mapped['lot_batch_tracking'] ?? true;
        $mapped['expiry_tracking'] = $mapped['expiry_tracking'] ?? true;

        // Lookup resolutions — categories, brands, and units are auto-created
        // when not found (except in dry-run/preview mode). Suppliers and
        // warranty policies must already exist.
        $companyId = Session::get('current_company_id');

        if (!empty($row['category'])) {
            $key = strtolower(trim((string) $row['category']));
            if (isset($lookups['categories'][$key])) {
                $mapped['category_id'] = $lookups['categories'][$key];
            } elseif (!empty($lookups['can_create_category'])) {
                if (!$dryRun) {
                    $category = ProductCategory::create([
                        'company_id' => $companyId,
                        'name' => trim((string) $row['category']),
                        'code' => strtoupper(str_replace(' ', '_', trim((string) $row['category']))),
                        'is_active' => true,
                    ]);
                    $lookups['categories'][$key] = $category->id;
                    $lookups['categories'][strtolower($category->code)] = $category->id;
                    $mapped['category_id'] = $category->id;
                }
            } else {
                $mapped['__errors'][] = 'Category "' . trim((string) $row['category']) . '" does not exist and cannot be auto-created without the product_categories.create permission.';
            }
        }
        if (!empty($row['brand'])) {
            $key = strtolower(trim((string) $row['brand']));
            if (isset($lookups['brands'][$key])) {
                $mapped['brand_id'] = $lookups['brands'][$key];
            } elseif (!empty($lookups['can_create_brand'])) {
                if (!$dryRun) {
                    $brand = ProductBrand::create([
                        'company_id' => $companyId,
                        'name' => trim((string) $row['brand']),
                        'code' => strtoupper(str_replace(' ', '_', trim((string) $row['brand']))),
                        'is_active' => true,
                    ]);
                    $lookups['brands'][$key] = $brand->id;
                    $lookups['brands'][strtolower($brand->code)] = $brand->id;
                    $mapped['brand_id'] = $brand->id;
                }
            } else {
                $mapped['__errors'][] = 'Brand "' . trim((string) $row['brand']) . '" does not exist and cannot be auto-created without the product_brands.create permission.';
            }
        }
        if (!empty($row['unit'])) {
            $key = strtolower(trim((string) $row['unit']));
            if (isset($lookups['units'][$key])) {
                $mapped['unit_id'] = $lookups['units'][$key];
            } elseif (!empty($lookups['can_create_unit'])) {
                if (!$dryRun) {
                    $unitName = trim((string) $row['unit']);
                    $unit = ProductUnit::create([
                        'company_id' => $companyId,
                        'name' => $unitName,
                        'short_name' => mb_substr($unitName, 0, 10),
                        'code' => strtoupper(str_replace(' ', '_', $unitName)),
                        'is_active' => true,
                    ]);
                    $lookups['units'][$key] = $unit->id;
                    $lookups['units'][strtolower($unit->short_name)] = $unit->id;
                    $lookups['units'][strtolower($unit->code)] = $unit->id;
                    $mapped['unit_id'] = $unit->id;
                }
            } else {
                $mapped['__errors'][] = 'Unit "' . trim((string) $row['unit']) . '" does not exist and cannot be auto-created without the product_units.create permission.';
            }
        }
        if (!empty($row['supplier'])) {
            $mapped['supplier_id'] = $lookups['suppliers'][strtolower($row['supplier'])] ?? null;
        }
        if (!empty($row['warranty_policy'])) {
            $mapped['warranty_policy_id'] = $lookups['warranties'][strtolower($row['warranty_policy'])] ?? null;
        }

        // Auto-calculate selling prices from cost + profit margin when not
        // explicitly provided. This mirrors the live calculation in the
        // product creation form.
        $costPrice = isset($mapped['cost_price']) && is_numeric($mapped['cost_price']) ? (float) $mapped['cost_price'] : null;
        $retailPct = isset($mapped['retail_profit_percent']) && is_numeric($mapped['retail_profit_percent']) ? (float) $mapped['retail_profit_percent'] : null;
        $wholesalePct = isset($mapped['wholesale_profit_percent']) && is_numeric($mapped['wholesale_profit_percent']) ? (float) $mapped['wholesale_profit_percent'] : null;

        if ($costPrice !== null && $retailPct !== null && empty($mapped['selling_price'])) {
            $mapped['selling_price'] = round($costPrice * (1 + $retailPct / 100), 4);
        }
        if ($costPrice !== null && $wholesalePct !== null && empty($mapped['wholesale_price'])) {
            $mapped['wholesale_price'] = round($costPrice * (1 + $wholesalePct / 100), 4);
        }

        return $mapped;
    }

    /**
     * Validate a mapped row and return a list of error messages.
     */
    private function validateMappedRow(array $mapped, array $rawRow): array
    {
        // Row-level failures surfaced by mapRow (e.g. a missing taxonomy
        // the importer lacks permission to auto-create).
        $errors = $mapped['__errors'] ?? [];

        $name = trim((string) ($mapped['name'] ?? ''));
        if ($name === '') {
            $errors[] = 'Product name is required.';
        } elseif (mb_strlen($name) > 255) {
            $errors[] = 'Product name may not be greater than 255 characters.';
        }

        $sku = trim((string) ($mapped['sku'] ?? ''));
        if ($sku !== '' && mb_strlen($sku) > 255) {
            $errors[] = 'SKU may not be greater than 255 characters.';
        }

        $barcode = trim((string) ($mapped['barcode'] ?? ''));
        if ($barcode !== '' && mb_strlen($barcode) > 255) {
            $errors[] = 'Barcode may not be greater than 255 characters.';
        }

        foreach (['description' => 5000, 'supplier_product_code' => 255] as $field => $maxLength) {
            $value = trim((string) ($mapped[$field] ?? ''));
            if ($value !== '' && mb_strlen($value) > $maxLength) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " may not be greater than {$maxLength} characters.";
            }
        }

        $type = trim((string) ($mapped['type'] ?? ''));
        if ($type !== '' && !in_array($type, self::VALID_TYPES, true)) {
            $errors[] = "Type must be one of: " . implode(', ', self::VALID_TYPES) . ".";
        }

        $taxClass = trim((string) ($mapped['tax_class'] ?? ''));
        if ($taxClass !== '' && !in_array($taxClass, self::VALID_TAX_CLASSES, true)) {
            $errors[] = "Tax class must be one of: " . implode(', ', self::VALID_TAX_CLASSES) . ".";
        }

        $ageRestriction = trim((string) ($mapped['age_restriction'] ?? ''));
        if ($ageRestriction !== '' && !in_array($ageRestriction, self::VALID_AGE_RESTRICTIONS, true)) {
            $errors[] = "Age restriction must be one of: " . implode(', ', self::VALID_AGE_RESTRICTIONS) . ".";
        }

        // Numeric checks.
        foreach (['cost_price', 'retail_profit_percent', 'selling_price', 'wholesale_profit_percent', 'wholesale_price', 'reorder_level', 'reorder_quantity'] as $field) {
            if (array_key_exists($field, $mapped) && $mapped[$field] !== '' && !is_numeric($mapped[$field])) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " must be a numeric value.";
            } elseif (array_key_exists($field, $mapped) && is_numeric($mapped[$field]) && (float) $mapped[$field] < 0) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " must be greater than or equal to 0.";
            }
        }

        // Lookup resolution failures (supplier and warranty_policy must
        // already exist; category, brand, and unit are auto-created).
        if (!empty($rawRow['supplier']) && !isset($mapped['supplier_id'])) {
            $errors[] = "Supplier \"{$rawRow['supplier']}\" was not found for the current company.";
        }
        if (!empty($rawRow['warranty_policy']) && !isset($mapped['warranty_policy_id'])) {
            $errors[] = "Warranty policy \"{$rawRow['warranty_policy']}\" was not found for the current company.";
        }

        return $errors;
    }

    /**
     * Preload all lookup tables for the current company, keyed by lowercased name.
     */
    private function loadLookups(): array
    {
        $companyId = Session::get('current_company_id');

        $categories = ProductCategory::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn ($c) => [strtolower($c->name) => $c->id, strtolower((string) $c->code) => $c->id])
            ->all();

        $brands = ProductBrand::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn ($b) => [strtolower($b->name) => $b->id, strtolower((string) $b->code) => $b->id])
            ->all();

        $units = ProductUnit::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'short_name', 'code'])
            ->mapWithKeys(fn ($u) => [
                strtolower($u->name) => $u->id,
                strtolower((string) $u->short_name) => $u->id,
                strtolower((string) $u->code) => $u->id,
            ])
            ->all();

        $suppliers = Supplier::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(fn ($s) => [strtolower($s->name) => $s->id, strtolower((string) $s->code) => $s->id])
            ->all();

        $warranties = WarrantyPolicy::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($w) => [
                strtolower($w->name) => $w->id,
                strtolower((string) $w->display_name) => $w->id,
            ])
            ->all();

        return [
            'categories' => $categories,
            'brands' => $brands,
            'units' => $units,
            'suppliers' => $suppliers,
            'warranties' => $warranties,
        ];
    }

    private function normalizeBoolean($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $lower = strtolower(trim((string) $value));
        if (in_array($lower, ['yes', 'true', '1', 'y', 't'], true)) {
            return true;
        }
        if (in_array($lower, ['no', 'false', '0', 'n', 'f'], true)) {
            return false;
        }
        return null;
    }

    /**
     * Generate the next sequential SKU for the current company.
     * Mirrors ProductController::generateSku().
     */
    private function generateSku(int $companyId): string
    {
        $next = NumberSequence::nextForColumn(
            "posbot.product.sku:{$companyId}",
            (new Product)->getTable(),
            'sku',
            'PRD-',
            ['company_id' => $companyId]
        );

        return 'PRD-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function logAudit(array $summary, ?int $userId, ?int $companyId): void
    {
        AuditLog::create([
            'company_id' => $companyId,
            'branch_id' => Session::get('current_branch_id'),
            'user_id' => $userId,
            'module' => 'product',
            'action' => 'bulk_import',
            'subject_type' => 'Product',
            'subject_id' => null,
            'subject_name' => 'Bulk Product Import',
            'description' => "Imported {$summary['created']} product(s); skipped {$summary['skipped']}; failed {$summary['failed']}.",
            'old_values' => null,
            'new_values' => [
                'created' => $summary['created'],
                'skipped' => $summary['skipped'],
                'failed' => $summary['failed'],
                'total_rows' => $summary['total_rows'],
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
