<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\User;
use App\Support\NumberSequence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Module-owned lookups — these run under repair.permission codes so the
 * module never depends on the caller holding core customers/products
 * permissions, and they bypass the api/* CheckPermission map entirely.
 */
class LookupController extends Controller
{
    public function customers(Request $request): JsonResponse
    {
        $search = trim((string) $request->get('search', ''));
        $payload = Cache::remember('lookup:repair-customers:v2:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            // The scoped result depends on the caller's accessible-branch
            // union — key on it or a restricted user gets a company-level
            // user's all-branches cache entry.
            'branches' => \App\Support\BranchScope::accessibleIds(),
            'search' => $search,
        ])), now()->addSeconds(60), function () use ($search) {
            $query = Customer::query()->where('is_active', true)->orderBy('name');

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            }

            return [
                'data' => $query->limit(20)->get(['id', 'name', 'code', 'phone', 'email']),
            ];
        });

        return response()->json($payload);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        $companyId = session('current_company_id');
        $customer = Customer::create($validated + [
            'code' => 'CUST-'.str_pad((string) NumberSequence::nextForColumn(
                'repair.customer.code:'.($companyId ? 'c'.$companyId.':' : ''),
                (new Customer)->getTable(),
                'code',
                'CUST-',
                $companyId ? ['company_id' => $companyId] : []
            ), 6, '0', STR_PAD_LEFT),
            'type' => 'individual',
            'is_active' => true,
        ]);

        return response()->json(['message' => __('Customer created.'), 'data' => $customer], 201);
    }

    /**
     * Technicians are company users — same pool as sales_person. Only
     * id + name: a picker must not double as a staff email directory.
     */
    public function technicians(): JsonResponse
    {
        $companyId = session('current_company_id');
        $payload = Cache::remember('lookup:repair-technicians:v2:' . sha1(json_encode([
            'company_id' => $companyId,
        ])), now()->addSeconds(60), function () use ($companyId) {
            $users = User::query()
                ->where(function ($q) use ($companyId) {
                    $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                        ->orWhereHas('branches', fn ($b) => $b->where('company_id', $companyId));
                })
                ->orderBy('name')
                ->get(['id', 'name']);

            return ['data' => $users];
        });

        return response()->json($payload);
    }

    /**
     * Parts picker — stock-tracked products with branch availability.
     */
    public function products(Request $request): JsonResponse
    {
        $branchId = session('current_branch_id');
        $query = Product::query()
            ->where('is_active', true)
            ->orderBy('name');

        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        $products = $query->limit(25)->get(['id', 'name', 'sku', 'selling_price', 'track_stock', 'type', 'tax_class']);
        $products->each(function ($p) use ($branchId) {
            if (! $p->track_stock) {
                $p->available_qty = null;

                return;
            }
            // No session branch = union view. Sum the scoped stock rows —
            // getOrCreateForProduct(null) would CREATE a ghost company-level
            // row from what is supposed to be a read-only lookup.
            $p->available_qty = $branchId !== null
                ? (float) MasterProductStock::getOrCreateForProduct($p->id, $branchId)->available_quantity
                : (float) MasterProductStock::where('product_id', $p->id)->sum('available_quantity');
        });

        return response()->json(['data' => $products]);
    }
}
