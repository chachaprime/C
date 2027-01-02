<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class SupplierComplianceReminder extends Notification
{
    public function __construct(
        public readonly int $documentId,
        public readonly int $businessId,
        public readonly int $supplierId,
        public readonly string $supplierName,
        public readonly string $documentNumber,
        public readonly string $documentTitle,
        public readonly string $alertKey,
        public readonly ?string $expiresAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $title = match ($this->alertKey) {
            'expired' => 'Supplier compliance document expired',
            'expires_today' => 'Supplier compliance document expires today',
            'expires_7_days' => 'Supplier compliance document expires within 7 days',
            default => 'Supplier compliance document expires within 30 days',
        };

        return [
            'event' => 'supplier_compliance_expiry',
            'title' => $title,
            'message' => $this->supplierName.' · '.$this->documentTitle.' ('.$this->documentNumber.')'.($this->expiresAt ? ' · Expiry: '.$this->expiresAt : ''),
            'business_id' => $this->businessId,
            'supplier_id' => $this->supplierId,
            'document_id' => $this->documentId,
            'document_number' => $this->documentNumber,
            'alert_key' => $this->alertKey,
            'expires_at' => $this->expiresAt,
            'action_url' => '/admin/suppliers/compliance',
        ];
    }
}
