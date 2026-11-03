<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AdministratorEmailConfirmationNotification extends Notification
{
    public function __construct(private readonly string $url, private readonly string $shopName, private readonly string $email) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Confirm your shop administrator email')
            ->line('An authorized request proposes '.$this->email.' as the administrator login and recovery address for '.$this->shopName.'.')
            ->line('Your existing login email stays active until you confirm. This link expires in 30 minutes.')
            ->action('Review and confirm email', $this->url)
            ->line('Open the page and press Confirm to accept. If you did not expect this request, ignore this message.');
    }
}
