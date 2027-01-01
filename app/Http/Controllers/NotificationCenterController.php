<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class NotificationCenterController extends Controller
{
    /**
     * Fetch all notifications for the authenticated user, paginated.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $blockedIds = $user->blockedEitherWayUserIds();

            $notificationsQuery = $user->notifications();
            $this->excludeBlockedActors($notificationsQuery, $blockedIds);
            $notifications = $notificationsQuery->paginate(20);

            $unreadQuery = $user->unreadNotifications();
            $this->excludeBlockedActors($unreadQuery, $blockedIds);
            $unreadCount = $unreadQuery->count();

            return response()->json([
                'success' => true,
                'data' => [
                    'notifications' => $notifications->items(),
                    'pagination' => [
                        'current_page' => $notifications->currentPage(),
                        'last_page' => $notifications->lastPage(),
                        'per_page' => $notifications->perPage(),
                        'total' => $notifications->total(),
                        'has_more' => $notifications->hasMorePages(),
                    ],
                    'unread_count' => $unreadCount,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Notification Center Fetch Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch notifications.',
            ], 500);
        }
    }

    /**
     * Mark a specific notification as read.
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        try {
            $user = $request->user();

            // Ensure we are casting the ID to string for UUID matching
            $notificationId = (string) $id;

            $notification = $user->notifications()->where('id', $notificationId)->first();

            if ($notification) {
                $notification->markAsRead();

                $unreadQuery = $user->unreadNotifications();
                $this->excludeBlockedActors($unreadQuery, $user->blockedEitherWayUserIds());

                return response()->json([
                    'success' => true,
                    'message' => 'Notification marked as read.',
                    'unread_count' => $unreadQuery->count(),
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Notification not found.',
            ], 404);

        } catch (\Exception $e) {
            Log::error('Notification Mark As Read Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark notification as read.',
            ], 500);
        }
    }

    /**
     * Mark all notifications as read.
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $unreadQuery = $user->unreadNotifications();
            $this->excludeBlockedActors($unreadQuery, $user->blockedEitherWayUserIds());
            $unreadQuery->get()->markAsRead();

            return response()->json([
                'success' => true,
                'message' => 'All notifications marked as read.',
                'unread_count' => 0,
            ]);
        } catch (\Exception $e) {
            Log::error('Notification Mark All As Read Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark notifications as read.',
            ], 500);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\MorphMany<\Illuminate\Notifications\DatabaseNotification, \App\Models\User>  $query
     * @param  list<int>  $blockedIds
     */
    private function excludeBlockedActors($query, array $blockedIds): void
    {
        if ($blockedIds === []) {
            return;
        }

        foreach (['commenter_id', 'sender_id', 'joiner_id', 'inviter_id'] as $key) {
            $query->where(function ($visible) use ($key, $blockedIds) {
                $visible->whereNull('data->'.$key)
                    ->orWhereNotIn('data->'.$key, $blockedIds);
            });
        }
    }
}
