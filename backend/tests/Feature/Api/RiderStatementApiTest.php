<?php

namespace Tests\Feature\Api;

use App\Models\RiderEarningEntry;
use App\Models\RiderPayoutSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\RiderPayoutWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RiderStatementApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $code, string $name): User
    {
        $role = Role::query()->firstOrCreate(['code' => $code], ['name' => $name, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id, ['assigned_at' => now()]);
        return $user;
    }

    private function earning(User $rider, string $reference, int $amount, $date): void
    {
        RiderEarningEntry::query()->create([
            'rider_id' => $rider->id, 'delivery_type' => 'marketplace',
            'entry_type' => 'credit', 'status' => 'available',
            'amount_minor' => $amount, 'currency_code' => 'PKR',
            'reference' => $reference, 'description' => 'Marketplace delivery',
            'earned_at' => $date,
        ]);
    }

    public function test_rider_monthly_statement_separates_earned_paid_and_pending_and_receipt_is_private(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $other = $this->userWithRole('rider', 'Other Rider');
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $monthStart = now()->startOfMonth();
        $month = $monthStart->format('Y-m');
        $this->earning($rider, 'STATEMENT-EARN-001', 4500, $monthStart->copy()->addDays(2));
        $this->earning($rider, 'STATEMENT-EARN-OLD', 7000, $monthStart->copy()->subDay());
        RiderPayoutSetting::query()->create([
            'currency_code' => 'PKR', 'minimum_amount_minor' => 100,
            'is_active' => true, 'updated_by' => $admin->id,
        ]);

        $service = app(RiderPayoutWorkflowService::class);
        $method = $service->createMethod($rider->id, [
            'currency_code' => 'PKR', 'method' => 'bank_transfer',
            'beneficiary_name' => 'Rider Name', 'destination_reference' => 'PK00BANK123456789',
        ]);
        $service->reviewMethod($method->id, $admin->id, 'verify');
        $paid = $service->request($rider->id, $method->id, 1500, 'statement-paid-001');
        $service->review($paid->id, $admin->id, 'approve');
        $service->markProcessing($paid->id, $admin->id);
        $service->markPaid($paid->id, $admin->id, 'STATEMENT-BANK-REF-001');
        $pending = $service->request($rider->id, $method->id, 1000, 'statement-pending-001');

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/statements?month='.$month)
            ->assertOk()
            ->assertJsonPath('summary.0.earned_minor', 4500)
            ->assertJsonPath('summary.0.delivery_count', 1)
            ->assertJsonPath('summary.0.paid_minor', 1500)
            ->assertJsonPath('summary.0.pending_minor', 1000)
            ->assertJsonFragment(['type' => 'earning', 'reference' => 'STATEMENT-EARN-001'])
            ->assertJsonFragment(['type' => 'payout', 'reference' => $paid->payout_number])
            ->assertJsonPath('pending_payouts.0.payout_number', $pending->payout_number);

        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/rider/payouts/'.$paid->id.'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.receipt_number', 'RCPT-'.$paid->payout_number)
            ->assertJsonPath('receipt.transfer_reference', 'STATEMENT-BANK-REF-001');

        $this->actingAs($other, 'sanctum')->getJson('/api/v1/rider/payouts/'.$paid->id.'/receipt')
            ->assertNotFound();
    }

    public function test_admin_can_view_currency_scoped_rider_reconciliation_and_export_csv(): void
    {
        $rider = $this->userWithRole('rider', 'Statement Rider');
        $admin = $this->userWithRole('super_admin', 'Super Admin');
        $this->earning($rider, 'ADMIN-STATEMENT-001', 8200, now());

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/access/rider-statements?month='.now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('rows.0.rider_id', $rider->id)
            ->assertJsonPath('rows.0.earned_minor', 8200)
            ->assertJsonPath('totals.0.currency_code', 'PKR');

        $csv = $this->actingAs($admin, 'sanctum')->get('/api/v1/admin/access/rider-statements?month='.now()->format('Y-m').'&format=csv');
        $csv->assertOk();
        $this->assertStringContainsString('"Rider ID",Rider,Currency', $csv->streamedContent());
        $this->assertStringContainsString($rider->name, $csv->streamedContent());
    }

    public function test_rider_cannot_access_admin_reconciliation(): void
    {
        $rider = $this->userWithRole('rider', 'Rider');
        $this->actingAs($rider, 'sanctum')->getJson('/api/v1/admin/access/rider-statements')->assertForbidden();
    }
}
