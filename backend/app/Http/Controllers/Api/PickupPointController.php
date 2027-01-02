<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Notifications\EcosystemNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PickupPointController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $points = DB::table('pickup_points')
            ->when($request->user()->hasRole('pickup_point_manager'), fn ($query) => $query->where('manager_user_id', $request->user()->id));

        $pointIds = (clone $points)->pluck('id');
        $parcels = DB::table('pickup_parcels')->whereIn('pickup_point_id', $pointIds);

        return response()->json([
            'summary' => [
                'pickup_points' => (clone $points)->count(),
                'active_points' => (clone $points)->where('is_active', true)->count(),
                'total_parcels' => (clone $parcels)->count(),
                'in_transit' => (clone $parcels)->where('status', 'in_transit')->count(),
                'ready_for_pickup' => (clone $parcels)->where('status', 'ready_for_pickup')->count(),
                'collected' => (clone $parcels)->where('status', 'collected')->count(),
                'expired' => (clone $parcels)->where('status', 'expired')->count(),
            ],
            'points' => (clone $points)->orderBy('name')->get(),
            'recent_parcels' => (clone $parcels)->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $points = DB::table('pickup_points')
            ->when($request->filled('city_id'), fn ($query) => $query->where('city_id', $request->integer('city_id')))
            ->when($request->filled('provider_code'), fn ($query) => $query->where('provider_code', $request->string('provider_code')->toString()))
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('name')
            ->paginate(30);

        $summary = [
            'total_points' => DB::table('pickup_points')->count(),
            'active_points' => DB::table('pickup_points')->where('is_active', true)->count(),
            'inactive_points' => DB::table('pickup_points')->where('is_active', false)->count(),
            'total_parcels' => DB::table('pickup_parcels')->count(),
            'in_transit' => DB::table('pickup_parcels')->where('status', 'in_transit')->count(),
            'ready_for_pickup' => DB::table('pickup_parcels')->where('status', 'ready_for_pickup')->count(),
            'collected' => DB::table('pickup_parcels')->where('status', 'collected')->count(),
            'expired' => DB::table('pickup_parcels')->where('status', 'expired')->count(),
        ];

        return response()->json(['summary' => $summary, 'points' => $points]);
    }

    public function points(Request $request): JsonResponse
    {
        $query = DB::table('pickup_points')->where('is_active', true);
        if ($request->user()?->hasRole('pickup_point_manager')) {
            $query->where('manager_user_id', $request->user()->id);
        }
        if ($request->filled('city_id')) {
            $query->where('city_id', $request->integer('city_id'));
        }
        if ($request->filled('provider_code')) {
            $query->where('provider_code', $request->string('provider_code')->toString());
        }
        return response()->json(['data' => $query->orderBy('name')->paginate(30)]);
    }

    public function storePoint(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash', 'unique:pickup_points,code'],
            'name' => ['required', 'string', 'max:160'],
            'provider_code' => ['required', 'string', 'max:40'],
            'external_point_id' => ['nullable', 'string', 'max:120'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'address' => ['required', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'opening_hours' => ['nullable', 'array'],
            'manager_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        if (isset($data['opening_hours'])) {
            $data['opening_hours'] = json_encode($data['opening_hours'], JSON_THROW_ON_ERROR);
        }
        $id = DB::table('pickup_points')->insertGetId($data + [
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['point' => DB::table('pickup_points')->find($id)], 201);
    }

    public function updatePoint(Request $request, int $point): JsonResponse
    {
        $record = DB::table('pickup_points')->find($point);
        abort_unless($record, 404);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'provider_code' => ['sometimes', 'required', 'string', 'max:40'],
            'external_point_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address' => ['sometimes', 'required', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'opening_hours' => ['sometimes', 'nullable', 'array'],
            'manager_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['opening_hours'])) {
            $data['opening_hours'] = json_encode($data['opening_hours'], JSON_THROW_ON_ERROR);
        }
        DB::table('pickup_points')->where('id', $point)->update($data + ['updated_at' => now()]);
        return response()->json(['point' => DB::table('pickup_points')->find($point)]);
    }

    public function parcels(Request $request): JsonResponse
    {
        DB::table('pickup_parcels')->whereIn('status', ['in_transit', 'ready_for_pickup'])->whereNotNull('expires_at')->where('expires_at', '<', now())->update(['status' => 'expired', 'updated_at' => now()]);
        $query = DB::table('pickup_parcels as pp')
            ->join('pickup_points as p', 'p.id', '=', 'pp.pickup_point_id')
            ->join('orders as o', 'o.id', '=', 'pp.order_id')
            ->join('users as u', 'u.id', '=', 'o.user_id')
            ->select('pp.id', 'pp.order_id', 'pp.tracking_code', 'pp.status', 'pp.pickup_code_last4', 'pp.arrived_at', 'pp.collected_at', 'pp.expires_at', 'pp.created_at', 'p.name as pickup_point_name', 'p.code as pickup_point_code', 'p.address as pickup_point_address', 'p.contact_phone', 'o.order_number', 'u.name as customer_name')
            ->orderByDesc('pp.id');
        if ($request->user()->hasRole('pickup_point_manager')) {
            $query->where('p.manager_user_id', $request->user()->id);
        }
        if ($request->filled('status')) {
            $query->where('pp.status', $request->string('status')->toString());
        }
        return response()->json(['data' => $query->paginate(30)]);
    }

    public function assignOrder(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'pickup_point_id' => ['required', 'integer', 'exists:pickup_points,id'],
            'staff_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $result = DB::transaction(function () use ($request, $order, $data): array {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $point = DB::table('pickup_points')->where('id', $data['pickup_point_id'])->where('is_active', true)->first();
            abort_unless($point, 422, 'The selected pickup point is not active.');
            $cityId = data_get($locked->shipping_address, 'city_id');
            if ($point->city_id && $cityId && (int) $point->city_id !== (int) $cityId) {
                abort(422, 'The pickup point must be in the order delivery city.');
            }
            abort_if(DB::table('pickup_parcels')->where('order_id', $locked->id)->exists(), 422, 'This order already has a pickup parcel.');
            $code = (string) random_int(100000, 999999);
            $id = DB::table('pickup_parcels')->insertGetId([
                'order_id' => $locked->id,
                'pickup_point_id' => $point->id,
                'tracking_code' => 'CP'.now()->format('ymd').Str::upper(Str::random(8)),
                'pickup_code_hash' => Hash::make($code),
                'pickup_code_encrypted' => Crypt::encryptString($code),
                'pickup_code_last4' => substr($code, -4),
                'status' => 'in_transit',
                'expires_at' => now()->addDays(7),
                'staff_note' => $data['staff_note'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            return ['parcel' => DB::table('pickup_parcels')->find($id), 'point' => $point, 'pickup_code' => $code];
        });
        $customer = User::find($order->user_id);
        $customer?->notify(new EcosystemNotification(
            'Your parcel is assigned to a pickup point',
            'Order '.$order->order_number.' is assigned to '.$result['point']->name.'. Address: '.$result['point']->address.'. Your one-time collection code is '.$result['pickup_code'].'. Keep this code private and show it at collection.',
            '/customer/pickup-parcels',
            'pickup',
            ['order_id' => $order->id, 'tracking_code' => $result['parcel']->tracking_code],
        ));
        if ($result['point']->manager_user_id) {
            User::find($result['point']->manager_user_id)?->notify(new EcosystemNotification(
                'New parcel assigned to your pickup point',
                'Order '.$order->order_number.' is on its way to '.$result['point']->name.'. Tracking: '.$result['parcel']->tracking_code.'.',
                '/pickup/parcels',
                'pickup',
                ['order_id' => $order->id, 'parcel_id' => $result['parcel']->id],
            ));
        }
        return response()->json([
            'message' => 'Pickup point assigned. The customer and pickup manager have been notified by dashboard and email.',
            'parcel' => $result['parcel'],
            'pickup_point' => $result['point'],
            'pickup_code' => $result['pickup_code'],
        ], 201);
    }

    public function autoAssignOrder(Request $request, Order $order): JsonResponse
    {
        $destination = $order->shipping_address ?? [];
        $cityId = data_get($destination, 'city_id');
        abort_unless($cityId, 422, 'The order must have a city ID before a pickup point can be selected.');
        $query = DB::table('pickup_points')->where('is_active', true);
        if ($cityId) {
            $query->where('city_id', $cityId);
        }
        $candidates = $query->get();
        abort_if($candidates->isEmpty(), 422, 'No active pickup point is available for this order city.');
        $latitude = data_get($destination, 'latitude');
        $longitude = data_get($destination, 'longitude');
        $point = $candidates->sortBy(function ($candidate) use ($latitude, $longitude): float {
            if ($latitude === null || $longitude === null || $candidate->latitude === null || $candidate->longitude === null) {
                return PHP_FLOAT_MAX;
            }
            $lat1 = deg2rad((float) $latitude);
            $lat2 = deg2rad((float) $candidate->latitude);
            $latDelta = deg2rad((float) $candidate->latitude - (float) $latitude);
            $lonDelta = deg2rad((float) $candidate->longitude - (float) $longitude);
            $a = sin($latDelta / 2) ** 2 + cos($lat1) * cos($lat2) * sin($lonDelta / 2) ** 2;
            return 6371.0088 * 2 * atan2(sqrt($a), sqrt(1 - $a));
        })->first();
        abort_unless($point, 422, 'No pickup point could be selected for this order.');
        $request->merge(['pickup_point_id' => $point->id]);
        return $this->assignOrder($request, $order);
    }

    public function markArrived(Request $request, int $parcel): JsonResponse
    {
        $record = DB::table('pickup_parcels')->where('id', $parcel)->first();
        abort_unless($record, 404);
        $point = DB::table('pickup_points')->find($record->pickup_point_id);
        abort_unless($point && (! $request->user()->hasRole('pickup_point_manager') || (int) $point->manager_user_id === (int) $request->user()->id), 403);
        abort_unless($record->status === 'in_transit', 422, 'Only parcels in transit can be marked as arrived.');
        DB::table('pickup_parcels')->where('id', $parcel)->update(['status' => 'ready_for_pickup', 'arrived_at' => now(), 'received_by' => $request->user()->id, 'updated_at' => now()]);
        $order = Order::find($record->order_id);
        $customer = $order ? User::find($order->user_id) : null;
        $customer?->notify(new EcosystemNotification(
            'Your parcel is ready for pickup',
            'Order '.($order->order_number ?? $record->order_id).' has arrived at '.$point->name.'. Address: '.$point->address.'. Please open your CHACHA dashboard and show your six-digit collection code at the counter.',
            '/customer/pickup-parcels',
            'pickup',
            ['order_id' => $record->order_id, 'parcel_id' => $parcel],
        ));
        return response()->json(['message' => 'Parcel is ready for customer pickup.', 'parcel' => DB::table('pickup_parcels')->find($parcel)]);
    }

    public function customerParcels(Request $request): JsonResponse
    {
        $rows = DB::table('pickup_parcels as pp')
            ->join('pickup_points as p', 'p.id', '=', 'pp.pickup_point_id')
            ->join('orders as o', 'o.id', '=', 'pp.order_id')
            ->where('o.user_id', $request->user()->id)
            ->orderByDesc('pp.id')
            ->get(['pp.id', 'pp.order_id', 'pp.tracking_code', 'pp.status', 'pp.pickup_code_encrypted', 'pp.pickup_code_last4', 'pp.arrived_at', 'pp.expires_at', 'p.name as pickup_point_name', 'p.address as pickup_point_address', 'p.contact_phone', 'p.latitude', 'p.longitude', 'o.order_number']);
        return response()->json(['data' => $rows->map(function ($row): array {
            return [
                'id' => $row->id, 'order_id' => $row->order_id, 'order_number' => $row->order_number,
                'tracking_code' => $row->tracking_code, 'status' => $row->status,
                'pickup_point_name' => $row->pickup_point_name, 'pickup_point_address' => $row->pickup_point_address,
                'contact_phone' => $row->contact_phone, 'latitude' => $row->latitude, 'longitude' => $row->longitude,
                'pickup_code' => Crypt::decryptString($row->pickup_code_encrypted),
                'pickup_code_last4' => $row->pickup_code_last4, 'arrived_at' => $row->arrived_at, 'expires_at' => $row->expires_at,
            ];
        })]);
    }

    public function collect(Request $request, int $parcel): JsonResponse
    {
        $data = $request->validate(['pickup_code' => ['required', 'digits:6']]);
        $record = DB::table('pickup_parcels')->where('id', $parcel)->first();
        abort_unless($record, 404);
        $point = DB::table('pickup_points')->find($record->pickup_point_id);
        abort_unless($point && (! $request->user()->hasRole('pickup_point_manager') || (int) $point->manager_user_id === (int) $request->user()->id), 403);
        abort_unless($record->status === 'ready_for_pickup', 422, 'This parcel is not ready for collection.');
        abort_unless(! $record->expires_at || now()->lessThan($record->expires_at), 422, 'The pickup window has expired.');
        abort_unless(Hash::check($data['pickup_code'], $record->pickup_code_hash), 422, 'The pickup code is invalid.');
        DB::transaction(function () use ($request, $parcel): void {
            $locked = DB::table('pickup_parcels')->where('id', $parcel)->lockForUpdate()->first();
            abort_unless($locked && $locked->status === 'ready_for_pickup', 422, 'This parcel has already been collected or changed.');
            DB::table('pickup_parcels')->where('id', $parcel)->update([
                'status' => 'collected', 'collected_at' => now(), 'collected_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            DB::table('orders')->where('id', $locked->order_id)->update(['status' => 'delivered', 'updated_at' => now()]);
        });
        $order = Order::find($record->order_id);
        $customer = $order ? User::find($order->user_id) : null;
        $customer?->notify(new EcosystemNotification(
            'Your parcel has been collected',
            'Collection for order '.($order->order_number ?? $record->order_id).' has been verified at '.$point->name.'. Thank you for using CHACHA.',
            '/customer/orders',
            'pickup',
            ['order_id' => $record->order_id, 'parcel_id' => $parcel],
        ));
        return response()->json(['message' => 'Customer pickup verified and parcel collected. Customer notified by dashboard and email.', 'parcel' => DB::table('pickup_parcels')->find($parcel)]);
    }
}
