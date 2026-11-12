<?php
/**
 * seed-docs-form-refs.php — reference/picker data for the docs demo company (id 2)
 * so the Create Product form shows populated selects and a live variant matrix.
 * Idempotent: skips rows whose (company_id, name) already exists.
 *
 *   php scripts/seed-docs-form-refs.php
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$CID = 2;
$now = now();

$ins = function (string $table, array $rows) use ($CID, $now) {
    $made = 0;
    foreach ($rows as $r) {
        $r['company_id'] = $CID;
        $exists = DB::table($table)->where('company_id', $CID)
            ->where('name', $r['name'])->exists();
        if ($exists) continue;
        DB::table($table)->insert($r + ['created_at' => $now, 'updated_at' => $now]);
        $made++;
    }
    echo "$table: +$made\n";
};

$ins('product_brands', [
    ['name' => 'MediLab Supplies', 'code' => 'MLAB', 'country' => 'US', 'is_active' => 1, 'sort_order' => 1],
    ['name' => 'PharmaCo Intl',   'code' => 'PHCO', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 2],
]);

$ins('product_units', [
    ['name' => 'Piece',  'short_name' => 'pc',  'code' => 'PC',  'conversion_factor' => 1,    'is_active' => 1, 'sort_order' => 1],
    ['name' => 'Box',    'short_name' => 'box', 'code' => 'BOX', 'conversion_factor' => 1,    'is_active' => 1, 'sort_order' => 2],
    ['name' => 'Bottle', 'short_name' => 'btl', 'code' => 'BTL', 'conversion_factor' => 1,    'is_active' => 1, 'sort_order' => 3],
]);

$ins('tax_rates', [
    ['name' => 'VAT Standard', 'rate' => 15.0, 'is_group' => 0, 'is_active' => 1],
    ['name' => 'VAT Reduced',  'rate' => 5.0,  'is_group' => 0, 'is_active' => 1],
]);

$ins('warranty_policies', [
    ['name' => 'Standard 12 Months', 'type' => 'manufacturer', 'duration_value' => 12, 'duration_unit' => 'months', 'pricing_type' => 'none', 'requires_serial' => 0, 'is_active' => 1, 'sort_order' => 1],
    ['name' => 'Extended 24 Months', 'type' => 'extended',     'duration_value' => 24, 'duration_unit' => 'months', 'pricing_type' => 'fixed', 'pricing_value' => 9.99, 'requires_serial' => 0, 'is_active' => 1, 'sort_order' => 2],
]);

// attributes + values (variant matrix needs ≥1 attribute with active values)
$attrs = [
    'Strength'  => ['250 mg', '500 mg'],
    'Pack Size' => ['10', '20'],
];
foreach ($attrs as $name => $values) {
    $aid = DB::table('product_attributes')->where('company_id', $CID)->where('name', $name)->value('id');
    if (!$aid) {
        $aid = DB::table('product_attributes')->insertGetId([
            'company_id' => $CID, 'name' => $name, 'label' => $name,
            'display_type' => 'buttons', 'is_active' => 1, 'sort_order' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        echo "product_attributes: +$name\n";
    }
    foreach ($values as $i => $v) {
        $exists = DB::table('product_attribute_values')
            ->where('product_attribute_id', $aid)->where('value', $v)->exists();
        if ($exists) continue;
        DB::table('product_attribute_values')->insert([
            'product_attribute_id' => $aid, 'company_id' => $CID,
            'value' => $v, 'code' => strtoupper(preg_replace('/\s+/', '', $v)),
            'sort_order' => $i, 'is_active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
echo "product_attribute_values: ok\nDONE\n";
