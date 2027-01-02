<?php

namespace App\Console\Commands;

use App\Services\Payments\SellerPayoutWebhookProcessing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessSellerPayoutWebhooks extends Command
{
    protected $signature = 'chacha:payout-webhooks:process {--limit=100 : Maximum inbox events to inspect}';

    protected $description = 'Process authenticated seller payout webhook events safely';

    public function handle(SellerPayoutWebhookProcessing $processor): int
    {
        $limit = (int) $this->option('limit');
        if ($limit < 1 || $limit > 500) {
            $this->error('The limit must be between 1 and 500.');

            return self::INVALID;
        }

        $eventIds = DB::table('seller_payout_webhook_events')
            ->where(function ($query): void {
                $query->whereIn('processing_state', ['received', 'failed'])
                    ->orWhere(function ($stale): void {
                        $stale->where('processing_state', 'processing')
                            ->whereNotNull('last_attempt_at')
                            ->where('last_attempt_at', '<=', now()->subMinutes(10));
                    });
            })
            ->orderBy('received_at')
            ->limit($limit)
            ->pluck('id');

        $counts = [];
        foreach ($eventIds as $eventId) {
            $state = $processor->process((int) $eventId);
            $counts[$state] = ($counts[$state] ?? 0) + 1;
        }

        $this->info('Inspected '.count($eventIds).' payout webhook event(s).');
        foreach ($counts as $state => $count) {
            $this->line($state.': '.$count);
        }

        return self::SUCCESS;
    }
}
