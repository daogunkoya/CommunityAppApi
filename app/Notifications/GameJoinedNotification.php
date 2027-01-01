<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\GameEvent;
use App\Models\User;
use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GameJoinedNotification extends Notification
{
    use NotificationDispatcher;
    use Queueable;

    public function __construct(
        protected GameEvent $gameEvent,
        protected User $joiner,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->getChannelsBasedOnPreference($notifiable, 'games');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $gameName = $this->gameName();

        return (new MailMessage)
            ->subject("{$this->joiner->first_name} joined your game")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("{$this->joiner->full_name} joined {$gameName}.")
            ->action('View Game Details', url("/games/{$this->gameEvent->id}"));
    }

    /**
     * @return array<string, mixed>
     */
    public function toExpoPush(object $notifiable): array
    {
        return [
            'title' => 'Player joined your game',
            'body' => "{$this->joiner->first_name} joined {$this->gameName()}.",
            'data' => [
                'type' => 'game_joined',
                'game_id' => $this->gameEvent->id,
                'target_type' => 'game',
                'target_id' => $this->gameEvent->id,
                'url' => "/games/{$this->gameEvent->id}",
            ],
            'sound' => 'default',
            'badge' => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Player joined your game',
            'body' => "{$this->joiner->first_name} joined {$this->gameName()}.",
            'type' => 'game_joined',
            'game_id' => $this->gameEvent->id,
            'target_type' => 'game',
            'target_id' => $this->gameEvent->id,
            'joiner_id' => $this->joiner->id,
            'url' => "/games/{$this->gameEvent->id}",
        ];
    }

    private function gameName(): string
    {
        if ($this->gameEvent->title) {
            return $this->gameEvent->title;
        }

        $sport = $this->gameEvent->gameType->name ?? null;

        return $sport ? $sport.' Game' : 'your game';
    }
}
