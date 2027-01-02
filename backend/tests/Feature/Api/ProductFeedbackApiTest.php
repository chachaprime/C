<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReport;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductFeedbackApiTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $category = Category::query()->create(['name' => 'Feedback category', 'slug' => 'feedback-category-'.uniqid()]);
        return Product::query()->create(['category_id' => $category->id, 'name' => 'Feedback product', 'slug' => 'feedback-product-'.uniqid(), 'currency_code' => 'USD', 'price' => 12, 'stock_quantity' => 10, 'status' => 'active']);
    }

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], ['name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    public function test_only_customer_with_delivered_purchase_can_submit_one_review(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $order = Order::query()->create(['order_number' => 'FB-'.uniqid(), 'user_id' => $user->id, 'status' => 'delivered', 'payment_status' => 'paid', 'currency_code' => 'USD', 'subtotal' => 12, 'grand_total' => 12, 'shipping_address' => []]);
        $item = OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 12, 'line_total' => 12]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/products/'.$product->id.'/reviews', ['order_item_id' => $item->id, 'rating' => 5, 'body' => 'Good quality.'])->assertCreated()->assertJsonPath('review.status', 'pending');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/products/'.$product->id.'/reviews', ['order_item_id' => $item->id, 'rating' => 4])->assertUnprocessable();
    }

    public function test_super_admin_can_moderate_reviews_and_resolve_reports(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $product = $this->product();
        $order = Order::query()->create(['order_number' => 'FB-'.uniqid(), 'user_id' => $user->id, 'status' => 'delivered', 'payment_status' => 'paid', 'currency_code' => 'USD', 'subtotal' => 12, 'grand_total' => 12, 'shipping_address' => []]);
        $item = OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 12, 'line_total' => 12]);
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/customer/products/'.$product->id.'/reviews', ['order_item_id' => $item->id, 'rating' => 5])->assertCreated();
        $reviewId = $product->reviews()->firstOrFail()->id;

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/product-reviews/'.$reviewId.'/moderate', ['decision' => 'approve'])->assertOk()->assertJsonPath('review.status', 'approved');

        $report = ProductReport::query()->create(['product_id' => $product->id, 'user_id' => $user->id, 'reason' => 'misleading']);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/access/product-reports/'.$report->id.'/resolve', ['decision' => 'resolve'])->assertOk()->assertJsonPath('report.status', 'resolved');
    }
}
