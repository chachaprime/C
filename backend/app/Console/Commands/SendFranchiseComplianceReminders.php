<?php

namespace App\Console\Commands;

use App\Models\FranchiseComplianceDocument;
use App\Models\User;
use App\Notifications\FranchiseComplianceReminder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendFranchiseComplianceReminders extends Command
{
    protected $signature = 'chacha:franchise-compliance-reminders';
    protected $description = 'Send idempotent franchise compliance document expiry reminders';

    public function handle(): int
    {
        $today = CarbonImmutable::today();
        $documents = FranchiseComplianceDocument::query()
            ->where('status', 'verified')
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today->addDays(30))
            ->with(['branch:id,branch_name,manager_id'])
            ->orderBy('expires_on')
            ->get();

        $sent = 0;
        foreach ($documents as $document) {
            $expiry = CarbonImmutable::parse($document->expires_on)->startOfDay();
            if ($expiry->lt($today)) {
                $alertKey = 'expired';
            } elseif ($expiry->equalTo($today)) {
                $alertKey = 'expires_today';
            } else {
                $days = $today->diffInDays($expiry);
                $alertKey = match (true) {
                    $days <= 1 => 'expires_1_day',
                    $days <= 7 => 'expires_7_days',
                    default => 'expires_30_days',
                };
            }

            $recipientIds = DB::table('business_members as bm')
                ->join('roles as r', 'r.id', '=', 'bm.role_id')
                ->where('bm.business_id', $document->franchise_business_id)
                ->where('bm.status', 'active')
                ->where('r.code', 'franchise')
                ->pluck('bm.user_id')
                ->all();

            if ($document->branch?->manager_id) {
                $recipientIds[] = (int) $document->branch->manager_id;
            }

            $recipientIds = array_values(array_unique(array_map('intval', $recipientIds)));
            foreach ($recipientIds as $userId) {
                $created = DB::transaction(function () use ($document, $userId, $alertKey): bool {
                    $inserted = DB::table('franchise_compliance_reminder_logs')->insertOrIgnore([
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

                    $user->notify(new FranchiseComplianceReminder(
                        documentId: (int) $document->id,
                        documentTitle: $document->document_title,
                        documentType: $document->document_type,
                        alertKey: $alertKey,
                        expiresOn: $document->expires_on?->toDateString(),
                        branchName: $document->branch?->branch_name,
                        franchiseBusinessId: (int) $document->franchise_business_id,
                    ));
                    return true;
                });

                if ($created) {
                    $sent++;
                }
            }
        }

        $this->info("Sent {$sent} franchise compliance reminder(s).");
        return self::SUCCESS;
    }
}
