<?php

namespace Modules\Crm\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmSetting;

/**
 * Assigns new leads to sales reps per crm_settings —
 * round_robin or least_loaded. Returns the chosen user id or null
 * when auto-assignment is disabled / no eligible rep exists.
 */
class AutoAssignService
{
    public function resolveAssignee(int $companyId): ?int
    {
        $settings = CrmSetting::forCompany($companyId);

        if (! $settings->auto_assign_leads || ! $settings->assignment_mode) {
            return null;
        }

        $repIds = $this->eligibleRepIds($companyId);
        if ($repIds === []) {
            return null;
        }

        return $settings->assignment_mode === 'round_robin'
            ? $this->roundRobin($companyId, $repIds)
            : $this->leastLoaded($companyId, $repIds);
    }

    /**
     * Users holding crm.leads.manage (or crm.manage) in this company —
     * admins are eligible too since hasPermission() passes for them.
     * Membership is the gate: users.role is global, so `role = admin`
     * would pull every tenant's admin into this company's rotation.
     */
    private function eligibleRepIds(int $companyId): array
    {
        return User::query()
            ->where('status', 'active')
            ->where(function ($q) use ($companyId) {
                $q->whereHas('companies', fn ($c) => $c->where('companies.id', $companyId))
                    ->orWhereHas('branches', fn ($b) => $b->whereHas('company', fn ($c) => $c->where('companies.id', $companyId)));
            })
            ->get()
            ->filter(fn (User $u) => $u->hasPermission(['crm.leads.manage', 'crm.manage']))
            ->pluck('id')
            ->values()
            ->all();
    }

    private function roundRobin(int $companyId, array $repIds): int
    {
        // Next rep after the most recently assigned one.
        $lastAssigned = CrmContact::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('assigned_to')
            ->latest('id')
            ->value('assigned_to');

        $pos = $lastAssigned !== null ? array_search((int) $lastAssigned, $repIds, true) : false;

        return $repIds[$pos === false ? 0 : (($pos + 1) % count($repIds))];
    }

    private function leastLoaded(int $companyId, array $repIds): int
    {
        $openCounts = CrmContact::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('type', 'lead')
            ->whereIn('assigned_to', $repIds)
            ->groupBy('assigned_to')
            ->pluck(DB::raw('COUNT(*)'), 'assigned_to');

        $best = $repIds[0];
        $bestCount = PHP_INT_MAX;
        foreach ($repIds as $id) {
            $count = (int) ($openCounts[$id] ?? 0);
            if ($count < $bestCount) {
                $best = $id;
                $bestCount = $count;
            }
        }

        return $best;
    }
}
