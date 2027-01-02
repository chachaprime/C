<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\CommissionRule;
use App\Models\CommissionRuleEvent;
use App\Models\OrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminCommissionRuleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'businesses' => Business::query()
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'business_type', 'status']),
            'rules' => CommissionRule::query()
                ->with('business:id,name,business_type')
                ->with('creator:id,name')
                ->latest('effective_from')
                ->latest('id')
                ->get(),
            'notice' => 'Rules are configuration records only. No commission is calculated, deducted or paid by this module.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'effective_from' => ['required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $overlappingRule = CommissionRule::query()
            ->where('business_id', $data['business_id'])
            ->where(function ($period) use ($data): void {
                $period->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $data['effective_from']);
            })
            ->where(function ($state): void {
                $state->where('is_active', true)
                    ->orWhereNotNull('effective_to');
            })
            ->exists();

        if (($data['is_active'] ?? false) && $overlappingRule) {
            throw ValidationException::withMessages([
                'effective_from' => 'The new rule period overlaps an existing active or historical rule. Choose a date after the previous period ends.',
            ]);
        }

        if (($data['is_active'] ?? false) && CommissionRule::query()
            ->where('business_id', $data['business_id'])
            ->where('is_active', true)
            ->exists()) {
            throw ValidationException::withMessages([
                'business_id' => 'This seller already has an active commission rule. Deactivate it before adding another active rule.',
            ]);
        }

        $rule = DB::transaction(function () use ($data, $request): CommissionRule {
            $rule = CommissionRule::create([
                ...$data,
                'is_active' => $data['is_active'] ?? false,
                'created_by' => $request->user()?->id,
            ]);
            CommissionRuleEvent::create([
                'commission_rule_id' => $rule->id, 'event_type' => 'created',
                'new_rate' => $rule->commission_rate, 'new_active' => $rule->is_active,
                'note' => 'Commission rule created.', 'actor_id' => $request->user()?->id,
            ]);
            return $rule;
        });

        return response()->json([
            'message' => 'Commission rule created. It has not been applied to any order or payout.',
            'rule' => $rule->load('business:id,name,business_type', 'creator:id,name'),
        ], 201);
    }

    public function updateStatus(Request $request, CommissionRule $commissionRule): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        if ($data['is_active'] && $commissionRule->effective_to !== null) {
            throw ValidationException::withMessages([
                'is_active' => 'A closed historical rule cannot be reactivated. Create a new rule with a new effective date.',
            ]);
        }

        if ($data['is_active']) {
            $overlappingRule = CommissionRule::query()
                ->where('business_id', $commissionRule->business_id)
                ->where('id', '!=', $commissionRule->id)
                ->where(function ($period) use ($commissionRule): void {
                    $period->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $commissionRule->effective_from);
                })
                ->where(function ($state): void {
                    $state->where('is_active', true)
                        ->orWhereNotNull('effective_to');
                })
                ->exists();

            if ($overlappingRule) {
                throw ValidationException::withMessages([
                    'is_active' => 'This rule period overlaps another active or historical rule. Create a new rule with a non-overlapping effective date.',
                ]);
            }
        }

        $previousActive = $commissionRule->is_active;
        $previousRate = $commissionRule->commission_rate;
        $effectiveTo = null;
        if (! $data['is_active']) {
            $today = now()->toDateString();
            $effectiveTo = $today < $commissionRule->effective_from->toDateString()
                ? $commissionRule->effective_from->copy()->subDay()->toDateString()
                : $today;
        }

        DB::transaction(function () use ($commissionRule, $data, $effectiveTo, $previousActive, $previousRate, $request): void {
            $commissionRule->update(['is_active' => $data['is_active'], 'effective_to' => $effectiveTo]);
            CommissionRuleEvent::create([
                'commission_rule_id' => $commissionRule->id,
                'event_type' => $data['is_active'] ? 'activated' : 'deactivated',
                'previous_rate' => $previousRate, 'new_rate' => $commissionRule->commission_rate,
                'previous_active' => $previousActive, 'new_active' => $data['is_active'],
                'note' => 'Commission rule status changed.', 'actor_id' => $request->user()?->id,
            ]);
        });

        return response()->json([
            'message' => 'Commission rule status updated. Its effective period is retained; no financial transaction was created.',
            'rule' => $commissionRule->fresh()->load('business:id,name,business_type', 'creator:id,name'),
        ]);
    }


    public function exportPreview(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('commission_rules', function ($join): void {
                $join->on('commission_rules.business_id', '=', 'order_items.business_id')
                    ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                    ->where(function ($period): void {
                        $period->whereNull('commission_rules.effective_to')
                            ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                    })
                    ->where(function ($state): void {
                        $state->where('commission_rules.is_active', true)
                            ->orWhereNotNull('commission_rules.effective_to');
                    });
            })
            ->join('businesses', 'businesses.id', '=', 'commission_rules.business_id')
            ->where('orders.payment_status', 'paid')
            ->where('order_items.fulfillment_status', 'delivered')
            ->when($filters['business_id'] ?? null, fn ($query, int $businessId) => $query->where('order_items.business_id', $businessId))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date))
            ->select([
                'orders.order_number',
                'orders.currency_code',
                'orders.created_at as order_date',
                'businesses.name as business_name',
                'order_items.product_name',
                'order_items.quantity',
                'order_items.line_total',
                'commission_rules.commission_rate',
            ])
            ->selectRaw('ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2) as commission_preview')
            ->orderBy('businesses.name')
            ->orderBy('orders.created_at')
            ->orderBy('order_items.id');

        return response()->streamDownload(function () use ($items): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['CHACHA - READ-ONLY COMMISSION ESTIMATE']);
            fputcsv($handle, ['Estimate only; not a payable balance. Refunds, chargebacks, fees, reserves and payout adjustments are not represented.']);
            fputcsv($handle, []);
            fputcsv($handle, ['Order number', 'Order date', 'Seller', 'Currency', 'Product', 'Quantity', 'Delivered item sales', 'Commission rate (%)', 'Estimated commission']);

            $items->chunk(500, function ($rows) use ($handle): void {
                foreach ($rows as $row) {
                    fputcsv($handle, [
                        $row->order_number,
                        $row->order_date,
                        $row->business_name,
                        $row->currency_code,
                        $row->product_name,
                        $row->quantity,
                        $row->line_total,
                        $row->commission_rate,
                        $row->commission_preview,
                    ]);
                }
            });

            fclose($handle);
        }, 'chacha-commission-estimate.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'business_id' => ['sometimes', 'integer', 'exists:businesses,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $eligible = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.payment_status', 'paid')
            ->where('order_items.fulfillment_status', 'delivered')
            ->when($filters['business_id'] ?? null, fn ($query, int $businessId) => $query->where('order_items.business_id', $businessId))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('orders.created_at', '<=', $date));

        $matched = (clone $eligible)
            ->join('commission_rules', function ($join): void {
                $join->on('commission_rules.business_id', '=', 'order_items.business_id')
                    ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                    ->where(function ($period): void {
                        $period->whereNull('commission_rules.effective_to')
                            ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                    })
                    ->where(function ($state): void {
                        $state->where('commission_rules.is_active', true)
                            ->orWhereNotNull('commission_rules.effective_to');
                    });
            })
            ->join('businesses', 'businesses.id', '=', 'commission_rules.business_id');

        $totals = (clone $matched)
            ->select([
                'businesses.id as business_id',
                'businesses.name as business_name',
                'orders.currency_code',
            ])
            ->selectRaw('COUNT(order_items.id) as eligible_items')
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) as eligible_item_sales')
            ->selectRaw('COALESCE(SUM(ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2)), 0) as commission_preview')
            ->selectRaw('COALESCE(SUM(order_items.line_total - ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2)), 0) as estimated_seller_proceeds_before_adjustments')
            ->groupBy('businesses.id', 'businesses.name', 'orders.currency_code')
            ->orderBy('businesses.name')
            ->get();

        $items = (clone $matched)
            ->select([
                'order_items.id',
                'order_items.product_name',
                'order_items.quantity',
                'order_items.line_total',
                'order_items.fulfillment_status',
                'orders.order_number',
                'orders.currency_code',
                'orders.created_at as order_date',
                'businesses.name as business_name',
                'commission_rules.commission_rate',
            ])
            ->selectRaw('ROUND(order_items.line_total * commission_rules.commission_rate / 100, 2) as commission_preview')
            ->orderByDesc('orders.created_at')
            ->orderByDesc('order_items.id')
            ->paginate($filters['per_page'] ?? 25, ['*'], 'page', $filters['page'] ?? 1);

        $unmatchedCount = (clone $eligible)
            ->where(function ($query): void {
                $query->whereNull('order_items.business_id')
                    ->orWhereNotExists(function ($subquery): void {
                        $subquery->select(DB::raw(1))
                            ->from('commission_rules')
                            ->whereColumn('commission_rules.business_id', 'order_items.business_id')
                            ->whereRaw('DATE(orders.created_at) >= commission_rules.effective_from')
                            ->where(function ($period): void {
                                $period->whereNull('commission_rules.effective_to')
                                    ->orWhereRaw('DATE(orders.created_at) <= commission_rules.effective_to');
                            })
                            ->where(function ($state): void {
                                $state->where('commission_rules.is_active', true)
                                    ->orWhereNotNull('commission_rules.effective_to');
                            });
                    });
            })
            ->count('order_items.id');

        return response()->json([
            'totals' => $totals,
            'items' => $items->items(),
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
            ],
            'unmatched_items_count' => $unmatchedCount,
            'notice' => 'Read-only estimate based on paid orders and delivered order items. Shipping and tax are excluded. Refunds, chargebacks, fees, reserves and payout adjustments are not represented; this is not a payable balance.',
            'filters' => [
                'business_id' => $filters['business_id'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
        ]);
    }
}
