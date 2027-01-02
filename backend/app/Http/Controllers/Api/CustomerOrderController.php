<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\DeliveryPricingService;
use App\Services\CouponService;
use App\Services\LoyaltyService;
use App\Services\CustomerStoreCreditService;
use App\Services\Franchise\FranchiseBranchOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->orders()
            ->with('items:id,order_id,product_id,product_variant_id,business_id,franchise_branch_id,fulfillment_warehouse_id,product_name,product_sku,quantity,unit_price,line_total')
            ->latest()->paginate(15));
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        $order->load([
            'items.franchiseBranch:id,branch_name,branch_code',
            'items.fulfillmentWarehouse:id,name,code',
            'deliveryAssignments:id,order_id,rider_id,tracking_code,status,assigned_at,picked_up_at,delivered_at,proof_submitted_at',
            'deliveryAssignments.rating:id,delivery_assignment_id,rating,comment,status,created_at',
            'paymentAttempts' => fn ($query) => $query
                ->select([
                    'id', 'order_id', 'provider_code', 'environment', 'amount_minor',
                    'currency_code', 'status', 'expires_at', 'provider_updated_at',
                    'completed_at', 'created_at', 'updated_at',
                ])
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
        ]);

        $pickup = DB::table('pickup_parcels as pp')
            ->join('pickup_points as p', 'p.id', '=', 'pp.pickup_point_id')
            ->where('pp.order_id', $order->id)
            ->first(['pp.tracking_code', 'pp.status', 'pp.pickup_code_encrypted', 'pp.pickup_code_last4', 'pp.arrived_at', 'pp.expires_at', 'p.name as pickup_point_name', 'p.address as pickup_point_address', 'p.contact_phone']);
        if ($pickup) {
            $order->setAttribute('pickup_details', [
                'tracking_code' => $pickup->tracking_code,
                'status' => $pickup->status,
                'pickup_point_name' => $pickup->pickup_point_name,
                'pickup_point_address' => $pickup->pickup_point_address,
                'contact_phone' => $pickup->contact_phone,
                'pickup_code' => Crypt::decryptString($pickup->pickup_code_encrypted),
                'pickup_code_last4' => $pickup->pickup_code_last4,
                'arrived_at' => $pickup->arrived_at,
                'expires_at' => $pickup->expires_at,
            ]);
        }

        return response()->json($order);
    }

    public function quote(Request $request, DeliveryPricingService $pricing, FranchiseBranchOrderService $franchiseOrders, CouponService $coupons, LoyaltyService $loyalty): JsonResponse
    {
        $data = $request->validate([
            'address_id' => ['required', 'integer'],
            'fulfillment_method' => ['sometimes', 'string', 'in:home_delivery,pickup_point'],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'redeem_points' => ['sometimes', 'integer', 'min:0'],
            'store_credit_minor' => ['sometimes', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $address = $request->user()->addresses()->find($data['address_id']);
        if (! $address) {
            throw ValidationException::withMessages(['address_id' => ['Select one of your saved delivery addresses.']]);
        }

        $lines = collect($data['items'])->values();
        $productQuantities = $lines->groupBy('product_id')->map(fn ($group) => $group->sum(fn ($line) => (int) $line['quantity']));
        $products = Product::query()->whereIn('id', $productQuantities->keys())
            ->where('status', 'active')
            ->where('approval_status', 'approved')
            ->whereHas('category', fn ($query) => $query->where('is_active', true))
            ->with(['priceTiers' => fn ($query) => $query->orderBy('minimum_quantity'), 'variants' => fn ($query) => $query->where('is_active', true)])
            ->get()->keyBy('id');

        if ($products->count() !== $productQuantities->count()) {
            throw ValidationException::withMessages(['items' => ['One or more products are unavailable.']]);
        }
        $currencies = $products->pluck('currency_code')->unique();
        if ($currencies->count() !== 1) {
            throw ValidationException::withMessages(['items' => ['All items in an order must use the same currency.']]);
        }

        $variantIds = $lines->pluck('variant_id')->filter()->unique();
        $variants = $variantIds->isEmpty() ? collect() : ProductVariant::query()
            ->whereIn('id', $variantIds)->where('is_active', true)->get()->keyBy('id');
        if ($variants->count() !== $variantIds->count()) {
            throw ValidationException::withMessages(['items' => ['One or more selected variants are unavailable.']]);
        }

        foreach ($productQuantities as $productId => $totalQuantity) {
            $product = $products->get($productId);
            if ((int) $totalQuantity < (int) $product->minimum_order_quantity) {
                throw ValidationException::withMessages(['items' => ["{$product->name} requires a minimum order quantity of {$product->minimum_order_quantity}."]]);
            }
            if ((int) $product->stock_quantity < (int) $totalQuantity) {
                throw ValidationException::withMessages(['items' => ["Insufficient total stock for {$product->name}."]]);
            }
        }

        $variantQuantities = $lines->filter(fn ($line) => ! empty($line['variant_id']))
            ->groupBy('variant_id')->map(fn ($group) => $group->sum(fn ($line) => (int) $line['quantity']));
        foreach ($lines as $line) {
            $product = $products->get((int) $line['product_id']);
            $variant = ! empty($line['variant_id']) ? $variants->get((int) $line['variant_id']) : null;
            if ($variant && (int) $variant->product_id !== (int) $product->id) {
                throw ValidationException::withMessages(['items' => ['The selected variant does not belong to its product.']]);
            }
            if (! $variant && $product->variants->isNotEmpty()) {
                throw ValidationException::withMessages(['items' => ["Select a variant for {$product->name}."]]);
            }
        }
        foreach ($variantQuantities as $variantId => $quantity) {
            if ((int) $variants->get($variantId)->stock_quantity < (int) $quantity) {
                throw ValidationException::withMessages(['items' => ['Insufficient stock for a selected variant.']]);
            }
        }

        $branchesByProduct = [];
        foreach ($productQuantities as $productId => $quantity) {
            $product = $products->get($productId);
            $branch = $franchiseOrders->resolveBranch($product, (int) $address->city_id, false);
            $branchesByProduct[$productId] = $branch;
            if ($branch && $product->variants->isEmpty()
                && $franchiseOrders->availableQuantity($product, null, $branch) < (int) $quantity) {
                throw ValidationException::withMessages(['items' => ["Insufficient branch warehouse stock for {$product->name}."]]);
            }
        }
        foreach ($variantQuantities as $variantId => $quantity) {
            $variant = $variants->get($variantId);
            $branch = $branchesByProduct[$variant->product_id] ?? null;
            if ($branch && $franchiseOrders->availableQuantity($products->get($variant->product_id), $variant, $branch) < (int) $quantity) {
                throw ValidationException::withMessages(['items' => ["Insufficient branch warehouse stock for {$variant->name}."]]);
            }
        }

        $subtotal = 0;
        $quotedLines = [];
        foreach ($lines as $index => $line) {
            $product = $products->get((int) $line['product_id']);
            $variant = ! empty($line['variant_id']) ? $variants->get((int) $line['variant_id']) : null;
            $tier = $product->priceTiers->where('minimum_quantity', '<=', (int) $productQuantities->get($product->id))->last();
            $unitPrice = (float) ($tier?->unit_price ?? $variant?->price ?? $product->price);
            $lineTotal = round($unitPrice * (int) $line['quantity'], 2);
            $subtotal += $lineTotal;
            $quotedLines[] = [
                'index' => $index,
                'product_id' => (int) $product->id,
                'variant_id' => $variant?->id,
                'quantity' => (int) $line['quantity'],
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'franchise_branch' => isset($branchesByProduct[$product->id]) && $branchesByProduct[$product->id] ? [
                    'id' => $branchesByProduct[$product->id]->id,
                    'name' => $branchesByProduct[$product->id]->branch_name,
                    'warehouse_id' => $branchesByProduct[$product->id]->warehouse_id,
                ] : null,
            ];
        }
        $subtotal = round($subtotal, 2);
        $currency = $currencies->first();
        $shipping = ($data['fulfillment_method'] ?? 'home_delivery') === 'pickup_point'
            ? ['fee' => 0, 'distance_km' => null]
            : $pricing->quote($address, $currency, $subtotal);
        $shippingFee = $shipping['fee'];
        $couponResult = ! empty($data['coupon_code']) ? $coupons->calculate($data['coupon_code'], $request->user(), $subtotal, $currency, (int) $address->country_id) : null;
        $discount = $couponResult['discount'] ?? 0;
        $loyaltyRedemption = $loyalty->calculateRedemption((int) $request->user()->id, (int) ($data['redeem_points'] ?? 0), max(0, $subtotal - $discount));
        $totalBeforeCredit = round($subtotal - $discount - $loyaltyRedemption['discount'] + $shippingFee, 2);
        $storeCreditMinor = app(CustomerStoreCreditService::class)->calculateRedemption((int) $request->user()->id, $currency, (int) ($data['store_credit_minor'] ?? 0), (int) round($totalBeforeCredit * 100));
        $storeCreditTotal = $storeCreditMinor / 100;

        return response()->json([
            'subtotal' => $subtotal,
            'lines' => $quotedLines,
            'shipping_fee' => $shippingFee,
            'discount_total' => round($discount + $loyaltyRedemption['discount'], 2),
            'loyalty_points_redeemed' => $loyaltyRedemption['points'],
            'loyalty_discount' => $loyaltyRedemption['discount'],
            'store_credit_total' => $storeCreditTotal,
            'store_credit_minor_applied' => $storeCreditMinor,
            'coupon_code' => $couponResult['coupon']->code ?? null,
            'grand_total' => round($totalBeforeCredit - $storeCreditTotal, 2),
            'currency_code' => $currency,
            'distance_km' => $shipping['distance_km'],
        ]);
    }

    public function store(Request $request, DeliveryPricingService $pricing, FranchiseBranchOrderService $franchiseOrders, CouponService $coupons, LoyaltyService $loyalty, CustomerStoreCreditService $storeCredit): JsonResponse
    {
        $data = $request->validate([
            'address_id' => ['required', 'integer'],
            'payment_method' => ['required', 'string', 'in:cod'],
            'customer_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'affiliate_code' => ['sometimes', 'nullable', 'string', 'max:32', 'alpha_num'],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'redeem_points' => ['sometimes', 'integer', 'min:0'],
            'store_credit_minor' => ['sometimes', 'integer', 'min:0'],
            'fulfillment_method' => ['sometimes', 'string', 'in:home_delivery,pickup_point'],
            'pickup_point_id' => ['required_if:fulfillment_method,pickup_point', 'nullable', 'integer', 'exists:pickup_points,id'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $address = $request->user()->addresses()->with(['country', 'city'])->find($data['address_id']);
        if (! $address) {
            throw ValidationException::withMessages(['address_id' => ['Select one of your saved delivery addresses.']]);
        }

        $fulfillmentMethod = $data['fulfillment_method'] ?? 'home_delivery';
        $pickupPoint = null;
        if ($fulfillmentMethod === 'pickup_point') {
            $pickupQuery = DB::table('pickup_points')->where('is_active', true)->where('city_id', $address->city_id);
            if (! empty($data['pickup_point_id'])) {
                $pickupQuery->where('id', $data['pickup_point_id']);
            }
            $points = $pickupQuery->get();
            if ($points->isEmpty()) {
                throw ValidationException::withMessages(['pickup_point_id' => ['No active pickup point is available in this city.']]);
            }
            $pickupPoint = $points->sortBy(function ($point) use ($address): float {
                if ($address->latitude === null || $address->longitude === null || $point->latitude === null || $point->longitude === null) {
                    return PHP_FLOAT_MAX;
                }
                $lat1 = deg2rad((float) $address->latitude);
                $lat2 = deg2rad((float) $point->latitude);
                $latDelta = deg2rad((float) $point->latitude - (float) $address->latitude);
                $lonDelta = deg2rad((float) $point->longitude - (float) $address->longitude);
                $a = sin($latDelta / 2) ** 2 + cos($lat1) * cos($lat2) * sin($lonDelta / 2) ** 2;
                return 6371.0088 * 2 * atan2(sqrt($a), sqrt(1 - $a));
            })->first();
        }

        $affiliateCode = $data['affiliate_code'] ?? $request->cookie('chacha_affiliate_code');
        $order = DB::transaction(function () use ($request, $data, $address, $pricing, $franchiseOrders, $affiliateCode, $fulfillmentMethod, $pickupPoint, $coupons, $loyalty, $storeCredit): Order {
            $lines = collect($data['items'])->values();
            $productQuantities = $lines->groupBy('product_id')->map(fn ($group) => $group->sum(fn ($line) => (int) $line['quantity']));
            $products = Product::query()
                ->whereIn('id', $productQuantities->keys())
                ->where('status', 'active')
                ->where('approval_status', 'approved')
                ->whereHas('category', fn ($query) => $query->where('is_active', true))
                ->with([
                    'priceTiers' => fn ($query) => $query->orderBy('minimum_quantity'),
                    'variants' => fn ($query) => $query->where('is_active', true),
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $productQuantities->count()) {
                throw ValidationException::withMessages(['items' => ['One or more products are unavailable.']]);
            }

            $currencies = $products->pluck('currency_code')->unique();
            if ($currencies->count() !== 1) {
                throw ValidationException::withMessages(['items' => ['All items in an order must use the same currency.']]);
            }

            $currency = $currencies->first();
            $variantQuantities = $lines->filter(fn ($line) => ! empty($line['variant_id']))
                ->groupBy('variant_id')
                ->map(fn ($group) => $group->sum(fn ($line) => (int) $line['quantity']));
            $variants = $variantQuantities->isEmpty()
                ? collect()
                : ProductVariant::query()->whereIn('id', $variantQuantities->keys())
                    ->where('is_active', true)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($variants->count() !== $variantQuantities->count()) {
                throw ValidationException::withMessages(['items' => ['One or more selected product variants are unavailable.']]);
            }

            foreach ($productQuantities as $productId => $totalQuantity) {
                $product = $products->get($productId);
                if ((int) $product->stock_quantity < (int) $totalQuantity) {
                    throw ValidationException::withMessages(['items' => ["Insufficient total stock for {$product->name}."]]);
                }
                if ((int) $totalQuantity < (int) $product->minimum_order_quantity) {
                    throw ValidationException::withMessages(['items' => ["{$product->name} requires a minimum order quantity of {$product->minimum_order_quantity}."]]);
                }
                $productLines = $lines->where('product_id', (int) $productId);
                foreach ($productLines as $line) {
                    $variant = ! empty($line['variant_id']) ? $variants->get((int) $line['variant_id']) : null;
                    if ($variant && (int) $variant->product_id !== (int) $product->id) {
                        throw ValidationException::withMessages(['items' => ['The selected variant does not belong to its product.']]);
                    }
                    if (! $variant && $product->variants->isNotEmpty()) {
                        throw ValidationException::withMessages(['items' => ["Select a variant for {$product->name}."]]);
                    }
                }
            }

            foreach ($variantQuantities as $variantId => $totalQuantity) {
                $variant = $variants->get($variantId);
                if ((int) $variant->stock_quantity < (int) $totalQuantity) {
                    throw ValidationException::withMessages(['items' => ["Insufficient stock for selected variant {$variant->name}."]]);
                }
            }

            $subtotal = 0;
            $pricedLines = [];
            foreach ($lines as $line) {
                $product = $products->get((int) $line['product_id']);
                $variant = ! empty($line['variant_id']) ? $variants->get((int) $line['variant_id']) : null;
                $quantity = (int) $line['quantity'];
                $productOrderQuantity = (int) $productQuantities->get($product->id);
                $applicableTier = $product->priceTiers->where('minimum_quantity', '<=', $productOrderQuantity)->last();
                $unitPrice = (float) ($applicableTier?->unit_price ?? $variant?->price ?? $product->price);
                $lineTotal = round($unitPrice * $quantity, 2);
                $branch = $franchiseOrders->resolveBranch($product, (int) $address->city_id);
                $subtotal += $lineTotal;
                $pricedLines[] = compact('line', 'product', 'variant', 'quantity', 'applicableTier', 'unitPrice', 'lineTotal', 'branch');
            }

            $subtotal = round($subtotal, 2);
            $shippingQuote = $fulfillmentMethod === 'pickup_point'
                ? ['fee' => 0]
                : $pricing->quote($address, $currency, $subtotal);
            $shippingTotal = $shippingQuote['fee'];
            $couponResult = ! empty($data['coupon_code']) ? $coupons->calculate($data['coupon_code'], $request->user(), $subtotal, $currency, (int) $address->country_id, true) : null;
            $couponDiscount = $couponResult['discount'] ?? 0;
            $loyaltyRedemption = $loyalty->calculateRedemption((int) $request->user()->id, (int) ($data['redeem_points'] ?? 0), max(0, $subtotal - $couponDiscount));
            $discountTotal = round($couponDiscount + $loyaltyRedemption['discount'], 2);
            $totalBeforeCredit = round($subtotal - $discountTotal + $shippingTotal, 2);
            $storeCreditMinor = $storeCredit->calculateRedemption((int) $request->user()->id, $currency, (int) ($data['store_credit_minor'] ?? 0), (int) round($totalBeforeCredit * 100));
            $storeCreditTotal = $storeCreditMinor / 100;
            $order = $request->user()->orders()->create([
                'order_number' => 'CH-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'payment_method' => $data['payment_method'],
                'currency_code' => $currency,
                'subtotal' => $subtotal,
                'shipping_total' => $shippingTotal,
                'tax_total' => 0,
                'grand_total' => round($totalBeforeCredit - $storeCreditTotal, 2),
                'store_credit_total' => $storeCreditTotal,
                'coupon_code' => $couponResult['coupon']->code ?? null,
                'discount_total' => $discountTotal,
                'shipping_address' => [
                    'recipient_name' => $address->recipient_name,
                    'phone' => $address->phone,
                    'country_id' => $address->country_id,
                    'city_id' => $address->city_id,
                    'country' => $address->country->name,
                    'city' => $address->city->name,
                    'address_line_1' => $address->address_line_1,
                    'address_line_2' => $address->address_line_2,
                    'postal_code' => $address->postal_code,
                    'latitude' => $address->latitude,
                    'longitude' => $address->longitude,
                ],
                'customer_note' => $data['customer_note'] ?? null,
            ]);

            if ($storeCreditMinor > 0) {
                $storeCredit->redeemForOrder((int) $request->user()->id, (int) $order->id, $currency, $storeCreditMinor);
            }

            if ($loyaltyRedemption['points'] > 0) {
                $loyalty->redeemForOrder((int) $request->user()->id, $order, $loyaltyRedemption['points']);
            }

            if ($couponResult) {
                $couponResult['coupon']->increment('usage_count');
                $couponResult['coupon']->redemptions()->create(['user_id' => $request->user()->id, 'order_id' => $order->id, 'discount_amount' => $discountTotal]);
            }

            if ($fulfillmentMethod === 'pickup_point' && $pickupPoint) {
                $pickupCode = (string) random_int(100000, 999999);
                DB::table('pickup_parcels')->insert([
                    'order_id' => $order->id,
                    'pickup_point_id' => $pickupPoint->id,
                    'tracking_code' => 'CP'.now()->format('ymd').Str::upper(Str::random(8)),
                    'pickup_code_hash' => Hash::make($pickupCode),
                    'pickup_code_encrypted' => Crypt::encryptString($pickupCode),
                    'pickup_code_last4' => substr($pickupCode, -4),
                    'status' => 'in_transit',
                    'expires_at' => now()->addDays(7),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (is_string($affiliateCode) && preg_match('/^[A-Za-z0-9]{6,32}$/', $affiliateCode)) {
                $affiliateLink = DB::table('affiliate_links')
                    ->where('code', $affiliateCode)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first(['id', 'user_id', 'code']);
                if ($affiliateLink && (int) $affiliateLink->user_id !== (int) $request->user()->id) {
                    DB::table('affiliate_attributions')->insertOrIgnore([
                        'order_id' => $order->id,
                        'affiliate_user_id' => $affiliateLink->user_id,
                        'affiliate_link_id' => $affiliateLink->id,
                        'affiliate_code' => $affiliateLink->code,
                        'status' => 'attributed',
                        'attributed_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            foreach ($pricedLines as $priced) {
                $product = $priced['product'];
                $variant = $priced['variant'];
                $line = $priced['line'];
                $branch = $priced['branch'];
                $order->items()->create([
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'business_id' => $product->business_id,
                    'franchise_branch_id' => $branch?->id,
                    'fulfillment_warehouse_id' => $branch?->warehouse_id,
                    'product_name' => $product->name.($variant ? ' — '.$variant->name : ''),
                    'product_sku' => $variant?->sku ?: $product->sku,
                    'quantity' => $priced['quantity'],
                    'unit_price' => $priced['unitPrice'],
                    'line_total' => $priced['lineTotal'],
                    'product_snapshot' => [
                        'slug' => $product->slug,
                        'currency_code' => $product->currency_code,
                        'business_id' => $product->business_id,
                        'price_tier_minimum_quantity' => $priced['applicableTier']?->minimum_quantity,
                        'variant' => $variant ? [
                            'id' => $variant->id,
                            'name' => $variant->name,
                            'sku' => $variant->sku,
                            'attributes' => $variant->attributes,
                        ] : null,
                    ],
                ]);
            }

            foreach ($pricedLines as $priced) {
                $franchiseOrders->reserve(
                    $request,
                    $priced['product'],
                    $priced['variant'],
                    $priced['branch'],
                    $priced['quantity'],
                    (string) $order->order_number,
                );
            }

            return $order;
        });

        return response()->json($order->load('items'), 201);
    }
}
