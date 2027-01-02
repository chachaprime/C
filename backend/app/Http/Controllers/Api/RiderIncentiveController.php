<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderIncentiveAward;
use App\Models\RiderIncentiveRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RiderIncentiveController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $riderId = $request->user()->id;

        return response()->json([
            'active_programs' => RiderIncentiveRule::query()
                ->where('is_active', true)
                ->orderBy('period_type')->orderBy('name')
                ->get([
                    'id', 'name', 'period_type', 'delivery_type', 'currency_code',
                    'min_deliveries', 'min_success_rate_basis_points',
                    'min_rating_count', 'min_average_rating_tenths', 'bonus_amount_minor',
                ]),
            'awards' => RiderIncentiveAward::query()->where('rider_id', $riderId)
                ->with('rule:id,name,period_type,delivery_type')
                ->latest('period_start')->latest('id')->paginate(30),
            'totals' => RiderIncentiveAward::query()->where('rider_id', $riderId)
                ->where('status', 'credited')
                ->select('currency_code')
                ->selectRaw('SUM(amount_minor) as total_minor')
                ->groupBy('currency_code')->orderBy('currency_code')->get(),
        ]);
    }
}
