<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Country;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminMarketCoverageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $countries = Country::query()
            ->withCount([
                'cities',
                'cities as active_cities_count' => fn ($query) => $query->where('is_active', true),
            ])
            ->withCount([
                'deliveryRateCards',
                'deliveryRateCards as active_rate_cards_count' => fn ($query) => $query->where('is_active', true),
            ])
            ->orderBy('name')
            ->get();

        $cities = City::query()
            ->with('country:id,name,code,currency_code,currency_symbol')
            ->withCount([
                'deliveryRateCards',
                'deliveryRateCards as active_rate_cards_count' => fn ($query) => $query->where('is_active', true),
                'riderProfiles as covered_riders_count',
            ])
            ->when(isset($data['country_id']), fn ($query) => $query->where('country_id', $data['country_id']))
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('slug', 'like', "%{$term}%")
                        ->orWhereHas('country', fn ($country) => $country->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%"));
                });
            })
            ->when(isset($data['status']), fn ($query) => $query->where('is_active', $data['status'] === 'active'))
            ->orderBy('country_id')
            ->orderBy('name')
            ->paginate(30);

        return response()->json([
            'countries' => $countries,
            'cities' => $cities,
            'summary' => [
                'countries' => $countries->count(),
                'active_countries' => $countries->where('is_active', true)->count(),
                'cities' => $countries->sum('cities_count'),
                'active_cities' => $countries->sum('active_cities_count'),
                'active_rate_cards' => $countries->sum('active_rate_cards_count'),
            ],
        ]);
    }
}
