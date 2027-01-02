<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\City;
use App\Models\Country;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceCatalogApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_have_saved_addresses_and_order_records(): void
    {
        $user = User::factory()->create();
        $country = Country::query()->create([
            'code' => 'PK',
            'name' => 'Pakistan',
            'currency_code' => 'PKR',
            'is_active' => true,
        ]);
        $city = City::query()->create([
            'country_id' => $country->id,
            'name' => 'Lahore',
            'slug' => 'lahore',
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

        $order = $user->orders()->create([
            'order_number' => 'CH-TEST-0001',
            'currency_code' => 'PKR',
            'subtotal' => 1000,
            'grand_total' => 1000,
            'shipping_address' => [
                'recipient_name' => $address->recipient_name,
                'phone' => $address->phone,
                'address_line_1' => $address->address_line_1,
                'city' => $city->name,
                'country' => $country->name,
            ],
        ]);

        $order->refresh();

        $this->assertSame($user->id, $address->user_id);
        $this->assertSame($user->id, $order->user_id);
        $this->assertSame('Lahore', $order->shipping_address['city']);
        $this->assertSame('pending', $order->status);
        $this->assertSame('unpaid', $order->payment_status);
    }

    public function test_marketplace_metadata_returns_brand_and_supported_markets(): void
    {
        $this->getJson('/api/v1/marketplace/meta')
            ->assertOk()
            ->assertJsonPath('name', 'CHACHA')
            ->assertJsonPath('tagline', 'Everything You Need, All in One Place')
            ->assertJsonPath('supported_markets.0.code', 'PK');
    }

    public function test_countries_endpoint_returns_only_active_countries(): void
    {
        Country::query()->create([
            'code' => 'PK',
            'name' => 'Pakistan',
            'currency_code' => 'PKR',
            'currency_symbol' => '₨',
            'is_active' => true,
        ]);

        Country::query()->create([
            'code' => 'CN',
            'name' => 'China',
            'currency_code' => 'CNY',
            'currency_symbol' => '¥',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/countries')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', 'PK')
            ->assertJsonMissing(['code' => 'CN']);
    }

    public function test_cities_endpoint_returns_only_active_cities_for_an_active_country(): void
    {
        $country = Country::query()->create([
            'code' => 'PK',
            'name' => 'Pakistan',
            'currency_code' => 'PKR',
            'is_active' => true,
        ]);

        City::query()->create([
            'country_id' => $country->id,
            'name' => 'Lahore',
            'slug' => 'lahore',
            'is_active' => true,
        ]);

        City::query()->create([
            'country_id' => $country->id,
            'name' => 'Hidden City',
            'slug' => 'hidden-city',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/cities?country=pk')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slug', 'lahore')
            ->assertJsonMissing(['slug' => 'hidden-city']);
    }

    public function test_cities_endpoint_does_not_mix_cities_from_other_countries(): void
    {
        $pakistan = Country::query()->create([
            'code' => 'PK',
            'name' => 'Pakistan',
            'currency_code' => 'PKR',
            'is_active' => true,
        ]);

        $china = Country::query()->create([
            'code' => 'CN',
            'name' => 'China',
            'currency_code' => 'CNY',
            'is_active' => true,
        ]);

        City::query()->create([
            'country_id' => $pakistan->id,
            'name' => 'Lahore',
            'slug' => 'lahore',
            'is_active' => true,
        ]);

        City::query()->create([
            'country_id' => $china->id,
            'name' => 'Yiwu',
            'slug' => 'yiwu',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/cities?country=PK')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slug', 'lahore')
            ->assertJsonMissing(['slug' => 'yiwu']);
    }

    public function test_cities_endpoint_rejects_missing_or_inactive_country(): void
    {
        Country::query()->create([
            'code' => 'CN',
            'name' => 'China',
            'currency_code' => 'CNY',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/cities')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['country']);

        $this->getJson('/api/v1/cities?country=CN')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['country']);
    }

    public function test_categories_endpoint_returns_active_roots_and_active_children(): void
    {
        $root = Category::query()->create([
            'name' => 'Fashion',
            'slug' => 'fashion',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        Category::query()->create([
            'parent_id' => $root->id,
            'name' => 'Shoes',
            'slug' => 'shoes',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        Category::query()->create([
            'parent_id' => $root->id,
            'name' => 'Hidden category',
            'slug' => 'hidden-category',
            'sort_order' => 2,
            'is_active' => false,
        ]);

        Category::query()->create([
            'name' => 'Inactive root',
            'slug' => 'inactive-root',
            'is_active' => false,
        ]);

        $this->getJson('/api/v1/categories')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.slug', 'fashion')
            ->assertJsonPath('0.children.0.slug', 'shoes')
            ->assertJsonMissing(['slug' => 'hidden-category'])
            ->assertJsonMissing(['slug' => 'inactive-root']);
    }

    public function test_products_endpoint_only_returns_active_products_with_category_and_images(): void
    {
        $category = Category::query()->create([
            'name' => 'Watches',
            'slug' => 'watches',
            'is_active' => true,
        ]);

        $active = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Classic Watch',
            'slug' => 'classic-watch',
            'description' => 'A simple wristwatch',
            'currency_code' => 'USD',
            'price' => 49.99,
            'status' => 'active',
        ]);

        $active->images()->create([
            'path' => 'products/classic-watch.jpg',
            'alt_text' => 'Classic watch',
            'sort_order' => 1,
            'is_primary' => true,
        ]);

        Product::query()->create([
            'name' => 'Draft Watch',
            'slug' => 'draft-watch',
            'currency_code' => 'USD',
            'price' => 29.99,
            'status' => 'draft',
        ]);

        $this->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.slug', 'classic-watch')
            ->assertJsonPath('data.0.category.slug', 'watches')
            ->assertJsonPath('data.0.images.0.path', 'products/classic-watch.jpg');
    }

    public function test_product_detail_endpoint_returns_active_product_with_images(): void
    {
        $category = Category::query()->create([
            'name' => 'Bags',
            'slug' => 'bags',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Leather Tote',
            'slug' => 'leather-tote',
            'description' => 'A structured everyday tote.',
            'currency_code' => 'USD',
            'price' => 75,
            'wholesale_price' => 60,
            'minimum_order_quantity' => 10,
            'lead_time_days' => 5,
            'stock_quantity' => 8,
            'status' => 'active',
        ]);

        $product->images()->create([
            'path' => 'products/leather-tote.jpg',
            'alt_text' => 'Leather tote bag',
            'sort_order' => 1,
            'is_primary' => true,
        ]);
        $product->variants()->create([
            'name' => 'Black / Large',
            'sku' => 'TOTE-BLK-L',
            'attributes' => ['Color' => 'Black', 'Size' => 'Large'],
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        $product->variants()->create([
            'name' => 'Hidden option',
            'stock_quantity' => 0,
            'is_active' => false,
        ]);
        $product->priceTiers()->create([
            'minimum_quantity' => 10,
            'unit_price' => 55,
        ]);

        $this->getJson('/api/v1/products/leather-tote')
            ->assertOk()
            ->assertJsonPath('slug', 'leather-tote')
            ->assertJsonPath('category.slug', 'bags')
            ->assertJsonPath('images.0.alt_text', 'Leather tote bag')
            ->assertJsonPath('minimum_order_quantity', 10)
            ->assertJsonPath('wholesale_price', '60.00')
            ->assertJsonPath('variants.0.name', 'Black / Large')
            ->assertJsonPath('price_tiers.0.minimum_quantity', 10)
            ->assertJsonPath('price_tiers.0.unit_price', '55.00')
            ->assertJsonMissing(['name' => 'Hidden option']);
    }

    public function test_product_detail_endpoint_hides_draft_products(): void
    {
        Product::query()->create([
            'name' => 'Unpublished item',
            'slug' => 'unpublished-item',
            'currency_code' => 'USD',
            'price' => 20,
            'status' => 'draft',
        ]);

        $this->getJson('/api/v1/products/unpublished-item')->assertNotFound();
    }

    public function test_products_endpoint_filters_by_category_and_search_term(): void
    {
        $watches = Category::query()->create([
            'name' => 'Watches',
            'slug' => 'watches',
            'is_active' => true,
        ]);

        $shoes = Category::query()->create([
            'name' => 'Shoes',
            'slug' => 'shoes',
            'is_active' => true,
        ]);

        Product::query()->create([
            'category_id' => $watches->id,
            'name' => 'Silver Watch',
            'slug' => 'silver-watch',
            'description' => 'Silver stainless steel',
            'currency_code' => 'USD',
            'price' => 59.99,
            'status' => 'active',
        ]);

        Product::query()->create([
            'category_id' => $shoes->id,
            'name' => 'Silver Shoes',
            'slug' => 'silver-shoes',
            'description' => 'Casual footwear',
            'currency_code' => 'USD',
            'price' => 39.99,
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/products?category=watches&search=Silver')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.slug', 'silver-watch');
    }

    public function test_products_endpoint_filters_by_price_and_sorts_results(): void
    {
        $category = Category::query()->create([
            'name' => 'Accessories',
            'slug' => 'accessories',
            'is_active' => true,
        ]);

        Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Premium Belt',
            'slug' => 'premium-belt',
            'currency_code' => 'USD',
            'price' => 80,
            'status' => 'active',
        ]);

        Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Everyday Belt',
            'slug' => 'everyday-belt',
            'currency_code' => 'USD',
            'price' => 25,
            'status' => 'active',
        ]);

        Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Budget Belt',
            'slug' => 'budget-belt',
            'currency_code' => 'USD',
            'price' => 10,
            'status' => 'active',
        ]);

        $this->getJson('/api/v1/products?min_price=20&max_price=90&sort=price_asc')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.slug', 'everyday-belt')
            ->assertJsonPath('data.1.slug', 'premium-belt');
    }

    public function test_products_endpoint_limits_page_size(): void
    {
        $this->getJson('/api/v1/products?per_page=100')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_products_endpoint_validates_query_parameters(): void
    {
        $this->getJson('/api/v1/products?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }
}
