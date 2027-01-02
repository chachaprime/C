<?php

namespace App\Notifications;

use App\Models\PortalApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PortalApplicationStatusNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly PortalApplication $application,
        public readonly string $message,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = str($this->application->status)->replace('_', ' ')->title()->toString();

        return (new MailMessage)
            ->from(
                (string) config('mail.from.address', 'no-reply@chachaprime.com'),
                (string) config('mail.from.name', 'CHACHA')
            )
            ->subject('CHACHA portal application: '.$status)
            ->greeting('Hello '.$notifiable->name.',')
            ->line($this->message)
            ->line('Portal: '.str($this->application->portal_role)->replace('_', ' ')->title())
            ->line('Application status: '.$status)
            ->action('View your application', url('/apply'))
            ->line('This is an automated CHACHA notification. Please do not reply to this email.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'portal_application_status',
            'application_id' => $this->application->id,
            'portal_role' => $this->application->portal_role,
            'status' => $this->application->status,
            'message' => $this->message,
            'url' => '/apply',
        ];
    }
}
