<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryAssignment;
use App\Models\DistributorSalesDelivery;
use App\Models\User;
use App\Models\RiderDeliveryRating;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RiderPerformanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $riderId = (int) $request->user()->id;
        $now = CarbonImmutable::now();
        $todayStart = $now->startOfDay();
        $weekStart = $now->startOfWeek();
        $monthStart = $now->startOfMonth();
        $thirtyDayStart = $now->subDays(29)->startOfDay();

        $marketplace = DeliveryAssignment::query()->where('rider_id', $riderId)
            ->where('assigned_at', '>=', $thirtyDayStart)
            ->get(['status', 'assigned_at', 'delivered_at']);
        $wholesale = DistributorSalesDelivery::query()->where('rider_id', $riderId)
            ->where('assigned_at', '>=', $thirtyDayStart)
            ->get(['status', 'assigned_at', 'delivered_at']);

        $deliveries = $marketplace->concat($wholesale);
        $summarize = function (CarbonImmutable $from) use ($deliveries): array {
            $rows = $deliveries->filter(fn ($delivery) => CarbonImmutable::parse($delivery->assigned_at)->greaterThanOrEqualTo($from));
            $completed = $rows->where('status', 'delivered');
            $failed = $rows->where('status', 'failed');
            $active = $rows->whereIn('status', ['assigned', 'picked_up', 'in_transit']);
            $durations = $completed->filter(fn ($delivery) => $delivery->assigned_at && $delivery->delivered_at)
                ->map(fn ($delivery) => max(0, CarbonImmutable::parse($delivery->delivered_at)->getTimestamp() - CarbonImmutable::parse($delivery->assigned_at)->getTimestamp()));
            $total = $rows->count();
            return [
                'assigned_count' => $total,
                'completed_count' => $completed->count(),
                'failed_count' => $failed->count(),
                'active_count' => $active->count(),
                'success_rate_percent' => $total > 0 ? round(($completed->count() / $total) * 100, 1) : null,
                'average_delivery_minutes' => $durations->isNotEmpty() ? (int) round($durations->avg() / 60) : null,
            ];
        };

        $daily = collect(range(6, 0))->map(function (int $daysAgo) use ($now, $deliveries): array {
            $day = $now->subDays($daysAgo);
            $rows = $deliveries->filter(fn ($delivery) => CarbonImmutable::parse($delivery->assigned_at)->isSameDay($day));
            return [
                'date' => $day->toDateString(),
                'completed_count' => $rows->where('status', 'delivered')->count(),
                'failed_count' => $rows->where('status', 'failed')->count(),
            ];
        })->values();

        $rankings = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->leftJoinSub(
                DB::table('delivery_assignments')->select('rider_id')->selectRaw('COUNT(*) as completed_count')
                    ->where('status', 'delivered')->where('delivered_at', '>=', $thirtyDayStart)
                    ->groupBy('rider_id')
                    ->unionAll(
                        DB::table('distributor_sales_deliveries')->select('rider_id')->selectRaw('COUNT(*) as completed_count')
                            ->where('status', 'delivered')->where('delivered_at', '>=', $thirtyDayStart)
                            ->groupBy('rider_id')
                    ),
                'delivery_counts',
                'delivery_counts.rider_id',
                '=',
                'users.id'
            )
            ->where('roles.code', 'rider')
            ->select('users.id', 'users.name')
            ->selectRaw('COALESCE(SUM(delivery_counts.completed_count), 0) as completed_count')
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('completed_count')->orderBy('users.id')
            ->get();

        $rank = $rankings->search(fn ($row) => (int) $row->id === $riderId);
        $rankCount = $rankings->count();
        $ownRank = $rank === false ? null : $rank + 1;
        $rankCompleted = $rank === false ? 0 : (int) $rankings[$rank]->completed_count;

        return response()->json([
            'periods' => [
                'today' => $summarize($todayStart),
                'this_week' => $summarize($weekStart),
                'this_month' => $summarize($monthStart),
                'last_30_days' => $summarize($thirtyDayStart),
            ],
            'daily_trend' => $daily,
            'ranking' => [
                'position' => $ownRank,
                'rider_count' => $rankCount,
                'completed_deliveries' => $rankCompleted,
                'period_days' => 30,
                'basis' => 'Completed deliveries in the last 30 days across marketplace and distributor wholesale channels.',
            ],
            'channels' => [
                'marketplace' => $this->channelSummary($marketplace),
                'distributor_wholesale' => $this->channelSummary($wholesale),
            ],
            'ratings' => $this->ratingSummary($riderId),
            'generated_at' => $now,
        ]);
    }

    private function ratingSummary(int $riderId): array
    {
        $ratings = RiderDeliveryRating::query()->where('rider_id', $riderId)->where('status', 'published');
        $count = (clone $ratings)->count();
        return [
            'available' => $count > 0,
            'average' => $count > 0 ? round((float) (clone $ratings)->avg('rating'), 2) : null,
            'count' => $count,
            'message' => $count > 0 ? 'Average of customer ratings published by CHACHA moderation.' : 'No published customer ratings yet. Ratings appear after customer feedback is moderated and published.',
        ];
    }

    private function channelSummary(Collection $rows): array
    {
        return [
            'assigned_count' => $rows->count(),
            'completed_count' => $rows->where('status', 'delivered')->count(),
            'failed_count' => $rows->where('status', 'failed')->count(),
            'active_count' => $rows->whereIn('status', ['assigned', 'picked_up', 'in_transit'])->count(),
        ];
    }
}
