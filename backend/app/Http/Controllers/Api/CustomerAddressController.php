<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->addresses()
            ->with(['country:id,name,code', 'city:id,name,country_id'])
            ->orderByDesc('is_default')->latest()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['is_default'] = $request->boolean('is_default');

        $address = $request->user()->addresses()->create($data);
        if ($address->is_default || $request->user()->addresses()->count() === 1) {
            $this->makeDefault($request, $address);
        }

        return response()->json($address->load(['country:id,name,code', 'city:id,name,country_id']), 201);
    }

    public function update(Request $request, CustomerAddress $address): JsonResponse
    {
        abort_unless($address->user_id === $request->user()->id, 404);

        $data = $this->validated($request);
        if ($request->has('is_default')) {
            $data['is_default'] = $request->boolean('is_default');
        }
        $address->update($data);

        if ($address->is_default) {
            $this->makeDefault($request, $address);
        }

        return response()->json($address->fresh()->load(['country:id,name,code', 'city:id,name,country_id']));
    }

    public function destroy(Request $request, CustomerAddress $address): JsonResponse
    {
        abort_unless($address->user_id === $request->user()->id, 404);
        $wasDefault = $address->is_default;
        $address->delete();

        if ($wasDefault) {
            $next = $request->user()->addresses()->latest('id')->first();
            if ($next) {
                $this->makeDefault($request, $next);
            }
        }

        return response()->json(['message' => 'Address deleted.']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:32'],
            'country_id' => ['required', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
            'city_id' => [
                'required', 'integer',
                Rule::exists('cities', 'id')->where(fn ($query) => $query
                    ->where('country_id', $request->input('country_id'))->where('is_active', true)),
            ],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:24'],
            'is_default' => ['sometimes', 'boolean'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ]);
    }

    private function makeDefault(Request $request, CustomerAddress $address): void
    {
        $request->user()->addresses()->where('id', '!=', $address->id)->update(['is_default' => false]);
        $address->update(['is_default' => true]);
    }
}
