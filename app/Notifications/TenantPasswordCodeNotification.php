<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class TenantPasswordCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $code,
        private readonly string $purpose,
        private readonly string $targetName,
        private readonly string $shopName,
        private readonly int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $action = match ($this->purpose) {
            'forgot' => 'reset your password',
            'self_change' => 'change your password',
            'staff_reset' => 'reset a staff member’s password',
            'email_change' => 'change your account email',
        };

        return (new MailMessage)
            ->subject('Security code for '.$this->shopName)
            ->greeting('Security code for '.$this->shopName)
            ->line('A request was made to '.$action.' for '.$this->targetName.'.')
            ->line('Your six-digit code is: '.$this->code)
            ->line('This code expires in '.$this->expiresInMinutes.' minutes and can be used once.')
            ->line('If you did not request this action, ignore this message and do not share the code.');
    }
}
