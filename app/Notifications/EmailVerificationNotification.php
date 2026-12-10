<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationNotification extends Notification
{
    use Queueable;

    protected string $token;

    public function __construct(string $token)
    {
        $this->token = $token;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $spaUrl = \App\Support\FrontendUrl::base();
        $verificationUrl = rtrim($spaUrl, '/').'/verify-email?'.http_build_query([
            'id' => $notifiable->getKey(),
            'token' => $this->token,
        ]);

        return (new MailMessage)
            ->subject('Verify Your Email Address - MatchGrinder')
            ->view('emails.verify-email', [
                'first_name' => $notifiable->first_name,
                'verification_url' => $verificationUrl,
                'email' => $notifiable->email,
            ]);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'token' => $this->token,
            'email' => $notifiable->email,
        ];
    }
}
