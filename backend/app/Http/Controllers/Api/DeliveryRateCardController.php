<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\DeliveryRateCard;
use App\Services\DeliveryPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryRateCardController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(DeliveryRateCard::query()
            ->with(['country:id,name,code', 'city:id,name,country_id'])
            ->orderBy('country_id')->orderBy('city_id')->paginate(50));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $rate = DeliveryRateCard::query()->create($data);

        return response()->json($rate->load(['country:id,name,code', 'city:id,name,country_id']), 201);
    }

    public function update(Request $request, DeliveryRateCard $rate): JsonResponse
    {
        $rate->update($this->validated($request, $rate));
        return response()->json($rate->fresh()->load(['country:id,name,code', 'city:id,name,country_id']));
    }

    public function quote(Request $request, DeliveryPricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'address_id' => ['required', 'integer'],
            'subtotal' => ['required', 'numeric', 'min:0'],
        ]);
        $address = $request->user()->addresses()->findOrFail($data['address_id']);
        $currency = $address->country()->value('currency_code');
        $quote = $pricing->quote($address, $currency, (float) $data['subtotal']);

        return response()->json($quote);
    }

    private function validated(Request $request, ?DeliveryRateCard $rate = null): array
    {
        $data = $request->validate([
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['sometimes', 'nullable', 'integer', Rule::exists('cities', 'id')],
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'base_fee' => ['required', 'numeric', 'min:0'],
            'per_km_fee' => ['sometimes', 'numeric', 'min:0'],
            'minimum_fee' => ['sometimes', 'numeric', 'min:0'],
            'maximum_fee' => ['sometimes', 'nullable', 'numeric', 'gte:minimum_fee'],
            'free_shipping_over' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'included_km' => ['sometimes', 'numeric', 'min:0'],
            'origin_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'origin_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (! empty($data['city_id'])) {
            $belongs = City::query()->whereKey($data['city_id'])
                ->where('country_id', $data['country_id'])->exists();
            if (! $belongs) {
                abort(422, 'Selected city does not belong to the selected country.');
            }
        }

        $data['currency_code'] = strtoupper($data['currency_code']);
        return $data;
    }
}
