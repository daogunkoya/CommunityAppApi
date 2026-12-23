<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\GameEvent;
use App\Models\User;

class LeaveGameEventAction
{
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

        // Check if user is participating
        if (! $event->participants()->where('user_id', $user->id)->exists()) {
            return [
                'success' => false,
                'message' => 'Not participating in this event',
            ];
        }

        $event->participants()->detach($user->id);

        return [
            'success' => true,
            'message' => 'Successfully left the event',
        ];
    }
}
