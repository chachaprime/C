<?php

namespace Tests\Feature\Api;

use App\Models\Business;
use App\Models\CommissionRule;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminCommissionPreviewApiTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $role = Role::query()->firstOrCreate(['code' => 'super_admin'], [
            'name' => 'Super Admin',
            'guard_name' => 'web',
            'is_system' => true,
        ]);

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function business(string $name): Business
    {
        return Business::query()->create([
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)),
            'business_type' => 'seller',
            'status' => 'active',
        ]);
    }

    private function commissionRule(Business $business, float $rate): CommissionRule
    {
        return CommissionRule::query()->create([
            'business_id' => $business->id,
            'commission_rate' => $rate,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'is_active' => true,
        ]);
    }

    private function deliveredPaidItem(Business $business, string $orderNumber, string $date, string $currency, float $amount): void
    {
        $user = User::factory()->create();
        $orderId = DB::table('orders')->insertGetId([
            'order_number' => $orderNumber,
            'user_id' => $user->id,
            'status' => 'delivered',
            'payment_status' => 'paid',
            'payment_method' => 'card',
            'currency_code' => $currency,
            'subtotal' => $amount,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => $amount,
            'shipping_address' => json_encode(['address_line_1' => 'Test address']),
            'created_at' => $date.' 12:00:00',
            'updated_at' => $date.' 12:00:00',
        ]);

        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'business_id' => $business->id,
            'product_name' => 'Statement test item',
            'product_sku' => $orderNumber,
            'quantity' => 1,
            'unit_price' => $amount,
            'line_total' => $amount,
            'fulfillment_status' => 'delivered',
            'created_at' => $date.' 12:00:00',
            'updated_at' => $date.' 12:00:00',
        ]);
    }

    public function test_super_admin_can_filter_commission_preview_by_seller_and_order_date(): void
    {
        $admin = $this->superAdmin();
        $sellerOne = $this->business('Seller One');
        $sellerTwo = $this->business('Seller Two');
        $this->commissionRule($sellerOne, 10);
        $this->commissionRule($sellerTwo, 15);

        $this->deliveredPaidItem($sellerOne, 'CH-1001', '2026-12-10', 'PKR', 1000);
        $this->deliveredPaidItem($sellerOne, 'CH-1002', '2026-12-20', 'PKR', 500);
        $this->deliveredPaidItem($sellerTwo, 'CH-1003', '2026-12-15', 'CNY', 200);

        $response = $this->actingAs($admin, 'sanctum')->getJson(
            '/api/v1/admin/access/commission-preview?business_id='.$sellerOne->id.'&from=2026-12-05&to=2026-12-15'
        );

        $response->assertOk()
            ->assertJsonPath('filters.from', '2026-12-05')
            ->assertJsonPath('filters.to', '2026-12-15')
            ->assertJsonCount(1, 'totals')
            ->assertJsonPath('totals.0.currency_code', 'PKR')
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonCount(1, 'items');

        $this->assertEquals($sellerOne->id, (int) $response->json('filters.business_id'));
        $this->assertEquals($sellerOne->id, (int) $response->json('totals.0.business_id'));
        $this->assertEquals(1, (int) $response->json('totals.0.eligible_items'));
        $this->assertEquals(1000.0, (float) $response->json('totals.0.eligible_item_sales'));
        $this->assertEquals(100.0, (float) $response->json('totals.0.commission_preview'));
        $this->assertEquals(900.0, (float) $response->json('totals.0.estimated_seller_proceeds_before_adjustments'));
    }


    public function test_commission_preview_paginates_matched_order_items(): void
    {
        $admin = $this->superAdmin();
        $seller = $this->business('Paged Seller');
        $this->commissionRule($seller, 12);
        $this->deliveredPaidItem($seller, 'CH-2001', '2026-12-10', 'PKR', 100);
        $this->deliveredPaidItem($seller, 'CH-2002', '2026-12-11', 'PKR', 200);
        $this->deliveredPaidItem($seller, 'CH-2003', '2026-12-12', 'PKR', 300);

        $response = $this->actingAs($admin, 'sanctum')->getJson(
            '/api/v1/admin/access/commission-preview?per_page=1&page=2'
        );

        $response->assertOk()
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.last_page', 3)
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonCount(1, 'items');

        $this->assertSame('CH-2002', $response->json('items.0.order_number'));
    }


    public function test_super_admin_can_export_filtered_commission_estimate_csv(): void
    {
        $admin = $this->superAdmin();
        $sellerOne = $this->business('Export Seller One');
        $sellerTwo = $this->business('Export Seller Two');
        $this->commissionRule($sellerOne, 10);
        $this->commissionRule($sellerTwo, 20);
        $this->deliveredPaidItem($sellerOne, 'CH-CSV-1001', '2026-12-10', 'PKR', 1000);
        $this->deliveredPaidItem($sellerTwo, 'CH-CSV-1002', '2026-12-10', 'PKR', 500);

        $response = $this->actingAs($admin, 'sanctum')->get(
            '/api/v1/admin/access/commission-preview/export?business_id='.$sellerOne->id
        );

        $response->assertOk()->assertDownload('chacha-commission-estimate.csv');
        $csv = $response->streamedContent();

        $this->assertStringContainsString('READ-ONLY COMMISSION ESTIMATE', $csv);
        $this->assertStringContainsString('CH-CSV-1001', $csv);
        $this->assertStringNotContainsString('CH-CSV-1002', $csv);
        $this->assertStringContainsString('not a payable balance', $csv);
    }

    public function test_commission_preview_remains_restricted_to_super_admin(): void
    {
        $seller = User::factory()->create();

        $this->actingAs($seller, 'sanctum')
            ->getJson('/api/v1/admin/access/commission-preview')
            ->assertForbidden();
    }

    public function test_commission_preview_rejects_an_inverted_date_range(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/access/commission-preview?from=2026-12-20&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }
}
