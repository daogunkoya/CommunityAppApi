<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\GameEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LeaveGameEventAction
{
    public function __construct(
        protected PromoteWaitingListAction $promoteWaitingList,
    ) {}

    /**
     * @return array{success: bool, message: string}
     */
    public function execute(GameEvent $event, User $user): array
    {
        if ($event->organiser_id === $user->id) {
            return [
                'success' => false,
                'message' => 'The organiser cannot leave their own event',
            ];
        }

        return DB::transaction(function () use ($event, $user) {
            $locked = GameEvent::query()->whereKey($event->id)->lockForUpdate()->first() ?? $event;

            $participant = $locked->participants()->where('user_id', $user->id)->first();

            if (! $participant) {
                return [
                    'success' => false,
                    'message' => 'Not participating in this event',
                ];
            }

            $wasConfirmed = ! (bool) $participant->pivot->is_waiting;

            $locked->participants()->detach($user->id);

            if ($wasConfirmed) {
                $this->promoteWaitingList->execute($locked);
            }

            return [
                'success' => true,
                'message' => 'Successfully left the event',
            ];
        });
    }
}
