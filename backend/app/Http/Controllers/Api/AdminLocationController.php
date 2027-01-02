<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Country;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminLocationController extends Controller
{
    public function countries(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $countries = Country::query()
            ->withCount('cities')
            ->withCount(['cities as active_cities_count' => fn ($query) => $query->where('is_active', true)])
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('code', 'like', "%{$term}%");
                });
            })
            ->when(isset($data['status']), fn ($query) => $query->where('is_active', $data['status'] === 'active'))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $countries]);
    }

    public function storeCountry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:2', 'alpha', 'uppercase', Rule::unique('countries', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'currency_code' => ['required', 'string', 'size:3', 'alpha', 'uppercase'],
            'currency_symbol' => ['required', 'string', 'max:12'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $country = Country::create($data);

        return response()->json(['data' => $country->loadCount('cities')], 201);
    }

    public function updateCountry(Request $request, Country $country): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'size:2', 'alpha', 'uppercase', Rule::unique('countries', 'code')->ignore($country->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'currency_code' => ['sometimes', 'required', 'string', 'size:3', 'alpha', 'uppercase'],
            'currency_symbol' => ['sometimes', 'required', 'string', 'max:12'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $country->update($data);

        return response()->json(['data' => $country->loadCount('cities')]);
    }

    public function cities(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $cities = City::query()
            ->with('country:id,code,name')
            ->when(isset($data['country_id']), fn ($query) => $query->where('country_id', $data['country_id']))
            ->when($data['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', "%{$term}%")
                        ->orWhere('slug', 'like', "%{$term}%");
                });
            })
            ->when(isset($data['status']), fn ($query) => $query->where('is_active', $data['status'] === 'active'))
            ->orderBy('name')
            ->paginate(30);

        return response()->json($cities);
    }

    public function storeCity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'country_id' => ['required', 'integer', 'exists:countries,id'],
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:140', 'alpha_dash', Rule::unique('cities', 'slug')],
            'region' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $city = City::create($data)->load('country:id,code,name');

        return response()->json(['data' => $city], 201);
    }

    public function updateCity(Request $request, City $city): JsonResponse
    {
        $data = $request->validate([
            'country_id' => ['sometimes', 'required', 'integer', 'exists:countries,id'],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'slug' => ['sometimes', 'required', 'string', 'max:140', 'alpha_dash', Rule::unique('cities', 'slug')->ignore($city->id)],
            'region' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $city->update($data);

        return response()->json(['data' => $city->load('country:id,code,name')]);
    }
}
