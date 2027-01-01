<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TypingIndicator;
use App\Models\User;
use App\Support\CommunityMembership;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    /**
     * Get all conversations for the authenticated user
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $perPage = (int) $request->get('per_page', 20);

        $memberCommunityIds = $user->communities()
            ->wherePivot('is_active', true)
            ->pluck('communities.id');

        $blockedIds = $user->blockedEitherWayUserIds();

        $conversations = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })
            ->where(function ($query) use ($memberCommunityIds, $user) {
                $query->where('type', '!=', 'community')
                    ->orWhere(function ($communityChat) use ($memberCommunityIds) {
                        $communityChat->where('type', 'community')
                            ->whereIn('context_id', $memberCommunityIds);
                    })
                    ->orWhere(function ($orphanCommunityChat) use ($user) {
                        $orphanCommunityChat->where('type', 'community')
                            ->whereNull('context_id')
                            ->whereHas('participants', function ($participants) use ($user) {
                                $participants->where('users.id', $user->id);
                            });
                    });
            })
            ->with(['participants', 'lastMessage'])
            ->withCount([
                'messages as unread_count' => function ($query) use ($user, $blockedIds) {
                    $query->where('user_id', '!=', $user->id)
                        ->whereNull('read_at');
                    $this->excludeBlockedSenders($query, $blockedIds);
                },
            ])
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        $formattedConversations = collect($conversations->items())->map(function ($conversation) use ($user) {
            return $this->formatConversation($conversation, $user, (int) $conversation->unread_count);
        });

        return response()->json([
            'success' => true,
            'data' => $formattedConversations,
            'pagination' => [
                'current_page' => $conversations->currentPage(),
                'has_more' => $conversations->hasMorePages(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
            ],
            'unread_total' => $user->unread_notifications_count ?? 0, // Optional: top level unread count
        ]);
    }

    /**
     * Get a single conversation by ID (must be a participant)
     */
    public function show(Request $request, $conversationId)
    {
        $user = $request->user();
        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })
            ->with(['participants', 'lastMessage'])
            ->withCount([
                'messages as unread_count' => function ($query) use ($user) {
                    $query->where('user_id', '!=', $user->id)
                        ->whereNull('read_at');
                    $this->excludeBlockedSenders($query, $user->blockedEitherWayUserIds());
                },
            ])
            ->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatConversation($conversation, $user, (int) $conversation->unread_count),
        ]);
    }

    /**
     * Create a new conversation
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            // Community chats ignore participant_ids, including invalid ids.
            if ($request->input('type') === 'community') {
                $request->replace(collect($request->all())->except('participant_ids')->all());
            }

            $data = $request->validate([
                'type' => 'required|in:direct,group,community',
                'name' => 'nullable|string|max:255',
                'participant_ids' => 'required_if:type,direct,group|array',
                'participant_ids.*' => 'integer|exists:users,id',
                'context_id' => 'required_if:type,community|prohibited_unless:type,community|integer',
            ]);

            if ($data['type'] === 'community') {
                $community = Community::find($data['context_id']);
                if (! $community) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Validation failed',
                        'errors' => ['context_id' => ['The selected community does not exist.']],
                    ], 422);
                }

                if (! CommunityMembership::isMember($user, (int) $community->id)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You must be a member of this community to open its chat.',
                    ], 403);
                }

                $existingCommunityChat = Conversation::query()
                    ->where('type', 'community')
                    ->where('context_id', $community->id)
                    ->orderBy('id')
                    ->first();

                if ($existingCommunityChat) {
                    if (! $existingCommunityChat->participants()->where('users.id', $user->id)->exists()) {
                        $existingCommunityChat->participants()->attach($user->id);
                    }

                    return response()->json([
                        'success' => true,
                        'data' => $this->formatConversation($existingCommunityChat->load(['participants', 'lastMessage']), $user),
                    ]);
                }
            }

            if (in_array($data['type'], ['direct', 'group'], true) && isset($data['participant_ids'])) {
                foreach ($data['participant_ids'] as $participantId) {
                    if ($user->hasBlockedOrIsBlockedBy((int) $participantId)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'You cannot start a conversation with this user because of a block.',
                        ], 403);
                    }
                }
            }

            // For direct conversations, check if one already exists
            if ($data['type'] === 'direct' && isset($data['participant_ids']) && count($data['participant_ids']) === 1) {
                $existingConversation = Conversation::whereHas('participants', function ($query) use ($user) {
                    $query->where('users.id', $user->id);
                })->whereHas('participants', function ($query) use ($data) {
                    $query->where('users.id', $data['participant_ids'][0]);
                })->where('type', 'direct')->first();

                if ($existingConversation) {
                    return response()->json([
                        'success' => true,
                        'data' => $this->formatConversation($existingConversation, $user),
                    ]);
                }
            }

            $conversation = Conversation::create([
                'type' => $data['type'],
                'name' => $data['type'] === 'direct' ? null : ($data['name'] ?? ($data['type'] === 'community' ? 'Community Chat' : 'Group Chat')),
                'context_id' => $data['type'] === 'community' ? ($data['context_id'] ?? null) : null,
            ]);

            // Community chats ignore submitted participant_ids and add only the caller.
            // Membership is already enforced above.
            $participantIds = $data['type'] === 'community'
                ? [$user->id]
                : array_merge([$user->id], $data['participant_ids'] ?? []);
            $conversation->participants()->attach($participantIds);

            return response()->json([
                'success' => true,
                'data' => $this->formatConversation($conversation, $user),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Error creating conversation: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to create conversation',
            ], 500);
        }
    }

    /**
     * Get messages for a conversation
     */
    public function getMessages(Request $request, $conversationId)
    {
        $user = $request->user();
        $page = $request->get('page', 1);
        $perPage = $request->get('per_page', 50);

        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        $blockedIds = $user->blockedEitherWayUserIds();

        $messagesQuery = $conversation->messages()
            ->with('user')
            ->orderBy('created_at', 'desc');
        $this->excludeBlockedSenders($messagesQuery, $blockedIds);

        $messages = $messagesQuery->paginate($perPage, ['*'], 'page', $page);

        // Mark messages as read (only user messages, not system)
        $conversation->messages()
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $user->id)
            ->where('read_at', null)
            ->update(['read_at' => now()]);

        $formattedMessages = $messages->getCollection()->map(function ($message) use ($user) {
            $sender = $message->user
                ? [
                    'id' => $message->user->id,
                    'name' => $message->user->full_name,
                    'avatar' => $message->user->profile_picture,
                ]
                : ['id' => 0, 'name' => 'System', 'avatar' => null];

            return [
                'id' => $message->id,
                'sender' => $sender,
                'content' => $message->content,
                'created_at' => $message->created_at->toISOString(),
                'created_at_relative' => $message->created_at->diffForHumans(),
                'is_own' => $message->user_id === $user->id,
                'is_system' => (bool) ($message->is_system ?? str_contains($message->content ?? '', ' joined the game!')),
            ];
        })->reverse()->values();

        // For game conversations (direct with context), return a sticky notice (first "joined the game" message)
        $stickyNotice = null;
        if ($conversation->type === 'direct' && $conversation->context_id) {
            $joinMessage = $conversation->messages()
                ->orderBy('created_at', 'asc')
                ->first();
            if ($joinMessage && str_contains($joinMessage->content, ' joined the game!')) {
                $parts = explode("\n\n", $joinMessage->content, 2);
                $stickyNotice = [
                    'line' => $parts[0],
                    'guidelines' => isset($parts[1]) ? array_filter(explode("\n", $parts[1])) : [],
                ];
            }
        }

        // For official tournament conversations, return a sticky notice
        if ($conversation->type === 'tournament' && $conversation->context_id) {
            $stickyNotice = [
                'line' => 'Welcome to the tournament chat!',
                'guidelines' => [
                    'This is the official group for '.$conversation->name.'.',
                    'You can see all participants by tapping the header.',
                    'Be respectful and have fun!',
                ],
            ];
        }

        $payload = [
            'success' => true,
            'data' => $formattedMessages,
            'pagination' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
            'conversation' => [
                'id' => $conversation->id,
                'type' => $conversation->type,
                'unread_count' => 0,
            ],
        ];
        if ($stickyNotice !== null) {
            $payload['sticky_notice'] = $stickyNotice;
        }

        return response()->json($payload);
    }

    /**
     * Get conversation participants
     */
    public function getParticipants(Request $request, $conversationId)
    {
        $user = $request->user();

        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->with(['participants'])->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        $participants = $conversation->participants->map(function ($participant) {
            return [
                'id' => $participant->id,
                'name' => $participant->full_name,
                'avatar' => $participant->profile_picture,
                'is_online' => $participant->is_online,
                'last_seen_formatted' => $participant->last_seen_formatted,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $participants,
        ]);
    }

    /**
     * Mark a conversation as read
     */
    public function markAsRead(Request $request, $conversationId)
    {
        $user = $request->user();

        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        // Mark all unread messages as read
        $updatedCount = $conversation->messages()
            ->where('user_id', '!=', $user->id)
            ->where('read_at', null)
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => "Marked {$updatedCount} messages as read",
            'conversation' => [
                'id' => $conversation->id,
                'unread_count' => 0,
            ],
        ]);
    }

    /**
     * Send a message to a conversation
     */
    public function sendMessage(Request $request, $conversationId)
    {
        $user = $request->user();
        $data = $request->validate([
            'content' => 'required|string|max:1000',
        ]);

        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        $otherParticipants = $conversation->participants()->where('users.id', '!=', $user->id)->get();

        if ($conversation->type === 'direct') {
            foreach ($otherParticipants as $participant) {
                if ($user->hasBlockedOrIsBlockedBy($participant)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You cannot message this user because of a block.',
                    ], 403);
                }
            }
        }

        $message = $conversation->messages()->create([
            'user_id' => $user->id,
            'content' => $data['content'],
        ]);

        // Update conversation's last message
        $conversation->update(['last_message_id' => $message->id]);

        // Notify other participants. Skip anyone in a block relationship so a
        // blocked user cannot reach the other person through a group chat.
        foreach ($otherParticipants as $participant) {
            if ($user->hasBlockedOrIsBlockedBy($participant)) {
                continue;
            }

            $participant->notify(new \App\Notifications\NewMessageNotification($message, $user, $conversation));
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $message->id,
                'sender' => [
                    'id' => $user->id,
                    'name' => $user->full_name,
                    'avatar' => $user->profile_picture,
                ],
                'content' => $message->content,
                'created_at' => $message->created_at->toISOString(),
                'created_at_relative' => $message->created_at->diffForHumans(),
                'is_own' => true,
            ],
        ]);
    }

    /**
     * Format a conversation for API response
     */
    private function formatConversation($conversation, User $currentUser, ?int $unreadCount = null)
    {
        $otherParticipants = $conversation->participants->where('id', '!=', $currentUser->id);

        if ($unreadCount === null) {
            $unreadCount = $this->getUnreadCount($conversation, $currentUser);
        }

        $lastMessage = $this->visibleLastMessage($conversation, $currentUser);

        if ($conversation->type === 'direct' && $otherParticipants->count() === 1) {
            // Get the user ID directly to avoid Eloquent caching issues
            $otherUserId = $otherParticipants->first()->id;
            $participantInfo = $this->getParticipantInfoById($otherUserId);

            // Debug logging for Sarah's conversation
            if ($otherUserId == 2) {
                Log::info("Sarah conversation formatting - user_id: {$otherUserId}");
                Log::info('Sarah participant info: '.json_encode($participantInfo));
            }

            $result = [
                'id' => $conversation->id,
                'type' => $conversation->type,
                'name' => $participantInfo['name'],
                'avatar' => $participantInfo['avatar'],
                'last_message' => $this->formatLastMessage($lastMessage),
                'unread_count' => $unreadCount,
                'participants_count' => $conversation->participants->count(),
                'participant_online_status' => $participantInfo['online_status'],
                'participant_last_seen' => $participantInfo['last_seen'],
            ];

            // Debug logging for Sarah's final result
            if ($otherUserId == 2) {
                Log::info('Sarah final conversation result: '.json_encode($result));
            }

            return $result;
        }

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'name' => $conversation->name ?: 'Group Chat',
            'avatar' => null,
            'last_message' => $this->formatLastMessage($lastMessage),
            'unread_count' => $unreadCount,
            'participants_count' => $conversation->participants->count(),
            'participant_online_status' => null,
            'participant_last_seen' => null,
        ];
    }

    /**
     * Get participant information including online status by user ID
     */
    private function getParticipantInfoById($userId)
    {
        // Use direct database query to get fresh data
        $freshUser = DB::table('users')->where('id', $userId)->first();

        if (! $freshUser) {
            Log::error("User not found with ID: {$userId}");

            return [
                'name' => 'Unknown User',
                'avatar' => null,
                'online_status' => false,
                'last_seen' => 'Never',
            ];
        }

        $name = $freshUser->first_name.' '.$freshUser->last_name;
        $avatar = $freshUser->profile_picture;

        // Calculate online status manually
        $isOnline = (bool) $freshUser->is_online;
        $lastSeenAt = $freshUser->last_seen_at;

        // Calculate last seen formatted manually
        $lastSeenFormatted = $this->formatLastSeen($lastSeenAt);

        // Debug logging for Sarah
        if ($freshUser->id == 2) {
            Log::info("Sarah direct DB by ID - ID: {$freshUser->id}, Online: ".($isOnline ? 'true' : 'false').", Last seen: {$lastSeenFormatted}");
            Log::info("Sarah raw DB by ID - is_online: {$freshUser->is_online}, last_seen_at: {$freshUser->last_seen_at}");
            Log::info('Sarah final return - online_status: '.($isOnline ? 'true' : 'false').", last_seen: {$lastSeenFormatted}");
        }

        return [
            'name' => $name,
            'avatar' => $avatar,
            'online_status' => $isOnline,
            'last_seen' => $lastSeenFormatted,
        ];
    }

    /**
     * Get participant information including online status
     */
    private function getParticipantInfo(User $user)
    {
        return $this->getParticipantInfoById($user->id);
    }

    /**
     * Format last seen time
     */
    private function formatLastSeen($lastSeenAt)
    {

        if (! $lastSeenAt) {
            return 'Never';
        }

        $lastSeenCarbon = Carbon::parse($lastSeenAt);
        $diffMinutes = (int) abs(now()->diffInMinutes($lastSeenCarbon));

        if ($diffMinutes < 1) {
            return 'Just now';
        } elseif ($diffMinutes < 60) {
            return $diffMinutes.'m ago';
        } elseif ($diffMinutes < 1440) {
            // Round to nearest hour for better display
            $diffHours = (int) round(abs(now()->diffInHours($lastSeenCarbon)));

            return $diffHours.'h ago';
        } else {
            return $lastSeenCarbon->format('M j, Y');
        }
    }

    private function denyCommunityAccess(User $user, Conversation $conversation)
    {
        if (CommunityMembership::canAccessConversation($user, $conversation)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You must be a member of this community to view its chat.',
        ], 403);
    }

    /**
     * Format last message
     */
    private function formatLastMessage($lastMessage)
    {
        if (! $lastMessage) {
            return null;
        }

        return [
            'content' => $lastMessage->content,
            'time' => $lastMessage->created_at->diffForHumans(),
        ];
    }

    /**
     * Get unread count for a conversation
     */
    private function getUnreadCount(Conversation $conversation, User $currentUser)
    {
        $query = $conversation->messages()
            ->where('user_id', '!=', $currentUser->id)
            ->where('read_at', null);
        $this->excludeBlockedSenders($query, $currentUser->blockedEitherWayUserIds());

        return $query->count();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Message>|\Illuminate\Database\Eloquent\Relations\HasMany  $query
     * @param  list<int>  $blockedIds
     */
    private function excludeBlockedSenders($query, array $blockedIds): void
    {
        if ($blockedIds === []) {
            return;
        }

        $query->where(function ($visible) use ($blockedIds) {
            $visible->whereNull('user_id')
                ->orWhereNotIn('user_id', $blockedIds);
        });
    }

    private function visibleLastMessage(Conversation $conversation, User $currentUser)
    {
        $blockedIds = $currentUser->blockedEitherWayUserIds();
        $lastMessage = $conversation->lastMessage;

        if (! $lastMessage || $blockedIds === [] || ! $lastMessage->user_id || ! in_array((int) $lastMessage->user_id, $blockedIds, true)) {
            return $lastMessage;
        }

        $query = $conversation->messages()
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $this->excludeBlockedSenders($query, $blockedIds);

        return $query->first();
    }

    /**
     * Start typing indicator
     */
    public function startTyping(Request $request, $conversationId)
    {
        $user = $request->user();

        // Verify user is part of the conversation
        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        // Start typing indicator
        TypingIndicator::startTyping($user->id, $conversationId, 'conversation');

        return response()->json([
            'success' => true,
            'message' => 'Typing indicator started',
        ]);
    }

    /**
     * Stop typing indicator
     */
    public function stopTyping(Request $request, $conversationId)
    {
        $user = $request->user();

        // Verify user is part of the conversation
        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        // Stop typing indicator
        TypingIndicator::stopTyping($user->id, $conversationId, 'conversation');

        return response()->json([
            'success' => true,
            'message' => 'Typing indicator stopped',
        ]);
    }

    /**
     * Get active typing users for a conversation
     */
    public function getTypingUsers(Request $request, $conversationId)
    {
        $user = $request->user();

        // Verify user is part of the conversation
        $conversation = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        })->findOrFail($conversationId);

        if ($denied = $this->denyCommunityAccess($user, $conversation)) {
            return $denied;
        }

        // Get active typing users (excluding current user)
        $blockedIds = $user->blockedEitherWayUserIds();
        $typingUsers = TypingIndicator::getActiveTypingUsers($conversationId, 'conversation')
            ->filter(function ($typingUser) use ($user, $blockedIds) {
                return $typingUser['user_id'] !== $user->id
                    && ! in_array((int) $typingUser['user_id'], $blockedIds, true);
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => $typingUsers,
        ]);
    }
}
