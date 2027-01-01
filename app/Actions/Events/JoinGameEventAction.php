<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\Community;
use App\Models\Conversation;
use App\Models\GameEvent;
use App\Models\User;
use App\Notifications\GameJoinedNotification;
use App\Support\CommunityMembership;
use Illuminate\Support\Facades\DB;

class JoinGameEventAction
{
    /**
     * @return array{success: bool, message: string, status?: int, data?: array}
     */
    public function execute(GameEvent $event, User $user): array
    {
        return DB::transaction(function () use ($event, $user) {
            $event = GameEvent::query()->whereKey($event->id)->lockForUpdate()->first() ?? $event;

            if ($event->cancelled_at) {
                return [
                    'success' => false,
                    'message' => 'This game has been cancelled',
                ];
            }

            $organiser = User::find($event->organiser_id);
            if ($organiser && $user->hasBlockedOrIsBlockedBy($organiser)) {
                return [
                    'success' => false,
                    'status' => 403,
                    'message' => 'You cannot join this game because of a block between you and the organiser.',
                ];
            }

            // Check if user is already participating
            $participant = $event->participants()->where('user_id', $user->id)->first();

            if (! $participant) {
                $confirmedCount = $event->participants()->wherePivot('is_waiting', false)->count();

                // Check if event is full
                if ($event->max_participants && $confirmedCount >= $event->max_participants) {
                    if (! $event->waiting_list_enabled) {
                        return [
                            'success' => false,
                            'message' => 'Event is full and waiting list is disabled',
                        ];
                    }
                    // Add to waiting list
                    $event->participants()->attach($user->id, ['is_waiting' => true]);
                    $this->addToCommunityChat($event, $user);

                    return [
                        'success' => true,
                        'message' => 'Added to waiting list',
                    ];
                }

                $event->participants()->attach($user->id, ['is_waiting' => false]);
                $this->addToCommunityChat($event, $user);
            } else {
                if ($participant->pivot->is_waiting) {
                    return [
                        'success' => true,
                        'message' => 'You are on the waiting list',
                    ];
                }

                return [
                    'success' => false,
                    'message' => 'You have already joined this event',
                ];
            }

            // Create or get game chat between organiser and joiner
            $conversation = $this->getOrCreateDirectChat($event, $user);

            // Notify Organiser that someone joined their game
            if ($organiser && $organiser->id !== $user->id) {
                $organiser->notify(new GameJoinedNotification($event->loadMissing('gameType'), $user));
            }

            return [
                'success' => true,
                'message' => 'Successfully joined the event',
                'data' => [
                    'conversation_id' => $conversation ? $conversation->id : null,
                ],
            ];
        });
    }

    protected function addToCommunityChat(GameEvent $event, User $user): void
    {
        if ($event->community_id) {
            $community = Community::find($event->community_id);
            if ($community) {
                CommunityMembership::ensureMember($user, $community);
            }

            if (! CommunityMembership::isMember($user, (int) $event->community_id)) {
                return;
            }

            $communityConversation = Conversation::where('type', 'community')
                ->where('context_id', $event->community_id)
                ->orderBy('id')
                ->first();

            if ($communityConversation && ! $communityConversation->participants()->where('users.id', $user->id)->exists()) {
                $communityConversation->participants()->attach($user->id);
            }
        }
    }

    protected function getOrCreateDirectChat(GameEvent $event, User $user): ?Conversation
    {
        $organiserId = $event->organiser_id;

        // processing logic: if user is organiser, return generic success without chat creation
        // (This matches original controller logic edge case)
        if ($user->id === $organiserId) {
            return null;
        }

        $otherUserId = $organiserId;

        $conversation = Conversation::where('type', 'direct')
            ->where('context_id', $event->id)
            ->whereHas('participants', fn ($q) => $q->where('users.id', $otherUserId))
            ->whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
            ->first();

        if (! $conversation) {
            $conversation = Conversation::create([
                'type' => 'direct',
                'name' => null,
                'context_id' => $event->id,
            ]);
            $conversation->participants()->attach([$otherUserId, $user->id]);

            $joinerName = $user->full_name;
            $guidelines = "This game is not confirmed until agreed in chat by both players involved.\n"
                ."Any court fee should be discussed and shared if the creator allows it.\n"
                .'Please communicate early if plans change.';
            $systemContent = $joinerName.' joined the game!'."\n\n".$guidelines;

            $systemMessage = $conversation->messages()->create([
                'user_id' => $user->id,
                'content' => $systemContent,
            ]);
            $conversation->update(['last_message_id' => $systemMessage->id]);
        }

        return $conversation;
    }
}
