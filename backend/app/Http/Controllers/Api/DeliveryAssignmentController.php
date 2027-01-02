<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryAssignment;
use App\Models\Order;
use App\Models\User;
use App\Notifications\EcosystemNotification;
use App\Services\DeliveryRoutePlanner;
use App\Services\RiderEarningsService;
use App\Services\Affiliates\AffiliateCommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeliveryAssignmentController extends Controller
{
    public function assign(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'rider_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'delivery_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $rider = User::query()->findOrFail($data['rider_id']);
        if (! $rider->hasRole('rider') || $rider->riderProfile?->approval_status !== 'approved' || $rider->riderProfile?->availability_status !== 'available') {
            throw ValidationException::withMessages([
                'rider_id' => ['The selected user does not have the rider role.'],
            ]);
        }

        $orderCityId = data_get($order->shipping_address, 'city_id');
        if ($orderCityId && ! $rider->riderProfile->cities()->whereKey($orderCityId)->exists()) {
            throw ValidationException::withMessages([
                'rider_id' => ['The selected rider is not assigned to this order city.'],
            ]);
        }

        $assignment = DB::transaction(function () use ($order, $rider, $request, $data): DeliveryAssignment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->items()->where('fulfillment_status', '!=', 'ready_to_ship')->exists()) {
                throw ValidationException::withMessages([
                    'order' => ['All order items must be ready to ship before assigning a rider.'],
                ]);
            }

            if (DeliveryAssignment::query()->where('order_id', $lockedOrder->id)
                ->whereIn('status', ['assigned', 'picked_up', 'in_transit'])->exists()) {
                throw ValidationException::withMessages([
                    'order' => ['This order already has an active delivery assignment.'],
                ]);
            }

            $created = DeliveryAssignment::query()->create([
                'order_id' => $lockedOrder->id,
                'rider_id' => $rider->id,
                'assigned_by' => $request->user()->id,
                'tracking_code' => 'CH'.now()->format('ymd').Str::upper(Str::random(10)),
                'status' => 'assigned',
                'delivery_note' => $data['delivery_note'] ?? null,
            ]);
            $rider->riderProfile()->update(['availability_status' => 'busy']);

            return $created;
        });

        $assignment->load('order:id,order_number,user_id');
        $rider->notify(new EcosystemNotification(
            'New delivery assigned to you',
            'Order '.$assignment->order->order_number.' has been assigned to you. Tracking code: '.$assignment->tracking_code.'. Open your rider dashboard for delivery details.',
            '/rider/deliveries', 'delivery', ['order_id' => $order->id, 'assignment_id' => $assignment->id],
        ));
        User::find($assignment->order->user_id)?->notify(new EcosystemNotification(
            'A rider has been assigned to your order',
            'A CHACHA rider has been assigned to order '.$assignment->order->order_number.'. Tracking code: '.$assignment->tracking_code.'.',
            '/customer/orders', 'delivery', ['order_id' => $order->id, 'assignment_id' => $assignment->id],
        ));
        return response()->json($assignment, 201);
    }

    public function autoAssign(Request $request, Order $order): JsonResponse
    {
        $destination = $order->shipping_address ?? [];
        if (! isset($destination['latitude'], $destination['longitude'])) {
            throw ValidationException::withMessages([
                'order' => ['This order has no delivery coordinates. Add GPS coordinates to the saved address before automatic assignment.'],
            ]);
        }

        if (! isset($destination['city_id'])) {
            throw ValidationException::withMessages([
                'order' => ['This order has no city assignment. City information is required for multi-city dispatch.'],
            ]);
        }

        $riders = User::query()
            ->whereHas('roles', fn ($query) => $query->where('code', 'rider'))
            ->whereHas('riderProfile.cities', fn ($query) => $query->where('cities.id', $destination['city_id']))
            ->whereHas('riderProfile', fn ($query) => $query
                ->where('approval_status', 'approved')
                ->where('availability_status', 'available')
                ->where('location_sharing_enabled', true)
                ->where('location_updated_at', '>=', now()->subSeconds(90))
                ->whereNotNull('latitude')->whereNotNull('longitude'))
            ->with('riderProfile')
            ->get();

        $nearest = $riders->sortBy(function (User $rider) use ($destination): float {
            return $this->distanceKm(
                (float) $rider->riderProfile->latitude,
                (float) $rider->riderProfile->longitude,
                (float) $destination['latitude'],
                (float) $destination['longitude'],
            );
        })->first();

        if (! $nearest) {
            throw ValidationException::withMessages([
                'rider_id' => ['No approved and available rider with a recent shared GPS location was found.'],
            ]);
        }

        $request->merge(['rider_id' => $nearest->id]);

        return $this->assign($request, $order);
    }

    private function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0088;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public function scanHandover(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tracking_code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9]+$/'],
        ]);

        $assignment = DeliveryAssignment::query()
            ->where('tracking_code', $data['tracking_code'])
            ->where('rider_id', $request->user()->id)
            ->firstOrFail();

        if ($assignment->status !== 'assigned') {
            throw ValidationException::withMessages([
                'tracking_code' => ['This parcel is not awaiting rider pickup.'],
            ]);
        }

        $assignment = DB::transaction(function () use ($assignment): DeliveryAssignment {
            $locked = DeliveryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            if ($locked->status !== 'assigned') {
                throw ValidationException::withMessages([
                    'tracking_code' => ['This parcel has already been picked up or changed.'],
                ]);
            }

            $locked->update(['status' => 'picked_up', 'picked_up_at' => now()]);
            $locked->order()->update(['status' => 'shipped']);
            $locked->order->items()->where('fulfillment_status', 'ready_to_ship')->update([
                'fulfillment_status' => 'shipped',
                'fulfilled_at' => now(),
            ]);

            return $locked;
        });

        return response()->json([
            'message' => 'Parcel handover confirmed.',
            'delivery' => $assignment->fresh()->load('order:id,order_number'),
        ]);
    }

    public function dispatchOptions(): JsonResponse
    {
        $riders = User::query()
            ->whereHas('roles', fn ($query) => $query->where('code', 'rider'))
            ->whereHas('riderProfile', fn ($query) => $query->where('approval_status', 'approved')->where('availability_status', 'available'))
            ->with(['riderProfile:id,user_id,latitude,longitude,location_updated_at,location_sharing_enabled,availability_status', 'riderProfile.cities:id,name,country_id'])
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        $orders = Order::query()
            ->whereHas('items')
            ->whereDoesntHave('deliveryAssignments', fn ($query) => $query
                ->whereIn('status', ['assigned', 'picked_up', 'in_transit']))
            ->whereDoesntHave('items', fn ($query) => $query
                ->where('fulfillment_status', '!=', 'ready_to_ship'))
            ->with('items:id,order_id,product_name,quantity,line_total')
            ->latest()
            ->paginate(30);

        return response()->json(['riders' => $riders, 'orders' => $orders]);
    }


    public function routePlan(Request $request, DeliveryRoutePlanner $planner): JsonResponse
    {
        $profile = $request->user()->riderProfile;
        abort_unless($profile, 403, 'Rider profile is required.');

        if (! $profile->location_sharing_enabled || ! $profile->location_updated_at?->greaterThan(now()->subSeconds(90))
            || $profile->latitude === null || $profile->longitude === null) {
            throw ValidationException::withMessages([
                'location' => ['Share a fresh GPS location to calculate your delivery route.'],
            ]);
        }

        $assignments = DeliveryAssignment::query()
            ->where('rider_id', $request->user()->id)
            ->whereIn('status', ['assigned', 'picked_up', 'in_transit'])
            ->with('order:id,order_number,shipping_address')
            ->get();

        $stops = [];
        foreach ($assignments as $assignment) {
            $address = $assignment->order->shipping_address ?? [];
            if (! isset($address['latitude'], $address['longitude'])) {
                continue;
            }
            $stops[] = [
                'assignment_id' => $assignment->id,
                'order_id' => $assignment->order_id,
                'order_number' => $assignment->order->order_number,
                'tracking_code' => $assignment->tracking_code,
                'status' => $assignment->status,
                'latitude' => (float) $address['latitude'],
                'longitude' => (float) $address['longitude'],
            ];
        }

        $plan = $planner->plan([
            'latitude' => (float) $profile->latitude,
            'longitude' => (float) $profile->longitude,
        ], $stops);

        return response()->json($plan + [
            'origin' => ['latitude' => (float) $profile->latitude, 'longitude' => (float) $profile->longitude],
            'skipped_stops_without_coordinates' => $assignments->count() - count($stops),
            'note' => $plan['method'] === 'road_network'
                ? 'Road-network distance and duration from the configured routing service; traffic may not be included.'
                : 'Approximate straight-line GPS distance only. This is not a road or traffic route.',
        ]);
    }

    public function myDeliveries(Request $request): JsonResponse
    {
        return response()->json(
            DeliveryAssignment::query()
                ->where('rider_id', $request->user()->id)
                ->with('order:id,order_number,shipping_address,currency_code')
                ->latest('assigned_at')
                ->paginate(20)
        );
    }

    public function updateStatus(Request $request, DeliveryAssignment $assignment, AffiliateCommissionService $affiliateCommissions): JsonResponse
    {
        abort_unless($assignment->rider_id === $request->user()->id, 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(['picked_up', 'in_transit', 'failed'])],
            'delivery_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $allowed = [
            'assigned' => ['picked_up', 'failed'],
            'picked_up' => ['in_transit', 'failed'],
            'in_transit' => ['failed'],
            'delivered' => [],
            'failed' => [],
        ];

        if (! in_array($data['status'], $allowed[$assignment->status] ?? [], true)) {
            return response()->json([
                'message' => 'This delivery status transition is not allowed.',
                'current_status' => $assignment->status,
            ], 422);
        }

        $updates = [
            'status' => $data['status'],
            'delivery_note' => $data['delivery_note'] ?? $assignment->delivery_note,
        ];
        if ($data['status'] === 'picked_up') {
            $updates['picked_up_at'] = now();
        }
        if ($data['status'] === 'delivered') {
            $updates['delivered_at'] = now();
        }

        $assignment = DB::transaction(function () use ($assignment, $updates, $data, $affiliateCommissions): DeliveryAssignment {
            $locked = DeliveryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $allowed = [
                'assigned' => ['picked_up', 'failed'],
                'picked_up' => ['in_transit', 'failed'],
                'in_transit' => ['delivered', 'failed'],
                'delivered' => [],
                'failed' => [],
            ];

            if (! in_array($data['status'], $allowed[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => ['This delivery status transition is no longer available. Refresh and try again.'],
                ]);
            }

            $locked->update($updates);
            if ($data['status'] === 'delivered') {
                $locked->order()->update(['status' => 'delivered']);
                $locked->order->items()->update([
                    'fulfillment_status' => 'delivered',
                    'fulfilled_at' => now(),
                ]);
                $affiliateCommissions->recordEligibleForOrder($locked->order_id);
            } elseif ($data['status'] === 'picked_up') {
                $locked->order()->update(['status' => 'shipped']);
                $locked->order->items()->where('fulfillment_status', 'ready_to_ship')->update([
                    'fulfillment_status' => 'shipped',
                    'fulfilled_at' => now(),
                ]);
            } elseif ($data['status'] === 'failed') {
                $locked->rider->riderProfile?->update(['availability_status' => 'available']);
            }

            return $locked;
        });

        $assignment->load('order:id,order_number,user_id');
        User::find($assignment->order->user_id)?->notify(new EcosystemNotification(
            'Delivery status updated',
            'Your order '.$assignment->order->order_number.' delivery status is now '.$assignment->status.'.'.(! empty($assignment->delivery_note) ? ' Note: '.$assignment->delivery_note : ''),
            '/customer/orders', 'delivery', ['order_id' => $assignment->order_id, 'assignment_id' => $assignment->id, 'status' => $assignment->status],
        ));
        return response()->json($assignment->fresh()->load('order:id,order_number'));
    }

    public function submitProof(Request $request, DeliveryAssignment $assignment, RiderEarningsService $earnings, AffiliateCommissionService $affiliateCommissions): JsonResponse
    {
        abort_unless($assignment->rider_id === $request->user()->id, 404);

        $data = $request->validate([
            'proof_photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'recipient_signature' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'delivery_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        if ($assignment->status !== 'in_transit') {
            throw ValidationException::withMessages([
                'status' => ['Delivery proof can only be submitted while the parcel is in transit.'],
            ]);
        }

        $photoPath = $request->file('proof_photo')->store('delivery-proofs', 'public');
        $signaturePath = isset($data['recipient_signature'])
            ? $request->file('recipient_signature')->store('delivery-signatures', 'public')
            : null;

        try {
            $assignment = DB::transaction(function () use ($assignment, $photoPath, $signaturePath, $data, $earnings, $affiliateCommissions): DeliveryAssignment {
                $locked = DeliveryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
                if ($locked->status !== 'in_transit') {
                    throw ValidationException::withMessages([
                        'status' => ['This delivery is no longer awaiting proof.'],
                    ]);
                }

                $locked->update([
                    'status' => 'delivered',
                    'delivered_at' => now(),
                    'proof_photo_path' => $photoPath,
                    'recipient_signature_path' => $signaturePath,
                    'proof_submitted_at' => now(),
                    'delivery_note' => $data['delivery_note'] ?? $locked->delivery_note,
                ]);

                $locked->order()->update(['status' => 'delivered']);
                $locked->order->items()->update([
                    'fulfillment_status' => 'delivered',
                    'fulfilled_at' => now(),
                ]);
                $earnings->creditMarketplaceDelivery($locked);
                $affiliateCommissions->recordEligibleForOrder($locked->order_id);
                $locked->rider->riderProfile?->update(['availability_status' => 'available']);

                return $locked;
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete(array_filter([$photoPath, $signaturePath]));
            throw $exception;
        }

        $assignment->load('order:id,order_number,user_id');
        User::find($assignment->order->user_id)?->notify(new EcosystemNotification(
            'Your order has been delivered',
            'Delivery proof has been recorded for order '.$assignment->order->order_number.'. Thank you for shopping with CHACHA.',
            '/customer/orders', 'delivery', ['order_id' => $assignment->order_id, 'assignment_id' => $assignment->id],
        ));
        return response()->json([
            'message' => 'Delivery proof saved and order marked delivered.',
            'delivery' => $assignment->fresh()->load('order:id,order_number'),
        ]);
    }

    public function track(string $trackingCode): JsonResponse
    {
        $distributorDelivery = \App\Models\DistributorSalesDelivery::query()
            ->with(['order:id,order_number', 'rider.riderProfile', 'events'])
            ->where('tracking_code', $trackingCode)
            ->first();

        if ($distributorDelivery) {
            $profile = $distributorDelivery->rider?->riderProfile;
            $isMoving = in_array($distributorDelivery->status, ['picked_up', 'in_transit'], true);

            return response()->json([
                'tracking_code' => $distributorDelivery->tracking_code,
                'status' => $distributorDelivery->status,
                'assigned_at' => $distributorDelivery->assigned_at,
                'picked_up_at' => $distributorDelivery->picked_up_at,
                'in_transit_at' => $distributorDelivery->in_transit_at,
                'delivered_at' => $distributorDelivery->delivered_at,
                'failed_at' => $distributorDelivery->failed_at,
                'order_number' => $distributorDelivery->order?->order_number,
                'proof_received' => $distributorDelivery->proof_submitted_at !== null,
                'proof_submitted_at' => $distributorDelivery->proof_submitted_at,
                'events' => $distributorDelivery->events->map(fn ($event) => [
                    'status' => $event->to_status,
                    'note' => $event->to_status === 'delivered' ? 'Delivery proof recorded.' : $event->note,
                    'created_at' => $event->created_at,
                ])->values(),
                'rider_location' => $isMoving && $profile?->location_sharing_enabled
                    && $profile->location_updated_at?->greaterThan(now()->subSeconds(90))
                    ? [
                        'latitude' => $profile->latitude,
                        'longitude' => $profile->longitude,
                        'updated_at' => $profile->location_updated_at,
                    ]
                    : null,
            ]);
        }

        $assignment = DeliveryAssignment::query()
            ->where('tracking_code', $trackingCode)
            ->firstOrFail();

        return response()->json([
            'tracking_code' => $assignment->tracking_code,
            'status' => $assignment->status,
            'assigned_at' => $assignment->assigned_at,
            'picked_up_at' => $assignment->picked_up_at,
            'delivered_at' => $assignment->delivered_at,
            'order_number' => $assignment->order->order_number,
            'rider_location' => in_array($assignment->status, ['picked_up', 'in_transit'], true) && $assignment->rider->riderProfile?->location_sharing_enabled
                && $assignment->rider->riderProfile?->location_updated_at?->greaterThan(now()->subSeconds(90))
                ? [
                    'latitude' => $assignment->rider->riderProfile->latitude,
                    'longitude' => $assignment->rider->riderProfile->longitude,
                    'updated_at' => $assignment->rider->riderProfile->location_updated_at,
                ]
                : null,
        ]);
    }
}
