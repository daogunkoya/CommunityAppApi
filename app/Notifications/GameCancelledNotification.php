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
        $gameName = $this->gameName();

        return [
            'type' => 'game_cancelled',
            'game_event_id' => $this->event->id,
            'game_id' => $this->event->id,
            'title' => $this->event->title ?: $gameName,
            'reason' => $this->reason,
            'body' => $this->bodyText($gameName),
            'url' => '/game/'.$this->event->id,
        ];
    }

    private function gameName(): string
    {
        if ($this->event->title) {
            return $this->event->title;
        }

        $sport = $this->event->gameType?->name;

        return $sport ? $sport.' Game' : 'Game';
    }

    private function bodyText(string $gameName): string
    {
        $body = $gameName.' was cancelled';

        if ($this->organiserDeletedAccount()) {
            return $body.' because the organiser deleted their account.';
        }

        if ($this->reason) {
            return $body.'. '.$this->reason;
        }

        return $body.'.';
    }

    private function organiserDeletedAccount(): bool
    {
        $haystack = strtolower(trim(($this->reason ?? '').' '.($this->event->cancellation_reason ?? '')));

        return str_contains($haystack, 'organiser')
            && str_contains($haystack, 'account')
            && (str_contains($haystack, 'deleted') || str_contains($haystack, 'closed'));
    }
}
