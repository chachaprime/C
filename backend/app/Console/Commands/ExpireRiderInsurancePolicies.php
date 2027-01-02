<?php

namespace App\Console\Commands;

use App\Models\RiderInsurancePolicy;
use Illuminate\Console\Command;

class ExpireRiderInsurancePolicies extends Command
{
    protected $signature = 'chacha:rider-insurance:expire';

    protected $description = 'Mark verified rider insurance policies as expired after their expiry date';

    public function handle(): int
    {
        $count = RiderInsurancePolicy::query()
            ->where('status', 'verified')
            ->whereDate('expires_on', '<', today())
            ->update(['status' => 'expired', 'updated_at' => now()]);

        $this->info("Marked {$count} rider insurance policy/policies as expired.");

        return self::SUCCESS;
    }
}
