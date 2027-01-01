<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Tournament;
use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TournamentUpdatedNotification extends Notification
{
    use NotificationDispatcher;
    use Queueable;

    /**
     * @param  array<int, string>  $changes
     */
    public function __construct(
        protected Tournament $tournament,
        protected array $changes,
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
            ->subject($this->tournament->name.' was updated')
            ->view('emails.tournament-updated', [
                'first_name' => $notifiable->first_name,
                'tournament_name' => $this->tournament->name,
                'changes' => $this->changes,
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
            'title' => 'Tournament updated',
            'body' => $this->tournament->name.' changed: '.implode(', ', $this->changes),
            'type' => 'tournament_updated',
            'tournament_id' => $this->tournament->id,
            'url' => '/tournament/'.$this->tournament->id,
            'changes' => $this->changes,
        ];
    }
}
