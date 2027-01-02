<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerDeliveryRatingApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], [
            'name' => $name, 'guard_name' => 'web',
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    private function deliveredOrder(User $customer, User $rider, string $orderNumber): array
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => $orderNumber, 'user_id' => $customer->id,
            'status' => 'delivered', 'payment_status' => 'paid', 'currency_code' => 'PKR',
            'subtotal' => 100, 'shipping_total' => 0, 'tax_total' => 0, 'grand_total' => 100,
            'shipping_address' => json_encode(['city' => 'Test City']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $deliveryId = DB::table('delivery_assignments')->insertGetId([
            'order_id' => $orderId, 'rider_id' => $rider->id,
            'tracking_code' => strtoupper($orderNumber), 'status' => 'delivered',
            'assigned_at' => now()->subHour(), 'delivered_at' => now()->subMinutes(10),
            'proof_submitted_at' => now()->subMinutes(10),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return [$orderId, $deliveryId];
    }

    public function test_customer_can_rate_only_own_proof_confirmed_delivery_once(): void
    {
        $customer = User::factory()->create();
        $otherCustomer = User::factory()->create();
        $rider = $this->userWithRole('rider', 'Delivery Rider');
        [$orderId, $deliveryId] = $this->deliveredOrder($customer, $rider, 'RATE-ORDER-001');

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/orders/'.$orderId.'/delivery-ratings', [
                'delivery_assignment_id' => $deliveryId, 'rating' => 5,
                'comment' => 'Fast and professional delivery.',
            ])->assertCreated()
            ->assertJsonPath('rating.status', 'pending')
            ->assertJsonPath('rating.rating', 5);

        $this->postJson('/api/v1/customer/orders/'.$orderId.'/delivery-ratings', [
            'delivery_assignment_id' => $deliveryId, 'rating' => 4,
        ])->assertUnprocessable();

        $this->actingAs($otherCustomer, 'sanctum')
            ->postJson('/api/v1/customer/orders/'.$orderId.'/delivery-ratings', [
                'delivery_assignment_id' => $deliveryId, 'rating' => 1,
            ])->assertNotFound();

        $this->assertDatabaseCount('rider_delivery_ratings', 1);
    }

    public function test_customer_cannot_rate_delivery_without_recorded_proof_and_rating_range_is_validated(): void
    {
        $customer = User::factory()->create();
        $rider = $this->userWithRole('rider', 'Delivery Rider');
        [$orderId, $deliveryId] = $this->deliveredOrder($customer, $rider, 'RATE-ORDER-002');
        DB::table('delivery_assignments')->where('id', $deliveryId)->update(['proof_submitted_at' => null]);

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/orders/'.$orderId.'/delivery-ratings', [
                'delivery_assignment_id' => $deliveryId, 'rating' => 5,
            ])->assertUnprocessable()->assertJsonValidationErrors(['delivery_assignment_id']);

        $this->postJson('/api/v1/customer/orders/'.$orderId.'/delivery-ratings', [
            'delivery_assignment_id' => $deliveryId, 'rating' => 6,
        ])->assertUnprocessable()->assertJsonValidationErrors(['rating']);
    }

    public function test_admin_can_publish_or_hide_feedback_and_rider_average_uses_only_published_ratings(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $customer = User::factory()->create();
        $rider = $this->userWithRole('rider', 'Delivery Rider');
        [$orderId, $deliveryId] = $this->deliveredOrder($customer, $rider, 'RATE-ORDER-003');
        $ratingId = DB::table('rider_delivery_ratings')->insertGetId([
            'delivery_assignment_id' => $deliveryId, 'order_id' => $orderId,
            'customer_id' => $customer->id, 'rider_id' => $rider->id,
            'rating' => 4, 'comment' => 'Good', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/admin/access/rider-delivery-ratings/'.$ratingId, [
                'status' => 'published',
            ])->assertOk()->assertJsonPath('rating.status', 'published');

        $this->actingAs($rider, 'sanctum')
            ->getJson('/api/v1/rider/performance')
            ->assertOk()->assertJsonPath('ratings.average', 4)
            ->assertJsonPath('ratings.count', 1);
    }
}
