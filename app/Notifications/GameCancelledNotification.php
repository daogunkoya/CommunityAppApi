<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\GameEvent;
use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GameCancelledNotification extends Notification
{
    use NotificationDispatcher;
    use Queueable;

    public function __construct(
        protected GameEvent $event,
        protected ?string $reason = null,
    ) {}

    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return $this->getChannelsBasedOnPreference($notifiable, 'games', ['database', 'mail']);
    }

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $title = $this->event->title ?: 'Game';

        return (new MailMessage)
            ->subject($title.' has been cancelled')
            ->line($this->reason
                ? $title.' was cancelled. '.$this->reason
                : $title.' was cancelled. The game is no longer going ahead.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'game_cancelled',
            'game_event_id' => $this->event->id,
            'title' => $this->event->title,
            'reason' => $this->reason,
        ];
    }
}
