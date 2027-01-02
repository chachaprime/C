<?php

namespace Tests\Feature\Api;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RiderEarningsApiTest extends TestCase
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

    public function test_super_admin_can_create_and_update_currency_specific_rider_commission_rule(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');

        $created = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-commission-rules', [
                'delivery_type' => 'marketplace',
                'currency_code' => 'pkr',
                'commission_amount_minor' => 850,
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('rule.currency_code', 'PKR')
            ->assertJsonPath('rule.commission_amount_minor', 850);

        $ruleId = $created->json('rule.id');

        $this->patchJson('/api/v1/admin/access/rider-commission-rules/'.$ruleId, [
            'commission_amount_minor' => 1000,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('rule.commission_amount_minor', 1000)
            ->assertJsonPath('rule.is_active', false);

        $this->assertDatabaseHas('rider_commission_rules', [
            'id' => $ruleId, 'currency_code' => 'PKR',
            'commission_amount_minor' => 1000, 'is_active' => false,
        ]);
    }

    public function test_non_admin_cannot_manage_rider_commission_rules_and_rider_sees_only_own_ledger(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $otherRider = $this->userWithRole('rider', 'Other Rider');

        $this->actingAs($rider, 'sanctum')
            ->getJson('/api/v1/admin/access/rider-commission-rules')
            ->assertForbidden();

        DB::table('rider_earning_entries')->insert([
            [
                'rider_id' => $rider->id, 'delivery_type' => 'marketplace',
                'entry_type' => 'credit', 'status' => 'available',
                'amount_minor' => 900, 'currency_code' => 'PKR',
                'reference' => 'RDE-OWN-TEST-001', 'description' => 'Own delivery',
                'earned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'rider_id' => $otherRider->id, 'delivery_type' => 'marketplace',
                'entry_type' => 'credit', 'status' => 'available',
                'amount_minor' => 5000, 'currency_code' => 'PKR',
                'reference' => 'RDE-OTHER-TEST-001', 'description' => 'Other rider delivery',
                'earned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $this->getJson('/api/v1/rider/earnings')
            ->assertOk()
            ->assertJsonPath('totals.0.available_minor', 900)
            ->assertJsonCount(1, 'entries.data')
            ->assertJsonPath('entries.data.0.reference', 'RDE-OWN-TEST-001');
    }

    public function test_commission_rule_rejects_unknown_delivery_type_and_zero_amount(): void
    {
        $admin = $this->userWithRole('super_admin', 'Super Admin');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/access/rider-commission-rules', [
                'delivery_type' => 'unknown',
                'currency_code' => 'PKR',
                'commission_amount_minor' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery_type', 'commission_amount_minor']);
    }
}
