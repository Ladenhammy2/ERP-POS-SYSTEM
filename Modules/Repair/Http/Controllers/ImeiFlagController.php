<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Repair\Models\RepImeiFlag;
use Modules\Repair\Services\RepairAudit;
use Modules\Repair\Support\RepairSerial;

/**
 * Company IMEI/serial blocklist (R17) — stolen devices, fraud returns,
 * refused service. Flagged serials are refused at job intake, whichever
 * branch the device walks into.
 */
class ImeiFlagController extends Controller
{
    public function index(): JsonResponse
    {
        // Full serials are shown only to managers — the list is exactly
        // what a fence wants, so ordinary staff see masked rows.
        $unmasked = Auth::user()?->hasPermission('repair.manage') ?? false;

        $flags = RepImeiFlag::with('creator:id,name')->latest()->get()
            ->map(fn (RepImeiFlag $f) => [
                'id' => $f->id,
                'serial_imei' => $unmasked ? $f->serial_imei : JobSheetController::maskIdentifier($f->serial_imei),
                'reason' => $f->reason,
                'created_by' => $f->creator?->name,
                'created_at' => $f->created_at,
            ]);

        return response()->json(['data' => $flags]);
    }

    public function store(Request $request): JsonResponse
    {
        // The blocklist applies at every branch's intake — company-level.
        \App\Support\BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'serial_imei' => ['required', 'string', 'min:4', 'max:50'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $normalized = RepairSerial::normalize($validated['serial_imei']);

        $flag = \Illuminate\Support\Facades\DB::transaction(function () use ($normalized, $validated) {
            $flag = RepImeiFlag::firstOrCreate(
                ['serial_imei' => $normalized],
                ['reason' => $validated['reason'], 'created_by' => Auth::id()]
            );

            if ($flag->wasRecentlyCreated) {
                RepairAudit::log('imei_flagged', $flag,
                    "IMEI/serial …".mb_substr($normalized, -4)." flagged: {$validated['reason']}",
                    null, ['reason' => $validated['reason']], 'ImeiFlag');
            }

            return $flag;
        });

        return response()->json([
            'message' => $flag->wasRecentlyCreated ? __('Serial flagged.') : __('That serial is already flagged.'),
            'data' => $flag,
        ], $flag->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(RepImeiFlag $imeiFlag): JsonResponse
    {
        \App\Support\BranchScope::assertCanViewCompanyLevel();
        \Illuminate\Support\Facades\DB::transaction(function () use ($imeiFlag) {
            RepairAudit::log('imei_unflagged', $imeiFlag,
                'IMEI/serial …'.mb_substr($imeiFlag->serial_imei, -4).' removed from the flag list',
                ['reason' => $imeiFlag->reason], null, 'ImeiFlag');

            $imeiFlag->delete();
        });

        return response()->json(['message' => __('Flag removed.')]);
    }
}
