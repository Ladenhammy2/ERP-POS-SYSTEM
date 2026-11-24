<?php

namespace Modules\Assets\Services;

use App\Models\POSbot\Expense;
use App\Models\POSbot\ExpenseCategory;
use App\Models\User;
use App\Support\NumberSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetAllocation;
use Modules\Assets\Models\AssetMaintenance;
use Modules\Assets\Models\AssetSetting;
use Modules\Assets\Notifications\AssetAssignedForMaintenanceNotification;
use Modules\Assets\Notifications\AssetSentForMaintenanceNotification;

/**
 * Asset lifecycle engine — every status transition runs in a transaction:
 *
 *   unallocated → allocated   (allocate)     → revoked → unallocated
 *   unallocated → maintenance (send)         → completed → unallocated
 */
class AssetService
{
    /**
     * Next sequence code for the given document kind.
     * Kind: asset | allocation | revocation | maintenance.
     */
    public function generateCode(string $kind, ?int $companyId = null): string
    {
        [$prefixKey, $table, $column] = match ($kind) {
            'asset' => ['asset_prefix', 'ast_assets', 'asset_code'],
            'allocation' => ['allocation_prefix', 'ast_allocations', 'allocation_code'],
            'revocation' => ['revocation_prefix', 'ast_allocations', 'revoke_code'],
            'maintenance' => ['maintenance_prefix', 'ast_maintenances', 'maintenance_code'],
            default => throw new \InvalidArgumentException(__('Unknown code kind: :kind', ['kind' => $kind])),
        };

        $prefix = AssetSetting::get($prefixKey, match ($kind) {
            'asset' => 'AST',
            'allocation' => 'ALLC',
            'revocation' => 'RVK',
            'maintenance' => 'MNT',
        }, $companyId) ?: 'AST';

        $cid = AssetSetting::forCompany($companyId);
        $next = NumberSequence::nextForColumn(
            "assets.{$kind}:{$cid}:{$prefix}",
            $table,
            $column,
            $prefix.'-',
            ['company_id' => $cid]
        );

        return sprintf('%s-%04d', $prefix, $next);
    }

    public function allocate(Asset $asset, int $receiverId, int $qty, string $date, ?string $reason, ?int $createdBy): AssetAllocation
    {
        if (! $asset->is_allocatable) {
            throw new \DomainException(__('This asset is not allocatable.'));
        }
        if ($asset->status === Asset::STATUS_MAINTENANCE) {
            throw new \DomainException(__('Asset is under maintenance.'));
        }
        if ($qty < 1 || $qty > $asset->availableQuantity()) {
            throw new \DomainException(__('Only :qty unit(s) available for allocation.', ['qty' => $asset->availableQuantity()]));
        }

        return DB::transaction(function () use ($asset, $receiverId, $qty, $date, $reason, $createdBy) {
            $allocation = AssetAllocation::create([
                'branch_id' => $asset->branch_id,
                'allocation_code' => $this->generateCode('allocation'),
                'asset_id' => $asset->id,
                'receiver_id' => $receiverId,
                'allocated_qty' => $qty,
                'allocated_date' => $date,
                'reason' => $reason,
                'status' => 'active',
                'created_by' => $createdBy,
            ]);

            // Fully allocated → allocated; partial allocation keeps the
            // asset unallocated so the remainder stays allocatable.
            if ($asset->availableQuantity() === 0) {
                $asset->update(['status' => Asset::STATUS_ALLOCATED]);
            }

            return $allocation;
        });
    }

    public function revoke(AssetAllocation $allocation, ?string $reason, string $date, ?int $revokedBy): AssetAllocation
    {
        if ($allocation->status !== 'active') {
            throw new \DomainException(__('Allocation is already revoked.'));
        }

        return DB::transaction(function () use ($allocation, $reason, $date, $revokedBy) {
            $allocation->update([
                'status' => 'revoked',
                'revoke_code' => $this->generateCode('revocation'),
                'revoked_date' => $date,
                'revoke_reason' => $reason,
                'revoked_by' => $revokedBy,
            ]);

            // Asset returns to unallocated unless another active allocation
            // still consumes its full quantity.
            $asset = $allocation->asset()->lockForUpdate()->first();
            if ($asset && $asset->status === Asset::STATUS_ALLOCATED && $asset->availableQuantity() > 0) {
                $asset->update(['status' => Asset::STATUS_UNALLOCATED]);
            }

            return $allocation;
        });
    }

    public function sendToMaintenance(Asset $asset, array $data, ?int $createdBy): AssetMaintenance
    {
        if ($asset->status === Asset::STATUS_MAINTENANCE) {
            throw new \DomainException(__('Asset is already under maintenance.'));
        }
        if ($asset->status === Asset::STATUS_ALLOCATED) {
            throw new \DomainException(__('Revoke the active allocation before sending to maintenance.'));
        }

        return DB::transaction(function () use ($asset, $data, $createdBy) {
            $maintenance = AssetMaintenance::create([
                'branch_id' => $asset->branch_id,
                'maintenance_code' => $this->generateCode('maintenance'),
                'asset_id' => $asset->id,
                'assigned_to' => $data['assigned_to'] ?? null,
                'details' => $data['details'] ?? null,
                'status' => AssetMaintenance::STATUS_PENDING,
                'start_date' => $data['start_date'] ?? null,
                'created_by' => $createdBy,
            ]);

            $asset->update(['status' => Asset::STATUS_MAINTENANCE]);

            $this->notifyMaintenanceSent($maintenance);
            $this->notifyMaintenanceAssigned($maintenance);

            return $maintenance;
        });
    }

    /**
     * Field-split maintenance update: the sender can edit `details` and
     * `assigned_to`; the assignee (or asset.maintenance holder) edits
     * `maintenance_note`, `cost`, `status`, `completion_date`.
     * $scope = 'sender' | 'receiver'
     */
    public function updateMaintenance(AssetMaintenance $m, array $data, string $scope): AssetMaintenance
    {
        $allowed = $scope === 'sender'
            ? ['details', 'assigned_to', 'start_date']
            : ['maintenance_note', 'cost', 'status', 'completion_date', 'start_date'];

        $m->update(collect($data)->only($allowed)->toArray());

        if (($data['assigned_to'] ?? null) && $m->wasChanged('assigned_to')) {
            $this->notifyMaintenanceAssigned($m);
        }

        if (($data['status'] ?? null) === AssetMaintenance::STATUS_COMPLETED) {
            $this->completeMaintenance($m);
        }

        return $m->refresh();
    }

    public function completeMaintenance(AssetMaintenance $m): AssetMaintenance
    {
        if ($m->status === AssetMaintenance::STATUS_COMPLETED) {
            return $m;
        }

        return DB::transaction(function () use ($m) {
            $m->update([
                'status' => AssetMaintenance::STATUS_COMPLETED,
                'completion_date' => $m->completion_date ?? now()->toDateString(),
            ]);

            $asset = $m->asset()->lockForUpdate()->first();
            if ($asset) {
                $asset->update(['status' => Asset::STATUS_UNALLOCATED]);
            }

            $this->maybeCreateExpense($m);

            return $m->refresh();
        });
    }

    private function maybeCreateExpense(AssetMaintenance $m): void
    {
        $companyId = (int) $m->company_id;

        if (! AssetSetting::getBool('create_expense_on_completion', false, $companyId)) {
            return;
        }
        if ((float) $m->cost <= 0 || $m->expense_id) {
            return;
        }

        try {
            $categoryId = AssetSetting::getInt('expense_category_id', 0, $companyId) ?: null;

            $expense = Expense::create([
                'company_id' => $companyId,
                'branch_id' => $m->branch_id,
                'expense_number' => Expense::generateExpenseNo(),
                'expense_date' => $m->completion_date ?? now()->toDateString(),
                'category_id' => $categoryId,
                'category' => $categoryId ? ExpenseCategory::withoutGlobalScopes()->find($categoryId)?->name : 'Repair & Maintenance',
                'payee_name' => $m->assignee?->name,
                'description' => "Asset maintenance {$m->maintenance_code} — {$m->asset?->name}",
                'amount' => $m->cost,
                'amount_paid' => 0,
                'balance_due' => $m->cost,
                'status' => 'DRAFT',
                'payment_status' => 'UNPAID',
                'created_by' => $m->created_by,
            ]);

            $m->update(['expense_id' => $expense->id]);
        } catch (\Throwable $e) {
            Log::warning('Asset maintenance expense creation failed', [
                'maintenance_id' => $m->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyMaintenanceSent(AssetMaintenance $m): void
    {
        $companyId = (int) $m->company_id;
        if (! AssetSetting::getBool('notify_sent_maintenance', true, $companyId)) {
            return;
        }

        $recipients = User::whereIn('id', AssetSetting::getArray('notify_recipients', [], $companyId))->get();
        foreach ($recipients as $user) {
            $user->notify(new AssetSentForMaintenanceNotification($m));
        }
    }

    private function notifyMaintenanceAssigned(AssetMaintenance $m): void
    {
        $companyId = (int) $m->company_id;
        if (! AssetSetting::getBool('notify_assigned_maintenance', true, $companyId) || ! $m->assigned_to) {
            return;
        }

        User::find($m->assigned_to)?->notify(new AssetAssignedForMaintenanceNotification($m));
    }
}
