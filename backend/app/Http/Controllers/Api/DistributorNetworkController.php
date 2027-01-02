<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\City;
use App\Models\Country;
use App\Models\DistributorRetailer;
use App\Models\DistributorTerritory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DistributorNetworkController extends Controller
{
    private function ensureDistributor(Business $business): void
    {
        abort_unless($business->business_type === 'distributor', 404);
    }

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);

        $territories = DistributorTerritory::query()->where('business_id', $business->id)
            ->with(['country:id,name,code', 'city:id,country_id,name,slug'])
            ->withCount('retailers')->orderBy('city_id')->orderBy('territory_name')->get();

        $retailers = DistributorRetailer::query()->where('distributor_business_id', $business->id)
            ->with(['retailer:id,name,slug,business_type,status', 'territory:id,territory_name,city_id', 'territory.city:id,name', 'reviewer:id,name'])
            ->latest()->get();

        return response()->json([
            'countries' => Country::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'country_id', 'name']),
            'retailer_candidates' => Business::query()->where('business_type', 'seller')->where('status', 'active')->orderBy('name')->get(['id', 'name', 'slug']),
            'territories' => $territories,
            'retailers' => $retailers,
            'summary' => [
                'territories' => $territories->count(),
                'active_territories' => $territories->where('status', 'active')->count(),
                'retailers' => $retailers->count(),
                'active_retailers' => $retailers->where('status', 'active')->count(),
                'pending_retailers' => $retailers->where('status', 'pending_review')->count(),
            ],
        ]);
    }

    public function storeTerritory(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'territory_name' => ['required', 'string', 'max:140'],
            'area_description' => ['nullable', 'string', 'max:3000'],
            'postal_codes' => ['sometimes', 'array', 'max:100'],
            'postal_codes.*' => ['string', 'max:24'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);
        abort_unless(City::query()->whereKey($data['city_id'])->where('country_id', $data['country_id'])->where('is_active', true)->exists(), 422, 'Selected city does not belong to the selected country.');

        $territory = DistributorTerritory::query()->create([
            'business_id' => $business->id,
            ...$data,
            'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        return response()->json($territory->load(['country:id,name,code', 'city:id,country_id,name']), 201);
    }

    public function storeRetailer(Request $request, Business $business): JsonResponse
    {
        $this->ensureDistributor($business);
        $data = $request->validate([
            'retailer_business_id' => ['required', 'integer', 'exists:businesses,id'],
            'territory_id' => ['required', 'integer', Rule::exists('distributor_territories', 'id')->where('business_id', $business->id)->where('status', 'active')],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $retailer = Business::query()->whereKey($data['retailer_business_id'])
            ->where('business_type', 'seller')->where('status', 'active')->firstOrFail();
        $link = DistributorRetailer::query()->create([
            'distributor_business_id' => $business->id,
            'retailer_business_id' => $retailer->id,
            'territory_id' => $data['territory_id'],
            'status' => 'pending_review',
            'contact_name' => $data['contact_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'retailer' => $link->load(['retailer:id,name,slug,business_type,status', 'territory:id,territory_name,city_id']),
            'message' => 'Retailer added to the network pending independent approval. No orders or credit have been created.',
        ], 201);
    }

    public function reviewRetailer(Request $request, Business $business, DistributorRetailer $retailer): JsonResponse
    {
        $this->ensureDistributor($business);
        abort_unless((int) $retailer->distributor_business_id === (int) $business->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['active', 'suspended'])],
            'note' => ['required', 'string', 'min:5', 'max:1500'],
        ]);

        $link = DB::transaction(function () use ($request, $business, $retailer, $data): DistributorRetailer {
            $locked = DistributorRetailer::query()->where('distributor_business_id', $business->id)
                ->lockForUpdate()->findOrFail($retailer->id);
            abort_unless($locked->status === 'pending_review', 409, 'Only pending retailer applications can be reviewed.');
            abort_if((int) $locked->created_by === (int) $request->user()->id, 403, 'The applicant cannot approve their own retailer link.');
            abort_unless($locked->territory()->where('status', 'active')->exists(), 422, 'Retailer territory must remain active.');
            $locked->update([
                'status' => $data['decision'],
                'review_note' => $data['note'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
            return $locked->fresh(['retailer:id,name,slug,business_type,status', 'territory:id,territory_name,city_id', 'reviewer:id,name']);
        });

        return response()->json(['retailer' => $link]);
    }
}
