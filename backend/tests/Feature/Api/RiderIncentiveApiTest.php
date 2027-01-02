<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RiderIncentiveApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], ['name' => $name, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    private function completedMarketplaceDelivery(User $customer, User $rider, string $number, CarbonImmutable $assignedAt): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => $number, 'user_id' => $customer->id, 'status' => 'delivered',
            'payment_status' => 'paid', 'currency_code' => 'PKR', 'subtotal' => 100,
            'shipping_total' => 0, 'tax_total' => 0, 'grand_total' => 100,
            'shipping_address' => json_encode(['city' => 'Test']), 'created_at' => $assignedAt,
            'updated_at' => $assignedAt,
        ]);
        DB::table('delivery_assignments')->insert([
            'order_id' => $orderId, 'rider_id' => $rider->id, 'tracking_code' => $number,
            'status' => 'delivered', 'assigned_at' => $assignedAt,
            'delivered_at' => $assignedAt->addMinutes(20), 'proof_submitted_at' => $assignedAt->addMinutes(20),
            'created_at' => $assignedAt, 'updated_at' => $assignedAt,
        ]);
    }

    public function test_admin_can_create_evaluate_and_approve_weekly_incentive_once_into_rider_ledger(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->userWithRole('rider', 'Incentive Rider');
        $customer = User::factory()->create();
        $periodStart = CarbonImmutable::now()->startOfWeek()->subWeek()->startOfDay();
        $this->completedMarketplaceDelivery($customer, $rider, 'INCENTIVE-001', $periodStart->addDay());
        $this->completedMarketplaceDelivery($customer, $rider, 'INCENTIVE-002', $periodStart->addDays(2));

        $created = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-incentive-rules', [
                'name' => 'Weekly Delivery Champion', 'period_type' => 'weekly',
                'delivery_type' => 'marketplace', 'currency_code' => 'pkr',
                'min_deliveries' => 2, 'min_success_rate_basis_points' => 10000,
                'bonus_amount_minor' => 50000,
            ])->assertCreated()->assertJsonPath('rule.currency_code', 'PKR');

        $ruleId = $created->json('rule.id');
        $evaluation = $this->postJson('/api/v1/admin/access/rider-incentive-rules/'.$ruleId.'/evaluate', [
            'period_start' => $periodStart->toDateString(),
        ])->assertOk()->assertJsonPath('created_awards', 1);

        $awardId = DB::table('rider_incentive_awards')->value('id');
        $this->postJson('/api/v1/admin/access/rider-incentive-rules/'.$ruleId.'/evaluate', [
            'period_start' => $periodStart->toDateString(),
        ])->assertOk()->assertJsonPath('created_awards', 0);

        $this->assertDatabaseCount('rider_earning_entries', 0);
        $this->postJson('/api/v1/admin/access/rider-incentive-awards/'.$awardId.'/review', [
            'status' => 'credited', 'review_note' => 'Verified weekly target.',
        ])->assertOk()->assertJsonPath('award.status', 'credited');

        $this->assertDatabaseHas('rider_earning_entries', [
            'rider_id' => $rider->id, 'delivery_type' => 'incentive',
            'entry_type' => 'credit', 'amount_minor' => 50000, 'currency_code' => 'PKR',
        ]);
        $this->assertDatabaseHas('rider_incentive_awards', [
            'id' => $awardId, 'status' => 'credited',
        ]);

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/incentives')
            ->assertOk()->assertJsonPath('totals.0.total_minor', 50000)
            ->assertJsonCount(1, 'awards.data');
    }

    public function test_incomplete_week_cannot_be_evaluated_and_non_admin_cannot_review_awards(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $rider = $this->userWithRole('rider', 'Rider');
        $rule = DB::table('rider_incentive_rules')->insertGetId([
            'name' => 'Monthly target', 'period_type' => 'weekly', 'delivery_type' => 'combined',
            'currency_code' => 'PKR', 'min_deliveries' => 1, 'min_success_rate_basis_points' => 0,
            'min_rating_count' => 0, 'bonus_amount_minor' => 1000, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $award = DB::table('rider_incentive_awards')->insertGetId([
            'rule_id' => $rule, 'rider_id' => $rider->id,
            'period_start' => now()->startOfWeek()->toDateString(),
            'period_end' => now()->endOfWeek()->toDateString(), 'currency_code' => 'PKR',
            'assigned_count' => 1, 'completed_count' => 1, 'success_rate_basis_points' => 10000,
            'published_rating_count' => 0, 'amount_minor' => 1000, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-incentive-rules/'.$rule.'/evaluate', [
                'period_start' => now()->startOfWeek()->toDateString(),
            ])->assertUnprocessable();

        $this->actingAs($rider, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-incentive-awards/'.$award.'/review', [
                'status' => 'credited',
            ])->assertForbidden();
    }
}
