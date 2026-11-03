<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CentralAdministratorEmailCodeNotification extends Notification
{
    public function __construct(private readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Confirm shop administrator email change')
            ->line('A request was made from your platform administrator account to change a shop administrator login email.')
            ->line('Your six-digit code is: '.$this->code)
            ->line('This code expires in 10 minutes and can be used once. Do not share it.')
            ->line('If you did not request this change, contact platform support.');
    }
}
