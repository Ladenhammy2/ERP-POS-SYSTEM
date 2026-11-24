<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class NotificationController extends Controller
{
    use SortsTable;

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        $query = $this->inboxQuery($user);

        // Company-scoped rows only surface while that company is active —
        // a user in several tenants must not see company B's alerts while
        // working in company A. The dedicated column is authoritative; the
        // JSON key is kept as a read-fallback for rows written between the
        // column landing and the NotificationSent listener taking over.
        // Rows with neither are user-level (security/system) and always show.

        if ($request->filled('status')) {
            if ($request->status === 'read') {
                $query->whereNotNull('notifications.read_at');
            } elseif ($request->status === 'unread') {
                $query->whereNull('notifications.read_at');
            }
        }

        if ($request->filled('type')) {
            if ($request->type === 'meeting') {
                $query->whereNotNull('notifications.data->meeting_date');
            } elseif ($request->type === 'general') {
                $query->whereNull('notifications.data->meeting_date');
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('notifications.type', 'like', "%{$search}%")
                    ->orWhere('notifications.data->title', 'like', "%{$search}%")
                    ->orWhere('notifications.data->message', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'created_at' => 'notifications.created_at',
            'read_at' => 'notifications.read_at',
            'status' => 'notifications.read_at',
            'type' => 'notifications.type',
        ], 'notifications.created_at');

        $perPage = TableParams::perPage($request, 20);
        $notifications = $query->paginate($perPage);
        $notifications->through(function ($n) {
            return [
                'id' => $n->id,
                'type' => $n->type,
                'data' => $n->data,
                'read_at' => $n->read_at,
                'created_at' => $n->created_at,
            ];
        });

        $unread = $this->inboxQuery($user)->whereNull('notifications.read_at');

        return response()->json(array_merge($notifications->toArray(), [
            'unread_count' => $unread->count(),
        ]));
    }

    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $this->inboxQuery($user)->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        $notification->markAsRead();

        return response()->json(['message' => __('Notification marked as read.')]);
    }

    public function markAllAsRead(?array $ids = null): JsonResponse
    {
        $user = Auth::user();

        // The bell only shows this company's rows (plus user-level ones) —
        // "mark all" clears exactly that set. Foreign-company alerts stay
        // unread until the user switches companies and sees them.
        $updated = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $ids) {
            $query = $this->inboxQuery($user)->whereNull('notifications.read_at');
            if ($ids === null) return $query->update(['read_at' => now()]);
            $count = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $count += (clone $query)->whereIn('notifications.id', $chunk)->update(['read_at' => now()]);
            }
            return $count;
        });

        return response()->json(['message' => __('All notifications marked as read.'), 'updated_count' => $updated]);
    }

    public function markAsUnread(string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $this->inboxQuery($user)->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        $notification->markAsUnread();

        return response()->json(['message' => __('Notification marked as unread.')]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $this->inboxQuery($user)->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => __('Notification not found.')], 404);
        }

        // Security-flagged alerts are part of the audit trail — a
        // compromised account must not be able to hide its own alerts.
        if (data_get($notification->data, 'security')) {
            return response()->json([
                'message' => __('Security alerts cannot be deleted — they form part of the audit trail.'),
            ], 422);
        }

        $notification->delete();

        return response()->json(['message' => __('Notification deleted.')]);
    }

    /**
     * R1 — company visibility for a notification row: the dedicated
     * `company_id` column is authoritative; rows stamped before it existed
     * (or written in the listener gap) fall back to `data->company_id`.
     * NULL in both = user-level alert, visible in every company context.
     */
    public function inboxQuery($user)
    {
        $query = $user->notifications()->reorder();
        $companyId = (int) session('current_company_id');
        if (! $companyId) {
            return $query->whereNull('notifications.company_id')->whereNull('notifications.data->company_id');
        }
        abort_unless($user->accessibleCompanies()->contains('id', $companyId), 403, 'Company not accessible.');
        $query->where(fn ($q) => $this->scopeToCompany($q, $companyId));
        $ids = $user->accessibleBranchIds($companyId);
        $pin = session('current_branch_id');
        if ($pin) {
            \App\Support\BranchScope::assertCanAccess((int) $pin);
            $ids = [(int) $pin];
        }
        $ids ??= \App\Models\Branch::where('company_id', $companyId)->pluck('id')->all();
        $query->where(fn ($q) => $q->whereNull('notifications.data->branch_id')->orWhereIn('notifications.data->branch_id', $ids));
        return $query;
    }

    private function scopeToCompany($query, int $companyId): void
    {
        $query->where(function ($w) use ($companyId) {
            $w->where('notifications.company_id', $companyId)
                ->orWhere(fn ($x) => $x
                    ->whereNull('notifications.company_id')
                    ->where('notifications.data->company_id', $companyId))
                ->orWhere(fn ($x) => $x
                    ->whereNull('notifications.company_id')
                    ->whereNull('notifications.data->company_id'));
        });
    }
}
