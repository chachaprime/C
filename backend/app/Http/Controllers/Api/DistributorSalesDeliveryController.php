<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\DistributorSalesDelivery;
use App\Models\DistributorSalesDeliveryEvent;
use App\Models\DistributorSalesOrder;
use App\Models\User;
use App\Notifications\EcosystemNotification;
use App\Services\RiderEarningsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DistributorSalesDeliveryController extends Controller
{
    private function ensureDistributor(Business $business): void
    {
        abort_unless($business->business_type === 'distributor', 404);
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $deliveries = DistributorSalesDelivery::query()->where('distributor_business_id', $business->id)
            ->with(['order:id,order_number,total_minor,currency_code,status', 'order.retailerLink.retailer:id,name', 'city:id,name,country_id', 'rider:id,name,phone', 'events.actor:id,name'])
            ->latest()->paginate(30);

        $orders = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
            ->where('status', 'dispatched')->whereDoesntHave('delivery')
            ->with(['retailerLink.territory.city:id,name,country_id', 'retailerLink.retailer:id,name', 'warehouse:id,name'])
            ->latest()->get();

        $riders = User::query()->whereHas('roles', fn ($q) => $q->where('code', 'rider'))
            ->whereHas('riderProfile', fn ($q) => $q->where('approval_status', 'approved')->where('availability_status', 'available'))
            ->with(['riderProfile:id,user_id,phone,vehicle_type,availability_status,approval_status', 'riderProfile.cities:id,name,country_id'])
            ->orderBy('name')->get(['id', 'name', 'email']);

        return response()->json(['deliveries' => $deliveries, 'dispatched_orders' => $orders, 'available_riders' => $riders]);
    }

    public function assign(Request $request, Business $business, DistributorSalesOrder $order): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $order->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'rider_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'delivery_note' => ['nullable', 'string', 'max:1500'],
        ]);

        $delivery = DB::transaction(function () use ($request, $business, $order, $data): DistributorSalesDelivery {
            $lockedOrder = DistributorSalesOrder::query()->where('distributor_business_id', $business->id)
                ->lockForUpdate()->with('retailerLink.territory.city')->findOrFail($order->id);
            abort_unless($lockedOrder->status === 'dispatched', 409, 'Only dispatched wholesale orders can be assigned to a rider.');
            abort_if($lockedOrder->delivery()->exists(), 409, 'This wholesale order already has a delivery assignment.');

            $rider = User::query()->whereKey($data['rider_id'])->lockForUpdate()->firstOrFail();
            $profile = $rider->riderProfile;
            abort_unless($rider->hasRole('rider') && $profile?->approval_status === 'approved' && $profile?->availability_status === 'available', 422, 'Selected rider must be approved and available.');
            $cityId = $lockedOrder->retailerLink?->territory?->city_id;
            abort_unless($cityId, 422, 'Retailer territory must have a valid city.');
            abort_unless($profile->cities()->whereKey($cityId)->exists(), 422, 'Selected rider does not cover the retailer territory city.');

            $created = DistributorSalesDelivery::query()->create([
                'distributor_business_id' => $business->id,
                'sales_order_id' => $lockedOrder->id,
                'city_id' => $cityId,
                'rider_id' => $rider->id,
                'assigned_by' => $request->user()->id,
                'tracking_code' => 'CHD'.now()->format('ymd').Str::upper(Str::random(10)),
                'status' => 'assigned',
                'assigned_at' => now(),
                'delivery_note' => $data['delivery_note'] ?? null,
            ]);
            $created->events()->create([
                'from_status' => null, 'to_status' => 'assigned',
                'note' => $data['delivery_note'] ?? 'Rider assigned by distributor.',
                'actor_id' => $request->user()->id,
            ]);
            $profile->update(['availability_status' => 'busy']);
            return $created;
        });

        $delivery->load(['order:id,order_number,retailer_link_id', 'order.retailerLink.retailer:id,name,created_by', 'rider:id,name']);
        User::find($delivery->assigned_by)?->notify(new EcosystemNotification(
            'Wholesale delivery rider assigned',
            'A rider has been assigned to wholesale order '.$delivery->order->order_number.'. Tracking code: '.$delivery->tracking_code.'.',
            '/distributor/deliveries', 'distributor_delivery', ['delivery_id' => $delivery->id, 'order_id' => $delivery->sales_order_id],
        ));
        $delivery->rider?->notify(new EcosystemNotification(
            'New wholesale delivery assigned',
            'Wholesale order '.$delivery->order->order_number.' has been assigned to you. Tracking code: '.$delivery->tracking_code.'.',
            '/rider/deliveries', 'delivery', ['delivery_id' => $delivery->id, 'order_id' => $delivery->sales_order_id],
        ));
        return response()->json(['delivery' => $delivery->load(['order:id,order_number', 'rider:id,name', 'city:id,name'])], 201);
    }

    public function myDeliveries(Request $request): JsonResponse
    {
        $deliveries = DistributorSalesDelivery::query()->where('rider_id', $request->user()->id)
            ->with(['order:id,order_number,total_minor,currency_code,status', 'order.retailerLink.retailer:id,name', 'city:id,name,country_id', 'distributor:id,name', 'events.actor:id,name'])
            ->latest()->paginate(30);
        return response()->json($deliveries);
    }

    public function submitProof(Request $request, DistributorSalesDelivery $delivery, RiderEarningsService $earnings): JsonResponse
    {
        abort_unless((int) $delivery->rider_id === (int) $request->user()->id, 404);

        $data = $request->validate([
            'proof_photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'recipient_signature' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'recipient_name' => ['required', 'string', 'max:160'],
            'recipient_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'proof_note' => ['required', 'string', 'min:5', 'max:1500'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ]);

        if ($delivery->status !== 'in_transit') {
            throw ValidationException::withMessages([
                'status' => ['Proof can only be submitted for a delivery that is in transit.'],
            ]);
        }

        $photoPath = $request->file('proof_photo')->store('distributor-delivery-proofs', 'public');
        $signaturePath = isset($data['recipient_signature'])
            ? $request->file('recipient_signature')->store('distributor-delivery-signatures', 'public')
            : null;

        try {
            $updated = DB::transaction(function () use ($request, $delivery, $data, $photoPath, $signaturePath, $earnings): DistributorSalesDelivery {
                $locked = DistributorSalesDelivery::query()->lockForUpdate()->findOrFail($delivery->id);
                abort_unless((int) $locked->rider_id === (int) $request->user()->id, 404);
                if ($locked->status !== 'in_transit') {
                    throw ValidationException::withMessages([
                        'status' => ['This delivery is no longer awaiting proof.'],
                    ]);
                }

                $from = $locked->status;
                $locked->update([
                    'status' => 'delivered',
                    'delivered_at' => now(),
                    'proof_note' => $data['proof_note'],
                    'recipient_name' => $data['recipient_name'],
                    'recipient_phone' => $data['recipient_phone'] ?? null,
                    'proof_photo_path' => $photoPath,
                    'recipient_signature_path' => $signaturePath,
                    'proof_latitude' => $data['latitude'] ?? null,
                    'proof_longitude' => $data['longitude'] ?? null,
                    'proof_submitted_at' => now(),
                ]);
                $locked->events()->create([
                    'from_status' => $from,
                    'to_status' => 'delivered',
                    'note' => 'Proof submitted by '.$data['recipient_name'].'. '.$data['proof_note'],
                    'actor_id' => $request->user()->id,
                ]);
                $locked->rider?->riderProfile?->update(['availability_status' => 'available']);
                $earnings->creditDistributorDelivery($locked);

                return $locked->fresh(['order:id,order_number,retailer_link_id', 'order.retailerLink.retailer:id,name,created_by', 'rider:id,name', 'city:id,name', 'events.actor:id,name']);
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete(array_filter([$photoPath, $signaturePath]));
            throw $exception;
        }

        User::find($updated->assigned_by)?->notify(new EcosystemNotification(
            'Wholesale delivery completed',
            'Order '.$updated->order->order_number.' was delivered to '.$updated->recipient_name.'. Proof of delivery has been recorded.',
            '/distributor/deliveries', 'distributor_delivery', ['delivery_id' => $updated->id, 'status' => 'delivered'],
        ));
        return response()->json([
            'message' => 'Proof of delivery saved and the wholesale delivery marked as delivered.',
            'delivery' => $updated,
            'proof_photo_url' => Storage::disk('public')->url($photoPath),
            'signature_url' => $signaturePath ? Storage::disk('public')->url($signaturePath) : null,
        ]);
    }

    public function updateStatus(Request $request, DistributorSalesDelivery $delivery): JsonResponse
    {
        abort_unless((int) $delivery->rider_id === (int) $request->user()->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(['picked_up', 'in_transit', 'failed'])],
            'note' => ['required', 'string', 'min:5', 'max:1500'],
        ]);

        $updated = DB::transaction(function () use ($request, $delivery, $data): DistributorSalesDelivery {
            $locked = DistributorSalesDelivery::query()->lockForUpdate()->findOrFail($delivery->id);
            abort_unless((int) $locked->rider_id === (int) $request->user()->id, 404);
            $allowed = [
                'assigned' => ['picked_up'],
                'picked_up' => ['in_transit', 'failed'],
                'in_transit' => ['failed'],
                'delivered' => [],
                'failed' => [],
            ];
            $next = $data['status'];
            if (! in_array($next, $allowed[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => ['This delivery status transition is not allowed.']]);
            }
            $from = $locked->status;
            $changes = ['status' => $next];
            if ($next === 'picked_up') $changes['picked_up_at'] = now();
            if ($next === 'in_transit') $changes['in_transit_at'] = now();
            if ($next === 'failed') $changes['failed_at'] = now();
            $locked->update($changes);
            $locked->events()->create(['from_status' => $from, 'to_status' => $next, 'note' => $data['note'], 'actor_id' => $request->user()->id]);
            if ($next === 'failed') {
                $locked->rider?->riderProfile?->update(['availability_status' => 'available']);
            }
            return $locked->fresh(['order:id,order_number', 'rider:id,name', 'city:id,name', 'events.actor:id,name']);
        });

        User::find($updated->assigned_by)?->notify(new EcosystemNotification(
            'Wholesale delivery status updated',
            'Delivery for order '.$updated->order->order_number.' is now '.$updated->status.'. Note: '.$data['note'],
            '/distributor/deliveries', 'distributor_delivery', ['delivery_id' => $updated->id, 'status' => $updated->status],
        ));
        User::find($updated->order->retailerLink?->retailer?->created_by)?->notify(new EcosystemNotification(
            'Wholesale order delivery update',
            'Your wholesale order '.$updated->order->order_number.' delivery status is now '.$updated->status.'.',
            '/distributor/orders', 'distributor_delivery', ['delivery_id' => $updated->id, 'status' => $updated->status],
        ));
        return response()->json(['delivery' => $updated]);
    }
}
