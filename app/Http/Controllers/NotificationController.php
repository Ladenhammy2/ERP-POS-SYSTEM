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
        $query = $user->notifications();

        // Company-scoped rows only surface while that company is active —
        // a user in several tenants must not see company B's alerts while
        // working in company A. The dedicated column is authoritative; the
        // JSON key is kept as a read-fallback for rows written between the
        // column landing and the NotificationSent listener taking over.
        // Rows with neither are user-level (security/system) and always show.
        $companyId = session('current_company_id');
        if ($companyId) {
            $query->where(fn ($q) => $this->scopeToCompany($q, $companyId));
        }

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

        $unread = $user->unreadNotifications();
        if ($companyId) {
            $unread->where(fn ($q) => $this->scopeToCompany($q, $companyId));
        }

        return response()->json(array_merge($notifications->toArray(), [
            'unread_count' => $unread->count(),
        ]));
    }

    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $user->notifications()->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        $notification->markAsRead();

        return response()->json(['message' => 'Notification marked as read.']);
    }

    public function markAllAsRead(): JsonResponse
    {
        $user = Auth::user();

        // The bell only shows this company's rows (plus user-level ones) —
        // "mark all" clears exactly that set. Foreign-company alerts stay
        // unread until the user switches companies and sees them.
        $unread = $user->unreadNotifications();
        if ($companyId = session('current_company_id')) {
            $unread->where(fn ($q) => $this->scopeToCompany($q, $companyId));
        }
        $unread->get()->markAsRead();

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    public function markAsUnread(string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $user->notifications()->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        $notification->markAsUnread();

        return response()->json(['message' => 'Notification marked as unread.']);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $notification = $user->notifications()->where('id', $id)->first();

        if (!$notification) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        // Security-flagged alerts are part of the audit trail — a
        // compromised account must not be able to hide its own alerts.
        if (data_get($notification->data, 'security')) {
            return response()->json([
                'message' => 'Security alerts cannot be deleted — they form part of the audit trail.',
            ], 422);
        }

        $notification->delete();

        return response()->json(['message' => 'Notification deleted.']);
    }

    /**
     * R1 — company visibility for a notification row: the dedicated
     * `company_id` column is authoritative; rows stamped before it existed
     * (or written in the listener gap) fall back to `data->company_id`.
     * NULL in both = user-level alert, visible in every company context.
     */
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
