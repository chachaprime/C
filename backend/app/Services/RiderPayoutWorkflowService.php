<?php

namespace App\Services;

use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutEvent;
use App\Models\RiderPayoutMethod;
use App\Models\RiderPayoutRequest;
use App\Models\RiderPayoutSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RiderPayoutWorkflowService
{
    public function createMethod(int $riderId, array $data): RiderPayoutMethod
    {
        $data['rider_id'] = $riderId;
        $data['currency_code'] = strtoupper($data['currency_code']);
        $data['destination_hint'] = $this->mask($data['destination_reference']);
        $data['status'] = 'pending';

        return RiderPayoutMethod::query()->create($data);
    }

    public function request(int $riderId, int $methodId, int $amountMinor, string $idempotencyKey, ?string $reason = null): RiderPayoutRequest
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($amountMinor < 1 || $idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('A positive amount and valid idempotency key are required.');
        }

        return DB::transaction(function () use ($riderId, $methodId, $amountMinor, $idempotencyKey, $reason): RiderPayoutRequest {
            User::query()->whereKey($riderId)->lockForUpdate()->firstOrFail();

            $existing = RiderPayoutRequest::query()
                ->where('rider_id', $riderId)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if ($existing->amount_minor !== $amountMinor || $existing->payout_method_id !== $methodId) {
                    throw new InvalidArgumentException('This idempotency key was already used with different payout details.');
                }
                return $existing;
            }

            $method = RiderPayoutMethod::query()->whereKey($methodId)
                ->where('rider_id', $riderId)->lockForUpdate()->firstOrFail();
            if ($method->status !== 'verified') {
                throw new InvalidArgumentException('Only an administrator-verified payout destination can be used.');
            }

            $setting = RiderPayoutSetting::query()
                ->where('currency_code', $method->currency_code)
                ->where('is_active', true)->first();
            if (!$setting) {
                throw new InvalidArgumentException('Payouts are not enabled for this currency yet.');
            }
            if ($amountMinor < $setting->minimum_amount_minor) {
                throw new InvalidArgumentException('Payout amount is below the configured minimum.');
            }

            $earned = (int) RiderEarningEntry::query()
                ->where('rider_id', $riderId)->where('currency_code', $method->currency_code)
                ->where('entry_type', 'credit')->where('status', 'available')->sum('amount_minor');
            $reserved = (int) RiderPayoutRequest::query()
                ->where('rider_id', $riderId)->where('currency_code', $method->currency_code)
                ->whereIn('status', ['requested', 'approved', 'processing'])->sum('amount_minor');
            $paid = (int) RiderPayoutRequest::query()
                ->where('rider_id', $riderId)->where('currency_code', $method->currency_code)
                ->where('status', 'paid')->sum('amount_minor');
            $available = $earned - $reserved - $paid;
            if ($amountMinor > $available) {
                throw new InvalidArgumentException('Payout amount exceeds your available earnings.');
            }

            $payout = RiderPayoutRequest::query()->create([
                'payout_number' => 'CH-RIDER-'.Str::upper((string) Str::ulid()),
                'rider_id' => $riderId,
                'payout_method_id' => $method->id,
                'amount_minor' => $amountMinor,
                'currency_code' => $method->currency_code,
                'status' => 'requested',
                'idempotency_key' => $idempotencyKey,
                'method_snapshot' => $method->method,
                'destination_snapshot' => $method->destination_reference,
                'destination_hint' => $method->destination_hint,
                'reason' => $reason,
                'requested_at' => now(),
            ]);
            $this->event($payout, $riderId, 'requested', null, 'requested', $reason);

            return $payout;
        }, attempts: 3);
    }

    public function review(int $payoutId, int $adminId, string $decision, ?string $note = null): RiderPayoutRequest
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Decision must be approve or reject.');
        }

        return DB::transaction(function () use ($payoutId, $adminId, $decision, $note): RiderPayoutRequest {
            $payout = RiderPayoutRequest::query()->lockForUpdate()->findOrFail($payoutId);
            if ($payout->status !== 'requested') {
                throw new InvalidArgumentException('Only requested payouts can be reviewed.');
            }
            if ($decision === 'reject' && trim((string) $note) === '') {
                throw new InvalidArgumentException('A rejection reason is required.');
            }
            if ($decision === 'approve') {
                $method = RiderPayoutMethod::query()->findOrFail($payout->payout_method_id);
                if ($method->status !== 'verified') {
                    throw new InvalidArgumentException('The rider payout destination is no longer verified.');
                }
            }

            $next = $decision === 'approve' ? 'approved' : 'rejected';
            $payout->forceFill([
                'status' => $next, 'reviewed_by' => $adminId,
                'review_note' => $note, 'reviewed_at' => now(),
            ])->save();
            $this->event($payout, $adminId, $next, 'requested', $next, $note);

            return $payout->fresh();
        }, attempts: 3);
    }

    public function markProcessing(int $payoutId, int $adminId, ?string $note = null): RiderPayoutRequest
    {
        return DB::transaction(function () use ($payoutId, $adminId, $note): RiderPayoutRequest {
            $payout = RiderPayoutRequest::query()->lockForUpdate()->findOrFail($payoutId);
            if ($payout->status !== 'approved') {
                throw new InvalidArgumentException('Only approved payouts can enter processing.');
            }
            $payout->forceFill(['status' => 'processing'])->save();
            $this->event($payout, $adminId, 'processing', 'approved', 'processing', $note);

            return $payout->fresh();
        }, attempts: 3);
    }

    public function markPaid(int $payoutId, int $adminId, string $transferReference, ?string $note = null): RiderPayoutRequest
    {
        $transferReference = trim($transferReference);
        if ($transferReference === '' || strlen($transferReference) > 191) {
            throw new InvalidArgumentException('A real bank or wallet transfer reference is required.');
        }

        return DB::transaction(function () use ($payoutId, $adminId, $transferReference, $note): RiderPayoutRequest {
            $payout = RiderPayoutRequest::query()->lockForUpdate()->findOrFail($payoutId);
            if ($payout->status !== 'processing') {
                throw new InvalidArgumentException('Only processing payouts can be marked paid.');
            }
            if (RiderPayoutRequest::query()->where('transfer_reference', $transferReference)->exists()) {
                throw new InvalidArgumentException('This transfer reference is already linked to another payout.');
            }

            $payout->forceFill([
                'status' => 'paid', 'paid_by' => $adminId,
                'transfer_reference' => $transferReference, 'paid_at' => now(),
                'review_note' => $note ?: $payout->review_note,
            ])->save();
            $this->event($payout, $adminId, 'paid_recorded', 'processing', 'paid', $note ?: $transferReference);

            return $payout->fresh();
        }, attempts: 3);
    }

    public function reviewMethod(int $methodId, int $adminId, string $decision, ?string $note = null): RiderPayoutMethod
    {
        if (!in_array($decision, ['verify', 'reject'], true)) {
            throw new InvalidArgumentException('Decision must be verify or reject.');
        }
        $method = RiderPayoutMethod::query()->findOrFail($methodId);
        if ($method->status !== 'pending') {
            throw new InvalidArgumentException('Only pending payout destinations can be reviewed.');
        }
        $method->forceFill([
            'status' => $decision === 'verify' ? 'verified' : 'rejected',
            'verified_by' => $adminId,
            'verified_at' => $decision === 'verify' ? now() : null,
            'review_note' => $note,
        ])->save();

        return $method->fresh();
    }

    private function event(RiderPayoutRequest $payout, ?int $actorId, string $type, ?string $from, string $to, ?string $note): void
    {
        RiderPayoutEvent::query()->create([
            'payout_request_id' => $payout->id,
            'actor_id' => $actorId,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    private function mask(string $destination): string
    {
        $compact = preg_replace('/\s+/', '', $destination) ?? $destination;
        return '••••'.substr($compact, -4);
    }
}
