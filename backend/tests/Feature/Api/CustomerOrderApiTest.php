<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\City;
use App\Models\Country;
use App\Models\DeliveryRateCard;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\PaymentAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrderApiTest extends TestCase
{
    use RefreshDatabase;

    private function customerWithAddress(): array
    {
        $user = User::factory()->create();
        $country = Country::query()->create([
            'code' => 'PK', 'name' => 'Pakistan', 'currency_code' => 'PKR', 'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id, 'name' => 'Lahore', 'slug' => 'lahore', 'is_active' => true,
        ]);
        DeliveryRateCard::query()->create([
            'country_id' => $country->id,
            'city_id' => $city->id,
            'currency_code' => 'PKR',
            'base_fee' => 80,
            'minimum_fee' => 80,
            'is_active' => true,
        ]);
                $address = $user->addresses()->create([
            'recipient_name' => 'Test Customer',
            'phone' => '+92000000000',
            'country_id' => $country->id,
            'city_id' => $city->id,
            'address_line_1' => 'Test Street',
            'is_default' => true,
        ]);

        return [$user, $address];
    }

    private function product(string $currency = 'PKR', int $stock = 5): Product
    {
        $category = Category::query()->create([
            'name' => 'General', 'slug' => 'general-'.strtolower($currency), 'is_active' => true,
        ]);

        return Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Test Product',
            'slug' => 'test-product-'.strtolower($currency),
            'sku' => 'SKU-'.strtoupper($currency),
            'currency_code' => $currency,
            'price' => 250,
            'stock_quantity' => $stock,
            'status' => 'active',
        ]);
    }

    public function test_customer_checkout_quote_uses_server_wholesale_price_and_shipping_rate(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 50);
        $product->update(['minimum_order_quantity' => 5]);
        $product->priceTiers()->create(['minimum_quantity' => 5, 'unit_price' => 200]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/checkout-quote', [
            'address_id' => $address->id,
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ])->assertOk()
            ->assertJsonPath('subtotal', 1000)
            ->assertJsonPath('lines.0.unit_price', 200)
            ->assertJsonPath('lines.0.line_total', 1000)
            ->assertJsonPath('shipping_fee', 80)
            ->assertJsonPath('grand_total', 1080)
            ->assertJsonPath('currency_code', 'PKR');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 50]);
    }

    public function test_customer_can_place_cod_order_and_stock_is_decremented(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('currency_code', 'PKR')
            ->assertJsonPath('subtotal', '500.00')
            ->assertJsonPath('shipping_total', '80.00')
            ->assertJsonPath('grand_total', '580.00')
            ->assertJsonPath('payment_status', 'unpaid')
            ->assertJsonCount(1, 'items');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 3]);
    }

    public function test_customer_order_detail_includes_safe_payment_attempt_history(): void
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-DETAIL-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'currency_code' => 'PKR',
            'subtotal' => '500.00',
            'shipping_total' => '50.00',
            'tax_total' => '0.00',
            'grand_total' => '550.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        $attempt = PaymentAttempt::query()->create([
            'order_id' => $order->id,
            'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'private-merchant-account',
            'environment' => 'sandbox',
            'idempotency_key' => 'private-idempotency-key',
            'provider_reference' => 'private-provider-reference',
            'amount_minor' => 55000,
            'currency_code' => 'PKR',
            'status' => 'pending',
            'checkout_url' => 'https://private.example/checkout',
            'metadata' => ['private' => 'secret'],
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('payment_attempts.0.id', $attempt->id)
            ->assertJsonPath('payment_attempts.0.provider_code', 'payfast_pk')
            ->assertJsonPath('payment_attempts.0.amount_minor', 55000)
            ->assertJsonPath('payment_attempts.0.currency_code', 'PKR')
            ->assertJsonPath('payment_attempts.0.status', 'pending')
            ->assertJsonMissingPath('payment_attempts.0.merchant_account_ref')
            ->assertJsonMissingPath('payment_attempts.0.idempotency_key')
            ->assertJsonMissingPath('payment_attempts.0.provider_reference')
            ->assertJsonMissingPath('payment_attempts.0.checkout_url')
            ->assertJsonMissingPath('payment_attempts.0.metadata');

        $content = $response->getContent();
        $this->assertStringNotContainsString('private-merchant-account', $content);
        $this->assertStringNotContainsString('private-provider-reference', $content);
        $this->assertStringNotContainsString('private-idempotency-key', $content);
        $this->assertStringNotContainsString('private.example', $content);
        $this->assertStringNotContainsString('secret', $content);
    }

    public function test_customer_cannot_view_another_customers_order_detail(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $owner->orders()->create([
            'order_number' => 'CH-PRIVATE-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'currency_code' => 'PKR',
            'subtotal' => '100.00',
            'shipping_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => '100.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);

        $this->actingAs($other, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}")
            ->assertNotFound();
    }

    public function test_order_detail_returns_an_empty_payment_attempt_list_when_none_exist(): void
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-EMPTY-'.strtoupper(uniqid()),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'currency_code' => 'PKR',
            'subtotal' => '100.00',
            'shipping_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => '100.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('payment_attempts', []);
    }

    public function test_customer_order_applies_the_highest_matching_wholesale_price_tier(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 200);
        $product->update(['price' => 250, 'minimum_order_quantity' => 10]);
        $product->priceTiers()->create(['minimum_quantity' => 10, 'unit_price' => 220]);
        $product->priceTiers()->create(['minimum_quantity' => 50, 'unit_price' => 200]);
        $product->priceTiers()->create(['minimum_quantity' => 100, 'unit_price' => 180]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 60]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('subtotal', '12000.00')
            ->assertJsonPath('items.0.unit_price', '200.00')
            ->assertJsonPath('items.0.line_total', '12000.00')
            ->assertJsonPath('items.0.product_snapshot.price_tier_minimum_quantity', 50);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 140]);
    }

    public function test_customer_order_rejects_quantity_below_product_minimum_order_quantity(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 20);
        $product->update(['minimum_order_quantity' => 10]);
        $product->priceTiers()->create(['minimum_quantity' => 10, 'unit_price' => 220]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 9]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 20]);
    }

    public function test_customer_checkout_saves_selected_variant_and_decrements_variant_and_product_stock(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 20);
        $variant = $product->variants()->create([
            'name' => 'Blue / Large',
            'sku' => 'SKU-BLUE-L',
            'attributes' => ['Color' => 'Blue', 'Size' => 'L'],
            'price' => 300,
            'stock_quantity' => 7,
            'is_active' => true,
        ]);
        $product->update(['stock_quantity' => 7]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('subtotal', '900.00')
            ->assertJsonPath('items.0.product_variant_id', $variant->id)
            ->assertJsonPath('items.0.product_name', 'Test Product — Blue / Large')
            ->assertJsonPath('items.0.product_sku', 'SKU-BLUE-L')
            ->assertJsonPath('items.0.unit_price', '300.00')
            ->assertJsonPath('items.0.product_snapshot.variant.attributes.Color', 'Blue');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 4]);
        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'stock_quantity' => 4]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $response->json('id'),
            'product_variant_id' => $variant->id,
        ]);
    }

    public function test_customer_can_order_multiple_variants_of_the_same_product(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 8);
        $product->update(['minimum_order_quantity' => 5]);
        $product->priceTiers()->create(['minimum_quantity' => 5, 'unit_price' => 200]);
        $blue = $product->variants()->create([
            'name' => 'Blue / Small',
            'sku' => 'SKU-BLUE-S',
            'attributes' => ['Color' => 'Blue', 'Size' => 'S'],
            'price' => 240,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        $red = $product->variants()->create([
            'name' => 'Red / Small',
            'sku' => 'SKU-RED-S',
            'attributes' => ['Color' => 'Red', 'Size' => 'S'],
            'price' => 260,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $product->id, 'variant_id' => $blue->id, 'quantity' => 2],
                ['product_id' => $product->id, 'variant_id' => $red->id, 'quantity' => 3],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('subtotal', '1000.00')
            ->assertJsonPath('items.0.unit_price', '200.00')
            ->assertJsonPath('items.1.unit_price', '200.00')
            ->assertJsonCount(2, 'items');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 3]);
        $this->assertDatabaseHas('product_variants', ['id' => $blue->id, 'stock_quantity' => 2]);
        $this->assertDatabaseHas('product_variants', ['id' => $red->id, 'stock_quantity' => 1]);
    }

    public function test_customer_order_rejects_aggregate_variant_stock_overdraw_without_creating_order(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 10);
        $variant = $product->variants()->create([
            'name' => 'Black / Medium',
            'sku' => 'SKU-BLACK-M',
            'attributes' => ['Color' => 'Black', 'Size' => 'M'],
            'price' => 250,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3],
                ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'stock_quantity' => 4]);
    }

    public function test_customer_checkout_requires_variant_selection_when_active_variants_exist(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 20);
        $product->variants()->create([
            'name' => 'Red / Medium',
            'sku' => 'SKU-RED-M',
            'attributes' => ['Color' => 'Red', 'Size' => 'M'],
            'price' => 275,
            'stock_quantity' => 8,
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 20]);
    }

    public function test_order_rejects_insufficient_stock_without_changing_inventory(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 1);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 1]);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_rejects_items_with_mixed_currencies(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $pkProduct = $this->product('PKR');
        $cnProduct = $this->product('CNY');

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $pkProduct->id, 'quantity' => 1],
                ['product_id' => $cnProduct->id, 'quantity' => 1],
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_customer_cannot_use_another_customers_delivery_address(): void
    {
        [$owner, $address] = $this->customerWithAddress();
        $other = User::factory()->create();
        $product = $this->product();

        $this->actingAs($other, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_customer_checkout_applies_the_highest_matching_wholesale_quantity_tier(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 30);
        $product->update(['minimum_order_quantity' => 5]);
        $product->priceTiers()->createMany([
            ['minimum_quantity' => 5, 'unit_price' => 220],
            ['minimum_quantity' => 10, 'unit_price' => 200],
            ['minimum_quantity' => 20, 'unit_price' => 180],
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 12]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('subtotal', '2400.00')
            ->assertJsonPath('items.0.unit_price', '200.00')
            ->assertJsonPath('items.0.line_total', '2400.00')
            ->assertJsonPath('items.0.product_snapshot.price_tier_minimum_quantity', 10);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 18]);
    }

    public function test_customer_order_enforces_product_minimum_order_quantity(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 10);
        $product->update(['minimum_order_quantity' => 5]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
    }


    public function test_customer_can_choose_pickup_point_and_order_detail_shows_collection_instructions(): void
    {
        [$user, $address] = $this->customerWithAddress();
        $product = $this->product('PKR', 10);
        $pointId = \Illuminate\Support\Facades\DB::table('pickup_points')->insertGetId([
            'code' => 'LHR-CENTRAL',
            'name' => 'CHACHA Central Pickup',
            'provider_code' => 'chacha',
            'country_id' => $address->country_id,
            'city_id' => $address->city_id,
            'address' => 'Shop 12, Main Market, Lahore',
            'contact_phone' => '+92000111222',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/checkout-quote', [
            'address_id' => $address->id,
            'fulfillment_method' => 'pickup_point',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('shipping_fee', 0)
            ->assertJsonPath('grand_total', 500);

        $orderResponse = $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'fulfillment_method' => 'pickup_point',
            'pickup_point_id' => $pointId,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('shipping_total', '0.00');

        $orderId = $orderResponse->json('id');
        $this->assertDatabaseHas('pickup_parcels', [
            'order_id' => $orderId,
            'pickup_point_id' => $pointId,
            'status' => 'in_transit',
        ]);

        $detail = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/customer/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('pickup_details.pickup_point_name', 'CHACHA Central Pickup')
            ->assertJsonPath('pickup_details.pickup_point_address', 'Shop 12, Main Market, Lahore')
            ->assertJsonPath('pickup_details.status', 'in_transit');

        $code = $detail->json('pickup_details.pickup_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $parcel = \Illuminate\Support\Facades\DB::table('pickup_parcels')->where('order_id', $orderId)->first();
        $this->assertNotNull($parcel);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($code, $parcel->pickup_code_hash));
        $this->assertNotSame($code, $parcel->pickup_code_encrypted);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 8]);
    }

}
