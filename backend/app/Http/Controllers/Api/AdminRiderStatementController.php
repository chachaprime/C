<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Http\Request;

class AdminRiderStatementController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'currency_code' => ['sometimes', 'string', 'size:3', 'alpha'],
        ]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $filters['month'] ?? now()->format('Y-m'));
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $currency = isset($filters['currency_code']) ? strtoupper($filters['currency_code']) : null;

        $earned = RiderEarningEntry::query()->join('users', 'users.id', '=', 'rider_earning_entries.rider_id')
            ->where('rider_earning_entries.entry_type', 'credit')
            ->whereBetween('rider_earning_entries.earned_at', [$start, $end])
            ->when($currency, fn ($q) => $q->where('rider_earning_entries.currency_code', $currency))
            ->select('rider_earning_entries.rider_id', 'users.name as rider_name', 'rider_earning_entries.currency_code')
            ->selectRaw('SUM(rider_earning_entries.amount_minor) as earned_minor, COUNT(*) as delivery_count')
            ->groupBy('rider_earning_entries.rider_id', 'users.name', 'rider_earning_entries.currency_code')
            ->orderBy('users.name')->get()
            ->mapWithKeys(fn ($row) => [$row->rider_id.'|'.$row->currency_code => [
                'rider_id' => (int) $row->rider_id,
                'rider_name' => $row->rider_name,
                'currency_code' => $row->currency_code,
                'earned_minor' => (int) $row->earned_minor,
                'delivery_count' => (int) $row->delivery_count,
                'paid_minor' => 0, 'paid_count' => 0, 'pending_minor' => 0, 'pending_count' => 0,
            ]]);

        $paid = RiderPayoutRequest::query()->where('status', 'paid')->whereBetween('paid_at', [$start, $end])
            ->when($currency, fn ($q) => $q->where('currency_code', $currency))
            ->select('rider_id', 'currency_code')
            ->selectRaw('SUM(amount_minor) as paid_minor, COUNT(*) as paid_count')
            ->groupBy('rider_id', 'currency_code')->get();
        foreach ($paid as $row) {
            $key = $row->rider_id.'|'.$row->currency_code;
            if (!isset($earned[$key])) {
                $rider = \App\Models\User::query()->find($row->rider_id);
                $earned[$key] = [
                    'rider_id' => $row->rider_id, 'rider_name' => $rider?->name ?? 'Rider',
                    'currency_code' => $row->currency_code, 'earned_minor' => 0, 'delivery_count' => 0,
                    'paid_minor' => 0, 'paid_count' => 0, 'pending_minor' => 0, 'pending_count' => 0,
                ];
            }
            $earned[$key]['paid_minor'] = (int) $row->paid_minor;
            $earned[$key]['paid_count'] = (int) $row->paid_count;
        }

        $pending = RiderPayoutRequest::query()->whereIn('status', ['requested', 'approved', 'processing'])
            ->when($currency, fn ($q) => $q->where('currency_code', $currency))
            ->select('rider_id', 'currency_code')
            ->selectRaw('SUM(amount_minor) as pending_minor, COUNT(*) as pending_count')
            ->groupBy('rider_id', 'currency_code')->get();
        foreach ($pending as $row) {
            $key = $row->rider_id.'|'.$row->currency_code;
            if (!isset($earned[$key])) {
                $rider = \App\Models\User::query()->find($row->rider_id);
                $earned[$key] = [
                    'rider_id' => $row->rider_id, 'rider_name' => $rider?->name ?? 'Rider',
                    'currency_code' => $row->currency_code, 'earned_minor' => 0, 'delivery_count' => 0,
                    'paid_minor' => 0, 'paid_count' => 0, 'pending_minor' => 0, 'pending_count' => 0,
                ];
            }
            $earned[$key]['pending_minor'] = (int) $row->pending_minor;
            $earned[$key]['pending_count'] = (int) $row->pending_count;
        }

        $rows = collect($earned)->sortBy(['currency_code', 'rider_name'])->values();
        $totals = $rows->groupBy('currency_code')->map(fn ($items, $code) => [
            'currency_code' => $code,
            'earned_minor' => (int) $items->sum('earned_minor'),
            'paid_minor' => (int) $items->sum('paid_minor'),
            'pending_minor' => (int) $items->sum('pending_minor'),
            'delivery_count' => (int) $items->sum('delivery_count'),
        ])->values();

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Rider ID', 'Rider', 'Currency', 'Earned minor', 'Deliveries', 'Paid minor', 'Paid payouts', 'Pending minor', 'Pending payouts']);
                foreach ($rows as $row) {
                    fputcsv($out, [$row['rider_id'], $row['rider_name'], $row['currency_code'], $row['earned_minor'], $row['delivery_count'], $row['paid_minor'], $row['paid_count'], $row['pending_minor'], $row['pending_count']]);
                }
                fclose($out);
            }, 'chacha-rider-reconciliation-'.$month->format('Y-m').'.csv', ['Content-Type' => 'text/csv']);
        }

        return response()->json([
            'period' => ['month' => $month->format('Y-m'), 'starts_at' => $start, 'ends_at' => $end],
            'rows' => $rows,
            'totals' => $totals,
            'note' => 'Earned commissions and paid withdrawals are measured in their own currency and calendar month. Pending payout requests are current outstanding reserves, not monthly paid expenses.',
        ]);
    }
}
