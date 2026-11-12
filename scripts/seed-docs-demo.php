<?php

/**
 * Seeds a self-contained DEMO company used for documentation screenshots.
 *
 * Run:  php scripts/seed-docs-demo.php
 * Out:  creates company "Demo Pharmacy Ltd", a demo admin user, suppliers,
 *       customers and products — then writes scripts/.docs-demo.json with
 *       the IDs the screenshot script needs to post transactions through
 *       the real HTTP API.
 *
 * Everything lives inside its own company so real tenant data is untouched;
 * delete the company to remove every row.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Company;
use App\Models\User;
use App\Models\POSbot\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$demoEmail = 'docs.demo@sehacore.test';
$demoPassword = 'DocsDemo!2026';

// ── Company ────────────────────────────────────────────────────────────
$company = Company::firstOrCreate(
    ['name' => 'Demo Pharmacy Ltd'],
    [
        'email' => 'demo@demopharmacy.test',
        'phone' => '+211 900 000 001',
        'address' => 'Hai Cinema Road',
        'city' => 'Juba',
        'country' => 'South Sudan',
        'default_currency_code' => 'SSP',
        'default_currency_precision' => 2,
        'timezone' => 'Africa/Juba',
        'date_format' => 'd/m/Y',
        'default_pagination' => 25,
        'is_active' => true,
    ]
);
echo "company #{$company->id} {$company->name}\n";

// ── Demo user (admin of the demo company only) ──────────────────────────
$user = User::firstOrCreate(
    ['email' => $demoEmail],
    [
        'name' => 'Demo Admin',
        'username' => 'docs.demo',
        'role' => 'admin',
        'status' => 'active',
        'is_superadmin' => false,
        'email_verified_at' => now(),
        'email_verification_required' => false,
        'force_password_change' => false,
        'password' => Hash::make($demoPassword),
    ]
);
$user->forceFill([
    'password' => Hash::make($demoPassword),
    'force_password_change' => false,
    'status' => 'active',
    'email_verified_at' => $user->email_verified_at ?? now(),
])->save();

DB::table('company_user')->updateOrInsert(
    ['company_id' => $company->id, 'user_id' => $user->id],
    ['created_at' => now(), 'updated_at' => now()]
);
echo "user #{$user->id} {$user->email}\n";

// ── Suppliers ───────────────────────────────────────────────────────────
$supplierNames = [
    'Juba Medical Supplies',
    'Equator Pharma Distributors',
    'Nile Health Wholesale',
    'MediLine Imports',
    'PanAfrica Generics Ltd',
];
$suppliers = [];
foreach ($supplierNames as $i => $name) {
    $code = 'SU-' . str_pad($i + 1, 4, '0', STR_PAD_LEFT);
    DB::table('suppliers')->updateOrInsert(
        ['company_id' => $company->id, 'code' => $code],
        [
            'name' => $name,
            'type' => 'business',
            'email' => Str::slug($name, '') . '@supplier.test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );
    $suppliers[] = DB::table('suppliers')->where('company_id', $company->id)->where('code', $code)->value('id');
}
echo 'suppliers: ' . count($suppliers) . "\n";

// ── Customers ───────────────────────────────────────────────────────────
$customerNames = [
    'City Pharmacy',
    'Hilltop Clinic',
    'Riverside Drugstore',
    'Unity Medical Center',
    'Grace Chemist',
    'Peak Wellness Shop',
    'CarePlus Pharmacy',
];
$customers = [];
foreach ($customerNames as $i => $name) {
    $code = 'CU-' . str_pad($i + 100, 4, '0', STR_PAD_LEFT);
    DB::table('customers')->updateOrInsert(
        ['company_id' => $company->id, 'code' => $code],
        [
            'name' => $name,
            'type' => 'business',
            'is_active' => true,
            'credit_limit' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );
    $customers[] = DB::table('customers')->where('company_id', $company->id)->where('code', $code)->value('id');
}
echo 'customers: ' . count($customers) . "\n";

// ── Categories ──────────────────────────────────────────────────────────
$categoryIds = [];
foreach (['Pain Relief', 'Antibiotics', 'Cold & Flu', 'Wellness', 'Medical Supplies'] as $i => $name) {
    DB::table('product_categories')->updateOrInsert(
        ['company_id' => $company->id, 'slug' => Str::slug($name)],
        [
            'name' => $name,
            'is_active' => true,
            'sort_order' => $i,
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );
    $categoryIds[$name] = DB::table('product_categories')
        ->where('company_id', $company->id)->where('slug', Str::slug($name))->value('id');
}

// ── Products ────────────────────────────────────────────────────────────
// name, sku, cost, retail, reorder_level, category — expiry days are set
// per-GRN batch by the transaction script.
$productDefs = [
    ['Paracetamol 500mg (100 tabs)', 'PCM-500', 2.50, 4.00, 30, 'Pain Relief'],
    ['Ibuprofen 400mg (100 tabs)', 'IBU-400', 3.00, 5.00, 25, 'Pain Relief'],
    ['Amoxicillin 250mg (100 caps)', 'AMX-250', 8.00, 12.50, 20, 'Antibiotics'],
    ['Cough Syrup 100ml', 'CS-100', 3.20, 5.50, 15, 'Cold & Flu'],
    ['ORS Sachets (50 pack)', 'ORS-50', 4.00, 6.00, 20, 'Wellness'],
    ['Vitamin C 1000mg (20 tabs)', 'VTC-1000', 5.50, 9.00, 15, 'Wellness'],
    ['Multivitamin Tablets (30)', 'MVT-30', 7.50, 12.00, 12, 'Wellness'],
    ['Antiseptic Solution 500ml', 'ANT-500', 6.00, 9.50, 10, 'Medical Supplies'],
    ['Insulin Pen 100IU/ml', 'INS-100', 18.00, 28.00, 8, 'Medical Supplies'],
    ['Face Masks (box of 50)', 'FM-50', 5.00, 8.00, 15, 'Medical Supplies'],
];
$products = [];
foreach ($productDefs as [$name, $sku, $cost, $price, $reorder, $cat]) {
    $products[$sku] = Product::updateOrCreate(
        ['company_id' => $company->id, 'sku' => $sku],
        [
            'name' => $name,
            'type' => 'physical',
            'category_id' => $categoryIds[$cat] ?? null,
            'cost_price' => $cost,
            'selling_price' => $price,
            'wholesale_price' => round($price * 0.85, 2),
            'track_stock' => true,
            'lot_batch_tracking' => true,
            'expiry_tracking' => true,
            'reorder_level' => $reorder,
            'reorder_quantity' => $reorder * 2,
            'tax_type' => 'exclusive',
            'tax_rate_id' => null,
            'sellable_pos' => true,
            'sellable_online' => false,
            'is_active' => true,
        ]
    )->id;
}
echo 'products: ' . count($products) . "\n";

// ── Manifest for the transaction/screenshot script ──────────────────────
$productManifest = [];
foreach ($productDefs as [$name, $sku, $cost, $price, $reorder, $cat]) {
    $productManifest[$sku] = [
        'id' => $products[$sku],
        'name' => $name,
        'cost' => $cost,
        'price' => $price,
        'reorder_level' => $reorder,
    ];
}
file_put_contents(__DIR__ . '/.docs-demo.json', json_encode([
    'company_id' => $company->id,
    'user' => ['email' => $demoEmail, 'password' => $demoPassword],
    'supplier_ids' => $suppliers,
    'customer_ids' => $customers,
    'products' => $productManifest,
], JSON_PRETTY_PRINT));

echo "manifest written to scripts/.docs-demo.json\n";
echo "DONE — log in as {$demoEmail} to view the demo company.\n";
