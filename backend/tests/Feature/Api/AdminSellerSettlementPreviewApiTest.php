<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\CommissionRule;
use App\Models\Role;
use App\Models\SellerAdjustmentProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminSellerSettlementPreviewApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin', 'guard_name' => 'web', 'is_system' => true,
        ]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        return $user;
    }

    private function seller(): Business
    {
        return Business::query()->create([
            'name' => 'Settlement Seller', 'slug' => 'settlement-seller',
            'business_type' => 'seller', 'status' => 'active',
        ]);
    }

    private function paidDeliveredItem(Business $seller): void
    {
        $customer = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => 'CH-SETTLE-01', 'user_id' => $customer->id,
            'status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'card',
            'currency_code' => 'PKR', 'subtotal' => 1000, 'shipping_total' => 0,
            'tax_total' => 0, 'grand_total' => 1000,
            'shipping_address' => json_encode(['address_line_1' => 'Test']),
            'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-10 12:00:00',
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'business_id' => $seller->id,
            'product_name' => 'Settlement item', 'product_sku' => 'SET-01',
            'quantity' => 1, 'unit_price' => 1000, 'line_total' => 1000,
            'fulfillment_status' => 'delivered',
            'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-10 12:00:00',
        ]);
    }

    public function test_statement_separates_approved_adjustment_proposals_from_estimated_proceeds(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-15 12:00:00'));
        $admin = $this->admin();
        $seller = $this->seller();
        CommissionRule::query()->create([
            'business_id' => $seller->id, 'commission_rate' => 10,
            'effective_from' => '2026-01-01', 'is_active' => true,
        ]);
        $this->paidDeliveredItem($seller);

        SellerAdjustmentProposal::query()->create([
            'business_id' => $seller->id, 'adjustment_type' => 'refund',
            'direction' => 'debit', 'amount' => 100, 'currency_code' => 'PKR',
            'reason' => 'Approved refund proposal for returned item.',
            'status' => 'approved', 'created_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/seller-settlement-preview?business_id='.$seller->id.'&from=2026-12-01&to=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('totals.0.currency_code', 'PKR')
            ->assertJsonPath('adjustment_summaries.0.status', 'approved')
            ->assertJsonPath('adjustment_summaries.0.proposals_count', 1);

        $this->assertEquals(900.0, (float) $response->json('totals.0.estimated_seller_proceeds_before_adjustments'));
        $this->assertEquals(100.0, (float) $response->json('adjustment_summaries.0.proposed_debits'));
        $this->assertStringContainsString('not deducted or credited', $response->json('notice'));
    }

    public function test_settlement_preview_is_restricted_to_super_admin(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/access/seller-settlement-preview')
            ->assertForbidden();
    }

    public function test_settlement_preview_rejects_inverted_date_range(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/seller-settlement-preview?from=2026-12-20&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_settlement_csv_export_contains_filtered_matched_items_and_read_only_notice(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        CommissionRule::query()->create([
            'business_id' => $seller->id, 'commission_rate' => 10,
            'effective_from' => '2026-01-01', 'is_active' => true,
        ]);
        $this->paidDeliveredItem($seller);

        $response = $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/admin/access/seller-settlement-preview/export?business_id='.$seller->id.'&from=2026-12-01&to=2026-12-31');

        $response->assertOk();
        $this->assertStringContainsString('Read-only settlement preview', $response->streamedContent());
        $this->assertStringContainsString('CH-SETTLE-01', $response->streamedContent());
        $this->assertStringContainsString('Settlement Seller', $response->streamedContent());
        $this->assertStringContainsString('900.00', $response->streamedContent());
    }

}
