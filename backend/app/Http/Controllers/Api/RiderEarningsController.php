<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RiderEarningsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $riderId = $request->user()->id;
        $totals = RiderEarningEntry::query()
            ->where('rider_id', $riderId)
            ->where('entry_type', 'credit')
            ->select('currency_code')
            ->selectRaw('SUM(amount_minor) as lifetime_minor')
            ->groupBy('currency_code')->orderBy('currency_code')->get()
            ->map(function ($row) use ($riderId) {
                $reserved = (int) RiderPayoutRequest::query()
                    ->where('rider_id', $riderId)->where('currency_code', $row->currency_code)
                    ->whereIn('status', ['requested', 'approved', 'processing'])->sum('amount_minor');
                $paid = (int) RiderPayoutRequest::query()
                    ->where('rider_id', $riderId)->where('currency_code', $row->currency_code)
                    ->where('status', 'paid')->sum('amount_minor');

                return [
                    'currency_code' => $row->currency_code,
                    'available_minor' => (int) $row->lifetime_minor - $reserved - $paid,
                    'lifetime_minor' => (int) $row->lifetime_minor,
                    'paid_minor' => $paid,
                    'reserved_minor' => $reserved,
                ];
            })->values();

        $entries = RiderEarningEntry::query()
            ->where('rider_id', $riderId)
            ->with([
                'deliveryAssignment:id,order_id,tracking_code,status',
                'deliveryAssignment.order:id,order_number',
                'distributorDelivery:id,sales_order_id,tracking_code,status',
                'distributorDelivery.order:id,order_number',
            ])
            ->latest('earned_at')->paginate(30);

        $configuredRules = DB::table('rider_commission_rules')
            ->where('is_active', true)
            ->orderBy('delivery_type')->orderBy('currency_code')
            ->get(['delivery_type', 'currency_code', 'commission_amount_minor']);

        return response()->json([
            'totals' => $totals,
            'entries' => $entries,
            'active_commission_rules' => $configuredRules,
        ]);
    }
}
