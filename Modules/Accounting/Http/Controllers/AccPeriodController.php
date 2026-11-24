<?php

namespace Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Accounting\Models\AccPeriod;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AccPeriodController extends Controller
{
    public function index(): JsonResponse
    {
        $periods = AccPeriod::query()
            ->with('closer:id,name', 'reopener:id,name')
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        return response()->json(['data' => $periods]);
    }

    public function close(Request $request): JsonResponse
    {
        // Periods are company-global — closing/reopening one freezes (or
        // rewrites) EVERY branch's books, so this lever is unrestricted-only.
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $companyId = (int) session('current_company_id');
        $before = AccPeriod::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->first();

        $period = AccPeriod::updateOrCreate(
            [
                'company_id' => $companyId,
                'year' => $validated['year'],
                'month' => $validated['month'],
            ],
            [
                'closed_at' => now(),
                'closed_by' => Auth::id(),
            ]
        );

        $this->logAudit('closed', $period, $before?->only(['closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reopen_reason']));

        return response()->json([
            'message' => __('Period :period closed', ['period' => "{$period->year}-{$period->month}"]),
            'data' => $period,
        ]);
    }

    public function reopen(Request $request): JsonResponse
    {
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $companyId = (int) session('current_company_id');
        $period = AccPeriod::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->first();

        if (! $period || ! $period->isClosed()) {
            return response()->json(['message' => __('Period is not closed')], 422);
        }

        $oldValues = $period->only(['closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reopen_reason']);

        // closed_at/closed_by are kept — the close event is evidence, not
        // noise. isClosed() compares the two timestamps; the audit row is
        // the forensic record of who reopened it and why.
        $period->update([
            'reopened_at' => now(),
            'reopened_by' => Auth::id(),
            'reopen_reason' => $validated['reason'],
        ]);

        $this->logAudit('reopened', $period, $oldValues);

        return response()->json([
            'message' => __('Period :period reopened', ['period' => "{$period->year}-{$period->month}"]),
            'data' => $period->fresh(),
        ]);
    }

    private function logAudit(string $action, AccPeriod $period, ?array $oldValues): void
    {
        AuditLog::create([
            'company_id' => $period->company_id ?? session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'acc_period',
            'action' => $action,
            'subject_type' => 'AccPeriod',
            'subject_id' => $period->id,
            'subject_name' => "{$period->year}-{$period->month}",
            'description' => "Accounting period {$period->year}-{$period->month} {$action}"
                . ($action === 'reopened' && $period->reopen_reason ? ": {$period->reopen_reason}" : ''),
            'old_values' => $oldValues,
            'new_values' => $period->fresh()->only(['closed_at', 'closed_by', 'reopened_at', 'reopened_by', 'reopen_reason']),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
