<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SupplierComplianceReminder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendSupplierComplianceReminders extends Command
{
    protected $signature = 'chacha:supplier-compliance-reminders';
    protected $description = 'Send idempotent supplier compliance document expiry reminders';

    public function handle(): int
    {
        $today = CarbonImmutable::today();
        $soon = $today->addDays(30);
        $documents = DB::table('supplier_compliance_documents as documents')
            ->join('suppliers', 'suppliers.id', '=', 'documents.supplier_id')
            ->where('documents.status', 'approved')
            ->whereNotNull('documents.expires_at')
            ->whereDate('documents.expires_at', '<=', $soon)
            ->orderBy('documents.expires_at')
            ->get([
                'documents.id', 'documents.business_id', 'documents.supplier_id',
                'documents.document_number', 'documents.title', 'documents.expires_at',
                'suppliers.name as supplier_name',
            ]);

        $sent = 0;
        foreach ($documents as $document) {
            $expiry = CarbonImmutable::parse($document->expires_at)->startOfDay();
            $days = $today->diffInDays($expiry, false);
            $alertKey = match (true) {
                $days < 0 => 'expired',
                $days <= 0 => 'expires_today',
                $days <= 7 => 'expires_7_days',
                default => 'expires_30_days',
            };

            $recipientIds = DB::table('business_members')
                ->where('business_id', $document->business_id)
                ->where('status', 'active')
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            foreach ($recipientIds as $userId) {
                $created = DB::transaction(function () use ($document, $userId, $alertKey): bool {
                    $inserted = DB::table('supplier_compliance_reminder_logs')->insertOrIgnore([
                        'document_id' => $document->id,
                        'user_id' => $userId,
                        'alert_key' => $alertKey,
                        'sent_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    if (!$inserted) {
                        return false;
                    }

                    $user = User::query()->find($userId);
                    if (!$user) {
                        return false;
                    }

                    $user->notify(new SupplierComplianceReminder(
                        documentId: (int) $document->id,
                        businessId: (int) $document->business_id,
                        supplierId: (int) $document->supplier_id,
                        supplierName: $document->supplier_name,
                        documentNumber: $document->document_number,
                        documentTitle: $document->title,
                        alertKey: $alertKey,
                        expiresAt: CarbonImmutable::parse($document->expires_at)->toDateString(),
                    ));
                    return true;
                });

                if ($created) {
                    $sent++;
                }
            }
        }

        $this->info("Sent {$sent} supplier compliance reminder(s).");
        return self::SUCCESS;
    }
}
