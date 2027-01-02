<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class EcosystemNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $title,
        public string $message,
        public ?string $actionUrl = null,
        public string $category = 'general',
        public array $metadata = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'action_url' => $this->actionUrl,
            'category' => $this->category,
            'metadata' => $this->metadata,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage())
            ->from(config('mail.from.address', 'no-reply@chachaprime.com'), config('mail.from.name', 'CHACHA Marketplace'))
            ->subject('CHACHA: '.$this->title)
            ->greeting('Hello '.($notifiable->name ?? 'CHACHA user').',')
            ->line($this->message)
            ->salutation('CHACHA Marketplace');

        if ($this->actionUrl && Str::startsWith($this->actionUrl, ['/'])) {
            $mail->action('Open CHACHA dashboard', url($this->actionUrl));
        }

        return $mail;
    }
}
