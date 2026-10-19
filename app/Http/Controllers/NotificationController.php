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

        return response()->json(array_merge($notifications->toArray(), [
            'unread_count' => $user->unreadNotifications()->count(),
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

        $user->unreadNotifications->markAsRead();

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
}
