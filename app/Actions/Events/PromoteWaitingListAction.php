<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\GameEvent;
use App\Models\User;
use App\Notifications\GameWaitingListPromotedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PromoteWaitingListAction
{
    /**
     * Promote the earliest waiting-list users into confirmed places.
     *
     * @return list<int> Promoted user ids
     */
    public function execute(GameEvent $event): array
    {
        return DB::transaction(function () use ($event) {
            $locked = GameEvent::query()->whereKey($event->id)->lockForUpdate()->first();

            if (! $locked || $locked->cancelled_at) {
                return [];
            }

            $promotedIds = [];
            $promotedUsers = [];

            while ($this->hasOpenPlace($locked)) {
                $waiting = $locked->participants()
                    ->wherePivot('is_waiting', true)
                    ->orderBy('game_event_participants.id')
                    ->get();

                $next = $waiting->first(function (User $user) use ($locked) {
                    $organiser = User::find($locked->organiser_id);

                    return ! $organiser || ! $user->hasBlockedOrIsBlockedBy($organiser);
                });

                if (! $next) {
                    break;
                }

                $locked->participants()->updateExistingPivot($next->id, ['is_waiting' => false]);
                $promotedIds[] = $next->id;
                $promotedUsers[] = $next;
            }

            $gameId = $locked->id;
            DB::afterCommit(function () use ($promotedUsers, $gameId) {
                $game = GameEvent::query()->with('gameType')->find($gameId);
                if (! $game) {
                    return;
                }

                foreach ($promotedUsers as $promotedUser) {
                    try {
                        $promotedUser->notify(new GameWaitingListPromotedNotification($game));
                    } catch (\Throwable $e) {
                        Log::error('Waiting list promotion notification failed: '.$e->getMessage());
                    }
                }
            });

            return $promotedIds;
        });
    }

    private function hasOpenPlace(GameEvent $event): bool
    {
        if (! $event->max_participants) {
            return $event->participants()->wherePivot('is_waiting', true)->exists();
        }

        $confirmed = $event->participants()->wherePivot('is_waiting', false)->count();

        return $confirmed < $event->max_participants;
    }
}
