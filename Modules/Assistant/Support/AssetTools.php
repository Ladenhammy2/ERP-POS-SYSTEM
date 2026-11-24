<?php

namespace Modules\Assistant\Support;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Assets\Http\Controllers\AssetAllocationController;
use Modules\Assets\Http\Controllers\AssetCategoryController;
use Modules\Assets\Http\Controllers\AssetController;
use Modules\Assets\Http\Controllers\AssetMaintenanceController;
use Modules\Assets\Http\Controllers\AssetSettingController;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetCategory;

/**
 * Assets module tools — reads over the asset register, custody
 * (allocations/returns), maintenance jobs, categories and settings.
 * Everything replays the page controllers, so branch scoping and the
 * company-level "shared asset" rules are the same ones the Assets pages
 * apply. All responses are plain English — internal codes and column
 * names never surface.
 */
trait AssetTools
{
    private const ASSET_TOOLS = [
        'list_assets' => [
            'description' => 'Assets module: list the asset register — every physical asset with its code, category, branch, quantity, how many units are currently out on loan, purchase price, warranty and state (in the pool / out on loan / in maintenance). Search by name, code, serial, category or branch; filter by state, category, branch or who registered it; sort and page. Requires asset.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Asset name, code, serial, category or branch'],
                'status' => ['type' => 'string', 'enum' => ['unallocated', 'allocated', 'maintenance'], 'description' => 'unallocated = in the pool, allocated = out on loan, maintenance = in service'],
                'category' => ['type' => 'string', 'description' => 'Category name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name — "head office" lists shared company-level assets'],
                'added_by' => ['type' => 'string', 'description' => 'Who registered it — name'],
                'sort' => ['type' => 'string', 'enum' => ['newest', 'name', 'code', 'category', 'branch', 'quantity', 'price', 'warranty', 'status'], 'description' => 'Default newest first'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => 'asset.view',
            'module' => 'Assets',
            'handler' => 't_list_assets',
        ],
        'get_asset' => [
            'description' => 'Assets module: one asset\'s full card — registration details (code, category, branch, quantity, price, serial, warranty, allocatable), its current state, who holds units right now, and its whole custody + maintenance history. Requires asset.view.',
            'parameters' => [
                'asset' => ['type' => 'string', 'required' => true, 'description' => 'Asset code (AST-0007), name or serial — or part of it'],
            ],
            'permission' => 'asset.view',
            'module' => 'Assets',
            'handler' => 't_get_asset',
        ],
        'list_asset_allocations' => [
            'description' => 'Assets module: the live custody register — every unit currently in someone\'s hands: who holds it, which asset, how many units, since when, which branch, why. Search by allocation code, asset or holder name; filter by holder or branch; sort and page. Requires asset.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Allocation code, asset name/code or holder name'],
                'receiver' => ['type' => 'string', 'description' => 'Who holds it — name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name'],
                'added_by' => ['type' => 'string', 'description' => 'Who recorded the handover — name'],
                'sort' => ['type' => 'string', 'enum' => ['newest', 'code', 'asset', 'receiver', 'quantity', 'date', 'branch'], 'description' => 'Default newest first'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => 'asset.view',
            'module' => 'Assets',
            'handler' => 't_list_asset_allocations',
        ],
        'list_revoked_allocations' => [
            'description' => 'Assets module: the return history — every asset handed back: revocation code, which allocation it closes, the asset, who returned it, who processed the return, when, and the condition note. Search by codes, asset or holder; filter by returned-by, processed-by or branch; sort and page. Requires asset.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Revocation or allocation code, asset name/code or holder name'],
                'returned_by' => ['type' => 'string', 'description' => 'Who handed it back — name'],
                'revoked_by' => ['type' => 'string', 'description' => 'Who processed the return — name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name'],
                'sort' => ['type' => 'string', 'enum' => ['newest', 'code', 'asset', 'receiver', 'quantity', 'date', 'by'], 'description' => 'Default newest first'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => 'asset.view',
            'module' => 'Assets',
            'handler' => 't_list_revoked_allocations',
        ],
        'list_asset_maintenances' => [
            'description' => 'Assets module: the service log — every asset sent for maintenance: job code, asset, assigned repairer, state (pending / in progress / completed), cost, dates. Search by code, asset or repairer; filter by state, repairer or branch; sort and page. Requires asset.view or asset.maintenance.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Maintenance code, asset name/code or repairer name'],
                'status' => ['type' => 'string', 'enum' => ['pending', 'in progress', 'completed', 'open'], 'description' => 'open = pending + in progress'],
                'assigned_to' => ['type' => 'string', 'description' => 'Repairer name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name'],
                'sort' => ['type' => 'string', 'enum' => ['newest', 'code', 'asset', 'assignee', 'status', 'cost', 'started', 'completed'], 'description' => 'Default newest first'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => ['asset.view', 'asset.maintenance'],
            'module' => 'Assets',
            'handler' => 't_list_asset_maintenances',
        ],
        'list_asset_categories' => [
            'description' => 'Assets module: the category catalog — each category with its live asset count (in-use categories can\'t be deleted). Search by name. Requires asset.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Category name fragment'],
            ],
            'permission' => 'asset.view',
            'module' => 'Assets',
            'handler' => 't_list_asset_categories',
        ],
        'asset_settings' => [
            'description' => 'Assets module: the module settings card — the four code prefixes (asset, allocation, revocation, maintenance), the notification toggles and recipient list, and the auto-expense-on-completion rule with its expense category. Requires asset.manage.',
            'parameters' => [],
            'permission' => 'asset.manage',
            'module' => 'Assets',
            'handler' => 't_asset_settings',
        ],
        'allocate_asset' => [
            'description' => 'Assets module: hand an asset (or some units of it) to a person — the Allocate action on the asset register. Records who received it, how many units, on which date and why; generates the ALC-… handover code; audited. The asset flips to "out on loan" only when every unit is spoken for — a partial hand-over keeps it in the pool. Refuses while the asset is in maintenance or when fewer units are free than asked. Previews first, then needs confirm_token. Requires asset.allocate.',
            'parameters' => [
                'asset' => ['type' => 'string', 'required' => true, 'description' => 'Asset code (AST-0007), name or serial'],
                'receiver' => ['type' => 'string', 'required' => true, 'description' => 'Who receives it — a company user, by name'],
                'quantity' => ['type' => 'integer', 'description' => 'Units to hand over, default 1 — cannot exceed what is free'],
                'date' => ['type' => 'string', 'description' => 'Hand-over date YYYY-MM-DD, default today'],
                'reason' => ['type' => 'string', 'description' => 'Why they get it — e.g. "field work", "new joiner kit"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.allocate',
            'module' => 'Assets',
            'handler' => 't_allocate_asset',
        ],
        'revoke_asset_allocation' => [
            'description' => 'Assets module: log a return — revoke a live allocation so the units go back to the pool. Finds the allocation by its ALC-… code, or by asset + holder name. Records the return date and a condition note (damaged, working, missing parts); generates the RVK-… return code; audited. The record moves to the return history — nothing is deleted. Refuses if it was already returned. Previews first, then needs confirm_token. Requires asset.allocate.',
            'parameters' => [
                'allocation' => ['type' => 'string', 'description' => 'The handover code, e.g. ALC-0005 — or part of it'],
                'asset' => ['type' => 'string', 'description' => 'Alternative — the asset code/name/serial (used with holder to find the live allocation)'],
                'holder' => ['type' => 'string', 'description' => 'Alternative — who currently holds it, by name'],
                'date' => ['type' => 'string', 'description' => 'Return date YYYY-MM-DD, default today'],
                'reason' => ['type' => 'string', 'description' => 'Condition note — e.g. "returned working", "screen scratched"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.allocate',
            'module' => 'Assets',
            'handler' => 't_revoke_asset_allocation',
        ],
        'send_asset_to_maintenance' => [
            'description' => 'Assets module: send an asset for service — the Send to maintenance action. Locks the whole asset (it cannot be handed out while inside), optionally assigns a repairer by name, records what is wrong and the start date; generates the MNT-… job code; audited; the configured notifications fire. Refuses while the asset is already in service or still out on loan (log the return first). Previews first, then needs confirm_token. Requires asset.maintenance.',
            'parameters' => [
                'asset' => ['type' => 'string', 'required' => true, 'description' => 'Asset code (AST-0007), name or serial'],
                'assigned_to' => ['type' => 'string', 'description' => 'The repairer — a company user, by name'],
                'details' => ['type' => 'string', 'description' => 'What is wrong / work needed — e.g. "lamp flickering"'],
                'start_date' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.maintenance',
            'module' => 'Assets',
            'handler' => 't_send_asset_to_maintenance',
        ],
        'update_asset_maintenance' => [
            'description' => 'Assets module: update a maintenance job — record the work note, cost, move it to in progress or completed, or set the start/completion dates. Completion returns the asset to the pool — and when the auto-expense setting is on and a cost is recorded, an expense is booked (real money in expense reports — the preview says so). Reassigning the repairer or rewriting the fault description is a page action. Previews first, then needs confirm_token. Requires asset.maintenance.',
            'parameters' => [
                'maintenance' => ['type' => 'string', 'description' => 'The job code, e.g. MNT-0005 — or part of it'],
                'asset' => ['type' => 'string', 'description' => 'Alternative — the asset code/name/serial (finds its open job)'],
                'note' => ['type' => 'string', 'description' => 'Work note — what was found or done'],
                'cost' => ['type' => 'number', 'description' => 'Repair cost — books an expense on completion when the setting is on'],
                'status' => ['type' => 'string', 'enum' => ['pending', 'in progress', 'completed'], 'description' => 'completed also returns the asset to the pool'],
                'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'completion_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.maintenance',
            'module' => 'Assets',
            'handler' => 't_update_asset_maintenance',
        ],
        'complete_asset_maintenance' => [
            'description' => 'Assets module: mark a maintenance job done — the one-click finish. Stamps the completion date, returns the asset to the pool (hand-out and delete rules re-open), and when the auto-expense setting is on and the job carries a cost, an expense is booked under the configured category — real money in expense reports; the preview states it. Already-completed jobs refuse. Previews first, then needs confirm_token. Requires asset.maintenance.',
            'parameters' => [
                'maintenance' => ['type' => 'string', 'description' => 'The job code, e.g. MNT-0005 — or part of it'],
                'asset' => ['type' => 'string', 'description' => 'Alternative — the asset code/name/serial (finds its open job)'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.maintenance',
            'module' => 'Assets',
            'handler' => 't_complete_asset_maintenance',
        ],
        'create_asset' => [
            'description' => 'Assets module: register a new asset — the whole New Asset form: name, category by name, branch (name or "shared" for a company-level asset), quantity, optional asset code (auto-generated when omitted), purchase date/price, model, serial, warranty expiry, description, allocatable flag. The asset starts in the pool. An image can only be added on the page. Audited. Previews first, then needs confirm_token. Requires asset.create.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Category name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name — "shared"/"head office" = company-level; default shared'],
                'code' => ['type' => 'string', 'description' => 'Asset code — auto-generated when omitted'],
                'quantity' => ['type' => 'integer', 'description' => 'Units, default 1'],
                'purchase_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'purchase_price' => ['type' => 'number'],
                'model' => ['type' => 'string'], 'serial' => ['type' => 'string'],
                'warranty' => ['type' => 'string', 'description' => 'Warranty expiry YYYY-MM-DD'],
                'description' => ['type' => 'string'],
                'allocatable' => ['type' => 'boolean', 'description' => 'Default true — false = can never be handed out'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.create',
            'module' => 'Assets',
            'handler' => 't_create_asset',
        ],
        'update_asset' => [
            'description' => 'Assets module: edit an asset — merge only the fields given: name, category, branch, quantity, purchase date/price, model, serial, warranty expiry, description, allocatable flag. Re-homing to a shared/foreign branch needs the same access the page enforces. Audited. Previews first, then needs confirm_token. Requires asset.edit.',
            'parameters' => [
                'asset' => ['type' => 'string', 'required' => true, 'description' => 'Asset code (AST-0007), name or serial'],
                'name' => ['type' => 'string'],
                'category' => ['type' => 'string', 'description' => 'Category name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name — "shared"/"head office" = company-level'],
                'quantity' => ['type' => 'integer'],
                'purchase_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'purchase_price' => ['type' => 'number'],
                'model' => ['type' => 'string'], 'serial' => ['type' => 'string'],
                'warranty' => ['type' => 'string', 'description' => 'Warranty expiry YYYY-MM-DD'],
                'description' => ['type' => 'string'],
                'allocatable' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.edit',
            'module' => 'Assets',
            'handler' => 't_update_asset',
        ],
        'delete_asset' => [
            'description' => 'Assets module: delete an asset — only while it sits in the pool. An asset out on loan or in maintenance cannot be deleted (log the return or complete the job first), so custody is never silently lost. Audited. Previews first, then needs confirm_token. Requires asset.delete.',
            'parameters' => [
                'asset' => ['type' => 'string', 'required' => true, 'description' => 'Asset code (AST-0007), name or serial'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.delete',
            'module' => 'Assets',
            'handler' => 't_delete_asset',
        ],
        'create_asset_category' => [
            'description' => 'Assets module: add a category to the catalog — name (unique per company), optional description, optional branch. Audited. Previews first, then needs confirm_token. Requires asset.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'description' => ['type' => 'string'],
                'branch' => ['type' => 'string', 'description' => 'Branch name — omit for company-wide'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.manage',
            'module' => 'Assets',
            'handler' => 't_create_asset_category',
        ],
        'update_asset_category' => [
            'description' => 'Assets module: rename a category or change its description — merge only what is given. Names stay unique. Audited. Previews first, then needs confirm_token. Requires asset.manage.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Current category name'],
                'name' => ['type' => 'string', 'description' => 'New name'],
                'description' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.manage',
            'module' => 'Assets',
            'handler' => 't_update_asset_category',
        ],
        'delete_asset_category' => [
            'description' => 'Assets module: delete a category — refused while any asset uses it (reassign the assets first). Audited. Previews first, then needs confirm_token. Requires asset.manage.',
            'parameters' => [
                'category' => ['type' => 'string', 'required' => true, 'description' => 'Category name'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.manage',
            'module' => 'Assets',
            'handler' => 't_delete_asset_category',
        ],
        'update_asset_settings' => [
            'description' => 'Assets module: update module settings — the four code prefixes (asset, allocation, revocation, maintenance; letters/digits/dash/underscore), the notification toggles, the notification recipients by name, and the auto-expense-on-completion rule with its expense category by name. Company-level config — only users with unrestricted company access can save it, exactly like the page. Previews first, then needs confirm_token. Requires asset.manage.',
            'parameters' => [
                'asset_prefix' => ['type' => 'string'], 'allocation_prefix' => ['type' => 'string'],
                'revocation_prefix' => ['type' => 'string'], 'maintenance_prefix' => ['type' => 'string'],
                'notify_sent' => ['type' => 'boolean', 'description' => 'Email the recipient list when an asset goes to maintenance'],
                'notify_assigned' => ['type' => 'boolean', 'description' => 'Email the assigned repairer'],
                'notify_recipients' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'User names who get the sent-for-maintenance email — replaces the list'],
                'auto_expense' => ['type' => 'boolean', 'description' => 'Book an expense when a costed job completes'],
                'expense_category' => ['type' => 'string', 'description' => 'Expense category name for the auto-expense'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'asset.manage',
            'module' => 'Assets',
            'handler' => 't_update_asset_settings',
        ],
    ];

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    private function t_list_assets(array $a): array
    {
        $params = [];
        if ($search = trim((string) ($a['search'] ?? ''))) {
            $params['search'] = $search;
        }
        if ($status = trim((string) ($a['status'] ?? ''))) {
            $map = ['unallocated' => 'unallocated', 'allocated' => 'allocated', 'maintenance' => 'maintenance',
                'in the pool' => 'unallocated', 'out on loan' => 'allocated', 'in service' => 'maintenance'];
            if (! isset($map[mb_strtolower($status)])) {
                return ['summary' => "Unknown asset state '{$status}' — use unallocated (in the pool), allocated (out on loan) or maintenance (in service)."];
            }
            $params['status'] = $map[mb_strtolower($status)];
        }
        if ($cat = trim((string) ($a['category'] ?? ''))) {
            $c = AssetCategory::where('name', 'like', "%{$cat}%")->orderBy('name')->first();
            if (! $c) {
                return ['summary' => "No asset category matching '{$cat}'."];
            }
            $params['category_id'] = $c->id;
        }
        if ($br = trim((string) ($a['branch'] ?? ''))) {
            if (in_array(mb_strtolower($br), ['head office', 'company', 'shared', 'company level', 'all branches'], true)) {
                $params['branch_id'] = 'none'; // shared company-level assets
            } else {
                $b = Branch::where('name', 'like', "%{$br}%")->orderBy('name')->first();
                if (! $b) {
                    return ['summary' => "No branch matching '{$br}'."];
                }
                $params['branch_id'] = $b->id;
            }
        }
        if ($who = trim((string) ($a['added_by'] ?? ''))) {
            $u = User::where('name', 'like', "%{$who}%")->orderBy('name')->first();
            if (! $u) {
                return ['summary' => "No user matching '{$who}'."];
            }
            $params['added_by'] = $u->id;
        }
        $sortMap = [
            'newest' => null, 'name' => ['name', 'asc'], 'code' => ['asset_code', 'asc'],
            'category' => ['category', 'asc'], 'branch' => ['branch', 'asc'],
            'quantity' => ['qty', 'desc'], 'price' => ['purchase_price', 'desc'],
            'warranty' => ['warranty_expiry_date', 'asc'], 'status' => ['status', 'asc'],
        ];
        if ($s = $sortMap[mb_strtolower((string) ($a['sort'] ?? 'newest'))] ?? null) {
            [$params['sort'], $params['dir']] = $s;
        }
        $params['per_page'] = min(100, max(1, (int) ($a['limit'] ?? 15)));
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $paged = $res->getData(true);
        $rows = collect($paged['data'] ?? []);
        $total = (int) ($paged['total'] ?? $rows->count());
        if ($rows->isEmpty()) {
            return ['summary' => 'No assets match that filter.'];
        }

        return [
            'summary' => "{$total} asset(s) on the register.",
            'table' => self::tbl(
                [$this->col('code', 'Code'), $this->col('asset', 'Asset'),
                    $this->col('category', 'Category'), $this->col('branch', 'Branch'),
                    $this->col('units', 'Units', 'number'), $this->col('out', 'Out on loan', 'number'),
                    $this->col('state', 'State'), $this->col('warranty', 'Warranty', 'date'),
                    $this->col('price', 'Price', 'currency')],
                $rows->map(fn ($r) => [
                    'code' => $r['asset_code'],
                    'asset' => $r['name'],
                    'category' => $r['category']['name'] ?? '—',
                    'branch' => $r['branch']['name'] ?? 'shared',
                    'units' => (int) $r['quantity'],
                    'out' => (int) ($r['allocated_qty_sum'] ?? 0),
                    'state' => $this->assetState($r['status'] ?? ''),
                    'warranty' => $r['warranty_expiry_date'] ?? null,
                    'price' => $r['purchase_price'] !== null ? (float) $r['purchase_price'] : null,
                ])->all()
            ),
        ];
    }

    private function t_get_asset(array $a): array
    {
        $ref = trim((string) ($a['asset'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which asset? Give its code (AST-0007), name or serial.'];
        }
        $exact = Asset::with(['category:id,name', 'branch:id,name'])
            ->where('asset_code', $ref)->first();
        $candidates = $exact ? collect([$exact])
            : Asset::with(['category:id,name', 'branch:id,name'])
                ->where(fn ($q) => $q->where('asset_code', 'like', "%{$ref}%")
                    ->orWhere('name', 'like', "%{$ref}%")
                    ->orWhere('serial_number', 'like', "%{$ref}%"))
                ->orderBy('name')->limit(6)->get();
        if ($candidates->isEmpty()) {
            return ['summary' => "No asset matching '{$ref}' — try its code (AST-…), name or serial."];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->map(fn ($x) => "{$x->asset_code} ({$x->name})")->implode(', ');
            return ['summary' => "Several assets match '{$ref}' — which one? {$names}"];
        }
        $asset = $candidates->first();

        $active = $asset->activeAllocations()->with(['receiver:id,name'])->latest('allocated_date')->get();
        $allocs = $asset->allocations()->with(['receiver:id,name', 'revokedBy:id,name'])
            ->latest('allocated_date')->limit(15)->get();
        $maints = $asset->maintenances()->with(['assignee:id,name'])
            ->latest('created_at')->limit(15)->get();

        $data = array_filter([
            'code' => $asset->asset_code,
            'category' => $asset->category->name ?? null,
            'branch' => $asset->branch->name ?? 'shared (company-level)',
            'units' => (int) $asset->quantity,
            'out on loan' => ($n = (int) $active->sum('allocated_qty')) > 0 ? $n : null,
            'available' => $asset->availableQuantity(),
            'state' => $this->assetState($asset->status),
            'allocatable' => $asset->is_allocatable ? 'yes' : 'no — can never be handed out',
            'serial' => $asset->serial_number,
            'model' => $asset->model,
            'bought' => $asset->purchase_date?->toDateString(),
            'price' => $asset->purchase_price !== null ? (float) $asset->purchase_price : null,
            'warranty' => $asset->warranty_expiry_date?->toDateString(),
            'description' => $asset->description,
            'registered by' => $asset->creator->name ?? null,
        ], fn ($v) => $v !== null);

        $custody = $allocs->isEmpty() ? null : self::tbl(
            [$this->col('code', 'Code'), $this->col('to', 'Holder'), $this->col('units', 'Units', 'number'),
                $this->col('on', 'Handed over', 'date'), $this->col('state', 'State'), $this->col('back', 'Returned', 'date')],
            $allocs->map(fn ($al) => [
                'code' => $al->allocation_code,
                'to' => $al->receiver->name ?? '—',
                'units' => (int) $al->allocated_qty,
                'on' => $al->allocated_date?->toDateString() ?? $al->allocated_date,
                'state' => $al->status === 'active' ? 'still out'
                    : 'returned' . ($al->revokedBy?->name ? " (by {$al->revokedBy->name})" : ''),
                'back' => $al->revoked_date?->toDateString() ?? $al->revoked_date,
            ])->all()
        );

        $service = $maints->isEmpty() ? null : self::tbl(
            [$this->col('code', 'Job'), $this->col('repairer', 'Repairer'), $this->col('state', 'State'),
                $this->col('cost', 'Cost', 'currency'), $this->col('started', 'Started', 'date'),
                $this->col('done', 'Completed', 'date')],
            $maints->map(fn ($m) => [
                'code' => $m->maintenance_code,
                'repairer' => $m->assignee->name ?? '—',
                'state' => $this->assetMaintState($m->status),
                'cost' => $m->cost !== null ? (float) $m->cost : null,
                'started' => $m->start_date?->toDateString() ?? $m->start_date,
                'done' => $m->completion_date?->toDateString() ?? $m->completion_date,
            ])->all()
        );

        $heldBy = $active->map(fn ($al) => "{$al->receiver->name} ({$al->allocated_qty})")->implode(', ');
        $out = [
            'summary' => "{$asset->name} ({$asset->asset_code}) — {$this->assetState($asset->status)}"
                . ($heldBy !== '' ? "; held by {$heldBy}" : '')
                . "; {$asset->availableQuantity()} of {$asset->quantity} unit(s) free.",
            'data' => $data,
        ];
        if ($custody) {
            $out['custody'] = $custody;
        }
        if ($service) {
            $out['maintenance'] = $service;
        }
        return $out;
    }

    private function t_list_asset_allocations(array $a): array
    {
        [$params, $err] = $this->assetListParams($a, [
            'code' => ['allocation_code', 'asc'], 'asset' => ['asset', 'asc'],
            'receiver' => ['receiver', 'asc'], 'quantity' => ['allocated_qty', 'desc'],
            'date' => ['allocated_date', 'desc'], 'branch' => ['branch', 'asc'],
        ], 'receiver');
        if ($err) {
            return $err;
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetAllocationController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $paged = $res->getData(true);
        $rows = collect($paged['data'] ?? []);
        $total = (int) ($paged['total'] ?? $rows->count());
        if ($rows->isEmpty()) {
            return ['summary' => 'Nothing is out on loan right now — every unit is in the pool or in maintenance.'];
        }

        return [
            'summary' => "{$total} allocation(s) live — assets currently in someone's hands.",
            'table' => self::tbl(
                [$this->col('code', 'Code'), $this->col('asset', 'Asset'), $this->col('to', 'Holder'),
                    $this->col('units', 'Units', 'number'), $this->col('since', 'Since', 'date'),
                    $this->col('branch', 'Branch'), $this->col('why', 'Reason')],
                $rows->map(fn ($r) => [
                    'code' => $r['allocation_code'],
                    'asset' => trim(($r['asset']['name'] ?? '—') . ' (' . ($r['asset']['asset_code'] ?? '') . ')'),
                    'to' => $r['receiver']['name'] ?? '—',
                    'units' => (int) $r['allocated_qty'],
                    'since' => $r['allocated_date'] ?? null,
                    'branch' => $r['branch']['name'] ?? 'shared',
                    'why' => $r['reason'] ?? '',
                ])->all()
            ),
        ];
    }

    private function t_list_revoked_allocations(array $a): array
    {
        [$params, $err] = $this->assetListParams($a, [
            'code' => ['revoke_code', 'asc'], 'asset' => ['asset', 'asc'],
            'receiver' => ['receiver', 'asc'], 'quantity' => ['allocated_qty', 'desc'],
            'date' => ['revoked_date', 'desc'], 'by' => ['revoked_by', 'asc'],
        ], 'returned_by', 'revoked_by');
        if ($err) {
            return $err;
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetAllocationController::class)
            ->revoked(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $paged = $res->getData(true);
        $rows = collect($paged['data'] ?? []);
        $total = (int) ($paged['total'] ?? $rows->count());
        if ($rows->isEmpty()) {
            return ['summary' => 'No returned assets on record — nothing has been handed back yet.'];
        }

        return [
            'summary' => "{$total} return(s) on record — the custody audit trail.",
            'table' => self::tbl(
                [$this->col('code', 'Return code'), $this->col('alloc', 'Allocation'), $this->col('asset', 'Asset'),
                    $this->col('by', 'Returned by'), $this->col('units', 'Units', 'number'),
                    $this->col('on', 'Returned', 'date'), $this->col('processed', 'Processed by'),
                    $this->col('note', 'Condition / reason')],
                $rows->map(fn ($r) => [
                    'code' => $r['revoke_code'],
                    'alloc' => $r['allocation_code'],
                    'asset' => trim(($r['asset']['name'] ?? '—') . ' (' . ($r['asset']['asset_code'] ?? '') . ')'),
                    'by' => $r['receiver']['name'] ?? '—',
                    'units' => (int) $r['allocated_qty'],
                    'on' => $r['revoked_date'] ?? null,
                    'processed' => $r['revoked_by']['name'] ?? '—',
                    'note' => $r['revoke_reason'] ?? '',
                ])->all()
            ),
        ];
    }

    private function t_list_asset_maintenances(array $a): array
    {
        $params = [];
        if ($search = trim((string) ($a['search'] ?? ''))) {
            $params['search'] = $search;
        }
        if ($status = trim((string) ($a['status'] ?? ''))) {
            $map = ['pending' => 'pending', 'in progress' => 'in_progress', 'in_progress' => 'in_progress',
                'in-progress' => 'in_progress', 'completed' => 'completed', 'done' => 'completed'];
            $low = mb_strtolower($status);
            if ($low === 'open') {
                $params['status'] = '__open__'; // handled below — two queries are not possible, use status filter pair
            } elseif (! isset($map[$low])) {
                return ['summary' => "Unknown maintenance state '{$status}' — use pending, in progress, completed or open."];
            } else {
                $params['status'] = $map[$low];
            }
        }
        foreach (['assigned_to' => 'assigned_to', 'added_by' => 'added_by'] as $arg => $key) {
            if ($who = trim((string) ($a[$arg] ?? ''))) {
                $u = User::where('name', 'like', "%{$who}%")->orderBy('name')->first();
                if (! $u) {
                    return ['summary' => "No user matching '{$who}'."];
                }
                $params[$key] = $u->id;
            }
        }
        if ($br = trim((string) ($a['branch'] ?? ''))) {
            $b = Branch::where('name', 'like', "%{$br}%")->orderBy('name')->first();
            if (! $b) {
                return ['summary' => "No branch matching '{$br}'."];
            }
            $params['branch_id'] = $b->id;
        }
        $sortMap = [
            'newest' => null, 'code' => ['maintenance_code', 'asc'], 'asset' => ['asset', 'asc'],
            'assignee' => ['assignee', 'asc'], 'status' => ['status', 'asc'],
            'cost' => ['cost', 'desc'], 'started' => ['start_date', 'desc'],
            'completed' => ['completion_date', 'desc'],
        ];
        if ($s = $sortMap[mb_strtolower((string) ($a['sort'] ?? 'newest'))] ?? null) {
            [$params['sort'], $params['dir']] = $s;
        }
        $params['per_page'] = min(100, max(1, (int) ($a['limit'] ?? 15)));
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        // "open" = pending + in progress — the controller only takes one
        // status, so merge two queries client-side.
        if (($params['status'] ?? null) === '__open__') {
            unset($params['status']);
            $merged = collect();
            foreach (['pending', 'in_progress'] as $st) {
                $r = $this->callSalesEndpoint(fn () => app(AssetMaintenanceController::class)
                    ->index(Request::create('', 'GET', $params + ['status' => $st, 'per_page' => 100])));
                if (is_array($r)) {
                    return $r;
                }
                $merged = $merged->merge($r->getData(true)['data'] ?? []);
            }
            $rows = $merged->sortByDesc('created_at')->values();
            $page = $params['page'];
            $limit = $params['per_page'];
            $total = $rows->count();
            $rows = $rows->slice(($page - 1) * $limit, $limit)->values();
            $paged = ['data' => $rows, 'total' => $total];
        } else {
            $res = $this->callSalesEndpoint(fn () => app(AssetMaintenanceController::class)
                ->index(Request::create('', 'GET', $params)));
            if (is_array($res)) {
                return $res;
            }
            $p = $res->getData(true);
            $rows = collect($p['data'] ?? []);
            $paged = ['data' => $rows, 'total' => (int) ($p['total'] ?? $rows->count())];
        }
        $rows = collect($paged['data']);
        $total = (int) $paged['total'];
        if ($rows->isEmpty()) {
            return ['summary' => 'No maintenance jobs match that filter — no assets in service.'];
        }

        return [
            'summary' => "{$total} maintenance job(s).",
            'table' => self::tbl(
                [$this->col('code', 'Job'), $this->col('asset', 'Asset'), $this->col('repairer', 'Repairer'),
                    $this->col('state', 'State'), $this->col('cost', 'Cost', 'currency'),
                    $this->col('started', 'Started', 'date'), $this->col('done', 'Completed', 'date'),
                    $this->col('branch', 'Branch')],
                $rows->map(fn ($r) => [
                    'code' => $r['maintenance_code'],
                    'asset' => trim(($r['asset']['name'] ?? '—') . ' (' . ($r['asset']['asset_code'] ?? '') . ')'),
                    'repairer' => $r['assignee']['name'] ?? '—',
                    'state' => $this->assetMaintState($r['status'] ?? ''),
                    'cost' => $r['cost'] !== null ? (float) $r['cost'] : null,
                    'started' => $r['start_date'] ?? null,
                    'done' => $r['completion_date'] ?? null,
                    'branch' => $r['branch']['name'] ?? 'shared',
                ])->all()
            ),
        ];
    }

    private function t_list_asset_categories(array $a): array
    {
        $params = [];
        if ($search = trim((string) ($a['search'] ?? ''))) {
            $params['search'] = $search;
        }
        $res = $this->callSalesEndpoint(fn () => app(AssetCategoryController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No asset categories yet — they are created under Assets → Categories.'];
        }

        return [
            'summary' => $rows->count() . ' asset category(s).',
            'table' => self::tbl(
                [$this->col('name', 'Category'), $this->col('count', 'Assets', 'number'),
                    $this->col('desc', 'Description')],
                $rows->map(fn ($r) => [
                    'name' => $r['name'],
                    'count' => (int) ($r['assets_count'] ?? 0),
                    'desc' => $r['description'] ?? '',
                ])->all()
            ),
        ];
    }

    private function t_asset_settings(array $a, $user): array
    {
        $res = $this->callSalesEndpoint(fn () => app(AssetSettingController::class)->show());
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];

        $recipients = collect($d['notify_recipients'] ?? []);
        $names = $recipients->isEmpty() ? 'nobody'
            : User::whereIn('id', $recipients)->pluck('name')->implode(', ');
        $expCat = collect($d['expense_categories'] ?? [])
            ->firstWhere('id', $d['expense_category_id'] ?? null);

        return [
            'summary' => 'Asset module settings.',
            'data' => [
                'code prefixes' => "assets {$d['asset_prefix']}, allocations {$d['allocation_prefix']}, returns {$d['revocation_prefix']}, maintenance {$d['maintenance_prefix']}",
                'email when an asset goes to maintenance' => ! empty($d['notify_sent_maintenance']) ? "yes — to {$names}" : 'off',
                'email the assigned repairer' => ! empty($d['notify_assigned_maintenance']) ? 'yes' : 'off',
                'book an expense on completion' => ! empty($d['create_expense_on_completion'])
                    ? 'yes — under ' . ($expCat['name'] ?? 'Repair & Maintenance')
                    : 'off',
            ],
        ];
    }

    // =====================================================================
    // Custody writes — preview → confirm_token → real controller
    // =====================================================================

    private function t_allocate_asset(array $a, $user): array
    {
        [$asset, $err] = $this->assetResolve($a['asset'] ?? '');
        if ($err) {
            return $err;
        }

        $receiverRef = trim((string) ($a['receiver'] ?? ''));
        if ($receiverRef === '') {
            return ['summary' => 'Who receives it? Give a name — e.g. receiver:"Amina Yusuf".'];
        }
        [$receiver, $err] = $this->assetUserResolve($receiverRef);
        if ($err) {
            return $err;
        }

        $qty = max(1, (int) ($a['quantity'] ?? 1));
        $date = trim((string) ($a['date'] ?? '')) ?: now()->toDateString();
        $reason = trim((string) ($a['reason'] ?? ''));

        // Mirror the service's guards so no doomed token is minted.
        if (! $asset->is_allocatable) {
            return ['summary' => "{$asset->name} ({$asset->asset_code}) is not allocatable — it can never be handed out. Edit the asset on the register page if that changed."];
        }
        if ($asset->status === Asset::STATUS_MAINTENANCE) {
            return ['summary' => "{$asset->name} ({$asset->asset_code}) is in maintenance — it can't be handed out until the job completes."];
        }
        $free = $asset->availableQuantity();
        if ($qty > $free) {
            return ['summary' => "Only {$free} unit(s) of {$asset->name} are free"
                . ($free === 0 ? ' — everything is out on loan; log a return first.' : ' — lower the quantity or log a return first.')];
        }

        $what = "hand {$qty} unit(s) of {$asset->name} ({$asset->asset_code}) to {$receiver->name} on {$date}"
            . ($reason !== '' ? " — {$reason}" : '')
            . ($qty === $free ? '. That is every unit — it will read out on loan'
                : '. ' . ($free - $qty) . ' unit(s) stay in the pool');
        $scope = "assetalloc:{$asset->id}:{$receiver->id}:{$qty}:{$asset->updated_at}";
        if (! self::confirmTokenValid($a, 'allocate_asset', $scope, $user)) {
            return $this->assetPreview($a, $user, 'allocate_asset', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->allocate(Request::create('', 'POST', [
                'receiver_id' => $receiver->id,
                'allocated_qty' => $qty,
                'allocated_date' => $date,
                'reason' => $reason !== '' ? $reason : null,
            ]), $asset));
        if (is_array($res)) {
            return $res;
        }
        $al = $res->getData(true)['data'] ?? [];
        $left = $free - $qty;
        return ['summary' => "Handed over — {$al['allocation_code']} records {$qty} unit(s) of {$asset->name} to {$receiver->name}"
            . ($left === 0 ? ". {$asset->name} is now fully out on loan." : ". {$left} unit(s) remain in the pool.")];
    }

    private function t_revoke_asset_allocation(array $a, $user): array
    {
        [$allocation, $err] = $this->assetAllocationResolve($a);
        if ($err) {
            return $err;
        }

        if ($allocation->status !== 'active') {
            return ['summary' => "{$allocation->allocation_code} was already returned"
                . ($allocation->revoke_code ? " ({$allocation->revoke_code})" : '') . ' — it is on the return history, nothing to do.'];
        }

        $date = trim((string) ($a['date'] ?? '')) ?: now()->toDateString();
        $reason = trim((string) ($a['reason'] ?? ''));
        $asset = $allocation->asset;
        $holder = $allocation->receiver->name ?? 'the holder';

        $what = "log the return of {$allocation->allocated_qty} unit(s) of {$asset->name} ({$asset->asset_code}) from {$holder} on {$date}"
            . ($reason !== '' ? " — noted as {$reason}" : '')
            . ' — the units go back to the pool and the record moves to the return history (nothing is deleted)';
        $scope = "assetrevoke:{$allocation->id}:{$allocation->updated_at}";
        if (! self::confirmTokenValid($a, 'revoke_asset_allocation', $scope, $user)) {
            return $this->assetPreview($a, $user, 'revoke_asset_allocation', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetAllocationController::class)
            ->revoke(Request::create('', 'POST', [
                'revoked_date' => $date,
                'revoke_reason' => $reason !== '' ? $reason : null,
            ]), $allocation));
        if (is_array($res)) {
            return $res;
        }
        $fresh = $allocation->fresh();
        // The service un-flips the asset only when units are free again —
        // its own status is the honest answer.
        $back = $asset->fresh()->status === Asset::STATUS_UNALLOCATED;
        return ['summary' => "Return logged — {$fresh->revoke_code} for {$allocation->allocation_code}: {$allocation->allocated_qty} unit(s) of {$asset->name} back from {$holder}."
            . ($back ? ' The asset is fully back in the pool.' : ' Some units are still out.')];
    }

    private function t_send_asset_to_maintenance(array $a, $user): array
    {
        [$asset, $err] = $this->assetResolve($a['asset'] ?? '');
        if ($err) {
            return $err;
        }

        // Mirror the service's locks so no doomed token is minted.
        if ($asset->status === Asset::STATUS_MAINTENANCE) {
            $open = $asset->maintenances()->where('status', '!=', 'completed')->latest()->first();
            return ['summary' => "{$asset->name} ({$asset->asset_code}) is already in service"
                . ($open ? " under {$open->maintenance_code}" : '') . ' — complete that job first.'];
        }
        if ($asset->status === Asset::STATUS_ALLOCATED) {
            $holders = $asset->activeAllocations()->with('receiver:id,name')->get()
                ->map(fn ($al) => "{$al->receiver->name} ({$al->allocated_qty})")->implode(', ');
            return ['summary' => "{$asset->name} ({$asset->asset_code}) is still out on loan to {$holders} — log the return first, then send it in."];
        }

        $assignee = null;
        if ($who = trim((string) ($a['assigned_to'] ?? ''))) {
            [$assignee, $err] = $this->assetUserResolve($who);
            if ($err) {
                return $err;
            }
        }
        $details = trim((string) ($a['details'] ?? ''));
        $start = trim((string) ($a['start_date'] ?? ''));

        $cid = (int) session('current_company_id');
        $notify = [];
        if (\Modules\Assets\Models\AssetSetting::getBool('notify_sent_maintenance', true, $cid)) {
            $notify[] = 'the notification list is emailed';
        }
        if ($assignee && \Modules\Assets\Models\AssetSetting::getBool('notify_assigned_maintenance', true, $cid)) {
            $notify[] = "{$assignee->name} is notified";
        }

        $what = "send {$asset->name} ({$asset->asset_code}) to maintenance"
            . ($assignee ? " assigned to {$assignee->name}" : '')
            . ($details !== '' ? " — {$details}" : '')
            . ($start !== '' ? " starting {$start}" : '')
            . '. The whole asset locks — nobody can take it while it is inside'
            . ($notify ? '; ' . implode(' and ', $notify) : '');
        $scope = "assetsend:{$asset->id}:" . ($assignee->id ?? 0) . ":{$asset->updated_at}";
        if (! self::confirmTokenValid($a, 'send_asset_to_maintenance', $scope, $user)) {
            return $this->assetPreview($a, $user, 'send_asset_to_maintenance', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->sendToMaintenance(Request::create('', 'POST', array_filter([
                'assigned_to' => $assignee?->id,
                'details' => $details !== '' ? $details : null,
                'start_date' => $start !== '' ? $start : null,
            ], fn ($v) => $v !== null)), $asset));
        if (is_array($res)) {
            return $res;
        }
        $m = $res->getData(true)['data'] ?? [];
        return ['summary' => "Sent in — {$m['maintenance_code']} opened on {$asset->name}"
            . ($assignee ? " for {$assignee->name}" : '')
            . '. The asset is locked until the job completes.'];
    }

    private function t_update_asset_maintenance(array $a, $user): array
    {
        [$m, $err] = $this->assetMaintResolve($a);
        if ($err) {
            return $err;
        }

        $payload = [];
        $changes = [];
        if ($note = trim((string) ($a['note'] ?? ''))) {
            $payload['maintenance_note'] = $note;
            $changes[] = 'record the work note';
        }
        if (isset($a['cost']) && $a['cost'] !== '' && $a['cost'] !== null) {
            $payload['cost'] = (float) $a['cost'];
            $changes[] = 'set the cost to ' . number_format((float) $a['cost'], 2);
        }
        $completed = false;
        if ($status = trim((string) ($a['status'] ?? ''))) {
            $map = ['pending' => 'pending', 'in progress' => 'in_progress', 'in-progress' => 'in_progress',
                'in_progress' => 'in_progress', 'completed' => 'completed', 'done' => 'completed'];
            $low = mb_strtolower($status);
            if (! isset($map[$low])) {
                return ['summary' => "Unknown state '{$status}' — use pending, in progress or completed."];
            }
            $payload['status'] = $map[$low];
            $completed = $payload['status'] === 'completed';
            $changes[] = $completed ? 'mark it completed — the asset returns to the pool'
                : 'move it to ' . $this->assetMaintState($payload['status']);
        }
        foreach (['start_date', 'completion_date'] as $d) {
            if ($v = trim((string) ($a[$d] ?? ''))) {
                $payload[$d] = $v;
                $changes[] = 'set ' . str_replace('_', ' ', $d) . " to {$v}";
            }
        }
        if ($payload === []) {
            return ['summary' => 'Nothing to change — give a note, cost, status or a date.'];
        }

        // Completing via the update fires the auto-expense — flag it now.
        $expense = $completed ? $this->assetExpenseFlag($m, $payload) : null;
        $asset = $m->asset;
        $what = "update {$m->maintenance_code} ({$asset->name}): " . implode(', ', $changes)
            . ($expense ? ". {$expense}" : '');
        $scope = "assetmnt:{$m->id}:" . md5(json_encode($payload)) . ":{$m->updated_at}";
        if (! self::confirmTokenValid($a, 'update_asset_maintenance', $scope, $user)) {
            return $this->assetPreview($a, $user, 'update_asset_maintenance', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetMaintenanceController::class)
            ->update(Request::create('', 'PUT', $payload), $m));
        if (is_array($res)) {
            return $res;
        }
        $fresh = $m->fresh();
        return ['summary' => "{$m->maintenance_code} updated — now {$this->assetMaintState($fresh->status)}"
            . ($fresh->status === 'completed' ? "; {$asset->name} is back in the pool"
                . ($fresh->expense_id ? ' and the cost was booked as an expense' : '') : '') . '.'];
    }

    private function t_complete_asset_maintenance(array $a, $user): array
    {
        [$m, $err] = $this->assetMaintResolve($a);
        if ($err) {
            return $err;
        }
        if ($m->status === 'completed') {
            return ['summary' => "{$m->maintenance_code} is already completed — nothing to do."];
        }

        $asset = $m->asset;
        $expense = $this->assetExpenseFlag($m, []);
        $what = "mark {$m->maintenance_code} ({$asset->name}) completed — the asset returns to the pool today"
            . ($expense ? ". {$expense}" : '');
        $scope = "assetmntdone:{$m->id}:{$m->updated_at}";
        if (! self::confirmTokenValid($a, 'complete_asset_maintenance', $scope, $user)) {
            return $this->assetPreview($a, $user, 'complete_asset_maintenance', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetMaintenanceController::class)
            ->complete($m));
        if (is_array($res)) {
            return $res;
        }
        $fresh = $m->fresh();
        return ['summary' => "{$m->maintenance_code} completed — {$asset->name} is back in the pool"
            . ($fresh->expense_id ? ' and the repair cost was booked as an expense' : '') . '.'];
    }

    /**
     * Resolve a maintenance job — by MNT-… code (partial ok) or the
     * open job on a given asset.
     * @return array{0: ?AssetMaintenance, 1: ?array}
     */
    private function assetMaintResolve(array $a): array
    {
        $code = trim((string) ($a['maintenance'] ?? ''));
        if ($code !== '') {
            $candidates = \Modules\Assets\Models\AssetMaintenance::with('asset:id,name,asset_code')
                ->where('maintenance_code', 'like', "%{$code}%")
                ->latest()->limit(6)->get();
            if ($candidates->isEmpty()) {
                return [null, ['summary' => "No maintenance job matching '{$code}' — check the MNT-… code on the service page."]];
            }
            if ($candidates->count() > 1) {
                $names = $candidates->map(fn ($x) =>
                    "{$x->maintenance_code} ({$x->asset->name}, {$this->assetMaintState($x->status)})"
                )->implode(', ');
                return [null, ['summary' => "Several maintenance jobs match '{$code}' — which one? {$names}"]];
            }
            return [$candidates->first(), null];
        }

        $assetRef = trim((string) ($a['asset'] ?? ''));
        if ($assetRef === '') {
            return [null, ['summary' => 'Which job? Give the MNT-… code, or the asset to find its open job.']];
        }
        [$asset, $err] = $this->assetResolve($assetRef);
        if ($err) {
            return [null, $err];
        }
        $open = $asset->maintenances()->with('asset:id,name,asset_code')
            ->where('status', '!=', 'completed')->latest()->get();
        if ($open->isEmpty()) {
            return [null, ['summary' => "{$asset->name} ({$asset->asset_code}) has no open maintenance job."]];
        }
        if ($open->count() > 1) {
            $names = $open->map(fn ($x) => "{$x->maintenance_code} ({$this->assetMaintState($x->status)})")->implode(', ');
            return [null, ['summary' => "{$asset->name} has several open jobs — which one? {$names}"]];
        }
        return [$open->first(), null];
    }

    /**
     * The honest money warning for completion — when the auto-expense
     * setting is on and the job carries a cost, completing books a real
     * expense. Mirrors AssetService::maybeCreateExpense.
     */
    private function assetExpenseFlag($m, array $payload): ?string
    {
        $cost = (float) ($payload['cost'] ?? $m->cost ?? 0);
        $cid = (int) ($m->company_id ?: session('current_company_id'));
        if (! \Modules\Assets\Models\AssetSetting::getBool('create_expense_on_completion', false, $cid)
            || $cost <= 0 || $m->expense_id) {
            return null;
        }
        $catId = \Modules\Assets\Models\AssetSetting::getInt('expense_category_id', 0, $cid);
        $cat = $catId ? \App\Models\POSbot\ExpenseCategory::withoutGlobalScopes()->find($catId)?->name : null;
        return 'REAL MONEY: completing books a ' . number_format($cost, 2)
            . ' expense under ' . ($cat ?: 'Repair & Maintenance') . ' — it lands in expense reports';
    }

    // =====================================================================
    // Register + admin writes
    // =====================================================================

    private function t_create_asset(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Give the asset a name — e.g. name:"Projector".'];
        }
        $catRef = trim((string) ($a['category'] ?? ''));
        if ($catRef === '') {
            return ['summary' => 'Which category? list_asset_categories shows the catalog.'];
        }
        [$category, $err] = $this->assetCategoryResolve($catRef);
        if ($err) {
            return $err;
        }
        [$branchId, $branchLabel, $err] = $this->assetBranchResolve($a['branch'] ?? '');
        if ($err) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($branchId, 'register an asset')) {
            return $err;
        }

        $qty = max(1, (int) ($a['quantity'] ?? 1));
        $code = trim((string) ($a['code'] ?? ''));
        $payload = array_filter([
            'name' => $name,
            'category_id' => $category->id,
            'branch_id' => $branchId,
            'asset_code' => $code !== '' ? $code : null,
            'quantity' => $qty,
            'purchase_date' => trim((string) ($a['purchase_date'] ?? '')) ?: null,
            'purchase_price' => isset($a['purchase_price']) ? (float) $a['purchase_price'] : null,
            'model' => trim((string) ($a['model'] ?? '')) ?: null,
            'serial_number' => trim((string) ($a['serial'] ?? '')) ?: null,
            'warranty_expiry_date' => trim((string) ($a['warranty'] ?? '')) ?: null,
            'description' => trim((string) ($a['description'] ?? '')) ?: null,
            'is_allocatable' => array_key_exists('allocatable', $a) ? (bool) $a['allocatable'] : true,
        ], fn ($v) => $v !== null);

        $what = "register {$qty} unit(s) of \"{$name}\" under {$category->name} ({$branchLabel})"
            . ($code !== '' ? " as {$code}" : ' — code auto-generated')
            . ' — it starts in the pool';
        $scope = 'assetnew:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_asset', $scope, $user)) {
            return $this->assetPreview($a, $user, 'create_asset', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->store(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $asset = $res->getData(true)['data'] ?? [];
        return ['summary' => "Registered — {$asset['asset_code']} \"{$asset['name']}\" under {$category->name}"
            . (isset($asset['is_allocatable']) && ! $asset['is_allocatable'] ? ' (marked not allocatable)' : '') . '. It is in the pool.'];
    }

    private function t_update_asset(array $a, $user): array
    {
        [$asset, $err] = $this->assetResolve($a['asset'] ?? '');
        if ($err) {
            return $err;
        }

        $payload = [
            'name' => $asset->name,
            'category_id' => $asset->category_id,
            'branch_id' => $asset->branch_id,
            'quantity' => $asset->quantity,
            'purchase_date' => $asset->purchase_date?->toDateString(),
            'purchase_price' => $asset->purchase_price !== null ? (float) $asset->purchase_price : null,
            'model' => $asset->model,
            'serial_number' => $asset->serial_number,
            'warranty_expiry_date' => $asset->warranty_expiry_date?->toDateString(),
            'description' => $asset->description,
            'is_allocatable' => (bool) $asset->is_allocatable,
        ];
        $changes = [];
        if ($v = trim((string) ($a['name'] ?? ''))) {
            $payload['name'] = $v;
            $changes[] = "rename to \"{$v}\"";
        }
        if ($v = trim((string) ($a['category'] ?? ''))) {
            [$cat, $err] = $this->assetCategoryResolve($v);
            if ($err) {
                return $err;
            }
            $payload['category_id'] = $cat->id;
            $changes[] = "category → {$cat->name}";
        }
        if (array_key_exists('branch', $a) && trim((string) $a['branch']) !== '') {
            [$branchId, $branchLabel, $err] = $this->assetBranchResolve($a['branch']);
            if ($err) {
                return $err;
            }
            $payload['branch_id'] = $branchId;
            $changes[] = "move to {$branchLabel}";
        }
        if (isset($a['quantity'])) {
            $payload['quantity'] = max(1, (int) $a['quantity']);
            $changes[] = "quantity → {$payload['quantity']}";
        }
        if (isset($a['purchase_date'])) {
            $payload['purchase_date'] = trim((string) $a['purchase_date']);
            $changes[] = "purchase date → {$payload['purchase_date']}";
        }
        if (isset($a['purchase_price'])) {
            $payload['purchase_price'] = (float) $a['purchase_price'];
            $changes[] = 'price → ' . number_format($payload['purchase_price'], 2);
        }
        if (isset($a['model'])) {
            $payload['model'] = trim((string) $a['model']);
            $changes[] = "model → {$payload['model']}";
        }
        if (isset($a['serial'])) {
            $payload['serial_number'] = trim((string) $a['serial']);
            $changes[] = 'serial updated';
        }
        if (isset($a['warranty'])) {
            $payload['warranty_expiry_date'] = trim((string) $a['warranty']);
            $changes[] = "warranty → {$payload['warranty_expiry_date']}";
        }
        if (isset($a['description'])) {
            $payload['description'] = trim((string) $a['description']);
            $changes[] = 'description updated';
        }
        if (array_key_exists('allocatable', $a)) {
            $payload['is_allocatable'] = (bool) $a['allocatable'];
            $changes[] = $payload['is_allocatable'] ? 'mark allocatable' : 'mark NOT allocatable';
        }
        if ($changes === []) {
            return ['summary' => "Nothing to change on {$asset->asset_code} — give a field to update."];
        }

        // The page gates both the row's branch and the one it moves into.
        if ($err = $this->assetWritableCheck($asset->branch_id, 'edit this asset')) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($payload['branch_id'], 'move it to that branch')) {
            return $err;
        }

        $what = "update {$asset->name} ({$asset->asset_code}): " . implode(', ', $changes);
        $scope = "assetupd:{$asset->id}:" . md5(json_encode($payload)) . ":{$asset->updated_at}";
        if (! self::confirmTokenValid($a, 'update_asset', $scope, $user)) {
            return $this->assetPreview($a, $user, 'update_asset', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->update(Request::create('', 'PUT', array_filter($payload, fn ($v) => $v !== null)), $asset));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$asset->asset_code} updated — " . implode(', ', $changes) . '.'];
    }

    private function t_delete_asset(array $a, $user): array
    {
        [$asset, $err] = $this->assetResolve($a['asset'] ?? '');
        if ($err) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($asset->branch_id, 'delete this asset')) {
            return $err;
        }

        // The page's own rule — custody is never silently lost.
        if ($asset->status !== Asset::STATUS_UNALLOCATED) {
            $why = $asset->status === Asset::STATUS_MAINTENANCE
                ? 'it is in maintenance — complete the job first'
                : 'units are out on loan — log the return first';
            return ['summary' => "{$asset->name} ({$asset->asset_code}) cannot be deleted — {$why}."];
        }

        $what = "delete {$asset->name} ({$asset->asset_code}) — it leaves the register for good; the audit trail keeps the deletion";
        $scope = "assetdel:{$asset->id}:{$asset->updated_at}";
        if (! self::confirmTokenValid($a, 'delete_asset', $scope, $user)) {
            return $this->assetPreview($a, $user, 'delete_asset', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetController::class)
            ->destroy($asset));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$asset->name} ({$asset->asset_code}) deleted — it is off the register."];
    }

    private function t_create_asset_category(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Give the category a name.'];
        }
        if (AssetCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            return ['summary' => "A category named \"{$name}\" already exists."];
        }
        [$branchId, $branchLabel, $err] = $this->assetBranchResolve($a['branch'] ?? '');
        if ($err) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($branchId, 'create a category')) {
            return $err;
        }
        $desc = trim((string) ($a['description'] ?? ''));

        $payload = array_filter([
            'name' => $name, 'description' => $desc !== '' ? $desc : null,
            'branch_id' => $branchId,
        ], fn ($v) => $v !== null);
        $what = "create the category \"{$name}\" ({$branchLabel})" . ($desc !== '' ? " — {$desc}" : '');
        $scope = 'assetcatnew:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_asset_category', $scope, $user)) {
            return $this->assetPreview($a, $user, 'create_asset_category', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetCategoryController::class)
            ->store(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Category \"{$name}\" created."];
    }

    private function t_update_asset_category(array $a, $user): array
    {
        [$category, $err] = $this->assetCategoryResolve($a['category'] ?? '');
        if ($err) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($category->branch_id, 'edit this category')) {
            return $err;
        }

        $payload = [];
        $changes = [];
        if ($v = trim((string) ($a['name'] ?? ''))) {
            $payload['name'] = $v;
            $changes[] = "rename to \"{$v}\"";
        }
        if (isset($a['description'])) {
            $payload['description'] = trim((string) $a['description']);
            $changes[] = 'description updated';
        }
        if ($payload === []) {
            return ['summary' => "Nothing to change on \"{$category->name}\" — give a new name or description."];
        }
        $payload += ['name' => $category->name];

        $what = "update category \"{$category->name}\": " . implode(', ', $changes);
        $scope = "assetcatupd:{$category->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_asset_category', $scope, $user)) {
            return $this->assetPreview($a, $user, 'update_asset_category', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetCategoryController::class)
            ->update(Request::create('', 'PUT', $payload), $category));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Category updated — " . implode(', ', $changes) . '.'];
    }

    private function t_delete_asset_category(array $a, $user): array
    {
        [$category, $err] = $this->assetCategoryResolve($a['category'] ?? '');
        if ($err) {
            return $err;
        }
        if ($err = $this->assetWritableCheck($category->branch_id, 'delete this category')) {
            return $err;
        }
        $count = $category->assets()->count();
        if ($count > 0) {
            return ['summary' => "\"{$category->name}\" has {$count} asset(s) — reassign them to another category first."];
        }

        $what = "delete the category \"{$category->name}\" — no assets use it";
        $scope = "assetcatdel:{$category->id}";
        if (! self::confirmTokenValid($a, 'delete_asset_category', $scope, $user)) {
            return $this->assetPreview($a, $user, 'delete_asset_category', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetCategoryController::class)
            ->destroy($category));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Category \"{$category->name}\" deleted."];
    }

    private function t_update_asset_settings(array $a, $user): array
    {
        // Company-level config — the page refuses restricted users outright.
        try {
            \App\Support\BranchScope::assertCanViewCompanyLevel();
        } catch (\Throwable) {
            return ['summary' => 'Asset settings are company-wide — your account is branch-scoped and cannot change them.'];
        }

        $payload = [];
        $changes = [];
        foreach ([
            'asset_prefix' => 'asset codes', 'allocation_prefix' => 'allocation codes',
            'revocation_prefix' => 'return codes', 'maintenance_prefix' => 'maintenance codes',
        ] as $key => $label) {
            if ($v = trim((string) ($a[$key] ?? ''))) {
                $payload[$key] = $v;
                $changes[] = "{$label} prefix → {$v}";
            }
        }
        foreach ([
            'notify_sent' => ['notify_sent_maintenance', 'email the recipient list on send'],
            'notify_assigned' => ['notify_assigned_maintenance', 'email the assigned repairer'],
            'auto_expense' => ['create_expense_on_completion', 'book an expense on completion'],
        ] as $arg => [$key, $label]) {
            if (array_key_exists($arg, $a)) {
                $payload[$key] = (bool) $a[$arg];
                $changes[] = "{$label} → " . ($payload[$key] ? 'on' : 'off');
            }
        }
        if (isset($a['notify_recipients']) && is_array($a['notify_recipients'])) {
            $ids = [];
            foreach ($a['notify_recipients'] as $who) {
                [$u, $err] = $this->assetUserResolve((string) $who);
                if ($err) {
                    return $err;
                }
                $ids[] = $u->id;
            }
            $payload['notify_recipients'] = $ids;
            $changes[] = 'notification recipients → ' . ($ids ? count($ids) . ' user(s)' : 'nobody');
        }
        if ($v = trim((string) ($a['expense_category'] ?? ''))) {
            $cat = \App\Models\POSbot\ExpenseCategory::where('name', 'like', "%{$v}%")
                ->where('status', 'active')->orderBy('name')->first();
            if (! $cat) {
                return ['summary' => "No active expense category matching '{$v}'."];
            }
            $payload['expense_category_id'] = $cat->id;
            $changes[] = "auto-expense category → {$cat->name}";
        }
        if ($payload === []) {
            return ['summary' => 'Nothing to change — asset_settings shows the current configuration.'];
        }

        $what = 'update asset settings: ' . implode(', ', $changes);
        $scope = 'assetsettings:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_asset_settings', $scope, $user)) {
            return $this->assetPreview($a, $user, 'update_asset_settings', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(AssetSettingController::class)
            ->update(Request::create('', 'PUT', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Asset settings saved — ' . implode(', ', $changes) . '.'];
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /**
     * Resolve a category by name — partial ok, ambiguity lists.
     * @return array{0: ?AssetCategory, 1: ?array}
     */
    private function assetCategoryResolve(string $ref): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return [null, ['summary' => 'Which category? list_asset_categories shows the catalog.']];
        }
        $candidates = AssetCategory::where('name', 'like', "%{$ref}%")->orderBy('name')->limit(6)->get();
        if ($candidates->isEmpty()) {
            return [null, ['summary' => "No asset category matching '{$ref}' — list_asset_categories shows the catalog."]];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->pluck('name')->implode(', ');
            return [null, ['summary' => "Several categories match '{$ref}' — which one? {$names}"]];
        }
        return [$candidates->first(), null];
    }

    /**
     * Resolve a branch argument — name → id; "shared"/"head office" →
     * NULL (a company-level row). Empty → NULL.
     * @return array{0: ?int, 1: string, 2: ?array} [id, label, ?error]
     */
    private function assetBranchResolve($ref): array
    {
        $ref = trim((string) $ref);
        if ($ref === '' || in_array(mb_strtolower($ref), ['shared', 'head office', 'company', 'company level'], true)) {
            return [null, 'shared (company-level)', null];
        }
        $b = Branch::where('name', 'like', "%{$ref}%")->orderBy('name')->first();
        if (! $b) {
            return [null, '', ['summary' => "No branch matching '{$ref}'."]];
        }
        return [$b->id, $b->name, null];
    }

    /**
     * Pre-flight the page's own write gate — returns an English refusal
     * when the actor can't touch the branch in question.
     */
    private function assetWritableCheck(?int $branchId, string $what): ?array
    {
        try {
            \App\Support\BranchScope::assertWritable($branchId);
        } catch (\Throwable) {
            return ['summary' => "You cannot {$what} — it sits outside your branch access."];
        }
        return null;
    }

    /**
     * Resolve an asset by code, name or serial — exact code first.
     * @return array{0: ?Asset, 1: ?array} [asset, ?error response]
     */
    private function assetResolve($ref): array
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return [null, ['summary' => 'Which asset? Give its code (AST-0007), name or serial.']];
        }
        $exact = Asset::where('asset_code', $ref)->first();
        $candidates = $exact ? collect([$exact])
            : Asset::where(fn ($q) => $q->where('asset_code', 'like', "%{$ref}%")
                    ->orWhere('name', 'like', "%{$ref}%")
                    ->orWhere('serial_number', 'like', "%{$ref}%"))
                ->orderBy('name')->limit(6)->get();
        if ($candidates->isEmpty()) {
            return [null, ['summary' => "No asset matching '{$ref}' — try its code (AST-…), name or serial."]];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->map(fn ($x) => "{$x->asset_code} ({$x->name})")->implode(', ');
            return [null, ['summary' => "Several assets match '{$ref}' — which one? {$names}"]];
        }
        return [$candidates->first(), null];
    }

    /**
     * Resolve a company/branch user by name — the same set the receiver
     * and assignee pickers offer.
     * @return array{0: ?User, 1: ?array}
     */
    private function assetUserResolve(string $ref): array
    {
        $cid = (int) session('current_company_id');
        $candidates = User::query()
            ->where(function ($q) use ($cid) {
                $q->whereHas('companies', fn ($cq) => $cq->where('companies.id', $cid))
                    ->orWhereHas('branches', fn ($bq) => $bq->whereHas('company', fn ($cq2) => $cq2->where('companies.id', $cid)));
            })
            ->where('name', 'like', "%{$ref}%")
            ->orderBy('name')->limit(6)->get();
        if ($candidates->isEmpty()) {
            return [null, ['summary' => "No user matching '{$ref}' on this company — give their name as registered."]];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->pluck('name')->implode(', ');
            return [null, ['summary' => "Several people match '{$ref}' — which one? {$names}"]];
        }
        return [$candidates->first(), null];
    }

    /**
     * Resolve a live allocation — by code, or by asset + holder.
     * @return array{0: ?AssetAllocation, 1: ?array}
     */
    private function assetAllocationResolve(array $a): array
    {
        $code = trim((string) ($a['allocation'] ?? ''));
        if ($code !== '') {
            $candidates = \Modules\Assets\Models\AssetAllocation::with(['asset:id,name,asset_code', 'receiver:id,name'])
                ->where('allocation_code', 'like', "%{$code}%")
                ->latest()->limit(6)->get();
            if ($candidates->isEmpty()) {
                return [null, ['summary' => "No allocation matching '{$code}' — check the ALC-… code on the custody page."]];
            }
            if ($candidates->count() > 1) {
                $names = $candidates->map(fn ($x) =>
                    "{$x->allocation_code} ({$x->asset->name} → {$x->receiver->name}, " . ($x->status === 'active' ? 'still out' : 'returned') . ')'
                )->implode(', ');
                return [null, ['summary' => "Several allocations match '{$code}' — which one? {$names}"]];
            }
            return [$candidates->first(), null];
        }

        $assetRef = trim((string) ($a['asset'] ?? ''));
        $holderRef = trim((string) ($a['holder'] ?? ''));
        if ($assetRef === '' && $holderRef === '') {
            return [null, ['summary' => 'Which return? Give the allocation code (ALC-…), or the asset plus who holds it.']];
        }
        $query = \Modules\Assets\Models\AssetAllocation::with(['asset:id,name,asset_code', 'receiver:id,name'])
            ->where('status', 'active');
        if ($assetRef !== '') {
            [$asset, $err] = $this->assetResolve($assetRef);
            if ($err) {
                return [null, $err];
            }
            $query->where('asset_id', $asset->id);
        }
        if ($holderRef !== '') {
            $holders = User::where('name', 'like', "%{$holderRef}%")->pluck('id');
            if ($holders->isEmpty()) {
                return [null, ['summary' => "No user matching '{$holderRef}'."]];
            }
            $query->whereIn('receiver_id', $holders);
        }
        $candidates = $query->latest()->limit(6)->get();
        if ($candidates->isEmpty()) {
            return [null, ['summary' => 'No live allocation matches — it may already be returned. Check the return history.']];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->map(fn ($x) =>
                "{$x->allocation_code} ({$x->asset->name} → {$x->receiver->name})"
            )->implode(', ');
            return [null, ['summary' => "Several live allocations match — which one? {$names}"]];
        }
        return [$candidates->first(), null];
    }

    private function assetPreview(array $a, $user, string $tool, string $scope, string $what): array
    {
        return [
            'summary' => "PREVIEW ONLY — nothing changed yet: {$what}. Show this, ask the user to confirm, then call again with confirm_token.",
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->assetPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    private function assetPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        \Illuminate\Support\Facades\Cache::put('assist-asset-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingAssetConfirmation($user): ?array
    {
        $pending = \Illuminate\Support\Facades\Cache::get('assist-asset-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = \Illuminate\Support\Facades\Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }

    /**
     * Common filter plumbing for the allocation lists.
     * @return array{0: array, 1: ?array} [request params, ?error response]
     */
    private function assetListParams(array $a, array $sortMap, ?string $receiverArg = null, ?string $revokerArg = null): array
    {
        $params = [];
        if ($search = trim((string) ($a['search'] ?? ''))) {
            $params['search'] = $search;
        }
        foreach (array_filter([$receiverArg, $revokerArg, 'added_by']) as $arg) {
            if ($who = trim((string) ($a[$arg] ?? ''))) {
                $u = User::where('name', 'like', "%{$who}%")->orderBy('name')->first();
                if (! $u) {
                    return [null, ['summary' => "No user matching '{$who}'."]];
                }
                $key = $arg === 'returned_by' ? 'receiver_id'
                    : ($arg === 'revoked_by' ? 'revoked_by'
                    : ($arg === 'receiver' ? 'receiver_id' : $arg));
                $params[$key] = $u->id;
            }
        }
        if ($br = trim((string) ($a['branch'] ?? ''))) {
            $b = Branch::where('name', 'like', "%{$br}%")->orderBy('name')->first();
            if (! $b) {
                return [null, ['summary' => "No branch matching '{$br}'."]];
            }
            $params['branch_id'] = $b->id;
        }
        $sortMap = ['newest' => null] + $sortMap;
        if ($s = $sortMap[mb_strtolower((string) ($a['sort'] ?? 'newest'))] ?? null) {
            [$params['sort'], $params['dir']] = $s;
        }
        $params['per_page'] = min(100, max(1, (int) ($a['limit'] ?? 15)));
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        return [$params, null];
    }

    private function assetState(string $status): string
    {
        return match ($status) {
            'allocated' => 'out on loan',
            'maintenance' => 'in maintenance',
            default => 'in the pool',
        };
    }

    private function assetMaintState(string $status): string
    {
        return match ($status) {
            'in_progress' => 'in progress',
            'completed' => 'completed',
            default => 'pending',
        };
    }
}
