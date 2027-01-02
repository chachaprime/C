<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RiderDeliveryRating;
use App\Models\RiderEarningEntry;
use App\Models\RiderIncentiveAward;
use App\Models\RiderIncentiveRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminRiderIncentiveController extends Controller
{
    public function rules(): JsonResponse
    {
        return response()->json([
            'rules' => RiderIncentiveRule::query()->with('creator:id,name')->orderByDesc('created_at')->get(),
            'period_types' => [
                ['value' => 'weekly', 'label' => 'Weekly (Monday to Sunday)'],
                ['value' => 'monthly', 'label' => 'Monthly (calendar month)'],
            ],
            'delivery_types' => [
                ['value' => 'combined', 'label' => 'Marketplace + Distributor'],
                ['value' => 'marketplace', 'label' => 'Marketplace only'],
                ['value' => 'distributor', 'label' => 'Distributor wholesale only'],
            ],
            'notice' => 'Rules are evaluated for completed past periods only. Evaluation creates pending awards; no rider balance changes until a Super Admin approves an award.',
        ]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'period_type' => ['required', Rule::in(['weekly', 'monthly'])],
            'delivery_type' => ['required', Rule::in(['combined', 'marketplace', 'distributor'])],
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'min_deliveries' => ['required', 'integer', 'min:1', 'max:1000000'],
            'min_success_rate_basis_points' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'min_rating_count' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'min_average_rating_tenths' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:50'],
            'bonus_amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['currency_code'] = strtoupper($data['currency_code']);
        $data['min_success_rate_basis_points'] = $data['min_success_rate_basis_points'] ?? 0;
        $data['min_rating_count'] = $data['min_rating_count'] ?? 0;
        $data['is_active'] = $data['is_active'] ?? true;
        $data['created_by'] = $request->user()->id;
        $rule = RiderIncentiveRule::query()->create($data);

        return response()->json(['message' => 'Rider incentive rule created.', 'rule' => $rule->load('creator:id,name')], 201);
    }

    public function updateRule(Request $request, RiderIncentiveRule $rule): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'min_deliveries' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'min_success_rate_basis_points' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
            'min_rating_count' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
            'min_average_rating_tenths' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:50'],
            'bonus_amount_minor' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['rule' => ['Provide at least one field to update.']]);
        }
        $rule->update($data);

        return response()->json(['message' => 'Incentive rule updated. Existing award snapshots are unchanged.', 'rule' => $rule->fresh()->load('creator:id,name')]);
    }

    public function evaluate(Request $request, RiderIncentiveRule $rule): JsonResponse
    {
        abort_unless($rule->is_active, 422, 'Activate this incentive rule before evaluating it.');
        $data = $request->validate(['period_start' => ['required', 'date_format:Y-m-d']]);
        $start = CarbonImmutable::createFromFormat('Y-m-d', $data['period_start'])->startOfDay();
        $end = $rule->period_type === 'weekly' ? $start->endOfWeek()->endOfDay() : $start->endOfMonth()->endOfDay();
        $validStart = $rule->period_type === 'weekly' ? $start->isMonday() : $start->isSameDay($start->startOfMonth());
        if (! $validStart || $end->greaterThanOrEqualTo(CarbonImmutable::today())) {
            throw ValidationException::withMessages([
                'period_start' => [$rule->period_type === 'weekly'
                    ? 'Choose a Monday for a fully completed week in the past.'
                    : 'Choose the first day of a fully completed calendar month in the past.'],
            ]);
        }

        $riderIds = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'rider')->select('user_roles.user_id');

        $marketplace = DB::table('delivery_assignments')
            ->join('orders', 'orders.id', '=', 'delivery_assignments.order_id')
            ->whereBetween('delivery_assignments.assigned_at', [$start, $end])
            ->whereIn('delivery_assignments.rider_id', $riderIds)
            ->when($rule->delivery_type === 'marketplace' || $rule->delivery_type === 'combined', fn ($q) => $q)
            ->where('orders.currency_code', $rule->currency_code)
            ->select('delivery_assignments.rider_id', 'orders.currency_code')
            ->selectRaw('COUNT(*) as assigned_count')
            ->selectRaw("SUM(CASE WHEN delivery_assignments.status = 'delivered' AND delivery_assignments.proof_submitted_at IS NOT NULL THEN 1 ELSE 0 END) as completed_count")
            ->groupBy('delivery_assignments.rider_id', 'orders.currency_code');

        $groups = collect();
        if (in_array($rule->delivery_type, ['marketplace', 'combined'], true)) {
            $groups = $groups->concat($marketplace->get());
        }
        if (in_array($rule->delivery_type, ['distributor', 'combined'], true)) {
            $wholesale = DB::table('distributor_sales_deliveries')
                ->join('distributor_sales_orders', 'distributor_sales_orders.id', '=', 'distributor_sales_deliveries.sales_order_id')
                ->whereBetween('distributor_sales_deliveries.assigned_at', [$start, $end])
                ->whereIn('distributor_sales_deliveries.rider_id', $riderIds)
                ->where('distributor_sales_orders.currency_code', $rule->currency_code)
                ->select('distributor_sales_deliveries.rider_id', 'distributor_sales_orders.currency_code')
                ->selectRaw('COUNT(*) as assigned_count')
                ->selectRaw("SUM(CASE WHEN distributor_sales_deliveries.status = 'delivered' AND distributor_sales_deliveries.proof_submitted_at IS NOT NULL THEN 1 ELSE 0 END) as completed_count")
                ->groupBy('distributor_sales_deliveries.rider_id', 'distributor_sales_orders.currency_code')
                ->get();
            $groups = $groups->concat($wholesale);
        }

        $created = 0;
        $notEligible = 0;
        $riderGroupCount = $groups->groupBy('rider_id')->count();
        foreach ($groups->groupBy('rider_id') as $riderId => $rows) {
            $assigned = (int) $rows->sum('assigned_count');
            $completed = (int) $rows->sum('completed_count');
            $successRate = $assigned > 0 ? (int) floor(($completed / $assigned) * 10000) : 0;
            if ($assigned < $rule->min_deliveries || $successRate < $rule->min_success_rate_basis_points) {
                $notEligible++;
                continue;
            }

            $ratingQuery = RiderDeliveryRating::query()
                ->join('delivery_assignments', 'delivery_assignments.id', '=', 'rider_delivery_ratings.delivery_assignment_id')
                ->where('rider_delivery_ratings.rider_id', $riderId)
                ->where('rider_delivery_ratings.status', 'published')
                ->whereBetween('delivery_assignments.delivered_at', [$start, $end]);
            $ratingCount = (int) (clone $ratingQuery)->count();
            $averageRating = $ratingCount > 0 ? (int) round((float) (clone $ratingQuery)->avg('rider_delivery_ratings.rating') * 10) : null;
            if ($ratingCount < $rule->min_rating_count
                || ($rule->min_average_rating_tenths !== null && ($ratingCount === 0 || $averageRating < $rule->min_average_rating_tenths))) {
                $notEligible++;
                continue;
            }

            $existingAward = RiderIncentiveAward::query()
                ->where('rule_id', $rule->id)
                ->where('rider_id', (int) $riderId)
                ->whereDate('period_start', $start->toDateString())
                ->where('currency_code', $rule->currency_code)
                ->exists();
            if ($existingAward) {
                continue;
            }

            RiderIncentiveAward::query()->create([
                'rule_id' => $rule->id,
                'rider_id' => (int) $riderId,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'currency_code' => $rule->currency_code,
                'assigned_count' => $assigned,
                'completed_count' => $completed,
                'success_rate_basis_points' => $successRate,
                'published_rating_count' => $ratingCount,
                'average_rating_tenths' => $averageRating,
                'amount_minor' => $rule->bonus_amount_minor,
                'status' => 'pending',
                'metrics_snapshot' => [
                    'period_type' => $rule->period_type,
                    'delivery_type' => $rule->delivery_type,
                    'min_deliveries' => $rule->min_deliveries,
                    'min_success_rate_basis_points' => $rule->min_success_rate_basis_points,
                    'min_rating_count' => $rule->min_rating_count,
                    'min_average_rating_tenths' => $rule->min_average_rating_tenths,
                ],
            ]);
            $created++;
        }

        return response()->json([
            'message' => 'Incentive evaluation completed. Eligible riders have been queued for admin review.',
            'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'created_awards' => $created,
            'existing_awards_skipped' => max(0, $riderGroupCount - $created - $notEligible),
            'not_eligible' => $notEligible,
        ]);
    }

    public function awards(Request $request): JsonResponse
    {
        $query = RiderIncentiveAward::query()->with([
            'rule:id,name,period_type,delivery_type',
            'rider:id,name',
            'reviewer:id,name',
            'earningEntry:id,reference,amount_minor,currency_code',
        ])->latest('period_start')->latest('id');
        if ($request->filled('status') && in_array($request->string('status')->toString(), ['pending', 'credited', 'rejected'], true)) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('period_start')) {
            $query->whereDate('period_start', $request->string('period_start')->toString());
        }
        return response()->json($query->paginate(30));
    }

    public function reviewAward(Request $request, RiderIncentiveAward $award): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['credited', 'rejected'])],
            'review_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($request, $award, $data): RiderIncentiveAward {
            $locked = RiderIncentiveAward::query()->lockForUpdate()->findOrFail($award->id);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['status' => ['Only pending incentive awards can be reviewed.']]);
            }

            $entryId = null;
            if ($data['status'] === 'credited') {
                $entry = RiderEarningEntry::query()->create([
                    'rider_id' => $locked->rider_id,
                    'delivery_type' => 'incentive',
                    'entry_type' => 'credit',
                    'status' => 'available',
                    'amount_minor' => $locked->amount_minor,
                    'currency_code' => $locked->currency_code,
                    'reference' => 'RDI-'.Str::upper(Str::random(18)),
                    'description' => 'Performance incentive: '.$locked->rule()->value('name').' ('.$locked->period_start->toDateString().' to '.$locked->period_end->toDateString().')',
                    'earned_at' => now(),
                ]);
                $entryId = $entry->id;
            }

            $locked->update([
                'status' => $data['status'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
                'earning_entry_id' => $entryId,
            ]);

            return $locked->fresh()->load(['rule:id,name,period_type,delivery_type', 'rider:id,name', 'reviewer:id,name', 'earningEntry']);
        });

        return response()->json([
            'message' => $data['status'] === 'credited' ? 'Incentive approved and credited to the rider earnings ledger.' : 'Incentive award rejected. No rider balance was changed.',
            'award' => $result,
        ]);
    }
}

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
                ->where('status', 'credited')->select('currency_code')
                ->selectRaw('SUM(amount_minor) as total_minor')
                ->groupBy('currency_code')->orderBy('currency_code')->get(),
        ]);
    }
}
