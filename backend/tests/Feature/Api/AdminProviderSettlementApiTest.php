<?php

namespace Tests\Feature\Api;

use App\Models\PaymentAttempt;
use App\Models\PaymentProviderAccount;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdminProviderSettlementApiTest extends TestCase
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

    private function fixture(): array
    {
        $user = User::factory()->create();
        $order = $user->orders()->create([
            'order_number' => 'CH-SET-'.strtoupper(uniqid()),
            'status' => 'pending', 'payment_status' => 'paid', 'payment_method' => 'payfast_pk',
            'currency_code' => 'PKR', 'subtotal' => '125.00', 'shipping_total' => '0.00',
            'tax_total' => '0.00', 'grand_total' => '125.00',
            'shipping_address' => ['country' => 'Pakistan'],
        ]);
        $attempt = PaymentAttempt::query()->create([
            'order_id' => $order->id, 'provider_code' => 'payfast_pk',
            'merchant_account_ref' => 'pk-sandbox', 'environment' => 'sandbox',
            'idempotency_key' => 'settlement-'.$order->id, 'provider_reference' => 'TXN-'.$order->id,
            'amount_minor' => 12500, 'currency_code' => 'PKR', 'status' => 'succeeded',
        ]);
        PaymentProviderAccount::query()->create([
            'provider_code' => 'payfast_pk', 'display_name' => 'PayFast Pakistan',
            'country_code' => 'PK', 'environment' => 'sandbox',
            'merchant_account_ref' => 'pk-sandbox', 'settlement_currency' => 'PKR',
            'presentment_currencies' => ['PKR'], 'onboarding_status' => 'sandbox_tested',
            'is_enabled' => false,
        ]);
        return [$order, $attempt];
    }

    public function test_super_admin_can_import_and_reconcile_a_provider_statement_without_mutating_payment_or_ledger(): void
    {
        [$order, $attempt] = $this->fixture();
        $csv = "provider_reference,settlement_reference,gross_amount_minor,fee_amount_minor,net_amount_minor,currency_code,settled_at\n"
            ."TXN-{$order->id},SET-001,12500,250,12250,PKR,2026-12-29T10:00:00Z\n";
        $file = UploadedFile::fake()->createWithContent('statement.csv', $csv);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->post('/api/v1/admin/access/provider-settlements/import', [
                'provider_code' => 'payfast_pk',
                'merchant_account_ref' => 'pk-sandbox',
                'environment' => 'sandbox',
                'currency_code' => 'PKR',
                'statement' => $file,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.row_count', 1)
            ->assertJsonPath('data.matched_count', 1)
            ->assertJsonPath('data.review_count', 0);

        $this->assertDatabaseHas('provider_settlement_rows', [
            'payment_attempt_id' => $attempt->id,
            'reconciliation_status' => 'matched',
            'net_amount_minor' => 12250,
        ]);
        $this->assertSame('succeeded', $attempt->fresh()->status->value);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertDatabaseCount('payment_ledger_journals', 0);
    }

    public function test_statement_rows_with_unknown_provider_references_are_flagged_for_review(): void
    {
        $this->fixture();
        $csv = "provider_reference,settlement_reference,gross_amount_minor,fee_amount_minor,net_amount_minor,currency_code,settled_at\n"
            ."UNKNOWN-TXN,SET-002,12500,250,12250,PKR,\n";
        $file = UploadedFile::fake()->createWithContent('statement.csv', $csv);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/admin/access/provider-settlements/import', [
                'provider_code' => 'payfast_pk', 'merchant_account_ref' => 'pk-sandbox',
                'environment' => 'sandbox', 'currency_code' => 'PKR', 'statement' => $file,
            ])
            ->assertCreated()
            ->assertJsonPath('data.review_count', 1);

        $this->assertDatabaseHas('provider_settlement_rows', [
            'provider_reference' => 'UNKNOWN-TXN',
            'reconciliation_status' => 'review_required',
        ]);
    }

    public function test_exact_statement_file_cannot_be_imported_twice(): void
    {
        $this->fixture();
        $csv = "provider_reference,settlement_reference,gross_amount_minor,fee_amount_minor,net_amount_minor,currency_code,settled_at\n"
            ."UNKNOWN-TXN,SET-003,12500,250,12250,PKR,\n";
        $this->actingAs($this->admin(), 'sanctum');
        $payload = [
            'provider_code' => 'payfast_pk', 'merchant_account_ref' => 'pk-sandbox',
            'environment' => 'sandbox', 'currency_code' => 'PKR',
        ];
        $this->postJson('/api/v1/admin/access/provider-settlements/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ])->assertCreated();
        $this->postJson('/api/v1/admin/access/provider-settlements/import', [
            ...$payload, 'statement' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ])->assertStatus(409);
    }
}
