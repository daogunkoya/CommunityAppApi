<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Tournament;
use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TournamentCancelledNotification extends Notification
{
    use NotificationDispatcher;
    use Queueable;

    public function __construct(
        protected Tournament $tournament,
        protected ?string $reason = null,
    ) {}

    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return $this->getChannelsBasedOnPreference($notifiable, 'tournaments', ['database', 'mail']);
    }

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $tournamentUrl = config('app.frontend_url', config('app.url')).'/tournaments/'.$this->tournament->id;

        return (new MailMessage)
            ->subject($this->tournament->name.' has been cancelled')
            ->view('emails.tournament-cancelled', [
                'first_name' => $notifiable->first_name,
                'tournament_name' => $this->tournament->name,
                'reason' => $this->reason,
                'tournament_url' => $tournamentUrl,
            ]);
    }

    /**
     * @param  mixed  $notifiable
     * @return array<string, mixed>
     */
    public function toArray($notifiable): array
    {
        return [
            'title' => 'Tournament cancelled',
            'body' => $this->reason
                ? "{$this->tournament->name} was cancelled. {$this->reason}"
                : "{$this->tournament->name} was cancelled.",
            'type' => 'tournament_cancelled',
            'tournament_id' => $this->tournament->id,
            'url' => '/tournament/'.$this->tournament->id,
            'reason' => $this->reason,
        ];
    }
}
