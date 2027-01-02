<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class FranchiseComplianceReminder extends Notification
{
    public function __construct(
        public readonly int $documentId,
        public readonly string $documentTitle,
        public readonly string $documentType,
        public readonly string $alertKey,
        public readonly ?string $expiresOn,
        public readonly ?string $branchName,
        public readonly int $franchiseBusinessId,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $label = match ($this->alertKey) {
            'expired' => 'Compliance document expired',
            'expires_today' => 'Compliance document expires today',
            'expires_1_day' => 'Compliance document expires tomorrow',
            'expires_7_days' => 'Compliance document expires within 7 days',
            default => 'Compliance document expires within 30 days',
        };

        return [
            'event' => 'franchise_compliance_expiry',
            'title' => $label,
            'message' => $this->documentTitle.' ('.$this->documentType.')'.($this->branchName ? ' for '.$this->branchName : '').($this->expiresOn ? ' · Expiry: '.$this->expiresOn : ''),
            'document_id' => $this->documentId,
            'document_title' => $this->documentTitle,
            'document_type' => $this->documentType,
            'alert_key' => $this->alertKey,
            'expires_on' => $this->expiresOn,
            'branch_name' => $this->branchName,
            'business_id' => $this->franchiseBusinessId,
            'action_url' => '/franchise/compliance',
        ];
    }
}
