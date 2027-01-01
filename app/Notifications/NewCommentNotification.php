<?php

namespace App\Notifications;

use App\Traits\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewCommentNotification extends Notification
{
    use NotificationDispatcher, Queueable;

    protected $commenter;

    protected $contextName;

    protected $contextUrl;

    protected $contextType;

    protected $contextId;

    /**
     * Create a new notification instance.
     *
     * $contextUrl is kept for existing web clients. Structured type + id let
     * mobile clients route without depending on that path.
     */
    public function __construct($commenter, $contextName, $contextUrl, $contextType = null, $contextId = null)
    {
        $this->commenter = $commenter;
        $this->contextName = $contextName;
        $this->contextUrl = $contextUrl;
        $this->contextType = $contextType;
        $this->contextId = $contextId;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->getChannelsBasedOnPreference($notifiable, 'discussions');
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->commenter->first_name} left a comment on '{$this->contextName}'")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("{$this->commenter->full_name} has just replied to your post on MatchGrinder.")
            ->action('View Comment', url($this->contextUrl))
            ->line('Tap above to read their message and join the conversation!');
    }

    /**
     * Get the Expo Push representation of the notification.
     */
    public function toExpoPush(object $notifiable): array
    {
        return [
            'title' => 'New Reply',
            'body' => "{$this->commenter->first_name} commented on '{$this->contextName}'",
            'data' => $this->payloadData(),
            'sound' => 'default',
            'badge' => 1,
        ];
    }

    /**
     * Get the array representation of the notification for the database.
     */
    public function toArray(object $notifiable): array
    {
        return array_merge([
            'title' => 'New Reply',
            'body' => "{$this->commenter->first_name} commented on '{$this->contextName}'",
            'commenter_id' => $this->commenter->id,
        ], $this->payloadData());
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadData(): array
    {
        $data = [
            'type' => 'new_comment',
            'url' => $this->contextUrl,
        ];

        if ($this->contextType === 'game' && $this->contextId) {
            $data['game_id'] = $this->contextId;
            $data['target_type'] = 'game';
            $data['target_id'] = $this->contextId;
        }

        if ($this->contextType === 'discussion' && $this->contextId) {
            $data['discussion_id'] = $this->contextId;
            $data['target_type'] = 'discussion';
            $data['target_id'] = $this->contextId;
        }

        return $data;
    }
}
