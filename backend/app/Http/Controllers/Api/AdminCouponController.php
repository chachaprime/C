<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminCouponController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['sometimes','string','max:120'], 'status' => ['sometimes', Rule::in(['active','inactive'])], 'per_page' => ['sometimes','integer','min:1','max:50']]);
        $items = Coupon::query()
            ->withCount('redemptions')
            ->when($data['search'] ?? null, fn ($q,$v) => $q->where(fn ($w) => $w->where('code','like',"%{$v}%")->orWhere('name','like',"%{$v}%")))
            ->when(isset($data['status']), fn ($q) => $q->where('is_active', $data['status'] === 'active'))
            ->latest()->paginate($data['per_page'] ?? 20);
        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $coupon = Coupon::query()->create($data);
        return response()->json(['message' => 'Coupon created.', 'coupon' => $coupon], 201);
    }

    public function update(Request $request, Coupon $coupon): JsonResponse
    {
        $data = $this->validated($request, $coupon);
        $coupon->update($data);
        return response()->json(['message' => 'Coupon updated.', 'coupon' => $coupon->fresh()]);
    }

    private function validated(Request $request, ?Coupon $coupon = null): array
    {
        $data = $request->validate([
            'code' => ['required','string','max:40','alpha_dash',Rule::unique('coupons','code')->ignore($coupon?->id)],
            'name' => ['required','string','max:120'],
            'discount_type' => ['required', Rule::in(['percentage','fixed'])],
            'discount_value' => ['required','numeric','gt:0'],
            'minimum_subtotal' => ['sometimes','numeric','min:0'],
            'maximum_discount' => ['sometimes','nullable','numeric','gt:0'],
            'currency_code' => [Rule::requiredIf(($request->input('discount_type') ?? $coupon?->discount_type) === 'fixed'),'nullable','string','size:3'],
            'country_id' => ['sometimes','nullable','integer','exists:countries,id'],
            'usage_limit' => ['sometimes','nullable','integer','min:1'],
            'usage_limit_per_user' => ['sometimes','nullable','integer','min:1'],
            'starts_at' => ['sometimes','nullable','date'],
            'ends_at' => ['sometimes','nullable','date','after_or_equal:starts_at'],
            'is_active' => ['sometimes','boolean'],
        ]);
        if (($data['discount_type'] ?? $coupon?->discount_type) === 'percentage' && (float) ($data['discount_value'] ?? $coupon?->discount_value) > 100) {
            abort(422, 'Percentage discounts cannot exceed 100%.');
        }
        $data['code'] = strtoupper($data['code']);
        return $data;
    }
}
