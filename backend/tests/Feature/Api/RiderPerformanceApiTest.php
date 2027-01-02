<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RiderPerformanceApiTest extends TestCase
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

    private function assignment(User $customer, User $rider, string $status, string $reference, int $minutesAgo): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => $reference,
            'user_id' => $customer->id,
            'status' => $status === 'delivered' ? 'delivered' : 'pending',
            'payment_status' => 'paid',
            'currency_code' => 'PKR',
            'subtotal' => 100,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => 100,
            'shipping_address' => json_encode(['city' => 'Test City']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $assignedAt = now()->subMinutes($minutesAgo);
        DB::table('delivery_assignments')->insert([
            'order_id' => $orderId,
            'rider_id' => $rider->id,
            'tracking_code' => strtoupper($reference),
            'status' => $status,
            'assigned_at' => $assignedAt,
            'delivered_at' => $status === 'delivered' ? now()->subMinutes(5) : null,
            'created_at' => $assignedAt,
            'updated_at' => now(),
        ]);
    }

    public function test_rider_sees_private_delivery_performance_daily_metrics_and_30_day_rank(): void
    {
        $customer = User::factory()->create();
        $rider = $this->userWithRole('rider', 'Performance Rider');
        $otherRider = $this->userWithRole('rider', 'Higher Ranked Rider');

        $this->assignment($customer, $rider, 'delivered', 'PERF-DELIVERED-001', 35);
        $this->assignment($customer, $rider, 'failed', 'PERF-FAILED-001', 50);
        $this->assignment($customer, $otherRider, 'delivered', 'PERF-OTHER-001', 25);
        $this->assignment($customer, $otherRider, 'delivered', 'PERF-OTHER-002', 40);

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/performance')
            ->assertOk()
            ->assertJsonPath('periods.today.assigned_count', 2)
            ->assertJsonPath('periods.today.completed_count', 1)
            ->assertJsonPath('periods.today.failed_count', 1)
            ->assertJsonPath('periods.today.success_rate_percent', 50)
            ->assertJsonPath('periods.today.average_delivery_minutes', 30)
            ->assertJsonPath('ranking.position', 2)
            ->assertJsonPath('ranking.rider_count', 2)
            ->assertJsonPath('channels.marketplace.completed_count', 1)
            ->assertJsonPath('ratings.available', false)
            ->assertJsonCount(7, 'daily_trend');
    }

    public function test_non_rider_cannot_access_rider_performance(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/rider/performance')->assertForbidden();
    }
}
