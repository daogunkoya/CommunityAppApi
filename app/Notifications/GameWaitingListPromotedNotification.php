<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\GameEvent;
use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GameWaitingListPromotedNotification extends Notification
{
    use NotificationDispatcher;
    use Queueable;

    public function __construct(
        protected GameEvent $gameEvent,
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
            ->subject("You're in! A place opened in {$gameName}")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("A place opened in {$gameName} and you have been moved from the waiting list.")
            ->action('View Game Details', url("/games/{$this->gameEvent->id}"));
    }

    /**
     * @return array<string, mixed>
     */
    public function toExpoPush(object $notifiable): array
    {
        return [
            'title' => "You're in!",
            'body' => "A place opened in {$this->gameName()} and you have been moved from the waiting list.",
            'data' => [
                'type' => 'game_waiting_list_promoted',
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
            'title' => "You're in!",
            'body' => "A place opened in {$this->gameName()} and you have been moved from the waiting list.",
            'type' => 'game_waiting_list_promoted',
            'game_id' => $this->gameEvent->id,
            'target_type' => 'game',
            'target_id' => $this->gameEvent->id,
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
