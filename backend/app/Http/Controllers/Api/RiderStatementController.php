<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RiderStatementController extends Controller
{
    public function monthly(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $data['month'] ?? now()->format('Y-m'));
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $riderId = $request->user()->id;

        $earnings = RiderEarningEntry::query()->where('rider_id', $riderId)
            ->where('entry_type', 'credit')->whereBetween('earned_at', [$start, $end])
            ->orderBy('earned_at')->get()
            ->groupBy('currency_code');

        $paid = RiderPayoutRequest::query()->where('rider_id', $riderId)
            ->where('status', 'paid')->whereBetween('paid_at', [$start, $end])
            ->orderBy('paid_at')->get()->groupBy('currency_code');

        $pending = RiderPayoutRequest::query()->where('rider_id', $riderId)
            ->whereIn('status', ['requested', 'approved', 'processing'])
            ->orderBy('requested_at')->get()->groupBy('currency_code');

        $currencies = collect($earnings->keys())->merge($paid->keys())->merge($pending->keys())->unique()->sort()->values();
        $summary = $currencies->map(function (string $currency) use ($earnings, $paid, $pending): array {
            $earned = $earnings->get($currency, collect());
            $paidRows = $paid->get($currency, collect());
            $pendingRows = $pending->get($currency, collect());

            return [
                'currency_code' => $currency,
                'earned_minor' => (int) $earned->sum('amount_minor'),
                'delivery_count' => $earned->count(),
                'paid_minor' => (int) $paidRows->sum('amount_minor'),
                'paid_count' => $paidRows->count(),
                'pending_minor' => (int) $pendingRows->sum('amount_minor'),
                'pending_count' => $pendingRows->count(),
            ];
        });

        $ledger = $earnings->flatten()->map(fn (RiderEarningEntry $entry): array => [
            'type' => 'earning',
            'date' => $entry->earned_at,
            'reference' => $entry->reference,
            'description' => $entry->description,
            'delivery_type' => $entry->delivery_type,
            'amount_minor' => $entry->amount_minor,
            'currency_code' => $entry->currency_code,
            'status' => $entry->status,
        ]);
        $payoutRows = $paid->flatten()->map(fn (RiderPayoutRequest $payout): array => [
            'type' => 'payout',
            'payout_id' => $payout->id,
            'date' => $payout->paid_at,
            'reference' => $payout->payout_number,
            'description' => 'Payout transfer '.$payout->transfer_reference,
            'delivery_type' => null,
            'amount_minor' => -$payout->amount_minor,
            'currency_code' => $payout->currency_code,
            'status' => 'paid',
            'receipt_url' => '/rider/payouts/'.$payout->id.'/receipt',
        ]);

        return response()->json([
            'period' => ['month' => $month->format('Y-m'), 'starts_at' => $start, 'ends_at' => $end],
            'summary' => $summary,
            'ledger' => $ledger->concat($payoutRows)->sortBy('date')->values(),
            'pending_payouts' => $pending->flatten()->map(fn (RiderPayoutRequest $payout): array => [
                'payout_number' => $payout->payout_number,
                'amount_minor' => $payout->amount_minor,
                'currency_code' => $payout->currency_code,
                'status' => $payout->status,
                'requested_at' => $payout->requested_at,
            ])->values(),
            'note' => 'Monthly totals include commissions earned and payouts paid during this calendar month. Pending requests are shown separately and do not count as paid.',
        ]);
    }

    public function receipt(Request $request, RiderPayoutRequest $payout): JsonResponse
    {
        abort_unless($payout->rider_id === $request->user()->id, 404);
        abort_unless($payout->status === 'paid' && $payout->paid_at, 404);

        $payout->load(['rider:id,name,email', 'payer:id,name', 'events.actor:id,name']);

        return response()->json([
            'receipt' => [
                'receipt_number' => 'RCPT-'.$payout->payout_number,
                'payout_number' => $payout->payout_number,
                'rider' => ['name' => $payout->rider->name, 'email' => $payout->rider->email],
                'amount_minor' => $payout->amount_minor,
                'currency_code' => $payout->currency_code,
                'method' => $payout->method_snapshot,
                'destination_hint' => $payout->destination_hint,
                'transfer_reference' => $payout->transfer_reference,
                'paid_at' => $payout->paid_at,
                'recorded_by' => $payout->payer?->name,
                'status' => $payout->status,
                'events' => $payout->events->map(fn ($event) => [
                    'event_type' => $event->event_type,
                    'to_status' => $event->to_status,
                    'note' => $event->note,
                    'created_at' => $event->created_at,
                ])->values(),
                'disclaimer' => 'CHACHA payout receipt confirms the payment recorded by the platform. It is not a bank-issued receipt.',
            ],
        ]);
    }
}
