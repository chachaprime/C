<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\DistributorRetailer;
use App\Models\DistributorSalesOrder;
use App\Models\DistributorSalesTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DistributorSalesTargetController extends Controller
{
    private function ensureDistributor(Business $business): void
    {
        abort_unless($business->business_type === 'distributor', 404);
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $targets = DistributorSalesTarget::query()->where('distributor_business_id', $business->id)
            ->with(['territory:id,territory_name,city_id', 'territory.city:id,name', 'retailerLink.retailer:id,name'])
            ->orderByDesc('starts_on')->get();

        $targets->transform(function (DistributorSalesTarget $target) use ($business): array {
            $orders = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
                ->where('status', 'dispatched')
                ->where('currency_code', $target->currency_code)
                ->whereBetween('dispatched_at', [$target->starts_on->startOfDay(), $target->ends_on->endOfDay()])
                ->when($target->retailer_link_id, fn ($q) => $q->where('retailer_link_id', $target->retailer_link_id))
                ->when($target->territory_id, fn ($q) => $q->whereHas('retailerLink', fn ($link) => $link->where('territory_id', $target->territory_id)))
                ->selectRaw('COUNT(*) as order_count, COALESCE(SUM(total_minor), 0) as revenue_minor')
                ->first();

            $revenue = (int) ($orders->revenue_minor ?? 0);
            $count = (int) ($orders->order_count ?? 0);
            $revenueTarget = (int) $target->revenue_target_minor;
            $ordersTarget = (int) $target->orders_target;

            return [
                'id' => $target->id,
                'target_name' => $target->target_name,
                'period_type' => $target->period_type,
                'starts_on' => $target->starts_on->toDateString(),
                'ends_on' => $target->ends_on->toDateString(),
                'currency_code' => $target->currency_code,
                'revenue_target_minor' => $revenueTarget,
                'orders_target' => $ordersTarget,
                'status' => $target->status,
                'territory' => $target->territory,
                'retailer' => $target->retailerLink ? [
                    'id' => $target->retailerLink->id,
                    'territory_id' => $target->retailerLink->territory_id,
                    'retailer' => $target->retailerLink->retailer,
                ] : null,
                'notes' => $target->notes,
                'actual_revenue_minor' => $revenue,
                'actual_orders' => $count,
                'revenue_progress_percent' => $revenueTarget > 0 ? round($revenue / $revenueTarget * 100, 1) : null,
                'orders_progress_percent' => $ordersTarget > 0 ? round($count / $ordersTarget * 100, 1) : null,
            ];
        });

        return response()->json([
            'targets' => $targets,
            'territories' => $business->id ? \App\Models\DistributorTerritory::query()->where('business_id', $business->id)->where('status', 'active')->with('city:id,name')->get(['id', 'territory_name', 'city_id']) : [],
            'retailers' => DistributorRetailer::query()->where('distributor_business_id', $business->id)->where('status', 'active')->with('retailer:id,name')->get(),
        ]);
    }


    public function territoryReport(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'currency_code' => ['nullable', 'string', 'size:3'],
        ]);

        $orders = DistributorSalesOrder::query()
            ->join('distributor_retailers as retailer_links', 'retailer_links.id', '=', 'distributor_sales_orders.retailer_link_id')
            ->leftJoin('distributor_territories as territories', 'territories.id', '=', 'retailer_links.territory_id')
            ->where('distributor_sales_orders.distributor_business_id', $business->id)
            ->where('distributor_sales_orders.status', 'dispatched')
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->where('distributor_sales_orders.dispatched_at', '>=', $date.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->where('distributor_sales_orders.dispatched_at', '<=', $date.' 23:59:59'))
            ->when($filters['currency_code'] ?? null, fn ($q, $currency) => $q->where('distributor_sales_orders.currency_code', strtoupper($currency)))
            ->selectRaw('retailer_links.territory_id, COALESCE(territories.territory_name, ?) as territory_name, distributor_sales_orders.currency_code, COUNT(distributor_sales_orders.id) as order_count, COUNT(DISTINCT retailer_links.id) as retailer_count, COALESCE(SUM(distributor_sales_orders.total_minor), 0) as revenue_minor', ['Unassigned territory'])
            ->groupBy('retailer_links.territory_id', 'territories.territory_name', 'distributor_sales_orders.currency_code')
            ->orderByDesc('revenue_minor')
            ->get();

        return response()->json([
            'report' => $orders,
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'currency_code' => isset($filters['currency_code']) ? strtoupper($filters['currency_code']) : null,
            ],
        ]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'target_name' => ['required', 'string', 'max:140'],
            'period_type' => ['required', Rule::in(['monthly', 'quarterly', 'yearly', 'custom'])],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'currency_code' => ['required', 'string', 'size:3'],
            'revenue_target_minor' => ['sometimes', 'integer', 'min:0', 'max:999999999999'],
            'orders_target' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'territory_id' => ['nullable', 'integer', Rule::exists('distributor_territories', 'id')->where('business_id', $business->id)->where('status', 'active')],
            'retailer_link_id' => ['nullable', 'integer', Rule::exists('distributor_retailers', 'id')->where('distributor_business_id', $business->id)->where('status', 'active')],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (!empty($data['territory_id']) && !empty($data['retailer_link_id'])) {
            abort_unless(DistributorRetailer::query()->where('distributor_business_id', $business->id)
                ->whereKey($data['retailer_link_id'])->where('territory_id', $data['territory_id'])->exists(), 422,
                'Selected retailer does not belong to the selected territory.');
        }

        $target = DistributorSalesTarget::query()->create([
            'distributor_business_id' => $business->id,
            ...$data,
            'currency_code' => strtoupper($data['currency_code']),
            'revenue_target_minor' => $data['revenue_target_minor'] ?? 0,
            'orders_target' => $data['orders_target'] ?? 0,
            'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['target' => $target->load(['territory:id,territory_name,city_id', 'retailerLink.retailer:id,name'])], 201);
    }

    public function updateStatus(Request $request, Business $business, DistributorSalesTarget $target): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $target->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'paused', 'closed'])]]);
        $target->update(['status' => $data['status']]);
        return response()->json(['target' => $target->fresh()]);
    }
}
