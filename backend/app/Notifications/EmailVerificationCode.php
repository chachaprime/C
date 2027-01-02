<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailVerificationCode extends Notification
{
    public function __construct(public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->from(config('mail.from.address', 'no-reply@chachaprime.com'), config('mail.from.name', 'CHACHA Marketplace'))
            ->subject('CHACHA email verification code')
            ->greeting('Hello '.($notifiable->name ?? 'CHACHA user').',')
            ->line('Use this one-time code to verify your CHACHA account:')
            ->line('**'.$this->code.'**')
            ->line('This code expires in 10 minutes. Do not share it with anyone.')
            ->salutation('CHACHA Marketplace');
    }
}
